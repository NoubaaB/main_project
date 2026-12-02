<template>
  <div class="po-list-tab" :class="{ 'po-dark': main.is_dark }">
    <!-- Compact KPI Overview & Status Filter Card -->
    <div class="lc-panel-card mb-3">
      <div class="lc-panel-header d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <div class="d-flex align-center">
          <v-icon size="16" color="#E65100" class="mr-1">mdi-bank-transfer-out</v-icon>
          <span>{{ $t('payment_orders_overview') }}</span>
        </div>
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            size="small"
            variant="tonal"
            color="#E65100"
            rounded="lg"
            prepend-icon="mdi-refresh"
            :loading="orderStore.loading"
            @click="fetchOrders(true)"
          >
            {{ $t('refresh') }}
          </v-btn>
          <v-btn
            v-if="canCreate"
            size="small"
            variant="flat"
            color="#E65100"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-plus"
            @click="openCreateDialog"
          >
            {{ $t('create_payment_order') }}
          </v-btn>
        </div>
      </div>

      <!-- 4 KPI Stat Tiles -->
      <v-row dense class="mb-3">
        <v-col cols="6" sm="3">
          <div class="po-stat-tile pa-3 rounded-xl">
            <div class="text-caption text-medium-emphasis">{{ $t('total_orders') }}</div>
            <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #E65100;">
              {{ colFilteredItems.length }}
            </div>
          </div>
        </v-col>
        <v-col cols="6" sm="3">
          <div class="po-stat-tile pa-3 rounded-xl">
            <div class="text-caption text-medium-emphasis">{{ $t('issued') }}</div>
            <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #F57C00;">
              {{ filteredStatusCounts.issued }}
            </div>
          </div>
        </v-col>
        <v-col cols="6" sm="3">
          <div class="po-stat-tile pa-3 rounded-xl">
            <div class="text-caption text-medium-emphasis">{{ $t('executed') }}</div>
            <div class="text-h6 font-weight-bold fnm-currency-num text-success">
              {{ filteredStatusCounts.executed }}
            </div>
          </div>
        </v-col>
        <v-col cols="6" sm="3">
          <div class="po-stat-tile pa-3 rounded-xl">
            <div class="text-caption text-medium-emphasis">{{ $t('total_amount') }}</div>
            <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #E65100;">
              {{ main.formatDisplayNumber(totalFilteredAmount) }} <span class="text-caption">{{ main.currency }}</span>
            </div>
          </div>
        </v-col>
      </v-row>

      <!-- Status Filter Segmented Toggle -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 pt-2 border-t">
        <SegmentedPillToggle
          v-model="statusFilter"
          :items="statusFilterItems"
          color="#E65100"
          size="small"
          @update:model-value="onStatusFilterChange"
        />
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-chip size="small" color="#E65100" variant="tonal" class="font-weight-bold fnm-currency-num">
            <v-icon start size="14">mdi-file-document-multiple-outline</v-icon>
            {{ totalInvoicesCount }} {{ $t('supplier_invoices') }}
          </v-chip>
        </div>
      </div>
    </div>

    <!-- Analytics Row: Calendar (3) | Chart (6) | Statistics (3) -->
    <v-row dense class="mb-3">
      <!-- Date Range Panel -->
      <v-col cols="12" md="3">
        <div class="lc-panel-card" style="height: 100%;">
          <div class="lc-panel-header d-flex align-center justify-space-between mb-2">
            <div class="d-flex align-center">
              <v-icon size="16" color="#E65100" class="mr-1">mdi-calendar-range</v-icon>
              <span>{{ $t('date_range') }}</span>
            </div>
            <v-chip v-if="datePreset" size="x-small" color="#E65100" variant="tonal" class="font-weight-bold">
              {{ $t(datePreset) }}
            </v-chip>
          </div>
          <div class="mb-2 d-flex justify-center lc-date-presets-wrapper">
            <SegmentedPillToggle
              v-model="datePreset"
              :items="datePresetOptions"
              color="#E65100"
              size="x-small"
              block
              @update:model-value="onDatePresetChange"
            />
          </div>
          <DatePicker
            v-model.range="dateRangeVC"
            :is-dark="main.is_dark"
            :locale="main.lang?.short || 'en'"
            mode="date"
            :color="datePickerColor"
            :max-date="maxRangeDate"
            expanded
            @update:model-value="onDateRangeChange"
          />
          <div class="lc-selected-range mt-2 pt-2 border-t d-flex align-center justify-center ga-2 flex-nowrap">
            <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold" :title="$t('start_date')">
              <v-icon start size="12">mdi-calendar-start</v-icon>
              {{ main.formateDate(dateRange[0]) }}
            </v-chip>
            <v-icon size="12" color="grey">mdi-arrow-right</v-icon>
            <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold" :title="$t('end_date')">
              <v-icon start size="12">mdi-calendar-end</v-icon>
              {{ main.formateDate(dateRange[1] || dateRange[0]) }}
            </v-chip>
          </div>
        </div>
      </v-col>

      <!-- Analytics ApexChart -->
      <v-col cols="12" md="6">
        <div class="lc-panel-card" style="height: 100%;">
          <div class="lc-panel-header d-flex align-center justify-space-between">
            <div class="d-flex align-center">
              <v-icon size="16" color="#E65100" class="mr-1">mdi-chart-areaspline</v-icon>
              <span>{{ $t('analytics') }}</span>
            </div>
            <v-btn-toggle v-model="chartMode" mandatory density="compact" color="#E65100" variant="outlined" rounded="lg" divided>
              <v-btn value="daily" size="x-small">{{ $t('daily') }}</v-btn>
              <v-btn value="monthly" size="x-small">{{ $t('monthly') }}</v-btn>
              <v-btn value="yearly" size="x-small">{{ $t('yearly') }}</v-btn>
            </v-btn-toggle>
          </div>
          <div v-if="orderStore.loading" class="d-flex flex-column justify-space-between" style="height: 260px; padding: 16px;">
            <div class="d-flex align-end justify-space-between ga-2" style="height: 200px; width: 100%;">
              <div v-for="b in 12" :key="'po-chart-skel-' + b" class="skel-bone" :style="{ width: '5%', height: (25 + (b * 19) % 65) + '%', borderRadius: '4px 4px 0 0' }"></div>
            </div>
            <div class="d-flex justify-space-between mt-2">
              <div v-for="t in 6" :key="'po-chart-lbl-' + t" class="skel-bone" style="width: 36px; height: 10px; border-radius: 4px;"></div>
            </div>
          </div>
          <apexchart
            v-else-if="chartSeries[0].data.length"
            type="line"
            :height="260"
            :options="chartOptions"
            :series="chartSeries"
          />
          <div v-else class="d-flex align-center justify-center" style="height: 220px; opacity: 0.4;">
            <v-icon size="48" color="grey">mdi-chart-line-variant</v-icon>
          </div>
        </div>
      </v-col>

      <!-- Statistics Panel -->
      <v-col cols="12" md="3">
        <div class="lc-panel-card lc-stats-panel" style="height: 100%; overflow-y: auto;">
          <div class="lc-panel-header">
            <v-icon size="16" color="#E65100" class="mr-1">mdi-chart-box-outline</v-icon>
            <span>{{ $t('statistics') }}</span>
          </div>
          <div v-if="orderStore.loading" class="d-flex flex-column ga-3 py-2">
            <div v-for="s in 3" :key="'po-skel-stat-' + s" class="lc-stat-item mb-2">
              <div class="d-flex align-center justify-space-between mb-1.5">
                <div class="skel-bone" style="width: 90px; height: 18px; border-radius: 999px;"></div>
                <div class="skel-bone" style="width: 40px; height: 18px; border-radius: 999px;"></div>
              </div>
              <div class="skel-bone mb-2" style="width: 100%; height: 5px; border-radius: 999px;"></div>
              <div class="d-flex flex-column ga-1.5">
                <div class="d-flex align-center ga-1.5">
                  <div class="skel-bone skel-circle" style="width: 12px; height: 12px; flex-shrink: 0;"></div>
                  <div class="skel-bone" style="width: 55px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 65px; height: 11px;"></div>
                </div>
                <div class="d-flex align-center ga-1.5">
                  <div class="skel-bone skel-circle" style="width: 12px; height: 12px; flex-shrink: 0;"></div>
                  <div class="skel-bone" style="width: 65px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 75px; height: 11px;"></div>
                </div>
              </div>
            </div>
            <v-divider class="my-2" />
            <div class="d-flex flex-column ga-2">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-circle" style="width: 14px; height: 14px; flex-shrink: 0;"></div>
                <div class="skel-bone" style="width: 70px; height: 12px;"></div>
                <div class="skel-bone ml-auto" style="width: 80px; height: 12px;"></div>
              </div>
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-circle" style="width: 14px; height: 14px; flex-shrink: 0;"></div>
                <div class="skel-bone" style="width: 65px; height: 12px;"></div>
                <div class="skel-bone ml-auto" style="width: 85px; height: 12px;"></div>
              </div>
            </div>
          </div>
          <template v-else>
            <!-- Per-Beneficiary Breakdown -->
            <div v-for="(stat, si) in beneficiaryStats" :key="'po-stat-' + si" class="lc-stat-item mb-2">
              <div class="d-flex align-center justify-space-between mb-1 ga-1">
                <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold text-truncate" style="max-width: 165px;">
                  {{ stat.name }} ({{ stat.count }})
                </v-chip>
                <v-chip size="x-small" color="#E65100" variant="elevated" class="font-weight-bold fnm-currency-num">
                  {{ totalFilteredAmount > 0 ? Math.round((stat.amount / totalFilteredAmount) * 1000) / 10 : 0 }}%
                </v-chip>
              </div>
              <v-progress-linear
                :model-value="totalFilteredAmount > 0 ? (stat.amount / totalFilteredAmount) * 100 : 0"
                color="#E65100"
                :bg-color="main.is_dark ? 'rgba(230, 81, 0, 0.22)' : '#FFE0B2'"
                height="5"
                rounded
                class="mb-1"
              />
              <div class="d-flex flex-column ga-1 text-caption">
                <div class="d-flex align-center ga-1">
                  <v-icon size="12" color="#E65100">mdi-file-document-multiple-outline</v-icon>
                  <span class="text-medium-emphasis">{{ $t('supplier_invoices') }}:</span>
                  <b style="color: #E65100;" class="fnm-currency-num">{{ stat.invoicesCount }}</b>
                </div>
                <div class="d-flex align-center ga-1">
                  <v-icon size="12" color="deep-orange">mdi-cash</v-icon>
                  <span class="text-medium-emphasis">{{ $t('total_amount') }}:</span>
                  <b class="text-deep-orange fnm-currency-num">{{ main.formatDisplayNumber(stat.amount) }} {{ main.currency }}</b>
                </div>
              </div>
            </div>
            <v-divider class="my-2" />
            <!-- Status Counts -->
            <div class="d-flex flex-wrap ga-1 mb-2">
              <v-chip
                v-for="stKey in statusKeys"
                :key="'st-stat-' + stKey"
                size="x-small"
                :color="statusColor(stKey)"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t(stKey) }}: <span class="ml-1 fnm-currency-num">{{ filteredStatusCounts[stKey] }}</span>
              </v-chip>
            </div>
            <v-divider class="my-2" />
            <!-- Summary Totals -->
            <div class="d-flex flex-column ga-1">
              <div class="d-flex align-center ga-1">
                <v-icon size="14" color="#E65100">mdi-bank-transfer-out</v-icon>
                <span class="text-caption font-weight-bold">{{ $t('total_orders') }}:</span>
                <b style="color: #E65100;" class="text-caption fnm-currency-num">{{ colFilteredItems.length }}</b>
              </div>
              <div class="d-flex align-center ga-1">
                <v-icon size="14" color="#F57C00">mdi-file-document-multiple-outline</v-icon>
                <span class="text-caption font-weight-bold">{{ $t('supplier_invoices') }}:</span>
                <b style="color: #F57C00;" class="text-caption fnm-currency-num">{{ totalInvoicesCount }}</b>
              </div>
              <div class="d-flex align-center ga-1">
                <v-icon size="14" color="deep-orange">mdi-sigma</v-icon>
                <span class="text-caption font-weight-bold">{{ $t('total_amount') }}:</span>
                <b class="text-deep-orange text-caption fnm-currency-num">{{ main.formatDisplayNumber(totalFilteredAmount) }} {{ main.currency }}</b>
              </div>
            </div>
          </template>
        </div>
      </v-col>
    </v-row>

    <!-- Unified Command & Filter Toolbar -->
    <div class="lc-toolbar mb-3 pa-2 px-3 rounded-xl">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <!-- Left Side: Search, Create, Bulk Actions & Clear Filters -->
        <div class="d-flex align-center flex-wrap ga-2 flex-grow-1" style="min-width: 260px;">
          <v-text-field
            v-model="searchQuery"
            density="compact"
            variant="outlined"
            rounded="lg"
            hide-details
            clearable
            color="#E65100"
            prepend-inner-icon="mdi-magnify"
            :placeholder="$t('search_payment_orders_placeholder')"
            style="min-width: 220px; max-width: 300px;"
          />

          <v-btn
            v-if="canCreate"
            variant="flat"
            color="#E65100"
            rounded="lg"
            size="small"
            class="text-white font-weight-bold"
            prepend-icon="mdi-plus"
            @click="openCreateDialog"
          >
            {{ $t('create_payment_order') }}
          </v-btn>

          <v-btn
            v-if="selectedIds.length"
            variant="tonal"
            color="#E65100"
            rounded="lg"
            size="small"
            prepend-icon="mdi-eye-outline"
            :title="$t('view_supplier_payment_order')"
            @click="viewOrders(selectedIds, false)"
          >
            {{ $t('view') }} {{ $t('selected') }} ({{ selectedIds.length }})
          </v-btn>

          <v-btn
            v-if="selectedIds.length"
            color="#E65100"
            variant="flat"
            size="small"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-printer"
            @click="viewOrders(selectedIds, true)"
          >
            {{ $t('print') }} ({{ selectedIds.length }})
          </v-btn>

          <v-btn
            v-if="selectedIds.length && canDelete"
            color="error"
            variant="tonal"
            size="small"
            rounded="lg"
            prepend-icon="mdi-delete"
            @click="confirmBulkDelete"
          >
            {{ $t('delete_selected') }} ({{ selectedIds.length }})
          </v-btn>

          <div v-if="selectedIds.length && canEdit" class="d-flex align-center ga-2 flex-wrap po-bulk-status-group">
            <v-select
              v-model="bulkStatus"
              :items="bulkStatusOptions"
              item-title="title"
              item-value="value"
              :label="$t('status')"
              :placeholder="$t('select_status')"
              variant="outlined"
              density="compact"
              rounded
              clearable
              color="#E65100"
              hide-details="auto"
              prepend-inner-icon="mdi-swap-horizontal-bold"
              style="min-width: 185px; max-width: 225px;"
            >
              <template #item="{ props: itemProps, item }">
                <v-list-item v-bind="itemProps" density="compact">
                  <template #prepend>
                    <v-icon size="16" :color="item.raw.color">{{ item.raw.icon }}</v-icon>
                  </template>
                </v-list-item>
              </template>
            </v-select>
            <v-btn
              color="#E65100"
              variant="flat"
              size="small"
              rounded="lg"
              class="text-white font-weight-bold"
              prepend-icon="mdi-check-decagram-outline"
              :disabled="!bulkStatus"
              :loading="statusUpdating"
              @click="openBulkStatusDialog"
            >
              {{ $t('change_status') }} ({{ selectedIds.length }})
            </v-btn>
          </div>

          <v-btn
            v-if="hasAnyFilter"
            variant="text"
            color="warning"
            rounded="lg"
            size="small"
            prepend-icon="mdi-filter-off"
            @click="clearAllFilters"
          >
            {{ $t('clear_filters') }}
            <v-badge
              v-if="activeColFiltersCount > 0"
              :content="activeColFiltersCount"
              color="warning"
              inline
              class="ml-1"
            />
          </v-btn>
        </div>

        <!-- Right Side: Records Counter, Expand All, Columns Manager, Export & Expand View -->
        <div class="d-flex align-center flex-wrap ga-2">
          <v-chip size="small" variant="tonal" color="#E65100" class="font-weight-medium fnm-currency-num">
            {{ colFilteredItems.length }} / {{ mappedOrders.length }} {{ $t('records') }}
          </v-chip>

          <v-divider vertical class="mx-1 my-1" style="height: 22px;" />

          <!-- Expand / Collapse All Details Button -->
          <v-btn
            :variant="isAllExpanded ? 'flat' : 'tonal'"
            :color="isAllExpanded ? 'warning' : '#E65100'"
            rounded="lg"
            size="small"
            class="lc-filter-btn"
            :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
            @click="toggleExpandAll"
          >
            <v-icon size="16" class="mr-1">{{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}</v-icon>
            {{ isAllExpanded ? $t('collapse_all') : $t('expand_all') }}
            <v-badge
              v-if="expandedCount > 0"
              :content="expandedCount"
              :color="isAllExpanded ? 'warning' : '#E65100'"
              inline
              class="ml-1"
            />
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
                rounded="lg"
                prepend-icon="mdi-file-export-outline"
                class="font-weight-medium"
              >
                {{ $t('export') }}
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
              <v-divider v-if="selectedIds.length" class="my-1" />
              <v-list-item v-if="selectedIds.length" prepend-icon="mdi-file-excel-outline" @click="exportSelectedToExcel">
                <v-list-item-title class="text-caption font-weight-medium">
                  {{ $t('export_selected_only', { count: selectedIds.length }) }} (.xlsx)
                </v-list-item-title>
              </v-list-item>
              <v-list-item v-if="selectedIds.length" prepend-icon="mdi-file-delimited-outline" @click="exportSelectedToCsv">
                <v-list-item-title class="text-caption font-weight-medium">
                  {{ $t('export_selected_only', { count: selectedIds.length }) }} (.csv)
                </v-list-item-title>
              </v-list-item>
            </v-list>
          </v-menu>

          <!-- Expand View Button -->
          <v-btn
            :variant="isExpandedView ? 'flat' : 'elevated'"
            :color="isExpandedView ? 'warning' : '#E65100'"
            rounded="lg"
            size="small"
            class="lc-filter-btn font-weight-bold"
            :class="{ 'text-white': !isExpandedView }"
            :prepend-icon="isExpandedView ? 'mdi-arrow-collapse-all' : 'mdi-arrow-expand-all'"
            :title="isExpandedView ? $t('collapse_view') : $t('expand_view')"
            @click="toggleExpandedView"
          >
            {{ isExpandedView ? $t('collapse_view') : $t('expand_view') }}
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Table Container (Normal Mode and Fullscreen Expanded Mode) -->
    <div
      class="lc-table-container"
      :class="{
        'lc-fullscreen-mode': isExpandedView,
        ['density-' + tableDensity]: true,
      }"
    >
      <!-- Dedicated Fullscreen Command Bar -->
      <div v-if="isExpandedView" class="lc-fullscreen-header mb-3 pa-2 px-3 rounded-xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2">
          <!-- Left: Module Brand & Live KPI Chips -->
          <div class="d-flex align-center ga-2 flex-wrap">
            <div class="d-flex align-center ga-2 mr-1">
              <v-avatar size="32" color="#E65100" variant="flat" rounded="lg">
                <v-icon size="18" color="white">mdi-bank-transfer-out</v-icon>
              </v-avatar>
              <div>
                <div class="text-caption font-weight-bold" style="line-height: 1.2; color: #E65100;">{{ $t('payment_orders') }}</div>
                <div class="text-caption text-medium-emphasis" style="font-size: 10px !important;">{{ $t('expand_view') }}</div>
              </div>
            </div>

            <v-chip size="small" variant="tonal" color="#E65100" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-counter</v-icon>
              {{ colFilteredItems.length }} / {{ mappedOrders.length }} {{ $t('records') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#E65100" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-file-document-multiple-outline</v-icon>
              {{ totalInvoicesCount }} {{ $t('supplier_invoices') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#E65100" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-cash</v-icon>
              {{ main.formatDisplayNumber(totalFilteredAmount) }} {{ main.currency }}
            </v-chip>
          </div>

          <!-- Right: Search, Density, Expand All, Columns Manager, Export, Bulk Actions & Exit -->
          <div class="d-flex align-center ga-2 flex-wrap">
            <v-text-field
              v-model="searchQuery"
              density="compact"
              variant="outlined"
              rounded="lg"
              hide-details
              clearable
              color="#E65100"
              prepend-inner-icon="mdi-magnify"
              :placeholder="$t('search_payment_orders_placeholder')"
              style="min-width: 170px; max-width: 240px;"
            />

            <v-btn
              v-if="hasAnyFilter"
              variant="text"
              color="warning"
              rounded="lg"
              size="small"
              prepend-icon="mdi-filter-off"
              @click="clearAllFilters"
            >
              {{ $t('clear_filters') }}
            </v-btn>

            <!-- Table Density Selector -->
            <div class="d-flex align-center border rounded-lg pa-0-5 bg-surface">
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
                :color="tableDensity === 'comfortable' ? '#E65100' : 'grey'"
                :title="$t('density_comfortable')"
                @click="setTableDensity('comfortable')"
              >
                <v-icon size="15">mdi-view-headline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'compact' ? 'flat' : 'text'"
                :color="tableDensity === 'compact' ? '#E65100' : 'grey'"
                :title="$t('density_compact')"
                @click="setTableDensity('compact')"
              >
                <v-icon size="15">mdi-view-agenda-outline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'dense' ? 'flat' : 'text'"
                :color="tableDensity === 'dense' ? '#E65100' : 'grey'"
                :title="$t('density_dense')"
                @click="setTableDensity('dense')"
              >
                <v-icon size="15">mdi-view-sequential-outline</v-icon>
              </v-btn>
            </div>

            <!-- Expand / Collapse All Details -->
            <v-btn
              size="small"
              variant="tonal"
              :color="isAllExpanded ? 'warning' : '#E65100'"
              rounded="lg"
              :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
              @click="toggleExpandAll"
            >
              <v-icon size="16">{{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}</v-icon>
            </v-btn>

            <!-- Column Visibility & Order Manager -->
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

            <!-- Export Menu -->
            <v-menu location="bottom end" :close-on-content-click="true">
              <template #activator="{ props: expProps }">
                <v-btn
                  v-bind="expProps"
                  variant="tonal"
                  color="#4CAF50"
                  size="small"
                  rounded="lg"
                  prepend-icon="mdi-file-export-outline"
                  class="font-weight-medium"
                >
                  {{ $t('export') }}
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
                <v-divider v-if="selectedIds.length" class="my-1" />
                <v-list-item v-if="selectedIds.length" prepend-icon="mdi-file-excel-outline" @click="exportSelectedToExcel">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selectedIds.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item v-if="selectedIds.length" prepend-icon="mdi-file-delimited-outline" @click="exportSelectedToCsv">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selectedIds.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>

            <!-- Bulk Print & Delete -->
            <v-btn
              v-if="selectedIds.length"
              variant="flat"
              color="#E65100"
              rounded="lg"
              size="small"
              class="text-white font-weight-bold"
              prepend-icon="mdi-printer"
              @click="viewOrders(selectedIds, true)"
            >
              {{ $t('print') }} ({{ selectedIds.length }})
            </v-btn>

            <v-btn
              v-if="selectedIds.length && canDelete"
              variant="tonal"
              color="error"
              rounded="lg"
              size="small"
              prepend-icon="mdi-delete"
              @click="confirmBulkDelete"
            >
              {{ $t('delete_selected') }} ({{ selectedIds.length }})
            </v-btn>

            <div v-if="selectedIds.length && canEdit" class="d-flex align-center ga-2 flex-wrap po-bulk-status-group">
              <v-select
                v-model="bulkStatus"
                :items="bulkStatusOptions"
                item-title="title"
                item-value="value"
                :label="$t('status')"
                :placeholder="$t('select_status')"
                variant="outlined"
                density="compact"
                rounded
                clearable
                color="#E65100"
                hide-details="auto"
                prepend-inner-icon="mdi-swap-horizontal-bold"
                style="min-width: 175px; max-width: 215px;"
              >
                <template #item="{ props: itemProps, item }">
                  <v-list-item v-bind="itemProps" density="compact">
                    <template #prepend>
                      <v-icon size="16" :color="item.raw.color">{{ item.raw.icon }}</v-icon>
                    </template>
                  </v-list-item>
                </template>
              </v-select>
              <v-btn
                color="#E65100"
                variant="flat"
                size="small"
                rounded="lg"
                class="text-white font-weight-bold"
                prepend-icon="mdi-check-decagram-outline"
                :disabled="!bulkStatus"
                :loading="statusUpdating"
                @click="openBulkStatusDialog"
              >
                {{ $t('change_status') }} ({{ selectedIds.length }})
              </v-btn>
            </div>

            <v-divider vertical class="mx-1 my-1" style="height: 22px;" />

            <!-- Exit Fullscreen Button -->
            <v-btn
              variant="flat"
              color="error"
              rounded="lg"
              size="small"
              prepend-icon="mdi-fullscreen-exit"
              class="font-weight-bold text-white shadow-sm"
              @click="exitExpandedView"
            >
              {{ $t('exit_expand_view') }}
              <v-chip size="x-small" color="white" variant="outlined" class="ml-1 font-weight-bold px-1" style="height: 18px; font-size: 10px;">ESC</v-chip>
            </v-btn>
          </div>
        </div>
      </div>

      <!-- Active Multi-Sorts Strip -->
      <div
        v-if="colSorts && colSorts.length > 0"
        class="lc-active-sorts-strip d-flex align-center flex-wrap ga-1 px-3 py-1 mb-2 rounded-lg"
        style="background: rgba(230, 81, 0, 0.06); border: 1px dashed rgba(230, 81, 0, 0.3);"
      >
        <span class="text-caption font-weight-bold d-flex align-center ga-1 mr-1" style="color: #E65100;">
          <v-icon size="14" color="#E65100">mdi-sort</v-icon>
          {{ $t('sorted_by') }}:
        </span>
        <v-chip
          v-for="(s, sIdx) in colSorts"
          :key="'sort_' + s.key"
          size="x-small"
          rounded="lg"
          color="#E65100"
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

      <!-- Rich Data Table -->
      <div class="lc-table-wrap" ref="tableWrap" @scroll.passive="onTableScroll">
        <table class="lc-table">
          <thead class="lc-thead">
            <tr>
              <th class="lc-th lc-th-pin" :style="thPinStyles['__checkbox']">
                <v-checkbox-btn v-model="selectAll" color="#E65100" density="compact" hide-details />
              </th>
              <th
                v-for="h in headers"
                :key="h.key"
                class="lc-th"
                :class="{
                  'lc-th-pin': isPinned(h.key) || h.fixed,
                  'lc-th-dragover': dragOverCol === h.key,
                  'lc-th-actions': h.key === 'actions',
                }"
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
                  class="lc-col-resizer"
                  :class="{ 'lc-col-resizer-active': activeResizeCol === h.key }"
                  :title="$t('resize_column')"
                  @mousedown.stop.prevent="startColResize(h.key, $event)"
                ></div>

                <div class="lc-th-inner">
                  <v-icon v-if="!h.fixed" size="12" class="drag-handle mr-1" color="grey-lighten-1">mdi-drag-vertical</v-icon>
                  <span
                    class="lc-th-title text-truncate"
                    :title="h.sortable !== false ? $t('multi_sort_hint') : h.title"
                    @click="h.sortable !== false && toggleSort(h.key, $event)"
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
                    >
                      <v-icon size="12" color="#E65100">mdi-arrow-{{ sortDir(h.key) === 'asc' ? 'up' : 'down' }}</v-icon>
                    </v-btn>

                    <!-- Priority Badge for Multi-Sort -->
                    <span v-if="sortIdx(h.key) && colSorts && colSorts.length > 1" class="sort-badge">
                      {{ sortIdx(h.key) }}
                    </span>

                    <!-- Excel-style Column Values Filter -->
                    <TableColumnFilter
                      v-model="colFilters[h.key]"
                      :options="filterOpts(h.key)"
                      :counts="filterCounts(h.key)"
                      :title="h.title"
                      color="#E65100"
                      @change="onColFilterChange"
                    />

                    <!-- Pin / Unpin Menu -->
                    <v-menu v-if="!h.fixed" location="bottom end" :close-on-content-click="true">
                      <template #activator="{ props: pinMenuProps }">
                        <v-btn
                          v-bind="pinMenuProps"
                          icon
                          variant="text"
                          size="14"
                          class="lc-th-pin-btn"
                          :title="$t('pin_column')"
                          @click.stop
                        >
                          <v-icon
                            size="11"
                            :color="pinSide(h.key) === 'left' ? '#E65100' : pinSide(h.key) === 'right' ? '#FF7043' : 'grey-lighten-1'"
                          >
                            {{ pinSide(h.key) === 'left' ? 'mdi-dock-left' : pinSide(h.key) === 'right' ? 'mdi-dock-right' : 'mdi-pin-outline' }}
                          </v-icon>
                        </v-btn>
                      </template>
                      <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                        <v-list-item density="compact" :active="pinSide(h.key) === 'left'" @click="setPin(h.key, 'left')">
                          <template #prepend><v-icon size="15" color="#E65100">mdi-dock-left</v-icon></template>
                          <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_left') }}</v-list-item-title>
                        </v-list-item>
                        <v-list-item density="compact" :active="pinSide(h.key) === 'right'" @click="setPin(h.key, 'right')">
                          <template #prepend><v-icon size="15" color="#FF7043">mdi-dock-right</v-icon></template>
                          <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_right') }}</v-list-item-title>
                        </v-list-item>
                        <v-divider v-if="pinSide(h.key)" class="my-1" />
                        <v-list-item v-if="pinSide(h.key)" density="compact" @click="setPin(h.key, 'none')">
                          <template #prepend><v-icon size="15" color="grey">mdi-pin-off-outline</v-icon></template>
                          <v-list-item-title class="text-caption text-error">{{ $t('unpin') }}</v-list-item-title>
                        </v-list-item>
                      </v-list>
                    </v-menu>
                  </template>
                </div>
              </th>
            </tr>
          </thead>

          <tbody>
            <!-- Loading Skeleton matching visible headers -->
            <template v-if="orderStore.loading">
              <tr v-for="r in 8" :key="'po-skel-' + r" class="lc-row app-skeleton-table-row">
                <td class="lc-td lc-col-pin text-center" :style="headerPinStyles['__checkbox']">
                  <div class="skel-bone mx-auto" style="width: 18px; height: 18px; border-radius: 4px;"></div>
                </td>
                <td
                  v-for="h in headers"
                  :key="'po-skel-' + h.key + '-' + r"
                  class="lc-td"
                  :class="{ 'lc-col-pin': isPinned(h.key) || h.fixed, 'lc-td-actions': h.key === 'actions' }"
                  :style="headerPinStyles[h.key]"
                >
                  <div v-if="h.key === 'expand'" class="skel-bone skel-circle mx-auto" style="width: 22px; height: 22px;"></div>
                  <div v-else-if="h.key === 'actions'" class="d-flex align-center justify-center ga-1">
                    <div v-for="a in 3" :key="a" class="skel-bone skel-circle" style="width: 20px; height: 20px;"></div>
                  </div>
                  <div v-else-if="['order_number', '_status_label', '_beneficiary_rib', '_payment_method_label'].includes(h.key)" class="skel-bone mx-auto" style="width: 85px; height: 20px; border-radius: 999px;"></div>
                  <div v-else class="skel-bone mx-auto" style="width: 75%; height: 13px;"></div>
                </td>
              </tr>
            </template>

            <!-- Empty State -->
            <tr v-else-if="colFilteredItems.length === 0">
              <td :colspan="headers.length + 1" class="text-center pa-8 text-medium-emphasis">
                <v-icon size="42" color="#E65100" class="mb-2">mdi-bank-transfer-out</v-icon>
                <div class="text-body-2">{{ $t('no_data_available') }}</div>
              </td>
            </tr>

            <!-- Virtualized Data Rows -->
            <template v-else>
              <tr v-if="virtualTopHeight > 0" class="virtual-spacer-row" :style="{ height: virtualTopHeight + 'px' }">
                <td :colspan="headers.length + 1" :style="{ height: virtualTopHeight + 'px', padding: 0, border: 'none' }"></td>
              </tr>

              <template v-for="item in visibleItems" :key="item.id">
                <tr class="lc-row" :class="{ 'lc-row-expanded': expanded[item.id] }">
                  <td class="lc-td lc-col-pin" :style="headerPinStyles['__checkbox']">
                    <v-checkbox-btn
                      :model-value="selectedSet.has(item.id)"
                      color="#E65100"
                      density="compact"
                      hide-details
                      @update:model-value="toggleSelect(item.id)"
                    />
                  </td>

                  <td
                    v-for="h in headers"
                    :key="h.key"
                    class="lc-td"
                    :class="{
                      'lc-col-pin': isPinned(h.key) || h.fixed,
                      'lc-td-actions': h.key === 'actions',
                      'text-left': h.align === 'left',
                      'text-right': h.align === 'right',
                    }"
                    :style="headerPinStyles[h.key]"
                  >
                    <template v-if="h.key === 'expand'">
                      <v-btn icon variant="text" size="24" @click="toggleExpand(item.id)">
                        <v-icon size="16">{{ expanded[item.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                      </v-btn>
                    </template>

                    <template v-else-if="h.key === 'order_number'">
                      <v-chip
                        size="small"
                        color="#E65100"
                        variant="tonal"
                        class="font-weight-bold fnm-currency-num"
                        style="cursor: pointer;"
                        @click="viewOrders([item.id], false)"
                      >
                        {{ item.order_number || ('#' + item.id) }}
                      </v-chip>
                    </template>

                    <template v-else-if="h.key === 'date'">
                      <span class="fnm-currency-num">{{ item.date ? main.formateDate(item.date) : '-' }}</span>
                    </template>

                    <template v-else-if="h.key === 'execution_date'">
                      <span class="fnm-currency-num">{{ item.execution_date ? main.formateDate(item.execution_date) : '-' }}</span>
                    </template>

                    <template v-else-if="h.key === '_beneficiary'">
                      <div class="text-truncate font-weight-medium" :title="item._beneficiary">
                        {{ item._beneficiary }}
                      </div>
                      <div v-if="item.beneficiary_bank_name" class="text-caption text-medium-emphasis text-truncate">
                        {{ item.beneficiary_bank_name }}
                      </div>
                    </template>

                    <template v-else-if="h.key === '_beneficiary_rib'">
                      <v-chip
                        v-if="item.beneficiary_rib"
                        size="x-small"
                        color="success"
                        variant="tonal"
                        class="fnm-currency-num font-weight-bold"
                        style="cursor: pointer;"
                        :title="$t('copy_reference')"
                        @click="copyRib(item.beneficiary_rib)"
                      >
                        {{ formatRibShort(item.beneficiary_rib) }}
                      </v-chip>
                      <v-chip v-else size="x-small" color="warning" variant="tonal" class="font-weight-bold">
                        {{ $t('supplier_rib_missing') }}
                      </v-chip>
                    </template>

                    <template v-else-if="h.key === '_payment_method_label'">
                      <v-chip size="x-small" color="#E65100" variant="outlined" class="font-weight-medium">
                        {{ item._payment_method_label }}
                      </v-chip>
                    </template>

                    <template v-else-if="h.key === '_invoices_count'">
                      <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold fnm-currency-num">
                        {{ item._invoices_count }}
                      </v-chip>
                    </template>

                    <template v-else-if="h.key === '_invoice_refs'">
                      <div class="d-flex flex-wrap ga-1 justify-center">
                        <v-chip
                          v-for="(inv, iIdx) in item._invoices"
                          :key="inv.id || inv.supplier_invoice_id || iIdx"
                          size="x-small"
                          color="#E65100"
                          variant="tonal"
                          class="fnm-currency-num"
                        >
                          {{ inv.invoice_reference }}
                        </v-chip>
                        <span v-if="!item._invoices.length" class="text-grey">-</span>
                      </div>
                    </template>

                    <template v-else-if="h.key === 'total_amount'">
                      <span class="fnm-currency-num font-weight-bold" style="color: #E65100;">
                        {{ main.formatDisplayNumber(item.total_amount || 0) }} {{ item.currency || main.currency || 'MAD' }}
                      </span>
                    </template>

                    <template v-else-if="h.key === '_status_label'">
                      <v-chip
                        size="x-small"
                        :color="statusColor(item._status)"
                        variant="tonal"
                        class="font-weight-bold text-uppercase"
                      >
                        {{ item._status_label }}
                      </v-chip>
                    </template>

                    <template v-else-if="h.key === 'print_counter'">
                      <v-chip size="x-small" :color="item.print_counter > 0 ? 'success' : 'grey'" variant="tonal" class="fnm-currency-num">
                        <v-icon start size="12">mdi-printer</v-icon>
                        {{ item.print_counter || 0 }}
                      </v-chip>
                    </template>

                    <template v-else-if="h.key === 'actions'">
                      <div class="lc-actions-wrapper">
                        <v-btn
                          icon
                          size="x-small"
                          variant="tonal"
                          color="#E65100"
                          :title="$t('view_and_print')"
                          @click="viewOrders([item.id], false)"
                        >
                          <v-icon size="15">mdi-printer-eye</v-icon>
                        </v-btn>
                        <v-btn
                          v-if="canEdit && ['draft', 'issued', 'sent_to_bank'].includes(item._status)"
                          icon
                          size="x-small"
                          variant="tonal"
                          color="success"
                          :title="$t('mark_as_executed')"
                          @click="openExecuteDialog(item)"
                        >
                          <v-icon size="15">mdi-check-decagram-outline</v-icon>
                        </v-btn>
                        <FileContextMenu
                          :sections="getMenuSections(item)"
                          btn-color="#E65100"
                        />
                      </div>
                    </template>

                    <template v-else>{{ item[h.key] != null ? item[h.key] : '-' }}</template>
                  </td>
                </tr>

                <!-- Expanded Detail Row -->
                <tr v-if="expanded[item.id]">
                  <td :colspan="headers.length + 1" class="pa-0">
                    <div class="lc-expand-content">
                      <!-- Order Details (Motif, Amount in Words, Charge Bearer, City, Notes) -->
                      <div class="lc-detail-group mb-3">
                        <div class="lc-detail-group-header d-flex align-center justify-space-between flex-wrap ga-2">
                          <div class="d-flex align-center">
                            <v-icon size="16" color="#E65100" class="mr-1">mdi-information-outline</v-icon>
                            <b>{{ $t('order_details') }}</b>
                          </div>
                          <div class="d-flex align-center ga-2 text-caption">
                            <v-chip v-if="item.city" size="x-small" color="#E65100" variant="tonal">
                              <v-icon start size="11">mdi-map-marker-outline</v-icon>
                              {{ item.city }}
                            </v-chip>
                            <v-chip size="x-small" color="#E65100" variant="outlined" class="font-weight-bold fnm-currency-num">
                              {{ $t('charge_bearer') }}: {{ item.charge_bearer || 'SHA' }}
                            </v-chip>
                          </div>
                        </div>
                        <div class="pa-3 text-caption d-flex flex-column ga-1">
                          <div><strong>{{ $t('motif') }}:</strong> {{ item.motif || '-' }}</div>
                          <div><strong>{{ $t('amount_in_words') }}:</strong> {{ item.amount_in_words || '-' }}</div>
                          <div v-if="item.notes"><strong>{{ $t('notes') }}:</strong> {{ item.notes }}</div>
                        </div>
                      </div>

                      <!-- Payer & Beneficiary Bank Details -->
                      <v-row dense class="mb-3">
                        <v-col cols="12" md="6">
                          <div class="lc-detail-group h-100">
                            <div class="lc-detail-group-header d-flex align-center justify-space-between">
                              <div class="d-flex align-center">
                                <v-icon size="16" color="#E65100" class="mr-1">mdi-domain</v-icon>
                                <b>{{ $t('payer_donneur_ordre') }}</b>
                              </div>
                              <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold">
                                {{ $t('debit_account') }}
                              </v-chip>
                            </div>
                            <div class="pa-3 text-caption d-flex flex-column ga-1">
                              <div class="font-weight-bold">{{ item.payer_company_name || '-' }}</div>
                              <div class="d-flex flex-wrap ga-3">
                                <span><strong>{{ $t('bank_name') }}:</strong> {{ item.payer_bank_name || '-' }}</span>
                                <span><strong>{{ $t('bank_agency') }}:</strong> {{ item.payer_bank_agency || '-' }}</span>
                              </div>
                              <div class="d-flex align-center ga-1">
                                <strong>{{ $t('rib') }}:</strong>
                                <span class="fnm-currency-num">{{ item.payer_rib || '-' }}</span>
                                <v-btn
                                  v-if="item.payer_rib"
                                  icon
                                  size="18"
                                  variant="text"
                                  color="#E65100"
                                  :title="$t('copy_reference')"
                                  @click="copyRib(item.payer_rib)"
                                >
                                  <v-icon size="12">mdi-content-copy</v-icon>
                                </v-btn>
                              </div>
                              <div class="d-flex flex-wrap ga-3">
                                <span><strong>{{ $t('iban') }}:</strong> <span class="fnm-currency-num">{{ item.payer_iban || '-' }}</span></span>
                                <span><strong>{{ $t('swift_code') }}:</strong> <span class="fnm-currency-num">{{ item.payer_swift || '-' }}</span></span>
                              </div>
                            </div>
                          </div>
                        </v-col>

                        <v-col cols="12" md="6">
                          <div class="lc-detail-group h-100">
                            <div class="lc-detail-group-header d-flex align-center justify-space-between">
                              <div class="d-flex align-center">
                                <v-icon size="16" color="#E65100" class="mr-1">mdi-truck-delivery-outline</v-icon>
                                <b>{{ $t('beneficiary_supplier') }}</b>
                              </div>
                              <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold">
                                {{ $t('credit_account') }}
                              </v-chip>
                            </div>
                            <div class="pa-3 text-caption d-flex flex-column ga-1">
                              <div class="font-weight-bold">
                                {{ item._beneficiary }}
                                <span v-if="item.beneficiary_ice" class="text-medium-emphasis font-weight-regular ml-2">
                                  ({{ $t('ice') }}: {{ item.beneficiary_ice }})
                                </span>
                              </div>
                              <div v-if="item.beneficiary_address" class="text-medium-emphasis">
                                <strong>{{ $t('address') }}:</strong> {{ item.beneficiary_address }}
                              </div>
                              <div class="d-flex flex-wrap ga-3">
                                <span><strong>{{ $t('bank_name') }}:</strong> {{ item.beneficiary_bank_name || item.supplier?.bank_name || '-' }}</span>
                                <span><strong>{{ $t('bank_agency') }}:</strong> {{ item.beneficiary_bank_agency || item.supplier?.bank_agency || '-' }}</span>
                              </div>
                              <div class="d-flex align-center ga-1">
                                <strong>{{ $t('rib') }}:</strong>
                                <span class="fnm-currency-num">{{ item.beneficiary_rib || '-' }}</span>
                                <v-btn
                                  v-if="item.beneficiary_rib"
                                  icon
                                  size="18"
                                  variant="text"
                                  color="#E65100"
                                  :title="$t('copy_reference')"
                                  @click="copyRib(item.beneficiary_rib)"
                                >
                                  <v-icon size="12">mdi-content-copy</v-icon>
                                </v-btn>
                              </div>
                              <div class="d-flex flex-wrap ga-3">
                                <span><strong>{{ $t('iban') }}:</strong> <span class="fnm-currency-num">{{ item.beneficiary_iban || item.supplier?.iban || '-' }}</span></span>
                                <span><strong>{{ $t('swift_code') }}:</strong> <span class="fnm-currency-num">{{ item.beneficiary_swift || item.supplier?.swift_code || '-' }}</span></span>
                              </div>
                            </div>
                          </div>
                        </v-col>
                      </v-row>

                      <!-- Linked Invoices Sub-table -->
                      <div v-if="item._invoices.length" class="lc-detail-group">
                        <div class="lc-detail-group-header d-flex align-center">
                          <v-icon size="16" color="#E65100" class="mr-1">mdi-file-document-multiple-outline</v-icon>
                          <b>{{ $t('linked_supplier_invoices') }} ({{ item._invoices.length }})</b>
                        </div>
                        <table class="lc-detail-table">
                          <thead>
                            <tr>
                              <th class="text-left">{{ $t('invoice_n°') }}</th>
                              <th>{{ $t('invoice_date') }}</th>
                              <th>{{ $t('due_date') }}</th>
                              <th class="text-right">{{ $t('total_ttc') }}</th>
                              <th class="text-right">{{ $t('allocated_amount') }}</th>
                            </tr>
                          </thead>
                          <tbody>
                            <tr v-for="(inv, invIdx) in item._invoices" :key="inv.id || inv.supplier_invoice_id || invIdx">
                              <td class="text-left font-weight-bold fnm-currency-num">{{ inv.invoice_reference }}</td>
                              <td class="fnm-currency-num">{{ inv.invoice_date ? main.formateDate(inv.invoice_date) : '-' }}</td>
                              <td class="fnm-currency-num">{{ inv.invoice_due_date ? main.formateDate(inv.invoice_due_date) : '-' }}</td>
                              <td class="text-right fnm-currency-num">
                                {{ main.formatDisplayNumber(inv.invoice_total_ttc || 0) }} {{ item.currency || main.currency || 'MAD' }}
                              </td>
                              <td class="text-right font-weight-bold fnm-currency-num" style="color: #E65100;">
                                {{ main.formatDisplayNumber(inv.allocated_amount || 0) }} {{ item.currency || main.currency || 'MAD' }}
                              </td>
                            </tr>
                          </tbody>
                          <tfoot>
                            <tr class="lc-detail-foot">
                              <td colspan="3" class="text-right font-weight-bold">{{ $t('total') }}:</td>
                              <td class="text-right font-weight-bold fnm-currency-num">
                                {{ main.formatDisplayNumber(item._invoices.reduce((s, x) => s + Number(x.invoice_total_ttc || 0), 0)) }} {{ item.currency || main.currency || 'MAD' }}
                              </td>
                              <td class="text-right font-weight-bold fnm-currency-num" style="color: #E65100;">
                                {{ main.formatDisplayNumber(item._invoices.reduce((s, x) => s + Number(x.allocated_amount || 0), 0)) }} {{ item.currency || main.currency || 'MAD' }}
                              </td>
                            </tr>
                          </tfoot>
                        </table>
                      </div>
                    </div>
                  </td>
                </tr>
              </template>

              <tr v-if="virtualBottomHeight > 0" class="virtual-spacer-row" :style="{ height: virtualBottomHeight + 'px' }">
                <td :colspan="headers.length + 1" :style="{ height: virtualBottomHeight + 'px', padding: 0, border: 'none' }"></td>
              </tr>
            </template>
          </tbody>

          <!-- Sticky Totals Footer -->
          <tfoot class="lc-tfoot">
            <tr>
              <td class="lc-td lc-tfoot-cell lc-col-pin" :style="tfootPinStyle('__checkbox')"></td>
              <td
                v-for="h in headers"
                :key="'foot-' + h.key"
                class="lc-td lc-tfoot-cell font-weight-bold"
                :class="{
                  'lc-col-pin': isPinned(h.key) || h.fixed,
                  'text-right': h.align === 'right',
                }"
                :style="tfootPinStyle(h.key)"
              >
                <template v-if="h.key === '_invoices_count'">
                  <span class="fnm-currency-num">Σ {{ totalInvoicesCount }}</span>
                </template>
                <template v-else-if="h.key === 'total_amount'">
                  <span class="fnm-currency-num">Σ {{ main.formatDisplayNumber(totalFilteredAmount) }} {{ main.currency }}</span>
                </template>
              </td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

    <!-- Payment Order Create / Edit Dialog -->
    <PaymentOrderDialog
      v-model="dialogOpen"
      :edit-order="orderToEdit"
      @saved="onOrderSaved"
    />

    <!-- Mark as Executed Dialog with optional Record Supplier Settlement checkbox -->
    <v-dialog v-model="executeDialogOpen" max-width="480">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 pb-2 d-flex align-center ga-2">
          <v-icon color="success">mdi-check-decagram</v-icon>
          <span class="font-weight-bold">{{ $t('confirm_execute_payment_order') }}</span>
        </v-card-title>
        <v-card-text class="pa-4 pt-2">
          <div class="text-body-2 mb-3">
            {{ $t('confirm_execute_payment_order_msg', { order: executeTarget?.order_number || '' }) }}
          </div>
          <v-checkbox
            v-model="recordSettlementOnExecute"
            :label="$t('also_record_supplier_settlement')"
            color="#E65100"
            density="compact"
            hide-details="auto"
          />
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn variant="text" rounded @click="executeDialogOpen = false">{{ $t('cancel') }}</v-btn>
          <v-btn
            color="success"
            variant="flat"
            rounded
            class="text-white font-weight-bold"
            :loading="statusUpdating"
            @click="confirmExecute"
          >
            {{ $t('confirm') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Bulk Status Change Confirmation Dialog -->
    <v-dialog v-model="bulkStatusDialogOpen" max-width="500">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 pb-2 d-flex align-center ga-2">
          <v-icon :color="statusColor(bulkStatus)">{{ statusIcon(bulkStatus) }}</v-icon>
          <span class="font-weight-bold">{{ $t('confirm_bulk_status_change') }}</span>
        </v-card-title>
        <v-card-text class="pa-4 pt-2">
          <div class="text-body-2 mb-3">
            {{ $t('confirm_bulk_status_change_msg', { count: selectedIds.length, status: bulkStatus ? $t(bulkStatus) : '' }) }}
          </div>
          <div class="d-flex align-center flex-wrap ga-2 mb-3">
            <v-chip size="small" color="#E65100" variant="tonal" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-counter</v-icon>
              {{ selectedIds.length }} {{ $t('payment_orders') }}
            </v-chip>
            <v-chip v-if="bulkStatus" size="small" :color="statusColor(bulkStatus)" variant="flat" class="font-weight-bold text-uppercase">
              <v-icon start size="14">{{ statusIcon(bulkStatus) }}</v-icon>
              {{ $t(bulkStatus) }}
            </v-chip>
            <v-chip size="small" color="#E65100" variant="outlined" class="font-weight-bold fnm-currency-num">
              {{ main.formatDisplayNumber(selectedOrdersTotalAmount) }} {{ main.currency }}
            </v-chip>
          </div>
          <v-checkbox
            v-if="bulkStatus === 'executed'"
            v-model="bulkRecordSettlement"
            :label="$t('also_record_supplier_settlement')"
            color="#E65100"
            density="compact"
            hide-details="auto"
          />
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn variant="text" rounded @click="bulkStatusDialogOpen = false">{{ $t('cancel') }}</v-btn>
          <v-btn
            color="#E65100"
            variant="flat"
            rounded
            class="text-white font-weight-bold"
            :loading="statusUpdating"
            @click="confirmBulkStatusChange"
          >
            {{ $t('confirm') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl">
        <v-card-title class="pa-5 pb-2 d-flex align-center">
          <v-icon color="error" class="mr-2">mdi-alert-circle-outline</v-icon>
          {{ $t('confirm_delete') }}
        </v-card-title>
        <v-card-text class="pa-5 pt-2">
          {{ deleteBulk ? $t('confirm_bulk_delete_message', { count: selectedIds.length }) : $t('confirm_delete_payment_order') }}
        </v-card-text>
        <v-card-actions class="pa-5 pt-0">
          <v-spacer />
          <v-btn variant="text" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded :loading="deleting" @click="execDelete">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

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
      @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#E65100" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <div v-if="summarySnackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ summarySnackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import mitt from '@/plugins/mitt.js';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplierPaymentOrder } from '@/stores/SupplierPaymentOrder';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import tableConfigMixin from '@/utils/tableConfigMixin.js';
import virtualTableMixin from '@/utils/virtualTableMixin.js';
import { getDatePresetRange, detectMatchingPreset, getDatePresetOptions } from '@/utils/datePresets.js';
import {
  normalizeYmd,
  extractWsPayload,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';
import PaymentOrderDialog from './PaymentOrderDialog.vue';

export default {
  name: 'PaymentOrderListTab',
  components: {
    SegmentedPillToggle,
    TableColumnFilter,
    TableColumnManager,
    PaymentOrderDialog,
  },
  mixins: [tableConfigMixin, virtualTableMixin],
  data() {
    const n = new Date();
    const sm = new Date(n.getFullYear(), n.getMonth(), 1);
    const maxToday = new Date(n.getFullYear(), n.getMonth(), n.getDate(), 23, 59, 59, 999);
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      dateRange: [sm, n],
      maxRangeDate: maxToday,
      datePreset: 'this_month',
      statusFilter: 'all',
      searchQuery: '',
      selectedIds: [],
      colFilters: {},
      colSorts: [],
      pinState: {},
      expanded: {},
      columnOrder: null,
      dragCol: null,
      dragOverCol: null,
      colWidths: {},
      chartMode: 'daily',
      dialogOpen: false,
      orderToEdit: null,
      executeDialogOpen: false,
      executeTarget: null,
      recordSettlementOnExecute: true,
      bulkStatus: null,
      bulkStatusDialogOpen: false,
      bulkRecordSettlement: true,
      statusUpdating: false,
      deleteDialog: false,
      deleteBulk: false,
      deleteTargetId: null,
      deleting: false,
      summarySnackbar: { show: false, isError: false, title: '', detail: '' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    orderStore() { return useSupplierPaymentOrder(); },
    today() { return new Date().toISOString().slice(0, 10); },
    tableModuleKey() { return 'supplier_payment_orders'; },
    moduleColor() { return '#E65100'; },
    datePickerColor() { return 'orange'; },
    statusKeys() {
      return ['draft', 'issued', 'sent_to_bank', 'executed', 'cancelled'];
    },
    bulkStatusOptions() {
      return this.statusKeys.map(value => ({
        value,
        title: this.$t(value),
        color: this.statusColor(value),
        icon: this.statusIcon(value),
      }));
    },
    selectedOrdersTotalAmount() {
      return this.getSelectedItems().reduce((sum, item) => sum + Number(item.total_amount || 0), 0);
    },
    selected: {
      get() { return this.selectedIds; },
      set(val) { this.selectedIds = Array.isArray(val) ? val : []; },
    },
    canCreate() {
      return this.auth.hasPermission('supplier_invoices.create') || this.auth.hasPermission('supplier_invoices.settlement');
    },
    canEdit() {
      return this.auth.hasPermission('supplier_invoices.edit') || this.auth.hasPermission('supplier_invoices.create') || this.auth.hasPermission('supplier_invoices.settlement');
    },
    canDelete() {
      return this.auth.hasPermission('supplier_invoices.delete');
    },
    datePresetOptions() { return getDatePresetOptions(this.$t); },
    dateRangeVC: {
      get() { return { start: this.dateRange[0], end: this.dateRange[1] || this.dateRange[0] }; },
      set(v) {
        if (v && v.start && v.end) {
          this.dateRange = [this.clampDateToToday(v.start), this.clampDateToToday(v.end)];
        }
      },
    },
    defaultColWidths() {
      return {
        __checkbox: 50,
        expand: 40,
        order_number: 155,
        date: 120,
        execution_date: 130,
        _beneficiary: 210,
        _beneficiary_rib: 170,
        _payment_method_label: 155,
        _invoices_count: 130,
        _invoice_refs: 205,
        total_amount: 155,
        _status_label: 135,
        print_counter: 120,
        actions: this.getActionsColWidth(),
      };
    },
    allHeaders() {
      return [
        { title: '', key: 'expand', sortable: false, width: 40, fixed: true },
        { title: this.$t('order_number'), key: 'order_number', align: 'left' },
        { title: this.$t('issue_date'), key: 'date', align: 'center' },
        { title: this.$t('execution_date'), key: 'execution_date', align: 'center' },
        { title: this.$t('beneficiary_supplier'), key: '_beneficiary', align: 'left' },
        { title: this.$t('rib'), key: '_beneficiary_rib', align: 'center' },
        { title: this.$t('payment_method'), key: '_payment_method_label', align: 'center' },
        { title: this.$t('supplier_invoices'), key: '_invoices_count', align: 'center' },
        { title: this.$t('linked_supplier_invoices'), key: '_invoice_refs', align: 'center' },
        { title: this.$t('total_amount'), key: 'total_amount', align: 'right' },
        { title: this.$t('status'), key: '_status_label', align: 'center' },
        { title: this.$t('print_counter'), key: 'print_counter', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, fixed: true, width: 144 },
      ];
    },
    headers() {
      const hiddenSet = new Set(this.hiddenColumns || []);
      const expandCol = this.allHeaders.find(h => h.key === 'expand');
      const actionsCol = this.allHeaders.find(h => h.key === 'actions');
      const baseToggleable = this.allHeaders.filter(h => !h.fixed && !hiddenSet.has(h.key));
      let orderedCols = baseToggleable;
      if (this.columnOrder && this.columnOrder.length) {
        const map = Object.fromEntries(this.allHeaders.map(h => [h.key, h]));
        const ordered = this.columnOrder
          .filter(k => map[k] && !map[k].fixed && !hiddenSet.has(k))
          .map(k => map[k]);
        const unhandled = baseToggleable.filter(h => !this.columnOrder.includes(h.key));
        orderedCols = [...ordered, ...unhandled];
      }
      const res = [];
      if (expandCol) res.push(expandCol);
      res.push(...orderedCols.filter(h => this.pinState[h.key] === 'left'));
      res.push(...orderedCols.filter(h => !this.pinState[h.key]));
      res.push(...orderedCols.filter(h => this.pinState[h.key] === 'right'));
      if (actionsCol) res.push(actionsCol);
      return res;
    },
    statusCounts() {
      return this.orderStore.statusCounts;
    },
    statusFilterItems() {
      const c = this.statusCounts;
      return [
        { value: 'all', label: this.$t('all'), badge: c.all },
        { value: 'draft', label: this.$t('draft'), badge: c.draft },
        { value: 'issued', label: this.$t('issued'), badge: c.issued },
        { value: 'sent_to_bank', label: this.$t('sent_to_bank'), badge: c.sent_to_bank },
        { value: 'executed', label: this.$t('executed'), badge: c.executed },
        { value: 'cancelled', label: this.$t('cancelled'), badge: c.cancelled },
      ];
    },
    mappedOrders() {
      return (this.orderStore.orders || []).map(ord => {
        const invoicesList = this.getOrderInvoices(ord);
        const status = ord.status || 'issued';
        return {
          ...ord,
          total_amount: Number(ord.total_amount || 0),
          print_counter: Number(ord.print_counter || 0),
          _beneficiary: ord.beneficiary_name || ord.supplier?.name || '-',
          _beneficiary_rib: ord.beneficiary_rib || '',
          _payment_method_label: this.paymentMethodLabel(ord.payment_method),
          _invoices: invoicesList,
          _invoices_count: invoicesList.length,
          _invoice_refs: invoicesList.map(i => i.invoice_reference).filter(Boolean).join(', ') || '-',
          _status: status,
          _status_label: this.$t(status),
        };
      });
    },
    statusFilteredOrders() {
      let list = this.mappedOrders;
      if (this.statusFilter && this.statusFilter !== 'all') {
        list = list.filter(o => o._status === this.statusFilter);
      }
      return list;
    },
    colFilteredItems() {
      let items = this.statusFilteredOrders;
      if (this.searchQuery && this.searchQuery.trim()) {
        const q = this.searchQuery.trim().toLowerCase();
        items = items.filter(o => {
          return (o.order_number || '').toLowerCase().includes(q)
            || (o._beneficiary || '').toLowerCase().includes(q)
            || (o.beneficiary_bank_name || '').toLowerCase().includes(q)
            || (o.beneficiary_rib || '').toLowerCase().includes(q)
            || (o.motif || '').toLowerCase().includes(q)
            || (o._payment_method_label || '').toLowerCase().includes(q)
            || (o._invoice_refs || '').toLowerCase().includes(q)
            || (o._status_label || '').toLowerCase().includes(q)
            || String(o.total_amount || '').includes(q);
        });
      }
      Object.entries(this.colFilters || {}).forEach(([k, vals]) => {
        if (!vals || !vals.length) return;
        items = items.filter(it => vals.includes(this.cellText(k, it)));
      });
      return this.sortItems(items);
    },
    activeColFiltersCount() {
      return Object.values(this.colFilters || {}).filter(f => f && f.length).length;
    },
    hasAnyFilter() {
      return this.activeColFiltersCount > 0
        || Boolean(this.searchQuery && this.searchQuery.trim())
        || Boolean(this.statusFilter && this.statusFilter !== 'all');
    },
    filteredStatusCounts() {
      const counts = { all: 0, draft: 0, issued: 0, sent_to_bank: 0, executed: 0, cancelled: 0 };
      this.colFilteredItems.forEach(o => {
        counts.all++;
        if (counts[o._status] !== undefined) counts[o._status]++;
      });
      return counts;
    },
    totalFilteredAmount() {
      return this.colFilteredItems.reduce((s, o) => s + Number(o.total_amount || 0), 0);
    },
    totalInvoicesCount() {
      return this.colFilteredItems.reduce((s, o) => s + Number(o._invoices_count || 0), 0);
    },
    beneficiaryStats() {
      const map = {};
      this.colFilteredItems.forEach(ord => {
        const name = ord._beneficiary || '-';
        if (!map[name]) map[name] = { name, amount: 0, invoicesCount: 0, count: 0 };
        map[name].amount += Number(ord.total_amount || 0);
        map[name].invoicesCount += Number(ord._invoices_count || 0);
        map[name].count++;
      });
      return Object.values(map).sort((a, b) => b.amount - a.amount);
    },
    chartSeries() {
      const items = this.colFilteredItems;
      const buckets = {};
      items.forEach(ord => {
        const rawDate = ord.date ? String(ord.date).slice(0, 10) : '';
        if (!rawDate) return;
        const d = new Date(`${rawDate}T00:00:00`);
        if (isNaN(d.getTime())) return;
        let key;
        if (this.chartMode === 'daily') key = rawDate;
        else if (this.chartMode === 'monthly') key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
        else key = String(d.getFullYear());
        if (!buckets[key]) buckets[key] = { count: 0, amount: 0 };
        buckets[key].count++;
        buckets[key].amount += Number(ord.total_amount || 0);
      });
      const sorted = Object.keys(buckets).sort();
      return [
        {
          name: this.$t('total_orders'),
          type: 'area',
          data: sorted.map(k => ({ x: k, y: buckets[k].count })),
        },
        {
          name: `${this.$t('total_amount')} (${this.main.currency})`,
          type: 'line',
          data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].amount * 100) / 100 })),
        },
      ];
    },
    chartOptions() {
      const isDark = Boolean(this.main.is_dark);
      return {
        chart: {
          type: 'line',
          height: 260,
          toolbar: { show: false },
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          animations: { enabled: true, easing: 'easeinout', speed: 600 },
        },
        stroke: { width: [2, 3], curve: 'smooth', dashArray: [0, 0] },
        fill: {
          type: ['gradient', 'solid'],
          gradient: { shadeIntensity: 1, opacityFrom: 0.4, opacityTo: 0.05, stops: [0, 90, 100] },
        },
        colors: ['#E65100', '#2E7D32'],
        xaxis: {
          type: 'category',
          labels: {
            style: { fontSize: '10px', fontWeight: 600 },
            rotate: -45,
            rotateAlways: this.chartMode === 'daily',
          },
          tooltip: { enabled: false },
        },
        yaxis: [
          {
            min: 0,
            forceNiceScale: true,
            title: {
              text: this.$t('total_orders'),
              style: { fontSize: '11px', fontWeight: 700, color: '#E65100' },
            },
            labels: {
              style: { fontSize: '10px' },
              formatter: v => String(Math.round(v)),
            },
          },
          {
            opposite: true,
            title: {
              text: `${this.$t('total_amount')} (${this.main.currency})`,
              style: { fontSize: '11px', fontWeight: 700, color: '#2E7D32' },
            },
            labels: {
              style: { fontSize: '10px' },
              formatter: v => this.main.formatDisplayNumber(v),
            },
          },
        ],
        tooltip: {
          shared: true,
          intersect: false,
          y: {
            formatter: (v, { seriesIndex }) => {
              if (seriesIndex === 0) return `${Math.round(v)}`;
              return `${this.main.formatDisplayNumber(v)} ${this.main.currency}`;
            },
          },
        },
        grid: {
          borderColor: isDark ? 'rgba(255,255,255,.08)' : 'rgba(0,0,0,.06)',
          strokeDashArray: 4,
        },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },
    selectedSet() {
      return new Set(this.selectedIds);
    },
    selectAll: {
      get() {
        return this.colFilteredItems.length > 0 && this.colFilteredItems.every(o => this.selectedSet.has(o.id));
      },
      set(val) {
        if (val) {
          this.selectedIds = Array.from(new Set([...this.selectedIds, ...this.colFilteredItems.map(o => o.id)]));
        } else {
          const visible = new Set(this.colFilteredItems.map(o => o.id));
          this.selectedIds = this.selectedIds.filter(id => !visible.has(id));
        }
      },
    },
  },
  watch: {
    searchQuery() {
      this.resetTableScroll?.();
    },
    selectedIds(val) {
      if (!val || !val.length) {
        this.bulkStatus = null;
      }
    },
  },
  mounted() {
    this._isActive = true;
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    if (this.loadTableConfig) this.loadTableConfig();
    this.fetchOrders();
    mitt.on('model-changed', this.onMC);
  },
  activated() {
    this._isActive = true;
    this.refreshMaxRangeDate();
    if (!this._hasLoaded || !this.orderStore.hasFetched || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchOrders();
    }
    this.$nextTick(() => {
      if (this.$refs.tableWrap) {
        this.tableContainerHeight = this.$refs.tableWrap.clientHeight || 600;
      }
    });
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    getActionsColWidth() {
      return 144;
    },
    getDefaultColWidth(key) {
      if (key === 'actions') return this.getActionsColWidth();
      return this.defaultColWidths[key] || 135;
    },
    getSelectedItems() {
      const list = this.mappedOrders || [];
      const sel = new Set(this.selectedIds || []);
      return list.filter(item => sel.has(item.id));
    },
    tfootPinStyle(key) {
      const base = (this.headerPinStyles && this.headerPinStyles[key]) ? { ...this.headerPinStyles[key] } : {};
      const isStickyCol = key === '__checkbox' || this.isPinned(key) || key === 'expand' || key === 'actions';
      return {
        ...base,
        position: 'sticky',
        bottom: '0px',
        zIndex: isStickyCol ? 6 : 4,
        background: 'var(--table-pin-th-bg, #f8fafc)',
      };
    },
    fmtDate(d) {
      return normalizeYmd(d);
    },
    async fetchOrders(force = false) {
      try {
        const ds = this.dateRange[0];
        const de = this.dateRange[1] || this.dateRange[0];
        await this.orderStore.fetchOrders(
          {
            date_start: this.fmtDate(ds),
            date_end: this.fmtDate(de),
          },
          { force: Boolean(force) }
        );
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { /* logged in store */ }
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(d);

      if (model === 'SupplierPaymentOrder') {
        if (isBulk) {
          await this.fetchOrders(true);
          return;
        }
        const res = this.orderStore.handleWsUpdate(d);
        this._lastWsSeq = getWsReconnectSeq();

        if (!isLocal && this._isActive && (res?.changed || res?.needsSingleFetchId)) {
          const label = recordData?.order_number || `#${recordId}`;
          const statusSuffix = action !== 'deleted' && recordData?.status
            ? ` → ${this.$t(recordData.status)}`
            : '';
          const title = action === 'deleted'
            ? this.$t('payment_order_deleted_success')
            : this.$t('payment_order_status_updated');
          this.triggerSummarySnackbar(false, title, `${label}${statusSuffix}`);
        }
        return;
      }

      if (model === 'SupplierPayment') {
        if (isBulk) {
          await this.fetchOrders(true);
          return;
        }
        if (recordData?.supplier_payment_order?.id) {
          this.orderStore.handleWsUpdate({
            action: 'updated',
            record_id: Number(recordData.supplier_payment_order.id),
            record_data: recordData.supplier_payment_order,
          });
          this._lastWsSeq = getWsReconnectSeq();
          return;
        }

        const directOrderId = Number(recordData?.supplier_payment_order_id || 0);
        const affectedInvoiceIds = new Set();
        if (recordData?.supplier_invoice_id) affectedInvoiceIds.add(Number(recordData.supplier_invoice_id));
        if (Array.isArray(recordData?.invoice_ids)) {
          recordData.invoice_ids.forEach(id => affectedInvoiceIds.add(Number(id)));
        }

        const matchedOrderIds = [];
        for (const ord of (this.orderStore.orders || [])) {
          if (!ord || !ord.id) continue;
          if (directOrderId && Number(ord.id) === directOrderId) {
            matchedOrderIds.push(Number(ord.id));
            continue;
          }
          if (affectedInvoiceIds.size > 0) {
            const links = (ord.invoice_items && ord.invoice_items.length)
              ? ord.invoice_items
              : (ord.invoices || []);
            const hasLink = links.some(li => {
              const sid = Number(li?.supplier_invoice_id ?? li?.pivot?.supplier_invoice_id ?? li?.id ?? 0);
              return sid > 0 && affectedInvoiceIds.has(sid);
            });
            if (hasLink) matchedOrderIds.push(Number(ord.id));
          }
        }

        const uniqueOrderIds = Array.from(new Set(matchedOrderIds));
        if (!uniqueOrderIds.length) return;

        for (const oid of uniqueOrderIds) {
          try {
            const fetched = await fetchSingleRecordCoalesced(`/api/supplier-payment-orders/${oid}`);
            const ord = fetched?.payment_order || fetched?.supplier_payment_order || fetched?.order || null;
            if (ord && ord.id) {
              this.orderStore._upsertOrder(ord);
            }
          } catch (e) { /* ignore single fetch error */ }
        }
        this._lastWsSeq = getWsReconnectSeq();
      }
    },
    refreshMaxRangeDate() {
      const n = new Date();
      this.maxRangeDate = new Date(n.getFullYear(), n.getMonth(), n.getDate(), 23, 59, 59, 999);
    },
    clampDateToToday(val) {
      if (!val) return val;
      const d = val instanceof Date ? new Date(val.getTime()) : new Date(val);
      if (isNaN(d.getTime())) return val;
      const n = new Date();
      const endOfToday = new Date(n.getFullYear(), n.getMonth(), n.getDate(), 23, 59, 59, 999);
      return d > endOfToday ? new Date(n.getFullYear(), n.getMonth(), n.getDate()) : d;
    },
    onDatePresetChange(preset) {
      if (!preset) return;
      const range = getDatePresetRange(preset);
      if (range && range.start && range.end) {
        this.dateRange = [this.clampDateToToday(range.start), this.clampDateToToday(range.end)];
        this.fetchOrders(true);
      } else if (Array.isArray(range) && range.length === 2) {
        this.dateRange = [this.clampDateToToday(range[0]), this.clampDateToToday(range[1])];
        this.fetchOrders(true);
      }
    },
    onDateRangeChange(val) {
      if (val && val.start && val.end) {
        this.dateRange = [this.clampDateToToday(val.start), this.clampDateToToday(val.end)];
      }
      this.datePreset = detectMatchingPreset(this.dateRange[0], this.dateRange[1]);
      this.fetchOrders(true);
    },
    onStatusFilterChange() {
      this.resetTableScroll?.();
    },
    onColFilterChange() {
      this.resetTableScroll?.();
    },
    clearAllFilters() {
      this.colFilters = {};
      this.searchQuery = '';
      this.statusFilter = 'all';
      this.resetTableScroll?.();
    },
    cellText(key, item) {
      if (!item) return '-';
      if (key === 'date') return item.date ? this.main.formateDate(item.date) : '-';
      if (key === 'execution_date') return item.execution_date ? this.main.formateDate(item.execution_date) : '-';
      if (key === '_beneficiary_rib') return item.beneficiary_rib ? String(item.beneficiary_rib) : this.$t('supplier_rib_missing');
      if (key === '_invoices_count') return String(item._invoices_count ?? 0);
      if (key === 'total_amount') {
        return `${this.main.formatDisplayNumber(item.total_amount || 0)} ${item.currency || this.main.currency || 'MAD'}`;
      }
      if (key === 'print_counter') return String(item.print_counter ?? 0);
      const v = item[key];
      return v == null || v === '' ? '-' : String(v);
    },
    filterOpts(key) {
      const s = new Set();
      (this.statusFilteredOrders || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') s.add(v);
      });
      return [...s].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
    },
    filterCounts(key) {
      const counts = {};
      (this.statusFilteredOrders || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') counts[v] = (counts[v] || 0) + 1;
      });
      return counts;
    },
    sortItems(items) {
      if (!this.colSorts || !this.colSorts.length) return items;
      return [...items].sort((a, b) => {
        for (const { key, dir } of this.colSorts) {
          let va = a[key];
          let vb = b[key];
          if (key === 'date' || key === 'execution_date') {
            va = va ? String(va).slice(0, 10) : '';
            vb = vb ? String(vb).slice(0, 10) : '';
          }
          if (va == null) va = '';
          if (vb == null) vb = '';
          const n = typeof va === 'number' && typeof vb === 'number';
          if (n) {
            if (va !== vb) return dir === 'asc' ? va - vb : vb - va;
          } else {
            const c = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
            if (c) return dir === 'asc' ? c : -c;
          }
        }
        return 0;
      });
    },
    toggleSelect(id) {
      const idx = this.selectedIds.indexOf(id);
      if (idx > -1) this.selectedIds.splice(idx, 1);
      else this.selectedIds.push(id);
    },
    openCreateDialog() {
      this.orderToEdit = null;
      this.dialogOpen = true;
    },
    openEditDialog(ord) {
      this.orderToEdit = { ...ord };
      this.dialogOpen = true;
    },
    viewOrders(ids, autoPrint = false) {
      if (!ids || !ids.length) return;
      this.$router.push({
        name: 'view_supplier_payment_order',
        query: { ids, ...(autoPrint ? { autoPrint: 1 } : {}) },
      });
    },
    openExecuteDialog(ord) {
      this.executeTarget = ord;
      this.recordSettlementOnExecute = true;
      this.executeDialogOpen = true;
    },
    async confirmExecute() {
      if (!this.executeTarget) return;
      await this.changeStatus(this.executeTarget, 'executed', this.recordSettlementOnExecute);
      this.executeDialogOpen = false;
      this.executeTarget = null;
    },
    async changeStatus(ord, status, recordSupplierPayment = false) {
      this.statusUpdating = true;
      try {
        const res = await this.orderStore.updateStatus(ord.id, status, recordSupplierPayment);
        const updated = res?.payment_order || res?.supplier_payment_order || res?.order || { ...ord, status };
        const emitPayload = res?.invoice_settlements
          ? { ...updated, invoice_settlements: res.invoice_settlements }
          : updated;
        mitt.emit('model-changed', {
          model: 'SupplierPaymentOrder',
          action: 'updated',
          record_id: Number(updated.id || ord.id),
          record_data: emitPayload,
          _local: true,
        });
        this.triggerSummarySnackbar(
          false,
          this.$t('payment_order_status_updated'),
          `${ord.order_number} → ${this.$t(status)}`
        );
      } catch (e) {
        console.error('[PaymentOrderListTab] changeStatus error:', e);
        this.triggerSummarySnackbar(true, e.response?.data?.message || this.$t('error_occurred'), '');
      } finally {
        this.statusUpdating = false;
      }
    },
    openBulkStatusDialog() {
      if (!this.selectedIds.length || !this.bulkStatus) return;
      this.bulkRecordSettlement = this.bulkStatus === 'executed';
      this.bulkStatusDialogOpen = true;
    },
    async confirmBulkStatusChange() {
      if (!this.selectedIds.length || !this.bulkStatus) return;
      const targetStatus = this.bulkStatus;
      const selectedItems = this.getSelectedItems();
      const ids = selectedItems.length ? selectedItems.map(o => o.id) : [...this.selectedIds];
      const previewRefs = selectedItems.slice(0, 3).map(o => o.order_number || `#${o.id}`).join(', ')
        + (selectedItems.length > 3 ? ` +${selectedItems.length - 3}` : '');

      this.statusUpdating = true;
      try {
        const res = await this.orderStore.bulkUpdateStatus(
          ids,
          targetStatus,
          targetStatus === 'executed' && this.bulkRecordSettlement
        );
        const updatedOrders = Array.isArray(res?.payment_orders) ? res.payment_orders : [];
        updatedOrders.forEach(u => {
          const emitPayload = res?.invoice_settlements
            ? { ...u, invoice_settlements: res.invoice_settlements }
            : u;
          mitt.emit('model-changed', {
            model: 'SupplierPaymentOrder',
            action: 'updated',
            record_id: Number(u.id),
            record_data: emitPayload,
            _local: true,
          });
        });
        const count = res?.count ?? ids.length;
        this.selectedIds = [];
        this.bulkStatus = null;
        this.bulkStatusDialogOpen = false;
        this.triggerSummarySnackbar(
          false,
          this.$t('payment_orders_bulk_status_updated', { count }),
          `${previewRefs || count} → ${this.$t(targetStatus)}`
        );
      } catch (e) {
        console.error('[PaymentOrderListTab] confirmBulkStatusChange error:', e);
        this.triggerSummarySnackbar(true, e.response?.data?.message || this.$t('error_occurred'), '');
      } finally {
        this.statusUpdating = false;
      }
    },
    confirmDeleteSingle(id) {
      this.deleteTargetId = id;
      this.deleteBulk = false;
      this.deleteDialog = true;
    },
    confirmBulkDelete() {
      this.deleteBulk = true;
      this.deleteDialog = true;
    },
    async execDelete() {
      this.deleting = true;
      try {
        const ids = (this.deleteBulk ? [...this.selectedIds] : [this.deleteTargetId]).map(Number).filter(Boolean);
        await this.orderStore.deleteOrders(ids);
        this.selectedIds = [];
        this.deleteDialog = false;
        ids.forEach(id => {
          mitt.emit('model-changed', {
            model: 'SupplierPaymentOrder',
            action: 'deleted',
            record_id: id,
            _local: true,
          });
        });
        this.triggerSummarySnackbar(
          false,
          this.$t('payment_order_deleted_success'),
          `${ids.length} ${this.$t('records')}`
        );
      } catch (e) {
        console.error('[PaymentOrderListTab] execDelete error:', e);
        this.triggerSummarySnackbar(true, e.response?.data?.message || this.$t('error_occurred'), '');
      } finally {
        this.deleting = false;
      }
    },
    onOrderSaved() {
      // PaymentOrderDialog already updates orderStore and emits local 'model-changed'
    },
    copyRib(rib) {
      if (!rib) return;
      if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(String(rib)).then(() => {
          this.main.add_snackbar({ show: true, message: this.$t('copy_success'), color: 'success' });
        }).catch(() => {});
      }
    },
    formatRibShort(rib) {
      const clean = String(rib || '').replace(/\s+/g, '');
      if (clean.length > 12) return `${clean.slice(0, 6)}...${clean.slice(-4)}`;
      return clean;
    },
    paymentMethodLabel(method) {
      const map = {
        virement_bancaire: this.$t('method_virement_bancaire'),
        virement_instantane: this.$t('method_virement_instantane'),
        cheque: this.$t('method_cheque'),
        effet_commerce: this.$t('method_effet_commerce'),
        mis_a_disposition: this.$t('method_mis_a_disposition'),
      };
      return map[method] || method || '-';
    },
    getOrderInvoices(ord) {
      const raw = (ord?.invoice_items && ord.invoice_items.length)
        ? ord.invoice_items
        : (ord?.invoices || []);
      return raw.map(item => {
        const p = item.pivot || item;
        const inv = item.supplier_invoice || item;
        const ref = p.invoice_reference
          || (Array.isArray(inv.tracking_numbers) ? inv.tracking_numbers.join(', ') : inv.tracking_numbers)
          || `#${p.supplier_invoice_id || inv.id || ''}`;
        return {
          ...item,
          supplier_invoice_id: item.supplier_invoice_id || p.supplier_invoice_id || inv.id,
          invoice_reference: ref,
          invoice_date: p.invoice_date || inv.date || '',
          invoice_due_date: p.invoice_due_date || inv.effective_due_date || inv.due_date || '',
          invoice_total_ttc: Number(p.invoice_total_ttc ?? inv.total_ttc ?? inv.total_price ?? 0),
          allocated_amount: Number(p.allocated_amount ?? 0),
        };
      });
    },
    statusColor(status) {
      switch (status) {
        case 'executed': return 'success';
        case 'sent_to_bank': return '#1565C0';
        case 'issued': return '#E65100';
        case 'draft': return 'grey';
        case 'cancelled': return 'error';
        default: return '#E65100';
      }
    },
    statusIcon(status) {
      switch (status) {
        case 'executed': return 'mdi-check-decagram-outline';
        case 'sent_to_bank': return 'mdi-bank-transfer';
        case 'issued': return 'mdi-send-check-outline';
        case 'draft': return 'mdi-file-document-edit-outline';
        case 'cancelled': return 'mdi-close-circle-outline';
        default: return 'mdi-swap-horizontal-bold';
      }
    },
    triggerSummarySnackbar(isError, title, detail) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, detail };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.25);
        if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer);
      }, 100);
    },
    getMenuSections(ord) {
      const common = [
        {
          title: this.$t('view_item'),
          icon: 'mdi-eye-outline',
          color: '#E65100',
          action: () => this.viewOrders([ord.id], false),
        },
        {
          title: this.$t('print_document'),
          icon: 'mdi-printer',
          color: '#E65100',
          action: () => this.viewOrders([ord.id], true),
        },
      ];
      if (this.canEdit && ord.status !== 'executed') {
        common.push({
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: 'warning',
          action: () => this.openEditDialog(ord),
        });
      }
      if (typeof this.exportTableToExcel === 'function') {
        common.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`payment_order_${ord.order_number || ord.id}.xlsx`, [ord]),
        });
      }

      const sections = [
        { key: 'common', subheader: this.$t('common_actions'), items: common },
      ];

      if (this.canEdit) {
        const wf = [];
        if (ord.status === 'draft') {
          wf.push({
            title: this.$t('mark_as_issued'),
            icon: 'mdi-send-check-outline',
            color: '#E65100',
            action: () => this.changeStatus(ord, 'issued', false),
          });
        }
        if (ord.status === 'issued') {
          wf.push({
            title: this.$t('mark_as_sent_to_bank'),
            icon: 'mdi-bank-transfer',
            color: '#1565C0',
            action: () => this.changeStatus(ord, 'sent_to_bank', false),
          });
        }
        if (['draft', 'issued', 'sent_to_bank'].includes(ord.status)) {
          wf.push({
            title: this.$t('mark_as_executed'),
            icon: 'mdi-check-decagram-outline',
            color: 'success',
            action: () => this.openExecuteDialog(ord),
          });
          wf.push({
            title: this.$t('cancel_order'),
            icon: 'mdi-close-circle-outline',
            color: 'error',
            action: () => this.changeStatus(ord, 'cancelled', false),
          });
        }
        if (wf.length) {
          sections.push({ key: 'workflow', subheader: this.$t('status_workflow'), items: wf });
        }
      }

      if (this.canDelete) {
        sections.push({
          key: 'danger',
          subheader: this.$t('danger_zone'),
          items: [
            {
              title: this.$t('delete_item'),
              icon: 'mdi-delete-outline',
              color: 'error',
              destructive: true,
              action: () => this.confirmDeleteSingle(ord.id),
            },
          ],
        });
      }

      return sections;
    },
  },
};
</script>

