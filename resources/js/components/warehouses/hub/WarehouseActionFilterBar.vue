<template>
  <v-card
    :class="['wh-filter-bar-card rounded-xl border bg-surface mb-0 pa-4 pa-md-5', { 'wh-dark-root': isDark }]"
    style="border-radius: 18px !important;"
    elevation="0"
  >
    <v-row dense align="center" class="gr-2">
      <!-- 1. Scoped Warehouses Multi-Select (Company / Client / Packaging) -->
      <v-col cols="12" sm="6" :md="scope === 'client' ? 3 : 4">
        <v-autocomplete
          :model-value="filters.warehouse_ids"
          :items="warehouses"
          item-title="name"
          item-value="id"
          :label="warehouseSelectLabel"
          :placeholder="tLabel('wh_all_scoped_warehouses', 'All Chambers')"
          multiple
          chips
          closable-chips
          clearable
          variant="outlined"
          density="compact"
          rounded="pill"
          color="#a21ee5"
          hide-details
          prepend-inner-icon="mdi-warehouse"
          @update:modelValue="(val) => updateFilter('warehouse_ids', Array.isArray(val) ? val : [])"
        >
          <template #chip="{ props: chipProps, item, index }">
            <v-chip
              v-if="index < 2"
              v-bind="chipProps"
              size="x-small"
              color="#a21ee5"
              variant="tonal"
              class="font-weight-bold"
              closable
            >
              {{ item.raw?.name || item.title }}
            </v-chip>
            <span v-else-if="index === 2" class="text-caption font-weight-bold ml-1" style="color: #a21ee5;">
              +{{ (filters.warehouse_ids?.length || 0) - 2 }}
            </span>
          </template>
          <template #item="{ props: itemProps, item }">
            <v-list-item v-bind="itemProps" :title="item.raw?.name || item.title" rounded="lg">
              <template #prepend="{ isSelected }">
                <v-checkbox-btn :model-value="isSelected" color="#a21ee5" density="compact" />
              </template>
            </v-list-item>
          </template>
        </v-autocomplete>
      </v-col>

      <!-- 2. Client Filter (ONLY on Client Custody scope) -->
      <v-col v-if="scope === 'client'" cols="12" sm="6" md="2">
        <v-autocomplete
          :model-value="filters.client_id"
          :items="clients"
          item-title="name"
          item-value="id"
          :label="tLabel('wh_filter_by_client', 'Filter by Client')"
          :placeholder="tLabel('wh_all_clients', 'All Clients')"
          clearable
          variant="outlined"
          density="compact"
          rounded="pill"
          color="#a21ee5"
          hide-details
          prepend-inner-icon="mdi-account-tie-outline"
          @update:modelValue="(val) => updateFilter('client_id', val ?? null)"
        />
      </v-col>

      <!-- 3. Valuation Mode (Company & Client scopes only — hidden on Packaging) -->
      <v-col v-if="scope !== 'packaging'" cols="12" sm="6" :md="scope === 'client' ? 2 : 2">
        <v-select
          :model-value="filters.valuation_mode"
          :items="valuationModeOptions"
          item-title="label"
          item-value="value"
          :label="tLabel('wh_valuation_mode', 'Valuation Mode')"
          variant="outlined"
          density="compact"
          rounded="pill"
          color="#a21ee5"
          hide-details
          prepend-inner-icon="mdi-cash-sync"
          @update:modelValue="(val) => updateFilter('valuation_mode', val || 'auto')"
        />
      </v-col>

      <!-- 4. Stock Status Filter -->
      <v-col cols="12" sm="6" md="2">
        <v-select
          :model-value="filters.status"
          :items="statusOptions"
          item-title="label"
          item-value="value"
          :label="tLabel('wh_stock_status', 'Stock Status')"
          variant="outlined"
          density="compact"
          rounded="pill"
          color="#a21ee5"
          hide-details
          prepend-inner-icon="mdi-package-check"
          @update:modelValue="(val) => updateFilter('status', val || 'in_stock')"
        />
      </v-col>

      <!-- 4b. Clean Search Input on Packaging scope -->
      <v-col v-if="scope === 'packaging'" cols="12" sm="6" md="3">
        <v-text-field
          :model-value="filters.search"
          :label="tLabel('search', 'Search')"
          clearable
          variant="outlined"
          density="compact"
          rounded="pill"
          color="#a21ee5"
          hide-details
          prepend-inner-icon="mdi-magnify"
          @update:modelValue="(val) => updateFilter('search', val || '')"
        />
      </v-col>

      <!-- 5. VCalendar Range DatePicker Popover (with Inventory Checkpoint Dots) -->
      <v-col cols="12" sm="8" :md="scope === 'company' ? 3 : 2">
        <v-menu v-model="dateMenuOpen" :close-on-content-click="false" location="bottom end">
          <template #activator="{ props: menuProps }">
            <v-text-field
              v-bind="menuProps"
              :model-value="dateRangeDisplayText"
              :label="tLabel('date_range', 'Date Range')"
              readonly
              :clearable="hasDateRange"
              variant="outlined"
              density="compact"
              rounded="pill"
              color="#a21ee5"
              hide-details
              prepend-inner-icon="mdi-calendar-range"
              class="wh-date-trigger-input"
              @click:clear.stop="applyAllActiveStock"
            >
              <template v-if="sortedInventoryMarkers.length" #append-inner>
                <span
                  class="wh-inv-badge-dot"
                  :title="tLabel('wh_inventory_dot_legend', 'Inventory Checkpoint')"
                ></span>
              </template>
            </v-text-field>
          </template>

          <v-card
            :class="['wh-calendar-popover rounded-xl border bg-surface pa-4', { 'wh-dark-root': isDark }]"
            style="border-radius: 18px !important;"
            elevation="12"
            min-width="320"
            max-width="660"
          >
            <!-- Quick Preset Buttons -->
            <div class="d-flex align-center flex-wrap ga-2 mb-3 pb-2 border-b">
              <v-chip
                size="x-small"
                :color="!hasDateRange ? '#a21ee5' : undefined"
                :variant="!hasDateRange ? 'flat' : 'tonal'"
                :class="['cursor-pointer font-weight-bold', { 'text-white': !hasDateRange }]"
                @click="applyAllActiveStock"
              >
                <v-icon start size="12">mdi-all-inclusive</v-icon>
                {{ tLabel('wh_all_active_stock', 'All Active Stock') }}
              </v-chip>

              <v-chip
                v-if="latestInventoryDate"
                size="x-small"
                :color="isSinceLastInventoryActive ? '#a21ee5' : '#E65100'"
                :variant="isSinceLastInventoryActive ? 'flat' : 'tonal'"
                :class="['cursor-pointer font-weight-bold', { 'text-white': isSinceLastInventoryActive }]"
                @click="applySinceLastInventory"
              >
                <v-icon start size="12">mdi-clipboard-check-outline</v-icon>
                {{ tLabel('wh_since_last_inventory', 'Since Last Inventory') }}
                <span class="ml-1 opacity-85">({{ formatDate(latestInventoryDate) }})</span>
              </v-chip>

              <v-chip
                size="x-small"
                :color="activeQuickPreset === 'this_month' ? '#a21ee5' : undefined"
                :variant="activeQuickPreset === 'this_month' ? 'flat' : 'tonal'"
                :class="['cursor-pointer font-weight-bold', { 'text-white': activeQuickPreset === 'this_month' }]"
                @click="applyThisMonth"
              >
                {{ tLabel('this_month', 'This Month') }}
              </v-chip>

              <v-chip
                size="x-small"
                :color="activeQuickPreset === 'last_30_days' ? '#a21ee5' : undefined"
                :variant="activeQuickPreset === 'last_30_days' ? 'flat' : 'tonal'"
                :class="['cursor-pointer font-weight-bold', { 'text-white': activeQuickPreset === 'last_30_days' }]"
                @click="applyLast30Days"
              >
                {{ tLabel('last_30_days', 'Last 30 Days') }}
              </v-chip>

              <v-chip
                v-if="hasDateRange"
                size="x-small"
                color="red-lighten-1"
                variant="tonal"
                class="cursor-pointer font-weight-bold ml-auto"
                @click="applyAllActiveStock"
              >
                <v-icon start size="12">mdi-close</v-icon>
                {{ tLabel('clear', 'Clear') }}
              </v-chip>
            </div>

            <!-- VCalendar Range DatePicker with Inventory Dots & Hover Popover -->
            <div class="wh-vcal-wrap rounded-xl border pa-1">
              <DatePicker
                v-model.range="localDateRange"
                :is-dark="isDark"
                :locale="langShort"
                mode="date"
                color="purple"
                :attributes="calendarAttributes"
                :columns="displaySmAndUp ? 2 : 1"
                expanded
                borderless
                @update:modelValue="onCalendarRangeChange"
              />
            </div>

            <!-- Compact Inventory Checkpoint Legend & Clickable Checkpoint Pills -->
            <div class="mt-3 pt-2 border-t">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center flex-wrap text-caption text-medium-emphasis">
                  <span class="wh-inv-legend-dot mr-2"></span>
                  <span class="font-weight-bold mr-1">{{ tLabel('wh_inventory_dot_legend', 'Inventory Baseline') }}:</span>
                  <span>{{ tLabel('wh_inventory_on_date_hint', 'Hover dotted day for details') }}</span>
                </div>
                <v-btn
                  size="x-small"
                  variant="flat"
                  color="#a21ee5"
                  rounded="pill"
                  class="font-weight-bold text-white px-3"
                  @click="dateMenuOpen = false"
                >
                  {{ tLabel('apply', 'Apply') }}
                </v-btn>
              </div>

              <div v-if="recentCheckpointMarkers.length" class="d-flex align-center flex-wrap ga-2 mt-2">
                <v-chip
                  v-for="mk in recentCheckpointMarkers"
                  :key="mk.date"
                  size="x-small"
                  :color="filters.date_start === mk.date ? '#a21ee5' : '#E65100'"
                  :variant="filters.date_start === mk.date ? 'flat' : 'tonal'"
                  :class="['cursor-pointer font-weight-bold', { 'text-white': filters.date_start === mk.date }]"
                  @click="jumpToCheckpoint(mk.date)"
                >
                  <span class="wh-inv-chip-dot mr-2"></span>
                  {{ formatDate(mk.date) }}
                  <span class="ml-1 opacity-80">
                    ({{ mk.total_warehouses || mk.warehouses?.length || 1 }})
                  </span>
                </v-chip>
              </div>
            </div>
          </v-card>
        </v-menu>
      </v-col>

      <!-- 6. Action Buttons (Refresh & Reset) -->
      <v-col cols="12" sm="4" md="1" class="d-flex align-center justify-end ga-2">
        <v-tooltip :text="tLabel('refresh', 'Refresh')" location="top">
          <template #activator="{ props: tipProps }">
            <v-btn
              v-bind="tipProps"
              icon
              size="small"
              variant="tonal"
              color="#a21ee5"
              rounded="pill"
              :loading="loading"
              @click="emit('refresh')"
            >
              <v-icon size="18">mdi-refresh</v-icon>
            </v-btn>
          </template>
        </v-tooltip>

        <v-tooltip v-if="hasActiveFilters" :text="tLabel('reset', 'Reset')" location="top">
          <template #activator="{ props: tipProps }">
            <v-btn
              v-bind="tipProps"
              icon
              size="small"
              variant="tonal"
              color="warning"
              rounded="pill"
              @click="emit('reset')"
            >
              <v-icon size="18">mdi-filter-off</v-icon>
            </v-btn>
          </template>
        </v-tooltip>
      </v-col>
    </v-row>
  </v-card>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import moment from 'moment';
