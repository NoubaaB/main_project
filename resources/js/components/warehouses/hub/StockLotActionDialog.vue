<template>
  <v-dialog
    v-model="dialogOpen"
    max-width="720"
    width="95vw"
    persistent
    scrollable
  >
    <v-card
      :class="['sla-card rounded-xl border bg-surface overflow-hidden', { 'wh-dark-root': isDark }]"
      style="border-radius: 20px !important;"
      elevation="20"
    >
      <!-- Warehouse Module Gradient Hero Header -->
      <div
        class="px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
        style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="sla-hero-icon flex-shrink-0">
            <v-icon color="white" size="22">{{ modeMeta.icon }}</v-icon>
          </div>
          <div class="min-w-0">
            <div class="font-weight-bold text-subtitle-1 text-white text-truncate">
              {{ modeMeta.title }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.9;">
              {{ modeMeta.subtitle }}
            </div>
          </div>
        </div>

        <v-btn
          icon
          size="small"
          variant="text"
          color="white"
          rounded="pill"
          :disabled="submitting"
          @click="dialogOpen = false"
        >
          <v-icon size="18">mdi-close</v-icon>
        </v-btn>
      </div>

      <v-card-text class="pa-5 pa-sm-6">
        <!-- Mode Switcher (when not locked to an initial lot or user wants to switch) -->
        <div class="d-flex align-center justify-center mb-4">
          <SegmentedPillToggle
            v-model="activeMode"
            :items="modeToggleItems"
            color="#a21ee5"
            size="small"
          />
        </div>

        <!-- Server Validation / Concurrency Conflict Alert -->
        <v-alert
          v-if="apiError"
          :type="isConflictError ? 'warning' : 'error'"
          variant="tonal"
          density="comfortable"
          rounded="xl"
          closable
          class="mb-4 text-caption font-weight-medium"
          @click:close="apiError = ''"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <span>{{ apiError }}</span>
            <v-btn
              v-if="isConflictError"
              size="x-small"
              color="warning"
              variant="flat"
              rounded="pill"
              @click="reloadSelectableLots"
            >
              {{ tLabel('lot_reload_latest', 'Reload Latest Stock') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- ================= MODE 1: LOT ENTRY ================= -->
        <v-form v-if="activeMode === 'entry'" @submit.prevent="submitAction">
          <v-row dense>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="entryForm.warehouse_id"
                :items="warehouses"
                item-title="name"
                item-value="id"
                :label="tLabel('warehouse', 'Warehouse') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-warehouse"
                hide-details
                clearable
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="entryForm.stockable_type"
                :items="articleTypeOptions"
                item-title="title"
                item-value="value"
                :label="tLabel('article_type', 'Article Type') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-shape-outline"
                hide-details
                @update:modelValue="entryForm.stockable_id = null"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="entryForm.stockable_id"
                :items="articleOptionsFor(entryForm.stockable_type)"
                item-title="title"
                item-value="value"
                :label="tLabel('type_article', 'Article / Fish Type') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-fish"
                hide-details
                clearable
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="entryForm.entry_bon"
                :label="tLabel('lot_entry_bon', 'Entry Bon Number') + ' *'"
                :placeholder="tLabel('lot_entry_bon_placeholder', 'e.g. 26-00451')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-barcode"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model.number="entryForm.weight"
                type="number"
                min="0"
                step="0.01"
                :label="entryForm.stockable_type === 'PackageType' ? tLabel('weight', 'Weight') + ' (Kg)' : tLabel('weight', 'Weight') + ' (Kg) *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-weight-kilogram"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model.number="entryForm.package_count"
                type="number"
                min="0"
                step="1"
                :label="entryForm.stockable_type === 'PackageType' ? tLabel('nbr_boxes', 'Units / Boxes') + ' *' : tLabel('nbr_boxes', 'Boxes')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-package-variant-closed"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="entryForm.package_type_id"
                :items="packageTypeOptions"
                item-title="title"
                item-value="value"
                :label="tLabel('package_type', 'Package Type')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-archive-outline"
                hide-details
                clearable
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model.number="entryForm.unit_price"
                type="number"
                min="0"
                step="0.01"
                :label="tLabel('unit_price', 'Unit Price') + ` (${currency})`"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-cash"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-menu v-model="entryDateMenu" :close-on-content-click="false" location="bottom">
                <template #activator="{ props: menuProps }">
                  <v-text-field
                    v-bind="menuProps"
                    :model-value="formatDate(entryForm.movement_date)"
                    :label="tLabel('lot_entry_date', 'Entry Date') + ' *'"
                    readonly
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#a21ee5"
                    prepend-inner-icon="mdi-calendar"
                    hide-details
                  />
                </template>
                <v-card class="pa-2 rounded-xl border bg-surface" elevation="10">
                  <DatePicker
                    v-model="entryDateModel"
                    :is-dark="isDark"
                    :locale="langShort"
                    mode="date"
                    color="purple"
                    borderless
                  />
                </v-card>
              </v-menu>
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="entryForm.reference_code"
                :label="tLabel('reference', 'Reference')"
                :placeholder="tLabel('lot_reference_placeholder', 'Reception / voucher ref...')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-file-document-outline"
                hide-details
              />
            </v-col>
          </v-row>
        </v-form>

        <!-- ================= MODE 2: LOT EXIT (FISH-TYPE FIRST -> ENTRY BON) ================= -->
        <v-form v-else-if="activeMode === 'exit'" @submit.prevent="submitAction">
          <v-row dense>
            <!-- Step 1: Fish Type / Article FIRST -->
            <v-col cols="12" sm="4">
              <v-select
                v-model="exitForm.stockable_type"
                :items="articleTypeOptions"
                item-title="title"
                item-value="value"
                :label="tLabel('article_type', 'Article Type') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-shape-outline"
                hide-details
                @update:modelValue="onExitTypeChanged"
              />
            </v-col>

            <v-col cols="12" sm="8">
              <v-autocomplete
                v-model="exitForm.stockable_id"
                :items="articleOptionsFor(exitForm.stockable_type)"
                item-title="title"
                item-value="value"
                :label="tLabel('lot_step1_fish_type', '1. Select Fish Type / Article') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-fish"
                hide-details
                clearable
                @update:modelValue="onExitArticleChanged"
              />
            </v-col>

            <!-- Optional Warehouse Filter -->
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="exitForm.warehouse_filter_id"
                :items="warehouses"
                item-title="name"
                item-value="id"
                :label="tLabel('lot_optional_warehouse_filter', 'Filter by Warehouse (Optional)')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-warehouse"
                hide-details
                clearable
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="exitForm.movement_type"
                :items="exitMovementTypeOptions"
                item-title="title"
                item-value="value"
                :label="tLabel('lot_exit_type', 'Exit Type') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-swap-vertical"
                hide-details
              />
            </v-col>

            <!-- Step 2: Entry Bon Selector (NEVER auto-FIFO) -->
            <v-col cols="12" class="mt-1">
              <LotBonSelector
                ref="exitBonSelector"
                v-model="exitForm.warehouse_balance_id"
                :stockable-type="exitForm.stockable_type"
                :stockable-id="exitForm.stockable_id"
                :warehouse-id="exitForm.warehouse_filter_id"
                :requested-qty="exitRequestedQty"
                :refresh-trigger="selectorRefreshTick"
                color="#a21ee5"
                :label="tLabel('lot_step2_entry_bon', '2. Select Entry Bon (Lot)') + ' *'"
                @lot-selected="onExitLotSelected"
              />
            </v-col>

            <!-- Step 3: Quantity, Date, Reference -->
            <v-col cols="12" sm="6" class="mt-1">
              <v-text-field
                v-model.number="exitForm.weight"
                type="number"
                min="0"
                step="0.01"
                :label="tLabel('lot_exit_weight', 'Exit Weight (Kg)') + (exitForm.stockable_type !== 'PackageType' ? ' *' : '')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-weight-kilogram"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6" class="mt-1">
              <v-text-field
                v-model.number="exitForm.package_count"
                type="number"
                min="0"
                step="1"
                :label="tLabel('nbr_boxes', 'Boxes / Units') + (exitForm.stockable_type === 'PackageType' ? ' *' : '')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-package-variant-closed"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-menu v-model="exitDateMenu" :close-on-content-click="false" location="bottom">
                <template #activator="{ props: menuProps }">
                  <v-text-field
                    v-bind="menuProps"
                    :model-value="formatDate(exitForm.movement_date)"
                    :label="tLabel('date', 'Movement Date') + ' *'"
                    readonly
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#a21ee5"
                    prepend-inner-icon="mdi-calendar"
                    hide-details
                  />
                </template>
                <v-card class="pa-2 rounded-xl border bg-surface" elevation="10">
                  <DatePicker
                    v-model="exitDateModel"
                    :is-dark="isDark"
                    :locale="langShort"
                    mode="date"
                    color="purple"
                    borderless
                  />
                </v-card>
              </v-menu>
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="exitForm.reference_code"
                :label="tLabel('lot_exit_reference', 'Exit Reference (Sale Bon / Batch)') + ' *'"
                :placeholder="tLabel('lot_exit_reference_placeholder', 'e.g. BL-26-102 or PROD-18')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-file-document-edit-outline"
                hide-details
              />
            </v-col>
          </v-row>
        </v-form>

        <!-- ================= MODE 3: LOT ADJUSTMENT ================= -->
        <v-form v-else @submit.prevent="submitAction">
          <v-row dense>
            <v-col cols="12" sm="4">
              <v-select
                v-model="adjForm.stockable_type"
                :items="articleTypeOptions"
                item-title="title"
                item-value="value"
                :label="tLabel('article_type', 'Article Type') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-shape-outline"
                hide-details
                @update:modelValue="onAdjTypeChanged"
              />
            </v-col>

            <v-col cols="12" sm="8">
              <v-autocomplete
                v-model="adjForm.stockable_id"
                :items="articleOptionsFor(adjForm.stockable_type)"
                item-title="title"
                item-value="value"
                :label="tLabel('type_article', 'Article / Fish Type') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-fish"
                hide-details
                clearable
                @update:modelValue="onAdjArticleChanged"
              />
            </v-col>

            <v-col cols="12">
              <LotBonSelector
                ref="adjBonSelector"
                v-model="adjForm.warehouse_balance_id"
                :stockable-type="adjForm.stockable_type"
                :stockable-id="adjForm.stockable_id"
                :requested-qty="adjForm.direction === 'decrease' ? adjForm.quantity : 0"
                :refresh-trigger="selectorRefreshTick"
                color="#a21ee5"
                :label="tLabel('lot_select_entry_bon', 'Select Entry Bon (Lot)') + ' *'"
                @lot-selected="onAdjLotSelected"
              />
            </v-col>

            <v-col cols="12" sm="6" class="mt-1">
              <v-select
                v-model="adjForm.direction"
                :items="adjustmentDirectionOptions"
                item-title="title"
                item-value="value"
                :label="tLabel('lot_adjustment_direction', 'Adjustment Direction') + ' *'"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-plus-minus-variant"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="6" class="mt-1">
              <v-text-field
                v-model.number="adjForm.quantity"
                type="number"
                min="0"
                step="0.01"
                :label="tLabel('quantity', 'Quantity') + ` (${adjUnitLabel}) *`"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-scale-balance"
                hide-details
              />
            </v-col>

            <v-col cols="12" sm="5">
              <v-menu v-model="adjDateMenu" :close-on-content-click="false" location="bottom">
                <template #activator="{ props: menuProps }">
                  <v-text-field
                    v-bind="menuProps"
                    :model-value="formatDate(adjForm.movement_date)"
                    :label="tLabel('date', 'Date') + ' *'"
                    readonly
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#a21ee5"
                    prepend-inner-icon="mdi-calendar"
                    hide-details
                  />
                </template>
                <v-card class="pa-2 rounded-xl border bg-surface" elevation="10">
                  <DatePicker
                    v-model="adjDateModel"
                    :is-dark="isDark"
                    :locale="langShort"
                    mode="date"
                    color="purple"
                    borderless
                  />
                </v-card>
              </v-menu>
            </v-col>

            <v-col cols="12" sm="7">
              <v-text-field
                v-model="adjForm.reason"
                :label="tLabel('lot_adjustment_reason', 'Adjustment Reason') + ' *'"
                :placeholder="tLabel('lot_adjustment_reason_placeholder', 'e.g. Scale correction, physical count audit...')"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                prepend-inner-icon="mdi-comment-text-outline"
                hide-details
              />
            </v-col>
          </v-row>
        </v-form>
      </v-card-text>

      <v-divider />
      <v-card-actions class="px-5 py-3 d-flex align-center justify-end ga-2">
        <v-btn
          variant="tonal"
          color="red-lighten-1"
          rounded="pill"
          class="font-weight-bold text-none px-4"
          :disabled="submitting"
          @click="dialogOpen = false"
        >
          {{ tLabel('cancel', 'Cancel') }}
        </v-btn>

        <v-btn
          color="#a21ee5"
          variant="flat"
          rounded="pill"
          class="font-weight-bold text-white text-none px-5"
          :loading="submitting"
          :disabled="!canSubmit"
          prepend-icon="mdi-check"
          @click="submitAction"
        >
          {{ modeMeta.submitLabel }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import moment from 'moment';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import mitt from '@/plugins/mitt';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import LotBonSelector from '@/components/warehouses/shared/LotBonSelector.vue';
import { useWarehouseFormatters } from '@/components/warehouses/composables/useWarehouseFormatters';

defineOptions({ name: 'StockLotActionDialog' });

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  initialMode: {
    type: String,
    default: 'entry', // 'entry' | 'exit' | 'adjustment'
  },
  initialLot: {
    type: Object,
    default: null,
  },
  warehouses: {
    type: Array,
    default: () => [],
  },
  scope: {
    type: String,
    default: 'company',
  },
});

const emit = defineEmits(['update:modelValue', 'completed']);

const auth = useAuth();
const main = useMain();
const { isDark, currency, tLabel, formatNumber, formatDate, locale } = useWarehouseFormatters();

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
});

