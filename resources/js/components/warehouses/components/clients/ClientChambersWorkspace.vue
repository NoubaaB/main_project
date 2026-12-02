<template>
  <div class="wh-client-chambers-workspace">
    <!-- 4-Card Client Custody & Séjour KPI Strip -->
    <ClientCustodyKpiStrip
      :loading="loading && !loadedOnce"
      :summary="summary"
      @open-invoices="router.push({ name: 'storage_invoices' })"
      @open-sejour-config="router.push({ name: 'warehouse_management' })"
    />

    <!-- Partner-First AddCharge Filter & Sort Toolbar (#00838F Sous-Traitance accent) -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <v-col cols="12" sm="6" lg="4">
          <v-text-field
            v-model="searchInput"
            density="compact"
            variant="outlined"
            rounded
            clearable
            hide-details
            color="#00838F"
            prepend-inner-icon="mdi-magnify"
            :label="tLabel('search_client_or_chamber', 'Search client partner or chamber...')"
            @update:modelValue="onSearchInput"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="3">
          <v-select
            v-model="statusFilter"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#00838F"
            prepend-inner-icon="mdi-filter-variant"
            :label="tLabel('status', 'Status')"
            @update:modelValue="onStatusOrSortChange"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="3">
          <v-select
            v-model="sortOption"
            :items="sortOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#00838F"
            prepend-inner-icon="mdi-sort"
            :label="tLabel('sort_by', 'Sort By')"
            @update:modelValue="onStatusOrSortChange"
          />
        </v-col>

        <v-col cols="12" sm="6" lg="2" class="d-flex justify-end ga-1.5">
          <v-btn
            size="small"
            variant="tonal"
            color="#00838F"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="collapseAllPartners"
          >
            <v-icon start size="16">mdi-chevron-double-up</v-icon>
            {{ tLabel('collapse_all', 'Collapse') }}
          </v-btn>
        </v-col>
      </v-row>
    </v-card>

    <!-- Zero-CLS Partner Accordion Skeleton -->
    <WarehouseWorkspaceSkeleton
      v-if="loading && !loadedOnce"
      variant="partner-list"
      :count="5"
      class="mb-3"
    />

    <!-- Error State -->
    <v-alert v-else-if="loadError" type="error" variant="tonal" rounded="xl" class="mb-3">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" @click="fetchPartners">
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Empty State -->
    <v-card v-else-if="!partners.length" class="text-center py-10 rounded-2xl border bg-surface" elevation="0">
      <v-icon size="46" color="#00838F">mdi-account-search-outline</v-icon>
      <div class="text-subtitle-1 font-weight-bold mt-2">
        {{ tLabel('no_client_chambers_found', 'No client partners match this filter') }}
      </div>
      <div class="text-caption text-medium-emphasis mt-1">
        {{ tLabel('try_adjusting_filters', 'Switch to All Partners or clear search to view inactive chambers.') }}
      </div>
      <v-btn
        v-if="statusFilter !== 'all' || searchInput"
        size="small"
        variant="tonal"
        color="#00838F"
        rounded="pill"
        class="mt-3 text-none font-weight-bold"
        @click="resetFilters"
      >
        {{ tLabel('all_partners', 'Show All Partners') }}
      </v-btn>
    </v-card>

    <!-- Paginated Collapsed-by-Default Partner Accordion Directory -->
    <div v-else class="d-flex flex-column ga-3">
      <ClientPartnerCard
        v-for="partner in partners"
        :key="partner.partner_key"
        :partner="partner"
        :expanded="Boolean(expandedPartners[partner.partner_key])"
        :valuation-date="filters.activeValuationDate.value"
        :valuation-mode="filters.valuationMode.value"
        :search="searchInput || ''"
        :density="filters.tableDensity.value"
        @toggle="togglePartner(partner.partner_key)"
        @view-lot="(p) => emit('view-lot', p)"
        @quick-transfer="(p) => emit('quick-transfer', p)"
        @open-traceability-tab="(p) => emit('open-traceability-tab', p)"
      />

      <!-- Server Pagination Footer -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 pt-2">
        <span class="text-caption text-medium-emphasis tabular-nums">
          {{ meta.total }} {{ tLabel('partners', 'Partners') }}
          <v-progress-circular v-if="loading" indeterminate size="14" width="2" color="#00838F" class="ml-2" />
        </span>

        <v-pagination
          v-model="currentPage"
          :length="meta.last_page || 1"
          :total-visible="5"
          density="compact"
          active-color="#00838F"
          @update:modelValue="onPageChange"
        />
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import axios from 'axios';
import ClientCustodyKpiStrip from './ClientCustodyKpiStrip.vue';
import ClientPartnerCard from './ClientPartnerCard.vue';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import { gqlGetPartnerChambersSummary, isCancelError } from '@/services/warehouseGraphql';

defineOptions({ name: 'ClientChambersWorkspace' });

const emit = defineEmits([
  'view-lot',
  'quick-transfer',
  'open-traceability-tab',
  'print',
  'export',
]);

const router = useRouter();
const filters = useWarehouseFilters();
const sync = useWarehouseSync();
const { tLabel } = useWarehouseFormatters();

const loading = ref(false);
const loadedOnce = ref(false);
const loadError = ref('');

const summary = ref({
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
});
const partners = ref([]);
const meta = ref({ total: 0, page: 1, per_page: 12, last_page: 1 });

const searchInput = ref('');
const statusFilter = ref('occupied'); // 'occupied' | 'all' | 'sejour_active'
const sortOption = ref('weight_desc'); // 'weight_desc' | 'sejour_desc' | 'name_asc'
const currentPage = ref(1);
const perPage = 12;

// Collapsed by default: NEVER auto-expand 53 groups!
const expandedPartners = ref({});

const statusOptions = computed(() => [
  { value: 'occupied', title: tLabel('occupied_only', 'Occupied Only') },
  { value: 'all', title: tLabel('all_partners', 'All Partners') },
  { value: 'sejour_active', title: tLabel('sejour_active', 'Séjour Active') },
]);

const sortOptions = computed(() => [
  { value: 'weight_desc', title: tLabel('sort_by_weight', 'Weight ↓') },
  { value: 'sejour_desc', title: tLabel('sort_by_sejour', 'Séjour ↓') },
  { value: 'name_asc', title: tLabel('sort_by_name', 'Name A-Z') },
]);

function togglePartner(key) {
  expandedPartners.value = {
    ...expandedPartners.value,
    [key]: !expandedPartners.value[key],
  };
}

function collapseAllPartners() {
  expandedPartners.value = {};
}

function resolveSortParams() {
  if (sortOption.value === 'sejour_desc') return { sort_by: 'sejour', sort_dir: 'desc' };
  if (sortOption.value === 'name_asc') return { sort_by: 'name', sort_dir: 'asc' };
  return { sort_by: 'weight', sort_dir: 'desc' };
}

async function fetchPartners() {
  const signal = filters.getAbortSignal('client_chambers_summary');
  loading.value = true;
  loadError.value = '';
  const { sort_by, sort_dir } = resolveSortParams();

  const params = {
    date: filters.activeValuationDate.value,
    valuation_mode: filters.valuationMode.value,
    search: (searchInput.value && String(searchInput.value).trim()) || null,
    status: statusFilter.value,
    partner_id: filters.selectedClientId.value || filters.selectedSupplierId.value || null,
    partner_type: filters.selectedClientId.value
      ? 'client'
      : (filters.selectedSupplierId.value ? 'supplier' : null),
    page: currentPage.value,
    per_page: perPage,
  };

  try {
    let res;
    if (sortOption.value === 'weight_desc') {
      res = await gqlGetPartnerChambersSummary({ ...params, signal });
    } else {
      // Pass server sort_by/sort_dir directly so pagination stays sorted across pages
      const restResp = await axios.get('/api/warehouses/partner-chambers-summary', {
        params: { ...params, sort_by, sort_dir },
        signal,
      });
      res = restResp.data;
    }

    summary.value = res?.summary || summary.value;
    partners.value = res?.partners || [];
    meta.value = res?.meta || { total: partners.value.length, page: currentPage.value, per_page: perPage, last_page: 1 };

    const s = res?.summary || {};
    const thirdPartyWeight = Number(s.total_weight || 0);
    const clientSej = Number(s.total_sejour_amount || 0);
    filters.setHeroStats({
      third_party_chambers_count: Number(s.chambers_count || sync.thirdPartyWarehouses.value.length || filters.heroStats.third_party_chambers_count || 0),
      third_party_weight: thirdPartyWeight,
      third_party_valuation: Number(s.total_valuation || 0),
      client_sejour_amount: clientSej,
      total_weight: Number(filters.heroStats.company_weight || 0) + thirdPartyWeight,
      total_sejour_amount: Number(filters.heroStats.company_sejour_amount || 0) + clientSej,
    });

    loadedOnce.value = true;
    // Keep all cards collapsed on fresh load/page switch
    expandedPartners.value = {};
  } catch (err) {
    if (isCancelError(err)) return;
    loadError.value = err?.response?.data?.message || err?.message || tLabel('error_loading_data', 'Unable to load client chambers');
  } finally {
    loading.value = false;
  }
}

const debouncedSearch = filters.createDebouncedFn('client_chambers_search', () => {
  currentPage.value = 1;
  fetchPartners();
}, 300);

function onSearchInput() {
  debouncedSearch();
}

function onStatusOrSortChange() {
  currentPage.value = 1;
  fetchPartners();
}

function onPageChange() {
  fetchPartners();
}

function resetFilters() {
  searchInput.value = '';
  statusFilter.value = 'all';
  sortOption.value = 'weight_desc';
  currentPage.value = 1;
  fetchPartners();
}

watch(
  () => [filters.activeValuationDate.value, filters.valuationMode.value, filters.selectedPartnerKey.value],
  () => {
    currentPage.value = 1;
    fetchPartners();
  }
);

onMounted(() => {
  sync.registerWorkspaceRefresh('clients', fetchPartners);
  fetchPartners();
});

defineExpose({
  refresh: fetchPartners,
});
</script>
