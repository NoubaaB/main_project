<template>
  <v-dialog
    v-model="dialogOpen"
    max-width="960"
    width="96vw"
    scrollable
  >
    <v-card class="rounded-2xl border bg-surface overflow-hidden" elevation="16">
      <!-- Header -->
      <div
        class="pa-4 pa-md-5 d-flex align-center justify-space-between flex-wrap ga-3"
        style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%); color: #ffffff;"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div
            class="d-flex align-center justify-center flex-shrink-0 rounded-xl"
            style="width: 44px; height: 44px; background: rgba(255, 255, 255, 0.18); backdrop-filter: blur(6px);"
          >
            <v-icon size="24" color="white">mdi-timeline-text-outline</v-icon>
          </div>
          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="text-subtitle-1 text-sm-h6 font-weight-bold text-white">
                {{ $t('lot_pedigree') }}
              </span>
              <v-chip
                size="small"
                color="white"
                variant="flat"
                class="font-weight-black font-mono"
                style="color: #a21ee5 !important;"
              >
                #{{ activeLotLabel }}
              </v-chip>
            </div>
            <div class="text-white text-caption mt-1" style="opacity: 0.9;">
              {{ $t('lot_lifecycle') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            size="small"
            variant="flat"
            color="white"
            rounded="lg"
            class="font-weight-bold"
            style="color: #a21ee5 !important;"
            prepend-icon="mdi-fullscreen"
            @click="openInFullTraceability"
          >
            {{ $t('open_in_tab') }}
          </v-btn>
          <v-btn
            icon
            variant="tonal"
            color="white"
            size="small"
            @click="closeDialog"
          >
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
      </div>

      <v-card-text class="pa-4 pa-md-5">
        <!-- Zero-CLS Structural Skeleton Loader -->
        <div v-if="loading">
          <!-- KPI Header Strip Skeleton -->
          <v-row dense class="mb-4">
            <v-col v-for="k in 4" :key="'lt-kpi-skel-' + k" cols="6" sm="3">
              <div class="pa-3 rounded-xl border h-100">
                <v-skeleton-loader type="text" width="58%" height="11" class="app-skel-cell mb-2" />
                <v-skeleton-loader
                  v-if="k === 1"
                  type="chip"
                  width="88"
                  height="24"
                  class="app-skel-cell wh-lt-skel-chip"
                />
                <template v-else>
                  <v-skeleton-loader type="text" width="76%" height="18" class="app-skel-cell mb-1" />
                  <v-skeleton-loader v-if="k === 2 || k === 4" type="text" width="52%" height="11" class="app-skel-cell" />
                </template>
              </div>
            </v-col>
          </v-row>

          <v-divider class="my-3" color="#a21ee5" style="opacity: 0.16;" />

          <!-- Timeline Header Skeleton -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
              <v-skeleton-loader type="text" width="168" height="15" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="chip" width="84" height="20" class="app-skel-cell wh-lt-skel-chip" />
          </div>

          <!-- Chronological Stepper Timeline Skeleton -->
          <div class="d-flex flex-column ga-3 mb-5">
            <div v-for="sk in 3" :key="'lt-tl-skel-' + sk" class="d-flex align-start ga-3">
              <div class="d-flex flex-column align-center flex-shrink-0" style="width: 36px;">
                <v-skeleton-loader
                  type="avatar"
                  width="32"
                  height="32"
                  class="app-skel-cell wh-lt-skel-avatar flex-shrink-0"
                />
                <div
                  v-if="sk < 3"
                  style="width: 2px; flex-grow: 1; min-height: 24px; background: rgba(162, 30, 229, 0.22); margin-top: 4px;"
                />
              </div>
              <div class="pa-3 rounded-xl border flex-grow-1 min-w-0 bg-surface">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="d-flex align-center ga-2 flex-wrap">
                    <v-skeleton-loader type="text" width="140" height="14" class="app-skel-cell" />
                    <v-skeleton-loader type="chip" width="66" height="20" class="app-skel-cell wh-lt-skel-chip" />
                    <v-skeleton-loader type="chip" width="60" height="20" class="app-skel-cell wh-lt-skel-chip" />
                  </div>
                  <v-skeleton-loader type="text" width="76" height="12" class="app-skel-cell" />
                </div>
                <div class="d-flex align-center justify-space-between ga-3 pt-1">
                  <v-skeleton-loader type="text" width="62%" height="12" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="72" height="12" class="app-skel-cell ml-auto" />
                </div>
              </div>
            </div>
          </div>

          <!-- Articles Breakdown Header & 7-Column Table Skeleton -->
          <div class="d-flex align-center ga-2 mb-2">
            <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
            <v-skeleton-loader type="text" width="156" height="15" class="app-skel-cell" />
          </div>
          <div class="rounded-xl border overflow-hidden">
            <v-table density="compact" class="wh-lt-articles-table">
              <tbody>
                <tr v-for="r in 3" :key="'lt-tbl-skel-' + r" class="app-skeleton-table-row">
                  <td>
                    <v-skeleton-loader type="text" width="130" height="13" class="app-skel-cell" />
                  </td>
                  <td class="text-center">
                    <v-skeleton-loader type="text" width="84" height="12" class="app-skel-cell mx-auto" />
                  </td>
                  <td class="text-right">
                    <v-skeleton-loader type="text" width="70" height="12" class="app-skel-cell ml-auto" />
                  </td>
                  <td class="text-right">
                    <v-skeleton-loader type="text" width="74" height="12" class="app-skel-cell ml-auto" />
                  </td>
                  <td class="text-center">
                    <v-skeleton-loader type="text" width="44" height="12" class="app-skel-cell mx-auto" />
                  </td>
                  <td class="text-right">
                    <v-skeleton-loader type="text" width="64" height="12" class="app-skel-cell ml-auto" />
                  </td>
                  <td class="text-right">
                    <v-skeleton-loader type="text" width="82" height="12" class="app-skel-cell ml-auto" />
                  </td>
                </tr>
              </tbody>
            </v-table>
          </div>
        </div>

        <!-- Error State -->
        <v-alert
          v-else-if="loadError"
          type="error"
          variant="tonal"
          rounded="xl"
          class="my-2"
        >
          {{ loadError }}
        </v-alert>

        <!-- Loaded Content -->
        <div v-else-if="traceabilityData">
          <!-- KPI Header Strip -->
          <v-row dense class="mb-4">
            <v-col cols="6" sm="3">
              <div class="pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  {{ $t('status') }}
                </div>
                <v-chip
                  size="small"
                  :color="lotStatusColor(resolvedStatus)"
                  variant="elevated"
                  class="font-weight-bold text-white mt-2 text-uppercase px-3"
                >
                  {{ lotStatusLabel(resolvedStatus) }}
                </v-chip>
              </div>
            </v-col>

            <v-col cols="6" sm="3">
              <div class="pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  {{ $t('age_days') }}
                </div>
                <div
                  class="font-weight-bold text-subtitle-2 mt-2 font-mono"
                  :style="{ color: ageColor(summaryData.age_days) }"
                >
                  {{ Math.round(summaryData.age_days || 0) }} {{ $t('days') }}
                  <span v-if="summaryData.first_date" class="text-caption text-medium-emphasis d-block font-weight-regular">
                    {{ main.formateDate(summaryData.first_date) }}
                  </span>
                </div>
              </div>
            </v-col>

            <v-col cols="6" sm="3">
              <div class="pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  {{ $t('initial_weight_label') }}
                </div>
                <div class="font-weight-bold text-subtitle-2 mt-2 font-mono" style="color: #00897B;">
                  {{ main.formatDisplayNumber(summaryData.initial_weight) }} Kg
                </div>
              </div>
            </v-col>

            <v-col cols="6" sm="3">
              <div class="pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  {{ $t('remaining_weight_label') }}
                </div>
                <div class="font-weight-bold text-subtitle-2 mt-2 font-mono" style="color: #a21ee5;">
                  {{ main.formatDisplayNumber(summaryData.remaining_weight) }} Kg
                  <span class="text-caption text-medium-emphasis d-block font-weight-regular">
                    ({{ main.formatDisplayNumber(remainingBoxesTotal) }} {{ $t('boxes') }})
                  </span>
                </div>
              </div>
            </v-col>
          </v-row>

          <v-divider class="my-3" color="#a21ee5" style="opacity: 0.16;" />

          <!-- Chronological Stepper Timeline -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2 text-subtitle-2 font-weight-bold" style="color: #a21ee5;">
              <v-icon size="18" color="#a21ee5">mdi-history</v-icon>
              <span>{{ $t('chronological_events') }} ({{ timelineEvents.length }})</span>
            </div>
            <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold">
              {{ $t('all_events') }} ({{ timelineEvents.length }})
            </v-chip>
          </div>

          <div v-if="timelineEvents.length" class="d-flex flex-column ga-3 mb-5">
            <div
              v-for="(ev, eidx) in timelineEvents"
              :key="ev.event_id || eidx"
              class="d-flex align-start ga-3 position-relative"
            >
              <div class="d-flex flex-column align-center flex-shrink-0" style="width: 36px;">
                <v-avatar size="32" :color="ev.color || '#a21ee5'" class="text-white elevation-1 flex-shrink-0">
                  <v-icon size="16">{{ ev.icon || 'mdi-circle-medium' }}</v-icon>
                </v-avatar>
                <div
                  v-if="eidx < timelineEvents.length - 1"
                  style="width: 2px; flex-grow: 1; min-height: 24px; background: rgba(162, 30, 229, 0.22); margin-top: 4px;"
                />
              </div>

              <div
                class="pa-3 rounded-xl border flex-grow-1 min-w-0 bg-surface"
                :style="{ borderLeft: '3px solid ' + (ev.color || '#a21ee5') + ' !important' }"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-1">
                  <div class="d-flex align-center ga-2 flex-wrap">
                    <span class="font-weight-bold text-body-2">{{ formatEventTitle(ev) }}</span>
                    <v-chip size="x-small" :color="ev.color || '#a21ee5'" variant="tonal" class="font-weight-bold">
                      {{ directionLabel(ev) }}
                    </v-chip>
                    <v-chip
                      v-if="ev.clean_type"
                      size="x-small"
                      variant="tonal"
                      :color="typeColor(ev.clean_type)"
                      class="font-weight-bold"
                    >
                      <v-icon size="11" class="mr-1">{{ typeIcon(ev.clean_type) }}</v-icon>
                      {{ articleTypeLabel(ev.clean_type) }}
                    </v-chip>
                  </div>
                  <span class="text-caption text-medium-emphasis font-weight-medium font-mono">
                    {{ ev.date ? main.formateDate(ev.date) : '-' }}
                  </span>
                </div>

                <div class="d-flex align-center ga-3 text-caption text-medium-emphasis flex-wrap pt-1">
                  <span v-if="ev.article"><b>{{ $t('article_type_name') }}:</b> {{ ev.article }}</span>
                  <span v-if="ev.warehouse"><b>{{ $t('warehouse') }}:</b> {{ ev.warehouse }}</span>
                  <span v-if="ev.partner"><b>{{ $t('partner') }}:</b> {{ formatPartnerLabel(ev.partner) }}</span>
                  <span v-if="ev.boxes"><b>{{ $t('packages_short') }}:</b> {{ main.formatDisplayNumber(ev.boxes) }}</span>
                  <b
                    class="ml-auto font-weight-bold font-mono"
                    :style="{ color: ev.is_inflow ? '#00897B' : '#DC2626' }"
                  >
                    {{ ev.is_inflow ? '+' : '-' }}{{ main.formatDisplayNumber(ev.weight) }} Kg
                  </b>
                </div>
              </div>
            </div>
          </div>

          <div v-else class="text-center pa-6 border rounded-xl text-medium-emphasis mb-4 text-caption">
            {{ $t('no_events_found') }}
          </div>

          <!-- Articles Breakdown -->
          <div class="d-flex align-center ga-2 text-subtitle-2 font-weight-bold mb-2" style="color: #a21ee5;">
            <v-icon size="18" color="#a21ee5">mdi-cube-outline</v-icon>
            <span>{{ $t('contained_articles') }} ({{ articlesList.length }})</span>
          </div>

          <div class="rounded-xl border overflow-x-auto">
            <v-table density="compact" class="wh-lt-articles-table">
              <thead>
                <tr>
                  <th class="text-left">{{ $t('article_type_name') }}</th>
                  <th class="text-center">{{ $t('warehouse') }}</th>
                  <th class="text-right">{{ $t('initial_weight_label') }} (Kg)</th>
                  <th class="text-right">{{ $t('remaining_weight_label') }} (Kg)</th>
                  <th class="text-center">{{ $t('package_count') }}</th>
                  <th class="text-right">{{ $t('wap') }}</th>
                  <th class="text-right">{{ $t('total_price') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="art in articlesList" :key="art.id">
                  <td class="text-left font-weight-bold">
                    <div class="d-flex align-center ga-2 py-1">
                      <v-icon size="16" :color="typeColor(art.clean_type)">{{ typeIcon(art.clean_type) }}</v-icon>
                      <span>{{ art.article_name }}</span>
                    </div>
                  </td>
                  <td class="text-center text-caption">{{ art.warehouse_name }}</td>
                  <td class="text-right text-caption font-mono">{{ main.formatDisplayNumber(art.initial_weight) }} Kg</td>
                  <td class="text-right font-weight-bold font-mono" style="color: #00897B;">
                    {{ main.formatDisplayNumber(art.remaining_weight) }} Kg
                  </td>
                  <td class="text-center text-caption font-weight-bold font-mono" style="color: #6D4C41;">
                    {{ main.formatDisplayNumber(art.remaining_boxes) }}
                  </td>
                  <td class="text-right text-caption font-weight-bold font-mono" style="color: #a21ee5;">
                    {{ art.wap > 0 ? main.formatDisplayNumber(art.wap) : '-' }}
                  </td>
                  <td class="text-right font-weight-bold font-mono" style="color: #E65100;">
                    {{ main.formatDisplayNumber(art.total_price) }} {{ main.currency }}
                  </td>
                </tr>
              </tbody>
            </v-table>
          </div>
        </div>

        <!-- Empty Fallback -->
        <div v-else class="text-center pa-8 text-medium-emphasis text-caption">
          {{ $t('empty_traceability_message') }}
        </div>
      </v-card-text>

      <v-divider />

      <v-card-actions class="pa-4 d-flex align-center justify-space-between flex-wrap ga-2">
        <v-btn
          variant="tonal"
          color="#a21ee5"
          prepend-icon="mdi-printer"
          rounded="lg"
          class="font-weight-bold"
          @click="emitPrint"
        >
          {{ $t('print') }}
        </v-btn>
        <v-btn
          variant="outlined"
          color="red-lighten-1"
          rounded="lg"
          @click="closeDialog"
        >
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import axios from 'axios';
import { useI18n } from 'vue-i18n';
import { useMain } from '@/stores/Main';
import { gqlGetLotTraceability } from '@/services/warehouseGraphql.js';

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  lot: {
    type: [Object, String, Number],
    default: null,
  },
});

const emit = defineEmits(['update:modelValue', 'open-in-tab', 'print']);

const { t } = useI18n();
const main = useMain();

const loading = ref(false);
const loadError = ref('');
const traceabilityData = ref(null);
let activeController = null;

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val),
});

