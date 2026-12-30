<template>
  <div class="cr-panel">
    <!-- Hero / Header Strip -->
    <v-card class="rounded-xl mb-4 cr-header-card" elevation="2">
      <div class="cr-hero pa-4 pa-sm-5 text-white d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-3 min-w-0">
          <v-avatar size="42" color="rgba(255,255,255,0.18)" rounded="lg" class="flex-shrink-0">
            <v-icon size="24" color="white">mdi-bell-ring-outline</v-icon>
          </v-avatar>
          <div class="min-w-0">
            <div class="d-flex align-center flex-wrap ga-2">
              <h2 class="text-h6 font-weight-bold mb-0">{{ $t('my_reminders') }}</h2>
              <v-chip size="x-small" color="rgba(255,255,255,0.22)" variant="flat" class="text-white font-weight-bold">
                {{ counts.active }} {{ $t('charge_reminder_status_active') }}
              </v-chip>
              <v-chip v-if="counts.triggered > 0" size="x-small" color="warning" variant="flat" class="font-weight-bold">
                {{ counts.triggered }} {{ $t('charge_reminder_status_triggered') }}
              </v-chip>
            </div>
            <p class="text-caption mb-0 mt-1" style="opacity: 0.9;">
              {{ $t('charge_reminders_subtitle') }}
            </p>
          </div>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            variant="tonal"
            color="white"
            size="small"
            rounded="pill"
            prepend-icon="mdi-refresh"
            :loading="loading"
            class="text-none font-weight-bold"
            @click="fetchReminders()"
          >
            {{ $t('refresh') }}
          </v-btn>
        </div>
      </div>

      <!-- Filter & Search Bar (AddCharge input field styling) -->
      <div class="pa-3 pa-sm-4 cr-filter-bar">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <!-- Status Filter Pills -->
          <div class="d-flex align-center flex-wrap ga-2" role="tablist" :aria-label="$t('status')">
            <v-btn
              v-for="tab in statusOptions"
              :key="tab.value"
              size="small"
              rounded="pill"
              :variant="statusFilter === tab.value ? 'flat' : 'tonal'"
              :color="statusFilter === tab.value ? tab.activeColor : undefined"
              :class="[
                'text-none font-weight-bold',
                statusFilter === tab.value ? 'text-white' : 'cr-pill-inactive',
              ]"
              :prepend-icon="tab.icon"
              @click="setStatusFilter(tab.value)"
            >
              <span>{{ $t(tab.labelKey) }}</span>
              <v-chip
                size="x-small"
                :color="statusFilter === tab.value ? 'white' : tab.badgeColor"
                :variant="statusFilter === tab.value ? 'flat' : 'tonal'"
                :class="statusFilter === tab.value ? 'ms-2 font-weight-bold' : 'ms-2 font-weight-bold'"
                :style="statusFilter === tab.value ? { color: '#0D47A1' } : {}"
              >
                {{ tab.count }}
              </v-chip>
            </v-btn>
          </div>

          <!-- Metric + Search Inputs (AddCharge style) -->
          <div class="d-flex align-center flex-wrap ga-2 cr-controls-right">
            <div style="min-width: 175px;">
              <v-select
                v-model="metricFilter"
                :items="metricFilterItems"
                item-title="label"
                item-value="value"
                :label="$t('charge_reminder_metric_label')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                prepend-inner-icon="mdi-tune-variant"
                hide-details
                class="text-charge"
              />
            </div>

            <div style="min-width: 240px; flex: 1 1 240px;">
              <v-text-field
                v-model="search"
                :placeholder="$t('charge_reminders_search_placeholder')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                prepend-inner-icon="mdi-magnify"
                clearable
                hide-details
                class="text-charge"
              />
            </div>

            <v-btn
              v-if="hasActiveFilters"
              color="warning"
              variant="tonal"
              size="small"
              rounded="pill"
              prepend-icon="mdi-filter-off-outline"
              class="text-none font-weight-bold"
              @click="resetFilters"
            >
              {{ $t('clear_filters') }}
            </v-btn>
          </div>
        </div>
      </div>
    </v-card>

    <!-- Permission / Network Error -->
    <v-alert
      v-if="errorMessage"
      type="error"
      variant="tonal"
      rounded="xl"
      class="mb-4"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ errorMessage }}</span>
        <v-btn
          v-if="!forbidden"
          size="small"
          color="error"
          variant="flat"
          rounded="pill"
          class="text-none font-weight-bold"
          @click="fetchReminders()"
        >
          {{ $t('refresh') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Skeleton Loader (Mirrors exact .cr-card layout, Theme-Adaptive) -->
    <v-row v-else-if="loading && !reminders.length" dense>
      <v-col v-for="n in 3" :key="'cr-skel-' + n" cols="12" md="6" lg="4">
        <v-card class="rounded-xl pa-4 cr-card d-flex flex-column justify-space-between h-100" elevation="1">
          <div>
            <!-- Top Badges Row: 2 x-small pill bones -->
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="skel-bone skel-pill" style="width: 76px; height: 20px;"></div>
              <div class="skel-bone skel-pill" style="width: 88px; height: 20px;"></div>
            </div>

            <!-- Scope Link / Date Line -->
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-circle" style="width: 16px; height: 16px;"></div>
                <div class="skel-bone" style="width: 132px; height: 14px;"></div>
              </div>
              <div class="skel-bone" style="width: 76px; height: 12px;"></div>
            </div>

            <!-- Threshold & Current Value Box (.cr-metrics-box rounded-lg pa-3 mb-3) -->
            <div class="cr-metrics-box rounded-lg pa-3 mb-3">
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <div class="d-flex flex-column ga-1">
                  <div class="skel-bone" style="width: 58px; height: 11px;"></div>
                  <div class="skel-bone" style="width: 108px; height: 14px;"></div>
                </div>
                <div class="d-flex flex-column align-end ga-1">
                  <div class="skel-bone" style="width: 64px; height: 11px;"></div>
                  <div class="skel-bone" style="width: 96px; height: 16px;"></div>
                </div>
              </div>

              <v-divider class="my-2" />

              <div class="d-flex align-center justify-space-between ga-2">
                <div class="skel-bone" style="width: 86px; height: 12px;"></div>
                <div class="skel-bone" style="width: 82px; height: 14px;"></div>
              </div>

              <div class="mt-2">
                <div class="skel-bone skel-pill d-block" style="width: 100%; height: 6px;"></div>
              </div>
            </div>
          </div>

          <!-- Footer Row -->
          <div>
            <v-divider class="mb-2" />
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <div class="skel-bone" style="width: 108px; height: 12px;"></div>
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-pill" style="width: 74px; height: 28px;"></div>
                <div class="skel-bone skel-pill" style="width: 84px; height: 28px;"></div>
              </div>
            </div>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Empty State -->
    <v-card
      v-else-if="!filteredReminders.length"
      class="rounded-xl pa-8 text-center cr-card"
      elevation="1"
    >
      <v-avatar size="64" color="#42A5F5" variant="tonal" class="mb-3">
        <v-icon size="32" color="#42A5F5">mdi-bell-sleep-outline</v-icon>
      </v-avatar>
      <h3 class="text-subtitle-1 font-weight-bold mb-1">
        {{ hasActiveFilters ? $t('no_results') : $t('charge_reminders_empty_title') }}
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-4 mx-auto" style="max-width: 520px;">
        {{ hasActiveFilters ? $t('charge_reminders_empty_filtered_desc') : $t('charge_reminders_empty_desc') }}
      </p>
      <v-btn
        v-if="hasActiveFilters"
        color="warning"
        variant="tonal"
        rounded="pill"
        prepend-icon="mdi-filter-off-outline"
        class="text-none font-weight-bold"
        @click="resetFilters"
      >
        {{ $t('clear_filters') }}
      </v-btn>
    </v-card>

    <!-- Reminders Grid -->
    <v-row v-else dense>
      <v-col
        v-for="r in filteredReminders"
        :key="r.id"
        cols="12"
        md="6"
        lg="4"
      >
        <v-card
          class="rounded-xl pa-4 cr-card d-flex flex-column justify-space-between h-100"
          :class="`cr-card--${r.status || 'active'}`"
          elevation="1"
        >
          <div>
            <!-- Top Badges Row -->
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <v-chip
                size="x-small"
                :color="statusChipMeta(r.status).color"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="13">{{ statusChipMeta(r.status).icon }}</v-icon>
                {{ $t(statusChipMeta(r.status).labelKey) }}
              </v-chip>

              <v-chip
                size="x-small"
                :color="metricMeta(r.metric).color"
                variant="outlined"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ metricMeta(r.metric).icon }}</v-icon>
                {{ $t(metricMeta(r.metric).shortKey) }}
              </v-chip>
            </div>

            <!-- Scope Link / Label -->
            <div class="d-flex align-center flex-wrap ga-2 mb-3">
              <router-link
                v-if="r.scope === 'specific' && r.charge_id"
                :to="{ name: 'view_charge', params: { id: r.charge_id } }"
                class="cr-scope-link d-inline-flex align-center ga-1 text-decoration-none font-weight-bold text-body-2"
              >
                <v-icon size="16" color="#42A5F5">mdi-truck-delivery-outline</v-icon>
                <span>{{ $t('charge') }} #{{ r.charge_id }}</span>
                <span v-if="formatTracking(r.charge?.reception_tracking_number)" class="text-caption text-medium-emphasis">
                  · {{ formatTracking(r.charge.reception_tracking_number) }}
                </span>
                <v-icon size="13" color="#42A5F5">mdi-open-in-new</v-icon>
              </router-link>

              <div v-else class="d-inline-flex align-center ga-1 font-weight-bold text-body-2 text-charge">
                <v-icon size="16" color="#42A5F5">mdi-earth</v-icon>
                <span>{{ $t('charge_reminder_scope_global') }}</span>
              </div>

              <span v-if="r.charge?.date" class="text-caption text-medium-emphasis ms-auto">
                <v-icon size="12" class="mr-1">mdi-calendar</v-icon>{{ main.formateDate(r.charge.date) }}
              </span>
            </div>

            <!-- Threshold & Current Value Box -->
            <div class="cr-metrics-box rounded-lg pa-3 mb-3">
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <div>
                  <div class="text-caption text-medium-emphasis">{{ $t('charge_reminder_metric_label') }}</div>
                  <div class="text-body-2 font-weight-bold">{{ $t(metricMeta(r.metric).labelKey) }}</div>
                </div>
                <div class="text-end">
                  <div class="text-caption text-medium-emphasis">{{ $t('charge_reminder_threshold') }}</div>
                  <div class="text-body-1 font-weight-bold text-charge cr-mono" dir="ltr">
                    {{ r.operator || '>=' }} {{ formatMetricValue(r.threshold_value, r.unit, r.metric) }}
                  </div>
                </div>
              </div>

              <v-divider class="my-2" />

              <div class="d-flex align-center justify-space-between ga-2">
                <span class="text-caption text-medium-emphasis">{{ $t('charge_reminder_current_value') }}</span>
                <span
                  class="text-body-2 font-weight-bold cr-mono"
                  :class="resolveCurrentValue(r) !== null ? (r.status === 'triggered' ? 'text-warning' : 'text-charge') : 'text-medium-emphasis'"
                  dir="ltr"
                >
                  {{ formatMetricValue(resolveCurrentValue(r), r.unit, r.metric) }}
                </span>
              </div>

              <div v-if="computeProgress(r) !== null" class="mt-2">
                <v-progress-linear
                  :model-value="computeProgress(r)"
                  :color="r.status === 'triggered' ? 'warning' : '#42A5F5'"
                  height="6"
                  rounded
                />
              </div>
            </div>

            <!-- Triggered Details -->
            <div v-if="r.status === 'triggered'" class="cr-triggered-box rounded-lg pa-2.5 mb-3 text-caption">
              <div class="d-flex align-center justify-space-between flex-wrap ga-1 mb-1">
                <span class="font-weight-bold d-inline-flex align-center ga-1">
                  <v-icon size="14" color="warning">mdi-bell-check-outline</v-icon>
                  {{ $t('charge_reminder_triggered_value') }}:
                </span>
                <strong class="cr-mono" dir="ltr">
                  {{ formatMetricValue(r.triggered_value, r.unit, r.metric) }}
                </strong>
              </div>
              <div v-if="r.triggered_at" class="text-medium-emphasis">
                <v-icon size="12" class="mr-1">mdi-clock-check-outline</v-icon>
                {{ $t('charge_reminder_triggered_at') }}: {{ formatDateTime(r.triggered_at) }}
              </div>
              <div v-if="r.triggered_charge_id" class="mt-1">
                <router-link
                  :to="{ name: 'view_charge', params: { id: r.triggered_charge_id } }"
                  class="cr-scope-link text-decoration-none font-weight-bold d-inline-flex align-center ga-1"
                >
                  <v-icon size="13" color="#42A5F5">mdi-link-variant</v-icon>
                  <span>
                    {{ $t('charge') }} #{{ r.triggered_charge_id }}
                    <template v-if="formatTracking(r.triggered_charge?.reception_tracking_number)">
                      ({{ formatTracking(r.triggered_charge.reception_tracking_number) }})
                    </template>
                  </span>
                </router-link>
              </div>
            </div>

            <!-- Suppressed Notice -->
            <v-alert
              v-if="r.suppressed_reason"
              type="warning"
              variant="tonal"
              density="compact"
              rounded="lg"
              class="mb-3 text-caption"
            >
              <strong>{{ $t('charge_reminder_suppressed_reason') }}:</strong>
              {{ r.suppressed_reason }}
            </v-alert>

            <!-- Natural Prompt -->
            <div v-if="r.natural_prompt" class="text-caption text-medium-emphasis mb-2 cr-prompt-line">
              <v-icon size="13" color="#42A5F5" class="mr-1">mdi-robot-outline</v-icon>
              <span>"{{ r.natural_prompt }}"</span>
            </div>
          </div>

          <!-- Footer Row -->
          <div>
            <v-divider class="mb-2" />
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <span class="text-caption text-medium-emphasis">
                <v-icon size="12" class="mr-1">mdi-clock-outline</v-icon>
                {{ formatDateTime(r.created_at) }}
              </span>

              <div class="d-flex align-center ga-2">
                <v-btn
                  v-if="resolveViewChargeId(r)"
                  :to="{ name: 'view_charge', params: { id: resolveViewChargeId(r) } }"
                  size="small"
                  color="#42A5F5"
                  variant="tonal"
                  rounded="pill"
                  prepend-icon="mdi-eye-outline"
                  class="text-none font-weight-bold"
                >
                  {{ $t('view') }}
                </v-btn>

                <v-btn
                  v-if="r.status === 'active'"
                  size="small"
                  color="red-lighten-1"
                  variant="tonal"
                  rounded="pill"
                  prepend-icon="mdi-bell-cancel-outline"
                  :loading="cancellingId === r.id"
                  class="text-none font-weight-bold"
                  @click="cancelReminder(r)"
                >
                  {{ $t('cancel') }}
                </v-btn>
              </div>
            </div>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="360"
      max-width="420"
      @update:model-value="onSnackbarModelUpdate"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#42A5F5" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-2">
        <v-icon :color="summarySnackbar.isError ? 'error' : '#42A5F5'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : summarySnackbar.icon }}
        </v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <div v-if="summarySnackbar.subtitle" class="text-caption text-medium-emphasis mb-2">
        {{ summarySnackbar.subtitle }}
      </div>
      <v-divider class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.scopeLabel">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-truck-delivery-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('scope') }}:</span>
          <strong>{{ summarySnackbar.scopeLabel }}</strong>
        </div>
        <div v-if="summarySnackbar.metricLabel">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-tune-variant</v-icon>
          <span class="text-medium-emphasis">{{ $t('charge_reminder_metric_label') }}:</span>
          <strong>{{ summarySnackbar.metricLabel }}</strong>
        </div>
        <div v-if="summarySnackbar.thresholdLabel">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-gauge</v-icon>
          <span class="text-medium-emphasis">{{ $t('charge_reminder_threshold') }}:</span>
          <strong class="text-charge">{{ summarySnackbar.thresholdLabel }}</strong>
        </div>
        <div v-if="summarySnackbar.statusLabel">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-tag-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('status') }}:</span>
          <strong>{{ summarySnackbar.statusLabel }}</strong>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import axios from 'axios';
