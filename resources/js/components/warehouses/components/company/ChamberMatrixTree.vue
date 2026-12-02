<template>
  <div class="wh-chamber-matrix-tree">
    <div v-if="!chambers || !chambers.length" class="text-center py-10 border rounded-2xl bg-surface">
      <v-icon size="46" color="#546E7A">mdi-snowflake-off</v-icon>
      <div class="mt-2 font-weight-bold text-body-1">
        {{ emptyText || tLabel('no_stock_data', 'No chamber or stock found') }}
      </div>
      <div class="text-caption text-medium-emphasis mt-1">
        {{ tLabel('try_adjusting_filters', 'Try adjusting filters, regime or valuation date.') }}
      </div>
    </div>

    <div v-else class="d-flex flex-column ga-3">
      <div
        v-for="chamber in chambers"
        :key="chamber.id"
        class="wh-chamber-block border rounded-2xl overflow-hidden bg-surface"
      >
        <!-- Level 1: Chamber Header -->
        <div
          class="wh-chamber-header pa-3 d-flex align-center justify-space-between flex-wrap ga-2 cursor-pointer"
          :class="{ 'wh-chamber-header-expanded': expandedChambers[chamber.id] }"
          :style="{ borderLeft: '4px solid ' + resolveChamberColor(chamber) }"
          @click="toggleChamber(chamber)"
        >
          <div class="d-flex align-center ga-2.5 min-w-0">
            <v-btn
              icon
              size="x-small"
              variant="text"
              :style="`transform: rotate(${expandedChambers[chamber.id] ? 90 : 0}deg); transition: transform 0.2s ease;`"
            >
              <v-icon size="18">mdi-chevron-right</v-icon>
            </v-btn>

            <div class="wh-chamber-icon-box rounded-lg pa-1.5" :style="{ background: resolveChamberColor(chamber) + '18' }">
              <v-icon :color="resolveChamberColor(chamber)" size="20">{{ getOwnershipMeta(chamber).icon }}</v-icon>
            </div>

            <div class="min-w-0">
              <div class="d-flex align-center ga-1.5 flex-wrap">
                <span class="font-weight-bold text-subtitle-1 text-high-emphasis">{{ chamber.name }}</span>
                <v-chip size="x-small" :color="resolveChamberColor(chamber)" variant="tonal" class="font-weight-bold">
                  {{ getOwnershipMeta(chamber).label }}
                </v-chip>
                <v-chip
                  v-if="chamber.has_sejour"
                  size="x-small"
                  :color="getSejourBadgeMeta(chamber).color"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">mdi-timer-sand</v-icon>
                  {{ getSejourBadgeMeta(chamber).label }}
                  <span v-if="getSejourBadgeMeta(chamber).rateText" class="ml-1">({{ getSejourBadgeMeta(chamber).rateText }})</span>
                </v-chip>
                <v-chip
                  v-if="showWap && isCompanyChamber(chamber) && chamber.wap_configured_pct > 0"
                  size="x-small"
                  color="#00897B"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ chamber.wap_configured_pct }}% {{ tLabel('wap', 'WAP') }}
                </v-chip>
                <v-chip v-if="chamber.num_chambre" size="x-small" :color="accentColor" variant="outlined" class="font-weight-bold">
                  {{ chamber.num_chambre }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="(chamber.target_temperature || -22) < -25 ? '#00897B' : '#1E88E5'"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  {{ chamber.target_temperature ? chamber.target_temperature + '°C' : '-22°C' }}
                </v-chip>
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ getChamberSpeciesList(chamber).length || chamber.species_count || 0 }} {{ tLabel('species', 'Species') }}
                • {{ chamber.lots_count || 0 }} {{ tLabel('lots', 'Lots') }}
                <span v-if="chamber.avg_stay_days > 0">
                  • {{ tLabel('avg_days_in_stock', 'Avg Stay') }}: {{ chamber.avg_stay_days }} {{ tLabel('days_short', 'd') }}
                </span>
              </div>
            </div>
          </div>

          <!-- Right Metrics Strip -->
          <div class="d-flex align-center ga-3 ga-md-4 flex-wrap ml-auto pr-1" @click.stop>
            <div class="text-right">
              <div class="text-caption text-medium-emphasis text-uppercase wh-micro-lbl">{{ tLabel('boxes', 'Boxes') }}</div>
              <div class="font-weight-bold text-body-2">{{ formatNumber(chamber.total_boxes) }}</div>
            </div>
            <div class="text-right">
              <div class="text-caption text-medium-emphasis text-uppercase wh-micro-lbl">{{ tLabel('weight', 'Weight') }}</div>
              <div class="font-weight-bold text-subtitle-2" style="color: #00897B;">
                {{ formatNumber(chamber.total_weight) }} <small class="font-weight-regular">Kg</small>
              </div>
            </div>
            <div v-if="showSejour && (chamber.has_sejour || chamber.sejour_amount > 0)" class="text-right">
              <div class="text-caption text-medium-emphasis text-uppercase wh-micro-lbl">{{ tLabel('sejour_amount', 'Séjour') }}</div>
              <div class="font-weight-bold text-subtitle-2" style="color: #00838F;">
                {{ formatNumber(chamber.sejour_amount) }} <small class="font-weight-regular">{{ currency }}</small>
              </div>
            </div>
            <div class="text-right">
              <div class="text-caption text-medium-emphasis text-uppercase wh-micro-lbl">{{ tLabel('valuation', 'Valuation') }}</div>
              <div class="font-weight-bold text-subtitle-2" style="color: #E65100;">
                {{ formatNumber(chamber.total_valuation) }} <small class="font-weight-regular">{{ currency }}</small>
              </div>
            </div>

            <div v-if="totalWeight > 0" class="d-none d-sm-flex flex-column align-end justify-center" style="min-width: 82px;">
              <div class="d-flex align-center ga-1 text-caption font-weight-bold" :style="{ color: resolveChamberColor(chamber) }">
                <span>{{ ((Number(chamber.total_weight || 0) / totalWeight) * 100).toFixed(1) }}%</span>
              </div>
              <v-progress-linear
                :model-value="(Number(chamber.total_weight || 0) / totalWeight) * 100"
                :color="resolveChamberColor(chamber)"
                rounded
                height="5"
                class="mt-1"
                style="width: 76px;"
              />
            </div>

            <v-btn
              icon
              size="x-small"
              variant="tonal"
              :color="resolveChamberColor(chamber)"
              :title="tLabel('expand_all_species', 'Expand/Collapse all species')"
              @click="toggleExpandAllSpeciesInChamber(chamber)"
            >
              <v-icon size="14">mdi-unfold-more-horizontal</v-icon>
            </v-btn>
          </div>
        </div>

        <!-- Level 2: Species inside Chamber (v-if prevents forced layout reflow) -->
        <div v-if="expandedChambers[chamber.id]" class="wh-chamber-body border-t pa-2 pa-md-3">
          <WarehouseWorkspaceSkeleton
            v-if="chamberSpeciesState[chamber.id]?.loading"
            variant="chamber-list"
            :count="2"
          />

          <div
            v-else-if="!getChamberSpeciesList(chamber).length"
            class="text-center py-4 text-caption text-medium-emphasis"
          >
            {{ tLabel('no_species_in_chamber', 'No species currently stored in this chamber.') }}
          </div>

          <div v-else class="d-flex flex-column ga-2">
            <div
              v-for="spec in getChamberSpeciesList(chamber)"
              :key="buildSpeciesKey(chamber.id, spec)"
              class="wh-species-block border rounded-xl overflow-hidden bg-surface"
            >
              <!-- Species Header -->
              <div
                class="wh-species-header pa-2.5 px-3 d-flex align-center justify-space-between flex-wrap ga-2 cursor-pointer"
                :class="{ 'wh-species-header-expanded': expandedSpecies[buildSpeciesKey(chamber.id, spec)] }"
                @click="toggleSpecies(chamber, spec)"
              >
                <div class="d-flex align-center ga-2 flex-wrap min-w-0">
                  <v-btn
                    icon
                    size="x-small"
                    variant="text"
                    :style="`transform: rotate(${expandedSpecies[buildSpeciesKey(chamber.id, spec)] ? 90 : 0}deg); transition: transform 0.2s ease;`"
                  >
                    <v-icon size="16">mdi-chevron-right</v-icon>
                  </v-btn>

                  <v-icon size="18" :color="spec.family_color || '#00897B'">mdi-fish</v-icon>
                  <span class="font-weight-bold text-body-2">{{ spec.name }}</span>

                  <v-chip
                    v-if="spec.family_name"
                    size="x-small"
                    variant="tonal"
                    :color="spec.family_color || '#00897B'"
                    class="font-weight-medium"
                  >
                    {{ spec.family_name }}
                  </v-chip>

                  <v-chip size="x-small" color="#6D4C41" variant="outlined" class="font-weight-bold">
                    <v-icon size="11" class="mr-1">mdi-package-variant-closed</v-icon>
                    {{ spec.package_name || (spec.package_size ? `${spec.package_size} Kg` : tLabel('bulk', 'Bulk')) }}
                  </v-chip>

                  <v-chip
                    v-if="showWap"
                    size="x-small"
                    :color="getWapBadgeMeta(spec).color"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    <v-icon start size="11">{{ getWapBadgeMeta(spec).icon }}</v-icon>
                    <span v-if="spec.configured_wap !== null && spec.configured_wap !== undefined">
                      {{ Number(spec.configured_wap).toFixed(2) }} {{ currency }}/Kg •
                    </span>
                    {{ getWapBadgeMeta(spec).label }}
                    <span v-if="getWapBadgeMeta(spec).scopeLabel" class="ml-1 opacity-75">
                      ({{ getWapBadgeMeta(spec).scopeLabel }})
                    </span>
                  </v-chip>

                  <v-chip size="x-small" color="#546E7A" variant="tonal" class="font-weight-medium">
                    {{ spec.lots_count || 0 }} {{ tLabel('lots', 'Lots') }}
                  </v-chip>
                </div>

                <!-- Right Species Metrics + Lazy Toggle Button -->
                <div class="d-flex align-center ga-3 flex-wrap ml-auto" @click.stop>
                  <div class="text-right">
                    <span class="text-caption text-medium-emphasis mr-1">{{ tLabel('caisses', 'Boxes') }}:</span>
                    <span class="font-weight-bold text-body-2">{{ formatNumber(spec.total_boxes) }}</span>
                  </div>
                  <div class="text-right">
                    <span class="text-caption text-medium-emphasis mr-1">{{ tLabel('weight', 'Weight') }}:</span>
                    <span class="font-weight-bold text-body-2" style="color: #00897B;">{{ formatNumber(spec.total_weight) }} Kg</span>
                  </div>
                  <div v-if="showWap" class="text-right">
                    <span class="text-caption text-medium-emphasis mr-1">{{ tLabel('wap', 'WAP') }}:</span>
                    <span class="font-weight-medium text-body-2">{{ Number(spec.avg_unit_price || 0).toFixed(2) }} {{ currency }}/Kg</span>
                  </div>
                  <div v-if="showSejour && spec.sejour_amount > 0" class="text-right">
                    <span class="text-caption text-medium-emphasis mr-1">{{ tLabel('sejour', 'Séjour') }}:</span>
                    <span class="font-weight-bold text-body-2" style="color: #00838F;">{{ formatNumber(spec.sejour_amount) }} {{ currency }}</span>
                  </div>
                  <div class="text-right">
                    <span class="text-caption text-medium-emphasis mr-1">{{ tLabel('valuation', 'Val.') }}:</span>
                    <span class="font-weight-bold text-body-2" style="color: #E65100;">{{ formatNumber(spec.total_valuation) }} {{ currency }}</span>
                  </div>

                  <v-chip size="x-small" :color="resolveChamberColor(chamber)" variant="tonal" class="font-weight-bold">
                    {{ spec.chamber_percentage || 0 }}%
                  </v-chip>

                  <v-btn
                    size="x-small"
                    variant="tonal"
                    :color="resolveChamberColor(chamber)"
                    :loading="lotsState[buildSpeciesKey(chamber.id, spec)]?.loading"
                    class="text-caption font-weight-bold"
                    @click="toggleSpecies(chamber, spec)"
                  >
                    {{ expandedSpecies[buildSpeciesKey(chamber.id, spec)] ? tLabel('hide_lots', 'Hide Lots') : tLabel('load_lots', 'Load Lots') }}
                  </v-btn>
                </div>
              </div>

              <!-- Level 3: Lazy-Loaded Lots Table -->
              <div
                v-if="expandedSpecies[buildSpeciesKey(chamber.id, spec)]"
                class="wh-lots-table-wrapper border-t pa-2"
              >
                <div class="wh-lots-table-scroll">
                  <v-table :density="vTableDensity" class="wh-lots-nested-table rounded-lg border">
                    <thead>
                      <tr class="wh-lots-table-header">
                        <th class="text-left font-weight-bold text-caption text-uppercase">
                          {{ tLabel('reception_tracking_number', 'Tracking No.') }}
                        </th>
                        <th class="text-left font-weight-bold text-caption text-uppercase">
                          {{ tLabel('date_entry_and_age', 'Date & FEFO Age') }}
                        </th>
                        <th class="text-left font-weight-bold text-caption text-uppercase">
                          {{ tLabel('supplier_boat_origin', 'Supplier / Origin / Vessel') }}
                        </th>
                        <th class="text-right font-weight-bold text-caption text-uppercase">
                          {{ tLabel('boxes', 'Boxes') }}
                        </th>
                        <th class="text-right font-weight-bold text-caption text-uppercase">
                          {{ tLabel('remaining_weight_label', 'Remaining (Kg)') }}
                        </th>
                        <th v-if="showWap" class="text-right font-weight-bold text-caption text-uppercase">
                          {{ tLabel('configured_wap_label', 'WAP & Rule') }}
                        </th>
                        <th v-if="showSejour && chamber.has_sejour" class="text-right font-weight-bold text-caption text-uppercase">
                          {{ tLabel('sejour_amount', 'Séjour') }}
                        </th>
                        <th class="text-right font-weight-bold text-caption text-uppercase">
                          {{ tLabel('valuation', 'Valuation') }}
                        </th>
                        <th class="text-center font-weight-bold text-caption text-uppercase" style="width: 136px; min-width: 136px;">
                          {{ tLabel('actions', 'Actions') }}
                        </th>
                      </tr>
                    </thead>

                    <tbody>
                      <!-- Inline Zero-CLS Table Row Skeleton while lazy fetching lots -->
                      <WarehouseWorkspaceSkeleton
                        v-if="getLotsEntry(chamber, spec).loading"
                        variant="lot-rows"
                        :count="Math.min(4, Math.max(2, spec.lots_count || 3))"
                        :columns="computeLotColumnCount(chamber)"
                      />

                      <!-- Error state with Retry -->
                      <tr v-else-if="getLotsEntry(chamber, spec).error">
                        <td :colspan="computeLotColumnCount(chamber)" class="text-center py-4">
                          <span class="text-caption text-error mr-2">{{ getLotsEntry(chamber, spec).error }}</span>
                          <v-btn
                            size="x-small"
                            variant="tonal"
                            :color="resolveChamberColor(chamber)"
                            @click="fetchSpeciesLots(chamber, spec, 1, true)"
                          >
                            {{ tLabel('refresh', 'Retry') }}
                          </v-btn>
                        </td>
                      </tr>

                      <!-- Empty Lots -->
                      <tr v-else-if="!getLotsForSpecies(chamber, spec).length">
                        <td :colspan="computeLotColumnCount(chamber)" class="text-center py-4 text-caption text-medium-emphasis">
                          {{ tLabel('no_lots_found', 'No lots found for this selection.') }}
                        </td>
                      </tr>

                      <!-- Loaded Lot Rows -->
                      <tr
                        v-for="lot in getLotsForSpecies(chamber, spec)"
                        v-else
                        :key="lot.id"
                        class="wh-lot-row"
                      >
                        <td>
                          <v-chip size="x-small" :color="resolveChamberColor(chamber)" variant="tonal" class="font-weight-bold">
                            {{ lot.reception_tracking_number }}
                          </v-chip>
                        </td>
                        <td>
                          <div class="d-flex align-center ga-1.5 flex-wrap">
                            <span class="text-caption font-weight-medium">{{ formatDate(lot.date) }}</span>
                            <v-chip
                              size="x-small"
                              :color="getAgeCategoryColor(lot.age_category)"
                              variant="flat"
                              class="font-weight-bold text-white px-1.5"
                            >
                              {{ lot.storage_age_days }}{{ tLabel('days_short', 'd') }} • {{ getAgeCategoryLabel(lot.age_category) }}
                            </v-chip>
                          </div>
                        </td>
                        <td>
                          <div class="text-caption">
                            <div class="font-weight-medium text-truncate" style="max-width: 220px;">
                              {{ lot.supplier_name || '-' }}
                            </div>
                            <div class="text-medium-emphasis text-truncate" style="font-size: 11px !important; max-width: 220px;">
                              {{ [lot.origin_name, lot.fishery_name].filter(x => x && x !== '-').join(' • ') || '-' }}
                            </div>
                          </div>
                        </td>
                        <td class="text-right font-weight-bold text-body-2">{{ formatNumber(lot.package_count) }}</td>
                        <td class="text-right font-weight-bold text-body-2" style="color: #00897B;">
                          {{ formatNumber(lot.remaining_weight) }} <small>Kg</small>
                        </td>
                        <td v-if="showWap" class="text-right">
                          <div class="d-flex flex-column align-end ga-0.5">
                            <span class="text-caption font-weight-bold">
                              {{ Number(lot.configured_wap ?? lot.unit_price ?? 0).toFixed(2) }} {{ currency }}/Kg
                            </span>
                            <v-chip size="x-small" :color="getWapBadgeMeta(lot).color" variant="tonal" class="font-weight-bold">
                              <v-icon start size="10">{{ getWapBadgeMeta(lot).icon }}</v-icon>
                              {{ getWapBadgeMeta(lot).label }}
                            </v-chip>
                          </div>
                        </td>
                        <td v-if="showSejour && chamber.has_sejour" class="text-right">
                          <div class="font-weight-bold text-caption" style="color: #00838F;">
                            {{ formatNumber(lot.sejour_amount || 0) }} {{ currency }}
                          </div>
                          <div class="text-caption text-medium-emphasis" style="font-size: 10px !important;">
                            {{ lot.sejour_days || 0 }} {{ tLabel('days_short', 'd') }}
                          </div>
                        </td>
                        <td class="text-right font-weight-bold text-body-2" style="color: #E65100;">
                          {{ formatNumber(lot.total_price) }} {{ currency }}
                        </td>
                        <td class="text-center" style="width: 136px; min-width: 136px;">
                          <div class="d-flex align-center justify-center ga-1">
                            <v-btn
                              icon
                              size="x-small"
                              variant="tonal"
                              color="#1E88E5"
                              :title="tLabel('view_details', 'View Details')"
                              @click="emit('view-lot', { lot, chamber, spec })"
                            >
                              <v-icon size="14">mdi-eye-outline</v-icon>
                            </v-btn>
                            <v-btn
                              icon
                              size="x-small"
                              variant="tonal"
                              color="#a21ee5"
                              :title="tLabel('transfer_to_chamber', 'Transfer Chamber')"
                              @click="emit('quick-transfer', { lot, chamber, spec })"
                            >
                              <v-icon size="14">mdi-swap-horizontal</v-icon>
                            </v-btn>
                            <FileContextMenu
                              :sections="getLotActionSections(lot, chamber, spec)"
                              location="bottom end"
                              btn-color="#546E7A"
                              btn-variant="tonal"
                              btn-size="x-small"
                              icon-size="14"
                            />
                          </div>
                        </td>
                      </tr>
                    </tbody>
                  </v-table>
                </div>

                <!-- Pagination if species has > 25 lots -->
                <div
                  v-if="(getLotsEntry(chamber, spec).meta?.last_page || 1) > 1"
                  class="d-flex align-center justify-space-between flex-wrap ga-2 px-2 pt-2"
                >
                  <span class="text-caption text-medium-emphasis">
                    {{ getLotsForSpecies(chamber, spec).length }} / {{ getLotsEntry(chamber, spec).meta.total }} {{ tLabel('lots', 'Lots') }}
                  </span>
                  <v-pagination
                    :model-value="getLotsEntry(chamber, spec).meta.page"
                    :length="getLotsEntry(chamber, spec).meta.last_page"
                    :total-visible="5"
                    density="compact"
                    size="small"
                    :active-color="resolveChamberColor(chamber)"
                    @update:modelValue="(p) => fetchSpeciesLots(chamber, spec, p, true)"
                  />
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onBeforeUnmount } from 'vue';
import { gqlGetChamberLots, gqlGetHierarchicalStock, isCancelError } from '@/services/warehouseGraphql';
import { useWarehouseSync } from '../../composables/useWarehouseSync';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';