const lotIdentifier = computed(() => {
  if (!props.lot) return '';
  if (typeof props.lot === 'object') {
    return String(props.lot.lot_number || props.lot.reception_tracking_number || props.lot.raw_lot || '');
  }
  return String(props.lot);
});

const activeLotLabel = computed(() => traceabilityData.value?.lot_number || lotIdentifier.value || '-');
const summaryData = computed(() => traceabilityData.value?.summary || {});
const timelineEvents = computed(() => traceabilityData.value?.timeline || []);
const articlesList = computed(() => traceabilityData.value?.articles || []);

const remainingBoxesTotal = computed(() => {
  if (summaryData.value?.remaining_boxes !== undefined && summaryData.value?.remaining_boxes !== null) {
    return summaryData.value.remaining_boxes;
  }
  return articlesList.value.reduce((acc, a) => acc + (Number(a.remaining_boxes) || 0), 0);
});

const resolvedStatus = computed(() => {
  if (traceabilityData.value?.status) return traceabilityData.value.status;
  const rem = Number(summaryData.value?.remaining_weight || 0);
  const init = Number(summaryData.value?.initial_weight || 0);
  if (rem <= 0) return 'depleted';
  if (init > 0 && rem < init - 0.01) return 'partially_out';
  return 'in_stock';
});