import { useDisplay } from 'vuetify';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import { useMain } from '@/stores/Main';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';

defineOptions({ name: 'WarehouseActionFilterBar' });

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
  filters: {
    type: Object,
    required: true,
  },
  loading: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['update:filters', 'refresh', 'reset']);

const main = useMain();
const { smAndUp: displaySmAndUp } = useDisplay();
const { tLabel, formatDate, isDark, activeLocale } = useWarehouseFormatters();

const dateMenuOpen = ref(false);
const localDateRange = ref(null);

const langShort = computed(() => main.lang?.short || main.lang?.code || activeLocale.value || 'en');

function parseYmdToLocalDate(ymd) {
  if (!ymd || typeof ymd !== 'string') return null;
  const parts = ymd.split('-');
  if (parts.length !== 3) return null;
  const y = Number(parts[0]);
  const m = Number(parts[1]);
  const d = Number(parts[2]);
  if (!Number.isFinite(y) || !Number.isFinite(m) || !Number.isFinite(d)) return null;
  return new Date(y, m - 1, d);
}

function formatLocalDateToYmd(dateObj) {
  if (!dateObj) return null;
  return moment(dateObj).format('YYYY-MM-DD');
}

watch(
  () => [props.filters?.date_start, props.filters?.date_end],
  ([start, end]) => {
    if (start && end) {
      const s = parseYmdToLocalDate(start);
      const e = parseYmdToLocalDate(end);
      if (s && e) {
        localDateRange.value = { start: s, end: e };
        return;
      }
    }
    localDateRange.value = null;
  },
  { immediate: true }
);

