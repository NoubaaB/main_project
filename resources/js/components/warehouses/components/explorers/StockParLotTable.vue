<template>
  <div :class="['wh-stock-par-lot-panel', { 'wh-expanded-table-mode': isExpandedView }]">
    <!-- Top KPI & Toolbar Card -->
    <v-card class="pa-3 pa-md-4 mb-3 rounded-2xl border bg-surface" elevation="0">
      <v-row dense align="center">
        <!-- Lot Status Filter -->
        <v-col cols="12" sm="6" md="3">
          <v-select
            v-model="lotStatusFilter"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            prepend-inner-icon="mdi-checkbox-marked-circle-outline"
            :label="tLabel('status', 'Lot Status')"
            @update:modelValue="onFilterTrigger"
          />
        </v-col>

        <!-- Entry Date Range Menu (VCalendar purple rule) -->
        <v-col cols="12" sm="6" md="3">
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
                @update:modelValue="onDateRangeSelected"
              />
              <div class="d-flex justify-end mt-2">
                <v-btn size="x-small" variant="text" color="warning" @click="clearDateRange">
                  {{ tLabel('clear', 'Clear') }}
                </v-btn>
              </div>
            </v-card>
          </v-menu>
        </v-col>

        <!-- Table Summary Badges -->
        <v-col cols="12" md="6">
          <div class="d-flex align-center justify-md-end flex-wrap ga-2">
            <v-chip size="small" color="#a21ee5" variant="tonal" class="font-weight-bold tabular-nums">
              {{ formatInteger(pagination.total) }} {{ tLabel('lots', 'Lots') }}
            </v-chip>
            <v-chip size="small" color="#00897B" variant="tonal" class="font-weight-bold tabular-nums">
              {{ formatWeight(summary.total_remaining_weight) }}
            </v-chip>
            <v-chip size="small" color="#6D4C41" variant="tonal" class="font-weight-bold tabular-nums">
              {{ formatInteger(summary.total_remaining_boxes) }} {{ tLabel('boxes', 'Boxes') }}
            </v-chip>
            <v-chip size="small" color="#E65100" variant="tonal" class="font-weight-bold tabular-nums">
              {{ formatCurrency(summary.total_valuation) }}
            </v-chip>
          </div>
        </v-col>
      </v-row>

      <!-- Action Strip: Column Manager, Expand All, Export Excel/CSV, Fullscreen -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3 pt-2.5 border-t">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="#a21ee5"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="toggleExpandAllLots"
          >
            <v-icon start size="16">{{ isAllExpanded ? 'mdi-chevron-double-up' : 'mdi-chevron-double-down' }}</v-icon>
            {{ isAllExpanded ? tLabel('collapse_all', 'Collapse All') : tLabel('expand_all', 'Expand All') }}
          </v-btn>

          <TableColumnManager
            :columns="configColumns"
            :hidden-columns="hiddenColumns"
            :pin-state="pinState"
            color="#a21ee5"
            @toggle-visibility="toggleColumnVisibility"
            @show-all="showAllColumns"
            @hide-all="hideAllColumns"
            @move-up="moveColumnUp"
            @move-down="moveColumnDown"
            @set-pin="setPin"
            @reset="resetTableConfig"
            @reorder="onColumnManagerReorder"
          />

          <v-btn
            v-if="hasActiveColFilters"
            size="small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="clearColFilters"
          >
            <v-icon start size="15">mdi-filter-off</v-icon>
            {{ tLabel('clear_all', 'Clear Filters') }}
          </v-btn>
        </div>

        <div class="d-flex align-center flex-wrap ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="#00897B"
            rounded="pill"
            :disabled="!colFilteredItems.length"
            class="text-none font-weight-bold"
            @click="exportTableToExcel(`Stock_Par_Lot_${today}.xlsx`)"
          >
            <v-icon start size="16">mdi-microsoft-excel</v-icon>
            Excel
          </v-btn>

          <v-btn
            size="small"
            variant="tonal"
            color="#1565C0"
            rounded="pill"
            :disabled="!colFilteredItems.length"
            class="text-none font-weight-bold"
            @click="exportTableToCsv(`Stock_Par_Lot_${today}.csv`)"
          >
            <v-icon start size="16">mdi-file-delimited-outline</v-icon>
            CSV
          </v-btn>

          <v-btn
            size="small"
            variant="tonal"
            color="#a21ee5"
            rounded="pill"
            class="text-none font-weight-bold"
            @click="$emit('print', { view: 'lots' })"
          >
            <v-icon start size="16">mdi-printer-outline</v-icon>
            {{ tLabel('print', 'Print') }}
          </v-btn>

          <v-btn
            icon
            size="small"
            variant="text"
            color="#a21ee5"
            :title="isExpandedView ? tLabel('exit_fullscreen', 'Exit Fullscreen') : tLabel('fullscreen', 'Fullscreen')"
            @click="toggleExpandedView"
          >
            <v-icon size="18">{{ isExpandedView ? 'mdi-fullscreen-exit' : 'mdi-fullscreen' }}</v-icon>
          </v-btn>
        </div>
      </div>
    </v-card>

    <!-- Error Banner -->
    <v-alert v-if="loadError" type="error" variant="tonal" rounded="xl" class="mb-3">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <span>{{ loadError }}</span>
        <v-btn size="small" color="error" variant="flat" @click="fetchLots(true)">
          {{ tLabel('refresh', 'Retry') }}
        </v-btn>
      </div>
    </v-alert>

    <!-- Main Lots Data Table -->
    <v-card class="rounded-2xl border bg-surface overflow-hidden" elevation="0">
      <div ref="tableWrap" class="wh-spl-table-scroll">
        <v-table :density="vTableDensity" fixed-header class="wh-spl-table">
          <thead>
            <tr>
              <th
                v-for="h in headers"
                :key="h.key"
                :style="thPinStyles[h.key]"
                class="wh-spl-th"
                @click="h.sortable && onHeaderSort(h.key, $event)"
              >
                <div class="d-flex align-center justify-space-between ga-1">
                  <span class="text-caption font-weight-bold text-uppercase text-truncate">
                    {{ h.title }}
                  </span>
                  <div class="d-flex align-center flex-shrink-0">
                    <v-icon
                      v-if="h.sortable"
                      size="14"
                      :color="sortIconColor(h.key)"
                      class="mr-0.5"
                    >
                      {{ sortIconName(h.key) }}
                    </v-icon>
                    <TableColumnFilter
                      v-if="h.filterable"
                      v-model="colFilters[h.key]"
                      :options="lotFilterOptionsMap[h.key] || []"
                      :title="h.title"
                      color="#a21ee5"
                    />
                  </div>
                </div>
                <div
                  v-if="!h.fixed"
                  class="wh-col-resizer"
                  @mousedown.stop="startColResize(h.key, $event)"
                />
              </th>
            </tr>
          </thead>

          <!-- Zero-CLS Table Skeleton Rows -->
          <tbody v-if="loading && !lots.length">
            <WarehouseWorkspaceSkeleton
              variant="table"
              :count="6"
              :headers="headers"
            />
          </tbody>

          <tbody v-else-if="!colFilteredItems.length">
            <tr>
              <td :colspan="headers.length" class="text-center py-10 text-medium-emphasis">
                <v-icon size="40" color="#546E7A" class="mb-2">mdi-package-variant-closed</v-icon>
                <div class="text-body-2 font-weight-bold">
                  {{ tLabel('no_lots_found', 'No lots found matching your filters.') }}
                </div>
              </td>
            </tr>
          </tbody>

          <tbody v-else>
            <template v-for="lot in colFilteredItems" :key="getLotKey(lot)">
              <tr class="wh-spl-row">
                <template v-for="h in headers" :key="h.key">
                  <!-- Expand Toggle -->
                  <td v-if="h.key === 'expand'" :style="headerPinStyles.expand" class="text-center">
                    <v-btn
                      icon
                      size="x-small"
                      variant="text"
                      :style="`transform: rotate(${isLotExpanded(lot) ? 90 : 0}deg); transition: transform 0.2s ease;`"
                      @click.stop="toggleLotExpand(lot)"
                    >
                      <v-icon size="16">mdi-chevron-right</v-icon>
                    </v-btn>
                  </td>

                  <!-- Tracking Number & Entry Date -->
                  <td v-else-if="h.key === 'lot_number'" :style="headerPinStyles.lot_number">
                    <div class="d-flex align-center ga-1.5 flex-wrap">
                      <v-chip
                        size="x-small"
                        color="#a21ee5"
                        variant="tonal"
                        class="font-weight-bold cursor-pointer"
                        @click="$emit('view-lot', lot)"
                      >
                        {{ lot.reception_tracking_number || lot.lot_number || '-' }}
                      </v-chip>
                      <v-chip
                        size="x-small"
                        :color="ageColor(lot.age_days)"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        {{ lot.age_days || 0 }}{{ tLabel('days_short', 'd') }}
                      </v-chip>
                    </div>
                    <div class="text-caption text-medium-emphasis mt-0.5" style="font-size: 11px;">
                      {{ formatDate(lot.first_date) }}
                    </div>
                  </td>

                  <!-- Status & Consumption -->
                  <td v-else-if="h.key === 'status'" :style="headerPinStyles.status">
                    <v-chip
                      size="x-small"
                      :color="lotStatusColor(lot.status)"
                      variant="tonal"
                      class="font-weight-bold mb-1"
                    >
                      {{ lotStatusLabel(lot.status) }}
                    </v-chip>
                    <v-progress-linear
                      :model-value="Number(lot.consumption_pct || 0)"
                      :color="lotStatusColor(lot.status)"
                      height="4"
                      rounded
                    />
                  </td>

                  <!-- Supplier / Origin / Vessel -->
                  <td v-else-if="h.key === 'supplier'" :style="headerPinStyles.supplier">
                    <div class="text-caption font-weight-bold text-truncate">
                      {{ formatPartnerLabel(lot.supplier_name) }}
                    </div>
                    <div v-if="lot.vessel_name || lot.origin_name" class="text-caption text-medium-emphasis text-truncate" style="font-size: 11px;">
                      {{ [lot.vessel_name, lot.origin_name].filter(Boolean).join(' • ') }}
                    </div>
                  </td>

                  <!-- Primary Chamber -->
                  <td v-else-if="h.key === 'chamber'" :style="headerPinStyles.chamber">
                    <v-chip size="x-small" color="#1565C0" variant="tonal" class="font-weight-bold">
                      {{ lot.primary_warehouse || '-' }}
                    </v-chip>
                  </td>

                  <!-- Species Preview -->
                  <td v-else-if="h.key === 'species'" :style="headerPinStyles.species">
                    <div class="text-caption font-weight-medium text-truncate">
                      {{ formatSpeciesPreview(lot) }}
                    </div>
                    <div class="text-caption text-medium-emphasis" style="font-size: 11px;">
                      {{ lot.articles_count || (lot.articles || []).length }} {{ tLabel('articles_short', 'articles') }}
                    </div>
                  </td>

                  <!-- Remaining / Initial Weight -->
                  <td v-else-if="h.key === 'rem_weight'" :style="headerPinStyles.rem_weight" class="text-right">
                    <div class="text-caption font-weight-bold tabular-nums" style="color: #00897B;">
                      {{ formatWeight(lot.remaining_weight) }}
                    </div>
                    <div class="text-caption text-medium-emphasis tabular-nums" style="font-size: 11px;">
                      / {{ formatWeight(lot.initial_weight) }}
                    </div>
                  </td>

                  <!-- Boxes -->
                  <td v-else-if="h.key === 'boxes'" :style="headerPinStyles.boxes" class="text-right">
                    <span class="text-caption font-weight-bold tabular-nums" style="color: #6D4C41;">
                      {{ formatInteger(lot.remaining_boxes) }}
                    </span>
                    <span class="text-caption text-medium-emphasis tabular-nums" style="font-size: 11px;">
                      / {{ formatInteger(lot.initial_boxes) }}
                    </span>
                  </td>

                  <!-- Valuation -->
                  <td v-else-if="h.key === 'valuation'" :style="headerPinStyles.valuation" class="text-right">
                    <div class="text-caption font-weight-bold tabular-nums" style="color: #E65100;">
                      {{ formatCurrency(lot.total_valuation) }}
                    </div>
                    <div class="text-caption text-medium-emphasis tabular-nums" style="font-size: 11px;">
                      {{ formatNumber(lot.avg_unit_price) }} {{ currency }}/Kg
                    </div>
                  </td>

                  <!-- Actions (Sticky Right: Eye, Transfer, Menu) -->
                  <td v-else-if="h.key === 'actions'" :style="headerPinStyles.actions" class="text-center">
                    <div class="d-flex align-center justify-center ga-1">
                      <v-btn
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#1565C0"
                        :title="tLabel('view_details', 'View Details')"
                        @click="$emit('view-lot', lot)"
                      >
                        <v-icon size="15">mdi-eye-outline</v-icon>
                      </v-btn>

                      <v-btn
                        v-if="Number(lot.remaining_weight || 0) > 0"
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#F9A825"
                        :title="tLabel('quick_transfer', 'Quick Transfer')"
                        @click="triggerLotQuickTransfer(lot)"
                      >
                        <v-icon size="15">mdi-swap-horizontal</v-icon>
                      </v-btn>

                      <FileContextMenu :sections="getLotActionSections(lot)">
                        <template #activator="{ props: ctxProps }">
                          <v-btn icon size="x-small" variant="text" v-bind="ctxProps">
                            <v-icon size="16">mdi-dots-vertical</v-icon>
                          </v-btn>
                        </template>
                      </FileContextMenu>
                    </div>
                  </td>
                </template>
              </tr>

              <!-- Expanded Level 2: Articles inside this Tracking Lot -->
              <tr v-if="isLotExpanded(lot)">
                <td :colspan="headers.length" class="pa-3 wh-expanded-articles-cell">
                  <div class="text-caption font-weight-bold text-uppercase mb-2" style="color: #a21ee5;">
                    {{ tLabel('lot_articles_breakdown', 'Chamber & Article Breakdown') }}
                  </div>
                  <div class="overflow-x-auto">
                    <v-table density="compact" class="rounded-xl border bg-surface">
                      <thead>
                        <tr>
                          <th class="text-left text-caption font-weight-bold">{{ tLabel('article', 'Article') }}</th>
                          <th class="text-left text-caption font-weight-bold">{{ tLabel('warehouse', 'Chamber') }}</th>
                          <th class="text-right text-caption font-weight-bold">{{ tLabel('remaining_weight_label', 'Remaining') }}</th>
                          <th class="text-right text-caption font-weight-bold">{{ tLabel('boxes', 'Boxes') }}</th>
                          <th class="text-right text-caption font-weight-bold">{{ tLabel('wap', 'WAP') }}</th>
                          <th class="text-right text-caption font-weight-bold">{{ tLabel('valuation', 'Valuation') }}</th>
                          <th class="text-center text-caption font-weight-bold">{{ tLabel('outflows', 'Outflows') }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <template v-for="art in (lot.articles || [])" :key="art.id">
                          <tr>
                            <td>
                              <div class="font-weight-bold text-caption">{{ art.article_name }}</div>
                              <div class="text-caption text-medium-emphasis" style="font-size: 11px;">
                                {{ articleTypeLabel(art.clean_type) }}
                                <span v-if="art.client_name"> • {{ art.client_name }}</span>
                              </div>
                            </td>
                            <td class="text-caption">{{ art.warehouse_name || '-' }}</td>
                            <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #00897B;">
                              {{ formatWeight(art.remaining_weight) }}
                            </td>
                            <td class="text-right text-caption tabular-nums" style="color: #6D4C41;">
                              {{ formatInteger(art.remaining_boxes) }}
                            </td>
                            <td class="text-right text-caption tabular-nums">
                              {{ formatNumber(art.configured_wap ?? art.wap ?? art.unit_price) }} {{ currency }}
                            </td>
                            <td class="text-right text-caption font-weight-bold tabular-nums" style="color: #E65100;">
                              {{ formatCurrency(art.total_price) }}
                            </td>
                            <td class="text-center">
                              <v-btn
                                size="x-small"
                                variant="tonal"
                                color="#a21ee5"
                                :loading="Boolean(opsLoadingMap[art.id])"
                                class="text-none font-weight-bold"
                                @click="toggleArticleOperations(art)"
                              >
                                <v-icon start size="13">mdi-history</v-icon>
                                {{ art.operations_count || (art.operations?.length || 0) }}
                                {{ tLabel('outflows', 'Outflows') }}
                              </v-btn>
                            </td>
                          </tr>

                          <!-- Lazy-loaded Operations sub-row when expanded (because include_operations=false) -->
                          <tr v-if="expandedOps[art.id]">
                            <td colspan="7" class="pa-2 bg-surface-light">
                              <WarehouseWorkspaceSkeleton
                                v-if="opsLoadingMap[art.id]"
                                variant="timeline"
                                :count="2"
                              />
                              <div v-else-if="getArticleOps(art).length" class="d-flex flex-column ga-1">
                                <div
                                  v-for="op in getArticleOps(art)"
                                  :key="op.id"
                                  class="d-flex align-center justify-space-between text-caption px-2 py-1 rounded border"
                                >
                                  <span>
                                    <strong>{{ formatDate(op.date) }}</strong>
                                    — {{ srcLabel(op.source_type) }} #{{ op.source_id }}
                                    <span v-if="op.client_name" class="text-medium-emphasis">({{ formatPartnerLabel(op.client_name) }})</span>
                                  </span>
                                  <span class="font-weight-bold tabular-nums" style="color: #E65100;">
                                    -{{ formatWeight(op.weight) }} • {{ formatInteger(op.package_count) }} {{ tLabel('boxes', 'Boxes') }}
                                  </span>
                                </div>
                              </div>
                              <div v-else class="text-caption text-medium-emphasis text-center py-2">
                                {{ tLabel('no_operations_recorded', 'No outflows recorded for this article yet.') }}
                              </div>
                            </td>
                          </tr>
                        </template>
                      </tbody>
                    </v-table>
                  </div>
                </td>
              </tr>
            </template>
          </tbody>
        </v-table>
      </div>

      <!-- True Server Pagination Footer -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 px-4 py-3 border-t">
        <div class="d-flex align-center ga-2">
          <span class="text-caption text-medium-emphasis">{{ tLabel('per_page', 'Per page') }}:</span>
          <v-select
            v-model="perPage"
            :items="[15, 25, 50, 100]"
            density="compact"
            variant="outlined"
            rounded
            hide-details
            color="#a21ee5"
            style="width: 96px;"
            @update:modelValue="onPerPageChange"
          />
          <span class="text-caption text-medium-emphasis tabular-nums">
            {{ pagination.total }} {{ tLabel('records', 'Records') }}
          </span>
        </div>

        <v-pagination
          v-model="currentPage"
          :length="pagination.last_page || 1"
          :total-visible="5"
          density="compact"
          active-color="#a21ee5"
          @update:modelValue="fetchLots()"
        />
      </div>
    </v-card>
  </div>
</template>

<script>
import moment from 'moment';
import tableConfigMixin from '@/utils/tableConfigMixin';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import WarehouseWorkspaceSkeleton from '../WarehouseWorkspaceSkeleton.vue';
import { useWarehouseFilters } from '../../composables/useWarehouseFilters';
import { useWarehouseFormatters } from '../../composables/useWarehouseFormatters';
import {
  gqlGetStockParLot,
  gqlGetLotBalanceOperations,
  isCancelError,
} from '@/services/warehouseGraphql';

export default {
  name: 'StockParLotTable',
  components: {
    TableColumnFilter,
    TableColumnManager,
    WarehouseWorkspaceSkeleton,
  },
  mixins: [tableConfigMixin],
  props: {
    stockRegime: { type: String, default: 'all' },
    stockType: { type: String, default: 'all' },
    search: { type: String, default: '' },
    chamberIds: { type: Array, default: () => [] },
    clientId: { type: Number, default: null },
    supplierId: { type: Number, default: null },
  },
  emits: ['view-lot', 'quick-transfer', 'open-traceability-tab', 'print'],
  setup() {
    const filters = useWarehouseFilters();
    const fmt = useWarehouseFormatters();
    return {
      filters,
      ...fmt,
    };
  },
  data() {
    return {
      tableModuleKey: 'warehouse_stock_par_lot',
      today: moment().format('YYYY-MM-DD'),
      loading: false,
      loadError: '',
      lots: [],
      summary: {
        total_remaining_weight: 0,
        total_remaining_boxes: 0,
        total_valuation: 0,
      },
      pagination: { current_page: 1, per_page: 25, total: 0, last_page: 1 },
      currentPage: 1,
      perPage: 25,
      lotStatusFilter: 'in_stock',
      dateFrom: '',
      dateTo: '',
      dateMenuOpen: false,
      dateRangeModel: null,
      columnOrder: null,
      colWidths: {},
      pinState: {},
      colSorts: [{ key: 'date', dir: 'desc' }],
      colFilters: {
        status: [],
        supplier: [],
        chamber: [],
      },
      expanded: {},
      expandedOps: {},
      opsCache: {},
      opsLoadingMap: {},
    };
  },
  computed: {
    allHeaders() {
      return [
        { key: 'expand', title: '', fixed: true, sortable: false, filterable: false },
        { key: 'lot_number', title: this.tLabel('reception_tracking_number', 'Tracking No.'), sortable: true, filterable: false },
        { key: 'status', title: this.tLabel('status', 'Status'), sortable: false, filterable: true },
        { key: 'supplier', title: this.tLabel('supplier_boat_origin', 'Supplier / Origin'), sortable: true, filterable: true },
        { key: 'chamber', title: this.tLabel('warehouse', 'Chamber'), sortable: true, filterable: true },
        { key: 'species', title: this.tLabel('species', 'Species'), sortable: false, filterable: false },
        { key: 'rem_weight', title: this.tLabel('remaining_weight_label', 'Weight (Kg)'), sortable: true, filterable: false },
        { key: 'boxes', title: this.tLabel('boxes', 'Boxes'), sortable: true, filterable: false },
        { key: 'valuation', title: this.tLabel('valuation', 'Valuation'), sortable: true, filterable: false },
        { key: 'actions', title: this.tLabel('actions', 'Actions'), fixed: true, sortable: false, filterable: false },
      ];
    },
    vTableDensity() {
      if (this.tableDensity === 'comfortable') return 'comfortable';
      if (this.tableDensity === 'dense') return 'compact';
      return 'default';
    },
    statusOptions() {
      return [
        { value: 'in_stock', title: this.tLabel('in_stock', 'In Stock') },
        { value: 'depleted', title: this.tLabel('depleted', 'Depleted') },
        { value: 'all', title: this.tLabel('all', 'All Lots') },
      ];
    },
    dateRangeLabel() {
      if (this.dateFrom && this.dateTo) return `${this.dateFrom} → ${this.dateTo}`;
      return this.tLabel('date_range', 'Entry Dates');
    },
    hasActiveColFilters() {
      return Object.values(this.colFilters).some((arr) => Array.isArray(arr) && arr.length > 0);
    },
    isAllExpanded() {
      const items = this.colFilteredItems || [];
      return items.length > 0 && items.every((lot) => Boolean(this.expanded[this.getLotKey(lot)]));
    },
    // Memoized column filter options Map — never scan arrays inside <thead> templates!
    lotFilterOptionsMap() {
      const statusSet = new Map();
      const supplierSet = new Map();
      const chamberSet = new Map();

      (this.lots || []).forEach((lot) => {
        if (lot.status) {
          statusSet.set(lot.status, { value: lot.status, title: this.lotStatusLabel(lot.status) });
        }
        const sup = lot.supplier_name || '-';
        if (sup) {
          supplierSet.set(sup, { value: sup, title: this.formatPartnerLabel(sup) });
        }
        const ch = lot.primary_warehouse || '-';
        if (ch) {
          chamberSet.set(ch, { value: ch, title: ch });
        }
      });

      return {
        status: Array.from(statusSet.values()),
        supplier: Array.from(supplierSet.values()),
        chamber: Array.from(chamberSet.values()),
      };
    },
    colFilteredItems() {
      const st = new Set(this.colFilters.status || []);
      const su = new Set(this.colFilters.supplier || []);
      const ch = new Set(this.colFilters.chamber || []);

      return (this.lots || []).filter((lot) => {
        if (st.size && !st.has(lot.status)) return false;
        if (su.size && !su.has(lot.supplier_name || '-')) return false;
        if (ch.size && !ch.has(lot.primary_warehouse || '-')) return false;
        return true;
      });
    },
  },
  watch: {
    'filters.activeValuationDate.value': 'onFilterTrigger',
    'filters.valuationMode.value': 'onFilterTrigger',
    stockRegime: 'onFilterTrigger',
    stockType: 'onFilterTrigger',
    chamberIds: 'onFilterTrigger',
    clientId: 'onFilterTrigger',
    supplierId: 'onFilterTrigger',
    search() {
      this.debouncedSearch();
    },
  },
  created() {
    this.debouncedSearch = this.filters.createDebouncedFn('stock_par_lot_search', () => {
      this.currentPage = 1;
      this.fetchLots();
    }, 300);
    this.loadTableConfig();
  },
  mounted() {
    this.fetchLots();
  },
  methods: {
    getActionsColWidth() {
      return 126;
    },
    cellText(key, lot) {
      if (key === 'lot_number') return lot.reception_tracking_number || lot.lot_number || '-';
      if (key === 'status') return this.lotStatusLabel(lot.status);
      if (key === 'supplier') return this.formatPartnerLabel(lot.supplier_name);
      if (key === 'chamber') return lot.primary_warehouse || '-';
      if (key === 'species') return this.formatSpeciesPreview(lot);
      if (key === 'rem_weight') return `${this.formatNumber(lot.remaining_weight)} Kg`;
      if (key === 'boxes') return String(lot.remaining_boxes ?? 0);
      if (key === 'valuation') return `${this.formatNumber(lot.total_valuation)} ${this.currency}`;
      return '-';
    },
    formatSpeciesPreview(lot) {
      if (Array.isArray(lot.species_list) && lot.species_list.length) {
        return lot.species_list.slice(0, 2).join(', ') + (lot.species_list.length > 2 ? ` +${lot.species_list.length - 2}` : '');
      }
      return (lot.articles || []).map((a) => a.article_name).slice(0, 2).join(', ') || '-';
    },
    onFilterTrigger() {
      this.currentPage = 1;
      this.fetchLots();
    },
    onPerPageChange() {
      this.currentPage = 1;
      this.fetchLots();
    },
    onDateRangeSelected(range) {
      if (!range?.start || !range?.end) return;
      this.dateFrom = moment(range.start).format('YYYY-MM-DD');
      this.dateTo = moment(range.end).format('YYYY-MM-DD');
      this.dateMenuOpen = false;
      this.onFilterTrigger();
    },
    clearDateRange() {
      this.dateFrom = '';
      this.dateTo = '';
      this.dateRangeModel = null;
      this.dateMenuOpen = false;
      this.onFilterTrigger();
    },
    clearColFilters() {
      this.colFilters = { status: [], supplier: [], chamber: [] };
    },
    resolveApiSortKey(key) {
      const apiSortMap = {
        lot_number: 'date',
        supplier: 'supplier',
        chamber: 'warehouse',
        rem_weight: 'remaining_weight',
        boxes: 'remaining_boxes',
        valuation: 'valuation',
      };
      return apiSortMap[key] || 'date';
    },
    onHeaderSort(key) {
      const mapped = this.resolveApiSortKey(key);
      const current = this.colSorts?.[0];
      const nextDir = (current && current.key === mapped && current.dir === 'desc') ? 'asc' : 'desc';
      this.colSorts = [{ key: mapped, dir: nextDir }];
      this.fetchLots();
    },
    sortIconName(key) {
      const s = this.colSorts?.[0];
      const mapped = this.resolveApiSortKey(key);
      if (!s || s.key !== mapped) return 'mdi-unfold-more-horizontal';
      return s.dir === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down';
    },
    sortIconColor(key) {
      const s = this.colSorts?.[0];
      const mapped = this.resolveApiSortKey(key);
      return (s && s.key === mapped) ? '#a21ee5' : '#546E7A';
    },
    getLotKey(lot) {
      return lot?.lot_number || lot?.raw_lot || lot?.reception_tracking_number || lot?.id;
    },
    isLotExpanded(lot) {
      const key = this.getLotKey(lot);
      return Boolean(key && this.expanded[key]);
    },
    toggleLotExpand(lot) {
      const key = this.getLotKey(lot);
      if (!key) return;
      this.expanded = { ...this.expanded, [key]: !this.expanded[key] };
    },
    toggleExpandAllLots() {
      const openAll = !this.isAllExpanded;
      const next = {};
      if (openAll) {
        this.colFilteredItems.forEach((lot) => {
          const key = this.getLotKey(lot);
          if (key) next[key] = true;
        });
      }
      this.expanded = next;
    },
    getArticleOps(art) {
      if (Array.isArray(this.opsCache[art.id])) return this.opsCache[art.id];
      return Array.isArray(art.operations) ? art.operations : [];
    },
    async toggleArticleOperations(art) {
      const next = !this.expandedOps[art.id];
      this.expandedOps = { ...this.expandedOps, [art.id]: next };
      if (!next) return;
      if (Array.isArray(this.opsCache[art.id]) || (Array.isArray(art.operations) && art.operations.length)) {
        return;
      }

      const signal = this.filters.getAbortSignal(`spl_ops_${art.id}`);
      this.opsLoadingMap = { ...this.opsLoadingMap, [art.id]: true };
      try {
        const ops = await gqlGetLotBalanceOperations(art.id, { signal });
        this.opsCache = { ...this.opsCache, [art.id]: Array.isArray(ops) ? ops : [] };
      } catch (err) {
        if (!isCancelError(err)) {
          this.opsCache = { ...this.opsCache, [art.id]: [] };
        }
      } finally {
        this.opsLoadingMap = { ...this.opsLoadingMap, [art.id]: false };
      }
    },
    triggerLotQuickTransfer(lot) {
      const firstArt = (lot.articles || []).find((a) => Number(a.remaining_weight || 0) > 0) || lot.articles?.[0];
      if (!firstArt) return;
      this.$emit('quick-transfer', {
        balance: firstArt,
        warehouse_id: firstArt.warehouse_id ?? null,
        warehouse_name: firstArt.warehouse_name || lot.primary_warehouse || '',
        stockable_id: firstArt.stockable_id ?? null,
        stockable_type: firstArt.stockable_type || firstArt.clean_type || 'FishType',
        package_type_id: firstArt.package_type_id ?? null,
        article_name: firstArt.article_name || '',
        name: firstArt.article_name || '',
        lot_number: lot.lot_number || lot.reception_tracking_number || lot.raw_lot || '',
        remaining_weight: firstArt.remaining_weight,
        remaining_boxes: firstArt.remaining_boxes,
        package_type_name: firstArt.package_type_name,
        lot,
      });
    },
    getLotActionSections(lot) {
      return [
        {
          key: 'common',
          subheader: this.tLabel('common_actions', 'Actions'),
          items: [
            {
              title: this.tLabel('view_details', 'View Details'),
              icon: 'mdi-eye-outline',
              color: '#1565C0',
              action: () => this.$emit('view-lot', lot),
            },
            {
              title: this.tLabel('open_traceability', 'Full Traceability'),
              icon: 'mdi-timeline-text-outline',
              color: '#00897B',
              action: () => this.$emit('open-traceability-tab', lot),
            },
            {
              title: this.tLabel('quick_transfer', 'Quick Transfer'),
              icon: 'mdi-swap-horizontal',
              color: '#F9A825',
              show: Number(lot.remaining_weight || 0) > 0,
              action: () => this.triggerLotQuickTransfer(lot),
            },
            {
              title: this.tLabel('export_lot_excel', 'Export Excel'),
              icon: 'mdi-microsoft-excel',
              color: '#00897B',
              action: () => this.exportSingleLotToXlsx(lot),
            },
          ],
        },
      ];
    },
    async fetchLots() {
      const signal = this.filters.getAbortSignal('stock_par_lot_list');
      this.loading = true;
      this.loadError = '';
      try {
        const sort = this.colSorts?.[0] || { key: 'date', dir: 'desc' };
        const res = await gqlGetStockParLot({
          warehouse_ids: this.chamberIds?.length ? this.chamberIds : null,
          stock_regime: this.stockRegime || 'all',
          stock_type: this.stockType || 'all',
          client_id: this.clientId || null,
          supplier_id: this.supplierId || null,
          status: this.lotStatusFilter || 'in_stock',
          date: this.filters.activeValuationDate.value,
          valuation_mode: this.filters.valuationMode.value,
          date_from: this.dateFrom || null,
          date_to: this.dateTo || null,
          search: this.search || null,
          page: this.currentPage,
          per_page: this.perPage,
          sort_by: sort.key || 'date',
          sort_dir: sort.dir || 'desc',
          include_operations: false,
          signal,
        });
        this.lots = res?.lots || [];
        this.summary = res?.summary || { total_remaining_weight: 0, total_remaining_boxes: 0, total_valuation: 0 };
        this.pagination = res?.pagination || { current_page: this.currentPage, per_page: this.perPage, total: this.lots.length, last_page: 1 };
      } catch (err) {
        if (isCancelError(err)) return;
        this.loadError = err?.response?.data?.message || err?.message || this.tLabel('error_loading_data', 'Unable to load lots');
      } finally {
        this.loading = false;
      }
    },
    refresh() {
      return this.fetchLots();
    },
  },
};
</script>

<style scoped>
.wh-expanded-table-mode {
  position: fixed;
  inset: 0;
  z-index: 2050;
  background: rgb(var(--v-theme-background));
  padding: 16px;
  overflow-y: auto;
}

.wh-spl-table-scroll {
  overflow-x: auto;
  width: 100%;
  -webkit-overflow-scrolling: touch;
}

.wh-spl-table {
  min-width: 980px;
}

.wh-spl-th {
  position: relative;
  user-select: none;
  white-space: nowrap;
  cursor: pointer;
}

.wh-col-resizer {
  position: absolute;
  top: 0;
  right: 0;
  width: 6px;
  height: 100%;
  cursor: col-resize;
}

.wh-spl-row:hover {
  background: rgba(162, 30, 229, 0.04) !important;
}

.wh-expanded-articles-cell {
  background: rgba(var(--v-theme-on-surface), 0.02);
}
</style>