import mitt from '@/plugins/mitt.js';
import { useMain } from '@/stores/Main';

const props = defineProps({
  chargeId: {
    type: [Number, String, null],
    default: null,
  },
});

const { t } = useI18n();
const main = useMain();

const reminders = ref([]);
const counts = ref({ active: 0, triggered: 0, cancelled: 0 });
const loading = ref(false);
const cancellingId = ref(null);
const forbidden = ref(false);
const errorMessage = ref('');

const statusFilter = ref('all');
const metricFilter = ref('all');
const search = ref('');

let snackbarTimer = null;
const snackbarProgress = ref(100);
const summarySnackbar = ref({
  show: false,
  isError: false,
  icon: 'mdi-bell-ring-outline',
  title: '',
  subtitle: '',
  scopeLabel: '',
  metricLabel: '',
  thresholdLabel: '',
  statusLabel: '',
});

const METRIC_META = {
  total_weight: {
    labelKey: 'charge_reminder_metric_total_weight',
    shortKey: 'charge_reminder_metric_short_kg',
    icon: 'mdi-weight-kilogram',
    color: '#42A5F5',
    defaultUnit: 'Kg',
  },
  total_price: {
    labelKey: 'charge_reminder_metric_total_price',
    shortKey: 'charge_reminder_metric_short_ht',
    icon: 'mdi-cash',
    color: 'success',
    defaultUnit: 'MAD',
  },
  total_ttc: {
    labelKey: 'charge_reminder_metric_total_ttc',
    shortKey: 'charge_reminder_metric_short_ttc',
    icon: 'mdi-cash-check',
    color: 'success',
    defaultUnit: 'MAD',
  },
};

