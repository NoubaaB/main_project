<template>
  <div class="wh-company-workspace">
    <!-- Company KPI Strip (4 WAP & Stock Cards with Zero-CLS Skeleton) -->
    <CompanyKpiStrip
      :loading="loading && !loadedOnce"
      :kpis="companyKpis"
      :valuation-mode-meta="valuationModeMeta"
      @open-wap-config="router.push({ name: 'fish_management' })"
      @toggle-fefo="showFefoDrawer = !showFefoDrawer"
    />

    <!-- Filter & WAP Rule Mode Toolbar (AddCharge style) -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <v-col cols="12" sm="6" md="4" lg="3">
          <v-text-field
            v-model="searchInput"
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-magnify"
            :label="tLabel('search_chambers_species_lots', 'Search chamber, species, tracking no...')"
            @update:modelValue="onSearchInput"
          />
        </v-col>

        <v-col cols="12" sm="6" md="4" lg="3">
          <v-autocomplete
            :model-value="filters.selectedWarehouseIds.value"
            :items="companyChamberOptions"
            item-title="name"
            item-value="id"
            :label="tLabel('chambers', 'Company Chambers')"
            multiple
            chips
            closable-chips
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-snowflake"
            @update:modelValue="onCompanyChambersChange"
          />
        </v-col>

        <v-col cols="12" sm="6" md="4" lg="2">
          <v-select
            :model-value="filters.stockTypeCategory.value"
            :items="categoryOptions"
            item-title="title"
            item-value="value"
            :label="tLabel('article_category', 'Category')"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-shape-outline"
            @update:modelValue="onCategoryChange"
          />
        </v-col>

        <!-- WAP Rule Mode Switcher (Lives exclusively on Company Stock) -->
        <v-col cols="12" sm="6" md="6" lg="4">
          <v-select
            :model-value="filters.valuationMode.value"
            :items="valuationModeOptions"
            item-title="title"
            item-value="value"
            :label="tLabel('valuation_rule_mode', 'WAP Rule Mode')"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-calculator-variant-outline"
            @update:modelValue="onValuationModeChange"
          >
            <template #item="{ props: itemProps, item }">
              <v-list-item v-bind="itemProps" rounded="lg">
                <template #prepend>
                  <v-icon :icon="item.raw.icon" :color="item.raw.color" size="18" class="mr-2" />
                </template>
                <v-list-item-subtitle class="text-caption">{{ item.raw.subtitle }}</v-list-item-subtitle>
              </v-list-item>
            </template>
          </v-select>
        </v-col>
      </v-row>

      <!-- Action & Legend Strip -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3 pt-2.5 border-t">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            size="small"
            :variant="showFefoDrawer ? 'flat' : 'tonal'"
            color="error"
            rounded="lg"
            prepend-icon="mdi-alert-octagon-outline"
            class="font-weight-bold"
            @click="showFefoDrawer = !showFefoDrawer"
          >
            {{ tLabel('fefo_priority_feed', 'FEFO Alerts') }} ({{ companyFefoAlerts.length }})
          </v-btn>

          <v-btn
            size="small"
            :variant="showEmballageStrip ? 'tonal' : 'outlined'"
            color="#6D4C41"
            rounded="lg"
            prepend-icon="mdi-package-variant-closed"
            class="font-weight-bold"
            @click="showEmballageStrip = !showEmballageStrip"
          >
            {{ tLabel('cartons', 'Packaging') }} #993 ({{ emballages.length }})
          </v-btn>

          <v-btn
            size="small"
            variant="tonal"
            color="#a21ee5"
            rounded="lg"
            :prepend-icon="allExpanded ? 'mdi-collapse-all-outline' : 'mdi-expand-all-outline'"
            class="font-weight-bold"
            @click="toggleExpandAll"
          >
            {{ allExpanded ? tLabel('collapse_all_chambers', 'Collapse All') : tLabel('expand_all_chambers', 'Expand All') }}
          </v-btn>
        </div>

        <!-- FEFO Legend -->
        <div class="d-flex align-center ga-1.5 flex-wrap">
          <span class="text-caption font-weight-bold text-medium-emphasis">FEFO:</span>
          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-medium">
            <span class="wh-legend-dot mr-1" style="background: #00897B;" /> {{ tLabel('age_fresh_legend', '< 30d (Fresh)') }}
          </v-chip>
          <v-chip size="x-small" color="#1E88E5" variant="tonal" class="font-weight-medium">
            <span class="wh-legend-dot mr-1" style="background: #1E88E5;" /> {{ tLabel('age_medium_legend', '30-90d (Medium)') }}
          </v-chip>
          <v-chip size="x-small" color="#FB8C00" variant="tonal" class="font-weight-medium">
            <span class="wh-legend-dot mr-1" style="background: #FB8C00;" /> {{ tLabel('age_mature_legend', '90-180d (Mature)') }}
          </v-chip>
          <v-chip size="x-small" color="#DC2626" variant="tonal" class="font-weight-medium">
            <span class="wh-legend-dot mr-1" style="background: #DC2626;" /> {{ tLabel('age_aged_legend', '> 180d (Priority)') }}
          </v-chip>
        </div>
      </div>
    </v-card>

    <!-- Collapsible FEFO Priority Alerts Drawer -->
    <v-card
      v-if="showFefoDrawer && companyFefoAlerts.length"
      class="pa-3 rounded-2xl border wh-fefo-alert-card mb-3"
      elevation="0"
    >
      <div class="d-flex align-center justify-space-between mb-2">
        <div class="d-flex align-center ga-2">
          <v-icon size="20" color="error">mdi-alert-circle-outline</v-icon>
          <span class="font-weight-bold text-subtitle-2 text-error text-uppercase">
            {{ tLabel('fefo_priority_feed', 'FEFO Priority Alerts') }}
          </span>
          <v-chip size="x-small" color="error" variant="flat" class="font-weight-bold text-white">
            {{ companyFefoAlerts.length }} {{ tLabel('fefo_alerts_count', 'priority lots') }}
          </v-chip>
        </div>
        <v-btn size="x-small" variant="text" icon @click="showFefoDrawer = false">
          <v-icon size="14">mdi-close</v-icon>
        </v-btn>
      </div>
      <div class="wh-fefo-scroll">
        <v-table density="compact" class="wh-fefo-table border rounded-xl">
          <thead>
            <tr>
              <th class="text-left font-weight-bold text-caption text-uppercase">{{ tLabel('lot_number', 'Tracking No.') }}</th>
              <th class="text-left font-weight-bold text-caption text-uppercase">{{ tLabel('age_fefo', 'Age / FEFO') }}</th>
              <th class="text-left font-weight-bold text-caption text-uppercase">{{ tLabel('warehouse', 'Chamber') }}</th>
              <th class="text-left font-weight-bold text-caption text-uppercase">{{ tLabel('article_type_name', 'Species & Article') }}</th>
              <th class="text-left font-weight-bold text-caption text-uppercase">{{ tLabel('supplier', 'Supplier') }}</th>
              <th class="text-right font-weight-bold text-caption text-uppercase">{{ tLabel('boxes', 'Boxes') }}</th>
              <th class="text-right font-weight-bold text-caption text-uppercase">{{ tLabel('remaining_weight_label', 'Weight (Kg)') }}</th>
              <th class="text-right font-weight-bold text-caption text-uppercase">{{ tLabel('valuation', 'Value') }} ({{ currency }})</th>
              <th class="text-center font-weight-bold text-caption text-uppercase" style="width: 136px;">{{ tLabel('actions', 'Actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="alert in companyFefoAlerts.slice(0, 12)" :key="alert.id" class="wh-fefo-row">
              <td class="font-weight-bold text-caption" style="color: #a21ee5;">{{ alert.reception_tracking_number }}</td>
              <td>
                <v-chip size="x-small" :color="alert.is_critical ? 'error' : 'warning'" variant="flat" class="font-weight-bold text-white">
                  {{ alert.storage_age_days }}{{ tLabel('days_short', 'd') }} • {{ alert.is_critical ? tLabel('critical_tag', 'CRITICAL') : `90-180${tLabel('days_short', 'd')}` }}
                </v-chip>
              </td>
              <td class="font-weight-medium text-caption">{{ alert.chamber_name }}</td>
              <td class="font-weight-bold text-caption">{{ alert.species_name }}</td>
              <td class="text-caption text-medium-emphasis">{{ alert.supplier_name }}</td>
              <td class="text-right font-weight-bold text-caption">{{ formatNumber(alert.package_count) }}</td>
              <td class="text-right font-weight-bold text-caption" style="color: #00897B;">{{ formatNumber(alert.remaining_weight) }} Kg</td>
              <td class="text-right font-weight-bold text-caption" style="color: #E65100;">{{ formatNumber(alert.total_price) }} {{ currency }}</td>
              <td class="text-center">
                <div class="d-flex align-center justify-center ga-1">
                  <v-btn
                    icon
                    size="x-small"
                    variant="tonal"
                    color="#1E88E5"
                    :title="tLabel('view_details', 'View Details')"
                    @click="emit('view-lot', { lot: alert, chamber: { id: alert.chamber_id, name: alert.chamber_name }, spec: { name: alert.species_name } })"
                  >
                    <v-icon size="14">mdi-eye-outline</v-icon>
                  </v-btn>
                  <v-btn
                    icon
                    size="x-small"
                    variant="tonal"
                    color="#a21ee5"
                    :title="tLabel('transfer', 'Transfer')"
                    @click="emit('quick-transfer', { lot: alert, chamber: { id: alert.chamber_id, name: alert.chamber_name }, spec: { name: alert.species_name, stockable_id: alert.stockable_id, stockable_type: alert.stockable_type, package_type_id: alert.package_type_id } })"
                  >
                    <v-icon size="14">mdi-swap-horizontal</v-icon>
                  </v-btn>
                </div>
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>
    </v-card>

    <!-- Collapsible Packaging & Consumables Strip (#993) -->
    <v-card
      v-if="showEmballageStrip && emballages.length"
      class="pa-3 rounded-2xl border wh-emballage-strip mb-3"
      elevation="0"
    >
      <div class="d-flex align-center justify-space-between mb-2">
        <div class="d-flex align-center ga-2">
          <v-icon size="18" color="#6D4C41">mdi-package-variant-closed</v-icon>
          <span class="font-weight-bold text-subtitle-2">{{ tLabel('stock_emballages_title', 'Packaging & Consumables Stock') }}</span>
          <span class="text-caption text-medium-emphasis d-none d-sm-inline">
            ({{ tLabel('stock_emballages_desc', 'Boxes, Plastic, Straps, Film, Pallets') }})
          </span>
        </div>
        <v-btn size="x-small" variant="text" icon @click="showEmballageStrip = false">
          <v-icon size="14">mdi-close</v-icon>
        </v-btn>
      </div>
      <v-row dense>
        <v-col
          v-for="(emb, idx) in emballages"
          :key="idx"
          cols="12"
          sm="6"
          md="4"
          lg="2"
          class="flex-grow-1"
        >
          <div class="wh-emballage-card border rounded-xl pa-2.5 d-flex align-center ga-3">
            <div
              class="wh-emballage-icon-box rounded-lg d-flex align-center justify-center"
              :style="{ background: getEmballageColor(emb.name) + '18', color: getEmballageColor(emb.name) }"
            >
              <v-icon size="22" :color="getEmballageColor(emb.name)">{{ getEmballageIcon(emb.name) }}</v-icon>
            </div>
            <div class="flex-grow-1 min-w-0">
              <div class="text-caption font-weight-bold text-truncate" :style="{ color: getEmballageColor(emb.name) }">
                {{ emb.name }}
              </div>
              <div class="font-weight-bold text-subtitle-1">{{ formatNumber(emb.total_quantity) }}</div>
              <div class="text-caption text-medium-emphasis text-truncate" style="font-size: 11px !important;">
                {{ emb.unit }}
              </div>
            </div>
          </div>
        </v-col>
      </v-row>
    </v-card>

    <!-- Chamber Matrix Tree with Lazy Lot Expansion -->
    <WarehouseWorkspaceSkeleton v-if="loading && !loadedOnce" variant="chamber-list" :count="5" />
    <ChamberMatrixTree
      v-else
      ref="matrixTreeRef"
      :chambers="filteredChambers"
      :total-weight="companyKpis.total_weight"
      :density="filters.tableDensity.value"
      accent-color="#a21ee5"
      :show-wap="true"
      :show-sejour="true"
      :valuation-date="filters.activeValuationDate.value"
      :valuation-mode="filters.valuationMode.value"
      :search="debouncedSearch"
      :auto-fetch-species="false"
      @view-lot="(p) => emit('view-lot', p)"
      @quick-transfer="(p) => emit('quick-transfer', p)"
      @open-traceability-tab="(lot) => emit('open-traceability-tab', lot)"
      @filter-supplier="onFilterBySupplier"
    />
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { gqlGetHierarchicalStock, isCancelError } from '@/services/warehouseGraphql';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import { normalizeStockType } from '@/utils/warehouseSelectHelper';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import CompanyKpiStrip from './CompanyKpiStrip.vue';
import ChamberMatrixTree from './ChamberMatrixTree.vue';

defineOptions({ name: 'CompanyStockWorkspace' });

const emit = defineEmits(['view-lot', 'quick-transfer', 'open-traceability-tab', 'print', 'export']);

const router = useRouter();
const sync = useWarehouseSync();
const filters = useWarehouseFilters();
const {
  tLabel,
  formatNumber,
  currency,
  getEmballageIcon,
  getEmballageColor,
  getWapBadgeMeta,
  getSejourBadgeMeta,
  exportRowsToXlsx,
} = useWarehouseFormatters();

const loading = ref(false);
const loadedOnce = ref(false);
const searchInput = ref('');
const debouncedSearch = ref('');
const showFefoDrawer = ref(false);
const showEmballageStrip = ref(true);
const allExpanded = ref(false);
const matrixTreeRef = ref(null);

const hierarchicalData = ref({
  summary: {},
  fefo_alerts: [],
  chambers: [],
  emballages: [],
});

const companyChamberOptions = computed(() => sync.companyWarehouses.value);

const categoryOptions = computed(() => [
  { title: tLabel('all_stocks', 'All Categories'), value: 'all' },
  { title: tLabel('frozen_fish_stock', 'Frozen Fish'), value: 'fish' },
  { title: tLabel('guano_stock', 'Guano & Meal'), value: 'guano' },
  { title: tLabel('packaging_stock', 'Packaging'), value: 'emballage' },
]);

const valuationModeOptions = computed(() => [
  {
    value: 'auto',
    title: tLabel('valuation_mode_auto', 'Auto (Active on Date)'),
    subtitle: tLabel('valuation_mode_auto_desc', 'Active WAP rules on selected date'),
    icon: 'mdi-auto-fix',
    color: '#a21ee5',
  },
  {
    value: 'ongoing',
    title: tLabel('valuation_mode_ongoing', 'Ongoing Only (En cours)'),
    subtitle: tLabel('valuation_mode_ongoing_desc', 'Only open-ended ongoing WAP rules'),
    icon: 'mdi-infinity',
    color: '#00897B',
  },
  {
    value: 'dated',
    title: tLabel('valuation_mode_dated', 'Dated Range Only'),
    subtitle: tLabel('valuation_mode_dated_desc', 'Only fixed start/end date WAP rules'),
    icon: 'mdi-calendar-range',
    color: '#1E88E5',
  },
  {
    value: 'historical',
    title: tLabel('valuation_mode_historical', 'Historical Cost'),
    subtitle: tLabel('valuation_mode_historical_desc', 'Original reception/production cost'),
    icon: 'mdi-history',
    color: '#546E7A',
  },
]);

const valuationModeMeta = computed(() =>
  valuationModeOptions.value.find((m) => m.value === filters.valuationMode.value) || valuationModeOptions.value[0]
);

const filteredChambers = computed(() => {
  let list = (hierarchicalData.value?.chambers || []).filter(
    (c) => normalizeStockType(c.stock_type) === 'company'
  );
  if (filters.selectedWarehouseIds.value.length) {
    const allowed = new Set(filters.selectedWarehouseIds.value.map(Number));
    const filtered = list.filter((c) => allowed.has(Number(c.id)));
    if (filtered.length || list.some((c) => allowed.has(Number(c.id)))) {
      list = filtered;
    }
  }
  return list;
});

const companyFefoAlerts = computed(() =>
  (hierarchicalData.value?.fefo_alerts || []).filter((a) => normalizeStockType(a.stock_type) === 'company')
);

const emballages = computed(() => hierarchicalData.value?.emballages || []);

const companyKpis = computed(() => {
  const s = hierarchicalData.value?.summary || {};
  const chs = filteredChambers.value;
  const totalConfigured = companyChamberOptions.value.length || chs.length || 13;
  const occupied = chs.filter((c) => Number(c.total_weight || 0) > 0).length || Number(s.company_chambers_count || 0);
  const totalWeight = Number(s.company_weight ?? s.total_weight ?? 0);
  const totalCap = chs.reduce((sum, c) => sum + (Number(c.max_capacity_kg) || 0), 0)
    || companyChamberOptions.value.reduce((sum, w) => sum + (Number(w.capacity) || 0), 0);
  const capPct = totalCap > 0 ? Math.min(100, Math.round((totalWeight / totalCap) * 1000) / 10) : 0;
  const lotsCount = chs.reduce((sum, c) => sum + (Number(c.lots_count) || 0), 0);

  return {
    occupied_chambers: occupied,
    total_chambers: totalConfigured,
    capacity_pct: capPct,
    species_count: Number(s.species_count || 0),
    lots_count: lotsCount,
    total_weight: totalWeight,
    total_boxes: Number(s.company_boxes ?? s.total_boxes ?? 0),
    company_valuation: Number(s.company_valuation ?? s.total_valuation ?? 0),
    company_historical_valuation: Number(s.company_historical_valuation ?? 0),
    company_valuation_delta: Number(s.company_valuation_delta ?? 0),
    wap_configured_pct: Number(s.wap_configured_pct || 0),
    historical_fallback_pct: Number(s.historical_fallback_pct || 0),
    sejour_amount: Number(s.company_sejour_amount ?? s.total_sejour_amount ?? 0),
    avg_stay_days: Number(s.avg_stay_days || 0),
    aged_lots_count: companyFefoAlerts.value.length || Number(s.aged_lots_count || 0),
    sejour_chambers_count: chs.filter((c) => c.has_sejour).length,
  };
});

async function fetchCompanyStock({ silent = false } = {}) {
  if (!silent) loading.value = true;
  const signal = filters.getAbortSignal('company_stock');
  try {
    await sync.ensureWarehousesLoaded(false);
    const companyIds = new Set(sync.companyWarehouses.value.map((w) => Number(w.id)));
    const selectedCompanyIds = filters.selectedWarehouseIds.value.filter((id) => companyIds.has(Number(id)));

    const data = await gqlGetHierarchicalStock({
      date: filters.activeValuationDate.value,
      valuation_mode: filters.valuationMode.value,
      stock_regime: 'company',
      stock_type: filters.stockTypeCategory.value,
      warehouse_ids: selectedCompanyIds.length ? selectedCompanyIds : null,
      search: debouncedSearch.value || '',
      include_lots: false,
      signal,
    });

    if (data) {
      hierarchicalData.value = data;
      const sum = data.summary || {};
      const coWeight = Number(sum.company_weight ?? sum.total_weight ?? 0);
      const coSej = Number(sum.company_sejour_amount ?? 0);
      filters.setHeroStats({
        company_chambers_count: companyChamberOptions.value.length || Number(sum.company_chambers_count || 0),
        third_party_chambers_count: sync.thirdPartyWarehouses.value.length || filters.heroStats.third_party_chambers_count,
        company_weight: coWeight,
        company_valuation: Number(sum.company_valuation ?? sum.total_valuation ?? 0),
        company_sejour_amount: coSej,
      });
      loadedOnce.value = true;
    }
  } catch (err) {
    if (isCancelError(err)) return;
    console.error('[CompanyStockWorkspace] fetch error:', err);
    sync.triggerSummarySnackbar({
      title: tLabel('error', 'Error'),
      message: err?.response?.data?.message || err?.message || tLabel('error_loading_data', 'Unable to load company stock.'),
      color: 'error',
      icon: 'mdi-alert-circle',
    });
  } finally {
    loading.value = false;
  }
}

const triggerDebouncedSearch = filters.createDebouncedFn('company_search', (val) => {
  debouncedSearch.value = val ? String(val).trim() : '';
  fetchCompanyStock();
}, 300);

function onSearchInput(val) {
  triggerDebouncedSearch(val);
}

function onFilterBySupplier(supplierName) {
  searchInput.value = supplierName || '';
  debouncedSearch.value = supplierName || '';
  fetchCompanyStock();
}

function onCompanyChambersChange(ids) {
  filters.setSelectedWarehouseIds(ids);
  sync.markAllOtherWorkspacesStale('company');
  fetchCompanyStock();
}

function onCategoryChange(cat) {
  filters.setStockTypeCategory(cat);
  sync.markAllOtherWorkspacesStale('company');
  fetchCompanyStock();
}

function onValuationModeChange(mode) {
  filters.setValuationMode(mode);
  sync.markAllOtherWorkspacesStale('company');
  const meta = valuationModeOptions.value.find((m) => m.value === filters.valuationMode.value);
  sync.triggerSummarySnackbar({
    title: tLabel('valuation_rule_mode', 'WAP Rule Mode'),
    message: `${meta?.title || filters.valuationMode.value}`,
    color: meta?.color || '#a21ee5',
    icon: meta?.icon || 'mdi-calculator-variant-outline',
  });
  fetchCompanyStock();
}

function toggleExpandAll() {
  allExpanded.value = !allExpanded.value;
  if (allExpanded.value) {
    matrixTreeRef.value?.expandAllChambers();
  } else {
    matrixTreeRef.value?.collapseAllChambers();
  }
}

async function exportCompanyStock() {
  const signal = filters.getAbortSignal('company_export');
  try {
    const full = await gqlGetHierarchicalStock({
      date: filters.activeValuationDate.value,
      valuation_mode: filters.valuationMode.value,
      stock_regime: 'company',
      stock_type: filters.stockTypeCategory.value,
      search: debouncedSearch.value || '',
      include_lots: true,
      signal,
    });
    const rows = [];
    (full?.chambers || []).forEach((c) => {
      const sejMeta = getSejourBadgeMeta(c);
      (c.species || []).forEach((s) => {
        (s.lots || []).forEach((l) => {
          rows.push({
            [tLabel('cold_chamber', 'Cold Chamber')]: c.name || '',
            [tLabel('chamber_number', 'Chamber No.')]: c.num_chambre || '',
            [tLabel('sejour_system', 'Séjour')]: sejMeta.label,
            [tLabel('species_article', 'Species / Article')]: s.name || '',
            [tLabel('conditioning', 'Conditioning')]: s.package_name || '',
            [tLabel('lot_number', 'Tracking No.')]: l.reception_tracking_number || '',
            [tLabel('entry_date', 'Entry Date')]: l.date || '',
            [tLabel('age_days', 'Age (Days)')]: l.storage_age_days ?? '',
            [tLabel('supplier', 'Supplier')]: l.supplier_name || '-',
            [tLabel('package_count', 'Boxes')]: l.package_count ?? 0,
            [tLabel('remaining_weight_label', 'Remaining Weight (Kg)')]: l.remaining_weight ?? 0,
            [tLabel('configured_wap_label', 'WAP')]: l.configured_wap ?? l.unit_price ?? 0,
            [tLabel('valuation_rule_mode', 'WAP Rule')]: getWapBadgeMeta(l).label,
            [tLabel('valuation', `Valuation (${currency.value})`)]: l.total_price ?? 0,
          });
        });
      });
    });

    await exportRowsToXlsx({
      data: rows,
      sheetName: 'Company_Stock',
      filename: `Company_Stock_${filters.activeValuationDate.value}.xlsx`,
    });
    sync.triggerSummarySnackbar({
      title: tLabel('export_success', 'Excel Export Generated'),
      message: `${rows.length} ${tLabel('records', 'rows')}`,
      color: '#00897B',
      icon: 'mdi-file-excel',
    });
  } catch (err) {
    if (isCancelError(err)) return;
    console.error('[CompanyStockWorkspace] export error:', err);
  }
}

watch(
  () => filters.activeValuationDate.value,
  () => {
    fetchCompanyStock();
  }
);

sync.registerWorkspaceRefresh('company', async ({ silent } = {}) => {
  await fetchCompanyStock({ silent: Boolean(silent) });
  matrixTreeRef.value?.invalidateLotsCache();
});

onMounted(() => {
  fetchCompanyStock();
});

defineExpose({
  refresh: fetchCompanyStock,
  exportCompanyStock,
});
</script>

<style scoped>
.wh-legend-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}
.wh-fefo-alert-card {
  background: rgba(220, 38, 38, 0.03);
  border-color: rgba(220, 38, 38, 0.28) !important;
}
.wh-fefo-scroll {
  overflow-x: auto;
}
.wh-fefo-table {
  background: rgb(var(--v-theme-surface)) !important;
  min-width: 780px;
}
.wh-fefo-table th {
  background: rgba(220, 38, 38, 0.06) !important;
  color: #DC2626 !important;
  font-size: 11px !important;
}
.wh-fefo-row:hover {
  background: rgba(220, 38, 38, 0.04) !important;
}
.wh-emballage-strip {
  background: rgba(109, 76, 65, 0.03);
  border-color: rgba(109, 76, 65, 0.24) !important;
}
.wh-emballage-card {
  background: rgb(var(--v-theme-surface));
  transition: transform 0.18s ease, box-shadow 0.18s ease;
}
.wh-emballage-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(109, 76, 65, 0.12);
}
.wh-emballage-icon-box {
  width: 40px;
  height: 40px;
  flex-shrink: 0;
}
</style>