const activeMode = ref('entry');
const submitting = ref(false);
const apiError = ref('');
const isConflictError = ref(false);
const selectorRefreshTick = ref(0);

const entryDateMenu = ref(false);
const exitDateMenu = ref(false);
const adjDateMenu = ref(false);

const exitSelectedLot = ref(null);
const adjSelectedLot = ref(null);

const exitBonSelector = ref(null);
const adjBonSelector = ref(null);

const todayYmd = () => moment().format('YYYY-MM-DD');

const entryForm = reactive({
  warehouse_id: null,
  stockable_type: 'FishType',
  stockable_id: null,
  entry_bon: '',
  movement_date: todayYmd(),
  weight: null,
  package_count: null,
  package_type_id: null,
  unit_price: null,
  reference_code: '',
});

const exitForm = reactive({
  stockable_type: 'FishType',
  stockable_id: null,
  warehouse_filter_id: null,
  warehouse_balance_id: null,
  movement_type: 'sale_exit',
  weight: null,
  package_count: null,
  movement_date: todayYmd(),
  reference_code: '',
});

const adjForm = reactive({
  stockable_type: 'FishType',
  stockable_id: null,
  warehouse_balance_id: null,
  direction: 'increase',
  quantity: null,
  movement_date: todayYmd(),
  reason: '',
});