defineOptions({ name: 'ChamberMatrixTree' });

const props = defineProps({
  chambers: {
    type: Array,
    default: () => [],
  },
  totalWeight: {
    type: Number,
    default: 0,
  },
  density: {
    type: String,
    default: 'spacious',
  },
  accentColor: {
    type: String,
    default: '#a21ee5',
  },
  showWap: {
    type: Boolean,
    default: true,
  },
  showSejour: {
    type: Boolean,
    default: true,
  },
  valuationDate: {
    type: String,
    default: null,
  },
  valuationMode: {
    type: String,
    default: 'auto',
  },
  search: {
    type: String,
    default: '',
  },
  defaultExpandedChamberIds: {
    type: Array,
    default: () => [],
  },
  autoFetchSpecies: {
    type: Boolean,
    default: true,
  },
  emptyText: {
    type: String,
    default: '',
  },
});

const emit = defineEmits([
  'view-lot',
  'quick-transfer',
  'open-traceability-tab',
  'filter-supplier',
  'expand-chamber',
]);

const sync = useWarehouseSync();
const {
  tLabel,
  formatNumber,
  formatDate,
  currency,
  isCompanyChamber,
  getOwnershipMeta,
  getWapBadgeMeta,
  getSejourBadgeMeta,
  getAgeCategoryColor,
  getAgeCategoryLabel,
  exportSingleLotToXlsx,
} = useWarehouseFormatters();

