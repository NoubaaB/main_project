<template>
  <div class="wh-hero-wrapper">
    <!-- Main Brand Gradient Header (claude.md Warehouse Module #c015b4 -> #a21ee5 -> #9742f5) -->
    <div class="wh-hero">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <!-- Title & Live Sync Status -->
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="wh-hero-icon flex-shrink-0">
            <v-icon size="28" color="white">mdi-warehouse</v-icon>
          </div>
          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="wh-hero-title">
                {{ tLabel('cold_storage_command_center', 'Cold-Storage Command Center') }}
              </span>
              <v-chip size="x-small" color="white" variant="outlined" class="font-weight-bold wh-live-chip">
                <span class="wh-pulse-dot mr-1"></span>
                {{ tLabel('live_stock_sync', 'Sync Live') }}
              </v-chip>
              <v-chip size="x-small" color="white" variant="tonal" class="font-weight-bold">
                <v-icon start size="12">mdi-calendar-clock</v-icon>
                {{ filters.isHistoricalValuationDate.value ? formatDate(filters.activeValuationDate.value) : tLabel('live_today', 'Today') }}
              </v-chip>
            </div>
            <div class="text-white text-caption mt-0.5 wh-hero-sub">
              {{ tLabel('command_center_subtitle', 'Company Stock (Article-Type WAP Valuation) vs Client & Partner Stock • Cold-Storage Séjour Control') }}
            </div>
          </div>
        </div>

        <!-- Quick Company vs Client Hero Badges (Skeleton until loaded) -->
        <WarehouseWorkspaceSkeleton
          v-if="!filters.heroStats.loaded"
          variant="hero-badges"
          :count="4"
        />
        <div v-else class="d-flex align-center ga-2 flex-wrap">
          <button
            type="button"
            class="wh-hero-kpi wh-hero-kpi-btn"
            :class="{ 'is-active': sync.activeWorkspace.value === 'company' }"
            @click="sync.activeWorkspace.value = 'company'"
          >
            <span class="wh-hero-kpi-val">
              {{ companyBadgeCount }}
              <small>{{ tLabel('chambers_short', 'ch.') }}</small>
            </span>
            <span class="wh-hero-kpi-lbl">{{ tLabel('company_stock', 'Company Stock') }}</span>
          </button>

          <button
            type="button"
            class="wh-hero-kpi wh-hero-kpi-btn"
            :class="{ 'is-active': sync.activeWorkspace.value === 'clients' }"
            @click="sync.activeWorkspace.value = 'clients'"
          >
            <span class="wh-hero-kpi-val">
              {{ clientBadgeCount }}
              <small>{{ tLabel('chambers_short', 'ch.') }}</small>
            </span>
            <span class="wh-hero-kpi-lbl">{{ tLabel('client_chambers', 'Client Chambers') }}</span>
          </button>

          <div class="wh-hero-kpi">
            <span class="wh-hero-kpi-val">
              {{ formatNumber(filters.heroStats.total_weight) }}
              <small>Kg</small>
            </span>
            <span class="wh-hero-kpi-lbl">{{ tLabel('remaining_weight_label', 'Total Weight') }}</span>
          </div>

          <div class="wh-hero-kpi">
            <span class="wh-hero-kpi-val">
              {{ formatNumber(filters.heroStats.total_sejour_amount) }}
              <small>{{ currency }}</small>
            </span>
            <span class="wh-hero-kpi-lbl">{{ tLabel('sejour_system', 'Séjour Total') }}</span>
          </div>
        </div>

        <!-- Config Jumps, Density, Refresh, Excel & Print Actions -->
        <div class="d-flex align-center ga-1.5 flex-wrap">
          <v-btn
            variant="tonal"
            color="white"
            rounded="lg"
            size="small"
            prepend-icon="mdi-cash-sync"
            class="font-weight-bold"
            :title="tLabel('open_wap_config', 'Article-Type WAP Configuration')"
            @click="goToRoute('fish_management')"
          >
            {{ tLabel('wap_config', 'WAP Config') }}
          </v-btn>

          <v-btn
            variant="tonal"
            color="white"
            rounded="lg"
            size="small"
            prepend-icon="mdi-snowflake-alert"
            class="font-weight-bold"
            :title="tLabel('open_sejour_config', 'Chambers & Séjour Configuration')"
            @click="goToRoute('warehouse_management')"
          >
            {{ tLabel('sejour_config', 'Séjour Config') }}
          </v-btn>

          <v-btn
            v-if="canAccessStorageInvoices"
            variant="tonal"
            color="white"
            rounded="lg"
            size="small"
            prepend-icon="mdi-receipt-text-outline"
            class="font-weight-bold d-none d-sm-inline-flex"
            :title="tLabel('storage_invoices', 'Storage Invoices')"
            @click="goToRoute('storage_invoices')"
          >
            {{ tLabel('storage_invoices', 'Storage Invoices') }}
          </v-btn>

          <!-- Density Menu -->
          <v-menu location="bottom end">
            <template #activator="{ props: menuProps }">
              <v-btn
                v-bind="menuProps"
                variant="tonal"
                color="white"
                rounded="lg"
                size="small"
                class="font-weight-bold"
                prepend-icon="mdi-view-headline"
              >
                <span class="d-none d-md-inline">{{ currentDensityLabel }}</span>
                <v-icon end size="14">mdi-chevron-down</v-icon>
              </v-btn>
            </template>
            <v-list density="compact" class="rounded-xl border pa-1" elevation="6">
              <v-list-item
                v-for="d in densityOptions"
                :key="d.value"
                :value="d.value"
                :active="filters.tableDensity.value === d.value"
                rounded="lg"
                @click="filters.setTableDensity(d.value)"
              >
                <template #prepend>
                  <v-icon
                    :icon="d.icon"
                    size="16"
                    class="mr-2"
                    :color="filters.tableDensity.value === d.value ? '#a21ee5' : '#546E7A'"
                  />
                </template>
                <v-list-item-title class="font-weight-medium text-caption">{{ d.label }}</v-list-item-title>
              </v-list-item>
            </v-list>
          </v-menu>

          <v-btn
            variant="tonal"
            color="white"
            rounded="lg"
            size="small"
            prepend-icon="mdi-refresh"
            class="font-weight-bold"
            :loading="loading || sync.syncLoading.value"
            @click="emit('refresh')"
          >
            <span class="d-none d-sm-inline">{{ tLabel('refresh', 'Refresh') }}</span>
          </v-btn>

          <v-btn
            variant="tonal"
            color="white"
            rounded="lg"
            size="small"
            prepend-icon="mdi-file-excel"
            class="font-weight-bold"
            :loading="exportLoading"
            @click="emit('export')"
          >
            <span class="d-none d-sm-inline">Excel</span>
          </v-btn>

          <v-btn
            variant="tonal"
            color="white"
            rounded="lg"
            size="small"
            prepend-icon="mdi-printer"
            class="font-weight-bold"
            :title="tLabel('print', 'Print')"
            @click="emit('print')"
          >
            <span class="d-none d-sm-inline">{{ tLabel('print', 'Print') }}</span>
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Global Reference Date & Stale Indicator Strip -->
    <div class="wh-global-date-strip px-3 px-md-4 py-2 border-b d-flex align-center justify-space-between flex-wrap ga-2 bg-surface">
      <div class="d-flex align-center ga-2 flex-wrap">
        <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis d-flex align-center ga-1">
          <v-icon size="15" color="#a21ee5">mdi-calendar-clock</v-icon>
          {{ tLabel('valuation_reference_date', 'Reference Date') }}:
        </span>

        <v-chip
          size="small"
          :color="filters.valuationDatePreset.value === 'today' ? '#a21ee5' : '#546E7A'"
          :variant="filters.valuationDatePreset.value === 'today' ? 'flat' : 'outlined'"
          class="cursor-pointer font-weight-bold"
          @click="onPresetSelect('today')"
        >
          <v-icon start size="13">mdi-calendar-today</v-icon>
          {{ tLabel('today', 'Today') }}
        </v-chip>

        <v-chip
          size="small"
          :color="filters.valuationDatePreset.value === 'inventory_20261101' ? '#a21ee5' : '#546E7A'"
          :variant="filters.valuationDatePreset.value === 'inventory_20261101' ? 'flat' : 'outlined'"
          class="cursor-pointer font-weight-medium"
          @click="onPresetSelect('inventory_20261101')"
        >
          <v-icon start size="13">mdi-history</v-icon>
          01/11/2026
        </v-chip>

        <!-- VCalendar Reference Date Picker (color="purple", capped at today, clearable) -->
        <v-menu v-model="dateMenuOpen" :close-on-content-click="false" location="bottom start">
          <template #activator="{ props: calProps }">
            <v-btn
              v-bind="calProps"
              size="small"
              :variant="filters.valuationDatePreset.value === 'custom' ? 'flat' : 'outlined'"
              color="#a21ee5"
              rounded="lg"
              prepend-icon="mdi-calendar-range"
              class="font-weight-bold text-caption"
            >
              {{ filters.valuationDatePreset.value === 'custom' ? formatDate(filters.activeValuationDate.value) : tLabel('custom_date', 'Custom Date') }}
            </v-btn>
          </template>
          <v-card class="rounded-xl border pa-2" elevation="8">
            <DatePicker
              v-model="filters.valuationDatePickerModel.value"
              color="purple"
              :is-dark="isDark"
              :max-date="filters.maxValuationDate"
              mode="date"
              @update:modelValue="onCalendarSelect"
            />
            <div class="d-flex align-center justify-space-between px-2 pb-1">
              <v-btn size="x-small" variant="text" color="#a21ee5" class="font-weight-bold" @click="onClearDate">
                {{ tLabel('clear_date_to_today', 'Reset to Today') }}
              </v-btn>
              <v-btn size="x-small" variant="text" color="#546E7A" @click="dateMenuOpen = false">
                {{ tLabel('close', 'Close') }}
              </v-btn>
            </div>
          </v-card>
        </v-menu>

        <v-btn
          v-if="filters.isHistoricalValuationDate.value"
          icon
          size="x-small"
          variant="tonal"
          color="warning"
          :title="tLabel('clear_date_to_today', 'Reset to Today')"
          @click="onClearDate"
        >
          <v-icon size="14">mdi-close</v-icon>
        </v-btn>
      </div>

      <div class="d-flex align-center ga-2 flex-wrap">
        <v-chip
          v-if="filters.isHistoricalValuationDate.value"
          size="x-small"
          color="warning"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="12">mdi-history</v-icon>
          {{ tLabel('historical_snapshot_label', 'Historical Snapshot') }}: {{ formatDate(filters.activeValuationDate.value) }}
        </v-chip>

        <v-btn
          v-if="hasAnyGlobalFilter"
          size="x-small"
          variant="tonal"
          color="warning"
          rounded="lg"
          prepend-icon="mdi-filter-off"
          class="font-weight-bold"
          @click="onResetAll"
        >
          {{ tLabel('reset_all_filters', 'Reset Filters') }}
        </v-btn>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { useRouter } from 'vue-router';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import { useAuth } from '@/stores/Auth';
import { useWarehouseSync } from '../composables/useWarehouseSync';
import { useWarehouseFilters } from '../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';
import WarehouseWorkspaceSkeleton from './WarehouseWorkspaceSkeleton.vue';

defineOptions({ name: 'WarehouseHeroBar' });

const props = defineProps({
  loading: {
    type: Boolean,
    default: false,
  },
  exportLoading: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['refresh', 'export', 'print', 'date-change', 'reset-filters']);

const router = useRouter();
const auth = useAuth();
const sync = useWarehouseSync();
const filters = useWarehouseFilters();
const { tLabel, formatNumber, formatDate, currency, isDark } = useWarehouseFormatters();

const dateMenuOpen = ref(false);

const canAccessStorageInvoices = computed(() => {
  if (typeof auth.hasPermission === 'function') {
    return auth.hasPermission('warehouses.storage_invoices');
  }
  return true;
});

const companyBadgeCount = computed(() => {
  const storeCount = sync.companyWarehouses.value.length;
  return storeCount || filters.heroStats.company_chambers_count || 0;
});

const clientBadgeCount = computed(() => {
  const storeCount = sync.thirdPartyWarehouses.value.length;
  return storeCount || filters.heroStats.third_party_chambers_count || 0;
});

const densityOptions = computed(() => [
  { value: 'spacious', label: tLabel('table_density_spacious', 'Spacious'), icon: 'mdi-view-headline' },
  { value: 'comfortable', label: tLabel('table_density_comfortable', 'Comfortable'), icon: 'mdi-table-row' },
  { value: 'compact', label: tLabel('table_density_compact', 'Compact'), icon: 'mdi-table-row-height' },
]);

const currentDensityLabel = computed(() => {
  const found = densityOptions.value.find((d) => d.value === filters.tableDensity.value);
  return found ? found.label : tLabel('table_density_spacious', 'Spacious');
});

const hasAnyGlobalFilter = computed(() => Boolean(
  filters.isHistoricalValuationDate.value ||
  filters.selectedWarehouseIds.value.length > 0 ||
  filters.selectedPartnerKey.value ||
  filters.valuationMode.value !== 'auto' ||
  filters.stockTypeCategory.value !== 'all'
));

function goToRoute(name) {
  router.push({ name });
}

function onPresetSelect(preset) {
  filters.setValuationDatePreset(preset);
  dateMenuOpen.value = false;
  sync.markAllOtherWorkspacesStale(sync.activeWorkspace.value);
  emit('date-change', filters.activeValuationDate.value);
}

function onCalendarSelect(val) {
  filters.setValuationCalendarDate(val);
  dateMenuOpen.value = false;
  sync.markAllOtherWorkspacesStale(sync.activeWorkspace.value);
  emit('date-change', filters.activeValuationDate.value);
}

function onClearDate() {
  filters.clearValuationDateToToday();
  dateMenuOpen.value = false;
  sync.markAllOtherWorkspacesStale(sync.activeWorkspace.value);
  emit('date-change', filters.activeValuationDate.value);
}

function onResetAll() {
  filters.resetGlobalFilters();
  sync.markAllOtherWorkspacesStale(sync.activeWorkspace.value);
  emit('reset-filters');
}
</script>

<style scoped>
.wh-hero {
  background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);
  border-radius: 18px 18px 0 0;
  padding: 16px 22px;
  color: #ffffff;
}
.wh-hero-icon {
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border-radius: 14px;
  width: 44px;
  height: 44px;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 0.25);
}
.wh-hero-title {
  font-size: 1.25rem;
  font-weight: 800;
  letter-spacing: -0.02em;
}
.wh-hero-sub {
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
  animation: whPulse 1.8s infinite;
}
@keyframes whPulse {
  0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(105, 240, 174, 0.7); }
  70% { transform: scale(1.15); box-shadow: 0 0 0 7px rgba(105, 240, 174, 0); }
  100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(105, 240, 174, 0); }
}
.wh-hero-kpi {
  display: flex;
  flex-direction: column;
  background: rgba(255, 255, 255, 0.14);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.22);
  border-radius: 12px;
  padding: 6px 13px;
  min-width: 104px;
  text-align: center;
  color: #ffffff;
  transition: background 0.15s ease, transform 0.15s ease, border-color 0.15s ease;
}
.wh-hero-kpi-btn {
  cursor: pointer;
}
.wh-hero-kpi-btn:hover {
  background: rgba(255, 255, 255, 0.24);
  transform: translateY(-1px);
}
.wh-hero-kpi-btn.is-active {
  background: rgba(255, 255, 255, 0.28);
  border-color: rgba(255, 255, 255, 0.65);
}
.wh-hero-kpi-val {
  font-size: 0.94rem;
  font-weight: 800;
  color: #ffffff;
  line-height: 1.2;
}
.wh-hero-kpi-val small {
  font-size: 0.7rem;
  opacity: 0.85;
}
.wh-hero-kpi-lbl {
  font-size: 0.65rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.88;
  color: #ffffff;
  margin-top: 2px;
}
@media (max-width: 768px) {
  .wh-hero {
    padding: 12px 14px;
  }
  .wh-hero-title {
    font-size: 1.05rem;
  }
  .wh-hero-kpi {
    min-width: 88px;
    padding: 5px 9px;
  }
}
</style>
