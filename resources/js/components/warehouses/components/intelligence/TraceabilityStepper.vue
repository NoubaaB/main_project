<template>
  <div class="wh-traceability-stepper">
    <!-- Stage 1: Entrance Vouchers Search -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <div class="d-flex align-center ga-2">
          <v-chip size="small" color="#a21ee5" variant="flat" class="font-weight-bold text-white">1</v-chip>
          <div>
            <div class="text-subtitle-2 font-weight-bold text-high-emphasis">
              {{ tLabel('stage1_find_entrance_voucher', 'Search Entrance Vouchers & Tracking Numbers') }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ tLabel('stage1_hint', 'Enter one or more tracking numbers, filter by date or status, then select a voucher.') }}
            </div>
          </div>
        </div>
        <v-btn
          v-if="hasAnyStageSelection"
          size="small"
          variant="text"
          color="warning"
          class="text-none font-weight-bold"
          @click="resetAll"
        >
          <v-icon start size="16">mdi-refresh</v-icon>
          {{ tLabel('reset_filters', 'Reset') }}
        </v-btn>
      </div>

      <v-row dense align="center">
        <v-col cols="12" md="5">
          <v-combobox
            v-model="trackingTokens"
            v-model:search="trackingSearchInput"
            :items="trackingSuggestions"
            multiple
            chips
            closable-chips
            clearable
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-barcode-scan"
            :label="tLabel('reception_tracking_number', 'Tracking No. (press Enter to add)')"
            @update:modelValue="debouncedSearchVouchers"
            @keyup.enter="commitTrackingAndSearch"
          />
        </v-col>

        <v-col cols="12" sm="6" md="3">
          <v-select
            v-model="statusFilter"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-check-circle-outline"
            :label="tLabel('status', 'Status')"
            @update:modelValue="searchVouchers"
          />
        </v-col>

        <v-col cols="12" sm="6" md="2">
          <v-menu v-model="dateMenuOpen" :close-on-content-click="false" location="bottom">
            <template #activator="{ props: menuProps }">
              <v-btn
                v-bind="menuProps"
                block
                size="small"
                variant="outlined"
                rounded="pill"
                :color="(dateFrom || dateTo) ? '#a21ee5' : undefined"
                class="text-none font-weight-bold"
                style="height: 40px;"
              >
                <v-icon start size="16">mdi-calendar-range</v-icon>
                {{ dateRangeLabel }}
              </v-btn>
            </template>
            <v-card class="pa-3 rounded-xl" elevation="8">
              <DatePicker
                v-model="dateRangeModel"
                is-range
                color="purple"
                :is-dark="isDark"
                :max-date="new Date()"
                @update:modelValue="onRangeSelected"
              />
              <div class="d-flex justify-end mt-2">
                <v-btn size="x-small" variant="text" color="warning" @click="clearDateRange">
                  {{ tLabel('clear', 'Clear') }}
                </v-btn>
              </div>
            </v-card>
          </v-menu>
        </v-col>

        <v-col cols="12" md="2">
          <v-btn
            block
            color="#a21ee5"
            variant="flat"
            rounded="pill"
            :loading="vouchersLoading"
            class="text-white font-weight-bold text-none"
            style="height: 40px;"
            @click="commitTrackingAndSearch"
          >
            <v-icon start size="17">mdi-magnify</v-icon>
            {{ tLabel('search', 'Search') }}
          </v-btn>
        </v-col>
      </v-row>

      <!-- Stage 1 Skeleton / Error / Vouchers Grid -->
      <div class="mt-3">
        <v-row v-if="vouchersLoading" dense>
          <v-col v-for="sk in 3" :key="'vch-skel-' + sk" cols="12" md="6" lg="4">
            <v-card class="pa-3 rounded-xl border h-100 bg-surface" elevation="0">
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <div class="skel-bone skel-pill" style="width: 112px; height: 20px;"></div>
                <div class="skel-bone skel-pill" style="width: 68px; height: 20px;"></div>
              </div>
              <div class="d-flex align-center justify-space-between ga-2 mb-1">
                <div class="skel-bone" style="width: 72px; height: 12px;"></div>
                <div class="skel-bone" style="width: 108px; height: 12px;"></div>
              </div>
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <div class="skel-bone" style="width: 118px; height: 13px;"></div>
                <div class="skel-bone" style="width: 58px; height: 12px;"></div>
              </div>
              <div class="skel-bone skel-pill mb-2" style="width: 100%; height: 5px;"></div>
              <div class="d-flex align-center flex-wrap ga-1">
                <div class="skel-bone skel-pill" style="width: 74px; height: 20px;"></div>
                <div class="skel-bone skel-pill" style="width: 68px; height: 20px;"></div>
                <div class="skel-bone skel-pill" style="width: 62px; height: 20px;"></div>
              </div>
            </v-card>
          </v-col>
        </v-row>

        <v-alert v-else-if="vouchersError" type="error" variant="tonal" rounded="lg" class="my-2">
          {{ vouchersError }}
        </v-alert>

        <div v-else-if="!vouchers.length && searchedOnce" class="text-center py-6 text-caption text-medium-emphasis">
          {{ tLabel('no_vouchers_found', 'No entrance vouchers found for these criteria.') }}
        </div>

        <v-row v-else-if="vouchers.length" dense>
          <v-col v-for="v in vouchers" :key="v.key" cols="12" md="6" lg="4">
            <v-card
              class="pa-3 rounded-xl border cursor-pointer wh-voucher-card h-100"
              elevation="0"
              :style="selectedVoucher?.key === v.key ? 'border: 2px solid #a21ee5 !important;' : ''"
              @click="selectVoucher(v)"
            >
              <div class="d-flex align-center justify-space-between ga-2 mb-1">
                <v-chip size="x-small" :color="srcColor(v.voucher_type)" variant="tonal" class="font-weight-bold">
                  {{ voucherTypeLabel(v.voucher_type) }} #{{ v.voucher_number || v.parent_id }}
                </v-chip>
                <v-chip size="x-small" :color="lotStatusColor(v.status)" variant="tonal" class="font-weight-bold">
                  {{ lotStatusLabel(v.status) }}
                </v-chip>
              </div>

              <div class="d-flex align-center justify-space-between text-caption text-medium-emphasis mb-1">
                <span>{{ formatDate(v.date) }}</span>
                <span class="text-truncate font-weight-medium ml-2">{{ formatPartnerLabel(v.supplier_name) }}</span>
              </div>

              <div class="d-flex align-center justify-space-between text-caption mb-1">
                <span class="font-weight-bold tabular-nums" style="color: #00897B;">
                  {{ formatWeight(v.remaining_weight) }} / {{ formatWeight(v.total_weight) }}
                </span>
                <span class="tabular-nums" style="color: #6D4C41;">
                  {{ formatInteger(v.total_boxes) }} {{ tLabel('boxes', 'Boxes') }}
                </span>
              </div>

              <v-progress-linear
                :model-value="Number(v.consumption_pct || 0)"
                color="#a21ee5"
                height="5"
                rounded
                class="mb-2"
              />

              <div class="d-flex align-center flex-wrap ga-1">
                <v-chip
                  v-for="tn in (v.tracking_numbers || []).slice(0, 3)"
                  :key="tn"
                  size="x-small"
                  color="#a21ee5"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  {{ tn }}
                </v-chip>
                <span v-if="(v.tracking_numbers || []).length > 3" class="text-caption text-medium-emphasis">
                  +{{ v.tracking_numbers.length - 3 }}
                </span>
              </div>
            </v-card>
          </v-col>
        </v-row>
      </div>
    </v-card>

    <!-- Stage 2: Voucher Articles Selection -->
    <v-card v-if="selectedVoucher" class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <div class="d-flex align-center ga-2">
          <v-chip size="small" color="#00897B" variant="flat" class="font-weight-bold text-white">2</v-chip>
          <div>
            <div class="text-subtitle-2 font-weight-bold text-high-emphasis">
              {{ tLabel('stage2_select_articles', 'Select Articles in Voucher') }}
              — #{{ selectedVoucher.voucher_number || selectedVoucher.parent_id }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ selectedBalanceIds.length }} / {{ voucherArticles.length }} {{ tLabel('articles_short', 'articles') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn size="x-small" variant="tonal" color="#a21ee5" class="text-none font-weight-bold" @click="toggleSelectAllArticles">
            {{ selectedBalanceIds.length === voucherArticles.length ? tLabel('deselect_all', 'Deselect All') : tLabel('select_all', 'Select All') }}
          </v-btn>
          <v-btn
            size="small"
            color="#a21ee5"
            variant="flat"
            rounded="pill"
            :disabled="!selectedBalanceIds.length"
            :loading="timelineLoading"
            class="text-white text-none font-weight-bold"
            @click="loadPedigreeTimeline"
          >
            <v-icon start size="16">mdi-timeline-text-outline</v-icon>
            {{ tLabel('trace_pedigree', 'Load Pedigree Timeline') }}
          </v-btn>
        </div>
      </div>

      <div v-if="articlesLoading" class="overflow-x-auto">
        <v-table density="compact" class="rounded-xl border">
          <thead>
            <tr>
              <th style="width: 44px;" />
              <th class="text-left text-caption font-weight-bold">{{ tLabel('article', 'Article') }}</th>
              <th class="text-left text-caption font-weight-bold">{{ tLabel('warehouse', 'Chamber') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('initial_weight', 'Initial') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('remaining_weight_label', 'Remaining') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('boxes', 'Boxes') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('wap', 'WAP') }}</th>
              <th class="text-center text-caption font-weight-bold">{{ tLabel('status', 'Status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in 4" :key="'ts-art-skel-' + r" class="app-skeleton-table-row">
              <td class="text-center">
                <div class="skel-bone mx-auto" style="width: 18px; height: 18px; border-radius: 4px;"></div>
              </td>
              <td>
                <div class="d-flex flex-column ga-1 py-1">
                  <div class="skel-bone" style="width: 126px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 74px; height: 10px;"></div>
                </div>
              </td>
              <td>
                <div class="skel-bone" style="width: 92px; height: 12px;"></div>
              </td>
              <td class="text-right">
                <div class="skel-bone ml-auto" style="width: 68px; height: 12px;"></div>
              </td>
              <td class="text-right">
                <div class="skel-bone ml-auto" style="width: 68px; height: 12px;"></div>
              </td>
              <td class="text-right">
                <div class="skel-bone ml-auto" style="width: 42px; height: 12px;"></div>
              </td>
              <td class="text-right">
                <div class="skel-bone ml-auto" style="width: 64px; height: 12px;"></div>
              </td>
              <td class="text-center">
                <div class="skel-bone skel-pill mx-auto" style="width: 72px; height: 20px;"></div>
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>

      <v-alert v-else-if="articlesError" type="error" variant="tonal" rounded="lg">
        {{ articlesError }}
      </v-alert>

      <div v-else class="overflow-x-auto">
        <v-table density="compact" class="rounded-xl border">
          <thead>
            <tr>
              <th style="width: 44px;" />
              <th class="text-left text-caption font-weight-bold">{{ tLabel('article', 'Article') }}</th>
              <th class="text-left text-caption font-weight-bold">{{ tLabel('warehouse', 'Chamber') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('initial_weight', 'Initial') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('remaining_weight_label', 'Remaining') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('boxes', 'Boxes') }}</th>
              <th class="text-right text-caption font-weight-bold">{{ tLabel('wap', 'WAP') }}</th>
              <th class="text-center text-caption font-weight-bold">{{ tLabel('status', 'Status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="art in voucherArticles"
              :key="art.id"
              class="cursor-pointer"
              @click="toggleArticleId(art.id)"
            >
              <td>
                <v-checkbox-btn
                  :model-value="selectedBalanceIds.includes(art.id)"
                  color="#a21ee5"
                  @click.stop="toggleArticleId(art.id)"
                />
              </td>
              <td>
                <div class="font-weight-bold text-caption">{{ art.article_name }}</div>
                <div class="text-caption text-medium-emphasis" style="font-size: 11px;">{{ articleTypeLabel(art.clean_type) }}</div>
              </td>
              <td class="text-caption">{{ art.warehouse_name || '-' }}</td>
              <td class="text-right text-caption tabular-nums">{{ formatWeight(art.initial_weight) }}</td>
              <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #00897B;">
                {{ formatWeight(art.remaining_weight) }}
              </td>
              <td class="text-right text-caption tabular-nums" style="color: #6D4C41;">{{ formatInteger(art.remaining_boxes) }}</td>
              <td class="text-right text-caption tabular-nums" style="color: #E65100;">{{ formatCurrency(art.wap) }}</td>
              <td class="text-center">
                <v-chip size="x-small" :color="lotStatusColor(art.status)" variant="tonal" class="font-weight-bold">
                  {{ lotStatusLabel(art.status) }}
                </v-chip>
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>
    </v-card>

    <!-- Stage 3: Full Pedigree Timeline -->
    <v-card v-if="timelineLoading || timelineData || timelineError" class="pa-3 pa-md-4 rounded-2xl border bg-surface" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <div class="d-flex align-center ga-2">
          <v-chip size="small" color="#1565C0" variant="flat" class="font-weight-bold text-white">3</v-chip>
          <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
            {{ tLabel('stage3_pedigree_timeline', 'Chronological Stock Pedigree & Audit Trail') }}
          </span>
        </div>

        <v-btn
          v-if="timelineData && !timelineLoading"
          size="small"
          variant="tonal"
          color="#a21ee5"
          rounded="pill"
          class="text-none font-weight-bold"
          @click="emitPrintTraceability"
        >
          <v-icon start size="16">mdi-printer-outline</v-icon>
          {{ tLabel('print_dossier', 'Print Traceability Dossier') }}
        </v-btn>
      </div>

      <!-- Stage 3 Skeleton Loader (4-Card Pedigree Summary + Timeline) -->
      <template v-if="timelineLoading">
        <v-row dense class="mb-3">
          <v-col v-for="k in 4" :key="'ts-ped-skel-' + k" cols="6" sm="3">
            <div class="pa-3 rounded-xl border">
              <div class="skel-bone mb-2" style="width: 60%; height: 11px;"></div>
              <div class="skel-bone" style="width: 72%; height: 20px;"></div>
            </div>
          </v-col>
        </v-row>
        <WarehouseWorkspaceSkeleton variant="timeline" :count="5" />
      </template>

      <v-alert v-else-if="timelineError" type="error" variant="tonal" rounded="lg">
        {{ timelineError }}
      </v-alert>

      <template v-else-if="timelineData">
        <!-- Pedigree Summary Metrics -->
        <v-row dense class="mb-3">
          <v-col cols="6" sm="3">
            <div class="pa-3 rounded-xl border">
              <div class="text-caption text-medium-emphasis">{{ tLabel('initial_weight', 'Initial Weight') }}</div>
              <div class="font-weight-bold text-body-1 tabular-nums" style="color: #00897B;">
                {{ formatWeight(timelineData.summary?.initial_weight) }}
              </div>
            </div>
          </v-col>
          <v-col cols="6" sm="3">
            <div class="pa-3 rounded-xl border">
              <div class="text-caption text-medium-emphasis">{{ tLabel('exited_weight', 'Exited Weight') }}</div>
              <div class="font-weight-bold text-body-1 tabular-nums" style="color: #E65100;">
                {{ formatWeight(timelineData.summary?.exited_weight) }}
              </div>
            </div>
          </v-col>
          <v-col cols="6" sm="3">
            <div class="pa-3 rounded-xl border">
              <div class="text-caption text-medium-emphasis">{{ tLabel('remaining_weight_label', 'Remaining') }}</div>
              <div class="font-weight-bold text-body-1 tabular-nums" style="color: #a21ee5;">
                {{ formatWeight(timelineData.summary?.remaining_weight) }}
              </div>
            </div>
          </v-col>
          <v-col cols="6" sm="3">
            <div class="pa-3 rounded-xl border">
              <div class="text-caption text-medium-emphasis">{{ tLabel('age_days', 'Age in Storage') }}</div>
              <div class="font-weight-bold text-body-1 tabular-nums" style="color: #1565C0;">
                {{ timelineData.summary?.age_days || 0 }} {{ tLabel('days_short', 'd') }}
              </div>
            </div>
          </v-col>
        </v-row>

        <!-- Chronological Event Feed -->
        <div v-if="(timelineData.timeline || []).length" class="d-flex flex-column">
          <div
            v-for="(ev, idx) in timelineData.timeline"
            :key="`${ev.event_id || idx}_${ev.date}`"
            class="d-flex align-start justify-space-between flex-wrap ga-3 py-3 border-b"
          >
            <div class="d-flex align-start ga-3 min-w-0 flex-grow-1">
              <v-avatar
                size="36"
                :color="ev.color || (ev.is_inflow ? '#00897B' : '#E65100')"
                variant="tonal"
              >
                <v-icon size="18">{{ ev.icon || (ev.is_inflow ? 'mdi-arrow-bottom-left-bold-box-outline' : 'mdi-arrow-top-right-bold-box-outline') }}</v-icon>
              </v-avatar>
              <div class="min-w-0">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <span class="font-weight-bold text-body-2">{{ formatEventTitle(ev) }}</span>
                  <v-chip
                    size="x-small"
                    :color="ev.is_inflow ? '#00897B' : '#E65100'"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ directionLabel(ev.is_inflow ? 'IN' : 'OUT') }}
                  </v-chip>
                  <v-chip
                    v-if="ev.source_type && ev.source_id"
                    size="x-small"
                    :color="srcColor(ev.source_type)"
                    variant="outlined"
                    class="font-weight-bold cursor-pointer"
                    @click="openSourceDocument(ev)"
                  >
                    {{ srcLabel(ev.source_type) }} #{{ ev.source_id }}
                  </v-chip>
                </div>
                <div class="text-caption text-medium-emphasis mt-1">
                  {{ formatDate(ev.date) }}
                  <span v-if="ev.warehouse"> • {{ ev.warehouse }}</span>
                  <span v-if="ev.partner"> • {{ formatPartnerLabel(ev.partner) }}</span>
                  <span v-if="ev.article"> • {{ ev.article }}</span>
                </div>
              </div>
            </div>

            <div class="text-right flex-shrink-0">
              <div
                class="font-weight-bold text-body-2 tabular-nums"
                :style="{ color: ev.is_inflow ? '#00897B' : '#E65100' }"
              >
                {{ ev.is_inflow ? '+' : '-' }}{{ formatWeight(ev.weight) }}
              </div>
              <div class="text-caption text-medium-emphasis tabular-nums">
                {{ formatInteger(ev.boxes) }} {{ tLabel('boxes', 'Boxes') }}
                <span v-if="ev.total_price > 0"> • {{ formatCurrency(ev.total_price) }}</span>
              </div>
            </div>
          </div>
        </div>

        <div v-else class="text-center py-6 text-caption text-medium-emphasis">
          {{ tLabel('no_timeline_events', 'No pedigree movements recorded for the selected articles.') }}
        </div>
      </template>
    </v-card>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import moment from 'moment';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import {
  gqlGetTraceabilityVouchers,
  gqlGetTraceabilityVoucherArticles,
  gqlGetTraceabilityPedigreeTimeline,
  isCancelError,
} from '@/services/warehouseGraphql';

defineOptions({ name: 'TraceabilityStepper' });

const props = defineProps({
  initialTrackingNumber: {
    type: String,
    default: '',
  },
});

const emit = defineEmits(['print']);

const router = useRouter();
const filters = useWarehouseFilters();
const {
  tLabel,
  isDark,
  formatWeight,
  formatInteger,
  formatCurrency,
  formatDate,
  lotStatusColor,
  lotStatusLabel,
  srcColor,
  srcLabel,
  articleTypeLabel,
  voucherTypeLabel,
  formatEventTitle,
  directionLabel,
  formatPartnerLabel,
} = useWarehouseFormatters();

const trackingTokens = ref([]);
const trackingSearchInput = ref('');
const trackingSuggestions = ref([]);
const statusFilter = ref('all');
const dateFrom = ref('');
const dateTo = ref('');
const dateMenuOpen = ref(false);
const dateRangeModel = ref(null);

const vouchersLoading = ref(false);
const vouchersError = ref('');
const vouchers = ref([]);
const searchedOnce = ref(false);
const selectedVoucher = ref(null);

const articlesLoading = ref(false);
const articlesError = ref('');
const voucherArticles = ref([]);
const selectedBalanceIds = ref([]);

const timelineLoading = ref(false);
const timelineError = ref('');
const timelineData = ref(null);

const statusOptions = computed(() => [
  { value: 'all', title: tLabel('all', 'All') },
  { value: 'in_stock', title: tLabel('in_stock', 'In Stock') },
  { value: 'depleted', title: tLabel('depleted', 'Depleted') },
]);

const dateRangeLabel = computed(() => {
  if (dateFrom.value && dateTo.value) return `${dateFrom.value} → ${dateTo.value}`;
  return tLabel('date_range', 'Date Range');
});

const hasAnyStageSelection = computed(() =>
  trackingTokens.value.length > 0 ||
  Boolean(selectedVoucher.value) ||
  Boolean(timelineData.value) ||
  Boolean(dateFrom.value)
);

const debouncedSearchVouchers = filters.createDebouncedFn('traceability_voucher_search', searchVouchers, 300);

function commitTrackingAndSearch() {
  const raw = String(trackingSearchInput.value || '').trim();
  if (raw && !trackingTokens.value.includes(raw)) {
    trackingTokens.value = [...trackingTokens.value, raw];
    trackingSearchInput.value = '';
  }
  searchVouchers();
}

function onRangeSelected(range) {
  if (!range?.start || !range?.end) return;
  dateFrom.value = moment(range.start).format('YYYY-MM-DD');
  dateTo.value = moment(range.end).format('YYYY-MM-DD');
  dateMenuOpen.value = false;
  searchVouchers();
}

function clearDateRange() {
  dateFrom.value = '';
  dateTo.value = '';
  dateRangeModel.value = null;
  dateMenuOpen.value = false;
  searchVouchers();
}

async function searchVouchers() {
  const signal = filters.getAbortSignal('trace_vouchers');
  vouchersLoading.value = true;
  vouchersError.value = '';
  try {
    const res = await gqlGetTraceabilityVouchers({
      tracking_numbers: trackingTokens.value,
      status: statusFilter.value,
      date_from: dateFrom.value || null,
      date_to: dateTo.value || null,
      signal,
    });
    vouchers.value = Array.isArray(res) ? res : [];
    searchedOnce.value = true;

    const suggestionSet = new Set();
    vouchers.value.forEach((v) => {
      (v.tracking_numbers || []).forEach((tn) => suggestionSet.add(tn));
    });
    trackingSuggestions.value = Array.from(suggestionSet).slice(0, 50);

    // Auto-advance cleanly when an explicit tracking search yields 1 voucher
    if (vouchers.value.length === 1 && trackingTokens.value.length > 0) {
      await selectVoucher(vouchers.value[0]);
    }
  } catch (err) {
    if (isCancelError(err)) return;
    vouchersError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to search vouchers');
  } finally {
    vouchersLoading.value = false;
  }
}

async function selectVoucher(voucher) {
  selectedVoucher.value = voucher;
  timelineData.value = null;
  timelineError.value = '';
  const balanceIds = voucher?.balance_ids || [];
  if (!balanceIds.length) {
    voucherArticles.value = [];
    selectedBalanceIds.value = [];
    return;
  }

  const signal = filters.getAbortSignal('trace_articles');
  articlesLoading.value = true;
  articlesError.value = '';
  try {
    const articles = await gqlGetTraceabilityVoucherArticles(balanceIds, { signal });
    voucherArticles.value = Array.isArray(articles) ? articles : [];
    selectedBalanceIds.value = voucherArticles.value.map((a) => a.id);
    if (selectedBalanceIds.value.length) {
      await loadPedigreeTimeline();
    }
  } catch (err) {
    if (isCancelError(err)) return;
    articlesError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load voucher articles');
  } finally {
    articlesLoading.value = false;
  }
}

function toggleArticleId(id) {
  if (selectedBalanceIds.value.includes(id)) {
    selectedBalanceIds.value = selectedBalanceIds.value.filter((x) => x !== id);
  } else {
    selectedBalanceIds.value = [...selectedBalanceIds.value, id];
  }
}

function toggleSelectAllArticles() {
  if (selectedBalanceIds.value.length === voucherArticles.value.length) {
    selectedBalanceIds.value = [];
  } else {
    selectedBalanceIds.value = voucherArticles.value.map((a) => a.id);
  }
}

async function loadPedigreeTimeline() {
  if (!selectedBalanceIds.value.length) return;
  const signal = filters.getAbortSignal('trace_timeline');
  timelineLoading.value = true;
  timelineError.value = '';
  try {
    timelineData.value = await gqlGetTraceabilityPedigreeTimeline(selectedBalanceIds.value, { signal });
  } catch (err) {
    if (isCancelError(err)) return;
    timelineError.value = err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load pedigree timeline');
  } finally {
    timelineLoading.value = false;
  }
}

function openSourceDocument(ev) {
  const id = ev?.source_id;
  const t = String(ev?.source_type || '');
  if (!id) return;
  if (t.includes('Charge')) router.push(`/charges/view/${id}`);
  else if (t.includes('Production')) router.push(`/productions/view/${id}`);
  else if (t.includes('WarehouseTransfer') || t.includes('Transfer')) router.push(`/warehouse-transfers/view/${id}`);
  else if (t.includes('Shipping')) router.push(`/shippings/view/${id}`);
}

function emitPrintTraceability() {
  if (!timelineData.value) return;
  const sum = timelineData.value.summary || {};
  emit('print', {
    view: 'traceability',
    lotData: {
      lot_number: (sum.tracking_numbers || trackingTokens.value || [])[0] || selectedVoucher.value?.voucher_number || '-',
      first_date: sum.first_date,
      initial_weight: sum.initial_weight,
      remaining_weight: sum.remaining_weight,
      exited_weight: sum.exited_weight,
      consumption_pct: sum.consumption_pct,
      initial_boxes: sum.total_boxes,
      primary_warehouse: (sum.chambers || [])[0] || '-',
      supplier_name: (sum.suppliers || [])[0] || selectedVoucher.value?.supplier_name || '-',
      timeline: timelineData.value.timeline || [],
      articles: voucherArticles.value.filter((a) => selectedBalanceIds.value.includes(a.id)),
    },
  });
}

function resetAll() {
  trackingTokens.value = [];
  trackingSearchInput.value = '';
  statusFilter.value = 'all';
  dateFrom.value = '';
  dateTo.value = '';
  dateRangeModel.value = null;
  selectedVoucher.value = null;
  voucherArticles.value = [];
  selectedBalanceIds.value = [];
  timelineData.value = null;
  searchVouchers();
}

watch(
  () => props.initialTrackingNumber,
  (val) => {
    const clean = String(val || '').trim();
    if (clean) {
      trackingTokens.value = [clean];
      searchVouchers();
    }
  },
  { immediate: true }
);

onMounted(() => {
  if (!props.initialTrackingNumber) {
    searchVouchers();
  }
});

defineExpose({
  refresh: searchVouchers,
});
</script>

<style scoped>
.wh-voucher-card {
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}
.wh-voucher-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(162, 30, 229, 0.12);
}
</style>