const expandedChambers = ref({});
const expandedSpecies = ref({});
const lotsState = reactive({});
const chamberSpeciesState = reactive({});
const abortRegistry = new Map();

// Seed default expanded chamber IDs once if provided
watch(
  () => props.defaultExpandedChamberIds,
  (ids) => {
    if (!Array.isArray(ids) || !ids.length) return;
    if (Object.keys(expandedChambers.value).length === 0) {
      const init = {};
      ids.forEach((id) => {
        if (id) init[id] = true;
      });
      expandedChambers.value = init;
    }
  },
  { immediate: true }
);

const vTableDensity = computed(() => {
  if (props.density === 'compact') return 'compact';
  if (props.density === 'comfortable') return 'comfortable';
  return 'default';
});

function buildSpeciesKey(chamberId, spec) {
  return `${chamberId}_${spec.stockable_type || 'FishType'}_${spec.stockable_id}_${spec.package_type_id || 0}`;
}

function resolveChamberColor(chamber) {
  if (props.accentColor && !isCompanyChamber(chamber)) return props.accentColor;
  return getOwnershipMeta(chamber).color || props.accentColor || '#a21ee5';
}

function getChamberSpeciesList(chamber) {
  if (Array.isArray(chamber?.species) && chamber.species.length > 0) {
    return chamber.species;
  }
  return chamberSpeciesState[chamber.id]?.species || [];
}

