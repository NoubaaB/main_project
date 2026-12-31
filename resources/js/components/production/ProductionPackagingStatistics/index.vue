<template>
  <div
    class="pps-workspace"
    :class="{ 'pps-dark': isDark, 'pps-light': !isDark }"
  >
    <!-- ===================================================================== -->
    <!-- 1. COMPACT SUB-HEADER & INTERACTIVE FILTER COMMAND CARD               -->
    <!-- ===================================================================== -->
    <v-card class="pps-card pps-command-card mb-4" elevation="0">
      <div class="pps-command-accent"></div>
      <v-card-text class="pa-4">
        <!-- Top Header Strip -->
        <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-3">
          <div class="d-flex align-center ga-3 min-width-0">
            <div class="pps-header-icon">
              <v-icon size="24" color="white">mdi-chart-box-outline</v-icon>
            </div>
            <div class="min-width-0">
              <div class="d-flex align-center flex-wrap ga-2">
                <h2 class="pps-header-title text-truncate">
                  {{ $t('production_packaging_statistics') }}
                </h2>
                <v-chip
                  size="x-small"
                  color="#00897B"
                  variant="tonal"
                  rounded="pill"
                  class="font-weight-bold fnm-currency-num"
                >
                  <v-icon start size="12">mdi-calendar-range</v-icon>
                  {{ formattedDateRangeLabel }}
                </v-chip>
                <v-chip
                  v-if="activePartnerSpotlightChip"
                  size="x-small"
                  :color="partnerRoleColor(activePartnerSpotlightChip.partner_type)"
                  variant="flat"
                  rounded="pill"
                  closable
                  class="font-weight-bold text-white"
                  @click:close="clearQuickPartnerFilter"
                >
                  <v-icon start size="12">{{ partnerRoleIcon(activePartnerSpotlightChip.partner_type) }}</v-icon>
                  {{ activePartnerSpotlightChip.partner_name }}
                </v-chip>
              </div>
              <p class="pps-header-subtitle mb-0">
                {{ $t('production_packaging_statistics_desc') }}
              </p>
            </div>
          </div>

          <!-- Header Actions -->
          <div class="d-flex align-center flex-wrap ga-2">
            <v-btn
              v-if="hasActiveFilters"
              variant="tonal"
              color="warning"
              rounded="pill"
              size="small"
              prepend-icon="mdi-filter-off"
              class="text-none font-weight-bold"
              @click="resetAllFilters"
            >
              {{ $t('reset_filters') }}
              <v-badge
                v-if="activeFilterCount > 0"
                :content="activeFilterCount"
                color="warning"
                inline
                class="ml-1"
              />
            </v-btn>

            <v-btn
              variant="tonal"
              color="#00897B"
              rounded="pill"
              size="small"
              prepend-icon="mdi-refresh"
              class="text-none font-weight-bold"
              :loading="loading"
              @click="fetchStatistics(true)"
            >
              {{ $t('refresh') }}
            </v-btn>
          </div>
        </div>

        <!-- Primary Controls Strip: Date Presets + VCalendar Popover -->
        <div class="pps-controls-row mb-3">
          <div class="pps-control-group">
            <span class="pps-control-label">
              <v-icon size="14" color="#00897B">mdi-calendar-clock</v-icon>
              {{ $t('date_range') }}
            </span>
            <div class="d-flex align-center flex-wrap ga-2">
              <SegmentedPillToggle
                v-model="datePreset"
                :items="datePresetItems"
                color="#00897B"
                size="small"
                @update:model-value="onDatePresetChange"
              />

              <!-- VCalendar Date Range Popover -->
              <v-menu
                v-model="dateMenu"
                :close-on-content-click="false"
                location="bottom start"
                transition="scale-transition"
              >
                <template #activator="{ props: menuProps }">
                  <v-btn
                    v-bind="menuProps"
                    variant="outlined"
                    color="#00897B"
                    rounded="pill"
                    size="small"
                    class="pps-date-trigger text-none font-weight-bold fnm-currency-num"
                  >
                    <v-icon start size="15">mdi-calendar-range</v-icon>
                    <template v-if="datePreset === 'all_time'">
                      <span>{{ $t('ai_scope_all_time') }}</span>
                    </template>
                    <template v-else>
                      <span>{{ formatDisplayDate(dateRange[0]) }}</span>
                      <v-icon size="13" class="mx-1 opacity-70">mdi-arrow-right</v-icon>
                      <span>{{ formatDisplayDate(dateRange[1] || dateRange[0]) }}</span>
                    </template>
                    <v-icon end size="15">mdi-chevron-down</v-icon>
                  </v-btn>
                </template>

                <v-card class="pps-calendar-popover rounded-xl pa-3" elevation="12" min-width="310">
                  <div class="d-flex align-center justify-space-between mb-2 px-1">
                    <div class="d-flex align-center ga-1 text-caption font-weight-bold" style="color: #00897B;">
                      <v-icon size="15" color="#00897B">mdi-calendar-range</v-icon>
                      <span>{{ $t('select_date_range') }}</span>
                    </div>
                    <v-btn
                      icon="mdi-close"
                      size="x-small"
                      variant="text"
                      @click="dateMenu = false"
                    />
                  </div>

                  <DatePicker
                    v-model.range="dateRangeVC"
                    :is-dark="isDark"
                    :locale="vcalendarLocale"
                    mode="date"
                    color="teal"
                    :max-date="todayDate"
                    expanded
                    @update:model-value="onCalendarRangePicked"
                  />

                  <div class="d-flex align-center justify-space-between mt-3 pt-2 pps-border-top ga-2">
                    <div class="d-flex align-center ga-1 text-caption fnm-currency-num">
                      <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                        {{ formatDisplayDate(dateRange[0]) }}
                      </v-chip>
                      <v-icon size="12" class="opacity-60">mdi-arrow-right</v-icon>
                      <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                        {{ formatDisplayDate(dateRange[1] || dateRange[0]) }}
                      </v-chip>
                    </div>
                    <v-btn
                      size="x-small"
                      color="#00897B"
                      variant="flat"
                      rounded="pill"
                      class="text-white text-none font-weight-bold px-3"
                      @click="dateMenu = false"
                    >
                      {{ $t('apply') }}
                    </v-btn>
                  </div>
                </v-card>
              </v-menu>
            </div>
          </div>
        </div>

        <!-- Secondary Analytical Lens Bar: Granularity | Metric | Partner Role | Advanced Filters -->
        <div class="pps-controls-row pps-controls-row--secondary pt-3 pps-border-top">
          <!-- Granularity -->
          <div class="pps-control-group">
            <span class="pps-control-label">
              <v-icon size="14" color="#00897B">mdi-chart-timeline</v-icon>
              {{ $t('granularity') }}
            </span>
            <SegmentedPillToggle
              v-model="granularity"
              :items="granularityItems"
              color="#00897B"
              size="small"
              @update:model-value="onGranularityManualChange"
            />
          </div>

          <!-- Metric -->
          <div class="pps-control-group">
            <span class="pps-control-label">
              <v-icon size="14" color="#00897B">mdi-tune-variant</v-icon>
              {{ $t('pkg_stats_chart_metric') }}
            </span>
            <SegmentedPillToggle
              v-model="chartMetric"
              :items="metricItems"
              color="#00897B"
              size="small"
            />
          </div>

          <!-- Partner Role -->
          <div class="pps-control-group">
            <span class="pps-control-label">
              <v-icon size="14" color="#00897B">mdi-account-switch-outline</v-icon>
              {{ $t('pkg_stats_partner_type') }}
            </span>
            <SegmentedPillToggle
              v-model="partnerType"
              :items="partnerRoleItems"
              color="#00897B"
              size="small"
              @update:model-value="onPartnerTypeChange"
            />
          </div>

          <!-- Collapsible Advanced Filters Toggle -->
          <div class="pps-control-group pps-control-group--end">
            <v-btn
              :variant="showAdvancedFilters ? 'flat' : 'tonal'"
              color="#00897B"
              rounded="pill"
              size="small"
              class="text-none font-weight-bold"
              :class="{ 'text-white': showAdvancedFilters }"
              @click="showAdvancedFilters = !showAdvancedFilters"
            >
              <v-icon start size="16">
                {{ showAdvancedFilters ? 'mdi-chevron-up' : 'mdi-filter-variant' }}
              </v-icon>
              {{ $t('advanced_filters') }}
              <v-badge
                v-if="advancedFilterCount > 0"
                :content="advancedFilterCount"
                :color="showAdvancedFilters ? '#00695C' : '#00897B'"
                inline
                class="ml-1"
              />
            </v-btn>
          </div>
        </div>

        <!-- Collapsible Advanced Filters Drawer (AddCharge input style) -->
        <v-expand-transition>
          <div v-if="showAdvancedFilters" class="pps-adv-drawer mt-3 pa-3 rounded-xl">
            <div class="d-flex align-center justify-space-between mb-3 pb-2 pps-border-bottom flex-wrap ga-2">
              <div class="d-flex align-center ga-2">
                <v-avatar size="26" color="#00897B" variant="tonal" rounded="lg">
                  <v-icon size="15" color="#00897B">mdi-filter-cog-outline</v-icon>
                </v-avatar>
                <span class="text-caption font-weight-bold" style="color: #00897B;">
                  {{ $t('advanced_filters') }}
                </span>
                <v-chip
                  v-if="advancedFilterCount > 0"
                  size="x-small"
                  color="#00897B"
                  variant="flat"
                  class="text-white font-weight-bold"
                >
                  {{ advancedFilterCount }} {{ $t('active_filters') }}
                </v-chip>
              </div>
              <v-btn
                v-if="advancedFilterCount > 0"
                size="x-small"
                variant="tonal"
                color="warning"
                rounded="pill"
                prepend-icon="mdi-filter-off"
                class="text-none font-weight-bold"
                @click="clearAdvancedFilters"
              >
                {{ $t('clear_advanced_filters') }}
              </v-btn>
            </div>

            <v-row dense>
              <!-- Supplier Autocomplete -->
              <v-col cols="12" sm="6" lg="4">
                <v-autocomplete
                  v-model="filters.supplier_id"
                  :items="supplierOptions"
                  item-value="id"
                  item-title="name"
                  :label="$t('supplier')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#00897B"
                  class="pps-input-field"
                  prepend-inner-icon="mdi-truck-delivery-outline"
                  clearable
                  hide-details
                />
              </v-col>

              <!-- Client Autocomplete -->
              <v-col cols="12" sm="6" lg="4">
                <v-autocomplete
                  v-model="filters.client_id"
                  :items="clientOptions"
                  item-value="id"
                  item-title="name"
                  :label="$t('client')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#00897B"
                  class="pps-input-field"
                  prepend-inner-icon="mdi-account-tie-outline"
                  clearable
                  hide-details
                />
              </v-col>

              <!-- Production Type Select -->
              <v-col cols="12" sm="6" lg="4">
                <v-select
                  v-model="filters.production_type"
                  :items="productionTypeOptions"
                  item-value="value"
                  item-title="title"
                  :label="$t('production_type')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#00897B"
                  class="pps-input-field"
                  prepend-inner-icon="mdi-factory"
                  clearable
                  hide-details
                />
              </v-col>

              <!-- Packaging Articles Multi-Select -->
              <v-col cols="12" sm="6" lg="4">
                <v-autocomplete
                  v-model="filters.package_type_ids"
                  :items="packageTypeOptions"
                  item-value="id"
                  item-title="label"
                  :label="$t('pkg_stats_distinct_articles')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#00897B"
                  class="pps-input-field"
                  prepend-inner-icon="mdi-package-variant-closed"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                >
                  <template #chip="{ item, props: chipProps }">
                    <v-chip
                      v-bind="chipProps"
                      color="#00897B"
                      variant="tonal"
                      size="x-small"
                      rounded="pill"
                      class="font-weight-medium"
                    >
                      {{ item.title }}
                    </v-chip>
                  </template>
                </v-autocomplete>
              </v-col>

              <!-- Warehouses Multi-Select -->
              <v-col cols="12" sm="6" lg="4">
                <v-autocomplete
                  v-model="filters.warehouse_ids"
                  :items="warehouseOptions"
                  item-value="id"
                  item-title="name"
                  :label="$t('warehouses')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#00897B"
                  class="pps-input-field"
                  prepend-inner-icon="mdi-warehouse"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                >
                  <template #chip="{ item, props: chipProps }">
                    <v-chip
                      v-bind="chipProps"
                      color="#00897B"
                      variant="tonal"
                      size="x-small"
                      rounded="pill"
                      class="font-weight-medium"
                    >
                      {{ item.title }}
                    </v-chip>
                  </template>
                </v-autocomplete>
              </v-col>

              <!-- Production Categories Multi-Select -->
              <v-col cols="12" sm="6" lg="4">
                <v-autocomplete
                  v-model="filters.production_category_ids"
                  :items="productionCategoryOptions"
                  item-value="id"
                  item-title="label"
                  :label="$t('production_categories')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#00897B"
                  class="pps-input-field"
                  prepend-inner-icon="mdi-shape-outline"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                >
                  <template #chip="{ item, props: chipProps }">
                    <v-chip
                      v-bind="chipProps"
                      color="#00897B"
                      variant="tonal"
                      size="x-small"
                      rounded="pill"
                      class="font-weight-medium"
                    >
                      {{ item.title }}
                    </v-chip>
                  </template>
                </v-autocomplete>
              </v-col>
            </v-row>
          </div>
        </v-expand-transition>
      </v-card-text>
    </v-card>

    <!-- Error Alert Banner (when API call fails) -->
    <v-alert
      v-if="loadError"
      type="error"
      variant="tonal"
      rounded="xl"
      class="mb-4"
      closable
      @click:close="loadError = ''"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span class="text-body-2 font-weight-medium">{{ loadError }}</span>
        <v-btn
          size="x-small"
          color="error"
          variant="flat"
          rounded="pill"
          prepend-icon="mdi-refresh"
          class="text-white text-none font-weight-bold"
          @click="fetchStatistics(true)"
        >
          {{ $t('retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- ===================================================================== -->
    <!-- 2. 5-CARD EXECUTIVE KPI STRIP (ZERO CLS .skel-bone PARITY)            -->
    <!-- ===================================================================== -->
    <div class="pps-kpi-grid mb-4">
      <!-- KPI 1: Total Packaging Consumed -->
      <div class="pps-kpi-card pps-kpi--primary">
        <div class="pps-kpi-bar"></div>
        <div class="d-flex align-center justify-space-between mb-2 ga-2">
          <span class="pps-kpi-label">{{ $t('total_packaging_consumed') }}</span>
          <div class="pps-kpi-icon pps-kpi-icon--primary">
            <v-icon size="20" color="#00897B">mdi-package-variant-closed</v-icon>
          </div>
        </div>
        <template v-if="loading">
          <div class="skel-bone mb-2" style="width: 72%; height: 28px; border-radius: 6px;"></div>
          <div class="d-flex align-center ga-2">
            <div class="skel-bone skel-pill" style="width: 84px; height: 20px;"></div>
            <div class="skel-bone" style="width: 58px; height: 12px; border-radius: 4px;"></div>
          </div>
        </template>
        <template v-else>
          <div class="pps-kpi-value fnm-currency-num" style="color: #00897B;">
            {{ fmtQty(summary.total_consumed_quantity) }}
            <span class="pps-kpi-unit">{{ $t('packaging_units_unit') }}</span>
          </div>
          <div class="pps-kpi-sub">
            <v-chip
              size="x-small"
              color="#00897B"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold fnm-currency-num"
            >
              <v-icon start size="11">mdi-package-variant</v-icon>
              {{ fmtQty(summary.total_boxes) }} {{ $t('pkg_stats_metric_boxes') }}
            </v-chip>
            <span class="text-caption text-medium-emphasis fnm-currency-num">
              {{ fmtInt(summary.package_rows_count) }} {{ $t('records') }}
            </span>
          </div>
        </template>
      </div>

      <!-- KPI 2: Total Packaging Cost -->
      <div class="pps-kpi-card pps-kpi--amber">
        <div class="pps-kpi-bar"></div>
        <div class="d-flex align-center justify-space-between mb-2 ga-2">
          <span class="pps-kpi-label">{{ $t('pkg_stats_total_cost') }}</span>
          <div class="pps-kpi-icon pps-kpi-icon--amber">
            <v-icon size="20" color="#F59E0B">mdi-cash-multiple</v-icon>
          </div>
        </div>
        <template v-if="loading">
          <div class="skel-bone mb-2" style="width: 78%; height: 28px; border-radius: 6px;"></div>
          <div class="skel-bone" style="width: 70%; height: 14px; border-radius: 4px;"></div>
        </template>
        <template v-else>
          <div class="pps-kpi-value fnm-currency-num pps-amber-text">
            {{ fmtMoney(summary.total_cost) }}
            <span class="pps-kpi-unit">{{ currency }}</span>
          </div>
          <div class="pps-kpi-sub">
            <v-icon size="13" color="#F59E0B" class="flex-shrink-0">mdi-chart-line</v-icon>
            <span class="text-truncate">
              {{ $t('pkg_stats_avg_per_production') }}:
              <strong class="fnm-currency-num">{{ fmtMoney(summary.avg_cost_per_production) }} {{ currency }}</strong>
            </span>
          </div>
        </template>
      </div>

      <!-- KPI 3: Top Packaging Consumer (Highlighted #00897B Executive Spotlight Card) -->
      <v-tooltip
        :disabled="loading || !summary.top_partner"
        :text="$t('pkg_stats_filter_by_partner')"
        location="top"
      >
        <template #activator="{ props: topTipProps }">
          <div
            v-bind="topTipProps"
            class="pps-kpi-card pps-kpi--spotlight"
            :class="{ 'pps-kpi--clickable': !loading && Boolean(summary.top_partner) }"
            @click="!loading && summary.top_partner && applyQuickPartnerFilter(summary.top_partner)"
          >
            <div class="pps-kpi-bar"></div>
            <div class="d-flex align-center justify-space-between mb-2 ga-2">
              <span class="pps-kpi-label pps-kpi-label--spotlight">
                {{ $t('pkg_stats_top_consumer') }}
              </span>
              <div class="pps-kpi-icon pps-kpi-icon--crown">
                <v-icon size="20" color="#F59E0B">mdi-crown</v-icon>
              </div>
            </div>
            <template v-if="loading">
              <div class="d-flex align-center ga-2 mb-2">
                <div class="skel-bone" style="width: 62%; height: 22px; border-radius: 6px;"></div>
                <div class="skel-bone skel-pill" style="width: 56px; height: 20px;"></div>
              </div>
              <div class="d-flex align-center ga-2">
                <div class="skel-bone" style="width: 48%; height: 14px; border-radius: 4px;"></div>
                <div class="skel-bone skel-pill" style="width: 42px; height: 18px;"></div>
              </div>
            </template>
            <template v-else-if="summary.top_partner">
              <div class="d-flex align-center justify-space-between ga-2 mb-1">
                <span
                  class="pps-kpi-entity text-truncate"
                  :title="resolvePartnerDisplayName(summary.top_partner)"
                >
                  {{ resolvePartnerDisplayName(summary.top_partner) }}
                </span>
                <v-chip
                  size="x-small"
                  :color="partnerRoleColor(summary.top_partner.partner_type)"
                  variant="tonal"
                  rounded="pill"
                  class="font-weight-bold flex-shrink-0"
                >
                  {{ partnerRoleLabel(summary.top_partner.partner_type) }}
                </v-chip>
              </div>
              <div class="pps-kpi-sub">
                <strong class="fnm-currency-num" style="color: #00897B;">
                  {{ fmtQty(summary.top_partner.total_consumed_quantity) }} {{ $t('packaging_units_unit') }}
                </strong>
                <v-chip
                  size="x-small"
                  color="#00897B"
                  variant="flat"
                  rounded="pill"
                  class="text-white font-weight-bold fnm-currency-num px-2"
                  style="height: 18px; font-size: 10px;"
                >
                  {{ fmtPct(summary.top_partner.share_quantity_pct) }}%
                </v-chip>
                <span class="text-caption text-medium-emphasis fnm-currency-num text-truncate">
                  {{ fmtMoney(summary.top_partner.total_cost) }} {{ currency }}
                </span>
              </div>
            </template>
            <template v-else>
              <div class="pps-kpi-empty">—</div>
              <div class="pps-kpi-sub">{{ $t('no_data_available') }}</div>
            </template>
          </div>
        </template>
      </v-tooltip>

      <!-- KPI 4: Top Packaging Article -->
      <div class="pps-kpi-card pps-kpi--cyan">
        <div class="pps-kpi-bar"></div>
        <div class="d-flex align-center justify-space-between mb-2 ga-2">
          <span class="pps-kpi-label">{{ $t('pkg_stats_top_article') }}</span>
          <div class="pps-kpi-icon pps-kpi-icon--cyan">
            <v-icon size="20" color="#00838F">mdi-cube-outline</v-icon>
          </div>
        </div>
        <template v-if="loading">
          <div class="d-flex align-center ga-2 mb-2">
            <div class="skel-bone" style="width: 66%; height: 22px; border-radius: 6px;"></div>
            <div class="skel-bone skel-pill" style="width: 52px; height: 20px;"></div>
          </div>
          <div class="d-flex align-center ga-2">
            <div class="skel-bone" style="width: 52%; height: 14px; border-radius: 4px;"></div>
            <div class="skel-bone skel-pill" style="width: 42px; height: 18px;"></div>
          </div>
        </template>
        <template v-else-if="summary.top_package_type">
          <div class="d-flex align-center justify-space-between ga-2 mb-1">
            <span
              class="pps-kpi-entity text-truncate"
              :title="localizePackageType(summary.top_package_type)"
            >
              {{ localizePackageType(summary.top_package_type) }}
            </span>
            <v-chip
              v-if="summary.top_package_type.type_emballage"
              size="x-small"
              color="#546E7A"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold flex-shrink-0"
            >
              {{ summary.top_package_type.type_emballage }}
            </v-chip>
          </div>
          <div class="pps-kpi-sub">
            <strong class="fnm-currency-num" style="color: #00838F;">
              {{ fmtQty(summary.top_package_type.total_consumed_quantity) }} {{ $t('packaging_units_unit') }}
            </strong>
            <v-chip
              size="x-small"
              color="#00838F"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold fnm-currency-num px-2"
              style="height: 18px; font-size: 10px;"
            >
              {{ fmtPct(summary.top_package_type.share_quantity_pct) }}%
            </v-chip>
          </div>
        </template>
        <template v-else>
          <div class="pps-kpi-empty">—</div>
          <div class="pps-kpi-sub">{{ $t('no_data_available') }}</div>
        </template>
      </div>

      <!-- KPI 5: Productions & Active Partners -->
      <div class="pps-kpi-card pps-kpi--slate">
        <div class="pps-kpi-bar"></div>
        <div class="d-flex align-center justify-space-between mb-2 ga-2">
          <span class="pps-kpi-label">{{ $t('pkg_stats_productions_count') }} & {{ $t('pkg_stats_distinct_partners') }}</span>
          <div class="pps-kpi-icon pps-kpi-icon--slate">
            <v-icon size="20" color="#546E7A">mdi-factory</v-icon>
          </div>
        </div>
        <template v-if="loading">
          <div class="d-flex align-center ga-2 mb-2">
            <div class="skel-bone" style="width: 44%; height: 28px; border-radius: 6px;"></div>
            <div class="skel-bone skel-pill" style="width: 78px; height: 20px;"></div>
          </div>
          <div class="skel-bone" style="width: 74%; height: 14px; border-radius: 4px;"></div>
        </template>
        <template v-else>
          <div class="d-flex align-center ga-2 mb-1">
            <span class="pps-kpi-value fnm-currency-num mb-0">
              {{ fmtInt(summary.productions_count) }}
            </span>
            <v-chip
              size="x-small"
              color="#546E7A"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold fnm-currency-num"
            >
              <v-icon start size="11">mdi-account-multiple</v-icon>
              {{ fmtInt(summary.distinct_partners_count) }} {{ $t('pkg_stats_distinct_partners') }}
            </v-chip>
          </div>
          <div class="pps-kpi-sub">
            <v-icon size="13" color="#546E7A" class="flex-shrink-0">mdi-speedometer</v-icon>
            <span class="text-truncate">
              {{ $t('pkg_stats_avg_per_production') }}:
              <strong class="fnm-currency-num">{{ fmtQty(summary.avg_consumed_per_production) }} {{ $t('packaging_units_unit') }}</strong>
            </span>
          </div>
        </template>
      </div>
    </div>

    <!-- ===================================================================== -->
    <!-- 3. MULTI-CHART ANALYTICS GRID (EXACT-HEIGHT .skel-bone, ZERO CLS)     -->
    <!-- ===================================================================== -->

    <!-- ROW 1: Top Partners Over Time (7 cols) + Consumption Trend Dual-Axis (5 cols) -->
    <v-row dense class="mb-4">
      <!-- Chart 1: Top Providers & Clients Over Time -->
      <v-col cols="12" lg="7">
        <v-card class="pps-card h-100" elevation="0">
          <v-card-title class="d-flex align-center justify-space-between pa-4 pb-2 flex-wrap ga-2">
            <div class="d-flex align-center ga-2 min-width-0">
              <div class="pps-section-dot" style="background: #00897B;"></div>
              <v-icon color="#00897B" size="20">mdi-account-group-outline</v-icon>
              <span class="text-subtitle-2 font-weight-bold text-truncate">
                {{ $t('pkg_stats_top_partners_over_time') }}
              </span>
              <v-chip
                size="x-small"
                color="#00897B"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold"
              >
                {{ activeMetricLabel }}
              </v-chip>
            </div>

            <SegmentedPillToggle
              v-model="partnerTrendChartType"
              :items="partnerTrendTypeItems"
              color="#00897B"
              size="x-small"
            />
          </v-card-title>

          <v-card-text class="pa-4 pt-2">
            <!-- Exact 340px Skeleton -->
            <div
              v-if="loading"
              class="d-flex flex-column justify-space-between"
              style="height: 340px; padding: 14px 10px 8px;"
            >
              <div class="d-flex align-end justify-space-between ga-2" style="height: 264px; width: 100%;">
                <div
                  v-for="b in 12"
                  :key="'pps-pt-skel-' + b"
                  class="skel-bone"
                  :style="{
                    width: '6%',
                    height: (28 + (b * 17) % 62) + '%',
                    borderRadius: '5px 5px 0 0',
                  }"
                ></div>
              </div>
              <div class="d-flex justify-space-between mt-3">
                <div
                  v-for="t in 6"
                  :key="'pps-pt-lbl-' + t"
                  class="skel-bone"
                  style="width: 44px; height: 10px; border-radius: 4px;"
                ></div>
              </div>
              <div class="d-flex justify-center ga-3 mt-2">
                <div
                  v-for="lg in 4"
                  :key="'pps-pt-leg-' + lg"
                  class="skel-bone skel-pill"
                  style="width: 68px; height: 12px;"
                ></div>
              </div>
            </div>

            <div v-else-if="hasPartnerTimeSeries">
              <apexchart
                :key="`partner-trend-${partnerTrendChartType}-${chartMetric}-${granularity}-${isDark}`"
                :type="partnerTrendChartType"
                height="340"
                :options="partnerTimeSeriesOptions"
                :series="partnerTimeSeriesSeries"
              />
            </div>

            <div v-else class="pps-chart-empty" style="height: 340px;">
              <v-icon size="46" color="#00897B" style="opacity: 0.35;">mdi-chart-areaspline</v-icon>
              <div class="mt-2 text-body-2 font-weight-medium text-medium-emphasis">
                {{ $t('pkg_stats_no_data') }}
              </div>
            </div>
          </v-card-text>
        </v-card>
      </v-col>

      <!-- Chart 2: Packaging Consumption Over Time (Dual-Axis Combo) -->
      <v-col cols="12" lg="5">
        <v-card class="pps-card h-100" elevation="0">
          <v-card-title class="d-flex align-center justify-space-between pa-4 pb-2 flex-wrap ga-2">
            <div class="d-flex align-center ga-2 min-width-0">
              <div class="pps-section-dot" style="background: #F59E0B;"></div>
              <v-icon color="#00897B" size="20">mdi-chart-timeline-variant</v-icon>
              <span class="text-subtitle-2 font-weight-bold text-truncate">
                {{ $t('pkg_stats_consumption_trend') }}
              </span>
            </div>

            <div class="d-flex align-center ga-2">
              <span class="pps-mini-legend">
                <span class="pps-mini-legend-dot" style="background: #00897B;"></span>
                {{ $t('pkg_stats_metric_units') }}
              </span>
              <span class="pps-mini-legend">
                <span class="pps-mini-legend-dot" style="background: #F59E0B;"></span>
                {{ $t('pkg_stats_metric_cost') }}
              </span>
            </div>
          </v-card-title>

          <v-card-text class="pa-4 pt-2">
            <!-- Exact 340px Skeleton -->
            <div
              v-if="loading"
              class="d-flex flex-column justify-space-between"
              style="height: 340px; padding: 14px 10px 8px;"
            >
              <div class="d-flex align-end justify-space-between ga-2" style="height: 274px; width: 100%;">
                <div
                  v-for="b in 10"
                  :key="'pps-tr-skel-' + b"
                  class="skel-bone"
                  :style="{
                    width: '7%',
                    height: (24 + (b * 23) % 66) + '%',
                    borderRadius: '5px 5px 0 0',
                  }"
                ></div>
              </div>
              <div class="d-flex justify-space-between mt-3">
                <div
                  v-for="t in 5"
                  :key="'pps-tr-lbl-' + t"
                  class="skel-bone"
                  style="width: 46px; height: 10px; border-radius: 4px;"
                ></div>
              </div>
            </div>

            <div v-else-if="hasTotalsTimeSeries">
              <apexchart
                :key="`combo-trend-${granularity}-${isDark}-${currency}`"
                type="line"
                height="340"
                :options="consumptionComboOptions"
                :series="consumptionComboSeries"
              />
            </div>

            <div v-else class="pps-chart-empty" style="height: 340px;">
              <v-icon size="46" color="#00897B" style="opacity: 0.35;">mdi-chart-bar</v-icon>
              <div class="mt-2 text-body-2 font-weight-medium text-medium-emphasis">
                {{ $t('pkg_stats_no_data') }}
              </div>
            </div>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <!-- ROW 2: Provider & Client Ranking (6 cols) + Articles / Warehouses Breakdown (6 cols) -->
    <v-row dense class="mb-4">
      <!-- Chart 3: Provider & Client Consumption Ranking (Chart / Podium Toggle) -->
      <v-col cols="12" lg="6">
        <v-card class="pps-card h-100" elevation="0">
          <v-card-title class="d-flex align-center justify-space-between pa-4 pb-2 flex-wrap ga-2">
            <div class="d-flex align-center ga-2 min-width-0">
              <v-icon color="#00897B" size="20">mdi-trophy-outline</v-icon>
              <span class="text-subtitle-2 font-weight-bold text-truncate">
                {{ $t('pkg_stats_partner_ranking') }}
              </span>
              <v-chip
                size="x-small"
                color="#00897B"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold fnm-currency-num"
              >
                {{ partnerRankings.length }}
              </v-chip>
            </div>

            <SegmentedPillToggle
              v-model="partnerRankViewMode"
              :items="partnerRankViewItems"
              color="#00897B"
              size="x-small"
            />
          </v-card-title>

          <v-card-text class="pa-4 pt-2">
            <!-- Exact 320px Skeleton -->
            <template v-if="loading">
              <div
                v-if="partnerRankViewMode === 'ranking'"
                class="d-flex flex-column ga-3"
                style="height: 320px; overflow: hidden;"
              >
                <div
                  v-for="i in 5"
                  :key="'pps-rk-list-skel-' + i"
                  class="pps-podium-item"
                >
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="d-flex align-center ga-2">
                      <div class="skel-bone" style="width: 28px; height: 20px; border-radius: 6px;"></div>
                      <div class="skel-bone" :style="{ width: (100 + (i * 21) % 60) + 'px', height: '14px' }"></div>
                      <div class="skel-bone skel-pill" style="width: 56px; height: 18px;"></div>
                    </div>
                    <div class="skel-bone" style="width: 82px; height: 14px;"></div>
                  </div>
                  <div class="skel-bone skel-pill mt-2" style="width: 100%; height: 6px;"></div>
                </div>
              </div>
              <div
                v-else
                class="d-flex flex-column justify-space-between"
                style="height: 320px; padding: 10px 8px;"
              >
                <div
                  v-for="b in 7"
                  :key="'pps-rk-bar-skel-' + b"
                  class="d-flex align-center ga-3"
                >
                  <div class="skel-bone flex-shrink-0" style="width: 86px; height: 12px; border-radius: 4px;"></div>
                  <div
                    class="skel-bone"
                    :style="{ width: (88 - b * 9) + '%', height: '20px', borderRadius: '0 6px 6px 0' }"
                  ></div>
                </div>
              </div>
            </template>

            <template v-else-if="partnerRankings.length > 0">
              <!-- Horizontal Bar Chart View -->
              <div v-if="partnerRankViewMode === 'chart'">
                <apexchart
                  :key="`partner-rank-bar-${chartMetric}-${isDark}`"
                  type="bar"
                  height="320"
                  :options="partnerRankingBarOptions"
                  :series="partnerRankingBarSeries"
                />
              </div>

              <!-- Executive Podium Ranking List View -->
              <div v-else class="pps-podium-list">
                <div
                  v-for="(partner, idx) in topRankedPartners"
                  :key="partner.partner_key || idx"
                  class="pps-podium-item pps-podium-item--interactive"
                  :class="{
                    'pps-podium-item--active': isPartnerCurrentlyFiltered(partner),
                  }"
                  @click="applyQuickPartnerFilter(partner)"
                >
                  <div class="d-flex align-center justify-space-between ga-2 mb-1 flex-wrap">
                    <div class="d-flex align-center ga-2 min-width-0">
                      <span class="pps-medal-badge" :class="medalClass(partner.rank || (idx + 1))">
                        <v-icon
                          v-if="(partner.rank || (idx + 1)) <= 3"
                          size="12"
                          class="mr-1"
                        >
                          {{ (partner.rank || (idx + 1)) === 1 ? 'mdi-crown' : 'mdi-medal-outline' }}
                        </v-icon>
                        #{{ partner.rank || (idx + 1) }}
                      </span>

                      <span
                        class="font-weight-bold text-body-2 text-truncate"
                        :title="resolvePartnerDisplayName(partner)"
                      >
                        {{ resolvePartnerDisplayName(partner) }}
                      </span>

                      <v-chip
                        size="x-small"
                        :color="partnerRoleColor(partner.partner_type)"
                        variant="tonal"
                        rounded="pill"
                        class="font-weight-bold flex-shrink-0"
                      >
                        {{ partnerRoleLabel(partner.partner_type) }}
                      </v-chip>
                    </div>

                    <div class="d-flex align-center ga-2 flex-shrink-0">
                      <span
                        class="font-weight-bold text-body-2 fnm-currency-num"
                        :style="{ color: chartMetric === 'cost' ? '#F59E0B' : '#00897B' }"
                      >
                        <template v-if="chartMetric === 'cost'">
                          {{ fmtMoney(partner.total_cost) }} {{ currency }}
                        </template>
                        <template v-else>
                          {{ fmtQty(partner.total_consumed_quantity) }} {{ $t('packaging_units_unit') }}
                        </template>
                      </span>
                      <v-chip
                        size="x-small"
                        color="#00897B"
                        variant="tonal"
                        rounded="pill"
                        class="font-weight-bold fnm-currency-num"
                      >
                        {{ fmtPct(partnerShareForMetric(partner)) }}%
                      </v-chip>
                    </div>
                  </div>

                  <v-progress-linear
                    :model-value="Math.min(100, Number(partnerShareForMetric(partner) || 0))"
                    :color="partnerRoleColor(partner.partner_type)"
                    height="6"
                    rounded
                    class="mb-1"
                  />

                  <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
                    <div class="d-flex align-center flex-wrap ga-1">
                      <v-chip
                        v-for="art in (partner.top_package_types || []).slice(0, 3)"
                        :key="`${partner.partner_key}-${art.package_type_id}`"
                        size="x-small"
                        color="#546E7A"
                        variant="outlined"
                        rounded="pill"
                        class="pps-article-mini-chip"
                      >
                        {{ localizePackageType(art) }} · {{ fmtQty(art.consumed_quantity) }}
                      </v-chip>
                    </div>
                    <span class="text-caption text-medium-emphasis fnm-currency-num">
                      {{ fmtInt(partner.productions_count) }} {{ $t('pkg_stats_productions_count') }}
                      <template v-if="chartMetric === 'units'">
                        · {{ fmtMoney(partner.total_cost) }} {{ currency }}
                      </template>
                      <template v-else>
                        · {{ fmtQty(partner.total_consumed_quantity) }} {{ $t('packaging_units_unit') }}
                      </template>
                    </span>
                  </div>
                </div>
              </div>
            </template>

            <div v-else class="pps-chart-empty" style="height: 320px;">
              <v-icon size="44" color="#00897B" style="opacity: 0.35;">mdi-trophy-outline</v-icon>
              <div class="mt-2 text-body-2 font-weight-medium text-medium-emphasis">
                {{ $t('pkg_stats_no_data') }}
              </div>
            </div>
          </v-card-text>
        </v-card>
      </v-col>

      <!-- Chart 4: Packaging Articles Donut / Warehouses Horizontal Bar -->
      <v-col cols="12" lg="6">
        <v-card class="pps-card h-100" elevation="0">
          <v-card-title class="d-flex align-center justify-space-between pa-4 pb-2 flex-wrap ga-2">
            <div class="d-flex align-center ga-2 min-width-0">
              <v-icon color="#00897B" size="20">
                {{ breakdownMode === 'articles' ? 'mdi-chart-donut' : 'mdi-warehouse' }}
              </v-icon>
              <span class="text-subtitle-2 font-weight-bold text-truncate">
                {{ breakdownMode === 'articles' ? $t('pkg_stats_article_breakdown') : $t('pkg_stats_warehouse_breakdown') }}
              </span>
              <v-chip
                size="x-small"
                color="#00897B"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold fnm-currency-num"
              >
                {{ breakdownMode === 'articles' ? packageTypeBreakdown.length : warehouseBreakdown.length }}
              </v-chip>
            </div>

            <SegmentedPillToggle
              v-model="breakdownMode"
              :items="breakdownModeItems"
              color="#00897B"
              size="x-small"
            />
          </v-card-title>

          <v-card-text class="pa-4 pt-2">
            <!-- Exact 320px Skeleton -->
            <template v-if="loading">
              <div
                v-if="breakdownMode === 'articles'"
                class="d-flex align-center justify-center flex-wrap ga-6"
                style="height: 320px;"
              >
                <div class="pps-donut-skel">
                  <div class="skel-bone skel-circle" style="width: 196px; height: 196px;"></div>
                  <div class="pps-donut-skel-hole"></div>
                </div>
                <div class="d-flex flex-column ga-3" style="min-width: 150px;">
                  <div
                    v-for="l in 5"
                    :key="'pps-dn-leg-' + l"
                    class="d-flex align-center ga-2"
                  >
                    <div class="skel-bone skel-circle" style="width: 12px; height: 12px;"></div>
                    <div class="skel-bone" :style="{ width: (84 + (l * 13) % 50) + 'px', height: '12px' }"></div>
                  </div>
                </div>
              </div>
              <div
                v-else
                class="d-flex flex-column justify-space-between"
                style="height: 320px; padding: 10px 8px;"
              >
                <div
                  v-for="b in 6"
                  :key="'pps-wh-skel-' + b"
                  class="d-flex align-center ga-3"
                >
                  <div class="skel-bone flex-shrink-0" style="width: 96px; height: 12px; border-radius: 4px;"></div>
                  <div
                    class="skel-bone"
                    :style="{ width: (86 - b * 10) + '%', height: '22px', borderRadius: '0 6px 6px 0' }"
                  ></div>
                </div>
              </div>
            </template>

            <!-- Articles Donut View -->
            <template v-else-if="breakdownMode === 'articles'">
              <div v-if="hasArticlesDonutData">
                <apexchart
                  :key="`articles-donut-${chartMetric}-${isDark}-${currentLang}`"
                  type="donut"
                  height="320"
                  :options="articlesDonutOptions"
                  :series="articlesDonutSeries"
                />
              </div>
              <div v-else class="pps-chart-empty" style="height: 320px;">
                <v-icon size="44" color="#00897B" style="opacity: 0.35;">mdi-package-variant-closed</v-icon>
                <div class="mt-2 text-body-2 font-weight-medium text-medium-emphasis">
                  {{ $t('pkg_stats_no_data') }}
                </div>
              </div>
            </template>

            <!-- Warehouses Horizontal Bar View -->
            <template v-else>
              <div v-if="warehouseBreakdown.length > 0">
                <apexchart
                  :key="`warehouses-bar-${chartMetric}-${isDark}-${currentLang}`"
                  type="bar"
                  height="320"
                  :options="warehousesBarOptions"
                  :series="warehousesBarSeries"
                />
              </div>
              <div v-else class="pps-chart-empty" style="height: 320px;">
                <v-icon size="44" color="#00897B" style="opacity: 0.35;">mdi-warehouse</v-icon>
                <div class="mt-2 text-body-2 font-weight-medium text-medium-emphasis">
                  {{ $t('pkg_stats_no_data') }}
                </div>
              </div>
            </template>
          </v-card-text>
        </v-card>
      </v-col>
    </v-row>

    <!-- ===================================================================== -->
    <!-- 4. ZERO-PAGINATION <ErpDataTable> EXECUTIVE TABLES WORKSPACE          -->
    <!-- ===================================================================== -->
    <v-card class="pps-card mb-4" elevation="0">
      <v-card-text class="pa-4">
        <!-- Sub-Tab Switcher Header -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
          <SegmentedPillToggle
            v-model="activeTableTab"
            :items="tableTabItems"
            color="#00897B"
            size="small"
          />

          <div
            v-if="activeTableTab === 'ledger' && rowsTotalCount > ledgerRows.length"
            class="d-flex align-center ga-1 text-caption text-medium-emphasis fnm-currency-num"
          >
            <v-icon size="14" color="#00897B">mdi-information-outline</v-icon>
            <span>{{ fmtInt(ledgerRows.length) }} / {{ fmtInt(rowsTotalCount) }} {{ $t('records') }}</span>
          </div>
        </div>

        <!-- TABLE 1: Provider & Client Ranking Table (Expandable + Sticky Footer) -->
        <ErpDataTable
          v-if="activeTableTab === 'partners'"
          key="pps-table-partners"
          table-key="prod_pkg_stats_partners"
          item-key="partner_key"
          :items="partnerRankings"
          :headers="partnerTableHeaders"
          :loading="loading"
          color="#00897B"
          :title="$t('pkg_stats_partner_ranking')"
          :subtitle="formattedDateRangeLabel"
          icon="mdi-trophy-outline"
          export-filename="production_packaging_partner_ranking"
          :expandable="true"
          :show-footer="true"
          :external-filter-count="activeFilterCount"
          :get-column-value="getPartnerColumnValue"
          :get-sort-value="getPartnerSortValue"
          :get-export-value="getPartnerExportValue"
          empty-icon="mdi-account-group-outline"
          :empty-title="$t('pkg_stats_no_data')"
          @clear-filters="resetAllFilters"
        >
          <template #fullscreen-kpis="{ filteredItems }">
            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-package-variant-closed</v-icon>
              {{ fmtQty(sumField(filteredItems, 'total_consumed_quantity')) }} {{ $t('packaging_units_unit') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#F59E0B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-cash-multiple</v-icon>
              {{ fmtMoney(sumField(filteredItems, 'total_cost')) }} {{ currency }}
            </v-chip>
          </template>

          <!-- Rank Medal -->
          <template #[`item.rank`]="{ item, index }">
            <span class="pps-medal-badge" :class="medalClass(item.rank || (index + 1))">
              <v-icon v-if="(item.rank || (index + 1)) <= 3" size="12" class="mr-1">
                {{ (item.rank || (index + 1)) === 1 ? 'mdi-crown' : 'mdi-medal-outline' }}
              </v-icon>
              #{{ item.rank || (index + 1) }}
            </span>
          </template>

          <!-- Partner Name with Quick-Filter Button -->
          <template #[`item.partner_name`]="{ item }">
            <div class="d-flex align-center justify-space-between ga-1">
              <span
                class="font-weight-bold text-truncate"
                :title="resolvePartnerDisplayName(item)"
              >
                {{ resolvePartnerDisplayName(item) }}
              </span>
              <v-tooltip :text="$t('pkg_stats_filter_by_partner')" location="top">
                <template #activator="{ props: fpProps }">
                  <v-btn
                    v-bind="fpProps"
                    icon
                    size="22"
                    variant="text"
                    :color="isPartnerCurrentlyFiltered(item) ? '#00897B' : '#546E7A'"
                    class="flex-shrink-0"
                    @click.stop="applyQuickPartnerFilter(item)"
                  >
                    <v-icon size="14">
                      {{ isPartnerCurrentlyFiltered(item) ? 'mdi-filter-check' : 'mdi-filter-plus-outline' }}
                    </v-icon>
                  </v-btn>
                </template>
              </v-tooltip>
            </div>
          </template>

          <!-- Partner Role Chip -->
          <template #[`item.partner_type`]="{ item }">
            <v-chip
              size="x-small"
              :color="partnerRoleColor(item.partner_type)"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold"
            >
              <v-icon start size="12">{{ partnerRoleIcon(item.partner_type) }}</v-icon>
              {{ partnerRoleLabel(item.partner_type) }}
            </v-chip>
          </template>

          <!-- Productions Count -->
          <template #[`item.productions_count`]="{ item }">
            <v-chip
              size="x-small"
              color="#546E7A"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold fnm-currency-num"
            >
              {{ fmtInt(item.productions_count) }}
            </v-chip>
          </template>

          <!-- Total Boxes -->
          <template #[`item.total_boxes`]="{ item }">
            <span class="fnm-currency-num font-weight-medium">{{ fmtQty(item.total_boxes) }}</span>
          </template>

          <!-- Consumed Qty -->
          <template #[`item.total_consumed_quantity`]="{ item }">
            <span class="fnm-currency-num font-weight-bold" style="color: #00897B;">
              {{ fmtQty(item.total_consumed_quantity) }}
              <small class="opacity-75">{{ $t('packaging_units_unit') }}</small>
            </span>
          </template>

          <!-- Avg / Production -->
          <template #[`item.avg_consumed_per_production`]="{ item }">
            <span class="fnm-currency-num text-medium-emphasis">
              {{ fmtQty(item.avg_consumed_per_production) }}
            </span>
          </template>

          <!-- Total Cost -->
          <template #[`item.total_cost`]="{ item }">
            <span class="fnm-currency-num font-weight-bold pps-amber-text">
              {{ fmtMoney(item.total_cost) }} <small>{{ currency }}</small>
            </span>
          </template>

          <!-- Share % with Visual Progress Bar -->
          <template #[`item.share_quantity_pct`]="{ item }">
            <div class="d-flex align-center ga-2">
              <v-progress-linear
                :model-value="Math.min(100, Number(item.share_quantity_pct || 0))"
                :color="partnerRoleColor(item.partner_type)"
                height="6"
                rounded
                style="min-width: 58px;"
              />
              <span class="text-caption font-weight-bold fnm-currency-num" style="min-width: 42px;">
                {{ fmtPct(item.share_quantity_pct) }}%
              </span>
            </div>
          </template>

          <!-- Top Packaging Used Chips -->
          <template #[`item.top_package_types`]="{ item }">
            <div class="d-flex align-center ga-1 flex-nowrap overflow-hidden">
              <v-chip
                v-for="art in (item.top_package_types || []).slice(0, 2)"
                :key="`${item.partner_key}-col-${art.package_type_id}`"
                size="x-small"
                color="#00897B"
                variant="tonal"
                rounded="pill"
                class="font-weight-medium flex-shrink-0"
              >
                {{ localizePackageType(art) }}
              </v-chip>
              <v-chip
                v-if="(item.top_package_types || []).length > 2"
                size="x-small"
                color="#546E7A"
                variant="outlined"
                rounded="pill"
                class="font-weight-bold flex-shrink-0"
              >
                +{{ item.top_package_types.length - 2 }}
              </v-chip>
              <span v-if="!(item.top_package_types || []).length" class="text-medium-emphasis">—</span>
            </div>
          </template>

          <!-- Active Period -->
          <template #[`item.active_period`]="{ item }">
            <span v-if="item.first_date || item.last_date" class="text-caption fnm-currency-num text-medium-emphasis">
              {{ formatDisplayDate(item.first_date) }}
              <template v-if="item.last_date && item.last_date !== item.first_date">
                → {{ formatDisplayDate(item.last_date) }}
              </template>
            </span>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <!-- Expanded Row: Partner Top Packaging Articles + Period Timeline -->
          <template #expanded-row="{ item }">
            <div class="pps-expand-panel">
              <v-row dense>
                <!-- Left: Top Packaging Articles Breakdown -->
                <v-col cols="12" md="6">
                  <div class="pps-expand-box h-100">
                    <div class="d-flex align-center justify-space-between mb-2">
                      <div class="d-flex align-center ga-2">
                        <v-icon size="16" color="#00897B">mdi-package-variant-closed</v-icon>
                        <span class="text-caption font-weight-bold text-uppercase" style="color: #00897B;">
                          {{ $t('pkg_stats_top_articles_used') }}
                        </span>
                      </div>
                      <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
                        {{ (item.top_package_types || []).length }}
                      </v-chip>
                    </div>

                    <div v-if="(item.top_package_types || []).length > 0" class="d-flex flex-column ga-2">
                      <div
                        v-for="art in item.top_package_types"
                        :key="`${item.partner_key}-exp-art-${art.package_type_id}`"
                        class="pps-expand-article-row"
                      >
                        <div class="d-flex align-center justify-space-between ga-2 mb-1">
                          <span class="text-caption font-weight-bold text-truncate">
                            {{ localizePackageType(art) }}
                          </span>
                          <div class="d-flex align-center ga-2 flex-shrink-0 fnm-currency-num text-caption">
                            <strong style="color: #00897B;">
                              {{ fmtQty(art.consumed_quantity) }} {{ $t('packaging_units_unit') }}
                            </strong>
                            <span class="text-medium-emphasis">
                              ({{ fmtMoney(art.total_cost) }} {{ currency }})
                            </span>
                          </div>
                        </div>
                        <v-progress-linear
                          :model-value="partnerArticlePct(art, item)"
                          color="#00897B"
                          height="5"
                          rounded
                        />
                      </div>
                    </div>
                    <div v-else class="text-caption text-medium-emphasis py-3 text-center">
                      {{ $t('no_data_available') }}
                    </div>
                  </div>
                </v-col>

                <!-- Right: Period-by-Period Consumption Timeline -->
                <v-col cols="12" md="6">
                  <div class="pps-expand-box h-100">
                    <div class="d-flex align-center justify-space-between mb-2">
                      <div class="d-flex align-center ga-2">
                        <v-icon size="16" color="#00897B">mdi-chart-timeline-variant</v-icon>
                        <span class="text-caption font-weight-bold text-uppercase" style="color: #00897B;">
                          {{ $t('pkg_stats_period_timeline') }}
                        </span>
                      </div>
                      <v-chip size="x-small" color="#546E7A" variant="tonal" class="font-weight-bold fnm-currency-num">
                        {{ (item.period_trend || []).length }}
                      </v-chip>
                    </div>

                    <div v-if="(item.period_trend || []).length > 0" class="pps-timeline-bars">
                      <div
                        v-for="pt in item.period_trend"
                        :key="`${item.partner_key}-pt-${pt.period}`"
                        class="pps-timeline-row"
                      >
                        <span class="pps-timeline-period fnm-currency-num">{{ pt.period }}</span>
                        <div class="pps-timeline-track">
                          <div
                            class="pps-timeline-fill"
                            :style="{
                              width: partnerPeriodPct(pt, item) + '%',
                              background: partnerRoleColor(item.partner_type),
                            }"
                          ></div>
                        </div>
                        <span class="pps-timeline-val fnm-currency-num">
                          <strong>{{ fmtQty(pt.consumed_quantity) }}</strong>
                          <small class="text-medium-emphasis ml-1">({{ fmtMoney(pt.total_cost) }} {{ currency }})</small>
                        </span>
                      </div>
                    </div>
                    <div v-else class="text-caption text-medium-emphasis py-3 text-center">
                      {{ $t('no_data_available') }}
                    </div>
                  </div>
                </v-col>
              </v-row>
            </div>
          </template>

          <!-- Sticky Production Totals Footer -->
          <template #footer="{ headers, items, pinStyles }">
            <tr class="erp-tfoot--production">
              <td
                v-for="h in headers"
                :key="'pps-pfoot-' + h.key"
                class="erp-dt-td font-weight-bold"
                :class="[
                  h.align === 'end' ? 'text-end' : h.align === 'start' ? 'text-start' : 'text-center',
                  {
                    'pps-tfoot-td': h.key !== 'expand',
                    'erp-dt-col-pin erp-tfoot-pin': Boolean(h.fixed || pinStyles[h.key]?.left !== undefined || pinStyles[h.key]?.right !== undefined),
                  },
                ]"
                :style="pinStyles[h.key]"
              >
                <span v-if="h.key === 'expand'" class="erp-tfoot-sigma-badge" :title="$t('table_totals_summary')">Σ</span>
                <div v-else-if="h.key === 'partner_name'" class="erp-tfoot-summary-tag">
                  <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                  <span class="erp-tfoot-summary-tag__count">{{ items.length }}</span>
                </div>
                <div v-else-if="h.key === 'productions_count'" class="erp-tfoot-metric">
                  <span class="erp-tfoot-metric__val">{{ fmtInt(sumField(items, 'productions_count')) }}</span>
                </div>
                <div v-else-if="h.key === 'total_boxes'" class="erp-tfoot-metric">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtQty(sumField(items, 'total_boxes')) }}</span>
                </div>
                <div v-else-if="h.key === 'total_consumed_quantity'" class="erp-tfoot-metric erp-tfoot-metric--primary">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtQty(sumField(items, 'total_consumed_quantity')) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ $t('packaging_units_unit') }}</span>
                </div>
                <div v-else-if="h.key === 'total_cost'" class="erp-tfoot-metric erp-tfoot-metric--money">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtMoney(sumField(items, 'total_cost')) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ currency }}</span>
                </div>
                <div v-else-if="h.key === 'share_quantity_pct'" class="erp-tfoot-metric">
                  <span class="erp-tfoot-metric__val">{{ fmtPct(sumField(items, 'share_quantity_pct')) }}%</span>
                </div>
              </td>
            </tr>
          </template>
        </ErpDataTable>

        <!-- TABLE 2: Packaging Articles Breakdown Table -->
        <ErpDataTable
          v-else-if="activeTableTab === 'articles'"
          key="pps-table-articles"
          table-key="prod_pkg_stats_articles"
          item-key="package_type_id"
          :items="packageTypeBreakdown"
          :headers="articleTableHeaders"
          :loading="loading"
          color="#00897B"
          :title="$t('pkg_stats_article_breakdown')"
          :subtitle="formattedDateRangeLabel"
          icon="mdi-package-variant-closed"
          export-filename="production_packaging_articles_breakdown"
          :show-footer="true"
          :external-filter-count="activeFilterCount"
          :get-column-value="getArticleColumnValue"
          :get-sort-value="getArticleSortValue"
          :get-export-value="getArticleExportValue"
          empty-icon="mdi-package-variant-closed"
          :empty-title="$t('pkg_stats_no_data')"
          @clear-filters="resetAllFilters"
        >
          <template #fullscreen-kpis="{ filteredItems }">
            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-package-variant-closed</v-icon>
              {{ fmtQty(sumField(filteredItems, 'total_consumed_quantity')) }} {{ $t('packaging_units_unit') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#F59E0B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-cash-multiple</v-icon>
              {{ fmtMoney(sumField(filteredItems, 'total_cost')) }} {{ currency }}
            </v-chip>
          </template>

          <template #[`item.package_type_name`]="{ item }">
            <div class="d-flex align-center ga-2">
              <v-icon size="15" color="#00897B" class="flex-shrink-0">mdi-package-variant-closed</v-icon>
              <span class="font-weight-bold text-truncate" :title="localizePackageType(item)">
                {{ localizePackageType(item) }}
              </span>
              <span v-if="item.size" class="text-caption text-medium-emphasis flex-shrink-0">
                ({{ item.size }})
              </span>
            </div>
          </template>

          <template #[`item.type_emballage`]="{ item }">
            <v-chip
              v-if="item.type_emballage"
              size="x-small"
              color="#546E7A"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold"
            >
              {{ item.type_emballage }}
            </v-chip>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <template #[`item.productions_count`]="{ item }">
            <v-chip size="x-small" color="#546E7A" variant="tonal" rounded="pill" class="font-weight-bold fnm-currency-num">
              {{ fmtInt(item.productions_count) }}
            </v-chip>
          </template>

          <template #[`item.total_boxes`]="{ item }">
            <span class="fnm-currency-num font-weight-medium">{{ fmtQty(item.total_boxes) }}</span>
          </template>

          <template #[`item.total_consumed_quantity`]="{ item }">
            <span class="fnm-currency-num font-weight-bold" style="color: #00897B;">
              {{ fmtQty(item.total_consumed_quantity) }}
              <small class="opacity-75">{{ $t('packaging_units_unit') }}</small>
            </span>
          </template>

          <template #[`item.avg_unit_price`]="{ item }">
            <span class="fnm-currency-num text-medium-emphasis">
              {{ fmtMoney(item.avg_unit_price) }} <small>{{ currency }}</small>
            </span>
          </template>

          <template #[`item.total_cost`]="{ item }">
            <span class="fnm-currency-num font-weight-bold pps-amber-text">
              {{ fmtMoney(item.total_cost) }} <small>{{ currency }}</small>
            </span>
          </template>

          <template #[`item.share_quantity_pct`]="{ item }">
            <div class="d-flex align-center ga-2">
              <v-progress-linear
                :model-value="Math.min(100, Number(item.share_quantity_pct || 0))"
                color="#00897B"
                height="6"
                rounded
                style="min-width: 58px;"
              />
              <span class="text-caption font-weight-bold fnm-currency-num" style="min-width: 42px;">
                {{ fmtPct(item.share_quantity_pct) }}%
              </span>
            </div>
          </template>

          <template #[`item.top_partner_name`]="{ item }">
            <v-chip
              v-if="item.top_partner_name"
              size="x-small"
              :color="partnerRoleColor(item.top_partner_type)"
              variant="tonal"
              rounded="pill"
              class="font-weight-medium"
            >
              <v-icon start size="11" color="#F59E0B">mdi-crown</v-icon>
              {{ resolvePartnerDisplayName({ partner_type: item.top_partner_type, partner_name: item.top_partner_name }) }}
            </v-chip>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <!-- Sticky Production Totals Footer -->
          <template #footer="{ headers, items, pinStyles }">
            <tr class="erp-tfoot--production">
              <td
                v-for="h in headers"
                :key="'pps-afoot-' + h.key"
                class="erp-dt-td pps-tfoot-td font-weight-bold"
                :class="[
                  h.align === 'end' ? 'text-end' : h.align === 'start' ? 'text-start' : 'text-center',
                  { 'erp-dt-col-pin erp-tfoot-pin': Boolean(h.fixed || pinStyles[h.key]?.left !== undefined || pinStyles[h.key]?.right !== undefined) },
                ]"
                :style="pinStyles[h.key]"
              >
                <div v-if="h.key === 'package_type_name'" class="erp-tfoot-summary-tag">
                  <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                  <span class="erp-tfoot-summary-tag__count">{{ items.length }}</span>
                </div>
                <div v-else-if="h.key === 'total_boxes'" class="erp-tfoot-metric">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtQty(sumField(items, 'total_boxes')) }}</span>
                </div>
                <div v-else-if="h.key === 'total_consumed_quantity'" class="erp-tfoot-metric erp-tfoot-metric--primary">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtQty(sumField(items, 'total_consumed_quantity')) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ $t('packaging_units_unit') }}</span>
                </div>
                <div v-else-if="h.key === 'total_cost'" class="erp-tfoot-metric erp-tfoot-metric--money">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtMoney(sumField(items, 'total_cost')) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ currency }}</span>
                </div>
                <div v-else-if="h.key === 'share_quantity_pct'" class="erp-tfoot-metric">
                  <span class="erp-tfoot-metric__val">{{ fmtPct(sumField(items, 'share_quantity_pct')) }}%</span>
                </div>
              </td>
            </tr>
          </template>
        </ErpDataTable>

        <!-- TABLE 3: Detailed Consumption Ledger -->
        <ErpDataTable
          v-else
          key="pps-table-ledger"
          table-key="prod_pkg_stats_ledger"
          item-key="id"
          :items="ledgerRows"
          :headers="ledgerTableHeaders"
          :loading="loading"
          color="#00897B"
          :title="$t('pkg_stats_consumption_ledger')"
          :subtitle="formattedDateRangeLabel"
          icon="mdi-format-list-bulleted-square"
          export-filename="production_packaging_consumption_ledger"
          :show-footer="true"
          :actions-width="96"
          :total-records-count="rowsTotalCount || ledgerRows.length"
          :external-filter-count="activeFilterCount"
          :get-column-value="getLedgerColumnValue"
          :get-sort-value="getLedgerSortValue"
          :get-export-value="getLedgerExportValue"
          empty-icon="mdi-format-list-bulleted-square"
          :empty-title="$t('pkg_stats_no_data')"
          @clear-filters="resetAllFilters"
        >
          <template #fullscreen-kpis="{ filteredItems }">
            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-package-variant</v-icon>
              {{ fmtQty(sumField(filteredItems, 'nbr_box')) }} {{ $t('pkg_stats_metric_boxes') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-package-variant-closed</v-icon>
              {{ fmtQty(sumField(filteredItems, 'consumed_quantity')) }} {{ $t('packaging_units_unit') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#F59E0B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-cash-multiple</v-icon>
              {{ fmtMoney(sumField(filteredItems, 'total_cost')) }} {{ currency }}
            </v-chip>
          </template>

          <!-- Date -->
          <template #[`item.date`]="{ item }">
            <span class="text-caption font-weight-medium fnm-currency-num">
              {{ formatDisplayDate(item.date) }}
            </span>
          </template>

          <!-- Production # (Clickable chip navigating to view_production) -->
          <template #[`item.production_tracking_number`]="{ item }">
            <v-chip
              size="x-small"
              color="#00897B"
              variant="tonal"
              rounded="pill"
              class="font-weight-bold fnm-currency-num cursor-pointer"
              @click.stop="navigateToProduction(item.production_id)"
            >
              <v-icon start size="11">mdi-factory</v-icon>
              <span class="text-truncate" style="max-width: 96px;">
                {{ formatProductionBadge(item) }}
              </span>
              <v-icon end size="11">mdi-open-in-new</v-icon>
            </v-chip>
          </template>

          <!-- Category -->
          <template #[`item.production_category_name`]="{ item }">
            <v-chip
              v-if="item.production_category_name"
              size="x-small"
              color="#00695C"
              variant="outlined"
              rounded="pill"
              class="font-weight-medium"
            >
              {{ item.production_category_name }}
            </v-chip>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <!-- Partner with Role Chip -->
          <template #[`item.partner_name`]="{ item }">
            <div class="d-flex align-center ga-1 min-width-0">
              <v-chip
                size="x-small"
                :color="partnerRoleColor(item.partner_type)"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold flex-shrink-0"
                style="height: 18px; font-size: 9.5px; padding: 0 6px;"
              >
                {{ partnerRoleLabel(item.partner_type) }}
              </v-chip>
              <span class="font-weight-medium text-truncate" :title="resolvePartnerDisplayName(item)">
                {{ resolvePartnerDisplayName(item) }}
              </span>
            </div>
          </template>

          <!-- Packaging Article -->
          <template #[`item.package_type_name`]="{ item }">
            <div class="d-flex align-center ga-1 min-width-0">
              <span class="font-weight-bold text-truncate" :title="localizeLedgerPackageType(item)">
                {{ localizeLedgerPackageType(item) }}
              </span>
              <v-chip
                v-if="item.type_emballage"
                size="x-small"
                color="#546E7A"
                variant="outlined"
                rounded="pill"
                class="flex-shrink-0"
                style="height: 17px; font-size: 9.5px;"
              >
                {{ item.type_emballage }}
              </v-chip>
            </div>
          </template>

          <!-- Warehouse -->
          <template #[`item.warehouse_name`]="{ item }">
            <v-chip
              v-if="item.warehouse_name"
              size="x-small"
              color="#546E7A"
              variant="tonal"
              rounded="pill"
              class="font-weight-medium"
            >
              <v-icon start size="11">mdi-warehouse</v-icon>
              {{ item.warehouse_name }}
            </v-chip>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <!-- Boxes -->
          <template #[`item.nbr_box`]="{ item }">
            <span class="fnm-currency-num font-weight-medium">{{ fmtQty(item.nbr_box) }}</span>
          </template>

          <!-- Units / Box (4-decimal formatMultiplier) -->
          <template #[`item.multiplier`]="{ item }">
            <span class="fnm-currency-num text-medium-emphasis">{{ formatMultiplier(item.multiplier) }}</span>
          </template>

          <!-- Consumed Qty -->
          <template #[`item.consumed_quantity`]="{ item }">
            <span class="fnm-currency-num font-weight-bold" style="color: #00897B;">
              {{ fmtQty(item.consumed_quantity) }}
              <small class="opacity-75">{{ $t('packaging_units_unit') }}</small>
            </span>
          </template>

          <!-- Unit Price -->
          <template #[`item.unit_price`]="{ item }">
            <span class="fnm-currency-num text-medium-emphasis">
              {{ fmtMoney(item.unit_price) }} <small>{{ currency }}</small>
            </span>
          </template>

          <!-- Total Cost -->
          <template #[`item.total_cost`]="{ item }">
            <span class="fnm-currency-num font-weight-bold pps-amber-text">
              {{ fmtMoney(item.total_cost) }} <small>{{ currency }}</small>
            </span>
          </template>

          <!-- Notes -->
          <template #[`item.notes`]="{ item }">
            <span
              v-if="item.notes"
              class="text-caption text-medium-emphasis text-truncate d-inline-block"
              style="max-width: 155px;"
              :title="item.notes"
            >
              {{ item.notes }}
            </span>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <!-- Actions: View Production -->
          <template #[`item.actions`]="{ item }">
            <v-tooltip :text="$t('pkg_stats_view_production')" location="top">
              <template #activator="{ props: actProps }">
                <v-btn
                  v-bind="actProps"
                  icon
                  size="28"
                  variant="tonal"
                  color="#00897B"
                  @click.stop="navigateToProduction(item.production_id)"
                >
                  <v-icon size="15">mdi-eye-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </template>

          <!-- Sticky Production Totals Footer -->
          <template #footer="{ headers, items, pinStyles }">
            <tr class="erp-tfoot--production">
              <td
                v-for="h in headers"
                :key="'pps-lfoot-' + h.key"
                class="erp-dt-td font-weight-bold"
                :class="[
                  h.align === 'end' ? 'text-end' : h.align === 'start' ? 'text-start' : 'text-center',
                  {
                    'pps-tfoot-td': h.key !== 'actions',
                    'erp-dt-col-pin erp-tfoot-pin': Boolean(h.fixed || pinStyles[h.key]?.left !== undefined || pinStyles[h.key]?.right !== undefined),
                    'erp-dt-td-actions': h.key === 'actions',
                  },
                ]"
                :style="pinStyles[h.key]"
              >
                <div v-if="h.key === 'date'" class="erp-tfoot-summary-tag">
                  <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                  <span class="erp-tfoot-summary-tag__count">{{ items.length }}</span>
                </div>
                <div v-else-if="h.key === 'nbr_box'" class="erp-tfoot-metric">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtQty(sumField(items, 'nbr_box')) }}</span>
                </div>
                <div v-else-if="h.key === 'consumed_quantity'" class="erp-tfoot-metric erp-tfoot-metric--primary">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtQty(sumField(items, 'consumed_quantity')) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ $t('packaging_units_unit') }}</span>
                </div>
                <div v-else-if="h.key === 'total_cost'" class="erp-tfoot-metric erp-tfoot-metric--money">
                  <span class="erp-tfoot-metric__sig">Σ</span>
                  <span class="erp-tfoot-metric__val">{{ fmtMoney(sumField(items, 'total_cost')) }}</span>
                  <span class="erp-tfoot-metric__unit">{{ currency }}</span>
                </div>
              </td>
            </tr>
          </template>
        </ErpDataTable>
      </v-card-text>
    </v-card>

    <!-- ===================================================================== -->
    <!-- 5. SUMMARY SNACKBAR (Rule 5 & Real-Time WebSocket Sync)               -->
    <!-- ===================================================================== -->
    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="7000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="350"
      max-width="430"
      @update:model-value="onSnackbarModelUpdate"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        color="#00897B"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center mb-2">
        <v-icon :color="summarySnackbar.iconColor || '#00897B'" class="mr-2">
          {{ summarySnackbar.icon || 'mdi-sync' }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <v-divider color="#00897B" class="mb-2 opacity-25" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.message" class="text-caption text-medium-emphasis">
          {{ summarySnackbar.message }}
        </div>
        <div v-if="summarySnackbar.details" class="text-caption font-weight-medium">
          {{ summarySnackbar.details }}
        </div>
      </div>
      <template #actions>
        <v-btn
          variant="text"
          size="small"
          icon="mdi-close"
          @click="summarySnackbar.show = false"
        />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import axios from 'axios';
import VueApexCharts from 'vue3-apexcharts';
import mitt from '@/plugins/mitt';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplier } from '@/stores/Supplier';
import { useClient } from '@/stores/Client';
import { usePackageType } from '@/stores/PackageType';
import { useWarehouse } from '@/stores/Warehouse';
import { useProductionCategory } from '@/stores/ProductionCategory';
import {
  extractWsPayload,
  getWsReconnectSeq,
  hasMissedWsSince,
  normalizeYmd,
} from '@/utils/wsTablePatch.js';