const lang = computed(() => main.lang?.code || locale.value || 'en');
const langShort = computed(() => main.lang?.short || main.lang?.code || 'en');

function toDateObj(ymd) {
  if (!ymd) return new Date();
  const [y, m, d] = String(ymd).slice(0, 10).split('-').map(Number);
  return Number.isFinite(y) && Number.isFinite(m) && Number.isFinite(d) ? new Date(y, m - 1, d) : new Date();
}

const entryDateModel = computed({
  get: () => toDateObj(entryForm.movement_date),
  set: (val) => {
    entryForm.movement_date = val ? moment(val).format('YYYY-MM-DD') : todayYmd();
    entryDateMenu.value = false;
  },
});

const exitDateModel = computed({
  get: () => toDateObj(exitForm.movement_date),
  set: (val) => {
    exitForm.movement_date = val ? moment(val).format('YYYY-MM-DD') : todayYmd();
    exitDateMenu.value = false;
  },
});

const adjDateModel = computed({
  get: () => toDateObj(adjForm.movement_date),
  set: (val) => {
    adjForm.movement_date = val ? moment(val).format('YYYY-MM-DD') : todayYmd();
    adjDateMenu.value = false;
  },
});

const modeToggleItems = computed(() => [
  { value: 'entry', label: tLabel('lot_action_entry', 'Lot Entry'), icon: 'mdi-plus-box-outline' },
  { value: 'exit', label: tLabel('lot_action_exit', 'Lot Exit'), icon: 'mdi-arrow-up-bold-box-outline' },
  { value: 'adjustment', label: tLabel('lot_action_adjustment', 'Adjustment'), icon: 'mdi-tune-variant' },
]);