function metricMeta(metric) {
  return METRIC_META[metric] || METRIC_META.total_weight;
}

function statusChipMeta(status) {
  if (status === 'triggered') {
    return { color: 'warning', icon: 'mdi-bell-check-outline', labelKey: 'charge_reminder_status_triggered' };
  }
  if (status === 'cancelled') {
    return { color: 'red-lighten-1', icon: 'mdi-bell-cancel-outline', labelKey: 'charge_reminder_status_cancelled' };
  }
  return { color: '#42A5F5', icon: 'mdi-bell-ring-outline', labelKey: 'charge_reminder_status_active' };
}

const totalCount = computed(() =>
  Number(counts.value.active || 0) +
  Number(counts.value.triggered || 0) +
  Number(counts.value.cancelled || 0)
);

const statusOptions = computed(() => [
  {
    value: 'all',
    labelKey: 'charge_reminder_status_all',
    icon: 'mdi-format-list-bulleted',
    activeColor: '#42A5F5',
    badgeColor: '#42A5F5',
    count: totalCount.value,
  },
  {
    value: 'active',
    labelKey: 'charge_reminder_status_active',
    icon: 'mdi-bell-ring-outline',
    activeColor: '#42A5F5',
    badgeColor: '#42A5F5',
    count: Number(counts.value.active || 0),
  },
  {
    value: 'triggered',
    labelKey: 'charge_reminder_status_triggered',
    icon: 'mdi-bell-check-outline',
    activeColor: 'warning',
    badgeColor: 'warning',
    count: Number(counts.value.triggered || 0),
  },
  {
    value: 'cancelled',
    labelKey: 'charge_reminder_status_cancelled',
    icon: 'mdi-bell-cancel-outline',
    activeColor: 'red-lighten-1',
    badgeColor: 'red-lighten-1',
    count: Number(counts.value.cancelled || 0),
  },
]);

