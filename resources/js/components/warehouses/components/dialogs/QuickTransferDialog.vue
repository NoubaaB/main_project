<template>
  <div class="wh-quick-transfer-root">
    <v-dialog
      v-model="dialogOpen"
      max-width="560"
      width="95vw"
      persistent
    >
      <v-card
        class="wh-qd-card rounded-xl border bg-surface overflow-hidden"
        :class="{ 'wh-dark-root': Boolean(main.is_dark) }"
        style="border-radius: 20px !important;"
        elevation="20"
      >
        <!-- Header -->
        <div
          class="wh-qd-hero px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
        >
          <div class="d-flex align-center ga-3 min-w-0">
            <div
              class="wh-qd-hero-icon d-flex align-center justify-center flex-shrink-0"
            >
              <v-icon color="white" size="22">mdi-swap-horizontal</v-icon>
            </div>
            <div class="min-w-0">
              <div class="font-weight-bold text-subtitle-1 text-truncate">
                {{ $t('quick_transfer_title') }}
              </div>
              <div class="text-caption text-white text-truncate" style="opacity: 0.9;">
                {{ form.species_name || '-' }} • #{{ form.tracking_number || '-' }}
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
            @click="closeDialog"
          >
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>

        <v-card-text class="pa-5 pa-sm-6">
          <!-- Source Stock Context -->
          <v-alert
            density="compact"
            color="#a21ee5"
            variant="tonal"
            rounded="xl"
            class="mb-4 text-caption"
          >
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <div>
                <strong>{{ $t('source') }}:</strong>
                <span>{{ form.from_warehouse_name || '-' }}</span>
              </div>
              <div>
                <strong>{{ $t('available') }}:</strong>
                <span class="font-mono font-weight-bold">
                  {{ main.formatDisplayNumber(form.max_weight) }} {{ unitLabel }}
                </span>
                <span class="text-medium-emphasis ml-1">
                  ({{ main.formatDisplayNumber(form.max_boxes) }} {{ $t('boxes') }})
                </span>
              </div>
            </div>
          </v-alert>

          <!-- Server Validation / API Error Banner -->
          <v-alert
            v-if="apiError"
            type="error"
            variant="tonal"
            density="compact"
            rounded="xl"
            closable
            class="mb-4 text-caption"
            @click:close="apiError = ''"
          >
            {{ apiError }}
          </v-alert>

          <!-- Validated Form (AddCharge input style) -->
          <v-form ref="formRef" v-model="formValid" @submit.prevent="submitTransfer">
            <div class="d-flex flex-column ga-3">
              <v-autocomplete
                v-model="form.to_warehouse_id"
                :items="destinationWarehouses"
                item-title="name"
                item-value="id"
                :label="$t('destination_chamber')"
                :rules="destinationRules"
                density="compact"
                variant="outlined"
                rounded="pill"
                color="#a21ee5"
                hide-details="auto"
                prepend-inner-icon="mdi-snowflake"
                clearable
              >
                <template #item="{ props: itemProps, item }">
                  <v-list-item v-bind="itemProps" rounded="lg">
                    <template #append>
                      <v-chip
                        size="x-small"
                        :color="getOwnershipColor(item.raw)"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ getOwnershipShortLabel(item.raw) }}
                      </v-chip>
                    </template>
                  </v-list-item>
                </template>
              </v-autocomplete>

              <v-row dense>
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="form.date"
                    type="date"
                    :max="todayStr"
                    :label="$t('date')"
                    :rules="dateRules"
                    density="compact"
                    variant="outlined"
                    rounded="pill"
                    color="#a21ee5"
                    hide-details="auto"
                    prepend-inner-icon="mdi-calendar"
                  />
                </v-col>

                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model.number="form.nbr_box"
                    type="number"
                    min="0"
                    :max="form.max_boxes > 0 ? form.max_boxes : undefined"
                    :label="$t('boxes_to_transfer')"
                    :rules="boxesRules"
                    density="compact"
                    variant="outlined"
                    rounded="pill"
                    color="#a21ee5"
                    hide-details="auto"
                    prepend-inner-icon="mdi-package-variant-closed"
                  />
                </v-col>
              </v-row>

              <v-text-field
                v-model.number="form.weight"
                type="number"
                :step="isUnits ? '1' : '0.01'"
                min="0.01"
                :max="form.max_weight > 0 ? form.max_weight : undefined"
                :label="isUnits ? $t('quantity') : $t('weight_to_transfer')"
                :rules="weightRules"
                :suffix="unitLabel"
                density="compact"
                variant="outlined"
                rounded="pill"
                color="#a21ee5"
                hide-details="auto"
                prepend-inner-icon="mdi-scale"
              />
            </div>
          </v-form>
        </v-card-text>

        <v-divider />

        <v-card-actions class="px-5 px-sm-6 py-4 d-flex justify-end ga-3 bg-surface flex-wrap">
          <v-btn
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            class="font-weight-bold px-4"
            :disabled="submitting"
            @click="closeDialog"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            variant="flat"
            color="#a21ee5"
            rounded="pill"
            class="font-weight-bold text-white px-5"
            prepend-icon="mdi-check"
            :loading="submitting"
            @click="submitTransfer"
          >
            {{ $t('confirm_transfer') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Rule 5 Summary Snackbar with Countdown Progress Bar -->
    <v-snackbar
      v-model="snackbar.show"
      location="bottom right"
      :color="snackbar.color || '#a21ee5'"
      :timeout="-1"
      elevation="12"
      rounded="xl"
      max-width="440"
      class="wh-summary-snackbar"
    >
      <div class="d-flex align-center ga-3">
        <v-avatar size="34" color="white" variant="tonal" rounded="lg">
          <v-icon size="18" color="white">{{ snackbar.icon }}</v-icon>
        </v-avatar>
        <div class="flex-grow-1 min-w-0">
          <div class="font-weight-bold text-body-2 text-white">{{ snackbar.title }}</div>
          <div class="text-caption text-white mt-1" style="opacity: 0.92;">{{ snackbar.message }}</div>
        </div>
        <v-btn icon size="x-small" variant="text" color="white" @click="closeSnackbar">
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
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onBeforeUnmount } from 'vue';
import axios from 'axios';
import moment from 'moment';
import { useI18n } from 'vue-i18n';
import { useMain } from '@/stores/Main';
import { useWarehouse } from '@/stores/Warehouse';
import { filterWarehousesByScope, normalizeStockType } from '@/utils/warehouseSelectHelper';

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  context: {
    type: Object,
    default: null,
  },
  warehouses: {
    type: Array,
    default: null,
  },
});

