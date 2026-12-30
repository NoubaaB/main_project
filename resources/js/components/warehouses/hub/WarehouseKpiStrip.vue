<template>
  <div :class="['wh-kpi-strip mb-0', { 'wh-dark-root': isDark }]">
    <!-- Loading Skeleton State (Zero CLS, 4-row parity, light/dark adaptive .skel-bone shimmer) -->
    <v-row v-if="loading" dense>
      <v-col v-for="(accent, idx) in skeletonAccents" :key="'wh-kpi-skel-' + idx" cols="12" sm="6" lg="3">
        <v-card
          class="wh-kpi-card wh-kpi-card--skel border h-100 rounded-xl pa-4 pa-md-5"
          elevation="0"
          :style="{ borderTop: `3px solid ${accent} !important` }"
        >
          <div class="d-flex align-center justify-space-between ga-2">
            <div class="d-flex align-center ga-3 wh-kpi-head-left">
              <div class="skel-bone skel-icon flex-shrink-0"></div>
              <div class="skel-bone skel-label flex-grow-1"></div>
            </div>
            <div class="skel-bone skel-pill flex-shrink-0"></div>
          </div>

          <div class="skel-bone skel-val"></div>

          <div class="skel-bone skel-bar"></div>

          <div class="d-flex align-center justify-space-between ga-2">
            <div class="skel-bone skel-sub-left"></div>
            <div class="skel-bone skel-sub-right"></div>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Loaded 4 KPI Cards -->
    <v-row v-else dense>
      <!-- 1. Remaining Stock -->
      <v-col cols="12" sm="6" lg="3">
        <v-card
          class="wh-kpi-card border h-100 rounded-xl pa-4 pa-md-5"
          elevation="0"
          style="border-top: 3px solid #00897B !important;"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3 wh-kpi-head-left">
              <div class="wh-kpi-icon-box" style="background: rgba(0, 137, 123, 0.13);">
                <v-icon color="#00897B" size="21">
                  {{ scope === 'packaging' ? 'mdi-package-variant-closed' : 'mdi-weight-kilogram' }}
                </v-icon>
              </div>
              <div class="wh-kpi-title">
                {{ tLabel('wh_remaining_stock', 'Remaining Stock') }}
              </div>
            </div>
            <v-chip
              size="x-small"
              color="#6D4C41"
              variant="tonal"
              class="font-weight-bold flex-shrink-0 tabular-nums"
            >
              {{ formatInteger(safeKpis.total_remaining_boxes) }} {{ tLabel('boxes', 'Boxes') }}
            </v-chip>
          </div>

          <div class="wh-kpi-value tabular-nums" style="color: #00897B;">
            {{ formattedRemainingQty }}
            <span class="wh-kpi-unit">{{ displayUnit }}</span>
          </div>

          <v-progress-linear
            :model-value="stockRetentionPct"
            color="#00897B"
            height="5"
            rounded
          />

          <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption wh-kpi-footer">
            <span class="font-weight-bold" style="color: #00897B;">
              {{ tLabel('wh_stock_in', 'Stock In') }}: {{ formattedStockIn }} {{ displayUnit }}
            </span>
            <span class="text-medium-emphasis tabular-nums">
              {{ stockRetentionPct }}%
            </span>
          </div>
        </v-card>
      </v-col>

      <!-- 2. Total Valuation & Avg WAP -->
      <v-col cols="12" sm="6" lg="3">
        <v-card
          class="wh-kpi-card border h-100 rounded-xl pa-4 pa-md-5"
          elevation="0"
          style="border-top: 3px solid #a21ee5 !important;"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3 wh-kpi-head-left">
              <div class="wh-kpi-icon-box" style="background: rgba(162, 30, 229, 0.13);">
                <v-icon color="#a21ee5" size="21">mdi-cash-multiple</v-icon>
              </div>
              <div class="wh-kpi-title">
                {{ tLabel('wh_total_valuation', 'Total Valuation') }}
              </div>
            </div>
            <v-chip
              size="x-small"
              color="#a21ee5"
              variant="tonal"
              class="font-weight-bold flex-shrink-0 tabular-nums"
            >
              {{ tLabel('wh_wap_price', 'WAP') }}
            </v-chip>
          </div>

          <div class="wh-kpi-value tabular-nums" style="color: #a21ee5;">
            {{ formatNumber(safeKpis.total_valuation) }}
            <span class="wh-kpi-unit">{{ currency }}</span>
          </div>

          <v-progress-linear
            :model-value="safeKpis.total_valuation > 0 ? 100 : 0"
            color="#a21ee5"
            height="5"
            rounded
          />

          <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption wh-kpi-footer">
            <span class="text-medium-emphasis">
              {{ tLabel('wh_wap_price', 'Avg WAP') }}:
            </span>
            <span class="font-weight-bold tabular-nums" style="color: #a21ee5;">
              {{ formatNumber(safeKpis.weighted_avg_wap) }} {{ currency }}/{{ displayUnit }}
            </span>
          </div>
        </v-card>
      </v-col>

      <!-- 3. Period In / Out Flow -->
      <v-col cols="12" sm="6" lg="3">
        <v-card
          class="wh-kpi-card border h-100 rounded-xl pa-4 pa-md-5"
          elevation="0"
          style="border-top: 3px solid #E65100 !important;"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3 wh-kpi-head-left">
              <div class="wh-kpi-icon-box" style="background: rgba(230, 81, 0, 0.13);">
                <v-icon color="#E65100" size="21">mdi-swap-vertical-bold</v-icon>
              </div>
              <div class="wh-kpi-title">
                {{ tLabel('wh_period_flow', 'Period In / Out Flow') }}
              </div>
            </div>
            <v-chip
              size="x-small"
              :color="netFlowQty >= 0 ? '#00897B' : '#E65100'"
              variant="tonal"
              class="font-weight-bold flex-shrink-0"
            >
              {{ tLabel('wh_net_flow', 'Net') }}
            </v-chip>
          </div>

          <div
            class="wh-kpi-value tabular-nums"
            :style="{ color: netFlowQty >= 0 ? '#00897B' : '#D32F2F' }"
          >
            {{ netFlowQty >= 0 ? '+' : '' }}{{ formatQty(netFlowQty) }}
            <span class="wh-kpi-unit">{{ displayUnit }}</span>
          </div>

          <v-progress-linear
            :model-value="flowOutRatioPct"
            color="#E65100"
            bg-color="#00897B"
            height="5"
            rounded
          />

          <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption wh-kpi-footer">
            <span class="font-weight-bold tabular-nums" style="color: #00897B;">
              +{{ formattedStockIn }} {{ tLabel('wh_stock_in', 'In') }}
            </span>
            <span class="font-weight-bold tabular-nums" style="color: #E65100;">
              -{{ formattedStockOut }} {{ tLabel('wh_stock_out', 'Out') }}
            </span>
          </div>
        </v-card>
      </v-col>

      <!-- 4. Active Lots & Chambers (+ Séjour if > 0) -->
      <v-col cols="12" sm="6" lg="3">
        <v-card
          class="wh-kpi-card border h-100 rounded-xl pa-4 pa-md-5"
          elevation="0"
          style="border-top: 3px solid #9742f5 !important;"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3 wh-kpi-head-left">
              <div class="wh-kpi-icon-box" style="background: rgba(151, 66, 245, 0.13);">
                <v-icon color="#9742f5" size="21">mdi-warehouse</v-icon>
              </div>
              <div class="wh-kpi-title">
                {{ tLabel('wh_active_balances', 'Active Lots & Chambers') }}
              </div>
            </div>
            <v-chip
              size="x-small"
              color="#9742f5"
              variant="tonal"
              class="font-weight-bold flex-shrink-0 tabular-nums"
            >
              {{ formatInteger(safeKpis.active_balances_count) }} {{ tLabel('wh_balances_count', 'Lots') }}
            </v-chip>
          </div>

          <div class="wh-kpi-value tabular-nums" style="color: #9742f5;">
            {{ formatInteger(safeKpis.active_chambers_count) }}
            <span class="wh-kpi-unit">{{ tLabel('wh_chambers_count', 'Chambers') }}</span>
          </div>

          <v-progress-linear
            :model-value="safeKpis.active_balances_count > 0 ? 100 : 0"
            color="#9742f5"
            height="5"
            rounded
          />

          <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption wh-kpi-footer">
            <template v-if="Number(safeKpis.total_sejour_amount) > 0">
              <span class="text-medium-emphasis">{{ tLabel('wh_sejour_fees', 'Séjour Fees') }}:</span>
              <span class="font-weight-bold tabular-nums" style="color: #00838F;">
                {{ formatNumber(safeKpis.total_sejour_amount) }} {{ currency }}
              </span>
            </template>
            <template v-else>
              <span class="text-medium-emphasis">{{ tLabel('wh_balances_count', 'Balances') }}:</span>
              <span class="font-weight-bold tabular-nums" style="color: #9742f5;">
                {{ formatInteger(safeKpis.active_balances_count) }}
              </span>
            </template>
          </div>
        </v-card>
      </v-col>
    </v-row>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useWarehouseFormatters } from '../composables/useWarehouseFormatters';

