<template>
  <WarehouseWorkspaceSkeleton v-if="loading" variant="kpi-strip" :count="4" class="mb-3" />
  <v-row v-else dense class="mb-3">
    <!-- Card 1: Client Custody Partners & Cold Chambers -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-client-kpi border h-100" elevation="0" style="border-top: 3px solid #00838F !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(0, 131, 143, 0.12);">
              <v-icon color="#00838F" size="22">mdi-account-group-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">
                {{ tLabel('clients_and_chambers', 'Clients & Chambers') }}
              </div>
              <div class="wh-kpi-val tabular-nums" style="color: #00838F;">
                {{ formatInteger(summary.active_partners_count) }}
                <span class="wh-unit">/ {{ formatInteger(summary.partners_count) }} {{ tLabel('partners', 'Partners') }}</span>
              </div>
            </div>
          </div>
          <v-chip size="x-small" color="#00838F" variant="tonal" class="font-weight-bold flex-shrink-0 tabular-nums">
            {{ occupancyPct }}%
          </v-chip>
        </div>

        <v-progress-linear
          :model-value="occupancyPct"
          color="#00838F"
          height="6"
          rounded
          class="mb-2"
        />

        <div class="d-flex align-center justify-space-between flex-wrap ga-1 text-caption" style="font-size: 11px !important;">
          <span class="font-weight-bold tabular-nums" style="color: #00838F;">
            {{ formatInteger(summary.occupied_chambers_count) }} / {{ formatInteger(summary.chambers_count) }} {{ tLabel('chambers', 'Chambers') }}
          </span>
          <span class="text-medium-emphasis">
            {{ tLabel('occupied_chambers_short', 'active') }}
          </span>
        </div>
      </v-card>
    </v-col>

    <!-- Card 2: Client Tonnage & Boxes -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-client-kpi border h-100" elevation="0" style="border-top: 3px solid #00897B !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(0, 137, 123, 0.12);">
              <v-icon color="#00897B" size="22">mdi-weight-kilogram</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">
                {{ tLabel('client_tonnage_boxes', 'Client Tonnage & Boxes') }}
              </div>
              <div class="wh-kpi-val tabular-nums" style="color: #00897B;">
                {{ formatNumber(summary.total_weight) }} <span class="wh-unit">Kg</span>
              </div>
            </div>
          </div>
          <v-chip size="x-small" color="#6D4C41" variant="tonal" class="font-weight-bold flex-shrink-0 tabular-nums">
            {{ formatInteger(summary.total_boxes) }} {{ tLabel('boxes', 'Boxes') }}
          </v-chip>
        </div>

        <v-progress-linear
          :model-value="summary.total_weight > 0 ? 100 : 0"
          color="#00897B"
          height="6"
          rounded
          class="mb-2"
        />

        <div class="d-flex align-center justify-space-between flex-wrap ga-1 text-caption" style="font-size: 11px !important;">
          <span class="text-medium-emphasis">{{ tLabel('stock_value', 'Custody Value') }}:</span>
          <span class="font-weight-bold tabular-nums" style="color: #E65100;">
            {{ formatCurrency(summary.total_valuation) }}
          </span>
        </div>
      </v-card>
    </v-col>

    <!-- Card 3: Accrued Séjour & Manipulation -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-client-kpi border h-100" elevation="0" style="border-top: 3px solid #E65100 !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(230, 81, 0, 0.12);">
              <v-icon color="#E65100" size="22">mdi-timer-sand</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">
                {{ tLabel('accrued_sejour_and_fees', 'Accrued Séjour & Fees') }}
              </div>
              <div class="wh-kpi-val tabular-nums" style="color: #E65100;">
                {{ formatCurrency(summary.total_sejour_amount) }}
              </div>
            </div>
          </div>
          <v-chip size="x-small" color="#1565C0" variant="tonal" class="font-weight-bold flex-shrink-0 tabular-nums">
            {{ formatNumber(summary.avg_stay_days, 1) }} {{ tLabel('days_short', 'd') }} {{ tLabel('avg_short', 'avg') }}
          </v-chip>
        </div>

        <v-progress-linear
          :model-value="summary.total_sejour_amount > 0 ? 100 : 0"
          color="#E65100"
          height="6"
          rounded
          class="mb-2"
        />

        <div class="d-flex align-center justify-space-between flex-wrap ga-1 text-caption" style="font-size: 11px !important;">
          <span class="text-medium-emphasis">{{ tLabel('manipulation_fees', 'Manipulation') }}:</span>
          <span class="font-weight-bold tabular-nums" style="color: #00838F;">
            {{ formatCurrency(summary.total_manipulation_fee) }}
          </span>
        </div>
      </v-card>
    </v-col>

    <!-- Card 4: Billing / Storage Invoices CTA -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-client-kpi border h-100 d-flex flex-column justify-space-between" elevation="0" style="border-top: 3px solid #a21ee5 !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(162, 30, 229, 0.12);">
              <v-icon color="#a21ee5" size="22">mdi-receipt-text-check-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">
                {{ tLabel('billing_readiness', 'Storage Billing') }}
              </div>
              <div class="wh-kpi-val tabular-nums" style="color: #a21ee5;">
                {{ formatCurrency(totalBillableAccrued) }}
              </div>
            </div>
          </div>
        </div>

        <div class="d-flex align-center justify-space-between flex-wrap ga-1.5 mt-1">
          <v-btn
            size="small"
            color="#00838F"
            variant="flat"
            rounded="pill"
            class="text-white text-none font-weight-bold flex-grow-1"
            @click="emit('open-invoices')"
          >
            <v-icon start size="15">mdi-receipt-text-outline</v-icon>
            {{ tLabel('storage_invoices', 'Storage Invoices') }}
          </v-btn>
          <v-btn
            icon
            size="x-small"
            variant="tonal"
            color="#a21ee5"
            :title="tLabel('sejour_config', 'Séjour Config')"
            @click="emit('open-sejour-config')"
          >
            <v-icon size="16">mdi-cog-outline</v-icon>
          </v-btn>
        </div>
      </v-card>
    </v-col>
  </v-row>