function isCancelErr(err) {
  return axios.isCancel(err) || err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError';
}

function abortPending() {
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
}

async function fetchTraceability() {
  const id = lotIdentifier.value.trim();
  if (!id) {
    traceabilityData.value = null;
    return;
  }

  abortPending();
  activeController = new AbortController();
  const { signal } = activeController;

  loading.value = true;
  loadError.value = '';
  traceabilityData.value = null;

  try {
    const data = await gqlGetLotTraceability(id, { signal });
    if (signal.aborted) return;
    if (data) {
      traceabilityData.value = data;
      return;
    }
    throw new Error('Empty lot traceability payload');
  } catch (err) {
    if (isCancelErr(err) || signal.aborted) return;
    try {
      const resp = await axios.get(`/api/warehouses/lot-traceability/${encodeURIComponent(id)}`, { signal });
      if (signal.aborted) return;
      traceabilityData.value = resp.data || null;
    } catch (restErr) {
      if (isCancelErr(restErr) || signal.aborted) return;
      loadError.value = restErr?.response?.data?.message || restErr?.message || t('empty_traceability_message');
    }
  } finally {
    if (!signal.aborted) {
      loading.value = false;
    }
  }
}

watch(
  () => [props.modelValue, lotIdentifier.value],
  ([open]) => {
    if (open) {
      fetchTraceability();
    } else {
      abortPending();
    }
  },
  { immediate: true }
);