const modeMeta = computed(() => {
  if (activeMode.value === 'exit') {
    return {
      icon: 'mdi-arrow-up-bold-box-outline',
      title: tLabel('lot_record_exit_title', 'Record Lot Exit'),
      subtitle: tLabel('lot_record_exit_subtitle', 'Pick fish type first, choose the entry bon, and confirm within remaining stock'),
      submitLabel: tLabel('lot_confirm_exit', 'Confirm Exit'),
    };
  }
  if (activeMode.value === 'adjustment') {
    return {
      icon: 'mdi-tune-variant',
      title: tLabel('lot_record_adjustment_title', 'Record Stock Adjustment'),
      subtitle: tLabel('lot_record_adjustment_subtitle', 'Append an audited adjustment movement to a lot without overwriting history'),
      submitLabel: tLabel('lot_confirm_adjustment', 'Confirm Adjustment'),
    };
  }
  return {
    icon: 'mdi-plus-box-outline',
    title: tLabel('lot_record_entry_title', 'Create New Stock Lot Entry'),
    subtitle: tLabel('lot_record_entry_subtitle', 'Register stock under a unique entry bon number in the movement ledger'),
    submitLabel: tLabel('lot_confirm_entry', 'Create Lot Entry'),
  };
});

const articleTypeOptions = computed(() => {
  if (props.scope === 'packaging') {
    return [{ title: tLabel('packages', 'Packaging'), value: 'PackageType' }];
  }
  return [
    { title: tLabel('fish', 'Fish'), value: 'FishType' },
    { title: tLabel('guano', 'Guano'), value: 'GuanoType' },
    { title: tLabel('packages', 'Packaging'), value: 'PackageType' },
  ];
});