const metricFilterItems = computed(() => [
  { value: 'all', label: t('charge_reminder_metric_all') },
  { value: 'total_weight', label: t('charge_reminder_metric_total_weight') },
  { value: 'total_price', label: t('charge_reminder_metric_total_price') },
  { value: 'total_ttc', label: t('charge_reminder_metric_total_ttc') },
]);

const hasActiveFilters = computed(() =>
  statusFilter.value !== 'all' ||
  metricFilter.value !== 'all' ||
  Boolean((search.value || '').trim())
);

function formatTracking(val) {
  if (Array.isArray(val)) {
    return val.filter(Boolean).join(', ');
  }
  return val ? String(val) : '';
}

function normalizeUnit(unit, metric) {
  if (unit === 'kg' || unit === 'Kg' || metric === 'total_weight') return 'Kg';
  return unit || 'MAD';
}

function formatMetricValue(val, unit, metric) {
  if (val === null || val === undefined || val === '' || Number.isNaN(Number(val))) {
    return '—';
  }
  const formatted = typeof main.formatDisplayNumber === 'function'
    ? main.formatDisplayNumber(Number(val))
    : Number(val).toLocaleString(undefined, { maximumFractionDigits: 2 });
  return `${formatted} ${normalizeUnit(unit, metric)}`;
}