const emit = defineEmits(['update:modelValue', 'transferred']);

const { t } = useI18n();
const main = useMain();
const warehouseStore = useWarehouse();

const formRef = ref(null);
const formValid = ref(true);
const submitting = ref(false);
const apiError = ref('');
const todayStr = moment().format('YYYY-MM-DD');

const form = reactive({
  from_warehouse_id: null,
  from_warehouse_name: '',
  to_warehouse_id: null,
  date: todayStr,
  tracking_number: '',
  species_name: '',
  unit: 'Kg',
  max_weight: 0,
  max_boxes: 0,
  weight: 0,
  nbr_box: 0,
  stockable_id: null,
  stockable_type: 'FishType',
  package_type_id: null,
});

const isUnits = computed(() => String(form.unit || '').toLowerCase() === 'units');
const unitLabel = computed(() => (isUnits.value ? t('wh_units_label') : 'Kg'));

const snackbar = reactive({
  show: false,
  title: '',
  message: '',
  color: '#a21ee5',
  icon: 'mdi-swap-horizontal',
});
const snackbarProgress = ref(100);
let snackbarTimer = null;

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val),
});

const availableWarehouses = computed(() => {
  if (Array.isArray(props.warehouses) && props.warehouses.length) {
    return filterWarehousesByScope(props.warehouses, 'merchandise');
  }
  return warehouseStore.merchandiseWarehouses || [];
});

