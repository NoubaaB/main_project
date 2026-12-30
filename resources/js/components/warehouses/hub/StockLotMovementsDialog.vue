<template>
  <v-dialog
    v-model="dialogOpen"
    max-width="1080"
    width="96vw"
    scrollable
  >
    <v-card
      :class="['slm-dialog-card rounded-xl border bg-surface overflow-hidden', { 'wh-dark-root': isDark }]"
      style="border-radius: 20px !important;"
      elevation="18"
    >
      <!-- Warehouse Module Gradient Hero Header -->
      <div
        class="slm-hero px-5 px-sm-6 py-4 text-white d-flex align-center justify-space-between ga-3"
        style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="slm-hero-icon flex-shrink-0">
            <v-icon color="white" size="22">mdi-history</v-icon>
          </div>
          <div class="min-w-0">
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="font-weight-bold text-subtitle-1 text-white">
                {{ tLabel('lot_movement_history_title', 'Lot Movement History') }}
              </span>
              <v-chip
                size="x-small"
                color="white"
                variant="tonal"
                class="font-weight-bold font-mono"
              >
                {{ lotBonLabel }}
              </v-chip>
              <v-chip
                v-if="resolvedLot?.bon_resolution_status && resolvedLot.bon_resolution_status !== 'resolved'"
                size="x-small"
                color="warning"
                variant="flat"
                class="font-weight-bold"
              >
                {{ resolutionLabel(resolvedLot.bon_resolution_status) }}
              </v-chip>
            </div>
            <div class="d-flex align-center flex-wrap ga-2 mt-1 text-caption text-white" style="opacity: 0.92;">
              <span v-if="resolvedLot?.article_name" class="font-weight-semibold">{{ resolvedLot.article_name }}</span>
              <span v-if="resolvedLot?.article_name && resolvedLot?.warehouse_name">&bull;</span>
              <span v-if="resolvedLot?.warehouse_name" class="d-inline-flex align-center ga-1">
                <v-icon size="13" color="white">mdi-warehouse</v-icon>
                {{ resolvedLot.warehouse_name }}
              </span>
              <span v-if="asOfDate">&bull; {{ tLabel('lot_as_of_date', 'As of') }}: {{ formatDate(asOfDate) }}</span>
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-1 flex-shrink-0">
          <v-tooltip :text="tLabel('refresh', 'Refresh')" location="bottom">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="tonal"
                color="white"
                rounded="pill"
                :loading="loading"
                @click="fetchMovements"
              >
                <v-icon size="18">mdi-refresh</v-icon>
              </v-btn>
            </template>
          </v-tooltip>

          <v-tooltip :text="tLabel('close', 'Close')" location="bottom">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="text"
                color="white"
                rounded="pill"
                @click="dialogOpen = false"
              >
                <v-icon size="18">mdi-close</v-icon>
              </v-btn>
            </template>
          </v-tooltip>
        </div>
      </div>

      <v-card-text class="pa-5 pa-sm-6 slm-body">
        <!-- Theme-Adaptive Loading Skeleton -->
        <template v-if="loading">
          <div class="slm-kpi-grid mb-4">
            <div v-for="i in 4" :key="'slm-sk-k-' + i" class="slm-kpi-card rounded-xl border pa-4">
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <v-skeleton-loader type="text" width="52%" height="11" class="app-skel-cell" />
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 16px; height: 16px;"></div>
              </div>
              <v-skeleton-loader type="heading" width="76%" height="24" class="app-skel-cell mb-2" />
              <div
                v-if="i === 3"
                class="skel-bone skel-pill"
                style="width: 100%; height: 5px;"
              ></div>
              <v-skeleton-loader v-else type="text" width="58%" height="12" class="app-skel-cell" />
            </div>
          </div>

          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
            <div class="skel-bone skel-pill" style="width: 248px; height: 32px;"></div>
            <div class="d-flex align-center flex-wrap ga-2 ml-auto">
              <div class="skel-bone skel-pill" style="width: 240px; height: 36px;"></div>
              <div class="skel-bone skel-pill" style="width: 112px; height: 32px;"></div>
            </div>
          </div>

          <div class="slm-timeline-feed">
            <div v-for="r in 3" :key="'slm-sk-r-' + r" class="slm-step">
              <div class="slm-node-col">
                <div class="skel-bone skel-circle slm-node-circle"></div>
                <div v-if="r < 3" class="slm-node-line" />
              </div>
              <div
                :class="[
                  'slm-mv-card rounded-xl border pa-4 flex-grow-1',
                  r < 3 ? 'mb-3' : 'mb-0',
                ]"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-skeleton-loader type="chip" width="96" height="24" class="app-skel-cell slm-skel-chip" />
                    <v-skeleton-loader type="chip" width="120" height="24" class="app-skel-cell slm-skel-chip" />
                    <v-skeleton-loader type="chip" width="84" height="20" class="app-skel-cell slm-skel-chip" />
                  </div>
                  <v-skeleton-loader type="chip" width="86" height="22" class="app-skel-cell slm-skel-chip" />
                </div>
                <div class="slm-mv-metrics">
                  <div v-for="m in 4" :key="'slm-sk-m-' + r + '-' + m" class="slm-mv-metric">
                    <v-skeleton-loader type="text" width="56" height="10" class="app-skel-cell mb-1" />
                    <v-skeleton-loader type="text" width="88" height="14" class="app-skel-cell" />
                  </div>
                </div>
              </div>
            </div>
          </div>
        </template>

        <!-- Error State -->
        <v-alert
          v-else-if="loadError"
          type="error"
          variant="tonal"
          rounded="xl"
          density="comfortable"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <span>{{ loadError }}</span>
            <v-btn size="small" color="error" variant="flat" rounded="pill" @click="fetchMovements">
              {{ tLabel('retry', 'Retry') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- Loaded Content -->
        <template v-else>
          <!-- 4-Card Lot KPI Strip -->
          <div class="slm-kpi-grid mb-4">
            <div class="slm-kpi-card rounded-xl border pa-4">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis font-weight-bold text-uppercase">
                  {{ tLabel('lot_entered_qty', 'Entered') }}
                </span>
                <v-icon size="16" color="#00897B">mdi-arrow-down-bold-circle-outline</v-icon>
              </div>
              <div class="text-h6 font-weight-bold tabular-nums" style="color: #00897B;">
                +{{ formatNumber(resolvedLot?.entered_qty || 0) }}
                <span class="text-caption font-weight-medium">{{ unitLabel }}</span>
              </div>
              <div class="text-caption text-medium-emphasis tabular-nums mt-1">
                {{ formatDate(resolvedLot?.entry_date || resolvedLot?.date) }}
              </div>
            </div>

            <div class="slm-kpi-card rounded-xl border pa-4">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis font-weight-bold text-uppercase">
                  {{ tLabel('lot_exited_qty', 'Exited') }}
                </span>
                <v-icon size="16" color="#E65100">mdi-arrow-up-bold-circle-outline</v-icon>
              </div>
              <div class="text-h6 font-weight-bold tabular-nums" style="color: #E65100;">
                -{{ formatNumber(resolvedLot?.exited_qty || 0) }}
                <span class="text-caption font-weight-medium">{{ unitLabel }}</span>
              </div>
              <div class="text-caption text-medium-emphasis tabular-nums mt-1">
                {{ exitCount }} {{ tLabel('lot_exits_count', 'exits') }}
              </div>
            </div>

            <div class="slm-kpi-card rounded-xl border pa-4">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis font-weight-bold text-uppercase">
                  {{ tLabel('lot_remaining_qty', 'Remaining') }}
                </span>
                <span class="text-caption font-weight-bold tabular-nums" style="color: #a21ee5;">
                  {{ fillPct }}%
                </span>
              </div>
              <div class="text-h6 font-weight-bold tabular-nums" style="color: #a21ee5;">
                {{ formatNumber(resolvedLot?.remaining_qty || 0) }}
                <span class="text-caption font-weight-medium">{{ unitLabel }}</span>
              </div>
              <v-progress-linear
                :model-value="fillPct"
                color="#a21ee5"
                height="5"
                rounded
                class="mt-2"
              />
            </div>

            <div class="slm-kpi-card rounded-xl border pa-4">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis font-weight-bold text-uppercase">
                  {{ tLabel('lot_ledger_movements', 'Ledger Rows') }}
                </span>
                <v-icon size="16" color="#a21ee5">mdi-format-list-bulleted</v-icon>
              </div>
              <div class="text-h6 font-weight-bold tabular-nums">
                {{ formatInteger(movements.length) }}
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ tLabel('lot_append_only_badge', 'Immutable Ledger') }}
              </div>
            </div>
          </div>

          <!-- Production Input Lot Links (if processed output lot) -->
          <div
            v-if="inputLotLinks.length > 0"
            class="rounded-xl border pa-3 mb-4 d-flex align-center flex-wrap ga-2"
            style="border-color: rgba(162, 30, 229, 0.28); background: rgba(162, 30, 229, 0.05);"
          >
            <span class="text-caption font-weight-bold d-inline-flex align-center ga-1" style="color: #a21ee5;">
              <v-icon size="15" color="#a21ee5">mdi-source-branch</v-icon>
              {{ tLabel('lot_consumed_input_lots', 'Consumed Input Lots') }}:
            </span>
            <v-chip
              v-for="(link, idx) in inputLotLinks"
              :key="'inp-lot-' + idx"
              size="x-small"
              color="#a21ee5"
              variant="tonal"
              class="font-weight-bold font-mono"
            >
              {{ link.entry_bon || link.bon || ('#' + (link.warehouse_balance_id || link.lot_id || idx)) }}
              <span v-if="link.weight || link.qty" class="ml-1">
                ({{ formatNumber(link.weight || link.qty) }} Kg)
              </span>
            </v-chip>
          </div>

          <!-- Toolbar: Type Filter + Search + CSV Export -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
            <SegmentedPillToggle
              v-model="typeFilter"
              :items="typeFilterItems"
              color="#a21ee5"
              size="small"
            />

            <div class="d-flex align-center flex-wrap ga-2 ml-auto">
              <v-text-field
                v-model="searchQuery"
                variant="outlined"
                density="compact"
                rounded="pill"
                color="#a21ee5"
                prepend-inner-icon="mdi-magnify"
                clearable
                hide-details
                :placeholder="tLabel('lot_search_movements_placeholder', 'Search reference, actor, reason...')"
                style="min-width: 240px;"
              />

              <v-btn
                size="small"
                variant="tonal"
                color="#a21ee5"
                rounded="pill"
                prepend-icon="mdi-file-delimited-outline"
                class="font-weight-bold text-none px-4"
                :disabled="!filteredMovements.length"
                @click="exportCsv"
              >
                {{ tLabel('wh_timeline_export_csv', 'Export CSV') }}
              </v-btn>
            </div>
          </div>

          <!-- Empty State -->
          <div
            v-if="!filteredMovements.length"
            class="rounded-xl border pa-8 text-center text-caption text-medium-emphasis"
          >
            <v-icon size="32" color="#a21ee5" class="mb-2">mdi-timeline-alert-outline</v-icon>
            <div class="text-subtitle-2 font-weight-bold mb-1">
              {{ tLabel('lot_no_movements_found', 'No movements recorded for this lot.') }}
            </div>
          </div>

          <!-- Vertical Append-Only Movement Ledger Timeline -->
          <div v-else class="slm-timeline-feed">
            <div
              v-for="(mv, idx) in filteredMovements"
              :key="mv.id"
              class="slm-step"
            >
              <div class="slm-node-col">
                <div
                  class="slm-node-circle"
                  :style="{ backgroundColor: movementColor(mv) }"
                >
                  <v-icon size="14" color="white">{{ movementIcon(mv) }}</v-icon>
                </div>
                <div v-if="idx < filteredMovements.length - 1" class="slm-node-line" />
              </div>

              <v-card
                elevation="0"
                :class="[
                  'slm-mv-card rounded-xl border pa-4 flex-grow-1',
                  idx < filteredMovements.length - 1 ? 'mb-3' : 'mb-0',
                  { 'slm-mv-card--reversed': mv.is_reversed },
                ]"
              >
                <!-- Header Row -->
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-chip size="small" color="#a21ee5" variant="outlined" class="font-weight-bold tabular-nums">
                      {{ formatDate(mv.movement_date) }}
                    </v-chip>

                    <v-chip
                      size="small"
                      :color="movementColor(mv)"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      <v-icon start size="13">{{ movementIcon(mv) }}</v-icon>
                      {{ movementTypeLabel(mv.movement_type) }}
                    </v-chip>

                    <v-chip
                      v-if="mv.reference_code"
                      size="x-small"
                      color="#546E7A"
                      variant="tonal"
                      class="font-weight-bold font-mono"
                    >
                      <v-icon start size="11">mdi-file-document-outline</v-icon>
                      {{ mv.reference_code }}
                    </v-chip>

                    <v-chip
                      v-if="mv.source_type"
                      size="x-small"
                      :color="srcColor(mv.source_type)"
                      variant="tonal"
                      class="font-weight-semibold"
                    >
                      {{ srcLabel(mv.source_type) }}
                      <span v-if="mv.source_id" class="ml-1 font-mono">#{{ mv.source_id }}</span>
                    </v-chip>

                    <v-chip
                      v-if="mv.is_reversed"
                      size="x-small"
                      color="warning"
                      variant="flat"
                      class="font-weight-bold"
                    >
                      <v-icon start size="11">mdi-undo-variant</v-icon>
                      {{ tLabel('lot_movement_reversed_badge', 'Reversed') }}
                    </v-chip>

                    <v-chip
                      v-if="mv.reversed_movement_id"
                      size="x-small"
                      color="error"
                      variant="tonal"
                      class="font-weight-bold font-mono"
                    >
                      <v-icon start size="11">mdi-backup-restore</v-icon>
                      {{ tLabel('lot_reverses_ref', 'Reverses') }} #{{ mv.reversed_movement_id }}
                    </v-chip>
                  </div>

                  <div class="d-flex align-center ga-2">
                    <span v-if="mv.actor_name" class="text-caption text-medium-emphasis d-inline-flex align-center ga-1">
                      <v-icon size="13" color="#a21ee5">mdi-account-outline</v-icon>
                      {{ mv.actor_name }}
                    </span>

                    <v-btn
                      v-if="canReverse(mv)"
                      size="x-small"
                      variant="tonal"
                      color="error"
                      rounded="pill"
                      prepend-icon="mdi-undo-variant"
                      class="font-weight-bold text-none"
                      @click="toggleReverseForm(mv)"
                    >
                      {{ tLabel('lot_reverse_movement', 'Reverse') }}
                    </v-btn>
                  </div>
                </div>

                <!-- Metrics Row -->
                <div class="slm-mv-metrics">
                  <div class="slm-mv-metric">
                    <span class="slm-mv-metric__lbl">{{ tLabel('lot_delta_qty', 'Delta') }}</span>
                    <span
                      class="slm-mv-metric__val tabular-nums font-weight-bold"
                      :style="{ color: signedQtyOf(mv) >= 0 ? '#00897B' : '#E65100' }"
                    >
                      {{ signedQtyOf(mv) >= 0 ? '+' : '' }}{{ formatNumber(signedQtyOf(mv)) }} {{ unitLabel }}
                    </span>
                  </div>

                  <div class="slm-mv-metric">
                    <span class="slm-mv-metric__lbl">{{ tLabel('lot_balance_after', 'Balance After') }}</span>
                    <span class="slm-mv-metric__val tabular-nums font-weight-bold" style="color: #a21ee5;">
                      {{ formatNumber(balanceAfterOf(mv)) }} {{ unitLabel }}
                    </span>
                  </div>

                  <div v-if="Number(mv.signed_packages) !== 0" class="slm-mv-metric">
                    <span class="slm-mv-metric__lbl">{{ tLabel('boxes', 'Boxes') }}</span>
                    <span class="slm-mv-metric__val tabular-nums font-weight-medium">
                      {{ Number(mv.signed_packages) >= 0 ? '+' : '' }}{{ formatNumber(mv.signed_packages) }}
                    </span>
                  </div>

                  <div v-if="Number(mv.unit_price) > 0" class="slm-mv-metric">
                    <span class="slm-mv-metric__lbl">{{ tLabel('unit_price', 'Unit Price') }}</span>
                    <span class="slm-mv-metric__val tabular-nums">
                      {{ formatNumber(mv.unit_price) }} {{ currency }}
                    </span>
                  </div>

                  <div class="slm-mv-metric">
                    <span class="slm-mv-metric__lbl">{{ tLabel('lot_recorded_at', 'Recorded') }}</span>
                    <span class="slm-mv-metric__val tabular-nums text-medium-emphasis">
                      {{ mv.created_at ? formatDate(mv.created_at) : '-' }}
                    </span>
                  </div>
                </div>

                <!-- Reversal / Adjustment Reason Note -->
                <div
                  v-if="mv.reversal_reason"
                  class="mt-2 pt-2 border-t text-caption d-flex align-center ga-2 text-medium-emphasis"
                >
                  <v-icon size="14" color="#a21ee5">mdi-comment-text-outline</v-icon>
                  <span><strong>{{ tLabel('reason', 'Reason') }}:</strong> {{ mv.reversal_reason }}</span>
                </div>

                <!-- Inline Reverse Movement Form -->
                <v-expand-transition>
                  <div
                    v-if="reversingMovementId === mv.id"
                    class="mt-3 pt-3 border-t slm-reverse-box pa-3 rounded-xl"
                  >
                    <div class="d-flex align-center justify-space-between mb-2">
                      <span class="text-caption font-weight-bold d-inline-flex align-center ga-1" style="color: #DC2626;">
                        <v-icon size="15" color="error">mdi-undo-variant</v-icon>
                        {{ tLabel('lot_reverse_movement_title', 'Append Reversal Movement') }} (#{{ mv.id }})
                      </span>
                      <v-btn icon size="x-small" variant="text" color="grey" @click="cancelReverse">
                        <v-icon size="15">mdi-close</v-icon>
                      </v-btn>
                    </div>

                    <v-alert
                      v-if="reverseError"
                      type="error"
                      variant="tonal"
                      density="compact"
                      rounded="lg"
                      class="mb-2 text-caption"
                    >
                      {{ reverseError }}
                    </v-alert>

                    <v-row dense align="center">
                      <v-col cols="12" sm="7">
                        <v-text-field
                          v-model="reverseReason"
                          :label="tLabel('lot_reversal_reason', 'Reversal Reason') + ' *'"
                          :placeholder="tLabel('lot_reversal_reason_placeholder', 'Explain why this movement is being reversed...')"
                          variant="outlined"
                          density="compact"
                          rounded
                          color="#a21ee5"
                          prepend-inner-icon="mdi-comment-alert-outline"
                          hide-details
                        />
                      </v-col>
                      <v-col cols="12" sm="3">
                        <v-text-field
                          v-model="reverseDate"
                          type="date"
                          :label="tLabel('date', 'Date')"
                          variant="outlined"
                          density="compact"
                          rounded
                          color="#a21ee5"
                          prepend-inner-icon="mdi-calendar"
                          hide-details
                        />
                      </v-col>
                      <v-col cols="12" sm="2" class="d-flex justify-end">
                        <v-btn
                          block
                          color="error"
                          variant="flat"
                          rounded
                          size="small"
                          class="font-weight-bold text-white"
                          :loading="reverseSubmitting"
                          :disabled="!reverseReason.trim()"
                          @click="submitReverse(mv)"
                        >
                          {{ tLabel('confirm', 'Confirm') }}
                        </v-btn>
                      </v-col>
                    </v-row>
                  </div>
                </v-expand-transition>
              </v-card>
            </div>
          </div>
        </template>
      </v-card-text>

      <v-divider />
      <v-card-actions class="px-5 py-3 d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2">
          <v-btn
            v-if="resolvedLot && Number(resolvedLot.remaining_qty) > 0"
            size="small"
            variant="tonal"
            color="#a21ee5"
            rounded="pill"
            prepend-icon="mdi-arrow-up-bold-box-outline"
            class="font-weight-bold text-none"
            @click="$emit('open-action', { mode: 'exit', lot: resolvedLot })"
          >
            {{ tLabel('lot_record_exit', 'Record Exit') }}
          </v-btn>
          <v-btn
            v-if="resolvedLot"
            size="small"
            variant="outlined"
            color="#a21ee5"
            rounded="pill"
            prepend-icon="mdi-tune-variant"
            class="font-weight-bold text-none"
            @click="$emit('open-action', { mode: 'adjustment', lot: resolvedLot })"
          >
            {{ tLabel('lot_record_adjustment', 'Adjustment') }}
          </v-btn>
        </div>

        <v-btn
          size="small"
          variant="tonal"
          color="red-lighten-1"
          rounded="pill"
          class="font-weight-bold text-none px-4"
          @click="dialogOpen = false"
        >
          {{ tLabel('close', 'Close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import moment from 'moment';
import mitt from '@/plugins/mitt';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useWarehouseFormatters } from '@/components/warehouses/composables/useWarehouseFormatters';

defineOptions({ name: 'StockLotMovementsDialog' });

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  lot: {
    type: Object,
    default: null,
  },
  asOfDate: {
    type: String,
    default: null,
  },
  refreshVersion: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['update:modelValue', 'reversed', 'open-action']);

const {
  isDark,
  currency,
  tLabel,
  formatNumber,
  formatInteger,
  formatDate,
  srcLabel,
  srcColor,
  exportRowsToCsv,
} = useWarehouseFormatters();

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
});