function getLotsEntry(chamber, spec) {
  const key = buildSpeciesKey(chamber.id, spec);
  return lotsState[key] || { lots: [], meta: null, loading: false, error: null };
}

function getLotsForSpecies(chamber, spec) {
  const key = buildSpeciesKey(chamber.id, spec);
  if (lotsState[key]?.lots?.length || lotsState[key]?.loaded) {
    return lotsState[key].lots || [];
  }
  return Array.isArray(spec.lots) ? spec.lots : [];
}

function computeLotColumnCount(chamber) {
  let cols = 7; // tracking, date, supplier, boxes, rem_weight, valuation, actions
  if (props.showWap) cols += 1;
  if (props.showSejour && chamber?.has_sejour) cols += 1;
  return cols;
}

function getScopedAbortSignal(key) {
  const prev = abortRegistry.get(key);
  if (prev) prev.abort();
  const next = new AbortController();
  abortRegistry.set(key, next);
  return next.signal;
}

async function fetchChamberSpeciesIfNeeded(chamber) {
  if (!props.autoFetchSpecies || !chamber?.id) return;
  if (Array.isArray(chamber.species) && chamber.species.length > 0) return;
  if (chamberSpeciesState[chamber.id]?.loaded || (chamber.lots_count || 0) === 0) return;

  const signal = getScopedAbortSignal(`ch_sp_${chamber.id}`);
  chamberSpeciesState[chamber.id] = { loading: true, loaded: false, species: [] };
  try {
    const res = await gqlGetHierarchicalStock({
      warehouse_ids: [chamber.id],
      date: props.valuationDate,
      valuation_mode: props.valuationMode,
      search: props.search || '',
      include_lots: false,
      signal,
    });
    const matched = (res?.chambers || []).find((c) => Number(c.id) === Number(chamber.id));
    chamberSpeciesState[chamber.id] = {
      loading: false,
      loaded: true,
      species: matched?.species || [],
    };
  } catch (err) {
    if (isCancelError(err)) return;
    chamberSpeciesState[chamber.id] = { loading: false, loaded: false, species: [] };
  }
}