const warehouseSelectLabel = computed(() => {
  if (props.scope === 'client') {
    return tLabel('wh_select_client_warehouses', 'Client Chambers');
  }
  if (props.scope === 'packaging') {
    return tLabel('wh_select_packaging_warehouses', 'Packaging Warehouses');
  }
  return tLabel('wh_select_company_warehouses', 'Company Chambers');
});

const valuationModeOptions = computed(() => [
  { value: 'auto', label: tLabel('wh_val_auto', 'Auto (Smart)') },
  { value: 'ongoing', label: tLabel('wh_val_ongoing', 'Ongoing WAP') },
  { value: 'dated', label: tLabel('wh_val_dated', 'Dated WAP') },
  { value: 'historical', label: tLabel('wh_val_historical', 'Historical Avg') },
]);

const statusOptions = computed(() => [
  { value: 'in_stock', label: tLabel('wh_status_in_stock', 'In Stock') },
  { value: 'all', label: tLabel('wh_status_all', 'All Lots') },
  { value: 'partially_out', label: tLabel('wh_status_partially_out', 'Partially Out') },
  { value: 'depleted', label: tLabel('wh_status_depleted', 'Depleted') },
]);

const hasDateRange = computed(() => Boolean(props.filters?.date_start || props.filters?.date_end));

