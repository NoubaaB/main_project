<template>
  <div class="main-dashboard pa-2 pa-sm-4 pb-16">
    <!-- 1. Atmospheric Executive Hero Header -->
    <div class="md-hero mb-6 elevation-2">
      <div class="hero-ambient-glow"></div>
      <div class="md-hero-inner pa-5 pa-sm-6">
        <div class="d-flex align-center justify-space-between flex-wrap ga-4" style="min-width: 0; max-width: 100%;">
          <!-- Left: Icon, Title & Executive Pill -->
          <div class="d-flex align-center ga-3 ga-sm-4 min-w-0" style="max-width: 100%;">
            <div class="md-hero-icon flex-shrink-0">
              <v-icon size="28" color="white">mdi-chart-box-multiple-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <h1 class="md-hero-title text-white">{{ $t('main_dashboard') }}</h1>
                <span class="hub-pill">
                  <span class="hub-dot"></span>
                  {{ $t('active_charts_overview') }}
                </span>
              </div>
              <div class="text-white text-caption mt-1" style="opacity: 0.88; font-size: 12.5px; line-height: 1.4;">
                {{ $t('custom_charts_subtitle') }}
              </div>
            </div>
          </div>

          <!-- Right: Glass Status Pills & Actions -->
          <div class="d-flex align-center ga-2 flex-wrap" style="min-width: 0; max-width: 100%;">
            <v-chip variant="flat" size="small" class="hero-chip font-weight-medium">
              <v-icon start size="14">mdi-chart-bell-curve</v-icon>
              <span class="fnm-currency-num mr-1">{{ activeCharts.length }}</span>
              {{ $t('active_charts') }}
            </v-chip>

            <v-chip variant="flat" size="small" class="hero-chip font-weight-medium">
              <v-icon start size="14">mdi-numeric-1-box-outline</v-icon>
              <span class="fnm-currency-num mr-1">{{ kpiCharts.length }}</span>
              {{ $t('kpi_statistics') }}
            </v-chip>

            <v-tooltip :text="$t('last_synced')" location="bottom">
              <template #activator="{ props: syncTipProps }">
                <v-chip v-bind="syncTipProps" variant="flat" size="small" class="hero-chip font-weight-medium fnm-currency-num">
                  <v-icon start size="14">mdi-clock-check-outline</v-icon>
                  {{ lastSyncedTime || '--:--:--' }}
                </v-chip>
              </template>
            </v-tooltip>

            <v-chip variant="flat" size="small" class="hero-chip font-weight-medium">
              <span class="ws-beacon-dot mr-2" :class="wsBeaconClass"></span>
              {{ wsBeaconLabel }}
            </v-chip>

            <v-btn
              variant="tonal"
              color="white"
              size="small"
              rounded="pill"
              :loading="refreshingAll"
              prepend-icon="mdi-refresh"
              class="hero-refresh-btn text-none font-weight-bold px-3"
              @click="refreshAllCharts"
            >
              {{ $t('refresh_all') }}
            </v-btn>

            <v-btn
              v-if="canManage"
              variant="flat"
              color="white"
              size="small"
              rounded="pill"
              :to="{ name: 'chart_management' }"
              class="manage-btn text-none font-weight-bold px-4"
            >
              <v-icon start size="16">mdi-cog-outline</v-icon>
              {{ $t('manage_charts') }}
            </v-btn>
          </div>
        </div>
      </div>
    </div>

    <!-- 2. Unified Command Toolbar (Date Range + Search, Type Filters & Reorder) -->
    <v-card v-if="loading || activeCharts.length" class="md-command-card rounded-xl border mb-6" elevation="0">
      <v-card-text class="pa-4 pa-sm-5">
        <!-- Dynamic Date Range Bar (Shown when any active chart is dynamic) -->
        <div v-if="hasDynamicCharts">
          <div class="d-flex align-center justify-space-between flex-wrap ga-3" style="min-width: 0; max-width: 100%;">
            <!-- Left: Title, Days Count & Active Date Span -->
            <div class="d-flex align-center ga-3 min-w-0" style="max-width: 100%;">
              <div class="date-hero-mini-icon">
                <v-icon size="20" color="#00838F">mdi-calendar-range</v-icon>
              </div>
              <div class="min-w-0">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="text-subtitle-2 font-weight-bold text-high-emphasis">{{ $t('dynamic_range') }}</span>
                  <v-chip size="x-small" variant="tonal" color="#00838F" class="font-weight-bold fnm-currency-num">
                    {{ dynamicDaysCount }} {{ $t('days_selected') }}
                  </v-chip>
                </div>
                <div class="text-caption text-medium-emphasis mt-1 fnm-currency-num">
                  {{ formatDateDisplay(dateRange.start) }} &rarr; {{ formatDateDisplay(dateRange.end) }}
                </div>
              </div>
            </div>

            <!-- Right: Quick Presets & Expandable Calendar Toggle -->
            <div class="d-flex align-center flex-wrap ga-2" style="min-width: 0; max-width: 100%;">
              <div class="presets-scroll-wrap">
                <SegmentedPillToggle
                  v-model="activePreset"
                  :items="presetItems"
                  color="#00838F"
                  :size="$vuetify.display.xs ? 'x-small' : 'small'"
                  @change="applyPreset"
                />
              </div>

              <v-divider vertical class="mx-1 d-none d-sm-block" style="height: 28px;"></v-divider>

              <v-btn
                size="small"
                rounded="pill"
                :variant="calendarExpanded ? 'flat' : 'outlined'"
                :color="calendarExpanded ? '#00838F' : undefined"
                :class="['custom-cal-btn text-none font-weight-medium', { 'text-white': calendarExpanded }]"
                @click="calendarExpanded = !calendarExpanded"
              >
                <v-icon start size="15">{{ calendarExpanded ? 'mdi-chevron-up' : 'mdi-calendar-edit' }}</v-icon>
                {{ calendarExpanded ? $t('collapse_calendar') : $t('expand_calendar') }}
              </v-btn>
            </div>
          </div>

          <!-- Expandable VCalendar -->
          <v-expand-transition>
            <div v-if="calendarExpanded" class="expanded-calendar-wrap mt-4 pt-4 border-t">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3 px-1">
                <span class="text-caption font-weight-medium text-medium-emphasis d-flex align-center">
                  <v-icon size="15" color="#00838F" class="mr-2">mdi-information-outline</v-icon>
                  {{ $t('dynamic_range_dashboard_hint') }}
                </span>
                <v-btn size="x-small" variant="tonal" color="#00838F" rounded="pill" class="px-3" @click="calendarExpanded = false">
                  <v-icon start size="14">mdi-check</v-icon>
                  {{ $t('done') }}
                </v-btn>
              </div>
              <DatePicker
                :is-dark="main.is_dark"
                v-model.range="dateRange"
                mode="date"
                :locale="main.lang?.short || 'en'"
                :max-date="new Date()"
                expanded
                color="teal"
                :columns="$vuetify.display.mdAndUp ? 2 : 1"
              />
            </div>
          </v-expand-transition>

          <v-divider class="my-4" />
        </div>

        <!-- Search, Match Counter, Reset & Reorder Mode Controls -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-3" style="min-width: 0; max-width: 100%;">
          <div class="d-flex align-center flex-wrap ga-3 flex-grow-1 min-w-0" style="max-width: 100%;">
            <v-text-field
              v-model="searchQuery"
              :placeholder="$t('search_charts_placeholder')"
              prepend-inner-icon="mdi-magnify"
              variant="outlined"
              rounded
              density="compact"
              color="#00838F"
              clearable
              hide-details
              :disabled="reorderMode"
              class="md-search-input flex-grow-1"
            />

            <v-chip
              size="small"
              variant="tonal"
              color="#00838F"
              class="font-weight-bold fnm-currency-num flex-shrink-0"
            >
              <v-icon start size="14">mdi-chart-areaspline</v-icon>
              {{ filteredCharts.length }} / {{ activeCharts.length }}
            </v-chip>

            <v-btn
              v-if="hasActiveFilters && !reorderMode"
              size="small"
              variant="tonal"
              color="warning"
              rounded="pill"
              prepend-icon="mdi-filter-remove-outline"
              class="text-none font-weight-bold flex-shrink-0"
              @click="resetFilters"
            >
              {{ $t('reset_filters') }}
            </v-btn>
          </div>

          <!-- Manager Reorder Mode Actions -->
          <div v-if="canManage && activeCharts.length > 1" class="d-flex align-center ga-2 flex-shrink-0">
            <v-btn
              v-if="!reorderMode"
              size="small"
              variant="outlined"
              color="#00838F"
              rounded="pill"
              prepend-icon="mdi-swap-vertical"
              class="text-none font-weight-bold px-3"
              @click="enterReorderMode"
            >
              {{ $t('reorder_mode') }}
            </v-btn>
            <template v-else>
              <v-btn
                size="small"
                variant="flat"
                color="#00838F"
                rounded="pill"
                prepend-icon="mdi-content-save-check-outline"
                :loading="savingOrder"
                class="text-white text-none font-weight-bold px-4"
                @click="saveOrder"
              >
                {{ $t('save_order') }}
              </v-btn>
              <v-btn
                size="small"
                variant="tonal"
                color="red-lighten-1"
                rounded="pill"
                prepend-icon="mdi-close"
                :disabled="savingOrder"
                class="text-none font-weight-bold"
                @click="cancelReorderMode"
              >
                {{ $t('cancel_reorder') }}
              </v-btn>
            </template>
          </div>
        </div>

        <!-- View / Type Filter Chips -->
        <div v-if="!reorderMode && activeCharts.length" class="d-flex align-center flex-wrap ga-2 mt-4">
          <v-chip
            v-for="ft in typeFilterOptions"
            :key="ft.value"
            size="small"
            :color="selectedTypeFilter === ft.value ? '#00838F' : undefined"
            :variant="selectedTypeFilter === ft.value ? 'flat' : 'outlined'"
            :class="['cursor-pointer font-weight-medium', { 'text-white': selectedTypeFilter === ft.value }]"
            @click="selectedTypeFilter = ft.value"
          >
            <v-icon
              start
              size="14"
              :color="selectedTypeFilter === ft.value ? 'white' : ft.color"
            >
              {{ ft.icon }}
            </v-icon>
            {{ ft.label }}
            <span class="ml-1 fnm-currency-num" style="opacity: 0.78;">({{ ft.count }})</span>
          </v-chip>
        </div>

        <!-- Reorder Mode Banner -->
        <v-alert
          v-else-if="reorderMode"
          variant="tonal"
          color="#00838F"
          density="compact"
          rounded="lg"
          icon="mdi-drag-variant"
          class="mt-4 text-caption font-weight-medium"
        >
          {{ $t('reorder_mode_hint') }}
        </v-alert>
      </v-card-text>
    </v-card>

    <!-- 3. Initial Cold Loading Skeleton State (Zero CLS, Theme-Adaptive Vuetify Skeletons) -->
    <div v-if="loading && !activeCharts.length">
      <section class="mb-6">
        <MainDashboardKpiGrid :loading="true" :skeleton-count="4" />
      </section>

      <section class="mb-4">
        <v-row>
          <v-col v-for="c in 2" :key="'cold-chart-skel-' + c" cols="12" lg="6">
            <v-card class="luxury-chart-skeleton rounded-xl border pa-5 pa-sm-6" elevation="0">
              <div class="d-flex align-start justify-space-between ga-3">
                <div class="d-flex align-start ga-3 flex-grow-1 min-w-0">
                  <v-skeleton-loader type="avatar" width="40" height="40" class="app-skel-cell app-skel-square flex-shrink-0" />
                  <div class="flex-grow-1 min-w-0">
                    <v-skeleton-loader type="text" width="52%" height="16" class="app-skel-cell mb-2" />
                    <v-skeleton-loader type="text" width="38%" height="12" class="app-skel-cell" />
                  </div>
                </div>
                <div class="d-flex align-center ga-1 flex-shrink-0">
                  <v-skeleton-loader type="button" width="32" height="32" class="app-skel-cell rounded-lg" />
                  <v-skeleton-loader type="button" width="32" height="32" class="app-skel-cell rounded-lg" />
                  <v-skeleton-loader type="button" width="32" height="32" class="app-skel-cell rounded-lg" />
                </div>
              </div>

              <div class="d-flex align-center ga-2 mt-3">
                <v-skeleton-loader type="chip" width="90" height="20" class="app-skel-cell rounded-pill" />
                <v-skeleton-loader type="chip" width="76" height="20" class="app-skel-cell rounded-pill" />
              </div>

              <v-divider class="my-4" />

              <div class="d-flex flex-column justify-space-between" style="height: 340px;">
                <div class="d-flex align-center justify-center ga-3 mb-2">
                  <v-skeleton-loader v-for="l in 3" :key="'cold-leg-' + c + '-' + l" type="chip" width="84" height="20" class="app-skel-cell rounded-pill" />
                </div>
                <v-skeleton-loader type="image" height="274" class="rounded-xl app-skel-transparent w-100" />
                <div class="d-flex justify-space-between ga-2 pt-2">
                  <v-skeleton-loader v-for="t in 6" :key="'cold-tick-' + c + '-' + t" type="text" width="44" height="12" class="app-skel-cell" />
                </div>
              </div>
            </v-card>
          </v-col>
        </v-row>
      </section>
    </div>

    <!-- 4. Empty State: No Active Charts Configured -->
    <div
      v-else-if="!activeCharts.length"
      class="empty-state-card text-center py-16 px-6 rounded-xl bg-surface mb-6"
    >
      <div class="empty-icon-badge mx-auto mb-4">
        <v-icon size="42" color="#00838F">mdi-chart-box-plus-outline</v-icon>
      </div>
      <div class="text-h6 font-weight-bold text-high-emphasis mb-2">{{ $t('no_charts_configured') }}</div>
      <div class="text-caption text-medium-emphasis mb-5 mx-auto" style="max-width: 440px;">
        {{ $t('create_first_chart_prompt') }}
      </div>
      <v-btn
        v-if="canManage"
        variant="flat"
        color="#00838F"
        rounded="pill"
        prepend-icon="mdi-plus"
        :to="{ name: 'chart_management' }"
        class="text-white text-none font-weight-bold px-5"
      >
        {{ $t('create_chart') }}
      </v-btn>
    </div>

    <!-- 5. Empty State: Search / Filter Returned Zero Matches -->
    <div
      v-else-if="!reorderMode && !filteredCharts.length"
      class="empty-state-card text-center py-14 px-6 rounded-xl bg-surface mb-6"
    >
      <div class="empty-icon-badge mx-auto mb-4">
        <v-icon size="38" color="#00838F">mdi-filter-off-outline</v-icon>
      </div>
      <div class="text-h6 font-weight-bold text-high-emphasis mb-2">{{ $t('no_charts_found_matching') }}</div>
      <div class="text-caption text-medium-emphasis mb-5 mx-auto" style="max-width: 420px;">
        {{ $t('adjust_filters_hint') }}
      </div>
      <v-btn
        variant="tonal"
        color="warning"
        rounded="pill"
        prepend-icon="mdi-filter-remove-outline"
        class="text-none font-weight-bold px-5"
        @click="resetFilters"
      >
        {{ $t('reset_filters') }}
      </v-btn>
    </div>

    <!-- 6. Active Executive Dashboard Sections -->
    <template v-else>
      <!-- 6A. Separate Executive KPI Strip -->
      <section v-if="displayedKpiCharts.length" class="mb-6">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
          <div class="d-flex align-center ga-2">
            <v-icon size="19" color="#00838F">mdi-view-grid-plus-outline</v-icon>
            <h2 class="text-subtitle-1 font-weight-bold text-high-emphasis">
              {{ $t('kpi_statistics') }}
            </h2>
            <v-chip size="x-small" variant="tonal" color="#00838F" class="font-weight-bold fnm-currency-num">
              {{ displayedKpiCharts.length }}
            </v-chip>
          </div>
        </div>

        <MainDashboardKpiGrid
          :charts="displayedKpiCharts"
          :chart-data-map="chartDataMap"
          :loading="loading"
          :refreshing-ids="refreshingIds"
          :can-manage="canManage"
          :reorder-mode="reorderMode"
          :date-range="dateRange"
          @refresh="refreshChart"
          @edit="editChart"
          @move="moveKpiItem"
          @update:charts="onKpiOrderUpdate"
        />
      </section>

      <!-- 6B. Luxury Analytics Chart Cards Grid -->
      <section v-if="displayedAnalyticsCharts.length" class="mb-4">
        <div v-if="displayedKpiCharts.length" class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
          <div class="d-flex align-center ga-2">
            <v-icon size="19" color="#00838F">mdi-chart-areaspline</v-icon>
            <h2 class="text-subtitle-1 font-weight-bold text-high-emphasis">
              {{ $t('charts_analytics_list') }}
            </h2>
            <v-chip size="x-small" variant="tonal" color="#00838F" class="font-weight-bold fnm-currency-num">
              {{ displayedAnalyticsCharts.length }}
            </v-chip>
          </div>
        </div>

        <draggable
          v-model="draggableAnalyticsCharts"
          :disabled="!reorderMode"
          item-key="id"
          tag="div"
          class="v-row"
          handle=".chart-drag-handle"
          :animation="200"
          ghost-class="chart-reorder-ghost"
        >
          <template #item="{ element: chart, index }">
            <v-col
              cols="12"
              :lg="chart.grid_cols || 6"
            >
              <MainDashboardChartCard
                :chart="chart"
                :chart-data="chartDataMap[chart.id] || null"
                :refreshing="Boolean(refreshingIds[chart.id])"
                :can-manage="canManage"
                :reorder-mode="reorderMode"
                :is-first="index === 0"
                :is-last="index === displayedAnalyticsCharts.length - 1"
                :date-range="dateRange"
                @refresh="refreshChart"
                @edit="editChart"
                @move="moveAnalyticsItem"
              />
            </v-col>
          </template>
        </draggable>
      </section>
    </template>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="snackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="440"
      @update:modelValue="onSnackbarVisibility"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        :color="snackbar.color === 'error' ? 'error' : '#00838F'"
        height="3"
        class="mb-2"
        rounded
      ></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="snackbar.color === 'error' ? 'error' : (snackbar.color === 'info' ? '#00838F' : (snackbar.color || 'success'))" class="mr-2">
          {{ snackbar.color === 'error' ? 'mdi-alert-circle' : (snackbar.color === 'info' ? 'mdi-sync' : 'mdi-check-circle') }}
        </v-icon>
        <span class="font-weight-bold text-subtitle-2">{{ snackbar.text }}</span>
      </div>
      <div v-if="snackbar.chartTitle || snackbar.detail || snackbar.actor" class="d-flex flex-column ga-1 text-caption ms-7 mt-1">
        <div v-if="snackbar.chartTitle">
          <v-icon size="13" color="#00838F" class="mr-1">mdi-chart-areaspline</v-icon>
          <strong>{{ snackbar.chartTitle }}</strong>
          <span v-if="snackbar.chartType" class="text-medium-emphasis"> • {{ snackbar.chartType }}</span>
          <span v-if="snackbar.seriesCount !== null && snackbar.seriesCount !== undefined" class="text-medium-emphasis"> • {{ snackbar.seriesCount }} {{ $t('series') }}</span>
        </div>
        <div v-if="snackbar.detail" class="text-medium-emphasis">
          <v-icon size="13" color="#00838F" class="mr-1">mdi-information-outline</v-icon>
          {{ snackbar.detail }}
        </div>
        <div v-if="snackbar.actor" class="text-medium-emphasis">
          <v-icon size="13" color="#0284c7" class="mr-1">mdi-account-outline</v-icon>
          {{ $t('performed_by') }}: <strong>{{ snackbar.actor }}</strong>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="snackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import draggable from 'vuedraggable';