const exitMovementTypeOptions = computed(() => [
  { title: tLabel('lot_mv_sale_exit', 'Sale Exit'), value: 'sale_exit' },
  { title: tLabel('lot_mv_production_consumption', 'Production Consumption'), value: 'production_consumption' },
]);

const adjustmentDirectionOptions = computed(() => [
  { title: tLabel('lot_adj_increase', '+ Increase Stock'), value: 'increase' },
  { title: tLabel('lot_adj_decrease', '- Decrease Stock'), value: 'decrease' },
]);

function articleOptionsFor(type) {
  const l = lang.value;
  if (type === 'GuanoType') {
    return (auth.guano_type?.list || []).map((g) => ({
      title: g[`name_${l}`] || g.name_en || g.name_fr || g.name || `#${g.id}`,
      value: g.id,
    }));
  }
  if (type === 'PackageType') {
    return (auth.package_type?.list || []).map((p) => ({
      title: p[`name_${l}`] || p.name_en || p.name_fr || p.name || `#${p.id}`,
      value: p.id,
    }));
  }
  return (auth.fish_type?.list || []).map((f) => ({
    title: f[`name_${l}`] || f.name_en || f.name_fr || f.name || `#${f.id}`,
    value: f.id,
  }));
}

const packageTypeOptions = computed(() =>
  (auth.package_type?.list || []).map((p) => ({
    title: p[`name_${lang.value}`] || p.name_en || p.name_fr || `#${p.id}`,
    value: p.id,
  }))
);