const loading = ref(false);
const loadError = ref('');
const loadedLot = ref(null);
const movements = ref([]);
const typeFilter = ref('all');
const searchQuery = ref('');

// Reverse movement state
const reversingMovementId = ref(null);
const reverseReason = ref('');
const reverseDate = ref(moment().format('YYYY-MM-DD'));
const reverseSubmitting = ref(false);
const reverseError = ref('');

let fetchSeq = 0;

const resolvedLot = computed(() => loadedLot.value || props.lot || null);

const lotBonLabel = computed(() => {
  const l = resolvedLot.value;
  if (!l) return '-';
  return l.entry_bon || l.reception_tracking_number || `#${l.id}`;
});

const isPackaging = computed(() => String(resolvedLot.value?.stockable_type || '') === 'PackageType');

const unitLabel = computed(() => {
  if (isPackaging.value) return tLabel('units', 'units');
  return resolvedLot.value?.unit || 'Kg';
});

const inputLotLinks = computed(() => {
  const links = resolvedLot.value?.input_lot_links;
  return Array.isArray(links) ? links : [];
});

const fillPct = computed(() => {
  const entered = Number(resolvedLot.value?.entered_qty || 0);
  const rem = Number(resolvedLot.value?.remaining_qty || 0);
  if (entered <= 0) return 0;
  return Math.max(0, Math.min(100, Math.round((rem / entered) * 100)));
});