</template>

<script setup>
import { computed } from 'vue';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';

defineOptions({ name: 'ClientCustodyKpiStrip' });

const props = defineProps({
  loading: {
    type: Boolean,
    default: false,
  },
  summary: {
    type: Object,
    default: () => ({
      partners_count: 0,
      active_partners_count: 0,
      chambers_count: 0,
      occupied_chambers_count: 0,
      total_weight: 0,
      total_boxes: 0,
      total_valuation: 0,
      total_sejour_amount: 0,
      total_manipulation_fee: 0,
      avg_stay_days: 0,
    }),
  },
});

const emit = defineEmits(['open-invoices', 'open-sejour-config']);

const { tLabel, formatNumber, formatInteger, formatCurrency } = useWarehouseFormatters();

const occupancyPct = computed(() => {
  const total = Number(props.summary?.chambers_count || 0);
  const occupied = Number(props.summary?.occupied_chambers_count || 0);
  if (total <= 0) return 0;
  return Math.min(100, Math.round((occupied / total) * 100));
});

const totalBillableAccrued = computed(
  () => Number(props.summary?.total_sejour_amount || 0) + Number(props.summary?.total_manipulation_fee || 0)
);
</script>

<style scoped>
.wh-client-kpi {
  background: rgb(var(--v-theme-surface));
  border-radius: 16px;
  border-color: rgba(0, 131, 143, 0.2) !important;
  padding: 14px 16px;
  min-height: 118px;
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.wh-client-kpi:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 22px rgba(0, 131, 143, 0.1);
}
.wh-kpi-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.wh-kpi-label {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.78;
}
.wh-kpi-val {
  font-size: 1.2rem;
  font-weight: 800;
  line-height: 1.2;
}
.wh-kpi-val .wh-unit {
  font-size: 0.76rem;
  font-weight: 600;
  opacity: 0.85;
}
</style>