onBeforeUnmount(() => {
  abortPending();
});

function closeDialog() {
  dialogOpen.value = false;
}

function openInFullTraceability() {
  const id = activeLotLabel.value && activeLotLabel.value !== '-' ? activeLotLabel.value : lotIdentifier.value;
  emit('open-in-tab', id);
  closeDialog();
}

function emitPrint() {
  emit('print', 'stock_par_lot');
}

function lotStatusColor(status) {
  if (status === 'in_stock') return '#00897B';
  if (status === 'partially_out') return '#D97706';
  return '#64748B';
}

function lotStatusLabel(status) {
  if (status === 'in_stock') return t('in_stock_label');
  if (status === 'partially_out') return t('partially_out');
  return t('depleted');
}

function ageColor(days) {
  const d = Number(days || 0);
  if (d < 7) return '#00897B';
  if (d <= 30) return '#1E88E5';
  if (d <= 90) return '#D97706';
  return '#DC2626';
}

function typeIcon(cleanType) {
  if (cleanType === 'PackageType') return 'mdi-package-variant-closed';
  if (cleanType === 'GuanoType') return 'mdi-sprout';
  return 'mdi-fish';
}

function typeColor(cleanType) {
  if (cleanType === 'PackageType') return '#6D4C41';
  if (cleanType === 'GuanoType') return '#388E3C';
  return '#00897B';
}