import moment from 'moment';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import mitt from '@/plugins/mitt.js';
import { useCustomChart } from '@/stores/CustomChart';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { usePwa } from '@/stores/pwa';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import { getChartTypeIcon, getChartTypeColor, getChartTypeName } from '@/utils/chartMetadata';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import MainDashboardKpiGrid from './MainDashboardKpiGrid.vue';
import MainDashboardChartCard from './MainDashboardChartCard.vue';

const CHART_DATA_MODELS = new Set([
  'Charge',
  'DetailCharge',
  'Production',
  'DetailProduction',
  'DetailProductionPackage',
  'PackageSecondaryConfig',
  'Shipping',
  'DetailShipping',
  'Inventory',
  'DetailInventory',
  'WarehouseTransfer',
  'DetailWarehouseTransfer',
  'SupplierInvoice',
  'ClientInvoice',
  'SupplierPayment',
  'ClientPayment',
  'SupplierPaymentOrder',
  'FortnightActivity',
  'Workforce',
  'StaticCharge',
  'CostConfiguration',
  'OrderTransfer',
  'StorageInvoice',
  'Warehouse',
  'WarehouseBalance',
  'WarehouseBalanceOperation',
  'FishType',
  'ChargeCategory',
  'ProductionCategory',
  'ShippingCategory',
]);