const exitRequestedQty = computed(() =>
  exitForm.stockable_type === 'PackageType'
    ? Number(exitForm.package_count || exitForm.weight || 0)
    : Number(exitForm.weight || 0)
);

const adjUnitLabel = computed(() =>
  adjForm.stockable_type === 'PackageType' ? tLabel('units', 'units') : 'Kg'
);

const isExitOverStock = computed(() => {
  if (!exitSelectedLot.value || exitRequestedQty.value <= 0) return false;
  return exitRequestedQty.value > Number(exitSelectedLot.value.effectiveRemaining || 0) + 0.001;
});

const isAdjOverStock = computed(() => {
  if (adjForm.direction !== 'decrease' || !adjSelectedLot.value) return false;
  const qty = Number(adjForm.quantity || 0);
  return qty > 0 && qty > Number(adjSelectedLot.value.effectiveRemaining || 0) + 0.001;
});

const canSubmit = computed(() => {
  if (submitting.value) return false;
  if (activeMode.value === 'entry') {
    const qtyOk = entryForm.stockable_type === 'PackageType'
      ? Number(entryForm.package_count || 0) > 0
      : Number(entryForm.weight || 0) > 0;
    return Boolean(
      entryForm.warehouse_id &&
      entryForm.stockable_type &&
      entryForm.stockable_id &&
      String(entryForm.entry_bon || '').trim().length > 0 &&
      entryForm.movement_date &&
      qtyOk
    );
  }
  if (activeMode.value === 'exit') {
    return Boolean(
      exitForm.stockable_id &&
      exitForm.warehouse_balance_id &&
      exitRequestedQty.value > 0 &&
      !isExitOverStock.value &&
      exitForm.movement_date &&
      String(exitForm.reference_code || '').trim().length > 0
    );
  }
  return Boolean(
    adjForm.warehouse_balance_id &&
    Number(adjForm.quantity || 0) > 0 &&
    !isAdjOverStock.value &&
    adjForm.movement_date &&
    String(adjForm.reason || '').trim().length > 0
  );
});

function onExitTypeChanged() {
  exitForm.stockable_id = null;
  exitForm.warehouse_balance_id = null;
  exitSelectedLot.value = null;
}

function onExitArticleChanged() {
  exitForm.warehouse_balance_id = null;
  exitSelectedLot.value = null;
}

function onExitLotSelected(lot) {
  exitSelectedLot.value = lot || null;
}

function onAdjTypeChanged() {
  adjForm.stockable_id = null;
  adjForm.warehouse_balance_id = null;
  adjSelectedLot.value = null;
}

function onAdjArticleChanged() {
  adjForm.warehouse_balance_id = null;
  adjSelectedLot.value = null;
}

function onAdjLotSelected(lot) {
  adjSelectedLot.value = lot || null;
}

function reloadSelectableLots() {
  apiError.value = '';
  isConflictError.value = false;
  selectorRefreshTick.value += 1;
}

