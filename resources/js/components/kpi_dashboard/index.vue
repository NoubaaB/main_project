<template>
  <div class="kpi-dashboard pa-2 pa-sm-4 pb-16">
    <!-- 1. Hero Header (#7B1FA2 Purple Gradient) -->
    <div class="kpi-hero mb-5 elevation-2">
      <div class="kpi-hero-ambient"></div>
      <div class="kpi-hero-inner pa-5 pa-sm-6">
        <div class="d-flex align-center justify-space-between flex-wrap ga-4">
          <div class="d-flex align-center ga-3 ga-sm-4 min-w-0">
            <div class="kpi-hero-icon flex-shrink-0">
              <v-icon size="28" color="white">mdi-view-dashboard-variant-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <h1 class="kpi-hero-title text-white">{{ $t('kpi_dashboard') }}</h1>
                <v-chip size="x-small" color="white" variant="outlined" class="font-weight-bold kpi-hero-badge">
                  {{ $t('kpi_readonly_badge') }}
                </v-chip>
              </div>
              <div class="text-white text-caption mt-1" style="opacity: 0.88; line-height: 1.4;">
                {{ $t('kpi_dashboard_subtitle') }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-wrap">
            <!-- Selected Period Pill -->
            <v-chip variant="flat" size="small" class="kpi-hero-pill font-weight-medium fnm-currency-num">
              <v-icon start size="14">mdi-calendar-range</v-icon>
              {{ formattedPeriodRange }}
            </v-chip>

            <!-- Last Updated Timestamp Pill -->
            <v-tooltip :text="$t('kpi_last_updated_tooltip')" location="bottom">
              <template #activator="{ props: tsProps }">
                <v-chip
                  v-bind="tsProps"
                  variant="flat"
                  size="small"
                  class="kpi-hero-pill font-weight-medium fnm-currency-num"
                >
                  <v-icon start size="14">mdi-clock-check-outline</v-icon>
                  {{ $t('kpi_last_updated_short') }}: {{ formattedLastUpdated }}
                </v-chip>
              </template>
            </v-tooltip>

            <!-- Live Sync Beacon -->
            <v-chip variant="flat" size="small" class="kpi-hero-pill font-weight-medium">
              <span class="kpi-ws-dot mr-2" :class="wsBeaconClass"></span>
              {{ wsBeaconLabel }}
            </v-chip>

            <!-- Refresh Button -->
            <v-btn
              variant="flat"
              color="white"
              size="small"
              rounded="pill"
              prepend-icon="mdi-refresh"
              :loading="kpiStore.refreshing"
              class="text-none font-weight-bold px-4"
              style="color: #4A148C;"
              @click="refreshDashboard"
            >
              {{ $t('refresh') }}
            </v-btn>
          </div>
        </div>
      </div>
    </div>

    <!-- 2. Unified Filter Command Card (AddCharge Input Style + #7B1FA2 Accent) -->
    <v-card class="kpi-command-card rounded-xl border mb-5" elevation="0">
      <v-card-text class="pa-4 pa-sm-5">
        <!-- Period Bar & Presets -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="kpi-mini-icon flex-shrink-0">
              <v-icon size="20" color="#7B1FA2">mdi-calendar-filter-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center flex-wrap ga-2">
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ $t('kpi_period_scope') }}
                </span>
                <v-chip size="x-small" variant="tonal" color="#7B1FA2" class="font-weight-bold fnm-currency-num">
                  {{ kpiStore.dateSpanDays }} {{ $t('days_selected') }}
                </v-chip>
                <v-chip
                  v-if="kpiStore.fiscalContext?.company_city"
                  size="x-small"
                  variant="outlined"
                  color="#7B1FA2"
                  class="font-weight-medium"
                >
                  {{ kpiStore.fiscalContext.company_city }} • {{ kpiStore.fiscalContext.applies_tva ? `${$t('tva_rate')} ${kpiStore.fiscalContext.default_tva_rate}%` : $t('kpi_zero_tva_zone') }}
                </v-chip>
              </div>
              <div class="text-caption text-medium-emphasis mt-0-5 fnm-currency-num">
                {{ formattedPeriodRange }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center flex-wrap ga-2">
            <SegmentedPillToggle
              v-model="activePreset"
              :items="presetItems"
              color="#7B1FA2"
              :size="$vuetify.display.xs ? 'x-small' : 'small'"
              @change="applyPreset"
            />
            <v-btn
              size="small"
              rounded="pill"
              :variant="calendarExpanded ? 'flat' : 'outlined'"
              color="#7B1FA2"
              :class="['text-none font-weight-medium', { 'text-white': calendarExpanded }]"
              @click="calendarExpanded = !calendarExpanded"
            >
              <v-icon start size="15">{{ calendarExpanded ? 'mdi-chevron-up' : 'mdi-calendar-edit' }}</v-icon>
              {{ calendarExpanded ? $t('collapse_calendar') : $t('expand_calendar') }}
            </v-btn>
          </div>
        </div>

        <!-- Expandable VCalendar (DatePicker color="purple") -->
        <v-expand-transition>
          <div v-if="calendarExpanded" class="pt-3 pb-4 border-t border-b mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <span class="text-caption text-medium-emphasis d-flex align-center">
                <v-icon size="15" color="#7B1FA2" class="mr-1">mdi-calendar-check-outline</v-icon>
                {{ $t('kpi_calendar_max_range_hint') }}
              </span>
              <v-btn
                size="x-small"
                variant="tonal"
                color="#7B1FA2"
                rounded="pill"
                class="px-3 text-none font-weight-bold"
                @click="calendarExpanded = false"
              >
                <v-icon start size="14">mdi-check</v-icon>
                {{ $t('done') }}
              </v-btn>
            </div>
            <DatePicker
              v-model.range="dateRangeModel"
              :is-dark="main.is_dark"
              mode="date"
              :locale="main.lang?.short || 'en'"
              :max-date="new Date()"
              expanded
              color="purple"
              :columns="$vuetify.display.mdAndUp ? 2 : 1"
            />
          </div>
        </v-expand-transition>

        <!-- Secondary Filters Row (AddCharge Input Design) -->
        <v-row dense align="center">
          <v-col cols="12" sm="6" md="3">
            <v-text-field
              v-model="searchQuery"
              :label="$t('kpi_search_label')"
              :placeholder="$t('kpi_search_placeholder')"
              density="compact"
              variant="outlined"
              rounded
              color="#7B1FA2"
              hide-details
              clearable
              prepend-inner-icon="mdi-magnify"
            />
          </v-col>

          <v-col cols="12" sm="6" md="3">
            <v-select
              v-model="selectedCategory"
              :items="categoryOptions"
              :label="$t('kpi_category_filter')"
              density="compact"
              variant="outlined"
              rounded
              color="#7B1FA2"
              hide-details
              prepend-inner-icon="mdi-shape-outline"
            />
          </v-col>

          <v-col cols="6" sm="4" md="2">
            <v-select
              :model-value="kpiStore.filters.granularity"
              :items="granularityOptions"
              :label="$t('kpi_granularity_label')"
              density="compact"
              variant="outlined"
              rounded
              color="#7B1FA2"
              hide-details
              prepend-inner-icon="mdi-chart-timeline"
              @update:model-value="onGranularityChange"
            />
          </v-col>

          <!-- Conditional Warehouse Filters (ONLY visible if user has explicit warehouses.view) -->
          <template v-if="showWarehouseFilters">
            <v-col cols="12" sm="6" md="2">
              <v-autocomplete
                :model-value="kpiStore.filters.warehouse_id"
                :items="warehouseOptions"
                :label="$t('warehouse')"
                density="compact"
                variant="outlined"
                rounded
                color="#7B1FA2"
                hide-details
                clearable
                prepend-inner-icon="mdi-warehouse"
                @update:model-value="onWarehouseChange"
              />
            </v-col>

            <v-col cols="6" sm="4" md="2">
              <v-select
                :model-value="kpiStore.filters.stock_regime"
                :items="stockRegimeOptions"
                :label="$t('stock_regime')"
                density="compact"
                variant="outlined"
                rounded
                color="#7B1FA2"
                hide-details
                prepend-inner-icon="mdi-package-variant-closed"
                @update:model-value="onStockRegimeChange"
              />
            </v-col>
          </template>

          <!-- Weight Unit Toggle + Reset -->
          <v-col
            cols="12"
            :md="showWarehouseFilters ? 12 : 4"
            class="d-flex align-center justify-end flex-wrap ga-2 mt-1 mt-md-0"
          >
            <SegmentedPillToggle
              v-model="weightUnit"
              :items="weightUnitItems"
              color="#7B1FA2"
              size="small"
            />

            <v-btn
              v-if="hasModifiedFilters"
              size="small"
              variant="tonal"
              color="warning"
              rounded="pill"
              prepend-icon="mdi-filter-remove-outline"
              class="text-none font-weight-bold"
              @click="resetAllFilters"
            >
              {{ $t('reset_filters') }}
            </v-btn>
          </v-col>
        </v-row>
      </v-card-text>
    </v-card>

    <!-- 3. Stale Data Banner -->
    <v-alert
      v-if="kpiStore.stale && !kpiStore.loading"
      variant="tonal"
      color="warning"
      rounded="xl"
      icon="mdi-sync-alert"
      class="mb-4"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span class="text-body-2 font-weight-medium">{{ $t('kpi_stale_banner') }}</span>
        <v-btn
          size="small"
          variant="flat"
          color="warning"
          rounded="pill"
          prepend-icon="mdi-refresh"
          :loading="kpiStore.refreshing"
          @click="refreshDashboard"
        >
          {{ $t('refresh') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- 4. Error Banner with Retry -->
    <v-alert
      v-if="kpiStore.error"
      variant="tonal"
      color="error"
      rounded="xl"
      icon="mdi-alert-circle-outline"
      class="mb-5"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <div>
          <div class="text-subtitle-2 font-weight-bold">{{ $t('kpi_error_title') }}</div>
          <div class="text-caption">{{ translateStoreError(kpiStore.error) }}</div>
        </div>
        <v-btn
          size="small"
          variant="flat"
          color="error"
          rounded="pill"
          prepend-icon="mdi-refresh"
          :loading="kpiStore.loading || kpiStore.refreshing"
          @click="refreshDashboard"
        >
          {{ $t('retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- 5. Loading Skeleton (Cold Load) -->
    <KpiSkeleton v-if="kpiStore.loading && !kpiStore.overview" />

    <!-- 6. Empty State: No Permitted KPIs -->
    <v-card
      v-else-if="kpiStore.overview && kpiStore.kpis.length === 0"
      class="rounded-xl border text-center py-14 px-6 mb-6"
      elevation="0"
    >
      <div class="kpi-empty-icon mx-auto mb-4">
        <v-icon size="40" color="#7B1FA2">mdi-shield-lock-outline</v-icon>
      </div>
      <h2 class="text-h6 font-weight-bold text-high-emphasis mb-2">
        {{ $t('kpi_empty_no_permissions_title') }}
      </h2>
      <p class="text-body-2 text-medium-emphasis mx-auto mb-4" style="max-width: 480px;">
        {{ $t('kpi_empty_no_permissions_desc') }}
      </p>
      <v-btn
        variant="tonal"
        color="#7B1FA2"
        rounded="pill"
        prepend-icon="mdi-refresh"
        :loading="kpiStore.refreshing"
        @click="refreshDashboard"
      >
        {{ $t('refresh') }}
      </v-btn>
    </v-card>

    <!-- 7. Empty State: Local Search/Category Filter Returned Zero KPIs -->
    <v-card
      v-else-if="kpiStore.overview && filteredKpis.length === 0"
      class="rounded-xl border text-center py-12 px-6 mb-6"
      elevation="0"
    >
      <div class="kpi-empty-icon mx-auto mb-4">
        <v-icon size="38" color="#7B1FA2">mdi-filter-off-outline</v-icon>
      </div>
      <h2 class="text-h6 font-weight-bold text-high-emphasis mb-2">
        {{ $t('kpi_empty_filter_title') }}
      </h2>
      <p class="text-body-2 text-medium-emphasis mx-auto mb-4" style="max-width: 440px;">
        {{ $t('kpi_empty_filter_desc') }}
      </p>
      <v-btn
        variant="tonal"
        color="warning"
        rounded="pill"
        prepend-icon="mdi-filter-remove-outline"
        @click="clearLocalFilters"
      >
        {{ $t('reset_filters') }}
      </v-btn>
    </v-card>

    <!-- 8. Main Dashboard Content (Authorized KPIs + Authorized Charts) -->
    <template v-else-if="kpiStore.overview">
      <section class="mb-6">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
          <div class="d-flex align-center ga-2">
            <v-icon size="20" color="#7B1FA2">mdi-view-grid-outline</v-icon>
            <h2 class="text-subtitle-1 font-weight-bold text-high-emphasis">
              {{ $t('kpi_indicators_section') }}
            </h2>
            <v-chip size="x-small" variant="tonal" color="#7B1FA2" class="font-weight-bold fnm-currency-num">
              {{ filteredKpis.length }} / {{ kpiStore.kpis.length }}
            </v-chip>
          </div>
          <v-progress-linear
            v-if="kpiStore.refreshing"
            indeterminate
            color="#7B1FA2"
            height="2"
            rounded
            style="max-width: 180px;"
          />
        </div>

        <KpiCardGrid
          :kpis="filteredKpis"
          :locale="activeLocale"
          :weight-unit="weightUnit"
          @open-drill-down="openDrillDown"
          @navigate-module="navigateToModule"
        />
      </section>

      <section>
        <KpiChartsPanel
          :charts="kpiStore.charts"
          :locale="activeLocale"
          :is-dark="main.is_dark"
          :weight-unit="weightUnit"
        />
      </section>
    </template>

    <!-- 9. Drill-Down Paginated Modal -->
    <KpiDrillDownDialog
      :drill-down="kpiStore.drillDown"
      :locale="activeLocale"
      :period-label="formattedPeriodRange"
      @close="kpiStore.closeDrillDown()"
      @page-change="onDrillDownPageChange"
      @change-stream="onDrillDownStreamChange"
      @retry="retryDrillDown"
      @navigate-module="navigateFromDrillDown"
    />

    <!-- Summary Snackbar (Matches AddCharge/index.vue Pattern with #7B1FA2 Accent) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="430"
      @update:model-value="onSnackbarVisibilityChange"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        color="#7B1FA2"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center justify-space-between ga-2 mb-1">
        <div class="d-flex align-center min-w-0">
          <v-icon :color="summarySnackbar.iconColor || 'success'" class="mr-2 flex-shrink-0">
            {{ summarySnackbar.icon || 'mdi-check-circle' }}
          </v-icon>
          <span class="text-subtitle-2 font-weight-bold text-truncate">{{ summarySnackbar.title }}</span>
        </div>
        <v-chip
          v-if="summarySnackbar.isRemote"
          size="x-small"
          color="#7B1FA2"
          variant="flat"
          class="font-weight-bold text-white flex-shrink-0"
        >
          <v-icon start size="12">mdi-access-point</v-icon>
          {{ $t('realtime_update') }}
        </v-chip>
      </div>
      <v-divider v-if="summarySnackbar.detail || summarySnackbar.actor" class="my-2" />
      <div v-if="summarySnackbar.detail || summarySnackbar.actor" class="d-flex flex-column ga-1 text-caption">
        <div v-if="summarySnackbar.detail" class="text-medium-emphasis">
          <v-icon size="13" color="#7B1FA2" class="mr-1">mdi-sync</v-icon>
          {{ summarySnackbar.detail }}
        </div>
        <div v-if="summarySnackbar.actor" class="text-medium-emphasis">
          <v-icon size="13" color="#7B1FA2" class="mr-1">mdi-account-outline</v-icon>
          {{ $t('performed_by') }}: <strong>{{ summarySnackbar.actor }}</strong>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="closeSummarySnackbar" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import mitt from '@/plugins/mitt.js';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { usePwa } from '@/stores/pwa';
import {
  useKpiDashboard,
  formatLocalYmd,
  computeAuthBindingKey,
  isRelevantKpiModelEvent,
} from '@/stores/KpiDashboard';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import KpiSkeleton from './KpiSkeleton.vue';
import KpiCardGrid from './KpiCardGrid.vue';
import KpiChartsPanel from './KpiChartsPanel.vue';
import KpiDrillDownDialog from './KpiDrillDownDialog.vue';

export default {
  name: 'KpiDashboard',
  components: {
    DatePicker,
    SegmentedPillToggle,
    KpiSkeleton,
    KpiCardGrid,
    KpiChartsPanel,
    KpiDrillDownDialog,
  },
  data() {
    return {
      activePreset: 'month',
      calendarExpanded: false,
      searchQuery: '',
      selectedCategory: 'all',
      weightUnit: 'kg',
      _isActive: true,
      _wsRefreshTimer: null,
      _lastWsSeq: getWsReconnectSeq(),
      wsState: typeof window !== 'undefined' && window.Echo?.connector?.pusher?.connection?.state
        ? window.Echo.connector.pusher.connection.state
        : 'connected',
      summarySnackbar: {
        show: false,
        title: '',
        detail: '',
        actor: '',
        isRemote: false,
        icon: 'mdi-check-circle',
        iconColor: 'success',
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    auth() { return useAuth(); },
    main() { return useMain(); },
    pwa() { return usePwa(); },
    kpiStore() { return useKpiDashboard(); },

    activeLocale() {
      return this.main.lang?.code || this.$i18n?.locale || 'en';
    },

    intlLocale() {
      const code = String(this.activeLocale).slice(0, 2);
      if (code === 'fr') return 'fr-FR';
      if (code === 'es') return 'es-ES';
      return 'en-US';
    },

    hasDashboardView() {
      return Boolean(this.auth.hasExplicitPermission('dashboard.view'));
    },

    authBindingKey() {
      return computeAuthBindingKey(this.auth);
    },

    showWarehouseFilters() {
      return Boolean(
        this.auth.hasExplicitPermission('warehouses.view') &&
        this.kpiStore.permissions?.['warehouses.view'] === true
      );
    },

    dateRangeModel: {
      get() {
        const s = this.kpiStore.filters.date_start;
        const e = this.kpiStore.filters.date_end;
        return {
          start: s ? new Date(`${s}T00:00:00`) : new Date(),
          end: e ? new Date(`${e}T00:00:00`) : new Date(),
        };
      },
      set(val) {
        if (!val?.start || !val?.end) return;
        const startYmd = formatLocalYmd(new Date(val.start));
        const endYmd = formatLocalYmd(new Date(val.end));
        this.activePreset = 'custom';
        this.kpiStore.setFilters({ date_start: startYmd, date_end: endYmd });
        this.kpiStore.fetchOverview({ force: true });
      },
    },

    presetItems() {
      return [
        { value: 'today', label: this.$t('today') },
        { value: '7d', label: this.$t('last_7_days') },
        { value: 'month', label: this.$t('this_month') },
        { value: '90d', label: this.$t('last_90_days') },
        { value: 'ytd', label: this.$t('this_year') },
      ];
    },

    weightUnitItems() {
      return [
        { value: 'kg', label: this.$t('kpi_unit_kg') },
        { value: 'tonnes', label: this.$t('kpi_unit_tonnes') },
      ];
    },

    granularityOptions() {
      return [
        {
          title: this.$t('kpi_granularity_daily'),
          value: 'daily',
          props: { disabled: this.kpiStore.dateSpanDays > 92 },
        },
        {
          title: this.$t('kpi_granularity_monthly'),
          value: 'monthly',
        },
      ];
    },

    warehouseOptions() {
      return (this.kpiStore.availableWarehouses || []).map((w) => ({
        title: w.name,
        value: w.id,
      }));
    },

    stockRegimeOptions() {
      const allowed = Array.isArray(this.kpiStore.availableFilters?.stock_regimes) &&
        this.kpiStore.availableFilters.stock_regimes.length > 0
        ? this.kpiStore.availableFilters.stock_regimes
        : ['all', 'company', 'third_party', 'packaging'];
      return allowed.map((r) => ({
        title: this.$t(`kpi_regime_${r}`),
        value: r,
      }));
    },

    categoryOptions() {
      const presentCats = Array.from(new Set((this.kpiStore.kpis || []).map((k) => k.category).filter(Boolean)));
      return [
        { title: this.$t('kpi_all_categories'), value: 'all' },
        ...presentCats.map((cat) => ({
          title: this.$t(`kpi_cat_${cat}`),
          value: cat,
        })),
      ];
    },

    filteredKpis() {
      let list = this.kpiStore.kpis || [];
      if (this.selectedCategory && this.selectedCategory !== 'all') {
        list = list.filter((k) => k.category === this.selectedCategory);
      }
      const q = (this.searchQuery || '').trim().toLowerCase();
      if (q) {
        list = list.filter((k) => {
          const title = String(this.$t(`kpi_title_${k.id}`) || '').toLowerCase();
          const cat = String(this.$t(`kpi_cat_${k.category || 'general'}`) || '').toLowerCase();
          const id = String(k.id || '').toLowerCase();
          return title.includes(q) || cat.includes(q) || id.includes(q);
        });
      }
      return list;
    },

    hasModifiedFilters() {
      return Boolean(
        (this.searchQuery && this.searchQuery.trim()) ||
        this.selectedCategory !== 'all' ||
        this.activePreset !== 'month' ||
        this.kpiStore.filters.warehouse_id !== null ||
        this.kpiStore.filters.stock_regime !== 'all'
      );
    },

    formattedPeriodRange() {
      const startStr = this.kpiStore.periodInfo?.date_start || this.kpiStore.filters.date_start;
      const endStr = this.kpiStore.periodInfo?.date_end || this.kpiStore.filters.date_end;
      if (!startStr || !endStr) return '—';
      const fmt = new Intl.DateTimeFormat(this.intlLocale, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
      });
      const s = new Date(`${startStr}T00:00:00`);
      const e = new Date(`${endStr}T00:00:00`);
      const sTxt = Number.isNaN(s.getTime()) ? startStr : fmt.format(s);
      const eTxt = Number.isNaN(e.getTime()) ? endStr : fmt.format(e);
      return `${sTxt} → ${eTxt}`;
    },

    formattedLastUpdated() {
      if (!this.kpiStore.lastUpdatedAt) return '--:--:--';
      const d = new Date(this.kpiStore.lastUpdatedAt);
      if (Number.isNaN(d.getTime())) return String(this.kpiStore.lastUpdatedAt);
      return new Intl.DateTimeFormat(this.intlLocale, {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
      }).format(d);
    },

    wsBeaconClass() {
      if (!this.pwa.is_online || this.wsState === 'disconnected' || this.wsState === 'error') {
        return 'kpi-ws-dot--offline';
      }
      if (this.wsState === 'connecting' || this.wsState === 'initialized') {
        return 'kpi-ws-dot--connecting';
      }
      return 'kpi-ws-dot--online';
    },

    wsBeaconLabel() {
      if (!this.pwa.is_online || this.wsState === 'disconnected' || this.wsState === 'error') {
        return this.$t('offline');
      }
      if (this.wsState === 'connecting' || this.wsState === 'initialized') {
        return this.$t('connecting');
      }
      return this.$t('realtime_sync_active');
    },
  },
  watch: {
    hasDashboardView: {
      immediate: true,
      handler(allowed) {
        if (!allowed) {
          this.kpiStore.resetState();
          if (this.$route?.name === 'kpi_dashboard') {
            this.$router.replace({ name: 'index' }).catch(() => {});
          }
        }
      },
    },
    authBindingKey(nextKey, prevKey) {
      if (!nextKey || nextKey === prevKey) return;
      const res = this.kpiStore.syncWithAuth(this.auth);
      if (res.revoked) {
        if (this.$route?.name === 'kpi_dashboard') {
          this.$router.replace({ name: 'index' }).catch(() => {});
        }
        return;
      }
      if (res.changed && this._isActive) {
        this.kpiStore.fetchOverview({ force: true });
      }
    },
  },
  async mounted() {
    this._isActive = true;
    mitt.on('model-changed', this.onModelChanged);
    if (typeof window !== 'undefined') {
      window.addEventListener('websocket:status', this.onWsStatusEvent);
    }

    const authCheck = this.kpiStore.syncWithAuth(this.auth);
    if (authCheck.revoked) {
      this.$router.replace({ name: 'index' }).catch(() => {});
      return;
    }

    await this.kpiStore.fetchOverview();
  },
  activated() {
    this._isActive = true;
    const authCheck = this.kpiStore.syncWithAuth(this.auth);
    if (authCheck.revoked) {
      this.$router.replace({ name: 'index' }).catch(() => {});
      return;
    }
    if (authCheck.changed || this.kpiStore.stale || hasMissedWsSince(this._lastWsSeq)) {
      this._lastWsSeq = getWsReconnectSeq();
      this.kpiStore.fetchOverview({ force: true, silent: true });
    }
  },
  deactivated() {
    this._isActive = false;
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
      this.kpiStore.markStale();
    }
  },
  beforeUnmount() {
    this._isActive = false;
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
    }
    this.closeSummarySnackbar();
    mitt.off('model-changed', this.onModelChanged);
    if (typeof window !== 'undefined') {
      window.removeEventListener('websocket:status', this.onWsStatusEvent);
    }
  },
  methods: {
    onWsStatusEvent(event) {
      const state = event?.detail?.state;
      if (state) this.wsState = state;
    },

    translateStoreError(err) {
      if (this.$te && this.$te(err)) return this.$t(err);
      return String(err || this.$t('kpi_error_generic'));
    },

    applyPreset(preset) {
      this.activePreset = preset;
      const now = new Date();
      let start = new Date(now.getFullYear(), now.getMonth(), 1);
      if (preset === 'today') {
        start = new Date(now.getFullYear(), now.getMonth(), now.getDate());
      } else if (preset === '7d') {
        start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6);
      } else if (preset === '90d') {
        start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 89);
      } else if (preset === 'ytd') {
        start = new Date(now.getFullYear(), 0, 1);
      }
      this.kpiStore.setFilters({
        date_start: formatLocalYmd(start),
        date_end: formatLocalYmd(now),
      });
      this.kpiStore.fetchOverview({ force: true });
    },

    onGranularityChange(val) {
      this.kpiStore.setFilters({ granularity: val });
      this.kpiStore.fetchOverview({ force: true });
    },

    onWarehouseChange(val) {
      this.kpiStore.setFilters({ warehouse_id: val || null });
      this.kpiStore.fetchOverview({ force: true });
    },

    onStockRegimeChange(val) {
      this.kpiStore.setFilters({ stock_regime: val || 'all' });
      this.kpiStore.fetchOverview({ force: true });
    },

    clearLocalFilters() {
      this.searchQuery = '';
      this.selectedCategory = 'all';
    },

    resetAllFilters() {
      this.clearLocalFilters();
      this.activePreset = 'month';
      this.kpiStore.resetFilters();
      this.kpiStore.fetchOverview({ force: true });
    },

    async refreshDashboard() {
      const payload = await this.kpiStore.fetchOverview({ force: true });
      if (payload) {
        this.showSummarySnackbar({
          title: this.$t('kpi_refreshed_snackbar_title'),
          detail: `${this.formattedPeriodRange} • ${this.kpiStore.kpis.length} ${this.$t('kpi_indicators_count')}`,
          isRemote: false,
        });
      }
    },

    openDrillDown(kpi) {
      this.kpiStore.openDrillDown(kpi);
    },

    onDrillDownPageChange(page) {
      this.kpiStore.fetchDrillDown(this.kpiStore.drillDown.kpiId, {
        page,
        per_page: 25,
        stream: this.kpiStore.drillDown.stream,
      });
    },

    onDrillDownStreamChange(stream) {
      this.kpiStore.fetchDrillDown(this.kpiStore.drillDown.kpiId, {
        page: 1,
        per_page: 25,
        stream,
      });
    },

    retryDrillDown() {
      this.kpiStore.fetchDrillDown(this.kpiStore.drillDown.kpiId, {
        page: this.kpiStore.drillDown.meta?.current_page || 1,
        per_page: 25,
        stream: this.kpiStore.drillDown.stream,
      });
    },

    navigateToModule(kpi) {
      const routeName = kpi?.drill_down?.route_name;
      if (!routeName) return;
      this.$router.push({ name: routeName, query: kpi.drill_down?.query || {} }).catch(() => {});
    },

    navigateFromDrillDown() {
      const routeName = this.kpiStore.drillDown.routeName;
      if (!routeName) return;
      const query = this.kpiStore.drillDown.routeQuery || {};
      this.kpiStore.closeDrillDown();
      this.$router.push({ name: routeName, query }).catch(() => {});
    },

    onModelChanged(data) {
      if (!data) return;
      const { model, action, isLocal } = extractWsPayload(data);
      const normalizedModel = String(model || '').split(/[\\/]/).pop().trim();

      // Role / User updates are handled via authBindingKey watcher (and refresh bootstrap if needed)
      if (!isRelevantKpiModelEvent(normalizedModel, this.auth)) {
        return;
      }

      if (!this._isActive) {
        this.kpiStore.markStale();
        return;
      }

      if (this._wsRefreshTimer) {
        clearTimeout(this._wsRefreshTimer);
      }

      const actor = data.user_name || '';
      this._wsRefreshTimer = setTimeout(async () => {
        this._wsRefreshTimer = null;
        if (!this._isActive || !this.hasDashboardView) return;
        const payload = await this.kpiStore.fetchOverview({ force: true, silent: true });
        if (payload && !isLocal) {
          this.showSummarySnackbar({
            title: this.$t('kpi_ws_synced_title'),
            detail: this.$t('kpi_ws_synced_detail', {
              model: normalizedModel,
              action: action || 'updated',
            }),
            actor,
            isRemote: true,
          });
        }
      }, 400);
    },

    showSummarySnackbar({ title, detail = '', actor = '', isRemote = false, icon = 'mdi-check-circle', iconColor = 'success' }) {
      this.closeSummarySnackbar();
      this.summarySnackbar = {
        show: true,
        title,
        detail,
        actor,
        isRemote,
        icon,
        iconColor,
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 1.67;
        if (this.snackbarProgress <= 0) {
          this.closeSummarySnackbar();
        }
      }, 100);
    },

    onSnackbarVisibilityChange(val) {
      if (!val) {
        this.closeSummarySnackbar();
      }
    },

    closeSummarySnackbar() {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar.show = false;
    },
  },
};
</script>

<style scoped>
.kpi-dashboard {
  max-width: 1560px;
  margin: 0 auto;
}

.kpi-hero {
  position: relative;
  border-radius: 20px;
  background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 45%, #AB47BC 100%);
  overflow: hidden;
}

.kpi-hero-ambient {
  position: absolute;
  inset: 0;
  background: radial-gradient(circle at 85% 20%, rgba(255, 255, 255, 0.16), transparent 55%);
  pointer-events: none;
}

.kpi-hero-inner {
  position: relative;
  z-index: 1;
}

.kpi-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
}

.kpi-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: 0.2px;
  line-height: 1.25;
}

.kpi-hero-badge {
  border-color: rgba(255, 255, 255, 0.4) !important;
}

.kpi-hero-pill {
  background: rgba(255, 255, 255, 0.18) !important;
  color: #ffffff !important;
  backdrop-filter: blur(6px);
}

.kpi-ws-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}

.kpi-ws-dot--online {
  background: #4ade80;
  box-shadow: 0 0 8px rgba(74, 222, 128, 0.85);
}

.kpi-ws-dot--connecting {
  background: #facc15;
}

.kpi-ws-dot--offline {
  background: #f87171;
}

.kpi-command-card {
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
}

.kpi-mini-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(123, 31, 162, 0.11);
  border: 1px solid rgba(123, 31, 162, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}

.kpi-empty-icon {
  width: 74px;
  height: 74px;
  border-radius: 50%;
  background: rgba(123, 31, 162, 0.1);
  display: flex;
  align-items: center;
  justify-content: center;
}
</style>