const CHART_SERIES_PALETTE = [
  '#00897B',
  '#E65100',
  '#00838F',
  '#F59E0B',
  '#26A69A',
  '#546E7A',
  '#00695C',
  '#D84315',
  '#0097A7',
  '#78909C',
  '#4DB6AC',
  '#FB8C00',
];

const WS_RELEVANT_MODELS = new Set([
  'Production',
  'DetailProduction',
  'DetailProductionPackage',
  'PackageType',
  'PackageTypePrice',
  'Warehouse',
  'WarehouseBalance',
  'WarehouseBalanceOperation',
  'Supplier',
  'Client',
  'ProductionCategory',
]);

const DEFAULT_PRODUCTION_TYPES = [
  'intern',
  'extern',
  'standard',
  'sous_traitance',
  'guano',
];

function computePresetRange(preset) {
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  switch (preset) {
    case 'this_month':
      return [new Date(today.getFullYear(), today.getMonth(), 1), new Date(today)];
    case 'last_month':
      return [
        new Date(today.getFullYear(), today.getMonth() - 1, 1),
        new Date(today.getFullYear(), today.getMonth(), 0),
      ];
    case 'this_year':
      return [new Date(today.getFullYear(), 0, 1), new Date(today)];
    case 'last_year':
      return [
        new Date(today.getFullYear() - 1, 0, 1),
        new Date(today.getFullYear() - 1, 11, 31),
      ];
    case 'all_time':
      return [new Date(2000, 0, 1), new Date(today)];
    default:
      return [new Date(today.getFullYear(), 0, 1), new Date(today)];
  }
}