const destinationWarehouses = computed(() => {
  const fromId = Number(form.from_warehouse_id || 0);
  return availableWarehouses.value.filter((w) => Number(w.id) !== fromId);
});

const destinationRules = computed(() => [
  (v) => !!v || t('select_destination_chamber'),
]);

const dateRules = computed(() => [
  (v) => !!v || t('field_required'),
]);

const boxesRules = computed(() => [
  (v) => v === null || v === '' || Number(v) >= 0 || t('must_be_positive'),
  (v) => {
    if (form.max_boxes <= 0) return true;
    return Number(v || 0) <= Number(form.max_boxes) || t('boxes_exceed_available');
  },
]);

const weightRules = computed(() => [
  (v) => Number(v) > 0 || t('enter_valid_weight'),
  (v) => {
    if (form.max_weight <= 0) return true;
    return Number(v) <= Number(form.max_weight) + 0.001 || t('weight_exceeds_available');
  },
]);

function getOwnershipColor(w) {
  const st = normalizeStockType(w?.stock_type);
  if (st === 'spare_parts') return '#2563EB';
  if (st !== 'third_party') return '#a21ee5';
  if (w?.supplier_id && !w?.client_id) return '#E65100';
  return '#00838F';
}

function getOwnershipShortLabel(w) {
  const st = normalizeStockType(w?.stock_type);
  if (st === 'spare_parts') {
    return t('stock_type_spare_parts_short');
  }
  if (st !== 'third_party') {
    return t('stock_type_company_short');
  }
  return w?.partner_name || w?.client_name || w?.client?.name || w?.supplier_name || w?.supplier?.name || t('client');
}

function hydrateFromContext() {
  const ctx = props.context || {};
  const lot = ctx.lot || ctx || {};
  const chamber = ctx.chamber || {};
  const spec = ctx.spec || {};
  const art = ctx.balance || ctx.article || {};

  form.from_warehouse_id =
    ctx.warehouse_id ?? chamber.id ?? art.warehouse_id ?? lot.chamber_id ?? lot.warehouse_id ?? null;
  form.from_warehouse_name =
    ctx.warehouse_name || chamber.name || art.warehouse_name || lot.chamber_name || lot.warehouse_name || lot.primary_warehouse || '';
  form.to_warehouse_id = null;
  form.date = moment().format('YYYY-MM-DD');
  form.tracking_number =
    ctx.lot_number || lot.reception_tracking_number || lot.lot_number || lot.raw_lot || '';
  form.species_name =
    ctx.article_name || ctx.name || spec.name || art.article_name || lot.species_name || lot.article_name || '';

  const remWeight = Number(
    ctx.remaining_weight ?? ctx.remaining_qty ?? art.remaining_weight ?? art.remaining_qty ?? lot.remaining_weight ?? lot.remaining_qty ?? lot.weight ?? 0
  );
  const remBoxes = Number(ctx.remaining_boxes ?? art.remaining_boxes ?? lot.package_count ?? lot.remaining_boxes ?? lot.boxes ?? 0);
  form.max_weight = Number.isFinite(remWeight) ? remWeight : 0;
  form.max_boxes = Number.isFinite(remBoxes) ? remBoxes : 0;
  form.weight = form.max_weight;
  form.nbr_box = form.max_boxes;

  form.stockable_id = ctx.stockable_id ?? spec.stockable_id ?? art.stockable_id ?? lot.stockable_id ?? null;
  form.stockable_type =
    ctx.stockable_type || spec.stockable_type || art.stockable_type || art.clean_type || lot.clean_type || lot.stockable_type || 'FishType';
  form.package_type_id = ctx.package_type_id ?? spec.package_type_id ?? art.package_type_id ?? lot.package_type_id ?? null;

  const rawUnit = ctx.unit || art.unit || lot.unit || (form.stockable_type === 'PackageType' ? 'units' : 'Kg');
  form.unit = String(rawUnit).toLowerCase() === 'units' ? 'Units' : 'Kg';
  apiError.value = '';
}