function resetFormsFromProps() {
  apiError.value = '';
  isConflictError.value = false;
  activeMode.value = ['entry', 'exit', 'adjustment'].includes(props.initialMode) ? props.initialMode : 'entry';
  const defaultType = props.scope === 'packaging' ? 'PackageType' : 'FishType';
  const lot = props.initialLot;

  // Reset Entry
  Object.assign(entryForm, {
    warehouse_id: props.warehouses?.length === 1 ? props.warehouses[0].id : null,
    stockable_type: defaultType,
    stockable_id: null,
    entry_bon: '',
    movement_date: todayYmd(),
    weight: null,
    package_count: null,
    package_type_id: null,
    unit_price: null,
    reference_code: '',
  });

  // Reset Exit (pre-fill if initialLot provided)
  Object.assign(exitForm, {
    stockable_type: lot?.stockable_type || defaultType,
    stockable_id: lot?.stockable_id ? Number(lot.stockable_id) : null,
    warehouse_filter_id: lot?.warehouse_id ? Number(lot.warehouse_id) : null,
    warehouse_balance_id: lot?.id ? Number(lot.id) : null,
    movement_type: 'sale_exit',
    weight: null,
    package_count: null,
    movement_date: todayYmd(),
    reference_code: '',
  });
  exitSelectedLot.value = null;

  // Reset Adjustment (pre-fill if initialLot provided)
  Object.assign(adjForm, {
    stockable_type: lot?.stockable_type || defaultType,
    stockable_id: lot?.stockable_id ? Number(lot.stockable_id) : null,
    warehouse_balance_id: lot?.id ? Number(lot.id) : null,
    direction: 'increase',
    quantity: null,
    movement_date: todayYmd(),
    reason: '',
  });
  adjSelectedLot.value = null;

  selectorRefreshTick.value += 1;
}