async function fetchSpeciesLots(chamber, spec, page = 1, force = false) {
  const key = buildSpeciesKey(chamber.id, spec);
  if (!force && lotsState[key]?.loaded && lotsState[key]?.meta?.page === page) {
    return;
  }

  const signal = getScopedAbortSignal(`lots_${key}`);
  lotsState[key] = {
    ...(lotsState[key] || {}),
    lots: force ? [] : (lotsState[key]?.lots || []),
    loading: true,
    loaded: false,
    error: null,
  };

  try {
    const resp = await gqlGetChamberLots(chamber.id, {
      stockable_type: spec.stockable_type || 'FishType',
      stockable_id: spec.stockable_id,
      package_type_id: spec.package_type_id ?? null,
      date: props.valuationDate,
      valuation_mode: props.valuationMode,
      search: props.search || null,
      status: 'in_stock',
      page,
      per_page: 25,
      signal,
    });
    lotsState[key] = {
      lots: resp?.lots || [],
      meta: resp?.meta || { total: (resp?.lots || []).length, page, per_page: 25, last_page: 1 },
      loading: false,
      loaded: true,
      error: null,
    };
  } catch (err) {
    if (isCancelError(err)) return;
    lotsState[key] = {
      lots: [],
      meta: null,
      loading: false,
      loaded: false,
      error: err?.response?.data?.message || err?.message || tLabel('error', 'Failed to load lots'),
    };
  }
}