const exitCount = computed(() =>
  movements.value.filter((m) => ['sale_exit', 'production_consumption', 'transfer_out'].includes(m.movement_type)).length
);

const typeFilterItems = computed(() => [
  { value: 'all', label: tLabel('all', 'All') },
  { value: 'in', label: tLabel('lot_filter_entries', 'Entries') },
  { value: 'out', label: tLabel('lot_filter_exits', 'Exits') },
  { value: 'other', label: tLabel('lot_filter_adj_rev', 'Adj / Rev') },
]);

function signedQtyOf(mv) {
  return isPackaging.value && Number(mv.signed_packages) !== 0
    ? Number(mv.signed_packages || 0)
    : Number(mv.signed_weight || 0);
}

function balanceAfterOf(mv) {
  return isPackaging.value
    ? Number(mv.balance_after_packages ?? mv.balance_after_weight ?? 0)
    : Number(mv.balance_after_weight ?? 0);
}

function resolutionLabel(status) {
  if (status === 'legacy_duplicate') return tLabel('lot_status_legacy_duplicate', 'Legacy Duplicate');
  if (status === 'unresolved_missing') return tLabel('lot_status_unresolved_missing', 'Missing Bon');
  return tLabel('lot_status_resolved', 'Resolved');
}

function movementTypeLabel(type) {
  const map = {
    entry: tLabel('lot_mv_entry', 'Entry'),
    sale_exit: tLabel('lot_mv_sale_exit', 'Sale Exit'),
    production_consumption: tLabel('lot_mv_production_consumption', 'Production Consumption'),
    transfer_out: tLabel('lot_mv_transfer_out', 'Transfer Out'),
    transfer_in: tLabel('lot_mv_transfer_in', 'Transfer In'),
    adjustment: tLabel('lot_mv_adjustment', 'Adjustment'),
    reversal: tLabel('lot_mv_reversal', 'Reversal'),
  };
  return map[type] || type;
}