async function submitAction() {
  if (!canSubmit.value) return;
  submitting.value = true;
  apiError.value = '';
  isConflictError.value = false;

  try {
    if (activeMode.value === 'entry') {
      const payload = {
        warehouse_id: Number(entryForm.warehouse_id),
        stockable_type: entryForm.stockable_type,
        stockable_id: Number(entryForm.stockable_id),
        entry_bon: String(entryForm.entry_bon).trim(),
        movement_date: entryForm.movement_date,
        weight: Number(entryForm.weight || 0),
        package_count: entryForm.package_count != null ? Number(entryForm.package_count) : 0,
        package_type_id: entryForm.package_type_id ? Number(entryForm.package_type_id) : null,
        unit_price: entryForm.unit_price != null ? Number(entryForm.unit_price) : 0,
        reference_code: String(entryForm.reference_code || '').trim() || null,
      };
      const res = await axios.post('/api/stock-lots/entry', payload);
      const lot = res.data?.lot || {};
      const mv = res.data?.movement || {};
      const isEntryPkg = entryForm.stockable_type === 'PackageType';
      const unit = isEntryPkg ? tLabel('units', 'units') : 'Kg';
      const qtyNum = isEntryPkg ? payload.package_count : payload.weight;
      const entryRemaining = isEntryPkg
        ? (mv.balance_after_packages ?? lot.remaining_qty ?? qtyNum)
        : (mv.balance_after_weight ?? lot.remaining_qty ?? lot.remaining_weight ?? qtyNum);

      mitt.emit('model-changed', {
        model: 'StockLotMovement',
        action: 'created',
        record_id: Number(mv.id || lot.id || 0),
        record_data: mv,
        _local: true,
      });

      emit('completed', {
        mode: 'entry',
        lot,
        movement: mv,
        summary: {
          operation: tLabel('lot_mv_entry', 'Entry'),
          bon: lot.entry_bon || payload.entry_bon,
          article: lot.article_name || articleOptionsFor(entryForm.stockable_type).find((a) => a.value === payload.stockable_id)?.title || '',
          qty: `+${formatNumber(qtyNum)} ${unit}`,
          remaining: `${formatNumber(entryRemaining)} ${unit}`,
          date: payload.movement_date,
          reference: payload.reference_code || '',
        },
      });
      dialogOpen.value = false;
      return;
    }

    if (activeMode.value === 'exit') {
      const payload = {
        warehouse_balance_id: Number(exitForm.warehouse_balance_id),
        stockable_type: exitForm.stockable_type,
        stockable_id: Number(exitForm.stockable_id),
        weight: Number(exitForm.weight || 0),
        package_count: exitForm.package_count != null ? Number(exitForm.package_count) : 0,
        movement_type: exitForm.movement_type,
        movement_date: exitForm.movement_date,
        reference_code: String(exitForm.reference_code).trim(),
      };
      if (exitSelectedLot.value?.lock_version != null) {
        payload.expected_lock_version = Number(exitSelectedLot.value.lock_version);
      }

      const res = await axios.post('/api/stock-lots/exit', payload);
      const lot = res.data?.lot || {};
      const mv = res.data?.movement || {};
      const isExitPkg = exitForm.stockable_type === 'PackageType';
      const unit = isExitPkg ? tLabel('units', 'units') : 'Kg';
      const exitRemaining = isExitPkg
        ? (mv.balance_after_packages ?? lot.remaining_qty ?? 0)
        : (mv.balance_after_weight ?? lot.remaining_qty ?? lot.remaining_weight ?? 0);

      mitt.emit('model-changed', {
        model: 'StockLotMovement',
        action: 'created',
        record_id: Number(mv.id || lot.id || 0),
        record_data: mv,
        _local: true,
      });

      emit('completed', {
        mode: 'exit',
        lot,
        movement: mv,
        summary: {
          operation: exitForm.movement_type === 'production_consumption'
            ? tLabel('lot_mv_production_consumption', 'Production Consumption')
            : tLabel('lot_mv_sale_exit', 'Sale Exit'),
          bon: lot.entry_bon || exitSelectedLot.value?.bonDisplay || `#${payload.warehouse_balance_id}`,
          article: lot.article_name || articleOptionsFor(exitForm.stockable_type).find((a) => a.value === payload.stockable_id)?.title || '',
          qty: `-${formatNumber(exitRequestedQty.value)} ${unit}`,
          remaining: `${formatNumber(exitRemaining)} ${unit}`,
          date: payload.movement_date,
          reference: payload.reference_code,
        },
      });
      dialogOpen.value = false;
      return;
    }

    // Adjustment
    const sign = adjForm.direction === 'decrease' ? -1 : 1;
    const isPkg = adjForm.stockable_type === 'PackageType';
    const qty = Number(adjForm.quantity || 0);
    const payload = {
      warehouse_balance_id: Number(adjForm.warehouse_balance_id),
      signed_weight: isPkg ? 0 : sign * qty,
      signed_packages: isPkg ? sign * qty : 0,
      movement_date: adjForm.movement_date,
      reason: String(adjForm.reason).trim(),
    };
    if (adjSelectedLot.value?.lock_version != null) {
      payload.expected_lock_version = Number(adjSelectedLot.value.lock_version);
    }

    const res = await axios.post('/api/stock-lots/adjustment', payload);
    const lot = res.data?.lot || {};
    const mv = res.data?.movement || {};

    mitt.emit('model-changed', {
      model: 'StockLotMovement',
      action: 'created',
      record_id: Number(mv.id || lot.id || 0),
      record_data: mv,
      _local: true,
    });

    const adjRemaining = isPkg
      ? (mv.balance_after_packages ?? lot.remaining_qty ?? 0)
      : (mv.balance_after_weight ?? lot.remaining_qty ?? lot.remaining_weight ?? 0);

    emit('completed', {
      mode: 'adjustment',
      lot,
      movement: mv,
      summary: {
        operation: tLabel('lot_mv_adjustment', 'Adjustment'),
        bon: lot.entry_bon || adjSelectedLot.value?.bonDisplay || `#${payload.warehouse_balance_id}`,
        article: lot.article_name || articleOptionsFor(adjForm.stockable_type).find((a) => a.value === adjForm.stockable_id)?.title || '',
        qty: `${sign > 0 ? '+' : '-'}${formatNumber(qty)} ${adjUnitLabel.value}`,
        remaining: `${formatNumber(adjRemaining)} ${adjUnitLabel.value}`,
        date: payload.movement_date,
        reference: payload.reason,
      },
    });
    dialogOpen.value = false;
  } catch (err) {
    const status = err.response?.status;
    isConflictError.value = status === 409;
    const errors = err.response?.data?.errors;
    const firstFieldError = errors && typeof errors === 'object'
      ? Object.values(errors).flat()[0]
      : null;
    apiError.value = firstFieldError || err.response?.data?.message || tLabel('operation_failed', 'Operation failed');
  } finally {
    submitting.value = false;
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      resetFormsFromProps();
    }
  }
);
</script>

<style scoped>
.sla-hero-icon {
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
</style>