watch(
  () => [props.modelValue, props.context],
  async ([isOpen]) => {
    if (isOpen) {
      hydrateFromContext();
      if (!availableWarehouses.value.length) {
        warehouseStore.fetchWarehouses();
      }
      if (formRef.value) {
        formRef.value.resetValidation();
      }
    }
  },
  { immediate: true, deep: true }
);

function showSummarySnackbar({ title, message, color = '#a21ee5', icon = 'mdi-check-circle' }) {
  if (snackbarTimer) clearInterval(snackbarTimer);
  snackbar.title = title;
  snackbar.message = message;
  snackbar.color = color;
  snackbar.icon = icon;
  snackbar.show = true;
  snackbarProgress.value = 100;

  const step = 100 / 80;
  snackbarTimer = setInterval(() => {
    snackbarProgress.value -= step;
    if (snackbarProgress.value <= 0) {
      closeSnackbar();
    }
  }, 100);
}

function closeSnackbar() {
  if (snackbarTimer) {
    clearInterval(snackbarTimer);
    snackbarTimer = null;
  }
  snackbar.show = false;
}

function closeDialog() {
  if (submitting.value) return;
  dialogOpen.value = false;
}

async function submitTransfer() {
  if (formRef.value) {
    const result = await formRef.value.validate();
    if (!result.valid) return;
  }

  apiError.value = '';
  submitting.value = true;

  try {
    const payload = {
      date: form.date || moment().format('YYYY-MM-DD'),
      description: `${t('transfer_quick_desc')}: ${form.tracking_number} (${form.species_name})`,
      details: [
        {
          stockable_type: form.stockable_type,
          stockable_id: form.stockable_id,
          weight: Number(form.weight),
          nbr_box: Number(form.nbr_box || 0),
          source_warehouse_id: form.from_warehouse_id,
          source_tracking_number: form.tracking_number,
          destination_warehouse_id: form.to_warehouse_id,
          package_type_id: form.package_type_id,
        },
      ],
    };

    const res = await axios.post('/api/warehouse-transfers', payload);
    const destWh = availableWarehouses.value.find((w) => Number(w.id) === Number(form.to_warehouse_id));

    dialogOpen.value = false;

    showSummarySnackbar({
      title: t('transfer_success_msg'),
      message: `${form.species_name || '#' + form.tracking_number} • ${main.formatDisplayNumber(form.weight)} ${unitLabel.value} (${main.formatDisplayNumber(form.nbr_box)} ${t('boxes')}) ➔ ${destWh ? destWh.name : '#' + form.to_warehouse_id}`,
      color: '#a21ee5',
      icon: 'mdi-swap-horizontal',
    });

    emit('transferred', {
      payload,
      response: res.data,
      from_warehouse_id: form.from_warehouse_id,
      to_warehouse_id: form.to_warehouse_id,
      tracking_number: form.tracking_number,
      species_name: form.species_name,
      weight: Number(form.weight),
      nbr_box: Number(form.nbr_box || 0),
    });
  } catch (err) {
    const msg = err?.response?.data?.message || err?.message || t('error');
    apiError.value = msg;
    showSummarySnackbar({
      title: t('error'),
      message: msg,
      color: 'error',
      icon: 'mdi-alert-circle',
    });
  } finally {
    submitting.value = false;
  }
}

onBeforeUnmount(() => {
  if (snackbarTimer) {
    clearInterval(snackbarTimer);
    snackbarTimer = null;
  }
});
</script>

<style scoped>
.wh-qd-hero {
  background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);
}

.wh-qd-hero-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
}

.wh-qd-card.wh-dark-root {
  border-color: rgba(162, 30, 229, 0.24) !important;
}
</style>
