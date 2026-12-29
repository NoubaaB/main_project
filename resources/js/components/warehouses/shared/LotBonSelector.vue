<template>
  <div class="lot-bon-selector" :class="{ 'lot-bon-selector--dark': isDark }">
    <v-autocomplete
      :model-value="modelValue"
      :items="selectableItems"
      item-title="title"
      item-value="value"
      :label="resolvedLabel"
      :placeholder="resolvedPlaceholder"
      :disabled="disabled || !stockableId"
      :loading="loading"
      :error="hasOverExitError"
      :error-messages="overExitErrorMessage ? [overExitErrorMessage] : []"
      :hide-details="hasOverExitError ? 'auto' : true"
      variant="outlined"
      density="compact"
      :rounded="rounded"
      :color="color"
      clearable
      chips
      prepend-inner-icon="mdi-barcode-scan"
      :no-data-text="noDataText"
      @update:modelValue="onSelectionChange"
    >
      <template #chip="{ item }">
        <v-chip
          size="small"
          :color="color"
          variant="tonal"
          closable
          class="font-weight-bold font-mono"
          @click:close="onSelectionChange(null)"
        >
          <v-icon start size="13">mdi-barcode</v-icon>
          <span>{{ item.raw.bonDisplay }}</span>
          <span class="ml-1 opacity-80">
            ({{ formatNumber(item.raw.effectiveRemaining) }} {{ item.raw.unitLabel }})
          </span>
        </v-chip>
      </template>

      <template #item="{ item, props: itemProps }">
        <v-list-item v-bind="itemProps" rounded="lg" class="my-1">
          <template #prepend>
            <v-avatar size="30" :color="color" variant="tonal" rounded="lg" class="mr-2">
              <v-icon size="16" :color="color">mdi-package-variant</v-icon>
            </v-avatar>
          </template>

          <template #title>
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="font-weight-bold font-mono text-body-2">{{ item.raw.bonDisplay }}</span>
              <v-chip
                v-if="item.raw.bon_resolution_status && item.raw.bon_resolution_status !== 'resolved'"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ resolutionLabel(item.raw.bon_resolution_status) }}
              </v-chip>
              <v-chip
                v-if="item.raw._preservedOutsideRegime"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="11">mdi-history</v-icon>
                {{ tLabel('historical_warehouse_outside_regime', 'Historical warehouse (outside current allowed stock regimes)') }}
              </v-chip>
            </div>
          </template>

          <template #subtitle>
            <div class="d-flex align-center flex-wrap ga-2 text-caption mt-1">
              <span class="d-inline-flex align-center ga-1">
                <v-icon size="12">mdi-warehouse</v-icon>
                {{ item.raw.warehouse_name || `#${item.raw.warehouse_id}` }}
              </span>
              <span>&bull;</span>
              <span class="d-inline-flex align-center ga-1 tabular-nums">
                <v-icon size="12">mdi-calendar-outline</v-icon>
                {{ formatDate(item.raw.entry_date) }}
              </span>
              <span v-if="item.raw.draftDeducted > 0" class="font-weight-medium" style="color: #E65100;">
                &bull; {{ tLabel('lot_in_draft_short', 'In draft') }}: -{{ formatNumber(item.raw.draftDeducted) }}
              </span>
            </div>
          </template>

          <template #append>
            <div class="d-flex flex-column align-end">
              <v-chip
                size="x-small"
                color="#00897B"
                variant="tonal"
                class="font-weight-bold tabular-nums"
              >
                {{ formatNumber(item.raw.effectiveRemaining) }} {{ item.raw.unitLabel }}
              </v-chip>
              <span class="text-caption text-medium-emphasis tabular-nums" style="font-size: 10px;">
                / {{ formatNumber(item.raw.entered_qty) }} {{ item.raw.unitLabel }}
              </span>
            </div>
          </template>
        </v-list-item>
      </template>

      <template #no-data>
        <v-list-item>
          <v-list-item-title class="text-caption text-medium-emphasis d-flex align-center ga-2">
            <v-icon size="15" :color="color">mdi-package-variant-remove</v-icon>
            <span>{{ noDataText }}</span>
          </v-list-item-title>
        </v-list-item>
      </template>
    </v-autocomplete>

    <!-- Selected Lot Live Remaining Info Strip -->
    <div
      v-if="selectedLot"
      class="lot-info-strip mt-2 px-3 py-2 rounded-lg d-flex align-center justify-space-between flex-wrap ga-2 text-caption"
      :class="{ 'lot-info-strip--error': hasOverExitError }"
      :style="!hasOverExitError ? { borderColor: color + '3d', backgroundColor: color + '0d' } : undefined"
    >
      <div class="d-flex align-center flex-wrap ga-2">
        <v-icon size="16" :color="hasOverExitError ? 'error' : color">
          {{ hasOverExitError ? 'mdi-alert-circle' : 'mdi-barcode-scan' }}
        </v-icon>
        <span class="font-weight-bold font-mono">{{ selectedLot.bonDisplay }}</span>
        <span class="text-medium-emphasis">&bull;</span>
        <span class="d-inline-flex align-center ga-1 text-medium-emphasis">
          <v-icon size="13">mdi-warehouse</v-icon>
          {{ selectedLot.warehouse_name || `#${selectedLot.warehouse_id}` }}
        </span>
        <span class="text-medium-emphasis">&bull;</span>
        <span class="text-medium-emphasis tabular-nums">{{ formatDate(selectedLot.entry_date) }}</span>
        <v-chip
          v-if="selectedLot._preservedOutsideRegime"
          size="x-small"
          color="warning"
          variant="tonal"
          class="font-weight-medium"
        >
          <v-icon start size="11">mdi-history</v-icon>
          {{ tLabel('historical_warehouse_outside_regime', 'Historical warehouse (outside current allowed stock regimes)') }}
        </v-chip>
      </div>

      <div class="d-flex align-center flex-wrap ga-2">
        <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold tabular-nums">
          {{ tLabel('lot_remaining_qty', 'Remaining') }}:
          {{ formatNumber(selectedLot.effectiveRemaining) }} {{ selectedLot.unitLabel }}
        </v-chip>

        <v-chip size="x-small" color="#546E7A" variant="tonal" class="tabular-nums">
          {{ tLabel('lot_entered_qty', 'Entered') }}:
          {{ formatNumber(selectedLot.entered_qty) }} {{ selectedLot.unitLabel }}
        </v-chip>

        <v-chip
          v-if="requestedNumeric > 0 && !hasOverExitError"
          size="x-small"
          :color="color"
          variant="flat"
          class="font-weight-bold text-white tabular-nums"
        >
          {{ tLabel('lot_after_exit', 'After exit') }}:
          {{ formatNumber(remainingAfterExit) }} {{ selectedLot.unitLabel }}
        </v-chip>
      </div>
    </div>

    <!-- Fetch Error Banner -->
    <v-alert
      v-if="fetchError"
      type="error"
      variant="tonal"
      density="compact"
      rounded="lg"
      class="mt-2 text-caption"
    >
      <div class="d-flex align-center justify-space-between ga-2">
        <span>{{ fetchError }}</span>
        <v-btn size="x-small" color="error" variant="text" @click="fetchLots">
          {{ tLabel('retry', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { useWarehouse } from '@/stores/Warehouse';
import {
  isWarehouseAllowedByStockRegimes,
  normalizeAllowedStockRegimes,
} from '@/utils/warehouseSelectHelper';
import { useWarehouseFormatters } from '@/components/warehouses/composables/useWarehouseFormatters';

defineOptions({ name: 'LotBonSelector' });

const props = defineProps({
  modelValue: {
    type: [Number, String],
    default: null,
  },
  stockableType: {
    type: String,
    default: 'FishType',
  },
  stockableId: {
    type: [Number, String],
    default: null,
  },
  warehouseId: {
    type: [Number, String],
    default: null,
  },
  allowedStockRegimes: {
    type: Array,
    default: () => [],
  },
  asOfDate: {
    type: String,
    default: null,
  },
  requestedQty: {
    type: [Number, String],
    default: null,
  },
  localDeductions: {
    type: Object,
    default: () => ({}),
  },
  color: {
    type: String,
    default: '#a21ee5',
  },
  rounded: {
    type: [Boolean, String],
    default: true,
  },
  label: {
    type: String,
    default: '',
  },
  placeholder: {
    type: String,
    default: '',
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  refreshTrigger: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['update:modelValue', 'lot-selected', 'lots-loaded']);

const { isDark, tLabel, formatNumber, formatDate } = useWarehouseFormatters();
const warehouseStore = useWarehouse();

const rawLots = ref([]);
const loading = ref(false);
const fetchError = ref('');
let fetchSeq = 0;

const normalizedAllowedStockRegimes = computed(() =>
  normalizeAllowedStockRegimes(props.allowedStockRegimes)
);

const allowedRegimeKey = computed(() =>
  [...normalizedAllowedStockRegimes.value].sort().join(',')
);

function resolveLotWarehouseCandidate(lot, whMap) {
  const regime = String(lot?.stock_regime || '').trim().toLowerCase();
  if (regime === 'packaging') {
    return { stock_type: 'company', is_carton_source: true, warehouse_type: 'PackageType' };
  }
  if (regime === 'third_party' || regime === 'company' || regime === 'spare_parts') {
    return { stock_type: regime, is_carton_source: false, warehouse_type: 'FishType' };
  }
  const whObj = whMap.get(Number(lot?.warehouse_id));
  if (whObj) return whObj;
  if (lot?.stock_type !== undefined || lot?.is_carton_source !== undefined || lot?.warehouse_type !== undefined) {
    return {
      stock_type: lot.stock_type,
      is_carton_source: lot.is_carton_source,
      warehouse_type: lot.warehouse_type,
    };
  }
  return null;
}

const warehouseById = computed(() => {
  const m = new Map();
  (warehouseStore.list || []).forEach((w) => {
    if (w && w.id != null) m.set(Number(w.id), w);
  });
  return m;
});

const resolvedLabel = computed(() => props.label || tLabel('lot_select_entry_bon', 'Select Entry Bon (Lot)'));
const resolvedPlaceholder = computed(() =>
  !props.stockableId
    ? tLabel('lot_select_article_first', 'Select fish type / article first')
    : (props.placeholder || tLabel('lot_choose_bon_placeholder', 'Choose entry bon...'))
);

function resolutionLabel(status) {
  if (status === 'legacy_duplicate') return tLabel('lot_status_legacy_duplicate', 'Legacy Duplicate');
  if (status === 'unresolved_missing') return tLabel('lot_status_unresolved_missing', 'Missing Bon');
  return tLabel('lot_status_resolved', 'Resolved');
}

const selectableItems = computed(() => {
  const deductions = props.localDeductions || {};
  const allowedRegimes = normalizedAllowedStockRegimes.value;
  const hasRegimeFilter = allowedRegimes.length > 0;
  const whMap = warehouseById.value;
  const selectedId = props.modelValue != null && props.modelValue !== '' ? Number(props.modelValue) : null;

  return (rawLots.value || [])
    .map((lot) => {
      const id = Number(lot.id);
      const isPkg = String(lot.stockable_type || props.stockableType) === 'PackageType';
      const baseRemain = isPkg && Number(lot.remaining_packages) > 0
        ? Number(lot.remaining_packages)
        : Number(lot.remaining_qty || 0);
      const draftDeducted = Number(deductions[id] || 0);
      const effectiveRemaining = Math.max(0, Math.round((baseRemain - draftDeducted) * 100) / 100);
      const bonDisplay = lot.entry_bon || lot.reception_tracking_number || `#${id}`;
      const unitLabel = isPkg ? tLabel('units', 'units') : (lot.unit || 'Kg');

      let allowedByRegime = true;
      if (hasRegimeFilter) {
        const whCandidate = resolveLotWarehouseCandidate(lot, whMap);
        if (whCandidate) {
          allowedByRegime = isWarehouseAllowedByStockRegimes(whCandidate, allowedRegimes);
        }
      }

      return {
        ...lot,
        id,
        value: id,
        bonDisplay,
        unitLabel,
        draftDeducted,
        effectiveRemaining,
        _allowedByRegime: allowedByRegime,
        _preservedOutsideRegime: Boolean(lot._preservedOutsideRegime) || (hasRegimeFilter && !allowedByRegime && selectedId === id),
        title: `${bonDisplay} — ${formatNumber(effectiveRemaining)} ${unitLabel} (${lot.warehouse_name || '#' + lot.warehouse_id})`,
      };
    })
    .filter((item) => {
      if (selectedId !== null && item.id === selectedId) {
        return true;
      }
      if (hasRegimeFilter && !item._allowedByRegime) {
        return false;
      }
      return item.effectiveRemaining > 0;
    });
});

const selectedLot = computed(() => {
  if (props.modelValue == null || props.modelValue === '') return null;
  const target = Number(props.modelValue);
  return selectableItems.value.find((item) => item.id === target) || null;
});

const requestedNumeric = computed(() => {
  const n = Number(props.requestedQty);
  return Number.isFinite(n) && n > 0 ? n : 0;
});

const hasOverExitError = computed(() => {
  if (!selectedLot.value || requestedNumeric.value <= 0) return false;
  return requestedNumeric.value > selectedLot.value.effectiveRemaining + 0.001;
});

const remainingAfterExit = computed(() => {
  if (!selectedLot.value) return 0;
  return Math.max(0, Math.round((selectedLot.value.effectiveRemaining - requestedNumeric.value) * 100) / 100);
});

const overExitErrorMessage = computed(() => {
  if (!hasOverExitError.value || !selectedLot.value) return '';
  return tLabel(
    'lot_over_exit_error',
    'Quantity exceeds remaining stock for bon {bon} ({remaining} {unit} available)'
  )
    .replace('{bon}', selectedLot.value.bonDisplay)
    .replace('{remaining}', formatNumber(selectedLot.value.effectiveRemaining))
    .replace('{unit}', selectedLot.value.unitLabel);
});

const noDataText = computed(() => {
  if (!props.stockableId) return tLabel('lot_select_article_first', 'Select fish type / article first');
  if (loading.value) return tLabel('loading', 'Loading...');
  return tLabel('lot_no_available_bons', 'No available lots with remaining stock');
});

async function fetchLots() {
  if (!props.stockableId) {
    rawLots.value = [];
    fetchError.value = '';
    emit('lots-loaded', []);
    return;
  }

  const seq = ++fetchSeq;
  loading.value = true;
  fetchError.value = '';

  try {
    const params = {
      stockable_type: props.stockableType || 'FishType',
      stockable_id: Number(props.stockableId),
    };
    if (props.warehouseId) {
      params.warehouse_id = Number(props.warehouseId);
    }
    if (normalizedAllowedStockRegimes.value.length > 0) {
      params.stock_regimes = normalizedAllowedStockRegimes.value;
    }
    if (props.asOfDate) {
      params.as_of_date = props.asOfDate;
    }

    const res = await axios.get('/api/stock-lots/selectable', { params });
    if (seq !== fetchSeq) return;
    let list = Array.isArray(res.data?.lots) ? res.data.lots : [];

    // Preserve currently selected historical lot when stock regime restriction excludes its warehouse
    const currentSelectedId = props.modelValue != null && props.modelValue !== '' ? Number(props.modelValue) : null;
    if (
      currentSelectedId !== null
      && normalizedAllowedStockRegimes.value.length > 0
      && !list.some((lot) => Number(lot.id) === currentSelectedId)
    ) {
      try {
        const fallbackParams = { ...params };
        delete fallbackParams.stock_regimes;
        const fallbackRes = await axios.get('/api/stock-lots/selectable', { params: fallbackParams });
        if (seq !== fetchSeq) return;
        const fallbackList = Array.isArray(fallbackRes.data?.lots) ? fallbackRes.data.lots : [];
        const preserved = fallbackList.find((lot) => Number(lot.id) === currentSelectedId);
        if (preserved) {
          list = [...list, { ...preserved, _preservedOutsideRegime: true }];
        }
      } catch (_) {
        // Non-fatal: keep regime-filtered list
      }
    }

    rawLots.value = list;
    emit('lots-loaded', selectableItems.value);

    // Emit updated lot metadata if current selection exists in fetched list
    if (props.modelValue != null && props.modelValue !== '') {
      const match = selectableItems.value.find((item) => item.id === Number(props.modelValue));
      if (match) {
        emit('lot-selected', match);
      }
    }
  } catch (err) {
    if (seq !== fetchSeq) return;
    console.error('[LotBonSelector] failed to load selectable lots:', err);
    fetchError.value = err.response?.data?.message || tLabel('lot_load_failed', 'Failed to load available lots');
    rawLots.value = [];
  } finally {
    if (seq === fetchSeq) {
      loading.value = false;
    }
  }
}

function onSelectionChange(val) {
  const numId = val != null && val !== '' ? Number(val) : null;
  emit('update:modelValue', numId);
  const match = numId ? selectableItems.value.find((item) => item.id === numId) || null : null;
  emit('lot-selected', match);
}

watch(
  () => [props.stockableType, props.stockableId, props.warehouseId, props.asOfDate, props.refreshTrigger, allowedRegimeKey.value],
  () => {
    fetchLots();
  },
  { immediate: true }
);

watch(
  () => props.modelValue,
  (newVal) => {
    const targetId = newVal != null && newVal !== '' ? Number(newVal) : null;
    if (
      targetId !== null
      && props.stockableId
      && normalizedAllowedStockRegimes.value.length > 0
      && !rawLots.value.some((lot) => Number(lot.id) === targetId)
    ) {
      fetchLots();
    }
  }
);

watch(
  selectedLot,
  (lot) => {
    emit('lot-selected', lot);
  }
);

defineExpose({
  refresh: fetchLots,
  selectedLot,
  hasOverExitError,
  selectableItems,
});
</script>

<style scoped>
.lot-info-strip {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.03);
  transition: border-color 0.18s ease, background-color 0.18s ease;
}

.lot-info-strip--error {
  border-color: rgba(var(--v-theme-error), 0.55) !important;
  background: rgba(var(--v-theme-error), 0.08) !important;
}

.font-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
