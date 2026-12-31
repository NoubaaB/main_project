<template>
<v-card class="ls-card" elevation="0">
  <div class="ls-hero">
    <div class="ls-hero-inner">
      <div class="d-flex align-center ga-4">
        <div class="ls-hero-icon"><v-icon size="28" color="white">mdi-truck-fast</v-icon></div>
        <div>
          <div class="ls-hero-title">{{ $t('shippings') }}</div>
          <div class="text-white text-caption" style="opacity:.8">{{ $t('datatable_shippings') }}</div>
        </div>
      </div>

      <!-- Quick KPI Badges in Hero -->
      <div class="d-flex align-center ga-3 flex-wrap">
        <div class="ls-hero-kpi">
          <span class="ls-kpi-val">{{ colFilteredItems.length }}</span>
          <span class="ls-kpi-lbl">{{ $t('records') }}</span>
        </div>
        <div class="ls-hero-kpi">
          <span class="ls-kpi-val">{{ main.formatDisplayNumber(totalWeight) }} <small>Kg</small></span>
          <span class="ls-kpi-lbl">{{ $t('total_weight') }}</span>
        </div>
        <div class="ls-hero-kpi">
          <span class="ls-kpi-val">{{ main.formatDisplayNumber(totalPrice) }} <small>{{ main.currency }}</small></span>
          <span class="ls-kpi-lbl">{{ $t('total_price') }}</span>
        </div>
        <div class="ls-hero-kpi">
          <span class="ls-kpi-val">{{ totalInvoiced }} / {{ colFilteredItems.length }}</span>
          <span class="ls-kpi-lbl">{{ $t('invoiced') }}</span>
        </div>
      </div>

      <div class="ls-hero-actions">
        <v-btn variant="tonal" color="white" rounded size="small" class="text-none flex-shrink-0" style="white-space: nowrap;" prepend-icon="mdi-refresh" @click="fetchShippings(true)" :loading="loading">{{ $t('refresh') }}</v-btn>
        <v-btn v-if="selected.length && auth.hasPermission('shippings.edit')" variant="tonal" color="white" rounded size="small" class="text-none flex-shrink-0" style="white-space: nowrap;" prepend-icon="mdi-pencil-box-multiple-outline" :disabled="loading" @click="showBulkEdit = true">{{ $t('bulk_edit') }} ({{ selected.length }})</v-btn>
        <v-btn v-if="selected.length && auth.hasPermission('shippings.delete')" variant="tonal" color="error" rounded size="small" class="text-none flex-shrink-0" style="white-space: nowrap;" prepend-icon="mdi-delete" :disabled="loading" @click="confirmBulkDelete">{{ $t('delete_selected') }} ({{ selected.length }})</v-btn>
      </div>
    </div>
  </div>
  <!-- Tab Slider (Matching Activity Breakdown Entity Toggle) -->
  <div class="d-flex align-center justify-space-between mx-4 mt-3">
    <SegmentedPillToggle
      v-model="activeTab"
      :items="sellTabs.map(t => ({ value: t.value, label: $t(t.label), icon: t.icon }))"
      color="#4643a0"
    />
  </div>
  <!-- TAB: List Sell -->
  <v-card-text v-show="activeTab === 0" class="pa-4">
    <!-- Analytics Row: Calendar | Chart | Statistics -->
    <v-row dense class="mb-3">
      <v-col cols="12" md="3" lg="3">
        <div class="ls-panel-card">
          <div class="ls-panel-header d-flex align-center justify-space-between mb-2">
            <div class="d-flex align-center">
              <v-icon size="16" color="#4643a0" class="mr-1">mdi-calendar-range</v-icon>
              <span>{{ $t('date_range') }}</span>
            </div>
            <v-chip v-if="datePreset" size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
              {{ $t(datePreset) }}
            </v-chip>
          </div>
          <!-- Auto-select Date Range Segmented Pill Toggle -->
          <div class="mb-2 d-flex justify-center ls-date-presets-wrapper">
            <SegmentedPillToggle
              v-model="datePreset"
              :items="datePresetOptions"
              color="#4643a0"
              size="x-small"
              block
              @update:model-value="onDatePresetChange"
            />
          </div>
          <DatePicker v-model.range="dateRangeVC" :is-dark="main.is_dark" :locale="main.lang?.short||'en'" mode="date" color="purple" :max-date="new Date()" expanded @update:model-value="onDateRangeChange" />

          <!-- Selected Date Range Display Below VCalendar -->
          <div class="ls-selected-range mt-2 pt-2 border-t d-flex align-center justify-center ga-2 flex-nowrap">
            <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold" :title="$t('start_date')">
              <v-icon start size="12">mdi-calendar-start</v-icon>
              {{ main.formateDate(dateRange[0]) }}
            </v-chip>
            <v-icon size="12" color="grey">mdi-arrow-right</v-icon>
            <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold" :title="$t('end_date')">
              <v-icon start size="12">mdi-calendar-end</v-icon>
              {{ main.formateDate(dateRange[1] || dateRange[0]) }}
            </v-chip>
          </div>
        </div>
      </v-col>
      <v-col cols="12" md="6">
        <div class="ls-panel-card" style="height:100%">
          <div class="ls-panel-header d-flex align-center justify-space-between">
            <div class="d-flex align-center"><v-icon size="16" color="#4643a0" class="mr-1">mdi-chart-areaspline</v-icon><span>{{ $t('analytics') }}</span></div>
            <v-btn-toggle v-model="chartMode" mandatory density="compact" color="#4643a0" variant="outlined" rounded="lg" divided>
              <v-btn value="daily" size="x-small">{{ $t('daily') }}</v-btn>
              <v-btn value="monthly" size="x-small">{{ $t('monthly') }}</v-btn>
              <v-btn value="yearly" size="x-small">{{ $t('yearly') }}</v-btn>
            </v-btn-toggle>
          </div>
          <div v-if="loading" class="d-flex flex-column justify-space-between" style="height: 260px; padding: 16px;">
            <div class="d-flex align-end justify-space-between ga-2" style="height: 200px; width: 100%;">
              <div v-for="b in 12" :key="'ls-chart-skel-' + b" class="skel-bone" :style="{ width: '5%', height: (25 + (b * 19) % 65) + '%', borderRadius: '4px 4px 0 0' }"></div>
            </div>
            <div class="d-flex justify-space-between mt-2">
              <div v-for="t in 6" :key="'ls-chart-lbl-' + t" class="skel-bone" style="width: 36px; height: 10px; border-radius: 4px;"></div>
            </div>
          </div>
          <apexchart v-else-if="chartSeries[0].data.length" type="line" :height="260" :options="chartOptions" :series="chartSeries"></apexchart>
          <div v-else class="d-flex align-center justify-center" style="height:220px;opacity:.4"><v-icon size="48" color="grey">mdi-chart-line-variant</v-icon></div>
        </div>
      </v-col>
      <v-col cols="12" md="3">
        <div class="ls-panel-card ls-stats-panel" style="height:100%;overflow-y:auto">
          <div class="ls-panel-header"><v-icon size="16" color="#4643a0" class="mr-1">mdi-chart-box-outline</v-icon><span>{{ $t('statistics') }}</span></div>
          <div v-if="loading" class="d-flex flex-column py-1">
            <div v-for="s in 3" :key="'ls-skel-stat-' + s" class="ls-stat-item mb-2">
              <div class="d-flex align-center justify-space-between mb-1">
                <div class="skel-bone skel-pill" style="width: 90px; height: 18px;"></div>
                <div class="skel-bone skel-pill" style="width: 40px; height: 18px;"></div>
              </div>
              <div class="skel-bone skel-pill mb-1" style="width: 100%; height: 5px;"></div>
              <div class="d-flex flex-column ga-1">
                <div class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 12px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 50px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 65px; height: 11px;"></div>
                </div>
                <div class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 12px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 60px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 75px; height: 11px;"></div>
                </div>
              </div>
            </div>
            <v-divider class="my-2"></v-divider>
            <div class="d-flex flex-column ga-1">
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 70px; height: 12px;"></div>
                <div class="skel-bone ml-auto" style="width: 80px; height: 12px;"></div>
              </div>
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 65px; height: 12px;"></div>
                <div class="skel-bone ml-auto" style="width: 85px; height: 12px;"></div>
              </div>
            </div>
          </div>
          <template v-else>
            <div v-for="(stat,si) in categoryStats" :key="si" class="ls-stat-item mb-2">
              <div class="d-flex align-center justify-space-between mb-1">
                <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">{{ stat.name }} ({{ stat.count }})</v-chip>
                <v-chip size="x-small" color="#4643a0" variant="elevated" class="font-weight-bold">{{ totalWeight>0?Math.round(stat.weight/totalWeight*1000)/10:0 }}%</v-chip>
              </div>
              <v-progress-linear :model-value="totalWeight>0?(stat.weight/totalWeight*100):0" color="#4643a0" bg-color="#D1C4E9" height="5" rounded class="mb-1"></v-progress-linear>
              <div class="d-flex flex-column ga-1 text-caption">
                <div class="d-flex align-center ga-1"><v-icon size="12" color="#4643a0">mdi-weight-kilogram</v-icon><span class="text-medium-emphasis">{{ $t('weight') }}:</span><b style="color: #4643a0">{{ main.formatDisplayNumber(stat.weight) }} Kg</b></div>
                <div class="d-flex align-center ga-1"><v-icon size="12" color="deep-orange">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('total_price') }}:</span><b class="text-deep-orange">{{ main.formatDisplayNumber(stat.price) }} {{ main.currency }}</b></div>
              </div>
            </div>
            <v-divider class="my-2"></v-divider>
            <div class="d-flex flex-column ga-1">
              <div class="d-flex align-center ga-1"><v-icon size="14" color="#4643a0">mdi-sigma</v-icon><span class="text-caption font-weight-bold">{{ $t('total_weight') }}:</span><b style="color: #4643a0" class="text-caption">{{ main.formatDisplayNumber(totalWeight) }} Kg</b></div>
              <div class="d-flex align-center ga-1"><v-icon size="14" color="deep-orange">mdi-sigma</v-icon><span class="text-caption font-weight-bold">{{ $t('total_price') }}:</span><b class="text-deep-orange text-caption">{{ main.formatDisplayNumber(totalPrice) }} {{ main.currency }}</b></div>
            </div>
          </template>
        </div>
      </v-col>
    </v-row>
    <!-- Table Container (Supports Normal Mode and Expanded Fullscreen Mode) -->
    <div
      class="ls-table-container"
      :class="{
        'ls-fullscreen-mode': isExpandedView,
        ['density-' + tableDensity]: true,
      }"
    >
      <!-- Unified Command & Filter Toolbar (Normal + Expanded View) -->
      <div class="ls-toolbar erp-dt-toolbar pa-3 mb-3 rounded-xl">
        <!-- Expanded View Context Header Strip -->
        <div v-if="isExpandedView" class="erp-dt-fs-strip">
          <div class="d-flex align-center ga-2 flex-wrap">
            <div class="d-flex align-center ga-2 mr-1">
              <v-avatar size="32" color="#4643a0" variant="flat" rounded="lg">
                <v-icon size="18" color="white">mdi-truck-fast</v-icon>
              </v-avatar>
              <div>
                <div class="text-caption font-weight-bold text-shipping" style="line-height: 1.2;">{{ $t('shippings') }}</div>
                <div class="text-caption text-medium-emphasis" style="font-size: 10px !important;">{{ $t('expand_view') }}</div>
              </div>
            </div>

            <v-chip size="small" rounded="pill" variant="tonal" color="#4643a0" class="font-weight-bold">
              <v-icon start size="14">mdi-counter</v-icon>
              {{ colFilteredItems.length }} / {{ shippings.length }} {{ $t('records') }}
            </v-chip>
            <v-chip size="small" rounded="pill" variant="tonal" color="#4643a0" class="font-weight-bold">
              <v-icon start size="14">mdi-weight-kilogram</v-icon>
              {{ main.formatDisplayNumber(totalWeight) }} Kg
            </v-chip>
            <v-chip size="small" rounded="pill" variant="tonal" color="#4643a0" class="font-weight-bold">
              <v-icon start size="14">mdi-cash</v-icon>
              {{ main.formatDisplayNumber(totalPrice) }} {{ main.currency }}
            </v-chip>
            <v-chip v-if="totalInvoiced > 0" size="small" rounded="pill" variant="tonal" color="#00838F" class="font-weight-bold">
              <v-icon start size="14">mdi-check-decagram</v-icon>
              {{ totalInvoiced }} {{ $t('invoiced') }}
            </v-chip>
            <v-chip
              v-if="priceMismatchCount > 0 || priceMismatchOnly"
              size="small"
              rounded="pill"
              :variant="priceMismatchOnly ? 'flat' : 'tonal'"
              color="#F59E0B"
              class="font-weight-bold cursor-pointer"
              :class="{ 'text-white': priceMismatchOnly }"
              @click="priceMismatchOnly = !priceMismatchOnly"
            >
              <v-icon start size="14">mdi-tag-alert-outline</v-icon>
              {{ $t('pkg_price_mismatches_filter') }} ({{ priceMismatchCount }})
            </v-chip>
          </div>

          <v-btn
            variant="flat"
            color="error"
            rounded="pill"
            size="small"
            prepend-icon="mdi-fullscreen-exit"
            class="erp-dt-btn font-weight-bold text-white shadow-sm"
            @click="exitExpandedView"
          >
            {{ $t('exit_expand_view') }}
            <v-chip size="x-small" color="white" variant="outlined" class="ml-1 font-weight-bold px-1" style="height: 18px; font-size: 10px;">ESC</v-chip>
          </v-btn>
        </div>

        <!-- Main Command Row -->
        <div class="erp-dt-row-main">
          <!-- Left Side: Quick Search, Spotlight, Filters, Invoices & Bulk Actions -->
          <div class="erp-dt-left">
            <v-text-field
              v-model="searchQuery"
              prepend-inner-icon="mdi-magnify"
              :placeholder="$t('search_records_placeholder')"
              density="compact"
              variant="outlined"
              rounded="pill"
              hide-details
              clearable
              color="#4643a0"
              class="erp-dt-search text-shipping"
            ></v-text-field>

            <!-- Invoice Spotlight Filter -->
            <div class="erp-invoice-spotlight" role="group" :aria-label="$t('invoice_state')">
              <button
                type="button"
                class="erp-invoice-spotlight__btn"
                :class="{ 'erp-invoice-spotlight__btn--active': invoiceStatusFilter === 'all' }"
                :aria-pressed="invoiceStatusFilter === 'all'"
                @click="invoiceStatusFilter = 'all'"
              >
                <span>{{ $t('all') }}</span>
                <span class="erp-spotlight-count">{{ spotlightCounts.all }}</span>
              </button>
              <button
                type="button"
                class="erp-invoice-spotlight__btn erp-invoice-spotlight__btn--client"
                :class="{ 'erp-invoice-spotlight__btn--active': invoiceStatusFilter === 'invoiced' }"
                :aria-pressed="invoiceStatusFilter === 'invoiced'"
                @click="invoiceStatusFilter = 'invoiced'"
              >
                <v-icon size="13" color="#00838F">mdi-check-decagram</v-icon>
                <span>{{ $t('invoiced') }}</span>
                <span class="erp-spotlight-count erp-spotlight-count--client">{{ spotlightCounts.invoiced }}</span>
              </button>
              <button
                type="button"
                class="erp-invoice-spotlight__btn"
                :class="{ 'erp-invoice-spotlight__btn--active': invoiceStatusFilter === 'not_invoiced' }"
                :aria-pressed="invoiceStatusFilter === 'not_invoiced'"
                @click="invoiceStatusFilter = 'not_invoiced'"
              >
                <v-icon size="13">mdi-clock-outline</v-icon>
                <span>{{ $t('not_invoiced') }}</span>
                <span class="erp-spotlight-count">{{ spotlightCounts.not_invoiced }}</span>
              </button>
            </div>

            <!-- Unit Price Mismatch Quick-Filter Pill -->
            <v-btn
              v-if="priceMismatchCount > 0 || priceMismatchOnly"
              :variant="priceMismatchOnly ? 'flat' : 'tonal'"
              color="#F59E0B"
              rounded="pill"
              size="small"
              class="erp-dt-btn font-weight-bold"
              :class="{ 'text-white': priceMismatchOnly }"
              prepend-icon="mdi-tag-alert-outline"
              @click="priceMismatchOnly = !priceMismatchOnly"
            >
              {{ $t('pkg_price_mismatches_filter') }}
              <v-badge
                :content="priceMismatchCount"
                :color="priceMismatchOnly ? '#B45309' : '#F59E0B'"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <v-btn
              :variant="showAdvanced ? 'flat' : 'tonal'"
              :color="showAdvanced ? '#4643a0' : undefined"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              :class="{ 'text-white': showAdvanced }"
              @click="showAdvanced = !showAdvanced"
              :prepend-icon="showAdvanced ? 'mdi-filter-check' : 'mdi-filter-variant'"
            >
              {{ $t('advanced_filters') }}
              <v-badge
                v-if="activeFilterCount > 0"
                :content="activeFilterCount"
                :color="showAdvanced ? '#372e7d' : '#4643a0'"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <v-tooltip location="top" :disabled="canSetupInvoice">
              <template #activator="{ props: invTipProps }">
                <span v-bind="invTipProps" class="d-inline-flex">
                  <v-btn
                    :variant="showInvoice ? 'flat' : 'tonal'"
                    color="#00838F"
                    rounded="pill"
                    size="small"
                    class="erp-dt-btn"
                    :class="{ 'text-white': showInvoice }"
                    :disabled="!canSetupInvoice"
                    @click="showInvoice = !showInvoice"
                    prepend-icon="mdi-receipt-text-outline"
                  >
                    {{ $t('client_invoices') }}
                    <v-badge
                      v-if="uninvoicedSelectedShippings.length"
                      :content="uninvoicedSelectedShippings.length"
                      color="#00838F"
                      inline
                      class="ml-1"
                    ></v-badge>
                  </v-btn>
                </span>
              </template>
              <span>{{ $t('select_uninvoiced_to_invoice') }}</span>
            </v-tooltip>

            <v-btn
              v-if="selected.length && auth.hasPermission('shippings.edit')"
              variant="flat"
              color="#4643a0"
              rounded="pill"
              size="small"
              class="erp-dt-btn text-white font-weight-bold"
              prepend-icon="mdi-pencil-box-multiple-outline"
              :disabled="loading"
              @click="showBulkEdit = true"
            >
              {{ $t('bulk_edit') }} ({{ selected.length }})
            </v-btn>

            <v-btn
              v-if="selected.length && auth.hasPermission('shippings.delete')"
              variant="tonal"
              color="error"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              prepend-icon="mdi-delete"
              :disabled="loading"
              @click="confirmBulkDelete"
            >
              {{ $t('delete_selected') }} ({{ selected.length }})
            </v-btn>

            <v-btn
              v-if="activeFilterCount > 0"
              variant="tonal"
              color="warning"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              prepend-icon="mdi-filter-off"
              @click="clearAllFilters"
            >
              {{ $t('clear_filters') }}
            </v-btn>
          </div>

          <!-- Right Side: Records Counter, Density, Row Expander, Columns Manager, Export & Expand View -->
          <div class="erp-dt-right">
            <v-chip v-if="!isExpandedView" size="small" rounded="pill" variant="tonal" color="#4643a0" class="font-weight-medium">
              {{ colFilteredItems.length }} / {{ shippings.length }} {{ $t('records') }}
            </v-chip>

            <div class="erp-dt-divider"></div>

            <!-- Table Density Selector -->
            <div class="erp-dt-density-group" role="group" :aria-label="$t('density_toggle')">
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
                :color="tableDensity === 'comfortable' ? '#4643a0' : 'grey'"
                :class="{ 'text-white': tableDensity === 'comfortable' }"
                :title="$t('density_comfortable')"
                @click="setTableDensity('comfortable')"
              >
                <v-icon size="15">mdi-view-headline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'compact' ? 'flat' : 'text'"
                :color="tableDensity === 'compact' ? '#4643a0' : 'grey'"
                :class="{ 'text-white': tableDensity === 'compact' }"
                :title="$t('density_compact')"
                @click="setTableDensity('compact')"
              >
                <v-icon size="15">mdi-view-agenda-outline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'dense' ? 'flat' : 'text'"
                :color="tableDensity === 'dense' ? '#4643a0' : 'grey'"
                :class="{ 'text-white': tableDensity === 'dense' }"
                :title="$t('density_dense')"
                @click="setTableDensity('dense')"
              >
                <v-icon size="15">mdi-view-sequential-outline</v-icon>
              </v-btn>
            </div>

            <!-- Expand / Collapse All Details Button -->
            <v-btn
              :variant="isAllExpanded ? 'flat' : 'tonal'"
              :color="isAllExpanded ? 'warning' : '#4643a0'"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
              @click="toggleExpandAll"
            >
              <v-icon size="16" class="mr-1">{{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}</v-icon>
              {{ isAllExpanded ? $t('collapse_all') : $t('expand_all') }}
              <v-badge
                v-if="expandedCount > 0"
                :content="expandedCount"
                :color="isAllExpanded ? 'warning' : '#4643a0'"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <!-- Columns Manager -->
            <TableColumnManager
              :columns="configColumns"
              :color="moduleColor"
              :hidden-columns="hiddenColumns"
              :pin-state="pinState"
              @toggle-visibility="toggleColumnVisibility"
              @show-all="showAllColumns"
              @hide-all="hideAllColumns"
              @move-up="moveColumnUp"
              @move-down="moveColumnDown"
              @set-pin="setPin($event.key, $event.side)"
              @reset="resetTableConfig"
              @reorder="onColumnManagerReorder"
            />

            <!-- Export Menu (Excel & CSV) -->
            <v-menu location="bottom end" :close-on-content-click="true">
              <template #activator="{ props: expProps }">
                <v-btn
                  v-bind="expProps"
                  variant="tonal"
                  color="#4CAF50"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-file-export-outline"
                  class="erp-dt-btn"
                >
                  {{ $t('export') || 'Export' }}
                  <v-icon end size="14">mdi-chevron-down</v-icon>
                </v-btn>
              </template>
              <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                <v-list-item prepend-icon="mdi-file-excel-outline" @click="exportTableToExcel()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: colFilteredItems.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item prepend-icon="mdi-file-delimited-outline" @click="exportTableToCsv()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: colFilteredItems.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
                <v-divider v-if="selected.length" class="my-1"></v-divider>
                <v-list-item v-if="selected.length" prepend-icon="mdi-file-excel-outline" @click="exportSelectedToExcel">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item v-if="selected.length" prepend-icon="mdi-file-delimited-outline" @click="exportSelectedToCsv">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>

            <!-- Expand View Button -->
            <v-btn
              v-if="!isExpandedView"
              variant="elevated"
              color="#4643a0"
              rounded="pill"
              size="small"
              class="erp-dt-btn text-white font-weight-bold"
              prepend-icon="mdi-arrow-expand-all"
              :title="$t('expand_view')"
              @click="toggleExpandedView"
            >
              {{ $t('expand_view') }}
            </v-btn>
          </div>
        </div>

        <v-alert v-if="uninvoicedSelectedShippings.length && !canSetupInvoice" type="warning" density="compact" variant="tonal" class="mt-2 text-caption" closable>
          {{ $t('selected_shippings_different_clients') }}
        </v-alert>

        <!-- Advanced Filters Expandable Panel -->
        <v-expand-transition>
          <div v-if="showAdvanced" class="adv-panel erp-dt-adv-drawer pa-4 mt-2 rounded-xl">
          <!-- Advanced Filter Header -->
          <div class="d-flex align-center justify-space-between mb-3 pb-2 border-b">
            <div class="d-flex align-center ga-2">
              <v-avatar size="28" color="#4643a0" variant="tonal" rounded="lg">
                <v-icon size="16" color="#4643a0">mdi-filter-cog-outline</v-icon>
              </v-avatar>
              <div>
                <span class="text-subtitle-2 font-weight-bold text-shipping">{{ $t('advanced_filters') }}</span>
                <span class="text-caption text-medium-emphasis ml-2">{{ $t('active_advanced_filters') }}: <b>{{ activeAdvFilterCount }}</b></span>
              </div>
            </div>

            <div class="d-flex align-center ga-1">
              <v-btn
                v-if="activeAdvFilterCount > 0"
                variant="tonal"
                color="warning"
                size="small"
                rounded="lg"
                prepend-icon="mdi-filter-off"
                @click="clearAdvFilters"
              >
                {{ $t('clear_advanced_filters') }}
              </v-btn>
              <v-btn
                icon="mdi-close"
                size="small"
                variant="text"
                @click="showAdvanced = false"
              ></v-btn>
            </div>
          </div>

          <!-- Primary Multi-Filter Controls (Row 1) -->
          <v-row dense class="mb-2">
            <!-- Designation / Article Types (Multi-Filter) -->
            <v-col cols="12" md="6">
              <v-autocomplete
                v-model="advFilter.articleTypes"
                :items="articleTypeOptions"
                item-title="title"
                item-value="value"
                :label="$t('article_types')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#4643a0"
                class="text-shipping"
                hide-details
                clearable
                multiple
                chips
                closable-chips
                prepend-inner-icon="mdi-shape-outline"
                :placeholder="$t('all_types')"
              >
                <template #chip="{ item, props }">
                  <v-chip
                    v-bind="props"
                    color="#4643a0"
                    variant="tonal"
                    size="small"
                    class="font-weight-medium"
                    rounded="lg"
                  >
                    <v-icon start size="14">{{ item.raw.icon }}</v-icon>
                    {{ item.title }}
                  </v-chip>
                </template>
                <template #item="{ props, item }">
                  <v-list-item v-bind="props" :title="item.title">
                    <template #prepend>
                      <v-icon size="18" color="#4643a0" class="mr-2">{{ item.raw.icon }}</v-icon>
                    </template>
                  </v-list-item>
                </template>
              </v-autocomplete>
            </v-col>

            <!-- Warehouses (Multi-Filter) -->
            <v-col cols="12" md="6">
              <v-autocomplete
                v-model="advFilter.warehouses"
                :items="warehouseOptions"
                item-title="title"
                item-value="value"
                :label="$t('warehouse')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#4643a0"
                class="text-shipping"
                hide-details
                clearable
                multiple
                chips
                closable-chips
                prepend-inner-icon="mdi-warehouse"
              >
                <template #chip="{ item, props }">
                  <v-chip
                    v-bind="props"
                    color="#4643a0"
                    variant="tonal"
                    size="small"
                    class="font-weight-medium"
                    rounded="lg"
                  >
                    <v-icon start size="14">mdi-warehouse</v-icon>
                    {{ item.title }}
                  </v-chip>
                </template>
              </v-autocomplete>
            </v-col>
          </v-row>

          <!-- Contextual Sub-Filters: Fish Specifications -->
          <v-expand-transition>
            <div
              v-if="!advFilter.articleTypes?.length || advFilter.articleTypes.includes('FishType')"
              class="subfilter-card pa-3 rounded-lg mb-2"
              style="background: rgba(70, 67, 160, 0.04); border: 1px solid rgba(70, 67, 160, 0.18);"
            >
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center ga-1 text-caption font-weight-bold text-shipping">
                  <v-icon size="15" color="#4643a0">mdi-fish</v-icon>
                  <span>{{ $t('fish_filters') }}</span>
                  <v-chip size="x-small" color="#4643a0" variant="tonal" class="ml-1 font-weight-medium">
                    {{ fishTypeOptions.length }} {{ $t('in_table') }}
                  </v-chip>
                </div>
                <span class="text-caption text-medium-emphasis" style="font-size: 11px;">
                  {{ $t('cascading_hint') }}
                </span>
              </div>
              <v-row dense>
                <!-- Cascading Step 1: Fish Family -->
                <v-col cols="12" md="4" sm="6">
                  <v-autocomplete
                    v-model="advFilter.fishFamilies"
                    :items="fishFamilyOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_family')"
                    :placeholder="$t('select_fish_family')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-family-tree"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#4643a0" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">mdi-family-tree</v-icon>
                        {{ item.raw.rawTitle || item.title }}
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title">
                        <template #prepend>
                          <v-icon size="16" color="#4643a0" class="mr-2">mdi-family-tree</v-icon>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>

                <!-- Cascading Step 2: Fresh / Frozen State -->
                <v-col cols="12" md="4" sm="6">
                  <v-autocomplete
                    v-model="advFilter.fishFreshFrozen"
                    :items="fishFreshFrozenOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_type_fresh_frozen')"
                    :placeholder="$t('fish_type_fresh_frozen')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-snowflake"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#4643a0" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">{{ item.raw.icon || 'mdi-snowflake' }}</v-icon>
                        {{ item.raw.rawTitle || item.title }}
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title">
                        <template #prepend>
                          <v-icon size="16" color="#4643a0" class="mr-2">{{ item.raw.icon || 'mdi-snowflake' }}</v-icon>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>

                <!-- Cascading Step 3: Process Type -->
                <v-col cols="12" md="4" sm="12">
                  <v-autocomplete
                    v-model="advFilter.fishProcessTypes"
                    :items="fishProcessTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_process_type')"
                    :placeholder="$t('select_fish_process_type')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-cog-outline"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#4643a0" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">mdi-cog-outline</v-icon>
                        {{ item.raw?.rawTitle || resolveFishProcessTypeName(item.value) }}
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw?.rawTitle || item.title">
                        <template #prepend>
                          <v-icon size="16" color="#4643a0" class="mr-2">mdi-cog-outline</v-icon>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
                            {{ item.raw?.count ?? 0 }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>

                <!-- Cascading Step 4: Specific Fish Types Autocomplete (Crosses all active filters!) -->
                <v-col cols="12" class="mt-1">
                  <v-autocomplete
                    v-model="advFilter.fishTypes"
                    :items="fishTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_types')"
                    :placeholder="$t('select_fish_types')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-fish"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#4643a0" variant="tonal" size="small" rounded="lg" class="font-weight-medium">
                        <v-icon start size="13">mdi-fish</v-icon>
                        <span>{{ item.raw.rawTitle || item.title }}</span>
                        <v-badge
                          :content="item.raw.count"
                          inline
                          color="#4643a0"
                          class="ml-1"
                        ></v-badge>
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title" :subtitle="item.raw.subtitle">
                        <template #prepend>
                          <v-avatar size="24" color="#4643a0" variant="tonal" rounded="md" class="mr-2">
                            <v-icon size="14" color="#4643a0">mdi-fish</v-icon>
                          </v-avatar>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <!-- Contextual Sub-Filters: Guano Specifications -->
          <v-expand-transition>
            <div
              v-if="!advFilter.articleTypes?.length || advFilter.articleTypes.includes('GuanoType')"
              class="subfilter-card pa-3 rounded-lg mb-2"
              style="background: rgba(76, 175, 80, 0.04); border: 1px solid rgba(76, 175, 80, 0.18);"
            >
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center ga-1 text-caption font-weight-bold text-success">
                  <v-icon size="15" color="success">mdi-leaf</v-icon>
                  <span>{{ $t('guano_filters') }}</span>
                  <v-chip size="x-small" color="success" variant="tonal" class="ml-1 font-weight-medium">
                    {{ guanoTypeOptions.length }} {{ $t('in_table') }}
                  </v-chip>
                </div>
              </div>
              <v-row dense>
                <v-col cols="12">
                  <v-autocomplete
                    v-model="advFilter.guanoTypes"
                    :items="guanoTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('guano_type')"
                    :placeholder="$t('select_guano_types')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-leaf"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="success" variant="tonal" size="small" rounded="lg" class="font-weight-medium">
                        <v-icon start size="13">mdi-leaf</v-icon>
                        <span>{{ item.raw.rawTitle || item.title }}</span>
                        <v-badge :content="item.raw.count" inline color="success" class="ml-1"></v-badge>
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title" :subtitle="item.raw.subtitle">
                        <template #prepend>
                          <v-avatar size="24" color="success" variant="tonal" rounded="md" class="mr-2">
                            <v-icon size="14" color="success">mdi-leaf</v-icon>
                          </v-avatar>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <!-- Contextual Sub-Filters: Packaging Specifications -->
          <v-expand-transition>
            <div
              v-if="!advFilter.articleTypes?.length || advFilter.articleTypes.includes('PackageType')"
              class="subfilter-card pa-3 rounded-lg mb-2"
              style="background: rgba(120, 144, 156, 0.06); border: 1px solid rgba(120, 144, 156, 0.2);"
            >
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center ga-1 text-caption font-weight-bold text-blue-grey">
                  <v-icon size="15" color="blue-grey">mdi-package-variant-closed</v-icon>
                  <span>{{ $t('package_filters') }}</span>
                  <v-chip size="x-small" color="blue-grey" variant="tonal" class="ml-1 font-weight-medium">
                    {{ packageTypeOptions.length }} {{ $t('in_table') }}
                  </v-chip>
                </div>
              </div>
              <v-row dense>
                <v-col cols="12">
                  <v-autocomplete
                    v-model="advFilter.packageTypes"
                    :items="packageTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('package_type')"
                    :placeholder="$t('select_package_types')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-package-variant"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="blue-grey" variant="tonal" size="small" rounded="lg" class="font-weight-medium">
                        <v-icon start size="13">mdi-package-variant</v-icon>
                        <span>{{ item.raw.rawTitle || item.title }}</span>
                        <v-badge :content="item.raw.count" inline color="blue-grey" class="ml-1"></v-badge>
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title" :subtitle="item.raw.subtitle">
                        <template #prepend>
                          <v-avatar size="24" color="blue-grey" variant="tonal" rounded="md" class="mr-2">
                            <v-icon size="14" color="blue-grey">mdi-package-variant</v-icon>
                          </v-avatar>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="blue-grey" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <!-- Active Filter Chips Strip -->
          <div v-if="activeAdvFilterCount > 0" class="active-chips-strip d-flex align-center flex-wrap ga-1 pt-2 border-t mt-2">
            <span class="text-caption font-weight-medium text-medium-emphasis mr-1 d-flex align-center ga-1">
              <v-icon size="12">mdi-tag-multiple-outline</v-icon>
              {{ $t('active_advanced_filters') }}:
            </span>
            <v-chip
              v-for="at in (advFilter.articleTypes || [])"
              :key="'at_' + at"
              size="x-small"
              rounded="lg"
              color="#4643a0"
              variant="flat"
              closable
              @click:close="removeAdvFilterItem('articleTypes', at)"
            >
              {{ at }}
            </v-chip>
            <v-chip
              v-for="wid in (advFilter.warehouses || [])"
              :key="'w_' + wid"
              size="x-small"
              rounded="lg"
              color="#4643a0"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('warehouses', wid)"
            >
              {{ warehouseOptions.find(w => w.value === wid)?.rawTitle || wid }}
            </v-chip>
            <v-chip
              v-for="fid in (advFilter.fishFamilies || [])"
              :key="'ff_' + fid"
              size="x-small"
              rounded="lg"
              color="#4643a0"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('fishFamilies', fid)"
            >
              {{ fishFamilyOptions.find(f => f.value === fid)?.rawTitle || fid }}
            </v-chip>
            <v-chip
              v-for="ff in (advFilter.fishFreshFrozen || [])"
              :key="'fff_' + ff"
              size="x-small"
              rounded="lg"
              color="#4643a0"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('fishFreshFrozen', ff)"
            >
              {{ ff === 'frozen' ? $t('frozen') : $t('fresh') }}
            </v-chip>
            <v-chip
              v-for="pid in (advFilter.fishProcessTypes || [])"
              :key="'fpt_' + pid"
              size="x-small"
              rounded="lg"
              color="#4643a0"
              variant="tonal"
              prepend-icon="mdi-cog-outline"
              closable
              @click:close="removeAdvFilterItem('fishProcessTypes', pid)"
            >
              {{ resolveFishProcessTypeName(pid) }}
            </v-chip>
            <v-chip
              v-for="ftid in (advFilter.fishTypes || [])"
              :key="'ft_' + ftid"
              size="x-small"
              rounded="lg"
              color="#4643a0"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('fishTypes', ftid)"
            >
              <v-icon start size="11">mdi-fish</v-icon>
              {{ fishTypeOptions.find(ft => ft.value === ftid)?.rawTitle || ftid }}
            </v-chip>
            <v-chip
              v-for="gid in (advFilter.guanoTypes || [])"
              :key="'gt_' + gid"
              size="x-small"
              rounded="lg"
              color="success"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('guanoTypes', gid)"
            >
              {{ guanoTypeOptions.find(g => g.value === gid)?.rawTitle || gid }}
            </v-chip>
            <v-chip
              v-for="ptid in (advFilter.packageTypes || [])"
              :key="'pt_' + ptid"
              size="x-small"
              rounded="lg"
              color="blue-grey"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('packageTypes', ptid)"
            >
              {{ packageTypeOptions.find(p => p.value === ptid)?.rawTitle || ptid }}
            </v-chip>
          </div>
        </div>
      </v-expand-transition>

      <!-- Invoice Setup Expandable Panel -->
      <v-expand-transition>
        <div v-if="showInvoice && uninvoicedSelectedShippings.length" class="inv-panel erp-inv-panel erp-inv-panel--client">
          <div class="erp-inv-panel__header">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-avatar size="30" color="#00838F" variant="flat" rounded="lg">
                <v-icon size="17" color="white">mdi-receipt-text-plus-outline</v-icon>
              </v-avatar>
              <span class="text-subtitle-2 font-weight-bold" style="color: #00838F;">{{ $t('create_client_invoice') }}</span>
              <v-chip size="x-small" color="#00838F" variant="tonal" rounded="pill" class="font-weight-bold">
                {{ uninvoicedSelectedShippings.length }} {{ $t('records_selected') }}
              </v-chip>
              <v-chip v-if="invoiceClients.length" size="x-small" color="#00838F" variant="outlined" rounded="pill" class="font-weight-medium" prepend-icon="mdi-account-outline">
                {{ invoiceClients.join(', ') }}
              </v-chip>
            </div>
            <v-btn
              icon="mdi-close"
              size="x-small"
              variant="text"
              color="#00838F"
              :title="$t('cancel')"
              @click="cancelInvoice"
            ></v-btn>
          </div>

          <v-row dense align="center">
            <v-col cols="12" sm="6" md="2">
              <DatePicker v-model="invForm.date" :is-dark="main.is_dark" :locale="main.lang?.short || 'en'" mode="date" color="teal" :disabled-dates="invDisabledDates" :min-date="invMinDate" :max-date="invMaxDate">
                <template #default="{ togglePopover, inputValue }">
                  <v-text-field
                    :model-value="inputValue"
                    :label="$t('invoice_date')"
                    variant="outlined"
                    density="compact"
                    rounded="pill"
                    color="#00838F"
                    hide-details
                    readonly
                    prepend-inner-icon="mdi-calendar"
                    @click="togglePopover"
                  ></v-text-field>
                </template>
              </DatePicker>
            </v-col>
            <v-col cols="12" sm="6" md="3">
              <v-text-field
                :model-value="invoiceClients.join(', ')"
                :label="$t('clients')"
                variant="outlined"
                density="compact"
                rounded="pill"
                color="#00838F"
                hide-details
                readonly
                prepend-inner-icon="mdi-account-outline"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6" md="2">
              <v-autocomplete
                v-model="invForm.type_invoice"
                :items="[{ title: $t('local'), value: 'local' }, { title: $t('export_type'), value: 'export' }]"
                :label="$t('invoice_type')"
                variant="outlined"
                density="compact"
                rounded="pill"
                color="#00838F"
                hide-details
                prepend-inner-icon="mdi-file-document-outline"
                @update:model-value="onTypeInvoiceChange"
              ></v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6" md="2">
              <v-text-field
                :model-value="invForm.tax_percentage"
                @update:model-value="onInvTvaChange"
                :label="$t('tva_rate')"
                variant="outlined"
                density="compact"
                rounded="pill"
                color="#00838F"
                hide-details
                type="number"
                min="0"
                max="100"
                step="0.5"
                suffix="%"
                prepend-inner-icon="mdi-percent-outline"
                :clearable="invTaxOverridden"
                @click:clear="resetInvTvaOverride"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6" md="3">
              <v-combobox
                v-model="invForm.trackingNumbers"
                :label="$t('invoice_tracking_number')"
                variant="outlined"
                density="compact"
                rounded="pill"
                color="#00838F"
                hide-details
                multiple
                chips
                closable-chips
                :loading="invChecking"
                prepend-inner-icon="mdi-barcode"
                @update:model-value="onTrackingUpdate"
              ></v-combobox>
            </v-col>
          </v-row>

          <!-- ═══ EXPORT INFORMATION PANEL ═══ -->
          <v-expand-transition>
            <div v-if="invForm.type_invoice === 'export'" class="mt-3">
              <v-divider class="mb-3" color="#00838F" thickness="2" opacity="0.4"></v-divider>
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                <div class="text-subtitle-2 font-weight-bold" style="color: #00838F;"><v-icon size="18" class="mr-1" color="#00838F">mdi-file-export-outline</v-icon>{{ $t('export_invoice_info') }}</div>
                <v-chip size="x-small" color="success" variant="tonal" rounded="pill" class="font-weight-bold">
                  {{ $t('export_zero_tva_note') }}
                </v-chip>
              </div>

              <v-row dense>
                <!-- Incoterm -->
                <v-col cols="12" sm="4">
                  <v-autocomplete v-model="invForm.incoterm" :items="['FOB','C&F','CIF']" :label="$t('select_incoterm')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details prepend-inner-icon="mdi-checkbox-marked-circle-outline"></v-autocomplete>
                </v-col>
                <!-- Currency -->
                <v-col cols="12" sm="4">
                  <v-autocomplete v-model="invForm.currency" :items="['USD','EUR','GBP','MAD','XOF','GHS','NGN','ZAR','CNY','JPY']" :label="$t('select_currency')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details prepend-inner-icon="mdi-currency-usd"></v-autocomplete>
                </v-col>
                <!-- Total Gross Weight -->
                <v-col cols="12" sm="4">
                  <v-text-field v-model.number="invForm.total_gross_weight" :label="$t('total_gross_weight')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details type="number" prepend-inner-icon="mdi-weight-kilogram"></v-text-field>
                </v-col>
              </v-row>

              <v-row dense class="mt-1">
                <v-col cols="12">
                  <v-text-field v-model="invForm.shipment_country" :label="$t('shipment_country')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details prepend-inner-icon="mdi-flag"></v-text-field>
                </v-col>
              </v-row>

              <!-- Intermediary Info -->
              <div class="text-caption font-weight-bold mt-3 mb-1" style="color: #00838F;"><v-icon size="14" class="mr-1" color="#00838F">mdi-domain</v-icon>{{ $t('intermediary_information') }}</div>
              <v-row dense>
                <v-col cols="12" sm="4"><v-text-field v-model="invForm.intermediary_company" :label="$t('intermediary_company')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details></v-text-field></v-col>
                <v-col cols="12" sm="4"><v-text-field v-model="invForm.intermediary_address" :label="$t('intermediary_address')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details></v-text-field></v-col>
                <v-col cols="12" sm="4"><v-text-field v-model="invForm.intermediary_country" :label="$t('intermediary_country')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details></v-text-field></v-col>
              </v-row>

              <!-- Destination Info -->
              <div class="text-caption font-weight-bold mt-3 mb-1" style="color: #00838F;"><v-icon size="14" class="mr-1" color="#00838F">mdi-map-marker</v-icon>{{ $t('destination_information') }}</div>
              <v-row dense>
                <v-col cols="12" sm="4"><v-text-field v-model="invForm.destination_company" :label="$t('destination_company')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details></v-text-field></v-col>
                <v-col cols="12" sm="4"><v-text-field v-model="invForm.destination_address" :label="$t('destination_address')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details></v-text-field></v-col>
                <v-col cols="12" sm="4"><v-text-field v-model="invForm.destination_country" :label="$t('destination_country')" variant="outlined" density="compact" rounded="pill" color="#00838F" hide-details></v-text-field></v-col>
              </v-row>

              <!-- Export Detail Lines -->
              <div class="text-caption font-weight-bold mt-3 mb-1" style="color: #00838F;"><v-icon size="14" class="mr-1" color="#00838F">mdi-format-list-numbered</v-icon>{{ $t('export_details') }}</div>
              <div class="export-detail-table-wrap">
                <table class="export-detail-table">
                  <thead>
                    <tr>
                      <th>#</th>
                      <th>{{ $t('description') }}</th>
                      <th>{{ $t('container_or_truck_id') }}</th>
                      <th>{{ $t('weight_metric_ton') }}</th>
                      <th>{{ $t('unit_price_per_ton') }}</th>
                      <th>{{ $t('total_price') }} ({{ invForm.currency || '-' }})</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(line, idx) in invForm.export_details" :key="idx">
                      <td class="text-center">{{ idx + 1 }}</td>
                      <td><v-text-field v-model="line.description" variant="plain" density="compact" hide-details class="export-input"></v-text-field></td>
                      <td><v-text-field v-model="line.container_or_truck_id" variant="plain" density="compact" hide-details class="export-input"></v-text-field></td>
                      <td><v-text-field v-model.number="line.weight_mt" variant="plain" density="compact" hide-details type="number" class="export-input" @update:model-value="calcDetailTotal(line)"></v-text-field></td>
                      <td><v-text-field v-model.number="line.unit_price_per_ton" variant="plain" density="compact" hide-details type="number" class="export-input" @update:model-value="calcDetailTotal(line)"></v-text-field></td>
                      <td class="text-right font-weight-bold">{{ main.formatDisplayNumber(calcDetailTotal(line)) }}</td>
                      <td><v-btn icon size="x-small" variant="text" color="error" @click="removeExportDetail(idx)"><v-icon size="16">mdi-close-circle</v-icon></v-btn></td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <v-btn variant="tonal" color="#00838F" size="small" rounded="pill" class="mt-2 erp-dt-btn" prepend-icon="mdi-plus" @click="addExportDetail">{{ $t('add_detail_line') }}</v-btn>

              <!-- Summary -->
              <v-row dense class="mt-2" v-if="invForm.export_details.length">
                <v-col cols="12" md="7"></v-col>
                <v-col cols="12" md="5">
                  <template v-if="effectiveInvTvaRate > 0">
                    <div class="d-flex justify-space-between text-body-2"><span>{{ $t('subtotal_ht') }}:</span><b>{{ main.formatDisplayNumber(exportSubTotal()) }} {{ invForm.currency || '' }}</b></div>
                    <div class="d-flex justify-space-between text-body-2"><span>{{ $t('tva_amount') }} ({{ effectiveInvTvaRate }}%):</span><b style="color: #00838F;">+ {{ main.formatDisplayNumber(exportTvaAmount()) }} {{ invForm.currency || '' }}</b></div>
                    <v-divider class="my-1"></v-divider>
                    <div class="d-flex justify-space-between text-subtitle-2 font-weight-bold" style="color: #00838F;"><span>{{ $t('total_ttc') }}:</span><span>{{ main.formatDisplayNumber(exportGrandTotal()) }} {{ invForm.currency || '' }}</span></div>
                  </template>
                  <template v-else>
                    <div class="d-flex justify-space-between text-body-2"><span>{{ $t('sub_total') }}:</span><b>{{ main.formatDisplayNumber(exportSubTotal()) }} {{ invForm.currency || '' }}</b></div>
                    <div class="d-flex justify-space-between text-body-2"><span>{{ $t('tva_rate') }}:</span><b>0% ({{ $t('ht_equals_net') }})</b></div>
                    <v-divider class="my-1"></v-divider>
                    <div class="d-flex justify-space-between text-subtitle-2 font-weight-bold" style="color: #00838F;"><span>{{ $t('grand_total') }}:</span><span>{{ main.formatDisplayNumber(exportGrandTotal()) }} {{ invForm.currency || '' }}</span></div>
                  </template>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <div class="erp-inv-panel__footer">
            <div class="d-flex align-center flex-wrap ga-2">
              <div class="erp-inv-metric">
                <v-icon size="14" color="#00838F">mdi-weight-kilogram</v-icon>
                <span>{{ $t('invoice_weight') }}:</span>
                <b>{{ main.formatDisplayNumber(invSelectedWeight) }} Kg</b>
              </div>
              <template v-if="effectiveInvTvaRate > 0">
                <div class="erp-inv-metric">
                  <span>{{ $t('subtotal_ht') }}:</span>
                  <b>{{ main.formatDisplayNumber(invSelectedSubtotalHt) }} {{ main.currency }}</b>
                </div>
                <div class="erp-inv-metric">
                  <span>{{ $t('tva_amount') }} ({{ effectiveInvTvaRate }}%):</span>
                  <b style="color: #00838F;">{{ main.formatDisplayNumber(invSelectedTvaAmount) }} {{ main.currency }}</b>
                </div>
                <div class="erp-inv-metric">
                  <span>{{ $t('total_ttc') }}:</span>
                  <b class="text-success">{{ main.formatDisplayNumber(invSelectedTotalTtc) }} {{ main.currency }}</b>
                </div>
              </template>
              <template v-else>
                <div class="erp-inv-metric">
                  <span>{{ $t('total_price') }}:</span>
                  <b>{{ main.formatDisplayNumber(invSelectedSubtotalHt) }} {{ main.currency }}</b>
                </div>
                <v-chip size="x-small" color="success" variant="tonal" rounded="pill" class="font-weight-bold">
                  {{ invForm.type_invoice === 'export' ? $t('export_zero_tva_note') : $t('ht_equals_net') }}
                </v-chip>
              </template>
              <v-chip
                v-if="invClientDelayDays !== null"
                size="x-small"
                color="#00838F"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-calendar-clock</v-icon>
                {{ $t('payment_terms') }}: {{ invClientDelayDays }} {{ $t('days_short') }} &bull; {{ $t('due_date') }}: {{ main.formateDate(invComputedDueDate) }}
              </v-chip>
              <v-chip
                v-else
                size="x-small"
                color="grey"
                variant="tonal"
                rounded="pill"
                class="font-weight-medium"
              >
                <v-icon start size="12">mdi-calendar-blank-outline</v-icon>
                {{ $t('payment_terms') }}: {{ $t('no_delay') }}
              </v-chip>
            </div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-btn color="error" variant="outlined" rounded="pill" size="small" class="erp-dt-btn" @click="cancelInvoice" prepend-icon="mdi-close-circle-outline">{{ $t('cancel') }}</v-btn>
              <v-btn color="#00838F" variant="flat" rounded="pill" size="small" class="erp-dt-btn text-white" :disabled="!invForm.trackingNumbers.length" @click="submitInvoice" prepend-icon="mdi-content-save">{{ $t('save_invoice') }}</v-btn>
            </div>
          </div>
        </div>
      </v-expand-transition>
    </div>

      <!-- Active Multi-Sorts Strip -->
      <div v-if="colSorts && colSorts.length > 0" class="ls-active-sorts-strip d-flex align-center flex-wrap ga-1 px-3 py-1 mb-2 rounded-lg" style="background: rgba(70, 67, 160, 0.06); border: 1px dashed rgba(70, 67, 160, 0.3);">
        <span class="text-caption font-weight-bold d-flex align-center ga-1 text-shipping mr-1">
          <v-icon size="14" color="#4643a0">mdi-sort</v-icon>
          {{ $t('sorted_by') }}:
        </span>
        <v-chip
          v-for="(s, sIdx) in colSorts"
          :key="'sort_' + s.key"
          size="x-small"
          rounded="lg"
          color="#4643a0"
          variant="flat"
          closable
          @click:close="removeColSort(s.key)"
          @click="toggleMultiSort(s.key)"
        >
          <span class="font-weight-bold mr-1">{{ sIdx + 1 }}.</span>
          <span>{{ getHeaderTitle(s.key) }}</span>
          <v-icon end size="12">{{ s.dir === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down' }}</v-icon>
        </v-chip>
        <v-btn
          size="x-small"
          variant="text"
          color="error"
          class="ml-1 text-caption font-weight-medium"
          @click="clearColSorts"
        >
          {{ $t('clear_sorts') }}
        </v-btn>
      </div>

      <!-- Table -->
      <div class="ls-table-wrap" ref="tableWrap" @scroll.passive="onTableScroll">
      <v-progress-linear v-if="isWorkerFiltering" indeterminate color="#4643a0" height="2" class="ls-table-loader"></v-progress-linear>
      <table class="ls-table">
        <thead class="ls-thead"><tr>
          <th class="ls-th ls-th-pin ls-th-checkbox" :style="thPinStyles['__checkbox']"><div class="erp-check-seal-wrap"><v-checkbox-btn v-model="selectAll" color="#4643a0" density="compact" hide-details></v-checkbox-btn></div></th>
          <th
            v-for="h in headers"
            :key="h.key"
            class="ls-th"
            :class="{'ls-th-pin': isPinned(h.key) || h.fixed, 'ls-th-dragover': dragOverCol === h.key, 'ls-th-actions': h.key === 'actions'}"
            :style="thPinStyles[h.key]"
            :draggable="!h.fixed"
            @dragstart="onDragStart(h.key)"
            @dragover="onDragOver(h.key, $event)"
            @dragend="onDragEnd"
            @drop="onDragEnd"
          >
            <!-- Column Resizer Handle -->
            <div
              v-if="!h.fixed"
              class="ls-col-resizer"
              :class="{ 'ls-col-resizer-active': activeResizeCol === h.key }"
              @mousedown.stop.prevent="startColResize(h.key, $event)"
              :title="$t('resize_column')"
            ></div>

            <div class="ls-th-inner">
              <v-icon v-if="!h.fixed" size="12" class="drag-handle mr-1" color="grey-lighten-1">mdi-drag-vertical</v-icon>
              <span
                class="ls-th-title text-truncate"
                @click="h.sortable !== false && toggleSort(h.key, $event)"
                :title="$t('multi_sort_hint')"
              >
                {{ h.title }}
              </span>

              <template v-if="h.key !== 'actions' && h.key !== 'expand'">
                <!-- Sort Arrow Button -->
                <v-btn
                  v-if="sortDir(h.key)"
                  icon
                  variant="text"
                  size="14"
                  @click.stop="toggleMultiSort(h.key)"
                  :title="sortDir(h.key) === 'asc' ? 'ASC (Click to toggle)' : 'DESC (Click to clear)'"
                >
                  <v-icon size="12" color="#4643a0">mdi-arrow-{{ sortDir(h.key) === 'asc' ? 'up' : 'down' }}</v-icon>
                </v-btn>

                <!-- Priority Badge for Multi-Sort -->
                <span v-if="sortIdx(h.key) && colSorts && colSorts.length > 1" class="sort-badge-s">
                  {{ sortIdx(h.key) }}
                </span>

                <!-- Column Values Filter Menu -->
                <TableColumnFilter
                  v-model="colFilters[h.key]"
                  :options="filterOpts(h.key)"
                  :counts="filterCounts(h.key)"
                  :title="h.title"
                  color="#4643a0"
                  @change="onColFilterChange"
                />

                <!-- Modern Pin / Unpin Menu -->
                <v-menu v-if="!h.fixed" location="bottom end" :close-on-content-click="true">
                  <template #activator="{ props: pinMenuProps }">
                    <v-btn
                      v-bind="pinMenuProps"
                      icon
                      variant="text"
                      size="14"
                      class="ls-th-pin-btn"
                      :title="$t('pin_column')"
                      @click.stop
                    >
                      <v-icon
                        size="11"
                        :color="pinSide(h.key) === 'left' ? '#4643a0' : pinSide(h.key) === 'right' ? '#FF7043' : 'grey-lighten-1'"
                      >
                        {{ pinSide(h.key) === 'left' ? 'mdi-dock-left' : pinSide(h.key) === 'right' ? 'mdi-dock-right' : 'mdi-pin-outline' }}
                      </v-icon>
                    </v-btn>
                  </template>
                  <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                    <v-list-item density="compact" :active="pinSide(h.key) === 'left'" @click="setPin(h.key, 'left')">
                      <template #prepend><v-icon size="15" color="#4643a0">mdi-dock-left</v-icon></template>
                      <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_left') }}</v-list-item-title>
                    </v-list-item>
                    <v-list-item density="compact" :active="pinSide(h.key) === 'right'" @click="setPin(h.key, 'right')">
                      <template #prepend><v-icon size="15" color="#FF7043">mdi-dock-right</v-icon></template>
                      <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_right') }}</v-list-item-title>
                    </v-list-item>
                    <v-divider v-if="pinSide(h.key)" class="my-1"></v-divider>
                    <v-list-item v-if="pinSide(h.key)" density="compact" @click="setPin(h.key, 'none')">
                      <template #prepend><v-icon size="15" color="grey">mdi-pin-off-outline</v-icon></template>
                      <v-list-item-title class="text-caption text-error">{{ $t('unpin') }}</v-list-item-title>
                    </v-list-item>
                  </v-list>
                </v-menu>
              </template>
            </div>
          </th>
        </tr></thead>
        <tbody>
          <template v-if="loading">
            <tr v-for="r in 8" :key="'ls-skel-' + r" class="ls-row app-skeleton-table-row">
              <td class="ls-td ls-col-pin ls-td-checkbox text-center" :style="headerPinStyles['__checkbox']">
                <div class="d-flex align-center justify-center py-1">
                  <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 4px;"></div>
                </div>
              </td>
              <td v-for="h in headers" :key="'ls-skel-' + h.key + '-' + r" class="ls-td" :class="{'ls-col-pin': isPinned(h.key) || h.fixed, 'ls-td-actions': h.key === 'actions', 'ls-td-expand': h.key === 'expand'}" :style="headerPinStyles[h.key]">
                <div v-if="h.key === 'expand'" class="skel-bone skel-circle mx-auto" style="width: 22px; height: 22px;"></div>
                <div v-else-if="h.key === 'actions'" class="d-flex align-center justify-center ga-1">
                  <div v-for="a in 3" :key="a" class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                </div>
                <div v-else-if="['shipping_category_id', '_tracking', '_origin', 'direction', '_trucks', '_invoice_state', '_qc_status', '_price_status'].includes(h.key)" class="skel-bone skel-pill mx-auto" style="width: 85px; height: 20px;"></div>
                <div v-else class="skel-bone mx-auto" style="width: 75%; height: 13px;"></div>
              </td>
            </tr>
          </template>
          <template v-else-if="colFilteredItems.length === 0">
            <tr>
              <td :colspan="headers.length + 1" class="pa-0 text-center">
                <TableEmptyState
                  icon="mdi-truck-fast"
                  color="#4643a0"
                  :title="$t('shippings_no_records')"
                  :description="$t('shippings_no_records_desc')"
                  :has-filters="activeFilterCount > 0"
                  :can-create="canCreateShipping"
                  :create-label="$t('add_shipping')"
                  @clear-filters="clearAllFilters"
                  @create="$router.push({ name: 'add_shipping' })"
                />
              </td>
            </tr>
          </template>
          <template v-else>
            <tr v-if="virtualTopHeight > 0" class="virtual-spacer-row" :style="{ height: virtualTopHeight + 'px' }">
              <td :colspan="headers.length + 1" :style="{ height: virtualTopHeight + 'px', padding: 0, border: 'none' }"></td>
            </tr>
            <template v-for="item in visibleItems" :key="item.id">
            <tr
              class="ls-row"
              :class="{
                'ls-row-expanded': expanded[item.id],
                'erp-row-invoiced': item._is_invoiced,
                'erp-row-invoiced--client': item._is_invoiced,
                'erp-row-invoiced--just-invoiced': !!recentlyInvoicedIds[item.id],
              }"
            >
              <td class="ls-td ls-col-pin ls-td-checkbox" :style="headerPinStyles['__checkbox']">
                <div class="erp-check-seal-wrap">
                  <v-checkbox-btn :model-value="selectedSet.has(item.id)" @update:model-value="toggleItemSelect(item.id)" color="#4643a0" density="compact" hide-details></v-checkbox-btn>
                  <v-tooltip v-if="item._is_invoiced" location="top">
                    <template #activator="{ props: sealTipProps }">
                      <span v-bind="sealTipProps" class="erp-invoiced-lock-badge erp-invoiced-lock-badge--client">
                        <v-icon size="13" color="#00838F">mdi-check-decagram</v-icon>
                      </span>
                    </template>
                    <span>{{ $t('inv_distinction_sealed_tooltip', { ref: item._invoice_state || ('#' + item.invoice_id) }) }}</span>
                  </v-tooltip>
                </div>
              </td>
              <td v-for="h in headers" :key="h.key" class="ls-td" :class="{'ls-col-pin': isPinned(h.key) || h.fixed, 'ls-td-actions': h.key === 'actions', 'ls-td-expand': h.key === 'expand'}" :style="headerPinStyles[h.key]">
                <template v-if="h.key==='expand'">
                  <template v-for="meta in [getDetailFilterMeta(item)]" :key="'exp-' + item.id">
                    <v-tooltip
                      v-if="meta.isFiltered && meta.matchedCount < meta.totalCount"
                      location="right"
                    >
                      <template #activator="{ props: expTipProps }">
                        <span v-bind="expTipProps" class="ls-expand-btn-wrap">
                          <v-btn
                            icon
                            variant="text"
                            size="24"
                            :color="expanded[item.id] ? '#4643a0' : undefined"
                            @click="toggleExpand(item.id)"
                          >
                            <v-icon size="16">{{ expanded[item.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                          </v-btn>
                          <span class="ls-expand-filter-dot" :aria-label="$t('filtered_details_badge')"></span>
                        </span>
                      </template>
                      <span>{{ $t('details_filtered_count', { shown: meta.matchedCount, total: meta.totalCount }) }}</span>
                    </v-tooltip>
                    <v-btn v-else icon variant="text" size="24" @click="toggleExpand(item.id)">
                      <v-icon size="16">{{ expanded[item.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                    </v-btn>
                  </template>
                </template>
                <template v-else-if="h.key==='date'">{{ main.formateDate(item.date) }}</template>
                <template v-else-if="h.key==='shipping_category_id'"><v-chip size="small" color="#4643a0" variant="tonal">{{ catName(item.shipping_category_id) }}</v-chip></template>
                <template v-else-if="h.key==='_tracking'"><div class="d-flex flex-wrap ga-1 justify-center"><v-chip v-for="tn in (item.shipping_tracking_number||[])" :key="tn" size="x-small" color="#4643a0" variant="tonal">{{ tn }}</v-chip><span v-if="!(item.shipping_tracking_number||[]).length" class="text-grey">-</span></div></template>
                <template v-else-if="h.key==='direction'"><v-chip v-if="item.direction" size="x-small" :color="item.direction==='local'?'#4643a0':'warning'" variant="tonal">{{ $t(item.direction) }}</v-chip><span v-else class="text-grey">-</span></template>
                <template v-else-if="h.key==='total_weight'">{{ main.formatDisplayNumber(item.total_weight) }} Kg</template>
                <template v-else-if="h.key==='total_price'">
                  <div class="d-inline-flex align-center justify-center ga-1">
                    <span>{{ main.formatDisplayNumber(item.total_price) }} {{ main.currency }}</span>
                    <v-tooltip
                      v-if="item._has_price_mismatch && !isColumnVisible('_price_status')"
                      location="top"
                      max-width="360"
                    >
                      <template #activator="{ props: tpTip }">
                        <span
                          v-bind="tpTip"
                          class="ls-price-mismatch-dot cursor-pointer"
                          @click.stop="toggleExpand(item.id)"
                        >
                          <v-icon size="13" color="#F59E0B">mdi-tag-alert-outline</v-icon>
                        </span>
                      </template>
                      <div class="text-caption">
                        <div class="font-weight-bold mb-1">{{ $t('unit_price_mismatch_banner_title') }}</div>
                        <div v-for="(m, mi) in (item._price_mismatch_items || [])" :key="'tp-pm-' + mi">
                          <strong>{{ m.name }}</strong>: {{ $t('pkg_price_entered_label') }} {{ main.formatDisplayNumber(m.entered) }} vs {{ $t('pkg_price_configured_label') }} {{ main.formatDisplayNumber(m.expected) }} · Δ {{ formatSignedPriceDiff(m.diff) }} {{ main.currency }}
                        </div>
                      </div>
                    </v-tooltip>
                  </div>
                </template>
                <template v-else-if="h.key==='_invoice_state'">
                  <v-tooltip v-if="item._is_invoiced" location="top">
                    <template #activator="{ props: invTipProps }">
                      <v-chip
                        v-bind="invTipProps"
                        size="x-small"
                        color="#00838F"
                        variant="tonal"
                        class="erp-invoiced-chip erp-invoiced-chip--client"
                        @click.stop="openShippingInvoice(item)"
                      >
                        <template #prepend>
                          <span class="erp-invoiced-dot mr-1"></span>
                        </template>
                        {{ item._invoice_state || ('#' + item.invoice_id) }}
                      </v-chip>
                    </template>
                    <span>{{ $t('sp_invoice_click_to_view') }}</span>
                  </v-tooltip>
                  <v-chip v-else size="x-small" color="grey" variant="tonal" prepend-icon="mdi-close-circle-outline">{{ $t('not_invoiced') }}</v-chip>
                </template>
                <template v-else-if="h.key==='_qc_status'">
                  <template v-if="catHasQualityControl(item)">
                    <v-tooltip v-if="item._qc_summary && item._qc_summary.count > 0" location="top">
                      <template #activator="{ props: qcTip }">
                        <v-chip
                          v-bind="qcTip"
                          size="x-small"
                          :color="item._qc_summary.badgeColor || '#0E7490'"
                          variant="tonal"
                          :prepend-icon="item._qc_summary.badgeIcon || 'mdi-clipboard-check-outline'"
                          class="font-weight-bold"
                          :class="{ 'cursor-pointer': canViewQc }"
                          @click.stop="canViewQc && openQcDialog(item)"
                        >
                          <span>{{ item._qc_summary.labelKey ? $t(item._qc_summary.labelKey) : item._qc_status }}</span>
                          <span v-if="item._qc_summary.conformity_score != null" class="ml-1 opacity-80">
                            · {{ Math.round(Number(item._qc_summary.conformity_score)) }}%
                          </span>
                          <span v-if="item._qc_summary.count > 1" class="ml-1 font-weight-black">
                            ({{ item._qc_summary.count }})
                          </span>
                        </v-chip>
                      </template>
                      <div class="text-caption">
                        <div class="font-weight-bold">
                          {{ item._qc_summary.latest?.reference_code || $t('quality_control') }}
                          <span v-if="item._qc_summary.count > 1"> · {{ item._qc_summary.count }}</span>
                        </div>
                        <div v-if="item._qc_summary.overall_grade">{{ $t('qc_overall_grade') }}: {{ $t('qc_grade_' + item._qc_summary.overall_grade) }}</div>
                        <div v-if="item._qc_summary.decision">{{ $t('qc_decision') }}: {{ $t('qc_decision_' + item._qc_summary.decision) }}</div>
                        <div v-if="item._qc_summary.approval_status">{{ $t('qc_approval_status') }}: {{ $t('qc_approval_' + item._qc_summary.approval_status) }}</div>
                      </div>
                    </v-tooltip>
                    <v-tooltip v-else-if="canCreateQc" location="top">
                      <template #activator="{ props: qcAddTip }">
                        <v-btn
                          v-bind="qcAddTip"
                          icon
                          size="x-small"
                          variant="tonal"
                          color="#0E7490"
                          @click.stop="openQcDialog(item)"
                        >
                          <v-icon size="14">mdi-clipboard-plus-outline</v-icon>
                        </v-btn>
                      </template>
                      <span>{{ $t('qc_new_inspection') }}</span>
                    </v-tooltip>
                    <span v-else class="text-grey">-</span>
                  </template>
                  <span v-else class="text-grey">-</span>
                </template>
                <template v-else-if="h.key==='_price_status'">
                  <v-tooltip v-if="item._has_price_mismatch" location="top" max-width="380">
                    <template #activator="{ props: pmTip }">
                      <v-chip
                        v-bind="pmTip"
                        size="x-small"
                        color="#F59E0B"
                        variant="tonal"
                        prepend-icon="mdi-tag-alert-outline"
                        class="font-weight-bold cursor-pointer"
                        @click.stop="toggleExpand(item.id)"
                      >
                        <span>{{ $t('pkg_price_mismatch') }}</span>
                        <span v-if="item._price_mismatch_count > 0" class="ml-1 font-weight-black">({{ item._price_mismatch_count }})</span>
                      </v-chip>
                    </template>
                    <div class="text-caption">
                      <div class="font-weight-bold mb-1">{{ $t('unit_price_mismatch_banner_title') }}</div>
                      <div v-for="(m, mi) in (item._price_mismatch_items || [])" :key="'pm-' + mi" class="mb-1">
                        <strong>{{ m.name }}</strong>: {{ $t('pkg_price_entered_label') }} {{ main.formatDisplayNumber(m.entered) }} vs {{ $t('pkg_price_configured_label') }} {{ main.formatDisplayNumber(m.expected) }} · Δ {{ formatSignedPriceDiff(m.diff) }} {{ main.currency }}
                      </div>
                    </div>
                  </v-tooltip>
                  <v-chip
                    v-else-if="item._has_configured_price || item._has_configured_pkg_price"
                    size="x-small"
                    color="#10B981"
                    variant="tonal"
                    prepend-icon="mdi-tag-check-outline"
                    class="font-weight-medium"
                  >
                    {{ $t('pkg_price_matches') }}
                  </v-chip>
                  <span v-else class="text-grey">-</span>
                </template>
                <template v-else-if="h.key==='actions'">
                  <div class="ls-actions-wrapper">
                    <v-btn
                      icon
                      size="x-small"
                      variant="tonal"
                      color="#4643a0"
                      class="ls-act-btn"
                      :title="$t('view')"
                      @click="$router.push({ name: 'view_shipping', params: { id: item.id } })"
                    >
                      <v-icon size="14">mdi-eye</v-icon>
                    </v-btn>

                    <v-btn
                      v-if="auth.hasPermission('shippings.edit')"
                      icon
                      size="x-small"
                      variant="tonal"
                      color="warning"
                      class="ls-act-btn"
                      :title="$t('edit')"
                      @click="$router.push({ name: 'edit_shipping', params: { id: item.id } })"
                    >
                      <v-icon size="14">mdi-pencil</v-icon>
                    </v-btn>

                    <v-btn
                      v-if="auth.hasPermission('client_invoices.view') && getShippingClientInvoiceIds(item).length"
                      icon
                      size="x-small"
                      variant="tonal"
                      color="#00838F"
                      class="ls-act-btn"
                      :title="$t('view_client_invoice')"
                      @click.stop="openShippingInvoice(item)"
                    >
                      <v-icon size="14">mdi-file-document-check-outline</v-icon>
                    </v-btn>

                    <FileContextMenu
                      :sections="getShippingMenuSections(item)"
                      :badge-count="item._open_issues || 0"
                      btn-color="blue-grey"
                    />
                  </div>
                </template>
                <!-- origin -->
                <template v-else-if="h.key==='_origin'"><v-chip v-if="item._origin && item._origin!=='-'" size="x-small" color="amber-darken-2" variant="tonal" prepend-icon="mdi-map-marker">{{ item._origin }}</v-chip><span v-else class="text-grey">-</span></template>
                <!-- trucks -->
                <template v-else-if="h.key==='_trucks'"><div class="d-flex flex-wrap ga-1 justify-center"><v-chip v-for="t in (item._trucks && item._trucks!=='-' ? item._trucks.split(', ') : [])" :key="t" size="x-small" color="deep-orange" variant="tonal" prepend-icon="mdi-truck">{{ t }}</v-chip><span v-if="!item._trucks || item._trucks==='-'" class="text-grey">-</span></div></template>
                <!-- generic text columns -->
                <template v-else>{{ item[h.key] || '-' }}</template>
              </td>
            </tr>
            <tr v-if="expanded[item.id]"><td :colspan="headers.length+1" class="pa-0">
              <div class="ls-expand-content">
                <template v-for="meta in [getDetailFilterMeta(item)]" :key="'df-banner-' + item.id">
                  <div
                    v-if="(meta.isFiltered && meta.matchedCount < meta.totalCount) || meta.isFilteredByProcessType"
                    class="ls-detail-filter-banner mb-2"
                  >
                    <div class="ls-detail-filter-banner__left">
                      <v-icon size="16" color="#4643a0">mdi-filter-check-outline</v-icon>
                      <span class="ls-detail-filter-banner__count">
                        {{ $t('details_filtered_count', { shown: meta.matchedCount, total: meta.totalCount }) }}
                      </span>
                      <v-chip
                        v-if="meta.isFilteredByProcessType"
                        size="x-small"
                        color="#4643a0"
                        variant="outlined"
                        rounded="pill"
                        class="font-weight-medium"
                      >
                        {{ $t('filtered_by_fish_process_type') }}
                      </v-chip>
                      <template v-if="advFilter.fishProcessTypes && advFilter.fishProcessTypes.length">
                        <v-chip
                          v-for="pid in advFilter.fishProcessTypes"
                          :key="'exp-fpt-' + pid"
                          size="x-small"
                          color="#4643a0"
                          variant="tonal"
                          rounded="pill"
                          prepend-icon="mdi-cog-outline"
                          class="font-weight-bold"
                        >
                          {{ resolveFishProcessTypeName(pid) }}
                        </v-chip>
                      </template>
                    </div>
                    <div v-if="meta.stats" class="ls-detail-filter-banner__right">
                      <span class="ls-detail-filter-banner__sub-lbl">{{ $t('filtered_subtotal') }}:</span>
                      <v-chip size="x-small" color="#4643a0" variant="tonal" rounded="pill" class="font-weight-bold">
                        <v-icon start size="12">mdi-weight-kilogram</v-icon>
                        {{ main.formatDisplayNumber(meta.stats.weight) }} Kg
                      </v-chip>
                      <v-chip size="x-small" color="success" variant="tonal" rounded="pill" class="font-weight-bold">
                        <v-icon start size="12">mdi-cash</v-icon>
                        {{ main.formatDisplayNumber(meta.stats.price) }} {{ main.currency }}
                      </v-chip>
                    </div>
                  </div>
                </template>
                <div v-for="(grp,gi) in groupDetails(item)" :key="gi" class="ls-detail-group mb-2">
                  <div class="ls-detail-group-header"><v-icon size="16" color="#4643a0" class="mr-1">mdi-tag</v-icon><b>{{ grp.category?grp.category[`name_${currentLang}`]||grp.category.name:'-' }}</b></div>
                  <table class="ls-detail-table"><thead><tr><th>{{ $t('classification') }}</th><th>{{ $t('product') }}</th><th>{{ $t('product_family') }}</th><th>{{ $t('fish_process_type') }}</th><th>{{ $t('warehouse') }}</th><th>{{ $t('total_weight') }}</th><th>{{ $t('unit_price') }}</th><th>{{ $t('total_price') }}</th><th>{{ $t('package_type') }}</th><th>{{ $t('total_package_count') }}</th></tr></thead>
                  <tbody><tr v-for="(dc, dcIdx) in grp.items" :key="dc.id ?? dcIdx" :class="{ 'ls-detail-row--price-mismatch': dc.price_mismatch }"><td><v-chip size="x-small" color="#4643a0" variant="tonal">{{ dc.stockable_type||$t('text') }}</v-chip></td><td class="font-weight-bold">{{ articleName(dc) }}</td><td>{{ articleFamily(dc) }}</td><td><v-chip v-if="articleProcessType(dc)" size="x-small" :color="articleProcessType(dc).color" variant="tonal" prepend-icon="mdi-cog-outline" class="font-weight-medium">{{ articleProcessType(dc).name }}</v-chip><span v-else class="text-grey">-</span></td><td><span v-if="dc.warehouse">{{ dc.warehouse[`name_${currentLang}`]||dc.warehouse.name }}</span><span v-else>{{ $t('non_stockable') }}</span></td><td>{{ main.formatDisplayNumber(dc.weight) }}</td><td>
                    <div class="d-inline-flex align-center justify-center ga-1 flex-wrap">
                      <span class="fnm-currency-num">{{ main.formatDisplayNumber(dc.unit_price) }}</span>
                      <v-tooltip v-if="dc.price_mismatch && dc.expected_unit_price != null" location="top">
                        <template #activator="{ props: dpmTip }">
                          <v-chip
                            v-bind="dpmTip"
                            size="x-small"
                            color="#F59E0B"
                            variant="tonal"
                            prepend-icon="mdi-tag-alert-outline"
                            class="font-weight-bold fnm-currency-num"
                          >
                            vs {{ main.formatDisplayNumber(dc.expected_unit_price) }}
                          </v-chip>
                        </template>
                        <div class="text-caption">
                          <div class="font-weight-bold">{{ $t('pkg_price_mismatch') }}</div>
                          <div>{{ $t('pkg_price_entered_label') }}: {{ main.formatDisplayNumber(dc.unit_price) }} {{ main.currency }}</div>
                          <div>{{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(dc.expected_unit_price) }} {{ main.currency }}</div>
                          <div>{{ $t('pkg_price_diff_label') }}: Δ {{ formatSignedPriceDiff(dc.price_difference) }} {{ main.currency }}</div>
                          <div v-if="dc._price_rule_start" class="opacity-80 mt-1">
                            {{ main.formateDate(dc._price_rule_start) }} → {{ dc._price_rule_end ? main.formateDate(dc._price_rule_end) : $t('ongoing') }}
                          </div>
                        </div>
                      </v-tooltip>
                      <v-tooltip v-else-if="dc.price_rule_is_readonly && dc.expected_unit_price != null" location="top">
                        <template #activator="{ props: lockTip }">
                          <v-icon v-bind="lockTip" size="12" color="#4643a0">mdi-lock-outline</v-icon>
                        </template>
                        <span>{{ (dc.price_rule_source === 'package' || String(dc.stockable_type || '').includes('PackageType')) ? $t('pkg_price_readonly_locked_hint') : ((dc.price_rule_source === 'guano' || String(dc.stockable_type || '').includes('GuanoType')) ? $t('guano_price_readonly_locked_hint') : $t('fish_price_readonly_locked_hint')) }}</span>
                      </v-tooltip>
                    </div>
                  </td><td>{{ main.formatDisplayNumber(dc.total_price) }}</td><td>{{ dc.package_type?dc.package_type.name:'N/A' }}</td><td>{{ dc.nbr_box||'-' }}</td></tr></tbody>
                  <tfoot><tr class="ls-detail-foot"><td colspan="5" class="text-right font-weight-bold">{{ $t('total') }}:</td><td class="font-weight-bold">{{ main.formatDisplayNumber(grp.totalW) }}</td><td></td><td class="font-weight-bold">{{ main.formatDisplayNumber(grp.totalP) }}</td><td colspan="2"></td></tr></tfoot></table>
                </div>
              </div>
            </td></tr>
            </template>
            <tr v-if="virtualBottomHeight > 0" class="virtual-spacer-row" :style="{ height: virtualBottomHeight + 'px' }">
              <td :colspan="headers.length + 1" :style="{ height: virtualBottomHeight + 'px', padding: 0, border: 'none' }"></td>
            </tr>
          </template>
        </tbody>
        <tfoot v-if="!loading && colFilteredItems.length > 0" class="ls-tfoot erp-tfoot erp-tfoot--shipping">
          <tr>
            <td class="ls-td ls-col-pin erp-tfoot-pin erp-tfoot-pin--checkbox text-center" :style="tfootPinStyles['__checkbox']">
              <span class="erp-tfoot-sigma-badge" :title="$t('table_totals_summary')">Σ</span>
            </td>
            <td
              v-for="h in headers"
              :key="'foot-' + h.key"
              :style="tfootPinStyles[h.key]"
              class="ls-td text-center font-weight-bold"
              :class="{'ls-col-pin erp-tfoot-pin': isPinned(h.key) || h.fixed, 'ls-td-actions': h.key === 'actions'}"
            >
              <v-tooltip
                v-if="h.key === 'total_weight'"
                :disabled="!tfootSummary.isDetailFiltered"
                location="top"
              >
                <template #activator="{ props: tipProps }">
                  <div
                    v-bind="tipProps"
                    class="erp-tfoot-metric erp-tfoot-metric--primary"
                    :class="{ 'ls-tfoot-metric--filtered': tfootSummary.isDetailFiltered }"
                  >
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ tfootTotalWeight }}</span>
                    <span class="erp-tfoot-metric__unit">Kg</span>
                  </div>
                </template>
                <span>{{ $t('tfoot_filtered_details_tooltip', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
              </v-tooltip>
              <v-tooltip
                v-else-if="h.key === 'total_price'"
                :disabled="!tfootSummary.isDetailFiltered"
                location="top"
              >
                <template #activator="{ props: tipProps }">
                  <div
                    v-bind="tipProps"
                    class="erp-tfoot-metric erp-tfoot-metric--money"
                    :class="{ 'ls-tfoot-metric--filtered': tfootSummary.isDetailFiltered }"
                  >
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ tfootTotalPrice }}</span>
                    <span class="erp-tfoot-metric__unit">{{ main.currency }}</span>
                  </div>
                </template>
                <span>{{ $t('tfoot_filtered_details_tooltip', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
              </v-tooltip>
              <div
                v-else-if="h.key === tfootSummaryColKey"
                class="ls-tfoot-summary-wrap"
                :class="{ 'ls-tfoot-summary-wrap--filtered': tfootSummary.isDetailFiltered }"
              >
                <div class="erp-tfoot-summary-tag">
                  <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                  <span class="erp-tfoot-summary-tag__count">{{ colFilteredItems.length }}</span>
                </div>
                <v-tooltip v-if="tfootSummary.isDetailFiltered" location="top">
                  <template #activator="{ props: ratioTipProps }">
                    <span v-bind="ratioTipProps" class="ls-tfoot-detail-pill">
                      <v-icon size="10" class="ls-tfoot-detail-pill__ico">mdi-filter-check-outline</v-icon>
                      <span class="ls-tfoot-detail-pill__txt">{{ $t('tfoot_filtered_articles_ratio', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
                    </span>
                  </template>
                  <span>{{ $t('tfoot_filtered_details_tooltip', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
                </v-tooltip>
              </div>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
    </div>
  </v-card-text>
  <!-- TAB: Add Sell -->
  <v-card-text v-if="activeTab === 1" class="pa-0">
    <AddShipping />
  </v-card-text>
  <v-dialog v-model="deleteDialog" max-width="450"><v-card class="rounded-xl"><v-card-title class="pa-5 pb-2 d-flex align-center"><v-icon color="error" class="mr-2">mdi-alert-circle-outline</v-icon>{{ $t('confirm_delete') }}</v-card-title><v-card-text class="pa-5 pt-2">{{ deleteBulk?$t('confirm_bulk_delete_message',{count:selected.length}):$t('confirm_delete_sell_message') }}</v-card-text><v-card-actions class="pa-5 pt-0"><v-spacer></v-spacer><v-btn color="red-lighten-1" @click="deleteDialog=false" variant="text" rounded>{{ $t('cancel') }}</v-btn><v-btn color="error" variant="flat" rounded @click="execDelete" :loading="deleting">{{ $t('delete') }}</v-btn></v-card-actions></v-card></v-dialog>
</v-card>
<BulkUpdateDialog v-model="showBulkEdit" module="shipping" :selected-records="selectedShippingRecords" module-color="#4643a0" @updated="onBulkUpdated" />
<QualityControlDialog v-model="qcDialogOpen" source-type="shipping" :source-record="qcTargetShipping" @saved="onQcSaved" @deleted="onQcDeleted" />
<AuditLogDialog v-model="auditLogDialogOpen" auditable-type="Shipping" :auditable-id="auditLogRecordId" module-color="#4643a0" />
<RecordIssueDialog v-model="issueDialogOpen" record-type="Shipping" :record-id="issueDialogRecordId" module-color="#4643a0" @issue-changed="_fetchIssueCounts('Shipping')" />

<!-- Summary Snackbar (Rule 5) -->
<v-snackbar
  v-model="summarySnackbar.show"
  :timeout="8000"
  location="top right"
  color="surface"
  rounded="lg"
  elevation="12"
  min-width="360"
  max-width="430"
  @update:model-value="onSnackbarModelUpdate"
>
  <v-progress-linear :model-value="snackbarProgress" color="#4643a0" height="3" class="mb-2" rounded />
  <div class="d-flex align-center mb-2">
    <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">{{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}</v-icon>
    <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
  </div>
  <div v-if="summarySnackbar.detail" class="text-caption text-medium-emphasis ms-7 mb-1">
    {{ summarySnackbar.detail }}
  </div>
  <v-divider v-if="summarySnackbar.tracking || summarySnackbar.client || summarySnackbar.weight || summarySnackbar.subtotalHt || summarySnackbar.dueDate" class="mb-2" />
  <div class="d-flex flex-column ga-1 text-body-2">
    <div v-if="summarySnackbar.tracking">
      <v-icon size="14" color="#4643a0" class="mr-1">mdi-barcode</v-icon>
      <span class="text-medium-emphasis">{{ $t('invoice_tracking_number') }}:</span>
      <strong>{{ summarySnackbar.tracking }}</strong>
    </div>
    <div v-if="summarySnackbar.client">
      <v-icon size="14" color="#4643a0" class="mr-1">mdi-account</v-icon>
      <span class="text-medium-emphasis">{{ $t('client') }}:</span>
      <strong>{{ summarySnackbar.client }}</strong>
    </div>
    <div v-if="summarySnackbar.weight">
      <v-icon size="14" color="#4643a0" class="mr-1">mdi-weight-kilogram</v-icon>
      <span class="text-medium-emphasis">{{ $t('invoice_weight') }}:</span>
      <strong>{{ summarySnackbar.weight }} Kg</strong>
    </div>
    <template v-if="summarySnackbar.tvaRate > 0">
      <div>
        <v-icon size="14" color="#4643a0" class="mr-1">mdi-cash</v-icon>
        <span class="text-medium-emphasis">{{ $t('subtotal_ht') }}:</span>
        <strong>{{ summarySnackbar.subtotalHt }} {{ summarySnackbar.currency || main.currency }}</strong>
      </div>
      <div>
        <v-icon size="14" color="#4643a0" class="mr-1">mdi-percent-outline</v-icon>
        <span class="text-medium-emphasis">{{ $t('tva_amount') }} ({{ summarySnackbar.tvaRate }}%):</span>
        <strong style="color: #4643a0">{{ summarySnackbar.tvaAmount }} {{ summarySnackbar.currency || main.currency }}</strong>
      </div>
      <div>
        <v-icon size="14" color="success" class="mr-1">mdi-cash-check</v-icon>
        <span class="text-medium-emphasis">{{ $t('total_ttc') }}:</span>
        <strong class="text-success">{{ summarySnackbar.totalTtc }} {{ summarySnackbar.currency || main.currency }}</strong>
      </div>
    </template>
    <div v-else-if="summarySnackbar.subtotalHt" class="d-flex align-center justify-space-between ga-2">
      <div>
        <v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon>
        <span class="text-medium-emphasis">{{ $t('total_price') }}:</span>
        <strong class="text-success">{{ summarySnackbar.subtotalHt }} {{ summarySnackbar.currency || main.currency }}</strong>
      </div>
      <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold">{{ $t('ht_equals_net') }}</v-chip>
    </div>
    <div v-if="summarySnackbar.dueDate">
      <v-icon size="14" color="#00838F" class="mr-1">mdi-calendar-clock</v-icon>
      <span class="text-medium-emphasis">{{ $t('due_date') }}:</span>
      <strong style="color: #00838F;">{{ summarySnackbar.dueDate }}</strong>
    </div>
  </div>
  <template #actions>
    <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
  </template>
</v-snackbar>
</template>
<script>
import script from './script.js';
import virtualTableMixin from '@/utils/virtualTableMixin.js';
import tableConfigMixin from '@/utils/tableConfigMixin.js';
import AddShipping from '../AddShipping/index.vue';
import QualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';
import AuditLogDialog from '@/components/shared/AuditLogDialog.vue';
import RecordIssueDialog from '@/components/shared/RecordIssueDialog.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import BulkUpdateDialog from '@/components/common/BulkUpdateDialog.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import { useAuth } from '@/stores/Auth';
import { QC_ACCENT } from '@/utils/qcEvaluation';

const shippingTabMixin = createSegmentedTabMixin({
  routeNames: 'list_shipping',
  prop: 'activeTab',
  defaultTab: 0,
  toQuery: (val) => (val === 1 ? 'add' : null),
  fromQuery: (q) => (q === 'add' ? 1 : 0),
  isAllowed: (val) => (val === 1 ? useAuth().hasPermission('shippings.create') : true),
  onTabSynced: (val, vm) => {
    if (val === 0) vm.$nextTick(() => window.dispatchEvent(new Event('resize')));
  },
});

export default {
  ...script,
  mixins: [virtualTableMixin, tableConfigMixin, shippingTabMixin],
  components:{...script.components,AddShipping,QualityControlDialog,AuditLogDialog,RecordIssueDialog,SegmentedPillToggle,TableColumnFilter,TableColumnManager,BulkUpdateDialog},
  data(){return{...script.data.call(this),activeTab:0,qcDialogOpen:false,qcTargetShipping:null,auditLogDialogOpen:false,auditLogRecordId:0,issueDialogOpen:false,issueDialogRecordId:0,sellTabs:[{value:0,label:'list_shipping',icon:'mdi-view-list-outline'},...(useAuth().hasPermission('shippings.create')?[{value:1,label:'add_shipping',icon:'mdi-sticker-plus-outline'}]:[])]}},
  computed:{
    ...script.computed,
    auth(){return useAuth()},
    defaultColWidths() {
      return {
        ...tableConfigMixin.computed.defaultColWidths.call(this),
        _qc_status: 130,
        _price_status: 132,
      };
    },
  },
  methods:{
    ...script.methods,
    openQcDialog(item) {
      if (!item || !this.catHasQualityControl(item)) return;
      if (!this.auth.hasPermission('quality_control.view') && !this.auth.hasPermission('quality_control.create')) return;
      this.qcTargetShipping = item;
      this.qcDialogOpen = true;
    },
    onQcSaved(qc) {
      const targetId = Number(qc?.shipping_id || this.qcTargetShipping?.id || 0);
      if (!targetId) return;
      if (qc && typeof qc === 'object') {
        const res = this._applyQcUpdateToList(targetId, 'updated', qc);
        if (res?.patched) this._syncWorkerAfterPatch();
      }
      this._fetchAndPatchSingleShipping(targetId, 'updated', true);
    },
    onQcDeleted(qcId) {
      const targetId = Number(this.qcTargetShipping?.id || 0);
      if (!targetId && !qcId) return;
      const res = this._applyQcUpdateToList(targetId, 'deleted', null, qcId);
      if (res?.patched) this._syncWorkerAfterPatch();
      if (targetId) this._fetchAndPatchSingleShipping(targetId, 'updated', true);
    },
    openAuditLog(id){this.auditLogRecordId=id;this.auditLogDialogOpen=true},
    openIssueDialog(id){this.issueDialogRecordId=id;this.issueDialogOpen=true},
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.main.add_snackbar({ show: true, message: this.$t('copy_success'), color: 'success' });
        }).catch(() => {
          this.main.add_snackbar({ show: true, message: String(text), color: '#4643a0' });
        });
      } else {
        this.main.add_snackbar({ show: true, message: String(text), color: '#4643a0' });
      }
    },
    getShippingMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions (Top horizontal card in FileContextMenu)
      const commonItems = [
        {
          title: this.$t('view'),
          icon: 'mdi-eye-outline',
          color: '#4643a0',
          action: () => this.$router.push({ name: 'view_shipping', params: { id: item.id } })
        }
      ];

      if (typeof this.exportTableToExcel === 'function') {
        commonItems.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`shipping_${item.reference || item.id}`, [item])
        });
      }

      const refText = item.reference || (item.shipping_tracking_number && item.shipping_tracking_number.length ? item.shipping_tracking_number.join(', ') : null) || item.id;
      if (refText) {
        commonItems.push({
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(refText)
        });
      }

      if (this.auth.hasPermission('shippings.edit')) {
        commonItems.push({
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: 'warning',
          action: () => this.$router.push({ name: 'edit_shipping', params: { id: item.id } })
        });
      }

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Workflows & Quality
      const workflowItems = [];
      if (this.catHasQualityControl(item) && this.auth.hasPermission('quality_control.view')) {
        workflowItems.push({
          title: this.$t('qc_inspection'),
          icon: 'mdi-clipboard-check-outline',
          color: QC_ACCENT,
          shortcut: 'Alt + Q',
          action: () => this.openQcDialog(item)
        });
      }
      if (workflowItems.length > 0) {
        sections.push({
          key: 'workflows',
          subheader: this.$t('workflows_quality'),
          items: workflowItems
        });
      }

      // 3. Tracking & Audit
      const trackingItems = [
        {
          title: this.$t('audit_log'),
          icon: 'mdi-history',
          color: 'blue-grey',
          shortcut: 'Alt + A',
          action: () => this.openAuditLog(item.id)
        },
        {
          title: this.$t('record_issues'),
          icon: 'mdi-flag-outline',
          color: (item._open_issues || 0) > 0 ? 'error' : 'blue-grey',
          badge: (item._open_issues || 0) > 0 ? item._open_issues : null,
          badgeColor: 'error',
          action: () => this.openIssueDialog(item.id)
        }
      ];

      sections.push({
        key: 'tracking',
        subheader: this.$t('tracking_auditing'),
        items: trackingItems
      });

      // 4. Danger Zone
      if (this.auth.hasPermission('shippings.delete')) {
        sections.push({
          key: 'danger',
          subheader: this.$t('danger_zone'),
          items: [
            {
              title: this.$t('delete'),
              icon: 'mdi-delete-outline',
              color: 'error',
              destructive: true,
              shortcut: 'DELETE',
              action: () => this.confirmDelete(item.id)
            }
          ]
        });
      }

      return sections;
    }
  },
  watch:{...script.watch,activeTab(v){if(v===0)this.$nextTick(()=>window.dispatchEvent(new Event('resize')))},showInvoice(v){if(v&&this.selectedShippings.length){this.fetchNextTracking(this.invForm.type_invoice||'local')}}},
  mounted(){script.mounted.call(this);if(this.loadTableConfig)this.loadTableConfig()},
  beforeUnmount(){if(script.beforeUnmount)script.beforeUnmount.call(this)},
};
</script>
<style scoped>
.virtual-spacer-row, .virtual-spacer-row td {
  padding: 0 !important;
  margin: 0 !important;
  border: none !important;
  line-height: 0 !important;
  font-size: 0 !important;
  background: transparent !important;
  pointer-events: none;
}
.ls-table-loader {
  position: sticky;
  top: 0;
  z-index: 6;
}
.ls-card{border-radius:20px!important;font-family:'Inter',sans-serif}
.ls-tab-toolbar{background:rgba(var(--v-theme-surface),.95);border:1px solid rgba(70,67,160,.2)!important;box-shadow:0 2px 8px rgba(55,46,125,.04)}
.ls-segmented-toggle{background:rgba(var(--v-theme-on-surface),.02)}
.ls-hero{background:linear-gradient(135deg,#372e7d 0%,#4643a0 40%,#6c66bb 100%);border-radius:inherit;border-bottom-left-radius:0;border-bottom-right-radius:0;min-height:100px}
.ls-hero-inner{position:relative;z-index:1;padding:22px 26px;color:#fff;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
.ls-hero-title{font-size:19px;font-weight:800}
.ls-hero-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.ls-hero-kpi{display:flex;flex-direction:column;align-items:flex-start;padding:6px 14px;background:rgba(255,255,255,.14);backdrop-filter:blur(8px);border-radius:12px;border:1px solid rgba(255,255,255,.2);min-width:90px}
.ls-kpi-val{font-size:14px;font-weight:800;line-height:1.2;color:#ffffff}
.ls-kpi-lbl{font-size:10px;text-transform:uppercase;letter-spacing:.5px;opacity:.85;color:#ede7f6}
.adv-panel{border:1.5px solid rgba(70,67,160,.15);background:rgba(70,67,160,.03)}
.ls-table-wrap{
  overflow:auto;
  max-height:calc(100vh - 300px);
  border-radius:12px;
  border:1px solid rgba(var(--v-border-color),.12);
  scrollbar-width:thin!important;
  scrollbar-color:rgba(0,0,0,.12) transparent!important;
}
.ls-table-wrap:hover{scrollbar-color:rgba(0,0,0,.32) transparent!important}
.ls-table-wrap::-webkit-scrollbar{width:4px!important;height:4px!important}
.ls-table-wrap::-webkit-scrollbar-button{display:none!important;width:0!important;height:0!important}
.ls-table-wrap::-webkit-scrollbar-track{background:transparent!important;margin:2px 0!important}
.ls-table-wrap::-webkit-scrollbar-corner{background:transparent!important}
.ls-table-wrap::-webkit-scrollbar-thumb{background:rgba(0,0,0,.12)!important;border-radius:999px!important;transition:background .2s ease!important}
.ls-table-wrap:hover::-webkit-scrollbar-thumb,.ls-table-wrap::-webkit-scrollbar-thumb:hover{background:rgba(0,0,0,.32)!important}
.ls-table-wrap::-webkit-scrollbar-thumb:active{background:rgba(0,0,0,.55)!important}

:deep(.v-theme--dark) .ls-table-wrap,
.v-theme--dark .ls-table-wrap{scrollbar-color:rgba(255,255,255,.12) transparent!important}
:deep(.v-theme--dark) .ls-table-wrap:hover,
.v-theme--dark .ls-table-wrap:hover{scrollbar-color:rgba(255,255,255,.32) transparent!important}
:deep(.v-theme--dark) .ls-table-wrap::-webkit-scrollbar-thumb,
.v-theme--dark .ls-table-wrap::-webkit-scrollbar-thumb{background:rgba(255,255,255,.12)!important}
:deep(.v-theme--dark) .ls-table-wrap:hover::-webkit-scrollbar-thumb,
:deep(.v-theme--dark) .ls-table-wrap::-webkit-scrollbar-thumb:hover,
.v-theme--dark .ls-table-wrap:hover::-webkit-scrollbar-thumb,
.v-theme--dark .ls-table-wrap::-webkit-scrollbar-thumb:hover{background:rgba(255,255,255,.32)!important}
:deep(.v-theme--dark) .ls-table-wrap::-webkit-scrollbar-thumb:active,
.v-theme--dark .ls-table-wrap::-webkit-scrollbar-thumb:active{background:rgba(255,255,255,.55)!important}
.ls-table{width:100%;border-collapse:separate;border-spacing:0;font-size:13px;table-layout:fixed}
.ls-thead{position:sticky;top:0;z-index:4;background:rgb(var(--v-theme-surface))}
.ls-thead th{position:sticky;top:0}
.ls-th{position:sticky;top:0;padding:8px 8px;text-align:center;white-space:nowrap;border-bottom:2px solid rgba(var(--v-border-color),.12);background:rgb(var(--v-theme-surface));transition:background .15s;overflow:hidden;box-sizing:border-box}
.ls-th-actions{text-align:center!important;overflow:visible!important;width:172px!important;min-width:172px!important;max-width:172px!important}
.ls-td{padding:8px 10px;text-align:center;border-bottom:1px solid rgba(var(--v-border-color),.06);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;box-sizing:border-box}
.ls-td-actions{overflow:visible!important;text-overflow:clip!important;padding:4px 6px!important;white-space:nowrap!important;width:172px!important;min-width:172px!important;max-width:172px!important}
.ls-actions-wrapper{display:inline-flex;align-items:center;justify-content:center;gap:4px;white-space:nowrap;flex-wrap:nowrap}
.ls-actions-wrapper .v-btn{flex-shrink:0!important;width:28px!important;height:28px!important;min-width:28px!important;min-height:28px!important}
.ls-col-resizer{position:absolute;top:0;right:0;width:6px;height:100%;cursor:col-resize;user-select:none;z-index:6;background:transparent;transition:background .15s}
.ls-col-resizer:hover,.ls-col-resizer-active{background:#4643a0!important;width:3px!important}
.ls-th-pin-btn{opacity:.65;transition:opacity .15s}.ls-th-pin-btn:hover{opacity:1}
.ls-active-sorts-strip{font-family:'Inter',sans-serif}
.ls-col-pin:not(.erp-tfoot-pin){position:sticky!important;z-index:2!important;background-color:#ffffff!important}
.ls-th-pin{position:sticky!important;top:0!important;z-index:6!important;background-color:#f8fafc!important}
:deep(.v-theme--dark) .ls-col-pin:not(.erp-tfoot-pin),
:deep(.v-theme--dark) .ls-th-pin,
.v-theme--dark .ls-col-pin:not(.erp-tfoot-pin),
.v-theme--dark .ls-th-pin {
  background-color: #1e293b !important;
  color: #f1f5f9 !important;
}
.erp-spotlight-count{display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:16px;padding:0 5px;border-radius:9999px;font-size:10px;font-weight:700;background-color:rgba(15,23,42,.08);color:inherit}
.erp-spotlight-count--client{background-color:rgba(0,131,143,.14);color:#006064}
:deep(.v-theme--dark) .erp-spotlight-count,.v-theme--dark .erp-spotlight-count{background-color:rgba(255,255,255,.1)}
:deep(.v-theme--dark) .erp-spotlight-count--client,.v-theme--dark .erp-spotlight-count--client{background-color:rgba(0,131,143,.24);color:#4DD0E1}
.ls-th-dragover{background:rgba(70,67,160,.08)!important}
.ls-th-inner{display:flex;align-items:center;justify-content:center;gap:2px}
.ls-th-title{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;opacity:.7;cursor:pointer}
.drag-handle{cursor:grab;opacity:.5;transition:opacity .15s}.drag-handle:hover{opacity:1}
.sort-badge-s{font-size:9px;background:#4643a0;color:#fff;border-radius:50%;width:14px;height:14px;display:inline-flex;align-items:center;justify-content:center}
.ls-row:hover{background:rgba(70,67,160,.04)}.ls-row-expanded{background:rgba(70,67,160,.06)}
.ls-expand-content{padding:12px 24px;background:rgba(var(--v-border-color),.03)}
.ls-td-expand{padding:4px 2px!important;overflow:visible!important}
.ls-expand-btn-wrap{position:relative;display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px}
.ls-expand-filter-dot{position:absolute;top:1px;right:1px;width:7px;height:7px;border-radius:50%;background:#4643a0;border:1.5px solid rgb(var(--v-theme-surface));box-shadow:0 0 0 1.5px rgba(70,67,160,.32);pointer-events:none}
:deep(.v-theme--dark) .ls-expand-filter-dot,.v-theme--dark .ls-expand-filter-dot{box-shadow:0 0 0 1.5px rgba(108,102,187,.45)}
.ls-detail-filter-banner{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px 12px;padding:7px 12px;border-radius:10px;background:rgba(70,67,160,.08);border:1px solid rgba(70,67,160,.24);font-size:12px}
.ls-detail-filter-banner__left,.ls-detail-filter-banner__right{display:flex;align-items:center;flex-wrap:wrap;gap:6px}
.ls-detail-filter-banner__count{font-weight:700;color:#372e7d}
.ls-detail-filter-banner__sub-lbl{font-size:11px;font-weight:600;opacity:.78}
:deep(.v-theme--dark) .ls-detail-filter-banner,.v-theme--dark .ls-detail-filter-banner{background:rgba(70,67,160,.18);border-color:rgba(108,102,187,.38)}
:deep(.v-theme--dark) .ls-detail-filter-banner__count,.v-theme--dark .ls-detail-filter-banner__count{color:#B3ADE8}
.ls-tfoot-summary-wrap{display:inline-flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;max-width:100%}
.ls-tfoot-summary-wrap--filtered .erp-tfoot-summary-tag{padding:1px 7px}
.ls-tfoot-detail-pill{display:inline-flex;align-items:center;gap:3px;max-width:100%;padding:1px 6px;border-radius:9999px;font-size:9.5px;font-weight:700;line-height:1.15;letter-spacing:.15px;font-variant-numeric:tabular-nums;background:rgba(70,67,160,.14);border:1px solid rgba(70,67,160,.36);color:#372e7d;cursor:help;overflow:hidden}
.ls-tfoot-detail-pill__ico{flex-shrink:0}
.ls-tfoot-detail-pill__txt{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ls-tfoot-metric--filtered{cursor:help}
:deep(.v-theme--dark) .ls-tfoot-detail-pill,.v-theme--dark .ls-tfoot-detail-pill{background:rgba(108,102,187,.24);border-color:rgba(108,102,187,.48);color:#B3ADE8}
.ls-detail-group{border:1px solid rgba(var(--v-border-color),.12);border-radius:10px;overflow-x:auto}
.ls-detail-group-header{padding:8px 14px;background:rgba(70,67,160,.06);font-size:13px}
.ls-detail-table{width:100%;border-collapse:collapse;font-size:12px}
.ls-detail-table th{padding:6px 10px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;opacity:.6;text-align:center;border-bottom:1px solid rgba(var(--v-border-color),.1)}
.ls-detail-table td{padding:6px 10px;text-align:center;border-bottom:1px solid rgba(var(--v-border-color),.05)}
.ls-detail-row--price-mismatch{background:rgba(245,158,11,.08)!important;box-shadow:inset 3px 0 0 #F59E0B}
:deep(.v-theme--dark) .ls-detail-row--price-mismatch,.v-theme--dark .ls-detail-row--price-mismatch{background:rgba(245,158,11,.15)!important}
.ls-price-mismatch-dot{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:9999px;background:rgba(245,158,11,.14);border:1px solid rgba(245,158,11,.36)}
.ls-detail-foot td{padding:8px 10px;background:rgba(70,67,160,.04);border-top:1px solid rgba(70,67,160,.15)}
.ls-panel-card{border:1.5px solid rgba(70,67,160,.12);border-radius:14px;padding:12px;background:rgba(var(--v-theme-surface),1)}
.ls-panel-header{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;opacity:.7;margin-bottom:8px;display:flex;align-items:center}
.ls-stats-panel{max-height:400px}
.ls-stat-item{padding:8px 10px;border-radius:10px;background:rgba(70,67,160,.03);border:1px solid rgba(70,67,160,.06)}
.export-detail-table-wrap{overflow-x:auto;border:1px solid rgba(70,67,160,.15);border-radius:10px;margin-top:4px}
.export-detail-table{width:100%;border-collapse:collapse;font-size:12px}
.export-detail-table thead{background:rgba(70,67,160,.08)}
.export-detail-table th{padding:6px 10px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;color:#4643a0;text-align:center;border-bottom:1.5px solid rgba(70,67,160,.2);white-space:nowrap}
.export-detail-table td{padding:4px 8px;text-align:center;border-bottom:1px solid rgba(70,67,160,.06)}
.export-detail-table tbody tr:hover{background:rgba(70,67,160,.04)}
.export-input .v-field__input{font-size:12px;min-height:28px!important;padding:2px 6px!important}
.ls-date-presets-wrapper{width:100%;overflow-x:auto;scrollbar-width:none}

/* Fullscreen Expanded Workspace Mode */
.ls-fullscreen-mode {
  position: fixed !important;
  top: var(--v-layout-top, 64px) !important;
  left: var(--v-layout-left, 64px) !important;
  right: 0 !important;
  bottom: 0 !important;
  width: auto !important;
  height: auto !important;
  z-index: 1000 !important;
  background: rgb(var(--v-theme-surface)) !important;
  display: flex !important;
  flex-direction: column !important;
  padding: 12px 16px !important;
  box-sizing: border-box !important;
  overflow: hidden !important;
  border-radius: 0 !important;
  box-shadow: none !important;
  transition: left var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1));
}
.app-drawer-rail .ls-fullscreen-mode {
  transition-duration: var(--nav-drawer-close-ms, 300ms);
}
@media (prefers-reduced-motion: reduce) {
  .ls-fullscreen-mode,
  .app-drawer-rail .ls-fullscreen-mode {
    transition: left 240ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
}
.app-drawer-mobile .ls-fullscreen-mode,
.app-drawer-mobile.app-drawer-rail .ls-fullscreen-mode {
  left: 0 !important;
  transition: none !important;
}
@media (max-width: 959.98px) {
  .ls-fullscreen-mode,
  .app-drawer-rail .ls-fullscreen-mode {
    left: 0 !important;
    transition: none !important;
  }
}
.ls-fullscreen-mode .ls-toolbar {
  flex-shrink: 0;
}
.ls-fullscreen-mode .ls-table-wrap {
  flex: 1 1 0% !important;
  min-height: 0 !important;
  max-height: none !important;
  overflow: auto !important;
}

/* Density Controls */
.density-comfortable tbody .ls-td {
  padding: 12px 10px !important;
  font-size: 13px !important;
}
.density-comfortable .ls-th {
  padding: 10px 8px !important;
}
.density-compact tbody .ls-td {
  padding: 6px 8px !important;
  font-size: 12px !important;
}
.density-compact .ls-th {
  padding: 8px 8px !important;
}
.density-dense tbody .ls-td {
  padding: 3px 5px !important;
  font-size: 11px !important;
}
.density-dense .ls-th {
  padding: 5px 4px !important;
}
.density-dense .v-chip {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 5px !important;
}
.density-dense .ls-actions-wrapper .v-btn {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}
.ls-th-checkbox,
.ls-td-checkbox,
.density-comfortable .ls-th-checkbox,
.density-comfortable .ls-td-checkbox,
.density-compact .ls-th-checkbox,
.density-compact .ls-td-checkbox,
.density-dense .ls-th-checkbox,
.density-dense .ls-td-checkbox {
  padding: 0 !important;
  text-align: left !important;
  overflow: visible !important;
}
</style>