function articleTypeLabel(cleanType) {
  if (cleanType === 'FishType') return t('stockable_fishtype_short');
  if (cleanType === 'GuanoType') return t('stockable_guanotype_short');
  if (cleanType === 'PackageType') return t('stockable_packagetype_short');
  return cleanType || '';
}

function directionLabel(ev) {
  if (!ev) return '';
  if (ev.is_inflow) return t('direction_inflow');
  if (ev.type === 'transfer') return t('direction_transfer');
  return t('direction_outflow');
}

function formatPartnerLabel(partner) {
  if (!partner) return '-';
  if (partner === 'Inventaire') return t('partner_inventory');
  if (partner === 'Usine') return t('partner_factory');
  if (partner === 'Sortie') return t('partner_outflow');
  if (partner === 'Atelier de Traitement') return t('partner_processing_workshop');
  return partner;
}

function formatEventTitle(ev) {
  if (!ev) return '';
  const id = ev.source_id || '';
  const map = {
    inflow_charge: 'event_inflow_charge',
    inflow_production: 'event_inflow_production',
    inflow_transfer: 'event_inflow_transfer',
    inflow_inventory: 'event_inflow_inventory',
    inflow_default: 'event_inflow_default',
    outflow_shipping: 'event_outflow_shipping',
    outflow_production: 'event_outflow_production',
    outflow_transfer: 'event_outflow_transfer',
    outflow_reset: 'event_outflow_reset',
    outflow_default: 'event_outflow_default',
  };
  const key = map[ev.event_action];
  if (key) {
    return t(key).replace('{id}', id);
  }
  return ev.title || '';
}
</script>

<style scoped>
.wh-lt-articles-table th {
  font-size: 11px !important;
  font-weight: 800 !important;
  text-transform: uppercase;
  color: #a21ee5 !important;
  background: rgba(162, 30, 229, 0.05) !important;
  white-space: nowrap;
}

.wh-lt-skel-chip :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 100% !important;
  min-height: 0 !important;
  max-height: 100% !important;
  border-radius: 9999px !important;
  margin: 0 !important;
}

.wh-lt-skel-avatar :deep(.v-skeleton-loader__avatar) {
  width: 32px !important;
  min-width: 32px !important;
  max-width: 32px !important;
  height: 32px !important;
  min-height: 32px !important;
  max-height: 32px !important;
  border-radius: 50% !important;
  margin: 0 !important;
}
</style>