defineOptions({ name: 'WarehouseKpiStrip' });

const props = defineProps({
  scope: {
    type: String,
    default: 'company',
  },
  kpis: {
    type: Object,
    default: () => ({}),
  },
  unit: {
    type: String,
    default: 'Kg',
  },
  loading: {
    type: Boolean,
    default: false,
  },
});

const { tLabel, formatNumber, formatInteger, currency, isDark } = useWarehouseFormatters();

const skeletonAccents = ['#00897B', '#a21ee5', '#E65100', '#9742f5'];

const safeKpis = computed(() => ({
  total_remaining_qty: Number(props.kpis?.total_remaining_qty || 0),
  total_remaining_boxes: Number(props.kpis?.total_remaining_boxes || 0),
  total_stock_in_qty: Number(props.kpis?.total_stock_in_qty || 0),
  total_stock_out_qty: Number(props.kpis?.total_stock_out_qty || 0),
  total_valuation: Number(props.kpis?.total_valuation || 0),
  weighted_avg_wap: Number(props.kpis?.weighted_avg_wap || 0),
  active_balances_count: Number(props.kpis?.active_balances_count || 0),
  active_chambers_count: Number(props.kpis?.active_chambers_count || 0),
  total_sejour_amount: Number(props.kpis?.total_sejour_amount || 0),
}));