function movementColor(mv) {
  const map = {
    entry: '#00897B',
    transfer_in: '#00897B',
    sale_exit: '#4643a0',
    production_consumption: '#E65100',
    transfer_out: '#F9A825',
    adjustment: '#a21ee5',
    reversal: '#DC2626',
  };
  return map[mv?.movement_type] || '#546E7A';
}

function movementIcon(mv) {
  const map = {
    entry: 'mdi-arrow-down-bold',
    transfer_in: 'mdi-swap-horizontal-bold',
    sale_exit: 'mdi-truck-delivery-outline',
    production_consumption: 'mdi-factory',
    transfer_out: 'mdi-swap-horizontal',
    adjustment: 'mdi-tune-variant',
    reversal: 'mdi-undo-variant',
  };
  return map[mv?.movement_type] || 'mdi-circle-small';
}

function canReverse(mv) {
  if (!mv) return false;
  if (mv.is_reversed) return false;
  if (mv.movement_type === 'reversal') return false;
  return true;
}

const filteredMovements = computed(() => {
  const q = String(searchQuery.value || '').trim().toLowerCase();
  return movements.value.filter((mv) => {
    if (typeFilter.value === 'in' && !['entry', 'transfer_in'].includes(mv.movement_type)) {
      return false;
    }
    if (typeFilter.value === 'out' && !['sale_exit', 'production_consumption', 'transfer_out'].includes(mv.movement_type)) {
      return false;
    }
    if (typeFilter.value === 'other' && !['adjustment', 'reversal'].includes(mv.movement_type)) {
      return false;
    }
    if (!q) return true;
    const hay = [
      mv.reference_code,
      mv.actor_name,
      mv.reversal_reason,
      mv.movement_type,
      mv.source_type,
      String(mv.source_id || ''),
      mv.movement_date,
    ]
      .filter(Boolean)
      .join(' ')
      .toLowerCase();
    return hay.includes(q);
  });
});