function resolveCurrentValue(reminder) {
  if (!reminder) return null;
  if (reminder.status === 'triggered' && reminder.triggered_value !== null && reminder.triggered_value !== undefined) {
    return reminder.triggered_value;
  }
  const ch = reminder.charge;
  if (!ch || typeof ch !== 'object') return null;
  const candidate = ch.current_value !== undefined ? ch.current_value : ch[reminder.metric];
  if (candidate === null || candidate === undefined || candidate === '') return null;
  return Number.isNaN(Number(candidate)) ? null : Number(candidate);
}

function computeProgress(reminder) {
  const cur = resolveCurrentValue(reminder);
  const thr = Number(reminder?.threshold_value);
  if (cur === null || Number.isNaN(thr) || thr <= 0) return null;
  return Math.max(0, Math.min(100, Math.round((Number(cur) / thr) * 100)));
}

function resolveViewChargeId(reminder) {
  if (!reminder) return null;
  return reminder.charge_id || reminder.triggered_charge_id || null;
}

function formatDateTime(val) {
  if (!val) return '—';
  const d = new Date(val);
  if (Number.isNaN(d.getTime())) return String(val);
  return d.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function formatScopeLabel(reminder) {
  if (!reminder) return '';
  if (reminder.scope === 'specific' && reminder.charge_id) {
    const tracking = formatTracking(reminder.charge?.reception_tracking_number);
    return tracking ? `${t('charge')} #${reminder.charge_id} (${tracking})` : `${t('charge')} #${reminder.charge_id}`;
  }
  return t('charge_reminder_scope_global');
}

const filteredReminders = computed(() => {
  const q = (search.value || '').trim().toLowerCase();
  return reminders.value.filter((r) => {
    if (metricFilter.value !== 'all' && r.metric !== metricFilter.value) {
      return false;
    }
    if (!q) return true;
    const haystack = [
      r.charge_id ? `#${r.charge_id}` : '',
      r.charge_id ? String(r.charge_id) : '',
      formatTracking(r.charge?.reception_tracking_number),
      formatTracking(r.triggered_charge?.reception_tracking_number),
      t(metricMeta(r.metric).labelKey),
      r.natural_prompt || '',
      r.scope === 'global' ? t('charge_reminder_scope_global') : '',
      String(r.threshold_value ?? ''),
    ].join(' ').toLowerCase();
    return haystack.includes(q);
  });
});

function showSummarySnackbar(opts) {
  if (snackbarTimer) clearInterval(snackbarTimer);
  summarySnackbar.value = {
    show: true,
    isError: Boolean(opts.isError),
    icon: opts.icon || 'mdi-bell-ring-outline',
    title: opts.title || '',
    subtitle: opts.subtitle || '',
    scopeLabel: opts.scopeLabel || '',
    metricLabel: opts.metricLabel || '',
    thresholdLabel: opts.thresholdLabel || '',
    statusLabel: opts.statusLabel || '',
  };
  snackbarProgress.value = 100;
  snackbarTimer = setInterval(() => {
    snackbarProgress.value -= 1.25;
    if (snackbarProgress.value <= 0) {
      clearInterval(snackbarTimer);
      snackbarTimer = null;
    }
  }, 100);
}

function onSnackbarModelUpdate(val) {
  if (!val && snackbarTimer) {
    clearInterval(snackbarTimer);
    snackbarTimer = null;
  }
}

async function fetchReminders(silent = false) {
  if (!silent) {
    loading.value = true;
    errorMessage.value = '';
    forbidden.value = false;
  }
  try {
    const params = { status: statusFilter.value };
    if (props.chargeId) params.charge_id = props.chargeId;
    const { data } = await axios.get('/api/charge-reminders', { params });
    reminders.value = Array.isArray(data?.reminders) ? data.reminders : [];
    if (data?.counts) {
      counts.value = {
        active: Number(data.counts.active || 0),
        triggered: Number(data.counts.triggered || 0),
        cancelled: Number(data.counts.cancelled || 0),
      };
    }
  } catch (err) {
    const status = err?.response?.status;
    if (status === 403) {
      forbidden.value = true;
      errorMessage.value = err.response?.data?.message || t('charge_reminders_forbidden');
      reminders.value = [];
    } else if (!silent) {
      errorMessage.value = err?.response?.data?.message || t('an_error_occurred');
    }
  } finally {
    if (!silent) {
      loading.value = false;
    }
  }
}

function setStatusFilter(val) {
  if (statusFilter.value === val) return;
  statusFilter.value = val;
  fetchReminders();
}

function resetFilters() {
  const statusChanged = statusFilter.value !== 'all';
  statusFilter.value = 'all';
  metricFilter.value = 'all';
  search.value = '';
  if (statusChanged) {
    fetchReminders();
  }
}

async function cancelReminder(reminder) {
  if (!reminder?.id || cancellingId.value) return;
  cancellingId.value = reminder.id;
  try {
    const { data } = await axios.post(`/api/charge-reminders/${reminder.id}/cancel`);
    const updated = data?.reminder || { ...reminder, status: 'cancelled' };
    const sb = data?.snackbar || {};

    // Optimistic local state update & counts adjustment
    const idx = reminders.value.findIndex((item) => Number(item.id) === Number(reminder.id));
    if (statusFilter.value === 'active') {
      if (idx !== -1) reminders.value.splice(idx, 1);
    } else if (idx !== -1) {
      reminders.value.splice(idx, 1, updated);
    }
    if (reminder.status === 'active') {
      counts.value = {
        ...counts.value,
        active: Math.max(0, Number(counts.value.active || 0) - 1),
        cancelled: Number(counts.value.cancelled || 0) + 1,
      };
    }

    showSummarySnackbar({
      icon: 'mdi-bell-cancel-outline',
      title: sb.title || t('charge_reminder_snackbar_cancelled_title'),
      subtitle: sb.subtitle || '',
      scopeLabel: formatScopeLabel(updated),
      metricLabel: t(metricMeta(updated.metric).labelKey),
      thresholdLabel: `${updated.operator || '>='} ${formatMetricValue(updated.threshold_value, updated.unit, updated.metric)}`,
      statusLabel: t('charge_reminder_status_cancelled'),
    });

    mitt.emit('model-changed', {
      model: 'ChargeReminder',
      action: 'cancelled',
      record_id: Number(updated.id || reminder.id),
      record_data: updated,
      _local: true,
    });

    fetchReminders(true);
  } catch (err) {
    showSummarySnackbar({
      isError: true,
      icon: 'mdi-alert-circle',
      title: t('error'),
      subtitle: err?.response?.data?.message || t('charge_reminder_cancel_failed'),
    });
  } finally {
    cancellingId.value = null;
  }
}

function onModelChanged(e) {
  if (!e?.model) return;
  const normalized = String(e.model).split(/[\\/]/).pop();
  if (normalized === 'ChargeReminder' || normalized === 'charge_reminder') {
    fetchReminders(true);
    return;
  }
  if ((normalized === 'Charge' || normalized === 'DetailCharge') && reminders.value.length > 0) {
    fetchReminders(true);
  }
}

watch(() => props.chargeId, () => {
  fetchReminders();
});

onMounted(() => {
  fetchReminders();
  mitt.on('model-changed', onModelChanged);
});

onBeforeUnmount(() => {
  mitt.off('model-changed', onModelChanged);
  if (snackbarTimer) {
    clearInterval(snackbarTimer);
    snackbarTimer = null;
  }
});
</script>

<style scoped>
.cr-header-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  overflow: hidden;
}