const dateRangeDisplayText = computed(() => {
  const s = props.filters?.date_start;
  const e = props.filters?.date_end;
  if (s && e) {
    return `${formatDate(s)} → ${formatDate(e)}`;
  }
  if (s) {
    return `${formatDate(s)} → ...`;
  }
  return tLabel('wh_all_active_stock', 'All Active Stock');
});

const sortedInventoryMarkers = computed(() => {
  const list = Array.isArray(props.inventoryMarkers) ? [...props.inventoryMarkers] : [];
  return list
    .filter((m) => m && m.date)
    .sort((a, b) => String(b.date).localeCompare(String(a.date)));
});

const latestInventoryDate = computed(() => sortedInventoryMarkers.value[0]?.date || null);
const recentCheckpointMarkers = computed(() => sortedInventoryMarkers.value.slice(0, 4));

const isSinceLastInventoryActive = computed(() => {
  if (!latestInventoryDate.value) return false;
  const todayStr = moment().format('YYYY-MM-DD');
  return props.filters?.date_start === latestInventoryDate.value && props.filters?.date_end === todayStr;
});

const activeQuickPreset = computed(() => {
  const s = props.filters?.date_start;
  const e = props.filters?.date_end;
  if (!s || !e) return null;
  const todayStr = moment().format('YYYY-MM-DD');
  if (e !== todayStr) return null;
  if (s === moment().startOf('month').format('YYYY-MM-DD')) return 'this_month';
  if (s === moment().subtract(29, 'days').format('YYYY-MM-DD')) return 'last_30_days';
  return null;
});