async function fetchMovements() {
  const lotId = props.lot?.id;
  if (!lotId) return;
  const seq = ++fetchSeq;
  loading.value = true;
  loadError.value = '';

  try {
    const params = {};
    if (props.asOfDate) params.as_of_date = props.asOfDate;
    const res = await axios.get(`/api/stock-lots/${lotId}/movements`, { params });
    if (seq !== fetchSeq) return;
    loadedLot.value = res.data?.lot || props.lot;
    movements.value = Array.isArray(res.data?.movements) ? res.data.movements : [];
  } catch (err) {
    if (seq !== fetchSeq) return;
    console.error('[StockLotMovementsDialog] fetch error:', err);
    loadError.value = err.response?.data?.message || tLabel('lot_movements_load_failed', 'Failed to load movement history');
  } finally {
    if (seq === fetchSeq) {
      loading.value = false;
    }
  }
}

function toggleReverseForm(mv) {
  if (reversingMovementId.value === mv.id) {
    cancelReverse();
    return;
  }
  reversingMovementId.value = mv.id;
  reverseReason.value = '';
  reverseDate.value = moment().format('YYYY-MM-DD');
  reverseError.value = '';
}

function cancelReverse() {
  reversingMovementId.value = null;
  reverseReason.value = '';
  reverseError.value = '';
}

