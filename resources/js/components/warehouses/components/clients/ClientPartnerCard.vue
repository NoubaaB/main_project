<template>
  <v-card
    class="wh-partner-card rounded-2xl border bg-surface overflow-hidden"
    elevation="0"
    :style="{ borderLeft: '4px solid ' + accentColor + ' !important' }"
  >
    <!-- Partner Summary Header (Collapsed by Default) -->
    <div
      class="wh-partner-header pa-3 pa-md-4 d-flex align-center justify-space-between flex-wrap ga-3 cursor-pointer"
      :class="{ 'wh-partner-header-expanded': expanded }"
      @click="emit('toggle')"
    >
      <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
        <v-btn
          icon
          size="x-small"
          variant="text"
          :style="`transform: rotate(${expanded ? 90 : 0}deg); transition: transform 0.2s ease;`"
        >
          <v-icon size="18">mdi-chevron-right</v-icon>
        </v-btn>

        <v-avatar size="38" :color="accentColor" variant="tonal" class="flex-shrink-0">
          <v-icon size="20">{{ partnerIcon }}</v-icon>
        </v-avatar>

        <div class="min-w-0">
          <div class="d-flex align-center ga-2 flex-wrap">
            <span class="text-subtitle-1 font-weight-bold text-high-emphasis text-truncate">
              {{ partner.partner_name || tLabel('unassigned_partner', 'Unassigned') }}
            </span>
            <v-chip size="x-small" :color="accentColor" variant="tonal" class="font-weight-bold">
              {{ partnerTypeLabel }}
            </v-chip>
            <v-chip
              v-if="partner.has_sejour"
              size="x-small"
              color="#00838F"
              variant="outlined"
              class="font-weight-bold"
            >
              <v-icon start size="11">mdi-timer-sand</v-icon>
              {{ tLabel('sejour_active', 'Séjour') }}
            </v-chip>
          </div>
          <div class="text-caption text-medium-emphasis mt-0.5 tabular-nums">
            {{ formatInteger(partner.occupied_chambers_count) }} / {{ formatInteger(partner.chambers_count) }} {{ tLabel('chambers', 'Chambers') }}
            <span v-if="partner.avg_stay_days > 0">
              • {{ tLabel('avg_days_in_stock', 'Avg Stay') }}: {{ formatNumber(partner.avg_stay_days, 1) }} {{ tLabel('days_short', 'd') }}
            </span>
          </div>
        </div>
      </div>

      <!-- Right Custody Metrics Strip -->
      <div class="d-flex align-center ga-3 ga-md-5 flex-wrap ml-auto" @click.stop>
        <div class="text-right">
          <div class="text-caption text-medium-emphasis wh-micro-lbl">{{ tLabel('boxes', 'Boxes') }}</div>
          <div class="font-weight-bold text-body-2 tabular-nums" style="color: #6D4C41;">
            {{ formatInteger(partner.total_boxes) }}
          </div>
        </div>

        <div class="text-right">
          <div class="text-caption text-medium-emphasis wh-micro-lbl">{{ tLabel('weight', 'Weight') }}</div>
          <div class="font-weight-bold text-subtitle-2 tabular-nums" style="color: #00897B;">
            {{ formatWeight(partner.total_weight) }}
          </div>
        </div>

        <div v-if="Number(partner.total_sejour_amount || 0) > 0 || partner.has_sejour" class="text-right">
          <div class="text-caption text-medium-emphasis wh-micro-lbl">{{ tLabel('sejour_amount', 'Séjour') }}</div>
          <div class="font-weight-bold text-body-2 tabular-nums" style="color: #00838F;">
            {{ formatCurrency(partner.total_sejour_amount) }}
          </div>
        </div>

        <div v-if="Number(partner.total_manipulation_fee || 0) > 0" class="text-right">
          <div class="text-caption text-medium-emphasis wh-micro-lbl">{{ tLabel('manipulation_fees', 'Manipulation') }}</div>
          <div class="font-weight-bold text-body-2 tabular-nums" style="color: #E65100;">
            {{ formatCurrency(partner.total_manipulation_fee) }}
          </div>
        </div>

        <v-btn
          size="x-small"
          variant="tonal"
          :color="accentColor"
          rounded="pill"
          class="text-none font-weight-bold"
          @click="emit('toggle')"
        >
          {{ expanded ? tLabel('collapse', 'Hide Chambers') : tLabel('view_chambers', 'Chambers') }}
        </v-btn>
      </div>
    </div>

    <!-- Lazy-Expanded ChamberMatrixTree (Zero-work until user clicks partner) -->
    <div v-if="expanded" class="wh-partner-body border-t pa-3">
      <ChamberMatrixTree
        :chambers="partner.chambers || []"
        :total-weight="Number(partner.total_weight || 0)"
        :density="density"
        :accent-color="accentColor"
        :show-wap="false"
        :show-sejour="true"
        :valuation-date="valuationDate"
        :valuation-mode="valuationMode"
        :search="search"
        :auto-fetch-species="true"
        :empty-text="tLabel('no_chambers_assigned', 'No chambers assigned to this partner.')"
        @view-lot="(p) => emit('view-lot', p)"
        @quick-transfer="(p) => emit('quick-transfer', p)"
        @open-traceability-tab="(p) => emit('open-traceability-tab', p)"
      />
    </div>
  </v-card>
</template>

<script setup>
import { computed, defineAsyncComponent } from 'vue';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';

defineOptions({ name: 'ClientPartnerCard' });

const ChamberMatrixTree = defineAsyncComponent(() => import('../company/ChamberMatrixTree.vue'));

const props = defineProps({
  partner: {
    type: Object,
    required: true,
  },
  expanded: {
    type: Boolean,
    default: false,
  },
  valuationDate: {
    type: String,
    default: '',
  },
  valuationMode: {
    type: String,
    default: 'auto',
  },
  search: {
    type: String,
    default: '',
  },
  density: {
    type: String,
    default: 'spacious',
  },
});

const emit = defineEmits(['toggle', 'view-lot', 'quick-transfer', 'open-traceability-tab']);

const { tLabel, formatNumber, formatInteger, formatWeight, formatCurrency } = useWarehouseFormatters();

const accentColor = computed(() => {
  if (props.partner?.partner_type === 'supplier') return '#E65100';
  if (props.partner?.partner_type === 'unassigned') return '#546E7A';
  return '#00838F';
});

const partnerIcon = computed(() => {
  if (props.partner?.partner_type === 'supplier') return 'mdi-truck-delivery-outline';
  if (props.partner?.partner_type === 'unassigned') return 'mdi-help-circle-outline';
  return 'mdi-account-tie-outline';
});

const partnerTypeLabel = computed(() => {
  if (props.partner?.partner_type === 'supplier') return tLabel('supplier', 'Supplier');
  if (props.partner?.partner_type === 'unassigned') return tLabel('unassigned_partner', 'Unassigned');
  return tLabel('client', 'Client');
});
</script>

<style scoped>
.wh-partner-header {
  transition: background 0.15s ease;
}
.wh-partner-header:hover {
  background: rgba(0, 131, 143, 0.04);
}
.wh-partner-header-expanded {
  background: rgba(0, 131, 143, 0.03);
}
.wh-partner-body {
  background: rgba(var(--v-theme-on-surface), 0.015);
}
.wh-micro-lbl {
  font-size: 10px !important;
  line-height: 1.1;
  text-transform: uppercase;
}
</style>