function emptyStatsPayload() {
  return {
    filters: {},
    filter_options: {
      suppliers: [],
      clients: [],
      package_types: [],
      warehouses: [],
      production_categories: [],
      production_types: [],
    },
    summary: {
      total_consumed_quantity: 0,
      total_boxes: 0,
      total_cost: 0,
      productions_count: 0,
      package_rows_count: 0,
      distinct_package_types_count: 0,
      distinct_partners_count: 0,
      avg_consumed_per_production: 0,
      avg_cost_per_production: 0,
      top_partner: null,
      top_package_type: null,
    },
    time_series: {
      periods: [],
      totals: [],
      by_partner: [],
      by_package_type: [],
    },
    partner_rankings: [],
    package_type_breakdown: [],
    warehouse_breakdown: [],
    rows: [],
    rows_total_count: 0,
  };
}

export default {
  name: 'ProductionPackagingStatistics',
  components: {
    apexchart: VueApexCharts,
    ErpDataTable,
    SegmentedPillToggle,
  },
  data() {
    const [initialStart, initialEnd] = computePresetRange('this_year');
    return {
      loading: false,
      loadError: '',
      stats: emptyStatsPayload(),

      // Period & Lens Controls
      datePreset: 'this_year',
      dateRange: [initialStart, initialEnd],
      dateMenu: false,
      granularity: 'monthly',
      granularityManuallySet: false,
      chartMetric: 'units', // 'units' | 'cost'
      partnerType: 'all', // 'all' | 'supplier' | 'client' | 'internal'

      // Chart & Table View Modes
      partnerTrendChartType: 'area', // 'area' | 'bar'
      partnerRankViewMode: 'ranking', // 'chart' | 'ranking'
      breakdownMode: 'articles', // 'articles' | 'warehouses'
      activeTableTab: 'partners', // 'partners' | 'articles' | 'ledger'

      // Collapsible Advanced Filters
      showAdvancedFilters: false,
      quickPartnerLabel: '',
      filters: {
        supplier_id: null,
        client_id: null,
        package_type_ids: [],
        warehouse_ids: [],
        production_category_ids: [],
        production_type: null,
      },

      // Caching, Debounce & WS Lifecycle State
      _isActive: true,
      _hasLoaded: false,
      _skipInitialActivated: false,
      _wsDirty: false,
      _lastWsSeq: 0,
      _lastLoadedParamsKey: '',
      _fetchSeq: 0,
      _debounceTimer: null,
      _wsRefreshTimer: null,
      _suppressFilterWatch: false,

      // Rule 5 Summary Snackbar
      summarySnackbar: {
        show: false,
        title: '',
        message: '',
        details: '',
        icon: 'mdi-sync',
        iconColor: '#00897B',
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() {
      return useMain();
    },
    auth() {
      return useAuth();
    },
    supplierStore() {
      return useSupplier();
    },
    clientStore() {
      return useClient();
    },
    packageTypeStore() {
      return usePackageType();
    },
    warehouseStore() {
      return useWarehouse();
    },
    productionCategoryStore() {
      return useProductionCategory();
    },
    isDark() {
      return Boolean(this.main?.is_dark);
    },
    currentLang() {
      return this.main?.lang?.code || this.main?.lang?.short || 'en';
    },
    vcalendarLocale() {
      return this.main?.lang?.short || this.main?.lang?.code || 'en';
    },
    currency() {
      return this.main?.currency || 'Dh';
    },
    todayDate() {
      return new Date();
    },
    dateRangeVC: {
      get() {
        return {
          start: this.dateRange[0],
          end: this.dateRange[1] || this.dateRange[0],
        };
      },
      set(val) {
        if (val && val.start && val.end) {
          this.dateRange = [new Date(val.start), new Date(val.end)];
        }
      },
    },
    formattedDateRangeLabel() {
      if (this.datePreset === 'all_time') {
        return this.$t('ai_scope_all_time');
      }
      return `${this.formatDisplayDate(this.dateRange[0])} → ${this.formatDisplayDate(this.dateRange[1] || this.dateRange[0])}`;
    },
    isPackagingStatsTabVisible() {
      const rName = this.$route?.name;
      const rTab = this.$route?.query?.tab;
      if (rName === 'production_packaging_statistics') {
        return !rTab || rTab === 'packaging_statistics';
      }
      if (rName === 'production_list') {
        return rTab === 'packaging_statistics';
      }
      return false;
    },

    // SegmentedPillToggle Items
    datePresetItems() {
      return [
        { value: 'this_month', label: this.$t('this_month') },
        { value: 'last_month', label: this.$t('last_month') },
        { value: 'this_year', label: this.$t('this_year') },
        { value: 'last_year', label: this.$t('previous_year') },
        { value: 'all_time', label: this.$t('ai_scope_all_time') },
      ];
    },
    granularityItems() {
      return [
        { value: 'daily', label: this.$t('daily') },
        { value: 'weekly', label: this.$t('pkg_stats_weekly') },
        { value: 'monthly', label: this.$t('monthly') },
        { value: 'yearly', label: this.$t('yearly') },
      ];
    },
    metricItems() {
      return [
        { value: 'units', label: this.$t('pkg_stats_metric_units'), icon: 'mdi-package-variant-closed' },
        { value: 'cost', label: this.$t('pkg_stats_metric_cost'), icon: 'mdi-cash' },
      ];
    },
    partnerRoleItems() {
      return [
        { value: 'all', label: this.$t('pkg_stats_all_partners') },
        { value: 'supplier', label: this.$t('pkg_stats_suppliers_only') },
        { value: 'client', label: this.$t('pkg_stats_clients_only') },
        { value: 'internal', label: this.$t('pkg_stats_internal_only') },
      ];
    },
    partnerTrendTypeItems() {
      return [
        { value: 'area', label: this.$t('area_chart'), icon: 'mdi-chart-areaspline' },
        { value: 'bar', label: this.$t('bar_chart'), icon: 'mdi-chart-bar' },
      ];
    },
    partnerRankViewItems() {
      return [
        { value: 'ranking', label: this.$t('pkg_stats_ranking_view'), icon: 'mdi-trophy-outline' },
        { value: 'chart', label: this.$t('pkg_stats_chart_view'), icon: 'mdi-chart-bar' },
      ];
    },
    breakdownModeItems() {
      return [
        { value: 'articles', label: this.$t('pkg_stats_distinct_articles'), icon: 'mdi-chart-donut' },
        { value: 'warehouses', label: this.$t('warehouses'), icon: 'mdi-warehouse' },
      ];
    },
    tableTabItems() {
      return [
        {
          value: 'partners',
          label: this.$t('pkg_stats_partner_ranking'),
          icon: 'mdi-trophy-outline',
          badge: this.partnerRankings.length,
        },
        {
          value: 'articles',
          label: this.$t('pkg_stats_article_breakdown'),
          icon: 'mdi-package-variant-closed',
          badge: this.packageTypeBreakdown.length,
        },
        {
          value: 'ledger',
          label: this.$t('pkg_stats_consumption_ledger'),
          icon: 'mdi-format-list-bulleted-square',
          badge: this.ledgerRows.length,
        },
      ];
    },
    activeMetricLabel() {
      return this.chartMetric === 'cost'
        ? this.$t('pkg_stats_metric_cost')
        : this.$t('pkg_stats_metric_units');
    },

    // Filter Options (API response.filter_options merged with Pinia stores)
    filterOptions() {
      return this.stats?.filter_options || {};
    },
    supplierOptions() {
      return this.mergeById(this.filterOptions.suppliers, this.supplierStore?.list);
    },
    clientOptions() {
      return this.mergeById(this.filterOptions.clients, this.clientStore?.list);
    },
    packageTypeOptions() {
      const merged = this.mergeById(this.filterOptions.package_types, this.packageTypeStore?.list);
      return merged.map((p) => ({
        ...p,
        label: this.localizePackageType(p),
      }));
    },
    warehouseOptions() {
      const merged = this.mergeById(this.filterOptions.warehouses, this.warehouseStore?.packagingWarehouses);
      return merged.map((w) => ({
        ...w,
        name: w[`name_${this.currentLang}`] || w.name || `#${w.id}`,
      }));
    },
    productionCategoryOptions() {
      const merged = this.mergeById(
        this.filterOptions.production_categories,
        this.productionCategoryStore?.list
      );
      return merged.map((c) => ({
        ...c,
        label: c[`name_${this.currentLang}`] || c.name || c.name_fr || c.name_en || `#${c.id}`,
      }));
    },
    productionTypeOptions() {
      const apiTypes = Array.isArray(this.filterOptions.production_types)
        ? this.filterOptions.production_types
        : [];
      const set = new Set([...DEFAULT_PRODUCTION_TYPES]);
      apiTypes.forEach((t) => {
        const val = typeof t === 'object' ? (t.value || t.id) : t;
        if (val) set.add(String(val));
      });
      return [...set].map((val) => ({
        value: val,
        title: this.formatProductionTypeLabel(val),
      }));
    },

    // Active Filter Counters
    advancedFilterCount() {
      let c = 0;
      if (this.filters.supplier_id) c += 1;
      if (this.filters.client_id) c += 1;
      if (this.filters.production_type) c += 1;
      c += (this.filters.package_type_ids || []).length;
      c += (this.filters.warehouse_ids || []).length;
      c += (this.filters.production_category_ids || []).length;
      return c;
    },
    activeFilterCount() {
      let c = this.advancedFilterCount;
      if (this.partnerType !== 'all') c += 1;
      if (this.datePreset !== 'this_year') c += 1;
      return c;
    },
    hasActiveFilters() {
      return this.activeFilterCount > 0;
    },
    activePartnerSpotlightChip() {
      if (this.filters.supplier_id) {
        const s = this.supplierOptions.find((x) => Number(x.id) === Number(this.filters.supplier_id));
        const ranked = this.partnerRankings.find(
          (p) => p.partner_type === 'supplier' && Number(p.partner_id) === Number(this.filters.supplier_id)
        );
        const name = s?.name || ranked?.partner_name || this.quickPartnerLabel || `#${this.filters.supplier_id}`;
        return { partner_type: 'supplier', partner_id: this.filters.supplier_id, partner_name: name };
      }
      if (this.filters.client_id) {
        const cl = this.clientOptions.find((x) => Number(x.id) === Number(this.filters.client_id));
        const ranked = this.partnerRankings.find(
          (p) => p.partner_type === 'client' && Number(p.partner_id) === Number(this.filters.client_id)
        );
        const name = cl?.name || ranked?.partner_name || this.quickPartnerLabel || `#${this.filters.client_id}`;
        return { partner_type: 'client', partner_id: this.filters.client_id, partner_name: name };
      }
      if (this.partnerType === 'internal') {
        return {
          partner_type: 'internal',
          partner_id: null,
          partner_name: this.$t('pkg_stats_internal_only'),
        };
      }
      return null;
    },

    // Normalized Response Accessors
    summary() {
      return this.stats?.summary || emptyStatsPayload().summary;
    },
    timeSeries() {
      return this.stats?.time_series || emptyStatsPayload().time_series;
    },
    partnerRankings() {
      return Array.isArray(this.stats?.partner_rankings) ? this.stats.partner_rankings : [];
    },
    topRankedPartners() {
      return this.partnerRankings.slice(0, 10);
    },
    packageTypeBreakdown() {
      return Array.isArray(this.stats?.package_type_breakdown) ? this.stats.package_type_breakdown : [];
    },
    warehouseBreakdown() {
      return Array.isArray(this.stats?.warehouse_breakdown) ? this.stats.warehouse_breakdown : [];
    },
    ledgerRows() {
      if (Array.isArray(this.stats?.rows)) return this.stats.rows;
      if (Array.isArray(this.stats?.recent_consumptions)) return this.stats.recent_consumptions;
      return [];
    },
    rowsTotalCount() {
      return Number(this.stats?.rows_total_count ?? this.ledgerRows.length);
    },

    // =========================================================================
    // CHART 1: Top Providers & Clients Over Time (Stacked Area / Stacked Bar)
    // =========================================================================
    hasPartnerTimeSeries() {
      const periods = this.timeSeries?.periods || [];
      const series = this.timeSeries?.by_partner || [];
      return periods.length > 0 && series.length > 0;
    },
    partnerTimeSeriesSeries() {
      const list = this.timeSeries?.by_partner || [];
      const isCost = this.chartMetric === 'cost';
      return list.map((entry) => ({
        name: this.resolveTimeSeriesPartnerLabel(entry),
        data: (isCost ? entry.data_cost : entry.data_quantity) || [],
      }));
    },
    partnerTimeSeriesOptions() {
      const isDark = this.isDark;
      const isCost = this.chartMetric === 'cost';
      const periods = this.timeSeries?.periods || [];
      const isArea = this.partnerTrendChartType === 'area';
      const textMuted = isDark ? '#94a3b8' : '#64748b';
      const gridColor = isDark ? 'rgba(255,255,255,0.07)' : 'rgba(15,23,42,0.07)';
      const unitSuffix = isCost ? ` ${this.currency}` : ` ${this.$t('packaging_units_unit')}`;

      return {
        chart: {
          type: this.partnerTrendChartType,
          stacked: true,
          background: 'transparent',
          fontFamily: 'Inter, sans-serif',
          toolbar: {
            show: true,
            tools: { download: true, selection: false, zoom: true, zoomin: true, zoomout: true, pan: true, reset: true },
          },
          animations: { enabled: true, speed: 360 },
        },
        colors: CHART_SERIES_PALETTE,
        stroke: {
          curve: 'smooth',
          width: isArea ? 2 : 0,
        },
        fill: isArea
          ? {
              type: 'gradient',
              gradient: {
                shadeIntensity: 1,
                opacityFrom: 0.55,
                opacityTo: 0.12,
                stops: [0, 92, 100],
              },
            }
          : { type: 'solid', opacity: 0.92 },
        plotOptions: {
          bar: {
            borderRadius: 4,
            columnWidth: periods.length > 15 ? '70%' : '52%',
          },
        },
        dataLabels: { enabled: false },
        xaxis: {
          categories: periods,
          labels: {
            rotate: periods.length > 10 ? -38 : 0,
            rotateAlways: periods.length > 12,
            style: { colors: textMuted, fontSize: '11px', fontWeight: 600 },
          },
          axisBorder: { show: false },
          axisTicks: { show: false },
        },
        yaxis: {
          labels: {
            formatter: (v) => (isCost ? `${this.fmtCompact(v)} ${this.currency}` : this.fmtCompact(v)),
            style: { colors: textMuted, fontSize: '11px', fontWeight: 600 },
          },
        },
        legend: {
          position: 'bottom',
          horizontalAlign: 'center',
          fontSize: '11.5px',
          fontWeight: 600,
          labels: { colors: isDark ? '#cbd5e1' : '#334155' },
          markers: { width: 10, height: 10, radius: 10 },
          itemMargin: { horizontal: 8, vertical: 4 },
        },
        tooltip: {
          theme: isDark ? 'dark' : 'light',
          shared: true,
          intersect: false,
          y: {
            formatter: (v) => `${isCost ? this.fmtMoney(v) : this.fmtQty(v)}${unitSuffix}`,
          },
        },
        grid: {
          borderColor: gridColor,
          strokeDashArray: 3,
          padding: { left: 6, right: 6 },
        },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },

    // =========================================================================
    // CHART 2: Packaging Consumption Over Time (Dual-Axis Combo)
    // =========================================================================
    hasTotalsTimeSeries() {
      return (this.timeSeries?.totals || []).length > 0;
    },
    consumptionComboSeries() {
      const totals = this.timeSeries?.totals || [];
      return [
        {
          name: `${this.$t('packaging_consumed')} (${this.$t('packaging_units_unit')})`,
          type: 'column',
          data: totals.map((t) => Number(t.consumed_quantity || 0)),
        },
        {
          name: `${this.$t('pkg_stats_total_cost')} (${this.currency})`,
          type: 'line',
          data: totals.map((t) => Number(t.total_cost || 0)),
        },
      ];
    },
    consumptionComboOptions() {
      const isDark = this.isDark;
      const totals = this.timeSeries?.totals || [];
      const periods = totals.map((t) => t.period);
      const textMuted = isDark ? '#94a3b8' : '#64748b';
      const gridColor = isDark ? 'rgba(255,255,255,0.07)' : 'rgba(15,23,42,0.07)';

      return {
        chart: {
          type: 'line',
          stacked: false,
          background: 'transparent',
          fontFamily: 'Inter, sans-serif',
          toolbar: {
            show: true,
            tools: { download: true, selection: false, zoom: false, zoomin: false, zoomout: false, pan: false, reset: false },
          },
          animations: { enabled: true, speed: 360 },
        },
        colors: ['#00897B', '#F59E0B'],
        stroke: {
          width: [0, 3],
          curve: 'smooth',
        },
        plotOptions: {
          bar: {
            borderRadius: 6,
            columnWidth: periods.length > 14 ? '65%' : '46%',
          },
        },
        fill: {
          opacity: [0.88, 1],
        },
        markers: {
          size: [0, periods.length <= 16 ? 4 : 2],
          strokeColors: isDark ? '#181d26' : '#ffffff',
          strokeWidth: 2,
          hover: { size: 6 },
        },
        dataLabels: { enabled: false },
        xaxis: {
          categories: periods,
          labels: {
            rotate: periods.length > 8 ? -38 : 0,
            rotateAlways: periods.length > 10,
            style: { colors: textMuted, fontSize: '11px', fontWeight: 600 },
          },
          axisBorder: { show: false },
          axisTicks: { show: false },
        },
        yaxis: [
          {
            title: {
              text: this.$t('pkg_stats_metric_units'),
              style: { color: '#00897B', fontSize: '11px', fontWeight: 700 },
            },
            labels: {
              formatter: (v) => this.fmtCompact(v),
              style: { colors: '#00897B', fontSize: '11px', fontWeight: 600 },
            },
          },
          {
            opposite: true,
            title: {
              text: this.currency,
              style: { color: '#F59E0B', fontSize: '11px', fontWeight: 700 },
            },
            labels: {
              formatter: (v) => this.fmtCompact(v),
              style: { colors: '#F59E0B', fontSize: '11px', fontWeight: 600 },
            },
          },
        ],
        legend: { show: false },
        tooltip: {
          theme: isDark ? 'dark' : 'light',
          shared: true,
          intersect: false,
          y: [
            {
              formatter: (v) => `${this.fmtQty(v)} ${this.$t('packaging_units_unit')}`,
            },
            {
              formatter: (v) => `${this.fmtMoney(v)} ${this.currency}`,
            },
          ],
        },
        grid: {
          borderColor: gridColor,
          strokeDashArray: 3,
        },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },

    // =========================================================================
    // CHART 3: Partner Consumption Horizontal Bar (Top 10)
    // =========================================================================
    partnerRankingBarSeries() {
      const isCost = this.chartMetric === 'cost';
      return [
        {
          name: isCost ? this.$t('pkg_stats_total_cost') : this.$t('packaging_consumed'),
          data: this.topRankedPartners.map((p) =>
            Number(isCost ? p.total_cost : p.total_consumed_quantity) || 0
          ),
        },
      ];
    },
    partnerRankingBarOptions() {
      const isDark = this.isDark;
      const isCost = this.chartMetric === 'cost';
      const top = this.topRankedPartners;
      const textMuted = isDark ? '#94a3b8' : '#475569';
      const gridColor = isDark ? 'rgba(255,255,255,0.07)' : 'rgba(15,23,42,0.07)';
      const vm = this;

      return {
        chart: {
          type: 'bar',
          background: 'transparent',
          fontFamily: 'Inter, sans-serif',
          toolbar: { show: false },
          events: {
            dataPointSelection(_event, _chartCtx, config) {
              const idx = config?.dataPointIndex;
              if (idx != null && top[idx]) {
                vm.applyQuickPartnerFilter(top[idx]);
              }
            },
          },
        },
        colors: top.map((p) => this.partnerRoleColor(p.partner_type)),
        plotOptions: {
          bar: {
            horizontal: true,
            borderRadius: 6,
            barHeight: '62%',
            distributed: true,
          },
        },
        dataLabels: {
          enabled: true,
          formatter: (v) => (isCost ? `${this.fmtCompact(v)} ${this.currency}` : this.fmtCompact(v)),
          style: { fontSize: '10.5px', fontWeight: 700, colors: ['#ffffff'] },
        },
        xaxis: {
          categories: top.map((p) => this.truncateLabel(this.resolvePartnerDisplayName(p), 22)),
          labels: {
            formatter: (v) => this.fmtCompact(v),
            style: { colors: textMuted, fontSize: '11px', fontWeight: 600 },
          },
        },
        yaxis: {
          labels: {
            style: { colors: isDark ? '#e2e8f0' : '#1e293b', fontSize: '11.5px', fontWeight: 600 },
          },
        },
        legend: { show: false },
        tooltip: {
          theme: isDark ? 'dark' : 'light',
          y: {
            formatter: (v) =>
              isCost
                ? `${this.fmtMoney(v)} ${this.currency}`
                : `${this.fmtQty(v)} ${this.$t('packaging_units_unit')}`,
          },
        },
        grid: {
          borderColor: gridColor,
          strokeDashArray: 3,
          xaxis: { lines: { show: true } },
          yaxis: { lines: { show: false } },
        },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },

    // =========================================================================
    // CHART 4A: Packaging Articles Donut Chart
    // =========================================================================
    donutDisplaySlices() {
      const list = this.packageTypeBreakdown;
      const isCost = this.chartMetric === 'cost';
      if (list.length <= 8) {
        return list.map((item) => ({
          label: this.localizePackageType(item),
          value: Number(isCost ? item.total_cost : item.total_consumed_quantity) || 0,
        }));
      }
      const head = list.slice(0, 7).map((item) => ({
        label: this.localizePackageType(item),
        value: Number(isCost ? item.total_cost : item.total_consumed_quantity) || 0,
      }));
      const restSum = list
        .slice(7)
        .reduce((acc, item) => acc + (Number(isCost ? item.total_cost : item.total_consumed_quantity) || 0), 0);
      if (restSum > 0) {
        head.push({
          label: this.$t('pkg_stats_other_bucket'),
          value: Math.round(restSum * 100) / 100,
        });
      }
      return head;
    },
    articlesDonutSeries() {
      return this.donutDisplaySlices.map((s) => s.value);
    },
    hasArticlesDonutData() {
      return this.articlesDonutSeries.some((v) => Number(v) > 0);
    },
    articlesDonutOptions() {
      const isDark = this.isDark;
      const isCost = this.chartMetric === 'cost';
      const labels = this.donutDisplaySlices.map((s) => s.label);
      const totalVal = this.articlesDonutSeries.reduce((a, b) => a + b, 0);

      return {
        chart: {
          type: 'donut',
          background: 'transparent',
          fontFamily: 'Inter, sans-serif',
        },
        labels,
        colors: CHART_SERIES_PALETTE,
        stroke: {
          width: 2,
          colors: [isDark ? '#181d26' : '#ffffff'],
        },
        plotOptions: {
          pie: {
            donut: {
              size: '66%',
              labels: {
                show: true,
                name: {
                  show: true,
                  fontSize: '12px',
                  fontWeight: 600,
                  color: isDark ? '#94a3b8' : '#64748b',
                },
                value: {
                  show: true,
                  fontSize: '16px',
                  fontWeight: 800,
                  color: isDark ? '#f1f5f9' : '#0f172a',
                  formatter: (val) =>
                    isCost
                      ? `${this.fmtCompact(val)} ${this.currency}`
                      : `${this.fmtCompact(val)} ${this.$t('packaging_units_unit')}`,
                },
                total: {
                  show: true,
                  showAlways: true,
                  label: this.$t('total'),
                  fontSize: '11px',
                  fontWeight: 700,
                  color: isDark ? '#94a3b8' : '#64748b',
                  formatter: () =>
                    isCost
                      ? `${this.fmtCompact(totalVal)} ${this.currency}`
                      : `${this.fmtCompact(totalVal)} ${this.$t('packaging_units_unit')}`,
                },
              },
            },
          },
        },
        dataLabels: {
          enabled: true,
          formatter: (val) => (val >= 5 ? `${val.toFixed(1)}%` : ''),
          style: { fontSize: '10.5px', fontWeight: 700 },
          dropShadow: { enabled: false },
        },
        legend: {
          position: 'right',
          fontSize: '11.5px',
          fontWeight: 600,
          labels: { colors: isDark ? '#cbd5e1' : '#334155' },
          markers: { width: 10, height: 10, radius: 10 },
          itemMargin: { vertical: 4 },
        },
        responsive: [
          {
            breakpoint: 640,
            options: {
              legend: { position: 'bottom' },
            },
          },
        ],
        tooltip: {
          theme: isDark ? 'dark' : 'light',
          y: {
            formatter: (v) =>
              isCost
                ? `${this.fmtMoney(v)} ${this.currency}`
                : `${this.fmtQty(v)} ${this.$t('packaging_units_unit')}`,
          },
        },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },

    // =========================================================================
    // CHART 4B: Warehouses Horizontal Bar Chart
    // =========================================================================
    warehousesBarSeries() {
      const isCost = this.chartMetric === 'cost';
      return [
        {
          name: isCost ? this.$t('pkg_stats_total_cost') : this.$t('packaging_consumed'),
          data: this.warehouseBreakdown.slice(0, 10).map((w) =>
            Number(isCost ? w.total_cost : w.total_consumed_quantity) || 0
          ),
        },
      ];
    },
    warehousesBarOptions() {
      const isDark = this.isDark;
      const isCost = this.chartMetric === 'cost';
      const list = this.warehouseBreakdown.slice(0, 10);
      const textMuted = isDark ? '#94a3b8' : '#475569';
      const gridColor = isDark ? 'rgba(255,255,255,0.07)' : 'rgba(15,23,42,0.07)';

      return {
        chart: {
          type: 'bar',
          background: 'transparent',
          fontFamily: 'Inter, sans-serif',
          toolbar: { show: false },
        },
        colors: ['#00897B', '#26A69A', '#00838F', '#00695C', '#546E7A'],
        plotOptions: {
          bar: {
            horizontal: true,
            borderRadius: 6,
            barHeight: '58%',
            distributed: true,
          },
        },
        dataLabels: {
          enabled: true,
          formatter: (v) => (isCost ? `${this.fmtCompact(v)} ${this.currency}` : this.fmtCompact(v)),
          style: { fontSize: '10.5px', fontWeight: 700, colors: ['#ffffff'] },
        },
        xaxis: {
          categories: list.map((w) => this.truncateLabel(this.resolveWarehouseLabel(w), 24)),
          labels: {
            formatter: (v) => this.fmtCompact(v),
            style: { colors: textMuted, fontSize: '11px', fontWeight: 600 },
          },
        },
        yaxis: {
          labels: {
            style: { colors: isDark ? '#e2e8f0' : '#1e293b', fontSize: '11.5px', fontWeight: 600 },
          },
        },
        legend: { show: false },
        tooltip: {
          theme: isDark ? 'dark' : 'light',
          y: {
            formatter: (v) =>
              isCost
                ? `${this.fmtMoney(v)} ${this.currency}`
                : `${this.fmtQty(v)} ${this.$t('packaging_units_unit')}`,
          },
        },
        grid: {
          borderColor: gridColor,
          strokeDashArray: 3,
          xaxis: { lines: { show: true } },
          yaxis: { lines: { show: false } },
        },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },

    // =========================================================================
    // 3 ErpDataTable HEADER DEFINITIONS (Every header declares width, minWidth, skeletonType)
    // =========================================================================
    partnerTableHeaders() {
      return [
        {
          title: this.$t('rank'),
          key: 'rank',
          align: 'center',
          width: 82,
          minWidth: 74,
          skeletonType: 'chip',
          skeletonWidth: 46,
        },
        {
          title: this.$t('pkg_stats_partner_name'),
          key: 'partner_name',
          align: 'start',
          width: 225,
          minWidth: 180,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_partner_type'),
          key: 'partner_type',
          align: 'center',
          width: 138,
          minWidth: 120,
          skeletonType: 'chip',
          skeletonWidth: 88,
        },
        {
          title: this.$t('pkg_stats_productions_count'),
          key: 'productions_count',
          align: 'center',
          width: 118,
          minWidth: 100,
          skeletonType: 'chip',
          skeletonWidth: 48,
        },
        {
          title: this.$t('total_packaging_boxes'),
          key: 'total_boxes',
          align: 'end',
          width: 120,
          minWidth: 102,
          skeletonType: 'text',
        },
        {
          title: this.$t('packaging_consumed'),
          key: 'total_consumed_quantity',
          align: 'end',
          width: 150,
          minWidth: 130,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_avg_per_production'),
          key: 'avg_consumed_per_production',
          align: 'end',
          width: 140,
          minWidth: 120,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_total_cost'),
          key: 'total_cost',
          align: 'end',
          width: 150,
          minWidth: 130,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_share_pct'),
          key: 'share_quantity_pct',
          align: 'center',
          width: 150,
          minWidth: 130,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_top_articles_used'),
          key: 'top_package_types',
          align: 'start',
          width: 235,
          minWidth: 185,
          sortable: false,
          skeletonType: 'chips',
          skeletonCount: 2,
          skeletonWidth: 72,
        },
        {
          title: this.$t('pkg_stats_active_period'),
          key: 'active_period',
          align: 'center',
          width: 180,
          minWidth: 155,
          skeletonType: 'text',
        },
      ];
    },
    articleTableHeaders() {
      return [
        {
          title: this.$t('packaging_article'),
          key: 'package_type_name',
          align: 'start',
          width: 230,
          minWidth: 185,
          skeletonType: 'text',
        },
        {
          title: this.$t('type'),
          key: 'type_emballage',
          align: 'center',
          width: 135,
          minWidth: 115,
          skeletonType: 'chip',
          skeletonWidth: 82,
        },
        {
          title: this.$t('pkg_stats_productions_count'),
          key: 'productions_count',
          align: 'center',
          width: 118,
          minWidth: 100,
          skeletonType: 'chip',
          skeletonWidth: 48,
        },
        {
          title: this.$t('total_packaging_boxes'),
          key: 'total_boxes',
          align: 'end',
          width: 122,
          minWidth: 105,
          skeletonType: 'text',
        },
        {
          title: this.$t('packaging_consumed'),
          key: 'total_consumed_quantity',
          align: 'end',
          width: 152,
          minWidth: 132,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_avg_unit_price'),
          key: 'avg_unit_price',
          align: 'end',
          width: 140,
          minWidth: 120,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_total_cost'),
          key: 'total_cost',
          align: 'end',
          width: 152,
          minWidth: 132,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_share_pct'),
          key: 'share_quantity_pct',
          align: 'center',
          width: 150,
          minWidth: 130,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_stats_top_consumer'),
          key: 'top_partner_name',
          align: 'start',
          width: 210,
          minWidth: 165,
          skeletonType: 'chip',
          skeletonWidth: 110,
        },
      ];
    },
    ledgerTableHeaders() {
      return [
        {
          title: this.$t('date'),
          key: 'date',
          align: 'center',
          width: 116,
          minWidth: 105,
          skeletonType: 'text',
        },
        {
          title: this.$t('production'),
          key: 'production_tracking_number',
          align: 'center',
          width: 152,
          minWidth: 130,
          skeletonType: 'chip',
          skeletonWidth: 96,
        },
        {
          title: this.$t('category'),
          key: 'production_category_name',
          align: 'center',
          width: 148,
          minWidth: 125,
          skeletonType: 'chip',
          skeletonWidth: 94,
        },
        {
          title: this.$t('pkg_stats_partner_name'),
          key: 'partner_name',
          align: 'start',
          width: 215,
          minWidth: 175,
          skeletonType: 'text',
        },
        {
          title: this.$t('packaging_article'),
          key: 'package_type_name',
          align: 'start',
          width: 198,
          minWidth: 165,
          skeletonType: 'text',
        },
        {
          title: this.$t('warehouse'),
          key: 'warehouse_name',
          align: 'center',
          width: 160,
          minWidth: 135,
          skeletonType: 'chip',
          skeletonWidth: 102,
        },
        {
          title: this.$t('nbr_box'),
          key: 'nbr_box',
          align: 'end',
          width: 105,
          minWidth: 92,
          skeletonType: 'text',
        },
        {
          title: this.$t('units_per_box'),
          key: 'multiplier',
          align: 'end',
          width: 114,
          minWidth: 96,
          skeletonType: 'text',
        },
        {
          title: this.$t('packaging_consumed'),
          key: 'consumed_quantity',
          align: 'end',
          width: 140,
          minWidth: 122,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_unit_price'),
          key: 'unit_price',
          align: 'end',
          width: 124,
          minWidth: 108,
          skeletonType: 'text',
        },
        {
          title: this.$t('pkg_estimated_cost'),
          key: 'total_cost',
          align: 'end',
          width: 140,
          minWidth: 122,
          skeletonType: 'text',
        },
        {
          title: this.$t('notes'),
          key: 'notes',
          align: 'start',
          width: 176,
          minWidth: 140,
          skeletonType: 'text',
        },
        {
          title: this.$t('actions'),
          key: 'actions',
          align: 'center',
          width: 96,
          minWidth: 96,
          fixed: true,
          fixedPosition: 'right',
          sortable: false,
          filterable: false,
          skeletonType: 'actions',
          skeletonCount: 1,
        },
      ];
    },
  },
  watch: {
    filters: {
      deep: true,
      handler() {
        if (this._suppressFilterWatch) return;
        this.scheduleFetch();
      },
    },
    isPackagingStatsTabVisible(visible) {
      if (!visible || !this._isActive) return;
      this.$nextTick(() => {
        if (typeof window !== 'undefined') {
          window.dispatchEvent(new Event('resize'));
        }
      });
      if (!this._hasLoaded || this._wsDirty || hasMissedWsSince(this._lastWsSeq)) {
        this._wsDirty = false;
        this.fetchStatistics(true);
      }
    },
  },
  mounted() {
    this._isActive = true;
    this._skipInitialActivated = true;
    this.ensureReferenceStoresLoaded();
    this.fetchStatistics(true);
    mitt.on('model-changed', this.handleModelChanged);
  },
  activated() {
    this._isActive = true;
    if (this._skipInitialActivated) {
      this._skipInitialActivated = false;
      return;
    }
    if (!this.isPackagingStatsTabVisible) return;
    this.$nextTick(() => {
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('resize'));
      }
    });
    if (!this._hasLoaded || this._wsDirty || hasMissedWsSince(this._lastWsSeq)) {
      this._wsDirty = false;
      this.fetchStatistics(true);
    }
  },
  deactivated() {
    this._isActive = false;
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
      this._wsDirty = true;
    }
  },
  beforeUnmount() {
    this._isActive = false;
    clearTimeout(this._debounceTimer);
    clearTimeout(this._wsRefreshTimer);
    clearInterval(this.snackbarTimer);
    mitt.off('model-changed', this.handleModelChanged);
  },
  methods: {
    // =========================================================================
    // DATA FETCHING & CACHING
    // =========================================================================
    ensureReferenceStoresLoaded() {
      try {
        if (this.supplierStore && !this.supplierStore.list?.length && typeof this.supplierStore.fetchSuppliers === 'function') {
          this.supplierStore.fetchSuppliers();
        }
        if (this.clientStore && !this.clientStore.list?.length && typeof this.clientStore.fetchClients === 'function') {
          this.clientStore.fetchClients();
        }
        if (this.warehouseStore && !this.warehouseStore.list?.length && typeof this.warehouseStore.fetchWarehouses === 'function') {
          this.warehouseStore.fetchWarehouses();
        }
      } catch (e) {
        // Non-blocking fallback: API filter_options still supplies options
      }
    },
    buildQueryParams() {
      const params = {
        granularity: this.granularity,
        partner_type: this.partnerType,
        top_limit: 10,
      };
      if (this.datePreset === 'all_time') {
        params.all = 1;
      } else {
        params.date_start = normalizeYmd(this.dateRange[0]);
        params.date_end = normalizeYmd(this.dateRange[1] || this.dateRange[0]);
      }
      if (this.filters.supplier_id) params.supplier_id = Number(this.filters.supplier_id);
      if (this.filters.client_id) params.client_id = Number(this.filters.client_id);
      if (this.filters.production_type) params.production_type = this.filters.production_type;
      if (this.filters.package_type_ids?.length) {
        params.package_type_ids = this.filters.package_type_ids.map(Number).join(',');
      }
      if (this.filters.warehouse_ids?.length) {
        params.warehouse_ids = this.filters.warehouse_ids.map(Number).join(',');
      }
      if (this.filters.production_category_ids?.length) {
        params.production_category_ids = this.filters.production_category_ids.map(Number).join(',');
      }
      return params;
    },
    scheduleFetch(delay = 220) {
      clearTimeout(this._debounceTimer);
      this._debounceTimer = setTimeout(() => {
        this._debounceTimer = null;
        this.fetchStatistics(false);
      }, delay);
    },
    async fetchStatistics(force = false) {
      const params = this.buildQueryParams();
      const paramsKey = JSON.stringify(params);
      if (!force && this._hasLoaded && paramsKey === this._lastLoadedParamsKey && !this._wsDirty) {
        return;
      }

      const seq = ++this._fetchSeq;
      this.loading = true;
      this.loadError = '';

      try {
        const res = await axios.get('/api/productions/packaging-statistics', { params });
        if (seq !== this._fetchSeq) return; // Discard stale response

        const payload = res?.data && typeof res.data === 'object' ? res.data : {};
        const fallback = emptyStatsPayload();
        this.stats = {
          ...fallback,
          ...payload,
          filter_options: {
            ...fallback.filter_options,
            ...(payload.filter_options || {}),
          },
          summary: {
            ...fallback.summary,
            ...(payload.summary || {}),
          },
          time_series: {
            ...fallback.time_series,
            ...(payload.time_series || {}),
          },
          partner_rankings: Array.isArray(payload.partner_rankings) ? payload.partner_rankings : [],
          package_type_breakdown: Array.isArray(payload.package_type_breakdown) ? payload.package_type_breakdown : [],
          warehouse_breakdown: Array.isArray(payload.warehouse_breakdown) ? payload.warehouse_breakdown : [],
          rows: Array.isArray(payload.rows)
            ? payload.rows
            : (Array.isArray(payload.recent_consumptions) ? payload.recent_consumptions : []),
          rows_total_count: Number(
            payload.rows_total_count ??
            (Array.isArray(payload.rows)
              ? payload.rows.length
              : (Array.isArray(payload.recent_consumptions) ? payload.recent_consumptions.length : 0))
          ),
        };

        this._hasLoaded = true;
        this._wsDirty = false;
        this._lastLoadedParamsKey = paramsKey;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (err) {
        if (seq !== this._fetchSeq) return;
        console.error('[ProductionPackagingStatistics] fetch error:', err);
        this.loadError =
          err?.response?.data?.message ||
          this.$t('error_occurred');
      } finally {
        if (seq === this._fetchSeq) {
          this.loading = false;
        }
      }
    },

    // =========================================================================
    // FILTER & INTERACTION HANDLERS
    // =========================================================================
    onDatePresetChange(preset) {
      if (!preset) return;
      const [start, end] = computePresetRange(preset);
      this.dateRange = [start, end];
      if (!this.granularityManuallySet) {
        if (preset === 'this_month' || preset === 'last_month') {
          this.granularity = 'daily';
        } else if (preset === 'all_time') {
          this.granularity = 'yearly';
        } else {
          this.granularity = 'monthly';
        }
      }
      this.fetchStatistics(false);
    },
    onCalendarRangePicked(val) {
      if (!val || !val.start || !val.end) return;
      const start = new Date(val.start);
      const end = new Date(val.end);
      this.dateRange = [start, end];

      // Auto-detect matching preset or clear preset highlight
      const sYmd = normalizeYmd(start);
      const eYmd = normalizeYmd(end);
      let matched = '';
      for (const p of ['this_month', 'last_month', 'this_year', 'last_year', 'all_time']) {
        const [ps, pe] = computePresetRange(p);
        if (normalizeYmd(ps) === sYmd && normalizeYmd(pe) === eYmd) {
          matched = p;
          break;
        }
      }
      this.datePreset = matched;

      if (!this.granularityManuallySet) {
        const spanDays = Math.max(0, Math.round((end.getTime() - start.getTime()) / 86400000));
        if (spanDays <= 45) this.granularity = 'daily';
        else if (spanDays <= 180) this.granularity = 'weekly';
        else if (spanDays <= 800) this.granularity = 'monthly';
        else this.granularity = 'yearly';
      }
      this.scheduleFetch(150);
    },
    onGranularityManualChange() {
      this.granularityManuallySet = true;
      this.fetchStatistics(false);
    },
    onPartnerTypeChange(nextType) {
      this._suppressFilterWatch = true;
      if (nextType === 'supplier') {
        this.filters.client_id = null;
      } else if (nextType === 'client') {
        this.filters.supplier_id = null;
      } else if (nextType === 'internal') {
        this.filters.supplier_id = null;
        this.filters.client_id = null;
      }
      this.$nextTick(() => {
        this._suppressFilterWatch = false;
      });
      this.fetchStatistics(false);
    },
    applyQuickPartnerFilter(partner) {
      if (!partner) return;
      const type = String(partner.partner_type || '').toLowerCase();
      const id = partner.partner_id != null ? Number(partner.partner_id) : null;

      // Toggle off if already filtered on this exact partner
      if (this.isPartnerCurrentlyFiltered(partner)) {
        this.clearQuickPartnerFilter();
        return;
      }

      this._suppressFilterWatch = true;
      this.quickPartnerLabel = this.resolvePartnerDisplayName(partner);
      if (type === 'supplier' && id) {
        this.partnerType = 'supplier';
        this.filters.supplier_id = id;
        this.filters.client_id = null;
      } else if (type === 'client' && id) {
        this.partnerType = 'client';
        this.filters.client_id = id;
        this.filters.supplier_id = null;
      } else if (type === 'internal') {
        this.partnerType = 'internal';
        this.filters.supplier_id = null;
        this.filters.client_id = null;
      }
      this.$nextTick(() => {
        this._suppressFilterWatch = false;
      });
      this.fetchStatistics(false);
    },
    isPartnerCurrentlyFiltered(partner) {
      if (!partner) return false;
      const type = String(partner.partner_type || '').toLowerCase();
      const id = partner.partner_id != null ? Number(partner.partner_id) : null;
      if (type === 'supplier' && id) {
        return Number(this.filters.supplier_id) === id;
      }
      if (type === 'client' && id) {
        return Number(this.filters.client_id) === id;
      }
      if (type === 'internal') {
        return this.partnerType === 'internal';
      }
      return false;
    },
    clearQuickPartnerFilter() {
      this._suppressFilterWatch = true;
      this.quickPartnerLabel = '';
      this.partnerType = 'all';
      this.filters.supplier_id = null;
      this.filters.client_id = null;
      this.$nextTick(() => {
        this._suppressFilterWatch = false;
      });
      this.fetchStatistics(false);
    },
    clearAdvancedFilters() {
      this._suppressFilterWatch = true;
      this.filters = {
        supplier_id: null,
        client_id: null,
        package_type_ids: [],
        warehouse_ids: [],
        production_category_ids: [],
        production_type: null,
      };
      this.$nextTick(() => {
        this._suppressFilterWatch = false;
      });
      this.fetchStatistics(false);
    },
    resetAllFilters() {
      this._suppressFilterWatch = true;
      const [start, end] = computePresetRange('this_year');
      this.quickPartnerLabel = '';
      this.datePreset = 'this_year';
      this.dateRange = [start, end];
      this.granularity = 'monthly';
      this.granularityManuallySet = false;
      this.partnerType = 'all';
      this.filters = {
        supplier_id: null,
        client_id: null,
        package_type_ids: [],
        warehouse_ids: [],
        production_category_ids: [],
        production_type: null,
      };
      this.$nextTick(() => {
        this._suppressFilterWatch = false;
      });
      this.fetchStatistics(true);
    },
    navigateToProduction(productionId) {
      if (!productionId) return;
      this.$router.push({ name: 'view_production', params: { id: productionId } });
    },

    // =========================================================================
    // REAL-TIME WEBSOCKET SYNC & RULE 5 SNACKBAR
    // =========================================================================
    isCurrentlyVisible() {
      if (!this._isActive) return false;
      if (!this.isPackagingStatsTabVisible) return false;
      if (this.$el && this.$el.offsetParent === null) return false;
      return true;
    },
    handleModelChanged(data) {
      if (!data) return;
      const { model, action, recordData, isLocal } = extractWsPayload(data);
      if (!WS_RELEVANT_MODELS.has(model)) return;

      if (!this.isCurrentlyVisible()) {
        this._wsDirty = true;
        return;
      }

      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = setTimeout(() => {
        this._wsRefreshTimer = null;
        if (!this.isCurrentlyVisible()) {
          this._wsDirty = true;
          return;
        }
        this.fetchStatistics(true);
      }, 750);

      const isOwnActor = Boolean(
        isLocal ||
        data?._isOwnAction ||
        (data?.actor_id && Number(data.actor_id) === Number(this.auth?.user?.id || 0))
      );

      if (!isOwnActor) {
        const actorName = data?.user_name || data?.actor_name || this.$t('system');
        const dateHint = recordData?.date ? ` • ${String(recordData.date).slice(0, 10)}` : '';
        this.triggerSummarySnackbar({
          title: this.$t('realtime_sync'),
          message: this.$t('pkg_stats_sync_updated'),
          details: `${this.$t('ai_snackbar_updated_by', { user: actorName })} (${model}${action ? ' · ' + action : ''}${dateHint})`,
          icon: 'mdi-sync',
          iconColor: '#00897B',
        });
      }
    },
    triggerSummarySnackbar({ title, message, details, icon, iconColor }) {
      this.summarySnackbar = {
        show: true,
        title: title || this.$t('realtime_sync'),
        message: message || '',
        details: details || '',
        icon: icon || 'mdi-sync',
        iconColor: iconColor || '#00897B',
      };
      this.snackbarProgress = 100;
      clearInterval(this.snackbarTimer);
      const startTime = Date.now();
      const duration = 7000;
      this.snackbarTimer = setInterval(() => {
        const elapsed = Date.now() - startTime;
        this.snackbarProgress = Math.max(0, 100 - (elapsed / duration) * 100);
        if (elapsed >= duration) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
        }
      }, 50);
    },
    onSnackbarModelUpdate(val) {
      if (!val) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },

    // =========================================================================
    // TABLE VALUE / SORT / EXPORT RESOLVERS
    // =========================================================================
    getPartnerColumnValue(item, key) {
      if (!item) return '';
      if (key === 'partner_name') return this.resolvePartnerDisplayName(item);
      if (key === 'partner_type') return this.partnerRoleLabel(item.partner_type);
      if (key === 'top_package_types') {
        return (item.top_package_types || []).map((a) => this.localizePackageType(a));
      }
      if (key === 'active_period') {
        if (!item.first_date && !item.last_date) return '—';
        if (item.last_date && item.last_date !== item.first_date) {
          return `${this.formatDisplayDate(item.first_date)} → ${this.formatDisplayDate(item.last_date)}`;
        }
        return this.formatDisplayDate(item.first_date || item.last_date);
      }
      return item[key];
    },
    getPartnerSortValue(item, key) {
      if (!item) return null;
      if (key === 'partner_name') return this.resolvePartnerDisplayName(item);
      if (key === 'partner_type') return this.partnerRoleLabel(item.partner_type);
      if (key === 'active_period') return item.last_date || item.first_date || '';
      if (
        [
          'rank',
          'productions_count',
          'total_boxes',
          'total_consumed_quantity',
          'avg_consumed_per_production',
          'total_cost',
          'share_quantity_pct',
        ].includes(key)
      ) {
        return Number(item[key] || 0);
      }
      return item[key];
    },
    getPartnerExportValue(item, key) {
      if (!item) return '';
      if (key === 'partner_name') return this.resolvePartnerDisplayName(item);
      if (key === 'partner_type') return this.partnerRoleLabel(item.partner_type);
      if (key === 'top_package_types') {
        return (item.top_package_types || [])
          .map((a) => `${this.localizePackageType(a)} (${Number(a.consumed_quantity || 0)})`)
          .join(', ');
      }
      if (key === 'active_period') return this.getPartnerColumnValue(item, 'active_period');
      if (key === 'share_quantity_pct') return `${this.fmtPct(item.share_quantity_pct)}%`;
      return item[key] ?? '';
    },

    getArticleColumnValue(item, key) {
      if (!item) return '';
      if (key === 'package_type_name') return this.localizePackageType(item);
      if (key === 'top_partner_name') {
        return item.top_partner_name
          ? this.resolvePartnerDisplayName({ partner_type: item.top_partner_type, partner_name: item.top_partner_name })
          : '';
      }
      return item[key];
    },
    getArticleSortValue(item, key) {
      if (!item) return null;
      if (key === 'package_type_name') return this.localizePackageType(item);
      if (key === 'top_partner_name') {
        return item.top_partner_name
          ? this.resolvePartnerDisplayName({ partner_type: item.top_partner_type, partner_name: item.top_partner_name })
          : '';
      }
      if (
        [
          'productions_count',
          'total_boxes',
          'total_consumed_quantity',
          'avg_unit_price',
          'total_cost',
          'share_quantity_pct',
        ].includes(key)
      ) {
        return Number(item[key] || 0);
      }
      return item[key];
    },
    getArticleExportValue(item, key) {
      if (!item) return '';
      if (key === 'package_type_name') return this.localizePackageType(item);
      if (key === 'top_partner_name') {
        return item.top_partner_name
          ? this.resolvePartnerDisplayName({ partner_type: item.top_partner_type, partner_name: item.top_partner_name })
          : '';
      }
      if (key === 'share_quantity_pct') return `${this.fmtPct(item.share_quantity_pct)}%`;
      return item[key] ?? '';
    },

    getLedgerColumnValue(item, key) {
      if (!item) return '';
      if (key === 'date') return this.formatDisplayDate(item.date);
      if (key === 'production_tracking_number') return this.formatProductionBadge(item);
      if (key === 'partner_name') return this.resolvePartnerDisplayName(item);
      if (key === 'package_type_name') return this.localizeLedgerPackageType(item);
      return item[key];
    },
    getLedgerSortValue(item, key) {
      if (!item) return null;
      if (key === 'date') return normalizeYmd(item.date);
      if (key === 'production_tracking_number') return this.formatProductionBadge(item);
      if (key === 'partner_name') return this.resolvePartnerDisplayName(item);
      if (key === 'package_type_name') return this.localizeLedgerPackageType(item);
      if (['nbr_box', 'multiplier', 'consumed_quantity', 'unit_price', 'total_cost'].includes(key)) {
        return Number(item[key] || 0);
      }
      return item[key];
    },
    getLedgerExportValue(item, key) {
      if (!item) return '';
      if (key === 'date') return normalizeYmd(item.date);
      if (key === 'production_tracking_number') return this.formatProductionBadge(item);
      if (key === 'partner_name') {
        return `${this.resolvePartnerDisplayName(item)} (${this.partnerRoleLabel(item.partner_type)})`;
      }
      if (key === 'package_type_name') return this.localizeLedgerPackageType(item);
      return item[key] ?? '';
    },

    // =========================================================================
    // FORMATTING & DOMAIN HELPERS
    // =========================================================================
    mergeById(primaryList, fallbackList) {
      const map = new Map();
      const addList = (arr) => {
        if (!Array.isArray(arr)) return;
        for (let i = 0; i < arr.length; i++) {
          const item = arr[i];
          if (item && item.id != null && !map.has(Number(item.id))) {
            map.set(Number(item.id), item);
          }
        }
      };
      addList(primaryList);
      addList(fallbackList);
      return [...map.values()];
    },
    localizePackageType(pt) {
      if (!pt) return '—';
      const lang = this.currentLang;
      return (
        pt[`name_${lang}`] ||
        pt.name ||
        pt.name_fr ||
        pt.name_en ||
        pt.name_es ||
        (pt.package_type_id ? `#${pt.package_type_id}` : (pt.id ? `#${pt.id}` : '—'))
      );
    },
    localizeLedgerPackageType(row) {
      if (!row) return '—';
      const lang = this.currentLang;
      return (
        row[`package_type_name_${lang}`] ||
        row.package_type_name ||
        row.package_type_name_fr ||
        row.package_type_name_en ||
        row.package_type_name_es ||
        (row.package_type_id ? `#${row.package_type_id}` : '—')
      );
    },
    resolvePartnerDisplayName(partner) {
      if (!partner) return '—';
      const type = String(partner.partner_type || '').toLowerCase();
      if (type === 'other' || partner.partner_key === 'other') {
        return this.$t('pkg_stats_other_bucket');
      }
      if (type === 'internal' && (!partner.partner_name || partner.partner_name.toLowerCase() === 'internal')) {
        return this.$t('pkg_stats_internal_only');
      }
      return partner.partner_name || this.$t('pkg_stats_internal_only');
    },
    resolveTimeSeriesPartnerLabel(entry) {
      if (!entry) return '—';
      if (entry.partner_key === 'other' || entry.partner_type === 'other') {
        return this.$t('pkg_stats_other_bucket');
      }
      return this.resolvePartnerDisplayName(entry);
    },
    resolveWarehouseLabel(w) {
      if (!w) return this.$t('spare_part_unassigned_warehouse');
      const rawName = String(w.warehouse_name || '').trim();
      if (w.warehouse_id == null || !rawName || rawName.toLowerCase() === 'unassigned') {
        return this.$t('spare_part_unassigned_warehouse');
      }
      return rawName;
    },
    partnerRoleColor(type) {
      const t = String(type || '').toLowerCase();
      if (t === 'supplier') return '#E65100';
      if (t === 'client') return '#00838F';
      return '#546E7A';
    },
    partnerRoleIcon(type) {
      const t = String(type || '').toLowerCase();
      if (t === 'supplier') return 'mdi-truck-delivery-outline';
      if (t === 'client') return 'mdi-account-tie-outline';
      return 'mdi-office-building-outline';
    },
    partnerRoleLabel(type) {
      const t = String(type || '').toLowerCase();
      if (t === 'supplier') return this.$t('supplier');
      if (t === 'client') return this.$t('client');
      if (t === 'other') return this.$t('pkg_stats_other_bucket');
      return this.$t('pkg_stats_internal_only');
    },
    formatProductionTypeLabel(val) {
      const key = String(val || '').toLowerCase();
      const map = {
        intern: 'intern',
        extern: 'extern',
        standard: 'standard',
        sous_traitance: 'sous_traitance',
        guano: 'guano',
        congele: 'frozen',
      };
      return map[key] ? this.$t(map[key]) : String(val || '—');
    },
    formatProductionBadge(row) {
      const trk = row?.production_tracking_number;
      if (Array.isArray(trk) && trk.length) return trk.join(', ');
      if (typeof trk === 'string' && trk.trim()) return trk.trim();
      return row?.production_id ? `#${row.production_id}` : '—';
    },
    medalClass(rank) {
      if (rank === 1) return 'pps-medal--gold';
      if (rank === 2) return 'pps-medal--silver';
      if (rank === 3) return 'pps-medal--bronze';
      return 'pps-medal--default';
    },
    partnerShareForMetric(partner) {
      if (!partner) return 0;
      if (this.chartMetric === 'cost') {
        return Number(partner.share_cost_pct ?? partner.share_quantity_pct ?? 0);
      }
      return Number(partner.share_quantity_pct ?? 0);
    },
    partnerArticlePct(article, partner) {
      const denom = Number(partner?.total_consumed_quantity || 0);
      if (denom <= 0) return 0;
      return Math.min(100, Math.round((Number(article?.consumed_quantity || 0) / denom) * 1000) / 10);
    },
    partnerPeriodPct(periodRow, partner) {
      const trend = Array.isArray(partner?.period_trend) ? partner.period_trend : [];
      const maxVal = trend.reduce((m, p) => Math.max(m, Number(p?.consumed_quantity || 0)), 0);
      if (maxVal <= 0) return 0;
      return Math.max(4, Math.min(100, Math.round((Number(periodRow?.consumed_quantity || 0) / maxVal) * 100)));
    },
    sumField(list, field) {
      if (!Array.isArray(list)) return 0;
      return list.reduce((acc, row) => acc + (Number(row?.[field]) || 0), 0);
    },
    formatDisplayDate(val) {
      if (!val) return '—';
      if (this.main?.formateDate) return this.main.formateDate(val);
      return normalizeYmd(val) || '—';
    },
    fmtMoney(val) {
      const num = Number(val || 0);
      if (this.main?.formatDisplayNumber) return this.main.formatDisplayNumber(num);
      return new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(num);
    },
    fmtQty(val) {
      const num = Number(val || 0);
      if (!Number.isFinite(num)) return '0';
      const isInt = Math.abs(num - Math.round(num)) < 0.005;
      return new Intl.NumberFormat('fr-FR', {
        minimumFractionDigits: isInt ? 0 : 2,
        maximumFractionDigits: 2,
      }).format(num);
    },
    fmtInt(val) {
      const num = Math.round(Number(val || 0));
      return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(num);
    },
    fmtPct(val) {
      const num = Number(val || 0);
      if (!Number.isFinite(num)) return '0.0';
      return num.toFixed(1);
    },
    fmtCompact(val) {
      const n = Number(val || 0);
      if (!Number.isFinite(n)) return '0';
      if (Math.abs(n) >= 1_000_000) return `${(n / 1_000_000).toFixed(1)}M`;
      if (Math.abs(n) >= 10_000) return `${(n / 1_000).toFixed(1)}k`;
      return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(n);
    },
    formatMultiplier(val) {
      const num = Number(val);
      if (!Number.isFinite(num)) return '1,00';
      return new Intl.NumberFormat('fr-FR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 4,
      }).format(num);
    },
    truncateLabel(str, maxLen = 22) {
      const s = String(str || '');
      return s.length > maxLen ? `${s.slice(0, maxLen - 1)}…` : s;
    },
  },
};
</script>

<style scoped>
.pps-workspace {
  font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
  padding: 4px 0 24px;
}

/* =========================================================
   SURFACE CARDS (Light & Dark Adaptive)
   ========================================================= */
.pps-card {
  position: relative;
  border-radius: 18px !important;
  overflow: hidden;
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.pps-light .pps-card {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(0, 137, 123, 0.16) !important;
  box-shadow: 0 2px 12px rgba(0, 105, 92, 0.04) !important;
}
.pps-dark .pps-card {
  background: #181d26 !important;
  border: 1px solid rgba(38, 166, 154, 0.16) !important;
  box-shadow: 0 4px 18px rgba(0, 0, 0, 0.28) !important;
}

/* Command Card Top Accent Stripe */
.pps-command-accent {
  height: 4px;
  background: linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%);
}

/* Compact Header Strip */
.pps-header-icon {
  width: 44px;
  height: 44px;
  border-radius: 13px;
  background: linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 50%, rgb(38, 166, 154) 100%);
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 4px 12px rgba(0, 137, 123, 0.28);
  flex-shrink: 0;
}
.pps-header-title {
  font-size: 17px;
  font-weight: 800;
  line-height: 1.25;
  letter-spacing: -0.2px;
  margin: 0;
}
.pps-header-subtitle {
  font-size: 12.5px;
  opacity: 0.72;
  line-height: 1.35;
}

/* Filter Controls Layout */
.pps-controls-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px 18px;
}
.pps-controls-row--secondary {
  justify-content: space-between;
}
.pps-control-group {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.pps-control-group--end {
  margin-left: auto;
}
.pps-control-label {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  opacity: 0.72;
  white-space: nowrap;
}
.pps-date-trigger {
  height: 34px !important;
  border-color: rgba(0, 137, 123, 0.42) !important;
}
.pps-calendar-popover {
  border: 1px solid rgba(0, 137, 123, 0.22);
}

.pps-border-top {
  border-top: 1px dashed rgba(0, 137, 123, 0.18);
}
.pps-border-bottom {
  border-bottom: 1px solid rgba(0, 137, 123, 0.14);
}
.pps-dark .pps-border-top,
.pps-dark .pps-border-bottom {
  border-color: rgba(255, 255, 255, 0.08);
}

/* Advanced Filters Drawer */
.pps-adv-drawer {
  border: 1.5px solid rgba(0, 137, 123, 0.18);
  background: rgba(0, 137, 123, 0.035);
}
.pps-dark .pps-adv-drawer {
  background: rgba(38, 166, 154, 0.06);
  border-color: rgba(38, 166, 154, 0.22);
}
.pps-input-field :deep(.v-field) {
  border-radius: 20px !important;
}

/* =========================================================
   5-CARD EXECUTIVE KPI GRID (ZERO CLS)
   ========================================================= */
.pps-kpi-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
}
@media (max-width: 1380px) {
  .pps-kpi-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}
@media (max-width: 900px) {
  .pps-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 599px) {
  .pps-kpi-grid {
    grid-template-columns: 1fr;
  }
}

.pps-kpi-card {
  position: relative;
  border-radius: 16px;
  padding: 16px 16px 14px;
  min-height: 124px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  overflow: hidden;
  transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
}
.pps-light .pps-kpi-card {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(15, 23, 42, 0.07);
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.035);
}
.pps-dark .pps-kpi-card {
  background: #181d26;
  border: 1px solid rgba(255, 255, 255, 0.08);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25);
}
.pps-kpi-card:hover {
  transform: translateY(-2px);
}
.pps-light .pps-kpi-card:hover {
  box-shadow: 0 6px 20px rgba(0, 105, 92, 0.09);
}
.pps-dark .pps-kpi-card:hover {
  box-shadow: 0 6px 22px rgba(0, 0, 0, 0.36);
}