const CHART_TYPE_ORDER = ['mixed', 'bar', 'line', 'area', 'donut', 'pie', 'radar', 'scatter', 'polarArea'];

export default {
  name: 'MainDashboard',
  components: {
    draggable,
    DatePicker,
    SegmentedPillToggle,
    MainDashboardKpiGrid,
    MainDashboardChartCard,
  },
  data() {
    return {
      loading: false,
      refreshingAll: false,
      refreshingIds: {},
      chartDataMap: {},
      _isActive: true,
      _chartsDirty: false,
      _lastWsSeq: getWsReconnectSeq(),
      _wsRefreshTimer: null,
      _lastDynamicRangeKey: '',
      _chartQuerySigs: {},
      lastSyncedAt: null,
      wsState: typeof window !== 'undefined' && window.Echo?.connector?.pusher?.connection?.state
        ? window.Echo.connector.pusher.connection.state
        : 'connected',

      dateRange: {
        start: new Date(new Date().getFullYear(), 0, 1),
        end: new Date(),
      },
      calendarExpanded: false,
      activePreset: 'ytd',

      searchQuery: '',
      selectedTypeFilter: 'all',

      reorderMode: false,
      savingOrder: false,
      reorderKpis: [],
      reorderAnalytics: [],

      snackbar: {
        show: false,
        text: '',
        color: 'success',
        chartTitle: '',
        chartType: '',
        seriesCount: null,
        detail: '',
        actor: '',
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    store() { return useCustomChart(); },
    auth() { return useAuth(); },
    main() { return useMain(); },
    pwa() { return usePwa(); },

    activeCharts() {
      return this.store.sortedCharts.filter(c => c.is_active);
    },

    kpiCharts() {
      return this.activeCharts.filter(c => c.display_type === 'statistic');
    },

    analyticsCharts() {
      return this.activeCharts.filter(c => c.display_type !== 'statistic');
    },

    canManage() {
      return this.auth.isSuperAdmin || this.auth.hasPermission('settings.charts');
    },

    hasDynamicCharts() {
      return this.activeCharts.some(c => c.date_range_type === 'dynamic');
    },

    dynamicDaysCount() {
      if (!this.dateRange.start || !this.dateRange.end) return 0;
      return Math.max(1, moment(this.dateRange.end).diff(moment(this.dateRange.start), 'days') + 1);
    },

    presetItems() {
      return [
        { value: '7d', label: this.$t('last_7_days') },
        { value: '30d', label: this.$t('last_30_days') },
        { value: 'month', label: this.$t('this_month') },
        { value: '90d', label: this.$t('last_90_days') },
        { value: 'ytd', label: this.$t('this_year') },
      ];
    },

    lastSyncedTime() {
      if (!this.lastSyncedAt) return '';
      return moment(this.lastSyncedAt).format('HH:mm:ss');
    },

    wsBeaconClass() {
      if (!this.pwa.is_online || this.wsState === 'disconnected' || this.wsState === 'error') {
        return 'ws-beacon-dot--offline';
      }
      if (this.wsState === 'connecting' || this.wsState === 'initialized') {
        return 'ws-beacon-dot--connecting';
      }
      return 'ws-beacon-dot--online';
    },

    wsBeaconLabel() {
      if (!this.pwa.is_online || this.wsState === 'disconnected' || this.wsState === 'error') {
        return this.$t('offline');
      }
      if (this.wsState === 'connecting' || this.wsState === 'initialized') {
        return this.$t('connecting');
      }
      return this.$t('live_sync_active');
    },

    typeFilterOptions() {
      const counts = {};
      this.analyticsCharts.forEach(c => {
        const t = c.chart_type || 'bar';
        counts[t] = (counts[t] || 0) + 1;
      });

      const options = [
        {
          value: 'all',
          label: this.$t('all_types'),
          icon: 'mdi-view-dashboard-outline',
          color: '#00838F',
          count: this.activeCharts.length,
        },
      ];

      if (this.kpiCharts.length > 0) {
        options.push({
          value: 'statistic',
          label: this.$t('kpi_statistics'),
          icon: getChartTypeIcon('statistic'),
          color: getChartTypeColor('statistic'),
          count: this.kpiCharts.length,
        });
      }

      const presentTypes = Object.keys(counts).sort((a, b) => {
        const ia = CHART_TYPE_ORDER.indexOf(a);
        const ib = CHART_TYPE_ORDER.indexOf(b);
        return (ia === -1 ? 999 : ia) - (ib === -1 ? 999 : ib);
      });

      presentTypes.forEach(type => {
        options.push({
          value: type,
          label: getChartTypeName(type, this.$t),
          icon: getChartTypeIcon(type),
          color: getChartTypeColor(type),
          count: counts[type],
        });
      });

      return options;
    },

    hasActiveFilters() {
      return Boolean((this.searchQuery && this.searchQuery.trim()) || this.selectedTypeFilter !== 'all');
    },

    filteredCharts() {
      let list = this.activeCharts;

      if (this.selectedTypeFilter === 'statistic') {
        list = list.filter(c => c.display_type === 'statistic');
      } else if (this.selectedTypeFilter !== 'all') {
        list = list.filter(c => c.display_type !== 'statistic' && c.chart_type === this.selectedTypeFilter);
      }

      const q = (this.searchQuery || '').toLowerCase().trim();
      if (q) {
        list = list.filter(c => {
          const titleMatch = (c.title || '').toLowerCase().includes(q);
          const typeKey = c.display_type === 'statistic' ? 'statistic' : c.chart_type;
          const typeMatch = (c.chart_type || '').toLowerCase().includes(q) ||
            getChartTypeName(typeKey, this.$t).toLowerCase().includes(q);
          const seriesMatch = (c.series || []).some(s =>
            (s.name || '').toLowerCase().includes(q) ||
            (s.data_source || '').toLowerCase().includes(q) ||
            (s.aggregate_field || '').toLowerCase().includes(q) ||
            (s.measure_unit || '').toLowerCase().includes(q)
          );
          return titleMatch || typeMatch || seriesMatch;
        });
      }

      return list;
    },

    displayedKpiCharts() {
      if (this.reorderMode) return this.reorderKpis;
      return this.filteredCharts.filter(c => c.display_type === 'statistic');
    },

    displayedAnalyticsCharts() {
      if (this.reorderMode) return this.reorderAnalytics;
      return this.filteredCharts.filter(c => c.display_type !== 'statistic');
    },

    draggableAnalyticsCharts: {
      get() {
        return this.displayedAnalyticsCharts;
      },
      set(val) {
        this.reorderAnalytics = val;
      },
    },

    activeChartsQuerySignature() {
      return JSON.stringify(
        this.activeCharts.map(c => ({
          id: c.id,
          updated_at: c.updated_at || '',
          date_range_type: c.date_range_type,
          fixed_month: c.fixed_month,
          fixed_year: c.fixed_year,
          dynamic_start: c.dynamic_start,
          dynamic_end: c.dynamic_end,
          chart_type: c.chart_type,
          display_type: c.display_type,
          series: (c.series || []).map(s => ({
            id: s.id,
            is_visible: s.is_visible,
            data_source: s.data_source,
            aggregate_field: s.aggregate_field,
            aggregate_function: s.aggregate_function,
            group_by: s.group_by,
            filters: s.filters,
            is_formula: s.is_formula,
            formula_expression: s.formula_expression,
            sort_order: s.sort_order,
          })),
        }))
      );
    },
  },
  async mounted() {
    this._isActive = true;
    this._lastDynamicRangeKey = `${this.formatDateForApi(this.dateRange.start)}_${this.formatDateForApi(this.dateRange.end)}`;
    mitt.on('model-changed', this.onModelChanged);
    window.addEventListener('websocket:status', this.onWsStatusEvent);
    this.detectActivePreset(this.dateRange);

      if (!this.store.list.length) {
        this.loading = true;
        await this.store.fetch();
      }
      this.syncChartQuerySigs();
      await this.loadAllChartData(false, { silent: false });
  },
  activated() {
    this._isActive = true;
    if (this._chartsDirty || hasMissedWsSince(this._lastWsSeq)) {
      this._chartsDirty = false;
      this.store.invalidateAllCache();
      this.loadAllChartData(true, { silent: true });
    }
  },
  deactivated() {
    this._isActive = false;
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
      this._chartsDirty = true;
    }
  },
  beforeUnmount() {
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
    }
    window.clearInterval(this.snackbarTimer);
    window.removeEventListener('websocket:status', this.onWsStatusEvent);
    mitt.off('model-changed', this.onModelChanged);
  },
  methods: {
    onWsStatusEvent(event) {
      const state = event?.detail?.state;
      if (state) {
        this.wsState = state;
      }
    },

    onSnackbarVisibility(val) {
      if (!val) {
        window.clearInterval(this.snackbarTimer);
      }
    },

    showSummarySnackbar({ text, color = 'success', chart = null, detail = '', actor = '' }) {
      window.clearInterval(this.snackbarTimer);
      this.snackbar = {
        show: true,
        text,
        color,
        chartTitle: chart?.title || '',
        chartType: chart?.chart_type
          ? getChartTypeName(chart.display_type === 'statistic' ? 'statistic' : chart.chart_type, this.$t)
          : '',
        seriesCount: Array.isArray(chart?.series) ? chart.series.length : null,
        detail,
        actor,
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = window.setInterval(() => {
        this.snackbarProgress -= 1.25;
        if (this.snackbarProgress <= 0) {
          window.clearInterval(this.snackbarTimer);
        }
      }, 100);
    },

    applyPreset(id) {
      this.activePreset = id;
      const today = moment().endOf('day').toDate();
      let start = moment().subtract(30, 'days').startOf('day').toDate();

      if (id === '7d') {
        start = moment().subtract(6, 'days').startOf('day').toDate();
      } else if (id === '30d') {
        start = moment().subtract(29, 'days').startOf('day').toDate();
      } else if (id === 'month') {
        start = moment().startOf('month').toDate();
      } else if (id === '90d') {
        start = moment().subtract(89, 'days').startOf('day').toDate();
      } else if (id === 'ytd') {
        start = moment().startOf('year').toDate();
      }

      this.dateRange = { start, end: today };
    },

    detectActivePreset(range) {
      if (!range?.start || !range?.end) return;
      const diff = moment(range.end).diff(moment(range.start), 'days');
      if (diff === 6) this.activePreset = '7d';
      else if (diff === 29 || diff === 30) this.activePreset = '30d';
      else if (diff >= 88 && diff <= 91) this.activePreset = '90d';
      else if (moment(range.start).isSame(moment().startOf('month'), 'day')) this.activePreset = 'month';
      else if (moment(range.start).isSame(moment().startOf('year'), 'day')) this.activePreset = 'ytd';
      else this.activePreset = 'custom';
    },

    formatDateForApi(d) {
      if (!d) return null;
      const dt = d instanceof Date ? d : new Date(d);
      if (Number.isNaN(dt.getTime())) return null;
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },

    formatDateDisplay(d) {
      if (!d) return '-';
      return this.main.formateDate(d);
    },

    getDynamicDateParams() {
      return {
        start: this.formatDateForApi(this.dateRange.start),
        end: this.formatDateForApi(this.dateRange.end),
      };
    },

    resetFilters() {
      this.searchQuery = '';
      this.selectedTypeFilter = 'all';
    },

    enterReorderMode() {
      this.resetFilters();
      this.reorderKpis = [...this.kpiCharts];
      this.reorderAnalytics = [...this.analyticsCharts];
      this.reorderMode = true;
    },

    cancelReorderMode() {
      this.reorderMode = false;
      this.reorderKpis = [];
      this.reorderAnalytics = [];
    },

    onKpiOrderUpdate(nextList) {
      this.reorderKpis = [...nextList];
    },

    moveInArray(list, id, direction) {
      const idx = list.findIndex(c => c.id === id);
      if (idx === -1) return list;
      const targetIdx = idx + direction;
      if (targetIdx < 0 || targetIdx >= list.length) return list;
      const copy = [...list];
      const [moved] = copy.splice(idx, 1);
      copy.splice(targetIdx, 0, moved);
      return copy;
    },

    moveKpiItem({ id, direction }) {
      this.reorderKpis = this.moveInArray(this.reorderKpis, id, direction);
    },

    moveAnalyticsItem({ id, direction }) {
      this.reorderAnalytics = this.moveInArray(this.reorderAnalytics, id, direction);
    },

    async saveOrder() {
      this.savingOrder = true;
      try {
        const orderedActive = [...this.reorderKpis, ...this.reorderAnalytics];
        const activeIds = new Set(orderedActive.map(c => c.id));
        const inactive = this.store.sortedCharts.filter(c => !activeIds.has(c.id));
        const combined = [...orderedActive, ...inactive];
        const items = combined.map((c, idx) => ({
          id: c.id,
          display_order: idx,
        }));

        await this.store.reorder(items);
        mitt.emit('model-changed', {
          model: 'CustomChart',
          action: 'updated',
          record_id: 0,
          record_data: { is_bulk_summary: false, reordered: true, items },
          _local: true,
        });

        this.reorderMode = false;
        this.reorderKpis = [];
        this.reorderAnalytics = [];

        this.showSummarySnackbar({
          text: this.$t('order_saved_success'),
          color: 'success',
          detail: `${orderedActive.length} ${this.$t('charts')}`,
        });
      } catch {
        this.showSummarySnackbar({
          text: this.$t('chart_order_save_failed'),
          color: 'error',
        });
      } finally {
        this.savingOrder = false;
      }
    },

    applyRemoteReorder(items) {
      if (!Array.isArray(items)) return;
      const orderMap = new Map(items.map(it => [Number(it.id), Number(it.display_order)]));
      this.store.list.forEach(c => {
        if (orderMap.has(Number(c.id))) {
          c.display_order = orderMap.get(Number(c.id));
        }
      });
      if (this.reorderMode) {
        this.reorderKpis = [...this.kpiCharts];
        this.reorderAnalytics = [...this.analyticsCharts];
      }
    },

    onModelChanged(d) {
      if (!d || !d.model) return;
      const { model, action, recordId, recordData, isLocal } = extractWsPayload(d);
      const isOwnAction = isLocal || Boolean(
        d.actor_id && this.auth.user?.id && Number(d.actor_id) === Number(this.auth.user.id)
      );

      // Handle CustomChart CRUD & Reorder events smoothly without full-page flicker
      if (model === 'CustomChart') {
        if (recordData?.reordered && Array.isArray(recordData.items)) {
          this.applyRemoteReorder(recordData.items);
          this._lastWsSeq = getWsReconnectSeq();
          if (!isOwnAction && this._isActive) {
            this.showSummarySnackbar({
              text: this.$t('chart_reordered_success'),
              color: 'info',
              detail: `${recordData.items.length} ${this.$t('charts')}`,
              actor: d.user_name || '',
            });
          }
          return;
        }

        if (recordId) {
          this.store.invalidateCacheForChart(recordId);
        } else {
          this.store.invalidateAllCache();
        }

        if (!this._isActive) {
          this._chartsDirty = true;
          return;
        }

        if (action === 'deleted') {
          const nextMap = { ...this.chartDataMap };
          delete nextMap[recordId];
          this.chartDataMap = nextMap;
        } else if (recordId) {
          const isNowActive = this.activeCharts.some(c => Number(c.id) === Number(recordId));
          if (isNowActive) {
            this.refreshChart(recordId, { silent: true });
          } else {
            const nextMap = { ...this.chartDataMap };
            delete nextMap[recordId];
            this.chartDataMap = nextMap;
          }
        } else {
          this.loadAllChartData(true, { silent: true });
        }

        this._lastWsSeq = getWsReconnectSeq();

        if (!isOwnAction && action) {
          const msgMap = {
            created: this.$t('chart_saved_success'),
            updated: this.$t('chart_updated_success'),
            deleted: this.$t('chart_deleted_success'),
          };
          this.showSummarySnackbar({
            text: msgMap[action] || this.$t('data_synchronized'),
            color: action === 'deleted' ? 'error' : 'info',
            chart: recordData,
            actor: d.user_name || '',
          });
        }
        return;
      }

      // Handle underlying ERP operational data changes
      if (!CHART_DATA_MODELS.has(model)) return;

      this.store.invalidateAllCache();
      if (!this._isActive) {
        this._chartsDirty = true;
        return;
      }

      const actorName = !isOwnAction ? (d.user_name || '') : '';
      const changedModel = model;

      if (this._wsRefreshTimer) clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = setTimeout(async () => {
        this._wsRefreshTimer = null;
        if (!this._isActive) {
          this._chartsDirty = true;
          return;
        }
        await this.loadAllChartData(true, { silent: true });
        if (actorName) {
          this.showSummarySnackbar({
            text: this.$t('ws_data_synced'),
            color: 'info',
            detail: `${changedModel} • ${this.activeCharts.length} ${this.$t('active_charts')}`,
            actor: actorName,
          });
        }
      }, 550);
    },

    async loadAllChartData(forceRefresh = false, { silent = false } = {}) {
      const hasExistingData = Object.keys(this.chartDataMap).length > 0;
      if (!silent && !hasExistingData) {
        this.loading = true;
      }
      const dateParams = this.getDynamicDateParams();
      const promises = this.activeCharts.map(async (chart) => {
        try {
          const params = chart.date_range_type === 'dynamic' ? dateParams : null;
          const result = await this.store.fetchChartData(chart.id, forceRefresh, params);
          this.chartDataMap[chart.id] = result;
        } catch {
          /* skip individual chart failure cleanly */
        }
      });
      await Promise.all(promises);
      this.chartDataMap = { ...this.chartDataMap };
      this.lastSyncedAt = new Date();
      this._lastWsSeq = getWsReconnectSeq();
      if (!silent) {
        this.loading = false;
      }
    },

    async refreshAllCharts() {
      this.refreshingAll = true;
      try {
        this.store.invalidateAllCache();
        await this.loadAllChartData(true, { silent: true });
        this.showSummarySnackbar({
          text: this.$t('data_refreshed'),
          color: 'success',
          detail: `${this.activeCharts.length} ${this.$t('active_charts')}`,
        });
      } finally {
        this.refreshingAll = false;
      }
    },

    async refreshChart(chartId, { silent = false } = {}) {
      const chart = this.activeCharts.find(c => c.id === chartId);
      this.refreshingIds = { ...this.refreshingIds, [chartId]: true };
      try {
        const params = chart?.date_range_type === 'dynamic' ? this.getDynamicDateParams() : null;
        const result = await this.store.fetchChartData(chartId, true, params);
        this.chartDataMap = { ...this.chartDataMap, [chartId]: result };
        this.lastSyncedAt = new Date();
        if (!silent) {
          this.showSummarySnackbar({
            text: this.$t('data_refreshed'),
            color: 'success',
            chart,
          });
        }
      } finally {
        const nextIds = { ...this.refreshingIds };
        delete nextIds[chartId];
        this.refreshingIds = nextIds;
      }
    },

    async reloadDynamicCharts() {
      const dateParams = this.getDynamicDateParams();
      const dynamicCharts = this.activeCharts.filter(c => c.date_range_type === 'dynamic');
      if (!dynamicCharts.length) return;

      const nextRefreshing = { ...this.refreshingIds };
      dynamicCharts.forEach(c => { nextRefreshing[c.id] = true; });
      this.refreshingIds = nextRefreshing;

      try {
        await Promise.all(
          dynamicCharts.map(async (chart) => {
            try {
              const result = await this.store.fetchChartData(chart.id, true, dateParams);
              this.chartDataMap[chart.id] = result;
            } catch {
              /* skip */
            }
          })
        );
        this.chartDataMap = { ...this.chartDataMap };
        this.lastSyncedAt = new Date();
      } finally {
        const cleared = { ...this.refreshingIds };
        dynamicCharts.forEach(c => { delete cleared[c.id]; });
        this.refreshingIds = cleared;
      }
    },

    buildChartQuerySig(c) {
      return JSON.stringify({
        updated_at: c.updated_at || '',
        date_range_type: c.date_range_type,
        fixed_month: c.fixed_month,
        fixed_year: c.fixed_year,
        dynamic_start: c.dynamic_start,
        dynamic_end: c.dynamic_end,
        chart_type: c.chart_type,
        display_type: c.display_type,
        series: (c.series || []).map(s => ({
          id: s.id,
          is_visible: s.is_visible,
          data_source: s.data_source,
          aggregate_field: s.aggregate_field,
          aggregate_function: s.aggregate_function,
          group_by: s.group_by,
          filters: s.filters,
          is_formula: s.is_formula,
          formula_expression: s.formula_expression,
          sort_order: s.sort_order,
        })),
      });
    },

    syncChartQuerySigs() {
      const next = {};
      this.activeCharts.forEach(c => {
        next[c.id] = this.buildChartQuerySig(c);
      });
      this._chartQuerySigs = next;
    },

    editChart(chart) {
      this.$router.push({ name: 'chart_management', query: { edit: chart.id } });
    },
  },
  watch: {
    activeChartsQuerySignature(newSig, oldSig) {
      if (newSig === oldSig) return;
      const activeIds = new Set(this.activeCharts.map(c => c.id));
      const nextMap = { ...this.chartDataMap };
      let removed = false;
      Object.keys(nextMap).forEach(k => {
        if (!activeIds.has(Number(k))) {
          delete nextMap[k];
          removed = true;
        }
      });
      if (removed) this.chartDataMap = nextMap;

      const prevSigs = this._chartQuerySigs || {};
      const nextSigs = {};
      this.activeCharts.forEach(c => {
        const sig = this.buildChartQuerySig(c);
        nextSigs[c.id] = sig;
        const sigChanged = prevSigs[c.id] !== undefined && prevSigs[c.id] !== sig;
        const missingData = !this.chartDataMap[c.id];
        if ((sigChanged || missingData) && !this.refreshingIds[c.id] && this._isActive) {
          this.refreshChart(c.id, { silent: true });
        }
      });
      this._chartQuerySigs = nextSigs;
    },
    dateRange: {
      handler(val) {
        if (!val?.start || !val?.end) return;
        const nextKey = `${this.formatDateForApi(val.start)}_${this.formatDateForApi(val.end)}`;
        if (nextKey === this._lastDynamicRangeKey) return;
        this._lastDynamicRangeKey = nextKey;
        this.detectActivePreset(val);
        this.reloadDynamicCharts();
      },
      deep: true,
    },
  },
};
</script>

<style scoped>
.main-dashboard {
  font-family: 'Inter', sans-serif;
  max-width: 100%;
  overflow-x: clip;
  padding-bottom: 88px !important;
}

.md-hero {
  position: relative;
  background: linear-gradient(135deg, #006064 0%, #00838F 45%, #00ACC1 100%);
  border-radius: 20px;
  overflow: hidden;
  border: 1px solid rgba(0, 172, 193, 0.25);
}

.hero-ambient-glow {
  position: absolute;
  top: -55px;
  right: -55px;
  width: 260px;
  height: 260px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(77, 208, 225, 0.35) 0%, rgba(0, 131, 143, 0) 70%);
  pointer-events: none;
}

.md-hero-inner {
  position: relative;
  z-index: 1;
  color: #fff;
}

.md-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 0.22);
  box-shadow: 0 4px 14px rgba(0, 0, 0, 0.15);
}