<style scoped>
.po-list-tab {
  --table-pin-bg: #ffffff;
  --table-pin-th-bg: #f8fafc;
  --table-pin-shadow-left: 3px 0 6px -2px rgba(0, 0, 0, 0.12);
  --table-pin-shadow-right: -3px 0 8px -2px rgba(0, 0, 0, 0.12);
}

.po-list-tab.po-dark,
:deep(.v-theme--dark) .po-list-tab,
.v-theme--dark .po-list-tab {
  --table-pin-bg: #1e293b;
  --table-pin-th-bg: #1e293b;
  --table-pin-shadow-left: 3px 0 8px -2px rgba(0, 0, 0, 0.45);
  --table-pin-shadow-right: -3px 0 8px -2px rgba(0, 0, 0, 0.45);
}

.lc-panel-card {
  border: 1.5px solid rgba(230, 81, 0, 0.15);
  border-radius: 14px;
  padding: 12px;
  background: rgba(var(--v-theme-surface), 1);
}
.lc-panel-header {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  opacity: 0.85;
  margin-bottom: 8px;
  display: flex;
  align-items: center;
  color: #E65100;
}
.lc-stats-panel {
  max-height: 420px;
}
.lc-stat-item {
  padding: 8px 10px;
  border-radius: 10px;
  background: rgba(230, 81, 0, 0.03);
  border: 1px solid rgba(230, 81, 0, 0.06);
}
.lc-date-presets-wrapper {
  width: 100%;
  overflow-x: auto;
  scrollbar-width: none;
}
.lc-selected-range {
  font-family: 'Inter', sans-serif;
}
.po-stat-tile {
  background: rgba(230, 81, 0, 0.04);
  border: 1px solid rgba(230, 81, 0, 0.14);
}
.lc-toolbar {
  background: rgba(var(--v-theme-surface), 0.8);
  border: 1px solid rgba(var(--v-border-color), 0.12);
}