.cr-hero {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
}

.cr-filter-bar {
  background: rgb(var(--v-theme-surface));
}

.cr-controls-right {
  flex: 1 1 420px;
  justify-content: flex-end;
}

.cr-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
}

.cr-card:hover {
  border-color: rgba(66, 165, 245, 0.45);
}

.cr-card--triggered {
  border-color: rgba(251, 140, 0, 0.45);
}

.cr-card--cancelled {
  opacity: 0.78;
}

.cr-metrics-box {
  background: rgba(66, 165, 245, 0.06);
  border: 1px solid rgba(66, 165, 245, 0.16);
}

.v-theme--dark .cr-metrics-box {
  background: rgba(66, 165, 245, 0.1);
  border-color: rgba(66, 165, 245, 0.24);
}

.cr-triggered-box {
  background: rgba(251, 140, 0, 0.08);
  border: 1px solid rgba(251, 140, 0, 0.24);
}

.v-theme--dark .cr-triggered-box {
  background: rgba(251, 140, 0, 0.14);
  border-color: rgba(251, 140, 0, 0.32);
}

.cr-scope-link {
  color: #1565C0;
}

.v-theme--dark .cr-scope-link {
  color: #64B5F6;
}

.cr-pill-inactive {
  color: rgba(var(--v-theme-on-surface), 0.78) !important;
}

.cr-prompt-line {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.cr-mono {
  font-variant-numeric: tabular-nums;
}

.text-charge {
  color: #42A5F5 !important;
}
</style>