function toggleChamber(chamber) {
  const next = !expandedChambers.value[chamber.id];
  expandedChambers.value = {
    ...expandedChambers.value,
    [chamber.id]: next,
  };
  if (next) {
    emit('expand-chamber', chamber);
    fetchChamberSpeciesIfNeeded(chamber);
  }
}

function toggleSpecies(chamber, spec) {
  const key = buildSpeciesKey(chamber.id, spec);
  const next = !expandedSpecies.value[key];
  expandedSpecies.value = {
    ...expandedSpecies.value,
    [key]: next,
  };
  if (next && !(Array.isArray(spec.lots) && spec.lots.length > 0)) {
    fetchSpeciesLots(chamber, spec, 1, false);
  }
}

function toggleExpandAllSpeciesInChamber(chamber) {
  const speciesList = getChamberSpeciesList(chamber);
  if (!speciesList.length) {
    if (!expandedChambers.value[chamber.id]) {
      toggleChamber(chamber);
    }
    return;
  }
  const anyClosed = speciesList.some((s) => !expandedSpecies.value[buildSpeciesKey(chamber.id, s)]);
  const nextMap = { ...expandedSpecies.value };
  speciesList.forEach((s) => {
    const key = buildSpeciesKey(chamber.id, s);
    nextMap[key] = anyClosed;
    if (anyClosed && !(Array.isArray(s.lots) && s.lots.length > 0)) {
      fetchSpeciesLots(chamber, s, 1, false);
    }
  });
  expandedSpecies.value = nextMap;
  if (anyClosed && !expandedChambers.value[chamber.id]) {
    expandedChambers.value = { ...expandedChambers.value, [chamber.id]: true };
  }
}