.lc-table-wrap {
  overflow: auto;
  max-height: calc(100vh - 300px);
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.12);
  background: rgb(var(--v-theme-surface));
  scrollbar-width: thin !important;
  scrollbar-color: rgba(0, 0, 0, 0.12) transparent !important;
}
.lc-table-wrap:hover {
  scrollbar-color: rgba(0, 0, 0, 0.32) transparent !important;
}
.lc-table-wrap::-webkit-scrollbar {
  width: 4px !important;
  height: 4px !important;
}
.lc-table-wrap::-webkit-scrollbar-button {
  display: none !important;
  width: 0 !important;
  height: 0 !important;
}
.lc-table-wrap::-webkit-scrollbar-track {
  background: transparent !important;
  margin: 2px 0 !important;
}
.lc-table-wrap::-webkit-scrollbar-corner {
  background: transparent !important;
}
.lc-table-wrap::-webkit-scrollbar-thumb {
  background: rgba(0, 0, 0, 0.12) !important;
  border-radius: 999px !important;
  transition: background 0.2s ease !important;
}
.lc-table-wrap:hover::-webkit-scrollbar-thumb,
.lc-table-wrap::-webkit-scrollbar-thumb:hover {
  background: rgba(0, 0, 0, 0.32) !important;
}
.lc-table-wrap::-webkit-scrollbar-thumb:active {
  background: rgba(0, 0, 0, 0.55) !important;
}