async function submitReverse(mv) {
  if (!reverseReason.value.trim()) return;
  reverseSubmitting.value = true;
  reverseError.value = '';
  try {
    const payload = {
      reason: reverseReason.value.trim(),
      movement_date: reverseDate.value || moment().format('YYYY-MM-DD'),
    };
    const res = await axios.post(`/api/stock-lots/movements/${mv.id}/reverse`, payload);
    const updatedLot = res.data?.lot || loadedLot.value;
    const revMv = res.data?.reversal_movement || null;

    mitt.emit('model-changed', {
      model: 'StockLotMovement',
      action: 'created',
      record_id: Number(revMv?.id || mv.id),
      record_data: revMv || { warehouse_balance_id: updatedLot?.id },
      _local: true,
    });

    cancelReverse();
    await fetchMovements();

    const revRemaining = isPackaging.value
      ? (revMv?.balance_after_packages ?? loadedLot.value?.remaining_qty ?? 0)
      : (revMv?.balance_after_weight ?? loadedLot.value?.remaining_qty ?? updatedLot?.remaining_weight ?? 0);

    emit('reversed', {
      lot: updatedLot,
      reversal_movement: revMv,
      summary: {
        operation: tLabel('lot_mv_reversal', 'Reversal'),
        bon: lotBonLabel.value,
        article: updatedLot?.article_name || resolvedLot.value?.article_name || '',
        qty: `${formatNumber(Math.abs(signedQtyOf(mv)))} ${unitLabel.value}`,
        remaining: `${formatNumber(revRemaining)} ${unitLabel.value}`,
        date: payload.movement_date,
        reference: `#${mv.id}`,
      },
    });
  } catch (err) {
    reverseError.value = err.response?.data?.message || tLabel('lot_reverse_failed', 'Failed to reverse movement');
  } finally {
    reverseSubmitting.value = false;
  }
}