.md-hero-title {
  font-size: clamp(19px, 2.2vw, 24px);
  font-weight: 800;
  letter-spacing: -0.3px;
  line-height: 1.2;
  margin: 0;
}

.hub-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  border-radius: 20px;
  background: rgba(255, 255, 255, 0.2);
  color: white;
  font-size: 11px;
  font-weight: 700;
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
}

.hub-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #E0F7FA;
  box-shadow: 0 0 8px #E0F7FA;
}

.hero-chip {
  background: rgba(255, 255, 255, 0.18) !important;
  color: white !important;
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
}

.hero-refresh-btn {
  background: rgba(255, 255, 255, 0.16) !important;
  color: white !important;
  border: 1px solid rgba(255, 255, 255, 0.28);
}

.manage-btn {
  color: #00838F !important;
  box-shadow: 0 3px 12px rgba(0, 0, 0, 0.15);
}

.ws-beacon-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

.ws-beacon-dot--online {
  background: #4ADE80;
  box-shadow: 0 0 0 2px rgba(74, 222, 128, 0.35), 0 0 8px #4ADE80;
}

.ws-beacon-dot--connecting {
  background: #FBBF24;
  box-shadow: 0 0 0 2px rgba(251, 191, 36, 0.35);
}

.ws-beacon-dot--offline {
  background: #F87171;
  box-shadow: 0 0 0 2px rgba(248, 113, 113, 0.35);
}