function expandAllChambers() {
  const next = {};
  (props.chambers || []).forEach((c) => {
    next[c.id] = true;
    fetchChamberSpeciesIfNeeded(c);
  });
  expandedChambers.value = next;
}

function collapseAllChambers() {
  expandedChambers.value = {};
  expandedSpecies.value = {};
}

function invalidateLotsCache() {
  Object.keys(lotsState).forEach((k) => delete lotsState[k]);
  Object.keys(chamberSpeciesState).forEach((k) => delete chamberSpeciesState[k]);

  // Refetch only currently expanded species
  (props.chambers || []).forEach((ch) => {
    if (!expandedChambers.value[ch.id]) return;
    fetchChamberSpeciesIfNeeded(ch);
    getChamberSpeciesList(ch).forEach((spec) => {
      if (expandedSpecies.value[buildSpeciesKey(ch.id, spec)]) {
        fetchSpeciesLots(ch, spec, 1, true);
      }
    });
  });
}

// Re-fetch lazy lots if valuation date/mode/search changes while species are expanded
watch(
  () => [props.valuationDate, props.valuationMode, props.search],
  () => {
    invalidateLotsCache();
  }
);

function getLotActionSections(lot, chamber, spec) {
  const tracking = lot.reception_tracking_number || lot.lot_number || '';
  return [
    {
      key: 'common',
      subheader: tLabel('common_actions', 'Common Actions'),
      items: [
        {
          title: tLabel('view_details', 'View Details'),
          icon: 'mdi-eye-outline',
          color: '#1E88E5',
          action: () => emit('view-lot', { lot, chamber, spec }),
        },
        {
          title: tLabel('copy_reference', 'Copy Tracking No.'),
          icon: 'mdi-content-copy',
          color: '#546E7A',
          action: () => {
            if (navigator.clipboard?.writeText) {
              navigator.clipboard.writeText(String(tracking));
            }
            sync.triggerSummarySnackbar({
              title: tLabel('copy_success', 'Copied to clipboard'),
              message: tracking,
              color: '#00897B',
              icon: 'mdi-clipboard-check',
            });
          },
        },
        {
          title: tLabel('transfer_to_chamber', 'Transfer Chamber'),
          icon: 'mdi-swap-horizontal',
          color: '#a21ee5',
          action: () => emit('quick-transfer', { lot, chamber, spec }),
        },
      ],
    },
    {
      key: 'tracking',
      subheader: tLabel('tracking_auditing', 'Traceability & Export'),
      items: [
        {
          title: tLabel('lot_details_and_history', 'Full Timeline'),
          icon: 'mdi-timeline-text-outline',
          color: '#00897B',
          action: () => emit('open-traceability-tab', lot),
        },
        {
          title: tLabel('export_excel', 'Export Lot (.xlsx)'),
          icon: 'mdi-file-excel-outline',
          color: '#388E3C',
          action: async () => {
            await exportSingleLotToXlsx({ ...lot, primary_warehouse: chamber?.name });
            sync.triggerSummarySnackbar({
              title: tLabel('export_excel', 'Excel Export'),
              message: tLabel('lot_exported_success', 'Lot exported to Excel successfully.'),
              color: '#388E3C',
              icon: 'mdi-file-excel',
            });
          },
        },
        {
          title: tLabel('supplier_profile', 'Filter by Supplier'),
          icon: 'mdi-account-tie-outline',
          show: Boolean(lot.supplier_name && lot.supplier_name !== '-'),
          action: () => emit('filter-supplier', lot.supplier_name),
        },
      ],
    },
  ];
}