/* Highlighted #00897B Top Consumer Spotlight Card */
.pps-light .pps-kpi--spotlight {
  background: linear-gradient(145deg, rgba(0, 137, 123, 0.08) 0%, rgba(38, 166, 154, 0.02) 100%);
  border: 1.5px solid rgba(0, 137, 123, 0.36);
}
.pps-dark .pps-kpi--spotlight {
  background: linear-gradient(145deg, rgba(0, 137, 123, 0.22) 0%, rgba(24, 29, 38, 0.96) 100%);
  border: 1.5px solid rgba(38, 166, 154, 0.45);
}
.pps-kpi--clickable {
  cursor: pointer;
}

.pps-kpi-bar {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 3.5px;
}
.pps-kpi--primary .pps-kpi-bar {
  background: linear-gradient(90deg, #00695C, #26A69A);
}
.pps-kpi--amber .pps-kpi-bar {
  background: linear-gradient(90deg, #E65100, #F59E0B);
}
.pps-kpi--spotlight .pps-kpi-bar {
  background: linear-gradient(90deg, #00695C, #00897B, #F59E0B);
}
.pps-kpi--cyan .pps-kpi-bar {
  background: linear-gradient(90deg, #006064, #00838F);
}
.pps-kpi--slate .pps-kpi-bar {
  background: linear-gradient(90deg, #37474F, #546E7A);
}

.pps-kpi-label {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.42px;
  color: #64748b;
  line-height: 1.25;
}
.pps-dark .pps-kpi-label {
  color: #94a3b8;
}
.pps-kpi-label--spotlight {
  color: #00695C;
}
.pps-dark .pps-kpi-label--spotlight {
  color: #80CBC4;
}

.pps-kpi-icon {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.pps-kpi-icon--primary {
  background: rgba(0, 137, 123, 0.12);
}
.pps-kpi-icon--amber {
  background: rgba(245, 158, 11, 0.14);
}
.pps-kpi-icon--crown {
  background: rgba(245, 158, 11, 0.18);
  border: 1px solid rgba(245, 158, 11, 0.34);
}
.pps-kpi-icon--cyan {
  background: rgba(0, 131, 143, 0.13);
}
.pps-kpi-icon--slate {
  background: rgba(84, 110, 122, 0.14);
}

.pps-kpi-value {
  font-size: 21px;
  font-weight: 800;
  line-height: 1.2;
  letter-spacing: -0.3px;
  margin-bottom: 4px;
}
.pps-kpi-unit {
  font-size: 12px;
  font-weight: 600;
  opacity: 0.8;
}
.pps-kpi-entity {
  font-size: 15px;
  font-weight: 800;
  line-height: 1.25;
}
.pps-kpi-empty {
  font-size: 20px;
  font-weight: 700;
  opacity: 0.4;
}
.pps-kpi-sub {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 11.5px;
  color: #64748b;
  flex-wrap: nowrap;
  overflow: hidden;
}
.pps-dark .pps-kpi-sub {
  color: #94a3b8;
}
.pps-amber-text {
  color: #D97706;
}
.pps-dark .pps-amber-text {
  color: #FBBF24;
}

/* Tabular Numbers */
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

/* =========================================================
   CHARTS, PODIUM RANKING & EMPTY STATES
   ========================================================= */
.pps-section-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}
.pps-mini-legend {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  font-weight: 600;
  opacity: 0.8;
}
.pps-mini-legend-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  display: inline-block;
}

.pps-chart-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 20px;
}

.pps-donut-skel {
  position: relative;
  width: 196px;
  height: 196px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.pps-donut-skel-hole {
  position: absolute;
  width: 122px;
  height: 122px;
  border-radius: 50%;
  background: rgb(var(--v-theme-surface));
}
.pps-dark .pps-donut-skel-hole {
  background: #181d26;
}

/* Executive Podium Ranking List */
.pps-podium-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  height: 320px;
  overflow-y: auto;
  padding-right: 4px;
  scrollbar-width: thin;
  scrollbar-color: rgba(0, 137, 123, 0.25) transparent;
}
.pps-podium-list::-webkit-scrollbar {
  width: 4px;
}
.pps-podium-list::-webkit-scrollbar-thumb {
  background: rgba(0, 137, 123, 0.28);
  border-radius: 999px;
}

.pps-podium-item {
  padding: 10px 12px;
  border-radius: 12px;
  transition: background-color 0.16s ease, border-color 0.16s ease, transform 0.14s ease;
}
.pps-light .pps-podium-item {
  background: #f8fafc;
  border: 1px solid rgba(15, 23, 42, 0.06);
}
.pps-dark .pps-podium-item {
  background: #1f2633;
  border: 1px solid rgba(255, 255, 255, 0.06);
}
.pps-podium-item--interactive {
  cursor: pointer;
}
.pps-light .pps-podium-item--interactive:hover {
  background: rgba(0, 137, 123, 0.06);
  border-color: rgba(0, 137, 123, 0.28);
}
.pps-dark .pps-podium-item--interactive:hover {
  background: rgba(38, 166, 154, 0.12);
  border-color: rgba(38, 166, 154, 0.35);
}
.pps-podium-item--active {
  border-color: #00897B !important;
  box-shadow: inset 3px 0 0 #00897B;
}

/* Medal Badges (#1 Gold, #2 Silver, #3 Bronze) */
.pps-medal-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 10.5px;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 9999px;
  line-height: 1.25;
  flex-shrink: 0;
  font-variant-numeric: tabular-nums;
}
.pps-medal--gold {
  background: rgba(245, 158, 11, 0.18);
  color: #B45309;
  border: 1px solid rgba(245, 158, 11, 0.45);
}
.pps-dark .pps-medal--gold {
  background: rgba(245, 158, 11, 0.22);
  color: #FCD34D;
}
.pps-medal--silver {
  background: rgba(148, 163, 184, 0.2);
  color: #334155;
  border: 1px solid rgba(148, 163, 184, 0.45);
}
.pps-dark .pps-medal--silver {
  background: rgba(148, 163, 184, 0.22);
  color: #E2E8F0;
}
.pps-medal--bronze {
  background: rgba(230, 81, 0, 0.14);
  color: #BF360C;
  border: 1px solid rgba(230, 81, 0, 0.35);
}
.pps-dark .pps-medal--bronze {
  background: rgba(230, 81, 0, 0.22);
  color: #FDBA74;
}
.pps-medal--default {
  background: rgba(84, 110, 122, 0.12);
  color: #475569;
}
.pps-dark .pps-medal--default {
  background: rgba(148, 163, 184, 0.14);
  color: #CBD5E1;
}

.pps-article-mini-chip {
  height: 19px !important;
  font-size: 10px !important;
}

/* =========================================================
   EXPANDED ROW WORKSPACE (Partner Ranking Table)
   ========================================================= */
.pps-expand-panel {
  padding: 4px 2px;
}
.pps-expand-box {
  padding: 12px 14px;
  border-radius: 12px;
}
.pps-light .pps-expand-box {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(0, 137, 123, 0.16);
}
.pps-dark .pps-expand-box {
  background: #141922;
  border: 1px solid rgba(38, 166, 154, 0.18);
}

.pps-expand-article-row {
  padding: 6px 8px;
  border-radius: 8px;
  background: rgba(0, 137, 123, 0.04);
}
.pps-dark .pps-expand-article-row {
  background: rgba(38, 166, 154, 0.07);
}

.pps-timeline-bars {
  display: flex;
  flex-direction: column;
  gap: 7px;
  max-height: 220px;
  overflow-y: auto;
  padding-right: 4px;
}
.pps-timeline-row {
  display: grid;
  grid-template-columns: 78px 1fr auto;
  align-items: center;
  gap: 10px;
  font-size: 11.5px;
}
.pps-timeline-period {
  font-weight: 700;
  opacity: 0.78;
}
.pps-timeline-track {
  height: 8px;
  border-radius: 9999px;
  background: rgba(0, 137, 123, 0.1);
  overflow: hidden;
}
.pps-dark .pps-timeline-track {
  background: rgba(255, 255, 255, 0.08);
}
.pps-timeline-fill {
  height: 100%;
  border-radius: 9999px;
  transition: width 0.25s ease;
}
.pps-timeline-val {
  white-space: nowrap;
  text-align: right;
}

/* Sticky Footer Custom Cells & Pills (Scoped overflow guard matching ErpDataTable) */
.pps-tfoot-td {
  padding: 8px 6px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
}
.pps-tfoot-td .erp-tfoot-summary-tag {
  max-width: 100%;
  overflow: hidden;
}
.pps-tfoot-td .erp-tfoot-summary-tag__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.pps-tfoot-td .erp-tfoot-metric {
  max-width: 100%;
  overflow: hidden;
}
.pps-tfoot-td .erp-tfoot-metric__val {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
