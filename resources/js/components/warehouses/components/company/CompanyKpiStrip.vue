<template>
  <WarehouseWorkspaceSkeleton v-if="loading" variant="kpi-strip" :count="4" class="mb-3" />
  <v-row v-else dense class="mb-3">
    <!-- Card 1: Company Cold Chambers & Capacity -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-exec-kpi border h-100" elevation="0" style="border-top: 3px solid #a21ee5 !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(162, 30, 229, 0.12);">
              <v-icon color="#a21ee5" size="22">mdi-factory</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">{{ tLabel('company_chambers', 'Company Chambers') }}</div>
              <div class="wh-kpi-val" style="color: #a21ee5;">
                {{ kpis.occupied_chambers }}
                <span class="wh-unit">/ {{ kpis.total_chambers }} {{ tLabel('chambers', 'Chambers') }}</span>
              </div>
            </div>
          </div>
          <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold flex-shrink-0">
            {{ kpis.capacity_pct }}%
          </v-chip>
        </div>

        <v-progress-linear
          :model-value="kpis.capacity_pct"
          color="#a21ee5"
          height="6"
          rounded
          class="mb-2"
        />

        <div class="d-flex align-center justify-space-between flex-wrap ga-1.5 text-caption" style="font-size: 11px !important;">
          <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold">
            {{ kpis.species_count }} {{ tLabel('species', 'Species') }}
          </v-chip>
          <span class="text-medium-emphasis font-weight-medium">
            {{ formatInteger(kpis.lots_count) }} {{ tLabel('lots', 'Lots') }}
          </span>
        </div>
      </v-card>
    </v-col>

    <!-- Card 2: Physical Company Stock -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-exec-kpi border h-100" elevation="0" style="border-top: 3px solid #00897B !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(0, 137, 123, 0.12);">
              <v-icon color="#00897B" size="22">mdi-weight-kilogram</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">{{ tLabel('physical_stock', 'Physical Stock') }}</div>
              <div class="wh-kpi-val" style="color: #00897B;">
                {{ formatNumber(kpis.total_weight) }} <span class="wh-unit">Kg</span>
              </div>
            </div>
          </div>
          <v-chip size="x-small" color="#6D4C41" variant="tonal" class="font-weight-bold flex-shrink-0">
            {{ formatNumber(kpis.total_boxes) }} {{ tLabel('boxes', 'Boxes') }}
          </v-chip>
        </div>

        <v-progress-linear
          :model-value="kpis.total_weight > 0 ? 100 : 0"
          color="#00897B"
          height="6"
          rounded
          class="mb-2"
        />

        <div class="d-flex align-center justify-space-between flex-wrap ga-1 text-caption" style="font-size: 11px !important;">
          <span class="font-weight-bold" style="color: #00897B;">
            {{ tLabel('company_stock', 'Company Stock') }}
          </span>
          <span class="text-medium-emphasis">
            {{ kpis.occupied_chambers }} {{ tLabel('occupied_chambers_short', 'active') }}
          </span>
        </div>
      </v-card>
    </v-col>

    <!-- Card 3: Article-Type WAP Valuation -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-exec-kpi border h-100" elevation="0" style="border-top: 3px solid #E65100 !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(230, 81, 0, 0.12);">
              <v-icon color="#E65100" size="22">mdi-cash-multiple</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">{{ tLabel('company_stock_valuation', 'Company WAP Valuation') }}</div>
              <div class="wh-kpi-val" style="color: #E65100;">
                {{ formatNumber(kpis.company_valuation) }} <span class="wh-unit">{{ currency }}</span>
              </div>
            </div>
          </div>
          <v-chip
            size="x-small"
            :color="valuationModeMeta?.color || '#a21ee5'"
            variant="tonal"
            class="font-weight-bold flex-shrink-0"
          >
            {{ kpis.wap_configured_pct }}% {{ tLabel('wap', 'WAP') }}
          </v-chip>
        </div>

        <v-progress-linear
          :model-value="kpis.wap_configured_pct"
          color="#00897B"
          bg-color="#546E7A"
          height="6"
          rounded
          class="mb-2"
        />

        <div class="d-flex align-center justify-space-between flex-wrap ga-1 text-caption" style="font-size: 11px !important;">
          <span class="font-weight-bold" style="color: #00897B;">
            {{ kpis.wap_configured_pct }}% {{ tLabel('configured_wap_short', 'WAP Config.') }}
          </span>
          <span class="text-medium-emphasis">
            {{ kpis.historical_fallback_pct }}% {{ tLabel('historical', 'Historical') }}
          </span>
          <v-btn
            size="x-small"
            variant="text"
            color="#a21ee5"
            class="px-1 font-weight-bold ml-auto"
            @click="emit('open-wap-config')"
          >
            {{ tLabel('wap_config', 'WAP Config') }}
          </v-btn>
        </div>
      </v-card>
    </v-col>

    <!-- Card 4: Company Séjour & FEFO Priority -->
    <v-col cols="12" sm="6" lg="3">
      <v-card class="wh-exec-kpi border h-100" elevation="0" style="border-top: 3px solid #00838F !important;">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2.5 min-w-0">
            <div class="wh-kpi-icon" style="background: rgba(0, 131, 143, 0.12);">
              <v-icon color="#00838F" size="22">mdi-timer-sand</v-icon>
            </div>
            <div class="min-w-0">
              <div class="wh-kpi-label text-truncate">{{ tLabel('company_sejour', 'Company Séjour & FEFO') }}</div>
              <div class="wh-kpi-val" style="color: #00838F;">
                {{ formatNumber(kpis.sejour_amount) }} <span class="wh-unit">{{ currency }}</span>
              </div>
            </div>
          </div>
          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold flex-shrink-0">
            {{ kpis.avg_stay_days }} {{ tLabel('days_short', 'd') }} {{ tLabel('avg_short', 'avg') }}
          </v-chip>
        </div>

        <div class="d-flex align-center justify-space-between flex-wrap ga-1.5 mt-3">
          <v-chip
            size="x-small"
            :color="kpis.aged_lots_count > 0 ? 'error' : '#00897B'"
            variant="tonal"
            class="cursor-pointer font-weight-bold"
            @click="emit('toggle-fefo')"
          >
            <v-icon start size="12">mdi-alert-octagon-outline</v-icon>
            {{ kpis.aged_lots_count }} {{ tLabel('fefo_alerts_count', 'FEFO priority') }}
          </v-chip>
          <span class="text-caption text-medium-emphasis font-weight-medium" style="font-size: 11px !important;">
            {{ kpis.sejour_chambers_count }} {{ tLabel('sejour_active_chambers', 'Séjour ch.') }}
          </span>
        </div>
      </v-card>
    </v-col>
  </v-row>