const calendarAttributes = computed(() => {
  return sortedInventoryMarkers.value
    .map((marker) => {
      const dateObj = parseYmdToLocalDate(marker.date);
      if (!dateObj) return null;
      const whList = Array.isArray(marker.warehouses) ? marker.warehouses : [];
      const summaryParts = whList.map((w) => {
        const itemsTxt = Number(w.items_count) > 0 ? ` (${w.items_count} items)` : '';
        return `${w.warehouse_name}${itemsTxt}`;
      });
      const labelPrefix = tLabel('wh_inventory_checkpoint', 'Inventory');
      const popoverLabel = summaryParts.length
        ? `${labelPrefix}: ${summaryParts.join(' • ')}`
        : `${labelPrefix}: ${formatDate(marker.date)}`;

      return {
        key: `wh-inv-${marker.date}`,
        dates: dateObj,
        dot: {
          color: 'orange',
          class: 'wh-inv-dot',
        },
        popover: {
          label: popoverLabel,
          visibility: 'hover',
        },
      };
    })
    .filter(Boolean);
});

const hasActiveFilters = computed(() => {
  const f = props.filters || {};
  return Boolean(
    (Array.isArray(f.warehouse_ids) && f.warehouse_ids.length > 0) ||
      f.client_id ||
      (f.status && f.status !== 'in_stock') ||
      (props.scope !== 'packaging' && f.valuation_mode && f.valuation_mode !== 'auto') ||
      f.date_start ||
      f.date_end ||
      (f.search && String(f.search).trim() !== '')
  );
});

function updateFilter(key, val) {
  emit('update:filters', {
    ...props.filters,
    [key]: val,
  });
}

function setDateRange(startStr, endStr, closeMenu = true) {
  emit('update:filters', {
    ...props.filters,
    date_start: startStr || null,
    date_end: endStr || null,
  });
  if (closeMenu) {
    dateMenuOpen.value = false;
  }
}

function applyAllActiveStock() {
  localDateRange.value = null;
  setDateRange(null, null, true);
}

function applySinceLastInventory() {
  if (!latestInventoryDate.value) return;
  const todayStr = moment().format('YYYY-MM-DD');
  setDateRange(latestInventoryDate.value, todayStr, true);
}

function applyThisMonth() {
  setDateRange(moment().startOf('month').format('YYYY-MM-DD'), moment().format('YYYY-MM-DD'), true);
}

function applyLast30Days() {
  setDateRange(moment().subtract(29, 'days').format('YYYY-MM-DD'), moment().format('YYYY-MM-DD'), true);
}

function jumpToCheckpoint(dateStr) {
  if (!dateStr) return;
  setDateRange(dateStr, moment().format('YYYY-MM-DD'), true);
}

function onCalendarRangeChange(rangeVal) {
  if (rangeVal && rangeVal.start && rangeVal.end) {
    const startStr = formatLocalDateToYmd(rangeVal.start);
    const endStr = formatLocalDateToYmd(rangeVal.end);
    if (startStr && endStr) {
      setDateRange(startStr, endStr, false);
    }
  }
}
</script>

<style scoped>
.wh-filter-bar-card {
  background: rgb(var(--v-theme-surface));
}

.wh-date-trigger-input :deep(input) {
  cursor: pointer;
}

.wh-inv-badge-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #f57c00;
  box-shadow: 0 0 0 2px rgba(245, 124, 0, 0.25);
  display: inline-block;
  flex-shrink: 0;
}

.wh-inv-legend-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  background: #f57c00;
  display: inline-block;
  flex-shrink: 0;
}

.wh-inv-chip-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: currentColor;
  display: inline-block;
}

.wh-vcal-wrap {
  background: rgba(162, 30, 229, 0.02);
}

:deep(.wh-inv-dot) {
  background-color: #f57c00 !important;
  box-shadow: 0 0 0 2px rgba(245, 124, 0, 0.28);
}
</style>

<style>
.vc-popover-content,
.vc-popover-content .vc-day-popover-row-label {
  max-width: 310px;
  white-space: normal !important;
  line-height: 1.35;
  word-break: break-word;
}
</style>