function exportCsv() {
  const headers = [
    tLabel('date', 'Date'),
    tLabel('type', 'Type'),
    tLabel('lot_delta_qty', 'Delta'),
    tLabel('lot_balance_after', 'Balance After'),
    tLabel('reference', 'Reference'),
    tLabel('user', 'Actor'),
    tLabel('reason', 'Reason'),
  ];
  const rows = filteredMovements.value.map((mv) => [
    mv.movement_date || '',
    movementTypeLabel(mv.movement_type),
    signedQtyOf(mv),
    balanceAfterOf(mv),
    mv.reference_code || (mv.source_type ? `${mv.source_type}#${mv.source_id || ''}` : ''),
    mv.actor_name || '',
    mv.reversal_reason || '',
  ]);
  exportRowsToCsv({
    headers,
    rows,
    filename: `lot_movements_${String(lotBonLabel.value).replace(/[^a-zA-Z0-9_-]/g, '_')}.csv`,
  });
}

watch(
  () => [props.modelValue, props.lot?.id, props.asOfDate, props.refreshVersion],
  ([open]) => {
    if (open && props.lot?.id) {
      fetchMovements();
    } else if (!open) {
      cancelReverse();
    }
  },
  { immediate: true }
);
</script>

<style scoped>
.slm-hero-icon {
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

.slm-body {
  max-height: 74vh;
  overflow-y: auto;
}

.slm-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.slm-kpi-card {
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
}

.slm-step {
  display: flex;
  align-items: stretch;
  gap: 12px;
}

.slm-node-col {
  width: 28px;
  display: flex;
  flex-direction: column;
  align-items: center;
  flex-shrink: 0;
}

.slm-node-circle {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  margin-top: 12px;
}

.slm-node-line {
  width: 2px;
  flex: 1;
  background: rgba(var(--v-border-color), var(--v-border-opacity));
  margin: 4px 0;
}

.slm-mv-card {
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
}

.slm-mv-card--reversed {
  opacity: 0.78;
  border-style: dashed;
}

.slm-mv-metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  gap: 10px;
}

.slm-mv-metric {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.slm-mv-metric__lbl {
  font-size: 11px;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-weight: 600;
}

.slm-mv-metric__val {
  font-size: 0.86rem;
}

.slm-reverse-box {
  background: rgba(var(--v-theme-error), 0.05);
  border: 1px solid rgba(var(--v-theme-error), 0.22);
}

.slm-skel-chip :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 100% !important;
  min-height: 0 !important;
  max-height: 100% !important;
  border-radius: 9999px !important;
  margin: 0 !important;
}

.font-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

@media (max-width: 768px) {
  .slm-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
