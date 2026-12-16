<template>
  <v-dialog
    v-model="dialogOpen"
    max-width="540"
    width="95vw"
    persistent
  >
    <v-card
      :class="['rounded-xl border bg-surface overflow-hidden', { 'wh-dark-root': isDark }]"
      style="border-radius: 20px !important;"
      elevation="16"
    >
      <!-- Warehouse Module Gradient Header -->
      <div
        class="px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
        style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="wh-wap-hero-icon flex-shrink-0">
            <v-icon color="white" size="22">mdi-cash-sync</v-icon>
          </div>
          <div class="min-w-0">
            <div class="font-weight-bold text-subtitle-1 text-white text-truncate">
              {{ tLabel('wh_edit_wap', 'Edit Article WAP') }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.9;">
              {{ articleTitle }}
              <span v-if="article?.family_name"> &bull; {{ article.family_name }}</span>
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
        <div class="wh-wap-body-stack">
          <!-- Current Effective WAP Context Banner -->
          <v-alert
            density="compact"
            color="#a21ee5"
            variant="tonal"
            rounded="xl"
            class="text-caption mb-0"
          >
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <div class="d-flex align-center ga-2">
                <v-icon size="16" color="#a21ee5">mdi-information-outline</v-icon>
                <span>{{ tLabel('wh_wap_price', 'Current Effective WAP') }}:</span>
                <strong class="tabular-nums">{{ formatNumber(article?.effective_wap || 0) }} {{ currency }}/Kg</strong>
              </div>
              <v-chip
                size="x-small"
                color="#a21ee5"
                :variant="article?.is_wap_configured ? 'flat' : 'outlined'"
                :class="['font-weight-bold', { 'text-white': article?.is_wap_configured }]"
              >
                {{
                  article?.is_wap_configured
                    ? tLabel('wh_wap_configured', 'Configured WAP')
                    : tLabel('wh_wap_historical', 'Historical Avg')
                }}
              </v-chip>
            </div>
          </v-alert>

          <!-- Error Alert -->
          <v-alert
            v-if="apiError"
            type="error"
            variant="tonal"
            density="compact"
            rounded="xl"
            closable
            class="text-caption mb-0"
            @click:close="apiError = ''"
          >
            {{ apiError }}
          </v-alert>

          <v-form ref="formRef" v-model="formValid" @submit.prevent="submitWap">
            <!-- Scope Mode Selector: Global vs Specific Chamber -->
            <div class="mb-4">
              <div class="text-caption font-weight-bold mb-2 d-flex align-center ga-2" style="color: #a21ee5;">
                <v-icon size="15" color="#a21ee5">mdi-target</v-icon>
                <span>{{ tLabel('wap_scope', 'WAP Scope') }}</span>
              </div>
              <SegmentedPillToggle
                v-model="scopeMode"
                :items="scopeModeOptions"
                color="#a21ee5"
                size="small"
                block
              />
            </div>

            <v-row dense class="gr-3">
              <!-- Specific Warehouse Chamber (shown when scopeMode === 'chamber') -->
              <v-col v-if="scopeMode === 'chamber'" cols="12">
                <v-autocomplete
                  v-model="form.warehouse_id"
                  :items="warehouses"
                  item-title="name"
                  item-value="id"
                  :label="tLabel('warehouse', 'Warehouse Chamber') + ' *'"
                  :rules="warehouseRules"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#a21ee5"
                  hide-details="auto"
                  prepend-inner-icon="mdi-warehouse"
                  clearable
                />
              </v-col>

              <!-- WAP Numeric Input -->
              <v-col cols="12">
                <v-text-field
                  v-model.number="form.wap"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="tLabel('wh_wap_price', 'WAP Price') + ' *'"
                  :rules="wapRules"
                  :suffix="`${currency}/Kg`"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#a21ee5"
                  hide-details="auto"
                  prepend-inner-icon="mdi-currency-usd"
                />
              </v-col>

              <!-- Date Start -->
              <v-col cols="12" :sm="form.is_ongoing ? 12 : 6">
                <v-text-field
                  v-model="form.date_start"
                  type="date"
                  :label="tLabel('start_date', 'Start Date') + ' *'"
                  :rules="dateStartRules"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#a21ee5"
                  hide-details="auto"
                  prepend-inner-icon="mdi-calendar-start"
                />
              </v-col>

              <!-- Optional Date End (when not ongoing) -->
              <v-col v-if="!form.is_ongoing" cols="12" sm="6">
                <v-text-field
                  v-model="form.date_end"
                  type="date"
                  :min="form.date_start || undefined"
                  :label="tLabel('end_date', 'End Date')"
                  :rules="dateEndRules"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#a21ee5"
                  hide-details="auto"
                  prepend-inner-icon="mdi-calendar-end"
                />
              </v-col>

              <!-- Ongoing Toggle -->
              <v-col cols="12">
                <div class="wh-ongoing-box d-flex align-center justify-space-between px-4 py-2 rounded-pill border">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="16" color="#a21ee5">mdi-infinity</v-icon>
                    <span class="text-caption font-weight-bold">
                      {{ tLabel('ongoing_rule', 'Ongoing Rule (No End Date)') }}
                    </span>
                  </div>
                  <v-switch
                    v-model="form.is_ongoing"
                    color="#a21ee5"
                    inset
                    density="compact"
                    hide-details
                  />
                </div>
              </v-col>
            </v-row>
          </v-form>
        </div>
      </v-card-text>

      <v-divider />

      <v-card-actions class="px-5 px-sm-6 py-4 bg-surface d-flex justify-end ga-3 flex-wrap">
        <v-btn
          variant="tonal"
          color="red-lighten-1"
          rounded="pill"
          class="font-weight-bold text-none px-5"
          :disabled="submitting"
          @click="closeDialog"
        >
          {{ tLabel('cancel', 'Cancel') }}
        </v-btn>
        <v-btn
          variant="flat"
          color="#a21ee5"
          rounded="pill"
          class="font-weight-bold text-white text-none px-5"
          prepend-icon="mdi-check"
          :loading="submitting"
          @click="submitWap"
        >
          {{ tLabel('save', 'Save') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import axios from 'axios';
import moment from 'moment';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';

defineOptions({ name: 'WarehouseWapQuickDialog' });

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  article: {
    type: Object,
    default: null,
  },
  warehouses: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits(['update:modelValue', 'saved']);

const { tLabel, formatNumber, currency, isDark } = useWarehouseFormatters();

const formRef = ref(null);
const formValid = ref(true);
const submitting = ref(false);
const apiError = ref('');
const scopeMode = ref('global');

const form = reactive({
  warehouse_id: null,
  wap: 0,
  date_start: moment().format('YYYY-MM-DD'),
  date_end: '',
  is_ongoing: true,
});

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val),
});