.md-command-card {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(0, 131, 143, 0.18);
  box-shadow: 0 4px 20px rgba(0, 131, 143, 0.05);
}

.v-theme--dark .md-command-card {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(0, 172, 193, 0.22);
  box-shadow: 0 6px 24px rgba(0, 0, 0, 0.28);
}

.date-hero-mini-icon {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  background: linear-gradient(135deg, rgba(0, 131, 143, 0.15) 0%, rgba(0, 172, 193, 0.08) 100%);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(0, 131, 143, 0.22);
  flex-shrink: 0;
}

.custom-cal-btn {
  border-color: rgba(0, 131, 143, 0.35) !important;
}

.expanded-calendar-wrap {
  border-top-color: rgba(0, 131, 143, 0.15) !important;
}

.expanded-calendar-wrap :deep(.vc-container) {
  width: 100% !important;
  border: none !important;
}

.presets-scroll-wrap {
  max-width: 100%;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: none;
}

.presets-scroll-wrap::-webkit-scrollbar {
  display: none;
}

.presets-scroll-wrap :deep(.segmented-pill-container) {
  max-width: none;
  overflow: visible;
  width: max-content;
}

.md-search-input {
  min-width: 180px;
  max-width: 440px;
  width: 100%;
}

@media (max-width: 599px) {
  .md-search-input {
    min-width: 0;
    flex-basis: 100%;
  }
}

.empty-state-card {
  border: 2px dashed rgba(0, 131, 143, 0.28);
}

.empty-icon-badge {
  width: 78px;
  height: 78px;
  border-radius: 22px;
  background: rgba(0, 131, 143, 0.1);
  display: flex;
  align-items: center;
  justify-content: center;
}

.luxury-chart-skeleton {
  border-radius: 18px !important;
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(var(--v-theme-on-surface), 0.09);
  min-height: 454px;
}

.chart-reorder-ghost {
  opacity: 0.45;
  transform: scale(0.98);
}

.min-w-0 {
  min-width: 0;
}
</style>