</template>

<script setup>
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';

defineOptions({ name: 'CompanyKpiStrip' });

defineProps({
  loading: {
    type: Boolean,
    default: false,
  },
  kpis: {
    type: Object,
    default: () => ({
      occupied_chambers: 0,
      total_chambers: 0,
      capacity_pct: 0,
      species_count: 0,
      lots_count: 0,
      total_weight: 0,
      total_boxes: 0,
      company_valuation: 0,
      company_historical_valuation: 0,
      company_valuation_delta: 0,
      wap_configured_pct: 0,
      historical_fallback_pct: 0,
      sejour_amount: 0,
      avg_stay_days: 0,
      aged_lots_count: 0,
      sejour_chambers_count: 0,
    }),
  },
  valuationModeMeta: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits(['open-wap-config', 'toggle-fefo']);

const { tLabel, formatNumber, formatInteger, currency } = useWarehouseFormatters();
</script>

<style scoped>
.wh-exec-kpi {
  background: rgb(var(--v-theme-surface));
  border-radius: 16px;
  border-color: rgba(162, 30, 229, 0.16) !important;
  padding: 14px 16px;
  min-height: 118px;
  transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
}
.wh-exec-kpi:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 22px rgba(162, 30, 229, 0.1);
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
  font-size: 1.24rem;
  font-weight: 800;
  line-height: 1.2;
  letter-spacing: -0.01em;
}
.wh-kpi-val .wh-unit {
  font-size: 0.78rem;
  font-weight: 600;
  opacity: 0.85;
}
</style>