const articleTitle = computed(() => {
  const a = props.article;
  if (!a) return '-';
  return a.name || a.article_name || `#${a.stockable_id || ''}`;
});

const scopeModeOptions = computed(() => [
  {
    value: 'global',
    label: tLabel('global_default_rule', 'Global (All Chambers)'),
    icon: 'mdi-earth',
  },
  {
    value: 'chamber',
    label: tLabel('chamber_override_rule', 'Specific Chamber'),
    icon: 'mdi-warehouse',
  },
]);

const warehouseRules = computed(() => [
  (v) => scopeMode.value !== 'chamber' || !!v || tLabel('field_required', 'Required'),
]);

const wapRules = computed(() => [
  (v) => (v !== null && v !== '' && Number(v) >= 0) || tLabel('enter_valid_value', 'Enter a valid non-negative price'),
]);

const dateStartRules = computed(() => [
  (v) => !!v || tLabel('field_required', 'Required'),
]);

const dateEndRules = computed(() => [
  (v) => {
    if (form.is_ongoing || !v) return true;
    return !form.date_start || v >= form.date_start || tLabel('end_date_after_start', 'End date must be on or after start date');
  },
]);

function hydrateForm() {
  const art = props.article || {};
  apiError.value = '';
  const today = moment().format('YYYY-MM-DD');

  const hasChamberId = Boolean(art.warehouse_id && art.wap_scope === 'chamber');
  scopeMode.value = hasChamberId ? 'chamber' : 'global';
  form.warehouse_id = hasChamberId ? Number(art.warehouse_id) : null;

  const baseWap = art.configured_wap ?? art.effective_wap ?? 0;
  form.wap = Number.isFinite(Number(baseWap)) ? Number(baseWap) : 0;
  form.date_start = art.wap_date_start || today;
  form.date_end = art.wap_date_end || '';
  form.is_ongoing = !art.wap_date_end;
}

watch(
  () => [props.modelValue, props.article],
  ([open]) => {
    if (open) {
      hydrateForm();
      if (formRef.value) {
        formRef.value.resetValidation();
      }
    }
  },
  { immediate: true, deep: true }
);

watch(scopeMode, (nextMode) => {
  if (nextMode === 'global') {
    form.warehouse_id = null;
  } else if (!form.warehouse_id && props.warehouses.length === 1) {
    form.warehouse_id = props.warehouses[0].id;
  }
});

function closeDialog() {
  if (submitting.value) return;
  dialogOpen.value = false;
}

async function submitWap() {
  const fishTypeId = props.article?.stockable_id || props.article?.fish_type_id || props.article?.id;
  if (!fishTypeId) {
    apiError.value = tLabel('error', 'Missing article identifier');
    return;
  }

  if (formRef.value) {
    const res = await formRef.value.validate();
    if (!res.valid) return;
  }

  submitting.value = true;
  apiError.value = '';

  try {
    const payload = {
      warehouse_id: scopeMode.value === 'chamber' ? form.warehouse_id : null,
      date_start: form.date_start,
      date_end: form.is_ongoing ? null : (form.date_end || null),
      is_ongoing: Boolean(form.is_ongoing),
      wap: Number(form.wap),
    };

    const res = await axios.post(`/api/fish-types/${fishTypeId}/waps`, payload);
    dialogOpen.value = false;
    emit('saved', {
      article: props.article,
      wap: res.data?.wap || payload,
      summary_snackbar: res.data?.summary_snackbar || null,
    });
  } catch (err) {
    apiError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to save WAP');
  } finally {
    submitting.value = false;
  }
}
</script>

<style scoped>
.wh-wap-hero-icon {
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
.wh-wap-body-stack {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.wh-ongoing-box {
  background: rgba(162, 30, 229, 0.04);
  border-color: rgba(162, 30, 229, 0.22) !important;
}
.wh-dark-root .wh-ongoing-box {
  background: rgba(162, 30, 229, 0.12);
  border-color: rgba(192, 132, 252, 0.28) !important;
}
.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