onBeforeUnmount(() => {
  abortRegistry.forEach((ctrl) => {
    try {
      ctrl.abort();
    } catch {
      // ignore
    }
  });
  abortRegistry.clear();
});

defineExpose({
  expandAllChambers,
  collapseAllChambers,
  invalidateLotsCache,
});
</script>

<style scoped>
.wh-chamber-header {
  background: rgb(var(--v-theme-surface));
  transition: background 0.15s ease;
}
.wh-chamber-header:hover {
  background: rgba(162, 30, 229, 0.04);
}
.wh-chamber-header-expanded {
  background: rgba(162, 30, 229, 0.03);
}
.wh-chamber-icon-box {
  width: 32px;
  height: 32px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.wh-chamber-body {
  background: rgba(var(--v-theme-on-surface), 0.015);
}
.wh-species-header {
  background: rgb(var(--v-theme-surface));
  transition: background 0.15s ease;
}
.wh-species-header:hover {
  background: rgba(162, 30, 229, 0.03);
}
.wh-species-header-expanded {
  background: rgba(162, 30, 229, 0.025);
}
.wh-lots-table-scroll {
  overflow-x: auto;
  width: 100%;
  -webkit-overflow-scrolling: touch;
}
.wh-lots-nested-table {
  background: rgb(var(--v-theme-surface)) !important;
  min-width: 780px;
}
.wh-lots-table-header th {
  font-size: 11px !important;
  background: rgba(162, 30, 229, 0.05) !important;
  color: #a21ee5 !important;
  font-weight: 700 !important;
  white-space: nowrap;
}
.wh-lot-row:hover {
  background: rgba(162, 30, 229, 0.04) !important;
}
.wh-micro-lbl {
  font-size: 10px !important;
  line-height: 1.1;
}
</style>