const isUnits = computed(() => props.unit === 'units' || props.scope === 'packaging');

const displayUnit = computed(() =>
  isUnits.value ? tLabel('wh_units_label', 'units') : 'Kg'
);

function formatQty(val) {
  return isUnits.value ? formatInteger(val) : formatNumber(val);
}

const formattedRemainingQty = computed(() => formatQty(safeKpis.value.total_remaining_qty));
const formattedStockIn = computed(() => formatQty(safeKpis.value.total_stock_in_qty));
const formattedStockOut = computed(() => formatQty(safeKpis.value.total_stock_out_qty));

const netFlowQty = computed(
  () => safeKpis.value.total_stock_in_qty - safeKpis.value.total_stock_out_qty
);

const stockRetentionPct = computed(() => {
  const inQty = safeKpis.value.total_stock_in_qty;
  const rem = safeKpis.value.total_remaining_qty;
  if (inQty <= 0) return rem > 0 ? 100 : 0;
  return Math.max(0, Math.min(100, Math.round((rem / inQty) * 100)));
});

const flowOutRatioPct = computed(() => {
  const total = safeKpis.value.total_stock_in_qty + safeKpis.value.total_stock_out_qty;
  if (total <= 0) return 0;
  return Math.round((safeKpis.value.total_stock_out_qty / total) * 100);
});
</script>

<style scoped>
.wh-kpi-card {
  background: rgb(var(--v-theme-surface));
  border-radius: 18px !important;
  display: flex;
  flex-direction: column;
  gap: 10px;
  transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
}
.wh-kpi-card:hover:not(.wh-kpi-card--skel) {
  transform: translateY(-2px);
  box-shadow: 0 8px 24px -8px rgba(15, 23, 42, 0.14) !important;
}
.wh-dark-root .wh-kpi-card:hover:not(.wh-kpi-card--skel) {
  box-shadow: 0 8px 24px -8px rgba(0, 0, 0, 0.45) !important;
}

.wh-kpi-icon-box {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.wh-kpi-head-left {
  flex: 1 1 130px;
  min-width: 0;
}

.wh-kpi-title {
  min-width: 0;
  white-space: normal;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.76;
  line-height: 1.25;
}

.wh-kpi-value {
  font-size: clamp(1.02rem, 1.4vw, 1.35rem);
  font-weight: 800;
  line-height: 1.2;
  white-space: nowrap;
}

.wh-kpi-unit {
  font-size: 0.75rem;
  font-weight: 600;
  opacity: 0.8;
}

.wh-kpi-footer {
  font-size: 11.5px !important;
  line-height: 1.3;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

/* Theme-Adaptive .skel-bone Shimmer (vue-skeleton-loader pattern) */
.skel-bone {
  position: relative;
  overflow: hidden;
  border-radius: 8px;
  background: rgba(15, 23, 42, 0.08);
}
.wh-dark-root .skel-bone {
  background: rgba(255, 255, 255, 0.08);
}
.skel-bone::after {
  content: '';
  position: absolute;
  inset: 0;
  transform: translateX(-100%);
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.45), transparent);
  animation: whSkelShimmer 1.4s infinite;
}
.wh-dark-root .skel-bone::after {
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.1), transparent);
}
@keyframes whSkelShimmer {
  100% {
    transform: translateX(100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .skel-bone::after {
    animation: none !important;
  }
}

.skel-icon {
  width: 36px;
  height: 36px;
  border-radius: 10px;
}
.skel-label {
  max-width: 112px;
  height: 12px;
}
.skel-val {
  width: 68%;
  height: 24px;
}
.skel-pill {
  width: 56px;
  height: 20px;
  border-radius: 9999px;
}
.skel-bar {
  width: 100%;
  height: 5px;
  border-radius: 9999px;
}
.skel-sub-left {
  width: 46%;
  height: 12px;
}
.skel-sub-right {
  width: 24%;
  height: 12px;
}
</style>