.po-dark .lc-table-wrap,
:deep(.v-theme--dark) .lc-table-wrap,
.v-theme--dark .lc-table-wrap {
  scrollbar-color: rgba(255, 255, 255, 0.12) transparent !important;
}
.po-dark .lc-table-wrap:hover,
:deep(.v-theme--dark) .lc-table-wrap:hover,
.v-theme--dark .lc-table-wrap:hover {
  scrollbar-color: rgba(255, 255, 255, 0.32) transparent !important;
}
.po-dark .lc-table-wrap::-webkit-scrollbar-thumb,
:deep(.v-theme--dark) .lc-table-wrap::-webkit-scrollbar-thumb,
.v-theme--dark .lc-table-wrap::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.12) !important;
}
.po-dark .lc-table-wrap:hover::-webkit-scrollbar-thumb,
.po-dark .lc-table-wrap::-webkit-scrollbar-thumb:hover,
:deep(.v-theme--dark) .lc-table-wrap:hover::-webkit-scrollbar-thumb,
:deep(.v-theme--dark) .lc-table-wrap::-webkit-scrollbar-thumb:hover,
.v-theme--dark .lc-table-wrap:hover::-webkit-scrollbar-thumb,
.v-theme--dark .lc-table-wrap::-webkit-scrollbar-thumb:hover {
  background: rgba(255, 255, 255, 0.32) !important;
}

.lc-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 13px;
  table-layout: fixed;
}
.lc-thead {
  position: sticky;
  top: 0;
  z-index: 4;
  background: var(--table-pin-th-bg, #f8fafc);
}
.lc-thead th {
  position: sticky;
  top: 0;
}
.lc-th {
  position: sticky;
  top: 0;
  padding: 8px 8px;
  text-align: center;
  white-space: nowrap;
  border-bottom: 2px solid rgba(var(--v-border-color), 0.12);
  background: var(--table-pin-th-bg, #f8fafc);
  transition: background 0.15s;
  overflow: hidden;
  box-sizing: border-box;
}
.lc-th-actions {
  text-align: center !important;
  overflow: visible !important;
  width: 144px !important;
  min-width: 144px !important;
  max-width: 144px !important;
}
.lc-td {
  padding: 8px 10px;
  text-align: center;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.06);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
}
.lc-td-actions {
  overflow: visible !important;
  text-overflow: clip !important;
  padding: 4px 6px !important;
  white-space: nowrap !important;
  width: 144px !important;
  min-width: 144px !important;
  max-width: 144px !important;
}
.lc-actions-wrapper {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  white-space: nowrap;
  flex-wrap: nowrap;
}
.lc-actions-wrapper .v-btn {
  flex-shrink: 0 !important;
  width: 28px !important;
  height: 28px !important;
  min-width: 28px !important;
  min-height: 28px !important;
}
.lc-col-resizer {
  position: absolute;
  top: 0;
  right: 0;
  width: 6px;
  height: 100%;
  cursor: col-resize;
  user-select: none;
  z-index: 6;
  background: transparent;
  transition: background 0.15s;
}
.lc-col-resizer:hover,
.lc-col-resizer-active {
  background: #E65100 !important;
  width: 3px !important;
}
.lc-th-pin-btn {
  opacity: 0.65;
  transition: opacity 0.15s;
}
.lc-th-pin-btn:hover {
  opacity: 1;
}
.lc-active-sorts-strip {
  font-family: 'Inter', sans-serif;
}
.lc-col-pin {
  position: sticky !important;
  z-index: 2 !important;
  background: var(--table-pin-bg, #ffffff) !important;
}
.lc-th-pin {
  position: sticky !important;
  top: 0 !important;
  z-index: 8 !important;
  background: var(--table-pin-th-bg, #f8fafc) !important;
}
.po-dark .lc-col-pin,
.po-dark .lc-th-pin,
:deep(.v-theme--dark) .lc-col-pin,
:deep(.v-theme--dark) .lc-th-pin,
.v-theme--dark .lc-col-pin,
.v-theme--dark .lc-th-pin {
  background: #1e293b !important;
  color: #f1f5f9 !important;
}
.lc-th-dragover {
  background: rgba(230, 81, 0, 0.08) !important;
}
.lc-th-inner {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 2px;
}
.lc-th-title {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  opacity: 0.78;
  cursor: pointer;
}
.drag-handle {
  cursor: grab;
  opacity: 0.5;
  transition: opacity 0.15s;
}
.drag-handle:hover {
  opacity: 1;
}
.sort-badge {
  font-size: 9px;
  background: #E65100;
  color: #fff;
  border-radius: 50%;
  width: 14px;
  height: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.lc-row:hover {
  background: rgba(230, 81, 0, 0.04);
}
.lc-row-expanded {
  background: rgba(230, 81, 0, 0.06);
}
.lc-tfoot {
  position: sticky;
  bottom: 0;
  z-index: 4;
}
.lc-tfoot td {
  padding: 10px 12px;
  border-top: 2px solid rgba(230, 81, 0, 0.2);
  color: #E65100;
  font-size: 13px;
  background: var(--table-pin-th-bg, #f8fafc) !important;
}
.po-dark .lc-tfoot td,
:deep(.v-theme--dark) .lc-tfoot td,
.v-theme--dark .lc-tfoot td {
  color: #FFB74D !important;
  background: #1e293b !important;
}

.lc-expand-content {
  padding: 12px 24px;
  background: rgba(var(--v-border-color), 0.03);
}
.lc-detail-group {
  border: 1px solid rgba(var(--v-border-color), 0.12);
  border-radius: 10px;
  overflow-x: auto;
  background: rgb(var(--v-theme-surface));
}
.lc-detail-group-header {
  padding: 8px 14px;
  background: rgba(230, 81, 0, 0.06);
  font-size: 13px;
}
.lc-detail-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.lc-detail-table th {
  padding: 6px 10px;
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  opacity: 0.65;
  text-align: center;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.1);
}
.lc-detail-table td {
  padding: 6px 10px;
  text-align: center;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.05);
}
.lc-detail-foot td {
  padding: 8px 10px;
  background: rgba(230, 81, 0, 0.04);
  border-top: 1px solid rgba(230, 81, 0, 0.15);
}

/* Fullscreen Expanded Workspace Mode */
.lc-fullscreen-mode {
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
}
.lc-fullscreen-mode .lc-table-wrap {
  flex: 1 1 0% !important;
  height: 100% !important;
  max-height: none !important;
  overflow: auto !important;
}
.lc-fullscreen-header {
  background: rgba(var(--v-theme-surface), 0.98);
  border: 1px solid rgba(230, 81, 0, 0.25);
  box-shadow: 0 2px 12px rgba(230, 81, 0, 0.08);
  flex-shrink: 0;
}

/* Density Controls */
.density-comfortable .lc-td {
  padding: 12px 10px !important;
  font-size: 13px !important;
}
.density-comfortable .lc-th {
  padding: 10px 8px !important;
}
.density-compact .lc-td {
  padding: 6px 8px !important;
  font-size: 12px !important;
}
.density-compact .lc-th {
  padding: 8px 8px !important;
}
.density-dense .lc-td {
  padding: 3px 5px !important;
  font-size: 11px !important;
}
.density-dense .lc-th {
  padding: 5px 4px !important;
}
.density-dense .v-chip {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 5px !important;
}
.density-dense .lc-actions-wrapper .v-btn {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
