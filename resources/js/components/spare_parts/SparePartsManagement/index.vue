<template>
  <div class="sp-page-wrap pa-2 pa-sm-4 pb-16">
    <v-card class="sp-main-card rounded-xl border bg-surface" elevation="0">
      <!-- Cobalt Hero Header -->
      <div class="sp-hero">
        <div class="sp-hero-inner px-4 px-sm-6 py-4">
          <div class="d-flex flex-wrap align-center justify-space-between ga-3">
            <div class="d-flex align-center ga-3 min-w-0">
              <div class="sp-hero-icon flex-shrink-0">
                <v-icon size="28" color="white">mdi-tools</v-icon>
              </div>
              <div class="min-w-0">
                <div class="sp-hero-title text-truncate">{{ $t('spare_parts_management') }}</div>
                <div class="text-caption text-white text-truncate" style="opacity: 0.85;">
                  {{ $t('spare_parts_subtitle') }}
                </div>
              </div>
            </div>

            <div class="d-flex flex-wrap align-center ga-2 sp-hero-actions">
              <v-chip
                size="small"
                color="white"
                variant="outlined"
                class="font-weight-bold"
                style="border-color: rgba(255,255,255,0.4);"
              >
                <v-icon start size="14">mdi-package-variant-closed</v-icon>
                <span class="fnm-currency-num">{{ summary.active_skus }} / {{ summary.total_skus }}</span>
                <span class="ms-1">{{ $t('spare_part_active_skus') }}</span>
              </v-chip>

              <v-btn
                size="small"
                color="white"
                variant="outlined"
                rounded="lg"
                class="font-weight-bold"
                style="border-color: rgba(255,255,255,0.45);"
                :loading="spareStore.loading || spareStore.loadingSummary || spareStore.loadingMovements"
                prepend-icon="mdi-refresh"
                @click="refreshAll"
              >
                {{ $t('refresh') }}
              </v-btn>
            </div>
          </div>
        </div>
      </div>

      <v-card-text class="pa-4 pa-sm-5">
        <!-- Executive KPI Strip -->
        <div v-if="spareStore.loadingSummary && !spareStore.hasLoadedSummary" class="sp-kpi-grid mb-5">
          <div
            v-for="n in 5"
            :key="'kpi-skel-' + n"
            class="sp-kpi-card rounded-xl border pa-3 bg-surface"
          >
            <div class="d-flex align-center justify-space-between ga-2 mb-1">
              <div class="skel-bone" style="width: 60%; height: 13px;"></div>
              <div class="skel-bone flex-shrink-0" style="width: 34px; height: 34px; border-radius: 10px;"></div>
            </div>
            <div class="skel-bone my-1" style="width: 66%; height: 26px; border-radius: 6px;"></div>
            <div class="skel-bone mt-1" style="width: 52%; height: 12px;"></div>
          </div>
        </div>

        <div v-else class="sp-kpi-grid mb-5">
          <!-- KPI 1: Total SKUs -->
          <div
            class="sp-kpi-card rounded-xl border pa-3 bg-surface cursor-pointer"
            :class="{ 'sp-kpi-active-cobalt': activeTab === 'catalog' && catalogFilters.stock_status === 'all' }"
            @click="applyKpiFilter('all')"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption font-weight-bold text-medium-emphasis text-truncate">
                {{ $t('spare_part_kpi_total_skus') }}
              </span>
              <div class="sp-kpi-pill" style="background: rgba(37, 99, 235, 0.12); color: #2563EB;">
                <v-icon size="18">mdi-tools</v-icon>
              </div>
            </div>
            <div class="text-h5 font-weight-black fnm-currency-num text-high-emphasis">
              {{ summary.total_skus }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ summary.active_skus }} {{ $t('spare_part_active_skus') }} • {{ summary.critical_count }} {{ $t('spare_part_condition_critical') }}
            </div>
          </div>

          <!-- KPI 2: Total Stock Value MAD -->
          <div class="sp-kpi-card rounded-xl border pa-3 bg-surface">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption font-weight-bold text-medium-emphasis text-truncate">
                {{ $t('spare_part_kpi_stock_value') }}
              </span>
              <div class="sp-kpi-pill" style="background: rgba(5, 150, 105, 0.12); color: #059669;">
                <v-icon size="18">mdi-cash-multiple</v-icon>
              </div>
            </div>
            <div class="text-h5 font-weight-black fnm-currency-num text-success">
              {{ main.formatDisplayNumber(summary.total_stock_value) }}
              <span class="text-caption font-weight-bold">{{ main.currency }}</span>
            </div>
            <div class="text-caption text-medium-emphasis mt-1 fnm-currency-num">
              {{ main.formatDisplayNumber(summary.total_units) }} {{ $t('spare_part_total_units') }}
            </div>
          </div>

          <!-- KPI 3: Low-Stock Alerts (Clickable Filter) -->
          <div
            class="sp-kpi-card rounded-xl border pa-3 bg-surface cursor-pointer"
            :class="{ 'sp-kpi-active-warning': activeTab === 'catalog' && catalogFilters.stock_status === 'low_stock' }"
            @click="applyKpiFilter('low_stock')"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption font-weight-bold text-medium-emphasis text-truncate">
                {{ $t('spare_part_kpi_low_stock') }}
              </span>
              <div class="sp-kpi-pill" style="background: rgba(217, 119, 6, 0.12); color: #D97706;">
                <v-icon size="18">mdi-alert-outline</v-icon>
              </div>
            </div>
            <div class="d-flex align-center ga-2">
              <span class="text-h5 font-weight-black fnm-currency-num text-warning">
                {{ summary.low_stock_count }}
              </span>
              <v-chip
                v-if="catalogFilters.stock_status === 'low_stock' && activeTab === 'catalog'"
                size="x-small"
                color="warning"
                variant="flat"
                class="font-weight-bold"
              >
                {{ $t('spare_part_filtered') }}
              </v-chip>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('spare_part_click_to_filter') }}
            </div>
          </div>

          <!-- KPI 4: Out-of-Stock (Clickable Filter) -->
          <div
            class="sp-kpi-card rounded-xl border pa-3 bg-surface cursor-pointer"
            :class="{ 'sp-kpi-active-error': activeTab === 'catalog' && catalogFilters.stock_status === 'out_of_stock' }"
            @click="applyKpiFilter('out_of_stock')"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption font-weight-bold text-medium-emphasis text-truncate">
                {{ $t('spare_part_kpi_out_of_stock') }}
              </span>
              <div class="sp-kpi-pill" style="background: rgba(220, 38, 38, 0.12); color: #DC2626;">
                <v-icon size="18">mdi-alert-octagon-outline</v-icon>
              </div>
            </div>
            <div class="d-flex align-center ga-2">
              <span class="text-h5 font-weight-black fnm-currency-num text-error">
                {{ summary.out_of_stock_count }}
              </span>
              <v-chip
                v-if="catalogFilters.stock_status === 'out_of_stock' && activeTab === 'catalog'"
                size="x-small"
                color="error"
                variant="flat"
                class="font-weight-bold"
              >
                {{ $t('spare_part_filtered') }}
              </v-chip>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('spare_part_click_to_filter') }}
            </div>
          </div>

          <!-- KPI 5: Period Stock-Out Count & Value -->
          <div
            class="sp-kpi-card rounded-xl border pa-3 bg-surface cursor-pointer"
            :class="{ 'sp-kpi-active-cobalt': activeTab === 'movements' && movementFilters.type === 'stock_out' }"
            @click="openPeriodStockOutMovements"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption font-weight-bold text-medium-emphasis text-truncate">
                {{ $t('spare_part_kpi_period_out') }}
              </span>
              <div class="sp-kpi-pill" style="background: rgba(37, 99, 235, 0.12); color: #2563EB;">
                <v-icon size="18">mdi-export</v-icon>
              </div>
            </div>
            <div class="d-flex align-baseline ga-2 flex-wrap">
              <span class="text-h5 font-weight-black fnm-currency-num" style="color: #2563EB;">
                {{ summary.period_stock_out_count }}
              </span>
              <span class="text-caption font-weight-bold fnm-currency-num text-high-emphasis">
                ({{ main.formatDisplayNumber(summary.period_stock_out_value) }} {{ main.currency }})
              </span>
            </div>
            <div class="text-caption text-medium-emphasis mt-1 fnm-currency-num">
              {{ $t('spare_part_period_in_short') }}: {{ summary.period_stock_in_count }} ({{ main.formatDisplayNumber(summary.period_stock_in_value) }} {{ main.currency }})
            </div>
          </div>
        </div>

        <!-- Low/Out-of-stock quick alert strip -->
        <v-alert
          v-if="(summary.low_stock_count + summary.out_of_stock_count) > 0 && catalogFilters.stock_status !== 'alerts'"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="xl"
          class="mb-5"
        >
          <div class="d-flex flex-wrap align-center justify-space-between ga-2">
            <span class="text-body-2 font-weight-medium">
              {{ $t('spare_part_alerts_banner', { low: summary.low_stock_count, out: summary.out_of_stock_count }) }}
            </span>
            <v-btn
              size="x-small"
              color="warning"
              variant="flat"
              rounded="lg"
              class="font-weight-bold"
              prepend-icon="mdi-filter"
              @click="applyKpiFilter('alerts')"
            >
              {{ $t('spare_part_view_alerts') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- Primary Navigation Switcher & Top Actions -->
        <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-5">
          <div class="overflow-x-auto">
            <SegmentedPillToggle
              v-model="activeTab"
              :items="tabItems"
              color="#2563EB"
              size="medium"
            />
          </div>

          <div class="d-flex flex-wrap align-center ga-2">
            <v-btn
              v-if="canIssueOrRestock && spareStore.list.length > 0"
              color="#2563EB"
              variant="tonal"
              rounded="lg"
              prepend-icon="mdi-swap-vertical-bold"
              @click="openStockDialog(null, canStockOut ? 'stock_out' : 'stock_in')"
            >
              {{ $t('spare_part_new_movement') }}
            </v-btn>

            <v-btn
              v-if="activeTab === 'categories' && canCreate"
              color="#2563EB"
              variant="flat"
              rounded="lg"
              class="text-white font-weight-bold"
              prepend-icon="mdi-shape-plus-outline"
              @click="openCategoryDialog(null)"
            >
              {{ $t('spare_part_add_category') }}
            </v-btn>

            <v-btn
              v-else-if="canCreate"
              color="#2563EB"
              variant="flat"
              rounded="lg"
              class="text-white font-weight-bold"
              prepend-icon="mdi-plus"
              @click="openPartDialog(null)"
            >
              {{ $t('spare_part_add_btn') }}
            </v-btn>
          </div>
        </div>

        <!-- ==================== TAB 1: PARTS CATALOG ==================== -->
        <div v-if="activeTab === 'catalog'">
          <!-- Structured Filters Bar -->
          <div class="sp-filter-panel rounded-xl border pa-3 mb-4 bg-surface">
            <v-row dense align="center">
              <v-col cols="12" sm="6" md="3">
                <v-autocomplete
                  v-model="catalogFilters.category_id"
                  :items="categoryOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('category')"
                  prepend-inner-icon="mdi-shape-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  hide-details
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="6" md="3">
                <v-autocomplete
                  v-model="catalogFilters.warehouse_id"
                  :items="warehouseOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('warehouse')"
                  prepend-inner-icon="mdi-warehouse"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  hide-details
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="6" md="3">
                <v-select
                  v-model="catalogFilters.stock_status"
                  :items="stockStatusFilterOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('status')"
                  prepend-inner-icon="mdi-gauge"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details
                ></v-select>
              </v-col>

              <v-col cols="12" sm="6" md="3">
                <v-select
                  v-model="catalogFilters.condition"
                  :items="conditionFilterOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('spare_part_condition')"
                  prepend-inner-icon="mdi-shield-check-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details
                ></v-select>
              </v-col>
            </v-row>
          </div>

          <!-- Parts Catalog Rich Data Table -->
          <SpareDataTable
            table-key="spare_parts_catalog"
            :items="externallyFilteredParts"
            :headers="catalogHeaders"
            :loading="spareStore.loading"
            color="#2563EB"
            :title="$t('spare_parts_catalog')"
            :subtitle="$t('spare_parts_management')"
            icon="mdi-tools"
            selectable
            expandable
            show-footer
            :row-class="getCatalogRowClass"
            v-model:selected="selectedPartIds"
            v-model:search="catalogFilters.search"
            :search-placeholder="$t('spare_part_search_placeholder')"
            :total-records-count="spareStore.list.length"
            :external-filter-count="externalCatalogFilterCount"
            :get-column-value="getCatalogColumnValue"
            :get-sort-value="getCatalogSortValue"
            :get-export-value="getCatalogExportValue"
            :get-search-text="getCatalogSearchText"
            :actions-width="catalogActionsWidth"
            export-filename="spare_parts_catalog"
            :items-per-page="15"
            empty-icon="mdi-tools"
            :empty-title="$t('spare_part_no_parts')"
            :empty-description="$t('spare_part_no_parts_desc')"
            @clear-filters="clearCatalogFilters"
          >
            <template #toolbar-left-extra>
              <div class="erp-invoice-spotlight" role="group" :aria-label="$t('invoice_state')">
                <button
                  type="button"
                  class="erp-invoice-spotlight-btn"
                  :class="{ 'erp-invoice-spotlight-btn--active': catalogFilters.invoiceStatusFilter === 'all' }"
                  :aria-pressed="catalogFilters.invoiceStatusFilter === 'all'"
                  @click="catalogFilters.invoiceStatusFilter = 'all'"
                >
                  <span>{{ $t('all') }}</span>
                  <span class="opacity-75 fnm-currency-num">{{ catalogSpotlightCounts.total }}</span>
                </button>
                <button
                  type="button"
                  class="erp-invoice-spotlight-btn erp-invoice-spotlight-btn--invoiced"
                  :class="{ 'erp-invoice-spotlight-btn--active': catalogFilters.invoiceStatusFilter === 'invoiced' }"
                  :aria-pressed="catalogFilters.invoiceStatusFilter === 'invoiced'"
                  @click="catalogFilters.invoiceStatusFilter = catalogFilters.invoiceStatusFilter === 'invoiced' ? 'all' : 'invoiced'"
                >
                  <v-icon size="13" :color="catalogFilters.invoiceStatusFilter === 'invoiced' ? '#059669' : '#2563EB'">mdi-check-decagram</v-icon>
                  <span>{{ $t('invoiced') }}</span>
                  <span class="opacity-75 fnm-currency-num">{{ catalogSpotlightCounts.invoiced }}</span>
                </button>
                <button
                  type="button"
                  class="erp-invoice-spotlight-btn"
                  :class="{ 'erp-invoice-spotlight-btn--active': catalogFilters.invoiceStatusFilter === 'not_invoiced' }"
                  :aria-pressed="catalogFilters.invoiceStatusFilter === 'not_invoiced'"
                  @click="catalogFilters.invoiceStatusFilter = catalogFilters.invoiceStatusFilter === 'not_invoiced' ? 'all' : 'not_invoiced'"
                >
                  <v-icon size="13">mdi-clock-outline</v-icon>
                  <span>{{ $t('not_invoiced') }}</span>
                  <span class="opacity-75 fnm-currency-num">{{ catalogSpotlightCounts.notInvoiced }}</span>
                </button>
              </div>
            </template>

            <template #bulk-actions="{ selected, selectedItems }">
              <v-btn
                v-if="canCreateSupplierInvoice && selected.length > 0"
                variant="flat"
                color="#E65100"
                rounded="lg"
                size="small"
                class="text-white font-weight-bold text-none flex-shrink-0"
                style="white-space: nowrap;"
                prepend-icon="mdi-file-document-plus-outline"
                @click="openInvoiceDialog('catalog', 'supplier', selectedItems)"
              >
                {{ $t('sp_invoice_bulk_supplier_btn') }} ({{ selected.length }})
              </v-btn>

              <v-btn
                v-if="canCreateClientInvoice && selected.length > 0"
                variant="flat"
                color="#00838F"
                rounded="lg"
                size="small"
                class="text-white font-weight-bold text-none flex-shrink-0"
                style="white-space: nowrap;"
                prepend-icon="mdi-receipt-text-plus-outline"
                @click="openInvoiceDialog('catalog', 'client', selectedItems)"
              >
                {{ $t('sp_invoice_bulk_client_btn') }} ({{ selected.length }})
              </v-btn>

              <v-btn
                v-if="canDelete && selected.length > 0"
                variant="tonal"
                color="error"
                rounded="lg"
                size="small"
                class="font-weight-bold text-none flex-shrink-0"
                style="white-space: nowrap;"
                prepend-icon="mdi-delete"
                :disabled="spareStore.loading || deleting"
                @click="confirmBulkDeleteParts(selectedItems)"
              >
                {{ $t('delete_selected') }} ({{ selected.length }})
              </v-btn>
            </template>

            <template #fullscreen-kpis="{ filteredItems, selected }">
              <v-chip size="small" variant="tonal" color="#2563EB" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-layers-triple-outline</v-icon>
                {{ main.formatDisplayNumber(sumCatalogUnits(filteredItems)) }} {{ $t('spare_part_total_units') }}
              </v-chip>
              <v-chip size="small" variant="tonal" color="success" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-cash-multiple</v-icon>
                {{ main.formatDisplayNumber(sumCatalogValue(filteredItems)) }} {{ main.currency }}
              </v-chip>
              <v-chip
                v-if="countCatalogAlerts(filteredItems) > 0"
                size="small"
                variant="tonal"
                color="warning"
                class="font-weight-bold fnm-currency-num"
              >
                <v-icon start size="14">mdi-alert-outline</v-icon>
                {{ countCatalogAlerts(filteredItems) }} {{ $t('spare_part_alerts_short') }}
              </v-chip>
              <v-chip
                v-if="selected.length > 0"
                size="small"
                variant="flat"
                color="#2563EB"
                class="text-white font-weight-bold fnm-currency-num"
              >
                {{ selected.length }} {{ $t('selected') }}
              </v-chip>
            </template>

            <template #[`item.reference`]="{ item }">
              <div class="py-1 text-start">
                <div class="d-flex align-center flex-wrap ga-1">
                  <v-chip size="x-small" color="#2563EB" variant="flat" class="text-white font-weight-bold fnm-currency-num">
                    {{ item.reference }}
                  </v-chip>
                  <v-tooltip
                    v-if="Number(item.supplier_invoices_count || 0) > 0 || Number(item.client_invoices_count || 0) > 0"
                    :text="$t('inv_distinction_part_invoiced_tooltip', { supplier: Number(item.supplier_invoices_count || 0), client: Number(item.client_invoices_count || 0) })"
                    location="top"
                  >
                    <template #activator="{ props: invTipProps }">
                      <span v-bind="invTipProps" class="d-inline-flex align-center ga-1">
                        <v-chip
                          v-if="Number(item.supplier_invoices_count || 0) > 0"
                          size="x-small"
                          color="#E65100"
                          variant="tonal"
                          class="erp-invoiced-chip erp-invoiced-chip--supplier font-weight-bold fnm-currency-num px-1"
                        >
                          <template #prepend>
                            <span class="erp-invoiced-dot mr-1"></span>
                            <v-icon size="11" class="mr-0-5">mdi-truck-delivery-outline</v-icon>
                          </template>
                          {{ item.supplier_invoices_count }}
                        </v-chip>
                        <v-chip
                          v-if="Number(item.client_invoices_count || 0) > 0"
                          size="x-small"
                          color="#00838F"
                          variant="tonal"
                          class="erp-invoiced-chip erp-invoiced-chip--client font-weight-bold fnm-currency-num px-1"
                        >
                          <template #prepend>
                            <span class="erp-invoiced-dot mr-1"></span>
                            <v-icon size="11" class="mr-0-5">mdi-account-group-outline</v-icon>
                          </template>
                          {{ item.client_invoices_count }}
                        </v-chip>
                      </span>
                    </template>
                  </v-tooltip>
                </div>
                <div v-if="item.oem_reference" class="text-caption text-medium-emphasis mt-1 fnm-currency-num text-truncate">
                  OEM: {{ item.oem_reference }}
                </div>
                <div v-else-if="item.barcode" class="text-caption text-medium-emphasis mt-1 fnm-currency-num text-truncate">
                  {{ item.barcode }}
                </div>
              </div>
            </template>

            <template #[`item.name`]="{ item }">
              <div class="py-1 text-start">
                <div class="d-flex align-center ga-1 flex-wrap">
                  <span class="font-weight-bold text-high-emphasis text-truncate" style="max-width: 195px;">
                    {{ item.name }}
                  </span>
                  <v-chip
                    v-if="item.condition === 'critical'"
                    size="x-small"
                    color="error"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ $t('spare_part_condition_critical') }}
                  </v-chip>
                  <v-chip
                    v-else-if="item.condition === 'refurbished'"
                    size="x-small"
                    color="warning"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ $t('spare_part_condition_refurbished') }}
                  </v-chip>
                  <v-chip
                    v-if="item.is_active === false"
                    size="x-small"
                    color="on-surface-variant"
                    variant="tonal"
                  >
                    {{ $t('inactive') }}
                  </v-chip>
                </div>
                <div v-if="item.brand || item.machine_compatibility" class="text-caption text-medium-emphasis text-truncate">
                  {{ [item.brand, item.machine_compatibility].filter(Boolean).join(' • ') }}
                </div>
              </div>
            </template>

            <template #[`item.category`]="{ item }">
              <v-chip
                v-if="item.category"
                size="small"
                :color="item.category.color || '#2563EB'"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="14">{{ item.category.icon || 'mdi-cog-outline' }}</v-icon>
                {{ localizedCategoryName(item.category) }}
              </v-chip>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #[`item.location`]="{ item }">
              <div class="py-1 text-start">
                <div v-if="item.warehouse?.name" class="text-caption font-weight-bold text-high-emphasis text-truncate">
                  {{ item.warehouse.name }}
                </div>
                <v-chip
                  v-if="item.bin_location"
                  size="x-small"
                  color="#2563EB"
                  variant="outlined"
                  class="font-weight-bold fnm-currency-num mt-0.5"
                >
                  <v-icon start size="11">mdi-map-marker-outline</v-icon>
                  {{ item.bin_location }}
                </v-chip>
                <span v-else-if="!item.warehouse?.name" class="text-caption text-medium-emphasis">—</span>
              </div>
            </template>

            <template #[`item.supplier`]="{ item }">
              <div v-if="item.supplier?.name" class="d-flex align-center ga-1 text-start">
                <v-icon size="14" color="#2563EB" class="flex-shrink-0">mdi-truck-delivery-outline</v-icon>
                <span class="text-caption font-weight-medium text-high-emphasis text-truncate">
                  {{ item.supplier.name }}
                </span>
              </div>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #[`item.current_stock`]="{ item }">
              <div class="py-1" style="min-width: 140px;">
                <div class="d-flex align-center justify-end ga-2">
                  <span
                    class="font-weight-black fnm-currency-num text-body-2"
                    :class="stockTextClass(item.stock_status)"
                  >
                    {{ main.formatDisplayNumber(item.current_stock) }}
                    <span class="text-caption font-weight-medium">{{ item.unit || 'pcs' }}</span>
                  </span>
                  <v-chip
                    size="x-small"
                    :color="stockStatusColor(item.stock_status)"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ $t(`spare_part_status_${item.stock_status || 'in_stock'}`) }}
                  </v-chip>
                </div>
                <v-progress-linear
                  :model-value="stockProgressValue(item)"
                  :color="stockStatusColor(item.stock_status)"
                  height="4"
                  rounded
                  class="mt-1"
                ></v-progress-linear>
                <div class="text-caption text-medium-emphasis text-right fnm-currency-num mt-0.5">
                  {{ $t('spare_part_min_short') }}: {{ main.formatDisplayNumber(item.min_stock) }}
                </div>
              </div>
            </template>

            <template #[`item.unit_price`]="{ item }">
              <span class="fnm-currency-num font-weight-medium text-high-emphasis">
                {{ main.formatDisplayNumber(item.unit_price) }} {{ main.currency }}
              </span>
            </template>

            <template #[`item.stock_value`]="{ item }">
              <span class="fnm-currency-num font-weight-bold text-success">
                {{ main.formatDisplayNumber(item.stock_value) }} {{ main.currency }}
              </span>
            </template>

            <template #[`item.actions`]="{ item }">
              <div class="sp-actions-wrapper d-inline-flex align-center justify-center ga-1">
                <v-tooltip v-if="canStockIn" :text="$t('spare_part_mode_stock_in')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="success"
                      @click.stop="openStockDialog(item, 'stock_in')"
                    >
                      <v-icon size="15">mdi-package-variant-plus</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip v-if="canStockOut" :text="$t('spare_part_mode_stock_out')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#2563EB"
                      :disabled="Number(item.current_stock || 0) <= 0"
                      @click.stop="openStockDialog(item, 'stock_out')"
                    >
                      <v-icon size="15">mdi-export</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('spare_part_history')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#2563EB"
                      @click.stop="openHistoryDialog(item, null)"
                    >
                      <v-icon size="15">mdi-history</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip
                  v-if="canViewSupplierInvoice && item.supplier_invoice_ids?.length > 0"
                  :text="$t('view_supplier_invoice')"
                  location="top"
                >
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#E65100"
                      @click.stop="navigateToInvoice('supplier', item.supplier_invoice_ids)"
                    >
                      <v-icon size="15">mdi-file-document-check-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip
                  v-if="canViewClientInvoice && item.client_invoice_ids?.length > 0"
                  :text="$t('view_client_invoice')"
                  location="top"
                >
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#00838F"
                      @click.stop="navigateToInvoice('client', item.client_invoice_ids)"
                    >
                      <v-icon size="15">mdi-receipt-text-check-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip v-if="canEdit" :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#2563EB"
                      @click.stop="openPartDialog(item)"
                    >
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip v-if="canDelete" :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="error"
                      @click.stop="confirmDeletePart(item)"
                    >
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>

            <template #expanded-row="{ item }">
              <div class="sp-expand-card rounded-xl border pa-3 pa-sm-4 bg-surface">
                <v-row dense>
                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="15" color="#2563EB" class="mr-1">mdi-barcode-scan</v-icon>
                      {{ $t('spare_part_section_identity') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_oem_ref') }}:</span>
                        <span class="font-weight-bold fnm-currency-num text-high-emphasis">
                          {{ item.oem_reference || '—' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_barcode') }}:</span>
                        <span class="font-weight-bold fnm-currency-num text-high-emphasis">
                          {{ item.barcode || '—' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_brand') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ item.brand || '—' }}</span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_machine_compatibility') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis text-right">{{ item.machine_compatibility || '—' }}</span>
                      </div>
                      <div class="d-flex justify-space-between align-center ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_condition') }}:</span>
                        <v-chip size="x-small" :color="conditionColor(item.condition)" variant="tonal" class="font-weight-bold">
                          {{ $t(`spare_part_condition_${item.condition || 'new'}`) }}
                        </v-chip>
                      </div>
                    </div>
                  </v-col>

                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="15" color="#2563EB" class="mr-1">mdi-warehouse</v-icon>
                      {{ $t('spare_part_section_location') }} &amp; {{ $t('spare_part_section_stock_pricing') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('warehouse') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">
                          {{ item.warehouse?.name || $t('spare_part_unassigned_warehouse') }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_bin_location') }}:</span>
                        <span class="font-weight-bold fnm-currency-num" style="color: #2563EB;">
                          {{ item.bin_location || '—' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('supplier') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ item.supplier?.name || '—' }}</span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_min_max_stock') }}:</span>
                        <span class="font-weight-bold fnm-currency-num text-high-emphasis">
                          {{ main.formatDisplayNumber(item.min_stock) }} / {{ item.max_stock != null ? main.formatDisplayNumber(item.max_stock) : '—' }} {{ item.unit || 'pcs' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_stock_value') }}:</span>
                        <span class="font-weight-black fnm-currency-num text-success">
                          {{ main.formatDisplayNumber(item.stock_value) }} {{ main.currency }}
                        </span>
                      </div>
                    </div>
                  </v-col>

                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="15" color="#2563EB" class="mr-1">mdi-text-box-outline</v-icon>
                      {{ $t('details') }} &amp; {{ $t('notes') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('created_by') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ item.creator?.name || '—' }}</span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('created_at') }}:</span>
                        <span class="fnm-currency-num text-high-emphasis">
                          {{ item.created_at ? main.formateDate(item.created_at) : '—' }}
                        </span>
                      </div>
                      <div class="mt-1 pa-2 rounded-lg border text-medium-emphasis" style="white-space: normal;">
                        {{ item.notes || '—' }}
                      </div>
                      <div class="d-flex flex-wrap align-center ga-1 mt-1">
                        <v-btn
                          v-if="canStockIn"
                          size="x-small"
                          variant="tonal"
                          color="success"
                          rounded="lg"
                          prepend-icon="mdi-package-variant-plus"
                          @click="openStockDialog(item, 'stock_in')"
                        >
                          {{ $t('spare_part_mode_stock_in') }}
                        </v-btn>
                        <v-btn
                          v-if="canStockOut"
                          size="x-small"
                          variant="tonal"
                          color="#2563EB"
                          rounded="lg"
                          prepend-icon="mdi-export"
                          :disabled="Number(item.current_stock || 0) <= 0"
                          @click="openStockDialog(item, 'stock_out')"
                        >
                          {{ $t('spare_part_mode_stock_out') }}
                        </v-btn>
                        <v-btn
                          size="x-small"
                          variant="tonal"
                          color="#2563EB"
                          rounded="lg"
                          prepend-icon="mdi-history"
                          @click="openHistoryDialog(item, null)"
                        >
                          {{ $t('spare_part_history') }}
                        </v-btn>
                      </div>
                    </div>
                  </v-col>
                </v-row>
              </div>
            </template>

            <template #[`footer.reference`]="{ items }">
              <div class="erp-tfoot-summary-tag">
                <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                <span class="erp-tfoot-summary-tag__count">{{ items.length }}</span>
              </div>
            </template>

            <template #[`footer.current_stock`]="{ items }">
              <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(sumCatalogUnits(items)) }}</span>
              </div>
            </template>

            <template #[`footer.stock_value`]="{ items }">
              <div class="erp-tfoot-metric erp-tfoot-metric--money">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(sumCatalogValue(items)) }}</span>
                <span class="erp-tfoot-metric__unit">{{ main.currency }}</span>
              </div>
            </template>

            <template #no-data="{ hasFilters, clearFilters }">
              <div class="pa-6 text-center">
                <v-icon size="42" color="#2563EB" class="mb-2">mdi-tools</v-icon>
                <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                  {{ $t('spare_part_no_parts') }}
                </div>
                <div class="text-caption text-medium-emphasis mb-3">
                  {{ $t('spare_part_no_parts_desc') }}
                </div>
                <v-btn
                  v-if="hasFilters"
                  variant="tonal"
                  color="warning"
                  rounded="lg"
                  size="small"
                  prepend-icon="mdi-filter-off"
                  @click="clearFilters"
                >
                  {{ $t('clear_filters') }}
                </v-btn>
                <v-btn
                  v-else-if="canCreate"
                  variant="flat"
                  color="#2563EB"
                  rounded="lg"
                  size="small"
                  class="text-white font-weight-bold"
                  prepend-icon="mdi-plus"
                  @click="openPartDialog(null)"
                >
                  {{ $t('spare_part_add_btn') }}
                </v-btn>
              </div>
            </template>
          </SpareDataTable>
        </div>

        <!-- ==================== TAB 2: STOCK MOVEMENTS JOURNAL ==================== -->
        <div v-else-if="activeTab === 'movements'">
          <div class="sp-filter-panel rounded-xl border pa-3 mb-4 bg-surface">
            <v-row dense align="center">
              <v-col cols="12" sm="6" md="3">
                <v-select
                  v-model="movementFilters.type"
                  :items="movementTypeFilterOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('spare_part_movement_type')"
                  prepend-inner-icon="mdi-swap-vertical"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details
                ></v-select>
              </v-col>

              <v-col cols="12" sm="6" md="3">
                <v-autocomplete
                  v-model="movementFilters.section_id"
                  :items="sectionOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('section')"
                  prepend-inner-icon="mdi-sitemap-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  hide-details
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="12" md="6">
                <v-menu
                  v-model="movementDateMenu"
                  :close-on-content-click="false"
                  location="bottom start"
                  offset="6"
                  :z-index="2600"
                >
                  <template #activator="{ props: menuProps }">
                    <v-text-field
                      v-bind="menuProps"
                      :model-value="movementDateRangeDisplay"
                      :label="$t('date_range')"
                      :placeholder="$t('select_date_range')"
                      prepend-inner-icon="mdi-calendar-range"
                      variant="outlined"
                      rounded
                      density="compact"
                      color="#2563EB"
                      readonly
                      clearable
                      hide-details
                      class="sp-date-range-field"
                      @click:clear.stop="clearMovementDateRange"
                    >
                      <template v-if="movementDateDaysCount > 0" #append-inner>
                        <v-chip
                          size="x-small"
                          color="#2563EB"
                          variant="tonal"
                          class="font-weight-bold fnm-currency-num me-1 flex-shrink-0"
                        >
                          {{ activeMovementDatePreset ? $t(activeMovementDatePreset) : `${movementDateDaysCount}d` }}
                        </v-chip>
                      </template>
                    </v-text-field>
                  </template>

                  <v-card class="sp-datepicker-menu-card rounded-xl border pa-3" elevation="12">
                    <div class="d-flex align-center justify-space-between ga-2 mb-2 px-1">
                      <div class="d-flex align-center ga-2">
                        <v-icon size="16" color="#2563EB">mdi-calendar-range</v-icon>
                        <span class="text-caption font-weight-bold text-high-emphasis">{{ $t('date_range') }}</span>
                      </div>
                      <v-chip size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                        {{ movementDateDaysCount > 0 ? `${movementDateDaysCount} ${$t('days_selected')}` : $t('all_dates') }}
                      </v-chip>
                    </div>

                    <div class="mb-2 d-flex justify-center sp-date-presets-wrap">
                      <SegmentedPillToggle
                        :model-value="activeMovementDatePreset"
                        :items="movementDatePresetOptions"
                        color="#2563EB"
                        size="x-small"
                        block
                        @update:model-value="applyMovementDatePreset"
                      />
                    </div>

                    <DatePicker
                      v-model.range="movementDateRangeVC"
                      :is-dark="main.is_dark"
                      :locale="main.lang?.short || 'en'"
                      mode="date"
                      color="blue"
                      :max-date="new Date()"
                      :columns="$vuetify.display.smAndUp ? 2 : 1"
                      expanded
                      borderless
                    />

                    <v-divider class="my-2" color="#2563EB"></v-divider>

                    <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                      <div class="d-flex align-center ga-1 flex-wrap text-caption">
                        <template v-if="movementFilters.date_start || movementFilters.date_end">
                          <v-chip size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                            <v-icon start size="12">mdi-calendar-start</v-icon>
                            {{ main.formateDate(movementFilters.date_start || movementFilters.date_end) }}
                          </v-chip>
                          <v-icon size="12" color="grey">mdi-arrow-right</v-icon>
                          <v-chip size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                            <v-icon start size="12">mdi-calendar-end</v-icon>
                            {{ main.formateDate(movementFilters.date_end || movementFilters.date_start) }}
                          </v-chip>
                        </template>
                        <span v-else class="text-caption text-medium-emphasis">{{ $t('all_dates') }}</span>
                      </div>

                      <div class="d-flex align-center ga-1">
                        <v-btn
                          v-if="movementFilters.date_start || movementFilters.date_end"
                          variant="tonal"
                          color="warning"
                          size="x-small"
                          rounded="lg"
                          prepend-icon="mdi-filter-off"
                          @click="clearMovementDateRange"
                        >
                          {{ $t('clear') }}
                        </v-btn>
                        <v-btn
                          variant="flat"
                          color="#2563EB"
                          size="x-small"
                          rounded="lg"
                          class="text-white font-weight-bold"
                          prepend-icon="mdi-check"
                          @click="movementDateMenu = false"
                        >
                          {{ $t('done') }}
                        </v-btn>
                      </div>
                    </div>
                  </v-card>
                </v-menu>
              </v-col>
            </v-row>
          </div>

          <SpareDataTable
            table-key="spare_parts_movements"
            :items="externallyFilteredMovements"
            :headers="movementHeaders"
            :loading="spareStore.loadingMovements"
            color="#2563EB"
            :title="$t('spare_parts_movements_journal')"
            :subtitle="$t('spare_parts_management')"
            icon="mdi-swap-vertical-bold"
            selectable
            expandable
            show-footer
            :row-class="getMovementRowClass"
            v-model:selected="selectedMovementIds"
            v-model:search="movementFilters.search"
            :search-placeholder="$t('spare_part_search_movements')"
            :total-records-count="spareStore.movements.length"
            :external-filter-count="externalMovementFilterCount"
            :get-column-value="getMovementColumnValue"
            :get-sort-value="getMovementSortValue"
            :get-export-value="getMovementExportValue"
            :get-search-text="getMovementSearchText"
            :actions-width="movementActionsWidth"
            export-filename="spare_parts_movements"
            :items-per-page="15"
            empty-icon="mdi-swap-vertical-bold"
            :empty-title="$t('spare_part_no_movements')"
            @clear-filters="clearMovementFilters"
          >
            <template #toolbar-left-extra>
              <div class="erp-invoice-spotlight" role="group" :aria-label="$t('invoice_state')">
                <button
                  type="button"
                  class="erp-invoice-spotlight-btn"
                  :class="{ 'erp-invoice-spotlight-btn--active': movementFilters.invoiceStatusFilter === 'all' }"
                  :aria-pressed="movementFilters.invoiceStatusFilter === 'all'"
                  @click="movementFilters.invoiceStatusFilter = 'all'"
                >
                  <span>{{ $t('all') }}</span>
                  <span class="opacity-75 fnm-currency-num">{{ movementSpotlightCounts.total }}</span>
                </button>
                <button
                  type="button"
                  class="erp-invoice-spotlight-btn erp-invoice-spotlight-btn--invoiced"
                  :class="{ 'erp-invoice-spotlight-btn--active': movementFilters.invoiceStatusFilter === 'invoiced' }"
                  :aria-pressed="movementFilters.invoiceStatusFilter === 'invoiced'"
                  @click="movementFilters.invoiceStatusFilter = movementFilters.invoiceStatusFilter === 'invoiced' ? 'all' : 'invoiced'"
                >
                  <v-icon size="13" :color="movementFilters.invoiceStatusFilter === 'invoiced' ? '#059669' : '#2563EB'">mdi-check-decagram</v-icon>
                  <span>{{ $t('invoiced') }}</span>
                  <span class="opacity-75 fnm-currency-num">{{ movementSpotlightCounts.invoiced }}</span>
                </button>
                <button
                  type="button"
                  class="erp-invoice-spotlight-btn"
                  :class="{ 'erp-invoice-spotlight-btn--active': movementFilters.invoiceStatusFilter === 'not_invoiced' }"
                  :aria-pressed="movementFilters.invoiceStatusFilter === 'not_invoiced'"
                  @click="movementFilters.invoiceStatusFilter = movementFilters.invoiceStatusFilter === 'not_invoiced' ? 'all' : 'not_invoiced'"
                >
                  <v-icon size="13">mdi-clock-outline</v-icon>
                  <span>{{ $t('not_invoiced') }}</span>
                  <span class="opacity-75 fnm-currency-num">{{ movementSpotlightCounts.notInvoiced }}</span>
                </button>
              </div>
            </template>

            <template #bulk-actions="{ selected, selectedItems }">
              <v-btn
                v-if="canCreateSupplierInvoice && selected.length > 0"
                variant="flat"
                color="#E65100"
                rounded="lg"
                size="small"
                class="text-white font-weight-bold text-none flex-shrink-0"
                style="white-space: nowrap;"
                prepend-icon="mdi-file-document-plus-outline"
                :disabled="eligibleSupplierMovementsCount(selectedItems) === 0"
                @click="openInvoiceDialog('movements', 'supplier', selectedItems)"
              >
                {{ $t('sp_invoice_bulk_supplier_btn') }}
                <v-badge
                  :content="eligibleSupplierMovementsCount(selectedItems)"
                  color="white"
                  inline
                  class="ml-1"
                ></v-badge>
              </v-btn>

              <v-btn
                v-if="canCreateClientInvoice && selected.length > 0"
                variant="flat"
                color="#00838F"
                rounded="lg"
                size="small"
                class="text-white font-weight-bold text-none flex-shrink-0"
                style="white-space: nowrap;"
                prepend-icon="mdi-receipt-text-plus-outline"
                :disabled="eligibleClientMovementsCount(selectedItems) === 0"
                @click="openInvoiceDialog('movements', 'client', selectedItems)"
              >
                {{ $t('sp_invoice_bulk_client_btn') }}
                <v-badge
                  :content="eligibleClientMovementsCount(selectedItems)"
                  color="white"
                  inline
                  class="ml-1"
                ></v-badge>
              </v-btn>
            </template>

            <template #fullscreen-kpis="{ filteredItems, selected }">
              <v-chip size="small" variant="tonal" color="success" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-package-variant-plus</v-icon>
                {{ $t('spare_part_movement_stock_in') }}: {{ countMovementsByType(filteredItems, 'stock_in') }}
              </v-chip>
              <v-chip size="small" variant="tonal" color="#2563EB" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-export</v-icon>
                {{ $t('spare_part_movement_stock_out') }}: {{ countMovementsByType(filteredItems, 'stock_out') }}
              </v-chip>
              <v-chip size="small" variant="tonal" color="#2563EB" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-cash-multiple</v-icon>
                {{ main.formatDisplayNumber(sumMovementCost(filteredItems)) }} {{ main.currency }}
              </v-chip>
              <v-chip
                v-if="selected.length > 0"
                size="small"
                variant="flat"
                color="#2563EB"
                class="text-white font-weight-bold fnm-currency-num"
              >
                {{ selected.length }} {{ $t('selected') }}
              </v-chip>
            </template>

            <template #[`item.date`]="{ item }">
              <span class="fnm-currency-num font-weight-medium text-high-emphasis">
                {{ main.formateDate(item.date) }}
              </span>
            </template>

            <template #[`item.reference`]="{ item }">
              <v-chip size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                {{ item.reference }}
              </v-chip>
            </template>

            <template #[`item.type`]="{ item }">
              <v-chip size="x-small" :color="movementColor(item.type)" variant="flat" class="font-weight-bold">
                <v-icon start size="12">{{ movementIcon(item.type) }}</v-icon>
                {{ $t(`spare_part_movement_${item.type || 'stock_out'}`) }}
              </v-chip>
            </template>

            <template #[`item.spare_part`]="{ item }">
              <div class="py-1 text-start">
                <div class="font-weight-bold text-high-emphasis text-truncate">
                  {{ item.spare_part?.reference || '' }} — {{ item.spare_part?.name || `#${item.spare_part_id}` }}
                </div>
                <div v-if="item.spare_part?.bin_location" class="text-caption text-medium-emphasis fnm-currency-num text-truncate">
                  {{ item.spare_part.bin_location }}
                </div>
              </div>
            </template>

            <template #[`item.quantity_delta`]="{ item }">
              <div class="d-flex flex-column align-end">
                <span
                  class="font-weight-black fnm-currency-num"
                  :class="Number(item.quantity_delta) >= 0 ? 'text-success' : 'text-error'"
                >
                  {{ Number(item.quantity_delta) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(item.quantity_delta) }}
                  {{ item.spare_part?.unit || 'pcs' }}
                </span>
                <span class="text-caption text-medium-emphasis fnm-currency-num">
                  {{ main.formatDisplayNumber(item.stock_before) }} → {{ main.formatDisplayNumber(item.stock_after) }}
                </span>
              </div>
            </template>

            <template #[`item.context`]="{ item }">
              <div class="text-caption text-start">
                <div v-if="item.recipient_name || item.workforce?.full_name" class="font-weight-bold text-high-emphasis text-truncate">
                  <v-icon size="12" color="#2563EB" class="mr-1">mdi-account-hard-hat-outline</v-icon>
                  {{ item.recipient_name || item.workforce?.full_name }}
                </div>
                <div v-else-if="item.supplier?.name" class="font-weight-bold text-high-emphasis text-truncate">
                  <v-icon size="12" color="success" class="mr-1">mdi-truck-delivery-outline</v-icon>
                  {{ item.supplier.name }}
                </div>
                <div v-if="item.section?.name || item.machine_name" class="text-medium-emphasis text-truncate">
                  {{ [item.section?.name, item.machine_name].filter(Boolean).join(' • ') }}
                </div>
                <div v-if="item.work_order_ref" class="text-medium-emphasis fnm-currency-num text-truncate">
                  OT: {{ item.work_order_ref }}
                </div>
                <div v-if="item.reason" class="text-medium-emphasis text-truncate">
                  {{ item.reason }}
                </div>
              </div>
            </template>

            <template #[`item.total_cost`]="{ item }">
              <span class="fnm-currency-num font-weight-bold text-high-emphasis">
                {{ main.formatDisplayNumber(item.total_cost) }} {{ main.currency }}
              </span>
            </template>

            <template #[`item.invoice_status`]="{ item }">
              <div class="d-flex flex-wrap align-center justify-center ga-1 py-1">
                <v-tooltip
                  v-if="item.supplier_invoice_id || item.supplier_invoice"
                  :text="$t('sp_invoice_click_to_view')"
                  location="top"
                >
                  <template #activator="{ props }">
                    <v-chip
                      v-bind="props"
                      size="x-small"
                      color="#E65100"
                      variant="tonal"
                      class="erp-invoiced-chip erp-invoiced-chip--supplier font-weight-bold fnm-currency-num cursor-pointer"
                      @click.stop="navigateToInvoice('supplier', item.supplier_invoice_id || item.supplier_invoice?.id)"
                    >
                      <template #prepend>
                        <span class="erp-invoiced-dot mr-1"></span>
                        <v-icon size="12" class="mr-1">mdi-truck-delivery-outline</v-icon>
                      </template>
                      {{ formatInvoiceBadge(item.supplier_invoice, item.supplier_invoice_id) }}
                    </v-chip>
                  </template>
                </v-tooltip>

                <v-tooltip
                  v-if="item.client_invoice_id || item.client_invoice"
                  :text="$t('sp_invoice_click_to_view')"
                  location="top"
                >
                  <template #activator="{ props }">
                    <v-chip
                      v-bind="props"
                      size="x-small"
                      color="#00838F"
                      variant="tonal"
                      class="erp-invoiced-chip erp-invoiced-chip--client font-weight-bold fnm-currency-num cursor-pointer"
                      @click.stop="navigateToInvoice('client', item.client_invoice_id || item.client_invoice?.id)"
                    >
                      <template #prepend>
                        <span class="erp-invoiced-dot mr-1"></span>
                        <v-icon size="12" class="mr-1">mdi-account-group-outline</v-icon>
                      </template>
                      {{ formatInvoiceBadge(item.client_invoice, item.client_invoice_id) }}
                    </v-chip>
                  </template>
                </v-tooltip>

                <v-chip
                  v-if="!item.supplier_invoice_id && !item.supplier_invoice && !item.client_invoice_id && !item.client_invoice"
                  size="x-small"
                  color="on-surface-variant"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  {{ $t('not_invoiced') }}
                </v-chip>
              </div>
            </template>

            <template #[`item.actions`]="{ item }">
              <div class="sp-actions-wrapper d-inline-flex align-center justify-center ga-1">
                <v-tooltip :text="$t('spare_part_history')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#2563EB"
                      @click.stop="openPartHistoryFromMovement(item)"
                    >
                      <v-icon size="15">mdi-history</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('spare_part_print_voucher')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#2563EB"
                      @click.stop="openPrintableMovement(item)"
                    >
                      <v-icon size="15">mdi-printer-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip
                  v-if="canViewSupplierInvoice && getMovementInvoiceIds(item, 'supplier').length > 0"
                  :text="$t('view_supplier_invoice')"
                  location="top"
                >
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#E65100"
                      @click.stop="navigateToInvoice('supplier', getMovementInvoiceIds(item, 'supplier'))"
                    >
                      <v-icon size="15">mdi-file-document-check-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip
                  v-if="canViewClientInvoice && getMovementInvoiceIds(item, 'client').length > 0"
                  :text="$t('view_client_invoice')"
                  location="top"
                >
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#00838F"
                      @click.stop="navigateToInvoice('client', getMovementInvoiceIds(item, 'client'))"
                    >
                      <v-icon size="15">mdi-receipt-text-check-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>

            <template #expanded-row="{ item }">
              <div class="sp-expand-card rounded-xl border pa-3 pa-sm-4 bg-surface">
                <v-row dense>
                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="15" color="#2563EB" class="mr-1">mdi-swap-vertical-bold</v-icon>
                      {{ $t('spare_part_bon_movement_details') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_stock_before') }}:</span>
                        <span class="font-weight-semibold fnm-currency-num text-high-emphasis">
                          {{ main.formatDisplayNumber(item.stock_before) }} {{ item.spare_part?.unit || 'pcs' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_movement_delta') }}:</span>
                        <span
                          class="font-weight-bold fnm-currency-num"
                          :class="Number(item.quantity_delta) >= 0 ? 'text-success' : 'text-error'"
                        >
                          {{ Number(item.quantity_delta) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(item.quantity_delta) }} {{ item.spare_part?.unit || 'pcs' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_stock_after') }}:</span>
                        <span class="font-weight-black fnm-currency-num text-high-emphasis">
                          {{ main.formatDisplayNumber(item.stock_after) }} {{ item.spare_part?.unit || 'pcs' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_unit_cost') }}:</span>
                        <span class="font-weight-semibold fnm-currency-num text-high-emphasis">
                          {{ main.formatDisplayNumber(item.unit_cost) }} {{ main.currency }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_movement_value') }}:</span>
                        <span class="font-weight-black fnm-currency-num text-success">
                          {{ main.formatDisplayNumber(item.total_cost) }} {{ main.currency }}
                        </span>
                      </div>
                    </div>
                  </v-col>

                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="15" color="#2563EB" class="mr-1">mdi-account-hard-hat-outline</v-icon>
                      {{ $t('spare_part_assignment_reason') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div v-if="item.type === 'stock_in'" class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('supplier') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ item.supplier?.name || '—' }}</span>
                      </div>
                      <template v-else>
                        <div class="d-flex justify-space-between ga-2">
                          <span class="text-medium-emphasis">{{ $t('spare_part_technician') }}:</span>
                          <span class="font-weight-semibold text-high-emphasis">
                            {{ item.recipient_name || item.workforce?.full_name || '—' }}
                          </span>
                        </div>
                        <div class="d-flex justify-space-between ga-2">
                          <span class="text-medium-emphasis">{{ $t('section') }}:</span>
                          <span class="font-weight-semibold text-high-emphasis">{{ item.section?.name || '—' }}</span>
                        </div>
                        <div class="d-flex justify-space-between ga-2">
                          <span class="text-medium-emphasis">{{ $t('spare_part_machine_equipment') }}:</span>
                          <span class="font-weight-semibold text-high-emphasis">{{ item.machine_name || '—' }}</span>
                        </div>
                        <div class="d-flex justify-space-between ga-2">
                          <span class="text-medium-emphasis">{{ $t('spare_part_work_order_ref') }}:</span>
                          <span class="font-weight-bold fnm-currency-num" style="color: #2563EB;">
                            {{ item.work_order_ref || '—' }}
                          </span>
                        </div>
                      </template>
                    </div>
                  </v-col>

                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="15" color="#2563EB" class="mr-1">mdi-text-box-outline</v-icon>
                      {{ $t('spare_part_reason') }} &amp; {{ $t('notes') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('created_by') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ item.creator?.name || '—' }}</span>
                      </div>
                      <div class="pa-2 rounded-lg border text-high-emphasis" style="white-space: normal;">
                        <div><strong>{{ $t('spare_part_reason') }}:</strong> {{ item.reason || '—' }}</div>
                        <div v-if="item.notes" class="mt-1 text-medium-emphasis">{{ item.notes }}</div>
                      </div>
                      <div class="d-flex flex-wrap align-center ga-1 mt-1">
                        <v-btn
                          size="x-small"
                          variant="tonal"
                          color="#2563EB"
                          rounded="lg"
                          prepend-icon="mdi-printer-outline"
                          @click="openPrintableMovement(item)"
                        >
                          {{ $t('spare_part_print_voucher') }}
                        </v-btn>
                      </div>
                    </div>
                  </v-col>
                </v-row>
              </div>
            </template>

            <template #[`footer.reference`]="{ items }">
              <div class="erp-tfoot-summary-tag">
                <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                <span class="erp-tfoot-summary-tag__count">{{ items.length }}</span>
              </div>
            </template>

            <template #[`footer.quantity_delta`]="{ items }">
              <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ formatSignedDelta(sumMovementDelta(items)) }}</span>
              </div>
            </template>

            <template #[`footer.total_cost`]="{ items }">
              <div class="erp-tfoot-metric erp-tfoot-metric--money">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(sumMovementCost(items)) }}</span>
                <span class="erp-tfoot-metric__unit">{{ main.currency }}</span>
              </div>
            </template>
          </SpareDataTable>
        </div>

        <!-- ==================== TAB 3: CATEGORIES & LOCATIONS ==================== -->
        <div v-else>
          <v-row class="ga-0">
            <!-- Categories Table -->
            <v-col cols="12" lg="7" class="pr-lg-3 mb-4 mb-lg-0">
              <v-card class="rounded-xl border bg-surface" elevation="0">
                <div class="pa-4 border-b d-flex flex-wrap align-center justify-space-between ga-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon color="#2563EB">mdi-shape-outline</v-icon>
                    <span class="text-subtitle-1 font-weight-bold text-high-emphasis">
                      {{ $t('spare_part_categories_title') }}
                    </span>
                  </div>
                  <v-chip size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                    {{ spareStore.categories.length }} {{ $t('records') }}
                  </v-chip>
                </div>

                <div class="pa-3">
                  <SpareDataTable
                    table-key="spare_parts_categories"
                    :items="spareStore.categories"
                    :headers="categoryHeaders"
                    :loading="spareStore.loadingCategories"
                    color="#2563EB"
                    :title="$t('spare_part_categories_title')"
                    :subtitle="$t('spare_parts_categories_locations')"
                    icon="mdi-shape-outline"
                    selectable
                    :expandable="false"
                    show-footer
                    v-model:selected="selectedCategoryIds"
                    v-model:search="categorySearch"
                    :search-placeholder="$t('search')"
                    :get-column-value="getCategoryColumnValue"
                    :get-sort-value="getCategorySortValue"
                    :get-export-value="getCategoryExportValue"
                    :get-search-text="getCategorySearchText"
                    :actions-width="categoryActionsWidth"
                    export-filename="spare_part_categories"
                    :items-per-page="15"
                    empty-icon="mdi-shape-outline"
                  >
                    <template #bulk-actions="{ selected, selectedItems }">
                      <v-btn
                        v-if="canDelete && selected.length > 0"
                        variant="tonal"
                        color="error"
                        rounded="lg"
                        size="small"
                        class="font-weight-bold text-none flex-shrink-0"
                        style="white-space: nowrap;"
                        prepend-icon="mdi-delete"
                        :disabled="spareStore.loadingCategories || deleting"
                        @click="confirmBulkDeleteCategories(selectedItems)"
                      >
                        {{ $t('delete_selected') }} ({{ selected.length }})
                      </v-btn>
                    </template>

                    <template #fullscreen-kpis="{ filteredItems, selected }">
                      <v-chip size="small" variant="tonal" color="#2563EB" class="font-weight-bold fnm-currency-num">
                        <v-icon start size="14">mdi-tools</v-icon>
                        {{ sumCategoryPartsCount(filteredItems) }} SKUs
                      </v-chip>
                      <v-chip
                        v-if="selected.length > 0"
                        size="small"
                        variant="flat"
                        color="#2563EB"
                        class="text-white font-weight-bold fnm-currency-num"
                      >
                        {{ selected.length }} {{ $t('selected') }}
                      </v-chip>
                    </template>

                    <template #[`item.name`]="{ item }">
                      <div class="d-flex align-center ga-2 py-1 text-start">
                        <div
                          class="sp-cat-icon-box"
                          :style="{ backgroundColor: hexToRgba(item.color || '#2563EB', 0.14), color: item.color || '#2563EB' }"
                        >
                          <v-icon size="16">{{ item.icon || 'mdi-cog-outline' }}</v-icon>
                        </div>
                        <div class="min-w-0">
                          <div class="font-weight-bold text-high-emphasis text-truncate">{{ localizedCategoryName(item) }}</div>
                          <div v-if="item.description" class="text-caption text-medium-emphasis text-truncate" style="max-width: 210px;">
                            {{ item.description }}
                          </div>
                        </div>
                      </div>
                    </template>

                    <template #[`item.code`]="{ item }">
                      <v-chip v-if="item.code" size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                        {{ item.code }}
                      </v-chip>
                      <span v-else class="text-caption text-medium-emphasis">—</span>
                    </template>

                    <template #[`item.parts_count`]="{ item }">
                      <v-chip
                        size="small"
                        color="#2563EB"
                        variant="tonal"
                        class="font-weight-bold fnm-currency-num cursor-pointer"
                        @click.stop="filterCatalogByCategory(item.id)"
                      >
                        {{ item.parts_count ?? countPartsForCategory(item.id) }}
                      </v-chip>
                    </template>

                    <template #[`item.actions`]="{ item }">
                      <div class="sp-actions-wrapper d-inline-flex align-center justify-center ga-1">
                        <v-tooltip v-if="canEdit" :text="$t('edit')" location="top">
                          <template #activator="{ props }">
                            <v-btn
                              v-bind="props"
                              icon
                              size="28"
                              variant="tonal"
                              color="#2563EB"
                              @click.stop="openCategoryDialog(item)"
                            >
                              <v-icon size="15">mdi-pencil</v-icon>
                            </v-btn>
                          </template>
                        </v-tooltip>
                        <v-tooltip v-if="canDelete" :text="$t('delete')" location="top">
                          <template #activator="{ props }">
                            <v-btn
                              v-bind="props"
                              icon
                              size="28"
                              variant="tonal"
                              color="error"
                              @click.stop="confirmDeleteCategory(item)"
                            >
                              <v-icon size="15">mdi-delete-outline</v-icon>
                            </v-btn>
                          </template>
                        </v-tooltip>
                      </div>
                    </template>

                    <template #[`footer.name`]="{ items }">
                      <div class="erp-tfoot-summary-tag">
                        <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                        <span class="erp-tfoot-summary-tag__count">{{ items.length }}</span>
                      </div>
                    </template>

                    <template #[`footer.parts_count`]="{ items }">
                      <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                        <span class="erp-tfoot-metric__sig">Σ</span>
                        <span class="erp-tfoot-metric__val">{{ sumCategoryPartsCount(items) }}</span>
                        <span class="erp-tfoot-metric__unit">SKUs</span>
                      </div>
                    </template>
                  </SpareDataTable>
                </div>
              </v-card>
            </v-col>

            <!-- Warehouses & Bin Locations Map -->
            <v-col cols="12" lg="5" class="pl-lg-2">
              <v-card class="rounded-xl border bg-surface" elevation="0">
                <div class="pa-4 border-b d-flex align-center justify-space-between ga-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon color="#2563EB">mdi-map-marker-multiple-outline</v-icon>
                    <span class="text-subtitle-1 font-weight-bold text-high-emphasis">
                      {{ $t('spare_part_locations_map') }}
                    </span>
                  </div>
                  <v-chip size="x-small" color="#2563EB" variant="tonal" class="font-weight-bold fnm-currency-num">
                    {{ locationSummaries.length }}
                  </v-chip>
                </div>

                <div class="pa-3">
                  <template v-if="spareStore.loading && !spareStore.hasLoadedParts">
                    <div
                      v-for="l in 3"
                      :key="'loc-skel-' + l"
                      class="sp-location-card rounded-xl border pa-3 mb-3"
                    >
                      <div class="d-flex align-center justify-space-between ga-2 mb-2">
                        <div class="d-flex align-center ga-2 flex-grow-1 min-w-0">
                          <div class="skel-bone flex-shrink-0" style="width: 18px; height: 18px; border-radius: 5px;"></div>
                          <div class="skel-bone" style="width: 54%; height: 14px;"></div>
                        </div>
                        <div class="skel-bone skel-pill flex-shrink-0" style="width: 86px; height: 20px;"></div>
                      </div>
                      <div class="d-flex flex-wrap align-center ga-2 mb-2">
                        <div class="skel-bone skel-pill" style="width: 68px; height: 20px;"></div>
                        <div class="skel-bone skel-pill" style="width: 84px; height: 20px;"></div>
                      </div>
                      <div class="d-flex flex-wrap ga-1">
                        <div class="skel-bone skel-pill" style="width: 60px; height: 20px;"></div>
                        <div class="skel-bone skel-pill" style="width: 72px; height: 20px;"></div>
                      </div>
                    </div>
                  </template>

                  <div v-else-if="locationSummaries.length === 0" class="pa-6 text-center text-medium-emphasis">
                    {{ $t('no_data') }}
                  </div>

                  <div
                    v-else
                    v-for="loc in locationSummaries"
                    :key="loc.key"
                    class="sp-location-card rounded-xl border pa-3 mb-3 cursor-pointer"
                    @click="filterCatalogByLocation(loc)"
                  >
                    <div class="d-flex align-center justify-space-between ga-2 mb-2">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="18" :color="loc.isUnassigned ? 'warning' : '#2563EB'">
                          {{ loc.isUnassigned ? 'mdi-help-circle-outline' : 'mdi-warehouse' }}
                        </v-icon>
                        <span class="font-weight-bold text-high-emphasis text-truncate">{{ loc.warehouseName }}</span>
                      </div>
                      <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold fnm-currency-num">
                        {{ main.formatDisplayNumber(loc.totalValue) }} {{ main.currency }}
                      </v-chip>
                    </div>

                    <div class="d-flex flex-wrap align-center ga-2 mb-2">
                      <v-chip size="x-small" color="#2563EB" variant="tonal" class="fnm-currency-num">
                        {{ loc.skuCount }} SKUs
                      </v-chip>
                      <v-chip size="x-small" color="on-surface-variant" variant="tonal" class="fnm-currency-num">
                        {{ main.formatDisplayNumber(loc.totalUnits) }} {{ $t('spare_part_total_units') }}
                      </v-chip>
                      <v-chip v-if="loc.alertCount > 0" size="x-small" color="warning" variant="flat" class="font-weight-bold fnm-currency-num">
                        {{ loc.alertCount }} {{ $t('spare_part_alerts_short') }}
                      </v-chip>
                    </div>

                    <div v-if="loc.bins.length > 0" class="d-flex flex-wrap ga-1">
                      <v-chip
                        v-for="bin in loc.bins"
                        :key="bin"
                        size="x-small"
                        variant="outlined"
                        color="#2563EB"
                        class="fnm-currency-num"
                      >
                        {{ bin }}
                      </v-chip>
                    </div>
                  </div>
                </div>
              </v-card>
            </v-col>
          </v-row>
        </div>
      </v-card-text>
    </v-card>

    <!-- Part Add/Edit Dialog -->
    <SparePartFormDialog
      v-model="partDialog"
      :part="editingPart"
      :categories="spareStore.categories"
      :suppliers="supplierStore.list"
      :warehouses="sparePartsWarehouses"
      @saved="onPartSaved"
      @category-created="onInlineCategoryCreated"
    />

    <!-- Stock-In / Stock-Out / Return / Adjustment Dialog -->
    <SparePartStockDialog
      v-model="stockDialog"
      :part="stockDialogPart"
      :initial-mode="stockDialogMode"
      :parts-list="spareStore.list"
      @completed="onMovementCompleted"
    />

    <!-- History & Printable Bon de Sortie Dialog -->
    <SparePartHistoryDialog
      v-model="historyDialog"
      :part="historyDialogPart"
      :initial-movement="historyInitialMovement"
      @open-stock-dialog="onOpenStockFromHistory"
    />

    <!-- Supplier / Client Invoice Creation Dialog -->
    <SparePartInvoiceDialog
      v-model="invoiceDialog"
      :source-mode="invoiceSourceMode"
      :selected-records="invoiceSelectedRecords"
      :initial-kind="invoiceInitialKind"
      @created="onInvoiceCreated"
    />

    <!-- Category Add/Edit Dialog -->
    <v-dialog v-model="categoryDialog" max-width="560" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden bg-surface" elevation="12">
        <div class="sp-hero px-5 py-4 text-white d-flex align-center justify-space-between">
          <div class="d-flex align-center ga-3">
            <div class="sp-dialog-hero-icon">
              <v-icon size="22" color="white">mdi-shape-outline</v-icon>
            </div>
            <div class="text-subtitle-1 font-weight-bold">
              {{ editingCategory ? $t('spare_part_edit_category') : $t('spare_part_add_category') }}
            </div>
          </div>
          <v-btn icon variant="text" color="white" size="small" @click="categoryDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>

        <v-divider></v-divider>

        <v-card-text class="pa-4 pa-sm-5">
          <v-alert v-if="catFormError" type="error" variant="tonal" density="compact" rounded="lg" class="mb-3">
            {{ catFormError }}
          </v-alert>

          <v-row dense>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="categoryForm.name_fr"
                :label="$t('name_fr') + ' *'"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="categoryForm.name_en"
                :label="$t('name_en')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="categoryForm.name_es"
                :label="$t('name_es')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="categoryForm.code"
                :label="$t('spare_part_category_code')"
                placeholder="ROUL, FILT..."
                prepend-inner-icon="mdi-identifier"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-select
                v-model="categoryForm.icon"
                :items="categoryIconOptions"
                item-title="title"
                item-value="value"
                :label="$t('spare_part_category_icon')"
                prepend-inner-icon="mdi-emoticon-outline"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              >
                <template #item="{ props, item }">
                  <v-list-item v-bind="props" :title="item.raw.title">
                    <template #prepend>
                      <v-icon :color="categoryForm.color || '#2563EB'" class="mr-2">{{ item.raw.value }}</v-icon>
                    </template>
                  </v-list-item>
                </template>
              </v-select>
            </v-col>
            <v-col cols="12" sm="6" class="d-flex align-center ga-2 mb-2">
              <span class="text-caption text-medium-emphasis">{{ $t('color') }}:</span>
              <button
                v-for="sw in categorySwatches"
                :key="sw"
                type="button"
                class="sp-color-swatch"
                :class="{ 'is-selected': categoryForm.color === sw }"
                :style="{ backgroundColor: sw }"
                @click="categoryForm.color = sw"
              ></button>
            </v-col>
            <v-col cols="12">
              <v-textarea
                v-model="categoryForm.description"
                :label="$t('description')"
                prepend-inner-icon="mdi-text-box-outline"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                rows="2"
                auto-grow
                hide-details="auto"
              ></v-textarea>
            </v-col>
          </v-row>
        </v-card-text>

        <v-divider></v-divider>

        <v-card-actions class="pa-4 px-5 d-flex justify-end ga-3">
          <v-btn variant="tonal" color="red-lighten-1" rounded="lg" @click="categoryDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#2563EB"
            variant="flat"
            rounded="lg"
            class="text-white font-weight-bold"
            :loading="savingCategory"
            prepend-icon="mdi-content-save"
            @click="saveCategory"
          >
            {{ $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Confirmation Dialog (Single & Bulk) -->
    <v-dialog v-model="deleteDialog" max-width="480">
      <v-card class="rounded-xl bg-surface" elevation="12">
        <div class="pa-5 pb-3 d-flex align-center ga-3">
          <div class="sp-delete-icon">
            <v-icon size="24" color="error">mdi-alert-circle-outline</v-icon>
          </div>
          <div>
            <div class="text-h6 font-weight-bold text-high-emphasis">{{ $t('confirm_delete') }}</div>
            <div class="text-caption text-medium-emphasis">{{ $t('cannot_be_undone') }}</div>
          </div>
        </div>
        <v-divider></v-divider>
        <v-card-text class="pa-5 text-body-2 text-high-emphasis">
          <template v-if="deleteBulk">
            {{ $t('confirm_bulk_delete_message', { count: deleteTargets.length }) }}
            <div class="mt-3 d-flex flex-wrap ga-1">
              <v-chip
                v-for="item in deleteTargets.slice(0, 6)"
                :key="'del-' + item.id"
                size="x-small"
                color="#2563EB"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ deleteType === 'category' ? localizedCategoryName(item) : `${item.reference} — ${item.name}` }}
              </v-chip>
              <v-chip
                v-if="deleteTargets.length > 6"
                size="x-small"
                color="error"
                variant="tonal"
                class="font-weight-bold"
              >
                +{{ deleteTargets.length - 6 }}
              </v-chip>
            </div>
          </template>
          <template v-else>
            {{ $t('confirm_delete_message') }}
            <div v-if="deleteTarget" class="mt-3 pa-3 rounded-lg border font-weight-bold" style="color: #2563EB;">
              {{ deleteType === 'category' ? localizedCategoryName(deleteTarget) : `${deleteTarget.reference} — ${deleteTarget.name}` }}
            </div>
          </template>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="pa-4 px-5 d-flex justify-end ga-3">
          <v-btn variant="tonal" color="red-lighten-1" rounded="lg" :disabled="deleting" @click="deleteDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn color="error" variant="flat" rounded="lg" prepend-icon="mdi-delete" :loading="deleting" @click="executeDelete">
            {{ deleteBulk ? `${$t('delete_selected')} (${deleteTargets.length})` : $t('delete') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Rule 5 Summary Snackbar with Countdown Progress Bar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="7000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="430"
      @update:modelValue="onSnackbarVisibility"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        :color="summarySnackbar.barColor || '#2563EB'"
        height="3"
        class="mb-2"
        rounded
      ></v-progress-linear>

      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.color || 'success'" class="mr-2">
          {{ summarySnackbar.color === 'error' ? 'mdi-alert-circle' : (summarySnackbar.color === 'warning' ? 'mdi-alert' : 'mdi-check-circle') }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold text-high-emphasis">{{ summarySnackbar.title }}</span>
      </div>

      <div class="d-flex flex-column ga-1 text-caption ms-7 text-medium-emphasis">
        <div v-if="summarySnackbar.partLabel">
          <v-icon size="13" :color="summarySnackbar.barColor || '#2563EB'" class="mr-1">mdi-tools</v-icon>
          <strong class="text-high-emphasis">{{ summarySnackbar.partLabel }}</strong>
        </div>
        <div v-if="summarySnackbar.detail">
          <v-icon size="13" :color="summarySnackbar.barColor || '#2563EB'" class="mr-1">mdi-information-outline</v-icon>
          <span>{{ summarySnackbar.detail }}</span>
        </div>
        <div v-if="summarySnackbar.stockChange" class="fnm-currency-num">
          <v-icon size="13" color="success" class="mr-1">mdi-swap-vertical-bold</v-icon>
          <strong class="text-high-emphasis">{{ summarySnackbar.stockChange }}</strong>
        </div>
        <div v-if="summarySnackbar.actor">
          <v-icon size="13" :color="summarySnackbar.barColor || '#2563EB'" class="mr-1">mdi-account-outline</v-icon>
          {{ $t('performed_by') }}: <strong class="text-high-emphasis">{{ summarySnackbar.actor }}</strong>
        </div>
        <div v-if="summarySnackbar.invoiceRoute" class="mt-1">
          <v-btn
            size="x-small"
            variant="tonal"
            :color="summarySnackbar.barColor || '#E65100'"
            rounded="lg"
            class="font-weight-bold"
            prepend-icon="mdi-open-in-new"
            @click="openSnackbarInvoiceRoute"
          >
            {{ $t('view_invoice') }}
          </v-btn>
        </div>
      </div>

      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import mitt from '@/plugins/mitt.js';
import { DatePicker } from 'v-calendar';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import SpareDataTable from './SpareDataTable.vue';
import SparePartFormDialog from './SparePartFormDialog.vue';
import SparePartStockDialog from './SparePartStockDialog.vue';
import SparePartHistoryDialog from './SparePartHistoryDialog.vue';
import SparePartInvoiceDialog from './SparePartInvoiceDialog.vue';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSparePart } from '@/stores/SparePart';
import { useSupplier } from '@/stores/Supplier';
import { useWarehouse } from '@/stores/Warehouse';
import { useSection } from '@/stores/Section';
import { filterWarehousesByScope, isSparePartsWarehouse } from '@/utils/warehouseSelectHelper';
import { fmtDate as fmtYmd, getDatePresetRange, detectMatchingPreset, getDatePresetOptions } from '@/utils/datePresets.js';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';

const sparePartsTabMixin = createSegmentedTabMixin({
  routeNames: 'spare_parts_management',
  prop: 'activeTab',
  defaultTab: 'catalog',
  toQuery: (val) => (val === 'movements' || val === 'categories' ? val : null),
  fromQuery: (q) => (q === 'movements' || q === 'categories' ? q : 'catalog'),
});

function parseLocalYmd(ymd) {
  if (!ymd || typeof ymd !== 'string') return null;
  const parts = ymd.slice(0, 10).split('-').map(Number);
  if (parts.length !== 3 || parts.some(n => !Number.isFinite(n))) return null;
  return new Date(parts[0], parts[1] - 1, parts[2]);
}

export default {
  name: 'SparePartsManagement',
  mixins: [sparePartsTabMixin],
  components: {
    DatePicker,
    SegmentedPillToggle,
    SpareDataTable,
    SparePartFormDialog,
    SparePartStockDialog,
    SparePartHistoryDialog,
    SparePartInvoiceDialog,
  },
  data() {
    return {
      _isActive: true,
      _lastWsSeq: 0,
      activeTab: 'catalog',
      catalogFilters: {
        search: '',
        category_id: null,
        warehouse_id: null,
        stock_status: 'all',
        condition: 'all',
        invoiceStatusFilter: 'all',
      },
      movementDateMenu: false,
      movementFilters: {
        search: '',
        type: 'all',
        section_id: null,
        date_start: '',
        date_end: '',
        invoiceStatusFilter: 'all',
      },
      recentlyInvoicedPartIds: {},
      recentlyInvoicedMovementIds: {},
      categorySearch: '',
      selectedPartIds: [],
      selectedMovementIds: [],
      selectedCategoryIds: [],

      // Dialogs
      partDialog: false,
      editingPart: null,
      stockDialog: false,
      stockDialogPart: null,
      stockDialogMode: 'stock_out',
      historyDialog: false,
      historyDialogPart: null,
      historyInitialMovement: null,
      invoiceDialog: false,
      invoiceSourceMode: 'catalog',
      invoiceInitialKind: 'supplier',
      invoiceSelectedRecords: [],

      // Category Dialog
      categoryDialog: false,
      editingCategory: null,
      savingCategory: false,
      catFormError: '',
      categoryForm: { name_fr: '', name_en: '', name_es: '', code: '', icon: 'mdi-cog-outline', color: '#2563EB', description: '' },
      categorySwatches: ['#2563EB', '#059669', '#D97706', '#DC2626', '#7C3AED', '#0891B2', '#475569'],
      categoryIconOptions: [
        { value: 'mdi-cog-outline', title: 'Mechanical / Engrenage' },
        { value: 'mdi-lightning-bolt-outline', title: 'Electrical / Électrique' },
        { value: 'mdi-snowflake', title: 'Refrigeration / Froid' },
        { value: 'mdi-water-pump', title: 'Hydraulics / Hydraulique' },
        { value: 'mdi-wrench-outline', title: 'Tools / Outillage' },
        { value: 'mdi-air-filter', title: 'Filters / Filtres' },
        { value: 'mdi-oil', title: 'Lubricants / Lubrifiants' },
        { value: 'mdi-conveyor-belt', title: 'Belts & Bearings / Courroies' },
      ],

      // Delete Dialog
      deleteDialog: false,
      deleteType: 'part',
      deleteBulk: false,
      deleteTarget: null,
      deleteTargets: [],
      deleting: false,

      // Rule 5 Summary Snackbar
      summarySnackbar: {
        show: false,
        title: '',
        partLabel: '',
        detail: '',
        stockChange: '',
        actor: '',
        color: 'success',
        barColor: '#2563EB',
        invoiceRoute: null,
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    spareStore() { return useSparePart(); },
    supplierStore() { return useSupplier(); },
    warehouseStore() { return useWarehouse(); },
    sectionStore() { return useSection(); },

    langCode() { return this.main.lang?.short || this.main.lang?.code || 'fr'; },
    summary() { return this.spareStore.summary || {}; },

    canCreate() { return this.auth.hasPermission('spare_parts.create'); },
    canEdit() { return this.auth.hasPermission('spare_parts.edit'); },
    canDelete() { return this.auth.hasPermission('spare_parts.delete'); },
    canStockIn() { return this.auth.hasPermission('spare_parts.stock_in'); },
    canStockOut() { return this.auth.hasPermission('spare_parts.stock_out'); },
    canIssueOrRestock() { return this.canStockIn || this.canStockOut || this.canEdit; },
    canCreateSupplierInvoice() { return this.auth.hasPermission('supplier_invoices.create'); },
    canCreateClientInvoice() { return this.auth.hasPermission('client_invoices.create'); },
    canViewSupplierInvoice() { return this.auth.hasPermission('supplier_invoices.view'); },
    canViewClientInvoice() { return this.auth.hasPermission('client_invoices.view'); },

    tabItems() {
      return [
        { value: 'catalog', label: this.$t('spare_parts_catalog'), icon: 'mdi-tools', badge: this.spareStore.list.length },
        { value: 'movements', label: this.$t('spare_parts_movements_journal'), icon: 'mdi-swap-vertical-bold', badge: this.spareStore.movements.length || null },
        { value: 'categories', label: this.$t('spare_parts_categories_locations'), icon: 'mdi-shape-outline', badge: this.spareStore.categories.length },
      ];
    },
    categoryOptions() {
      return (this.spareStore.categories || []).map(c => ({
        title: this.localizedCategoryName(c),
        value: c.id,
      }));
    },
    sparePartsWarehouses() {
      const fromGetter = this.warehouseStore.sparePartsWarehouses;
      if (Array.isArray(fromGetter)) return fromGetter;
      return filterWarehousesByScope(this.warehouseStore.list || [], 'spare_parts');
    },
    warehouseOptions() {
      return this.sparePartsWarehouses.map(w => ({ title: w.name, value: w.id }));
    },
    sectionOptions() {
      return (this.sectionStore.list || []).map(s => ({ title: s.name, value: s.id }));
    },
    stockStatusFilterOptions() {
      return [
        { value: 'all', title: this.$t('all') },
        { value: 'alerts', title: this.$t('spare_part_status_alerts') },
        { value: 'low_stock', title: this.$t('spare_part_status_low_stock') },
        { value: 'out_of_stock', title: this.$t('spare_part_status_out_of_stock') },
        { value: 'in_stock', title: this.$t('spare_part_status_in_stock') },
      ];
    },
    conditionFilterOptions() {
      return [
        { value: 'all', title: this.$t('all') },
        { value: 'new', title: this.$t('spare_part_condition_new') },
        { value: 'refurbished', title: this.$t('spare_part_condition_refurbished') },
        { value: 'critical', title: this.$t('spare_part_condition_critical') },
      ];
    },
    movementTypeFilterOptions() {
      return [
        { value: 'all', title: this.$t('all') },
        { value: 'stock_in', title: this.$t('spare_part_movement_stock_in') },
        { value: 'stock_out', title: this.$t('spare_part_movement_stock_out') },
        { value: 'return', title: this.$t('spare_part_movement_return') },
        { value: 'adjustment', title: this.$t('spare_part_movement_adjustment') },
      ];
    },
    hasCatalogFilters() {
      return Boolean(
        this.catalogFilters.search ||
        this.catalogFilters.category_id ||
        this.catalogFilters.warehouse_id ||
        this.catalogFilters.stock_status !== 'all' ||
        this.catalogFilters.condition !== 'all' ||
        this.catalogFilters.invoiceStatusFilter !== 'all'
      );
    },
    externalCatalogFilterCount() {
      let count = 0;
      if (this.catalogFilters.category_id) count++;
      if (this.catalogFilters.warehouse_id) count++;
      if (this.catalogFilters.stock_status && this.catalogFilters.stock_status !== 'all') count++;
      if (this.catalogFilters.condition && this.catalogFilters.condition !== 'all') count++;
      if (this.catalogFilters.invoiceStatusFilter && this.catalogFilters.invoiceStatusFilter !== 'all') count++;
      return count;
    },
    movementDatePresetOptions() {
      return [
        ...getDatePresetOptions(this.$t),
        { value: 'this_month', label: this.$t('this_month'), icon: 'mdi-calendar-month' },
        { value: 'last_month', label: this.$t('last_month'), icon: 'mdi-calendar-outline' },
      ];
    },
    activeMovementDatePreset() {
      return detectMatchingPreset(this.movementFilters.date_start, this.movementFilters.date_end);
    },
    movementDateRangeVC: {
      get() {
        const s = this.movementFilters.date_start;
        const e = this.movementFilters.date_end;
        if (!s && !e) return null;
        const start = parseLocalYmd(s || e);
        const end = parseLocalYmd(e || s);
        if (!start || !end) return null;
        return { start, end };
      },
      set(val) {
        if (!val || (!val.start && !val.end)) {
          this.movementFilters.date_start = '';
          this.movementFilters.date_end = '';
          return;
        }
        let startStr = fmtYmd(val.start || val.end);
        let endStr = fmtYmd(val.end || val.start);
        if (startStr && endStr && startStr > endStr) {
          [startStr, endStr] = [endStr, startStr];
        }
        this.movementFilters.date_start = startStr;
        this.movementFilters.date_end = endStr;
      },
    },
    movementDateRangeDisplay() {
      const s = this.movementFilters.date_start;
      const e = this.movementFilters.date_end;
      if (!s && !e) return '';
      if (s && e) {
        return s === e
          ? this.main.formateDate(s)
          : `${this.main.formateDate(s)} → ${this.main.formateDate(e)}`;
      }
      return s ? `>= ${this.main.formateDate(s)}` : `<= ${this.main.formateDate(e)}`;
    },
    movementDateDaysCount() {
      const s = parseLocalYmd(this.movementFilters.date_start);
      const e = parseLocalYmd(this.movementFilters.date_end);
      if (!s || !e) return (this.movementFilters.date_start || this.movementFilters.date_end) ? 1 : 0;
      return Math.max(1, Math.round((e.getTime() - s.getTime()) / 86400000) + 1);
    },
    hasMovementFilters() {
      return Boolean(
        this.movementFilters.search ||
        this.movementFilters.type !== 'all' ||
        this.movementFilters.section_id ||
        this.movementFilters.date_start ||
        this.movementFilters.date_end ||
        this.movementFilters.invoiceStatusFilter !== 'all'
      );
    },
    externalMovementFilterCount() {
      let count = 0;
      if (this.movementFilters.type && this.movementFilters.type !== 'all') count++;
      if (this.movementFilters.section_id) count++;
      if (this.movementFilters.date_start || this.movementFilters.date_end) count++;
      if (this.movementFilters.invoiceStatusFilter && this.movementFilters.invoiceStatusFilter !== 'all') count++;
      return count;
    },
    catalogBaseFilteredParts() {
      let rows = this.spareStore.list || [];
      if (this.catalogFilters.category_id) {
        rows = rows.filter(p => Number(p.spare_part_category_id) === Number(this.catalogFilters.category_id));
      }
      if (this.catalogFilters.warehouse_id) {
        rows = rows.filter(p => Number(p.warehouse_id) === Number(this.catalogFilters.warehouse_id));
      }
      if (this.catalogFilters.condition && this.catalogFilters.condition !== 'all') {
        rows = rows.filter(p => p.condition === this.catalogFilters.condition);
      }
      if (this.catalogFilters.stock_status && this.catalogFilters.stock_status !== 'all') {
        if (this.catalogFilters.stock_status === 'alerts') {
          rows = rows.filter(p => p.stock_status === 'low_stock' || p.stock_status === 'out_of_stock');
        } else {
          rows = rows.filter(p => p.stock_status === this.catalogFilters.stock_status);
        }
      }
      return rows;
    },
    catalogSpotlightCounts() {
      const base = this.catalogBaseFilteredParts;
      let invoiced = 0;
      for (let i = 0; i < base.length; i++) {
        if (this.isPartInvoiced(base[i])) invoiced++;
      }
      return {
        total: base.length,
        invoiced,
        notInvoiced: base.length - invoiced,
      };
    },
    externallyFilteredParts() {
      const rows = this.catalogBaseFilteredParts;
      if (this.catalogFilters.invoiceStatusFilter === 'invoiced') {
        return rows.filter(p => this.isPartInvoiced(p));
      }
      if (this.catalogFilters.invoiceStatusFilter === 'not_invoiced') {
        return rows.filter(p => !this.isPartInvoiced(p));
      }
      return rows;
    },
    movementBaseFilteredRows() {
      let rows = this.spareStore.movements || [];
      if (this.movementFilters.type && this.movementFilters.type !== 'all') {
        rows = rows.filter(m => m.type === this.movementFilters.type);
      }
      if (this.movementFilters.section_id) {
        rows = rows.filter(m => Number(m.section_id) === Number(this.movementFilters.section_id));
      }
      if (this.movementFilters.date_start) {
        rows = rows.filter(m => String(m.date || '').slice(0, 10) >= this.movementFilters.date_start);
      }
      if (this.movementFilters.date_end) {
        rows = rows.filter(m => String(m.date || '').slice(0, 10) <= this.movementFilters.date_end);
      }
      return rows;
    },
    movementSpotlightCounts() {
      const base = this.movementBaseFilteredRows;
      let invoiced = 0;
      for (let i = 0; i < base.length; i++) {
        if (this.isMovementInvoiced(base[i])) invoiced++;
      }
      return {
        total: base.length,
        invoiced,
        notInvoiced: base.length - invoiced,
      };
    },
    externallyFilteredMovements() {
      const rows = this.movementBaseFilteredRows;
      if (this.movementFilters.invoiceStatusFilter === 'invoiced') {
        return rows.filter(m => this.isMovementInvoiced(m));
      }
      if (this.movementFilters.invoiceStatusFilter === 'not_invoiced') {
        return rows.filter(m => !this.isMovementInvoiced(m));
      }
      return rows;
    },
    catalogActionCount() {
      const hasAnySupplierInv =
        this.canViewSupplierInvoice &&
        (this.spareStore.list || []).some(p => (p?.supplier_invoice_ids?.length || 0) > 0);
      const hasAnyClientInv =
        this.canViewClientInvoice &&
        (this.spareStore.list || []).some(p => (p?.client_invoice_ids?.length || 0) > 0);
      return (
        (this.canStockIn ? 1 : 0) +
        (this.canStockOut ? 1 : 0) +
        1 + // history button
        (hasAnySupplierInv ? 1 : 0) +
        (hasAnyClientInv ? 1 : 0) +
        (this.canEdit ? 1 : 0) +
        (this.canDelete ? 1 : 0)
      );
    },
    catalogActionsWidth() {
      return Math.max(88, this.catalogActionCount * 32 + 24);
    },
    movementActionCount() {
      const hasAnySupplierInv =
        this.canViewSupplierInvoice &&
        (this.spareStore.movements || []).some(m => this.getMovementInvoiceIds(m, 'supplier').length > 0);
      const hasAnyClientInv =
        this.canViewClientInvoice &&
        (this.spareStore.movements || []).some(m => this.getMovementInvoiceIds(m, 'client').length > 0);
      return 2 + (hasAnySupplierInv ? 1 : 0) + (hasAnyClientInv ? 1 : 0);
    },
    movementActionsWidth() {
      return Math.max(96, this.movementActionCount * 32 + 24);
    },
    categoryActionCount() {
      return (this.canEdit ? 1 : 0) + (this.canDelete ? 1 : 0);
    },
    categoryActionsWidth() {
      return Math.max(76, this.categoryActionCount * 34 + 24);
    },
    locationSummaries() {
      const map = new Map();
      const spareWhMap = new Map();
      (this.sparePartsWarehouses || []).forEach(w => {
        const wid = Number(w.id);
        spareWhMap.set(wid, w);
        map.set(wid, {
          key: String(wid),
          warehouseId: w.id,
          warehouseName: w.name || `#${w.id}`,
          skuCount: 0,
          totalUnits: 0,
          totalValue: 0,
          alertCount: 0,
          bins: new Set(),
          isUnassigned: false,
        });
      });

      (this.spareStore.list || []).forEach(part => {
        const rawWhId = part.warehouse_id ? Number(part.warehouse_id) : null;
        const isSpareWh = rawWhId !== null && (spareWhMap.has(rawWhId) || isSparePartsWarehouse(part.warehouse));
        const bucketKey = isSpareWh ? rawWhId : 'unassigned';
        if (!map.has(bucketKey)) {
          map.set(bucketKey, {
            key: String(bucketKey),
            warehouseId: isSpareWh ? rawWhId : null,
            warehouseName: isSpareWh
              ? (spareWhMap.get(rawWhId)?.name || part.warehouse?.name || `#${rawWhId}`)
              : this.$t('spare_part_unassigned_warehouse'),
            skuCount: 0,
            totalUnits: 0,
            totalValue: 0,
            alertCount: 0,
            bins: new Set(),
            isUnassigned: !isSpareWh,
          });
        }
        const entry = map.get(bucketKey);
        entry.skuCount += 1;
        entry.totalUnits += Number(part.current_stock || 0);
        entry.totalValue += Number(part.stock_value || 0);
        if (part.stock_status === 'low_stock' || part.stock_status === 'out_of_stock') {
          entry.alertCount += 1;
        }
        if (part.bin_location) {
          entry.bins.add(part.bin_location);
        }
      });
      return Array.from(map.values()).map(e => ({
        ...e,
        totalUnits: Math.round(e.totalUnits * 100) / 100,
        totalValue: Math.round(e.totalValue * 100) / 100,
        bins: Array.from(e.bins).sort(),
      }));
    },
    catalogHeaders() {
      return [
        { title: this.$t('spare_part_reference'), key: 'reference', align: 'start', width: 175, skeletonType: 'chip', skeletonWidth: 92 },
        { title: this.$t('spare_part_name'), key: 'name', align: 'start', width: 245, skeletonType: 'text' },
        { title: this.$t('category'), key: 'category', align: 'center', width: 155, skeletonType: 'chip', skeletonWidth: 105 },
        { title: this.$t('spare_part_location_col'), key: 'location', align: 'start', width: 160, skeletonType: 'text' },
        { title: this.$t('supplier'), key: 'supplier', align: 'start', width: 150, skeletonType: 'text' },
        { title: this.$t('spare_part_current_stock'), key: 'current_stock', align: 'end', width: 175, skeletonType: 'chip', skeletonWidth: 108 },
        { title: this.$t('spare_part_unit_price'), key: 'unit_price', align: 'end', width: 125, skeletonType: 'text', skeletonWidth: '68%' },
        { title: this.$t('spare_part_stock_value'), key: 'stock_value', align: 'end', width: 138, skeletonType: 'text', skeletonWidth: '72%' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: this.catalogActionsWidth, skeletonType: 'actions', skeletonCount: this.catalogActionCount },
      ];
    },
    movementHeaders() {
      return [
        { title: this.$t('date'), key: 'date', align: 'center', width: 118, skeletonType: 'text', skeletonWidth: '72%' },
        { title: this.$t('spare_part_voucher_ref'), key: 'reference', align: 'center', width: 145, skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('spare_part_movement_type'), key: 'type', align: 'center', width: 140, skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('spare_part_name'), key: 'spare_part', align: 'start', width: 240, skeletonType: 'text' },
        { title: this.$t('quantity'), key: 'quantity_delta', align: 'end', width: 155, skeletonType: 'text', skeletonWidth: '68%' },
        { title: this.$t('spare_part_assignment_reason'), key: 'context', align: 'start', width: 230, skeletonType: 'text' },
        { title: this.$t('total'), key: 'total_cost', align: 'end', width: 135, skeletonType: 'text', skeletonWidth: '70%' },
        { title: this.$t('invoice_state'), key: 'invoice_status', align: 'center', width: 170, skeletonType: 'chip', skeletonWidth: 112 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: this.movementActionsWidth, skeletonType: 'actions', skeletonCount: this.movementActionCount },
      ];
    },
    categoryHeaders() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start', width: 230, skeletonType: 'text' },
        { title: this.$t('spare_part_category_code'), key: 'code', align: 'center', width: 115, skeletonType: 'chip', skeletonWidth: 74 },
        { title: this.$t('spare_parts_catalog'), key: 'parts_count', align: 'center', width: 125, skeletonType: 'chip', skeletonWidth: 64 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: this.categoryActionsWidth, skeletonType: 'actions', skeletonCount: Math.max(1, this.categoryActionCount) },
      ];
    },
  },
  watch: {
    activeTab(tab) {
      if (tab === 'movements' && !this.spareStore.hasLoadedMovements) {
        this.ensureMovementsData();
      }
      if (tab === 'categories' && !this.spareStore.hasLoadedCategories) {
        this.spareStore.fetchCategories(false);
      }
    },
    sparePartsWarehouses(newList) {
      if (this.catalogFilters.warehouse_id && (this.warehouseStore.list || []).length > 0) {
        const exists = (newList || []).some(w => Number(w.id) === Number(this.catalogFilters.warehouse_id));
        if (!exists) {
          this.catalogFilters.warehouse_id = null;
        }
      }
    },
  },
  mounted() {
    this._isActive = true;
    this.spareStore.initSync?.();
    this.warehouseStore.initSync?.();
    this.bootstrapData(false);
    mitt.on('model-changed', this.onModelChanged);
  },
  activated() {
    this._isActive = true;
    const missed = hasMissedWsSince(this._lastWsSeq);
    if (!this.spareStore.hasLoadedParts || missed) {
      this.bootstrapData(missed);
    } else if (this.spareStore.summaryDirty) {
      this.spareStore.fetchSummary({}, true).catch(() => {});
    }
    if (this.activeTab === 'movements' && (!this.spareStore.hasLoadedMovements || missed)) {
      this.ensureMovementsData(missed);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onModelChanged);
    window.clearInterval(this.snackbarTimer);
    if (this._recentPartTimers) {
      Object.values(this._recentPartTimers).forEach(t => clearTimeout(t));
      this._recentPartTimers = {};
    }
    if (this._recentMovementTimers) {
      Object.values(this._recentMovementTimers).forEach(t => clearTimeout(t));
      this._recentMovementTimers = {};
    }
  },
  methods: {
    async bootstrapData(force = false) {
      this._lastWsSeq = getWsReconnectSeq();
      const tasks = [
        this.spareStore.fetchParts({}, force),
        this.spareStore.fetchCategories(force),
        this.spareStore.fetchSummary({}, force),
      ];
      if (!this.supplierStore.list || this.supplierStore.list.length === 0) {
        tasks.push(this.supplierStore.fetchSuppliers());
      }
      if (!this.warehouseStore.list || this.warehouseStore.list.length === 0) {
        tasks.push(this.warehouseStore.fetchWarehouses());
      }
      if (this.activeTab === 'movements') {
        tasks.push(this.ensureMovementsData(force));
      }
      await Promise.allSettled(tasks);
    },
    async ensureMovementsData(force = false) {
      const tasks = [this.spareStore.fetchMovements({}, force)];
      if (!this.sectionStore.list || this.sectionStore.list.length === 0) {
        tasks.push(this.sectionStore.fetch());
      }
      await Promise.allSettled(tasks);
    },
    async refreshAll() {
      await this.bootstrapData(true);
      if (this.activeTab === 'movements' || this.spareStore.hasLoadedMovements) {
        await this.ensureMovementsData(true);
      }
    },
    onModelChanged(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      const actorId = Number(d.actor_id || d.user_id || 0);
      const isOwnActor = Boolean(
        isLocal ||
        d?._isOwnAction ||
        (actorId > 0 && actorId === Number(this.auth.user?.id || 0))
      );

      if (model === 'SupplierInvoice' || model === 'ClientInvoice') {
        this._lastWsSeq = getWsReconnectSeq();
        const isSupplier = model === 'SupplierInvoice';
        const spareItems = Array.isArray(recordData?.spare_part_items)
          ? recordData.spare_part_items
          : [];
        const derivedMoveIds = spareItems
          .map(it => Number(it?.spare_part_movement_id))
          .filter(n => Number.isFinite(n) && n > 0);
        const movementIds = [
          ...new Set([
            ...(Array.isArray(recordData?.spare_part_movement_ids) ? recordData.spare_part_movement_ids : []),
            ...derivedMoveIds,
          ].map(Number).filter(n => Number.isFinite(n) && n > 0)),
        ];
        const partIdsFromItems = spareItems
          .map(it => Number(it?.spare_part_id))
          .filter(n => Number.isFinite(n) && n > 0);
        const moveIdSet = new Set(movementIds);
        const partIdsFromLoadedMovements = (this.spareStore.movements || [])
          .filter(m => moveIdSet.has(Number(m?.id)))
          .map(m => Number(m?.spare_part_id))
          .filter(n => Number.isFinite(n) && n > 0);
        const partIds = [...new Set([...partIdsFromItems, ...partIdsFromLoadedMovements])];
        const touchesSpareParts = movementIds.length > 0 || spareItems.length > 0;

        if (!isLocal && action === 'created' && touchesSpareParts) {
          this.markRecentlyInvoicedParts(partIds);
          this.markRecentlyInvoicedMovements(movementIds);
        }

        if (!isOwnActor && this._isActive && touchesSpareParts) {
          const actor = d.user_name || '';
          const trackingText = this.formatInvoiceBadge(recordData, recordId);
          const totalTtc = Number(recordData?.total_ttc ?? recordData?.total_price ?? 0);
          const accent = isSupplier ? '#E65100' : '#00838F';

          if (action === 'deleted') {
            this.showSummarySnackbar({
              title: this.$t('sp_invoice_deleted_ws'),
              partLabel: trackingText,
              detail: `${isSupplier ? this.$t('supplier_invoice') : this.$t('client_invoice')} • ${movementIds.length} ${this.$t('records')}`,
              actor,
              color: 'warning',
              barColor: accent,
            });
          } else if (action === 'created') {
            this.showSummarySnackbar({
              title: this.$t('sp_invoice_created_ws'),
              partLabel: trackingText,
              detail: `${isSupplier ? this.$t('supplier_invoice') : this.$t('client_invoice')}${recordData?.supplier?.name || recordData?.client?.name ? ' • ' + (recordData?.supplier?.name || recordData?.client?.name) : ''}`,
              stockChange: totalTtc > 0 ? `${this.main.formatDisplayNumber(totalTtc)} ${this.main.currency}` : '',
              actor,
              color: 'success',
              barColor: accent,
              invoiceRoute: this.buildInvoiceRoute(isSupplier ? 'supplier' : 'client', recordId || recordData?.id),
            });
          }
        }
        return;
      }

      if (model !== 'SparePart' && model !== 'SparePartCategory' && model !== 'SparePartMovement') {
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();

      const isBulkPart = Boolean(recordData?._is_bulk_part || d._is_bulk_part);
      if (isBulkPart) {
        return;
      }

      if (!isOwnActor && this._isActive) {
        const actor = d.user_name || '';
        const rd = (recordData && typeof recordData === 'object') ? recordData : {};
        const hasDeletedIds = action === 'deleted' && Array.isArray(rd.deleted_ids) && rd.deleted_ids.length > 0;
        const isBulkEvent = Boolean(
          isBulk ||
          isBulkSummary ||
          (requiresRefresh && !recordId) ||
          (!recordId && !hasDeletedIds)
        );

        if (isBulkEvent) {
          const moduleLabel = model === 'SparePartMovement'
            ? this.$t('spare_parts_movements_journal')
            : (model === 'SparePartCategory' ? this.$t('spare_part_categories_title') : this.$t('spare_parts'));
          const inserted = Number(rd.inserted_count ?? 0);
          const updated = Number(rd.updated_count ?? (Array.isArray(rd.updated_ids) ? rd.updated_ids.length : 0));
          const deleted = Number(rd.deleted_count ?? 0);
          const rolledBack = Number(rd.rolled_back_count ?? 0);
          const affected = Number(rd.affected_count ?? (inserted + updated + deleted + rolledBack));
          const parts = [];
          if (rolledBack > 0) {
            parts.push(this.$t('bulk_ws_summary_rolled_back', { count: rolledBack, module: moduleLabel }));
          } else {
            if (inserted > 0) parts.push(this.$t('bulk_ws_summary_created', { count: inserted, module: moduleLabel }));
            if (updated > 0) {
              parts.push(
                inserted > 0
                  ? this.$t('bulk_ws_summary_updated_count', { count: updated })
                  : this.$t('bulk_ws_summary_records', { count: updated, module: moduleLabel })
              );
            }
            if (deleted > 0) parts.push(this.$t('bulk_ws_summary_deleted', { count: deleted, module: moduleLabel }));
            if (!parts.length) {
              parts.push(
                affected > 0
                  ? this.$t('bulk_ws_summary_synced', { count: affected, module: moduleLabel })
                  : this.$t('bulk_ws_summary_module_synced', { module: moduleLabel })
              );
            }
          }
          const source = String(rd.source ?? d.source ?? '').toLowerCase();
          const isAiSource = source === 'ai_data_entry' || source === 'ai_mutation' || Boolean(rd.ai_mutation);
          this.showSummarySnackbar({
            title: isAiSource
              ? `${this.$t('ai_ws_summary_prefix')} • ${this.$t('realtime_sync')}`
              : `${this.$t('realtime_sync')}: ${moduleLabel}`,
            partLabel: parts.join(' • '),
            actor,
            color: rolledBack > 0 ? 'warning' : (deleted > 0 && !inserted && !updated ? 'error' : '#2563EB'),
          });
          return;
        }

        if (model === 'SparePartMovement' && recordData) {
          const mLabel = this.$t(`spare_part_movement_${recordData.type || 'stock_out'}`);
          const unit = recordData.spare_part?.unit || 'pcs';
          const delta = Number(recordData.quantity_delta || 0);
          const hasStockRange = recordData.stock_before !== undefined && recordData.stock_after !== undefined;
          this.showSummarySnackbar({
            title: `${mLabel} (${recordData.reference || (recordId ? `#${recordId}` : '')})`,
            partLabel: recordData.spare_part ? [recordData.spare_part.reference, recordData.spare_part.name].filter(Boolean).join(' — ') : '',
            detail: [recordData.recipient_name || recordData.supplier?.name, recordData.machine_name].filter(Boolean).join(' • '),
            stockChange: hasStockRange
              ? `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${unit} (${this.main.formatDisplayNumber(recordData.stock_before)} → ${this.main.formatDisplayNumber(recordData.stock_after)})`
              : (delta !== 0 ? `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${unit}` : ''),
            actor,
            color: recordData.type === 'stock_in' ? 'success' : '#2563EB',
          });
        } else if (model === 'SparePart') {
          if (hasDeletedIds) {
            const count = Number(recordData.deleted_count || recordData.deleted_ids.length);
            this.showSummarySnackbar({
              title: this.$t('spare_parts_deleted_success', { count }),
              partLabel: [recordData.reference, recordData.name].filter(Boolean).join(' — '),
              detail: `${this.$t('spare_parts_catalog')}: -${count} ${this.$t('records')}`,
              actor,
              color: 'error',
            });
          } else {
            const actionText = this.$t(action === 'created' ? 'created' : (action === 'updated' ? 'updated' : 'deleted'));
            const partText = [recordData?.reference, recordData?.name].filter(Boolean).join(' — ');
            this.showSummarySnackbar({
              title: `${this.$t('spare_part_singular')}: ${actionText}`,
              partLabel: partText || (recordId ? `#${recordId}` : this.$t('spare_parts')),
              actor,
              color: action === 'deleted' ? 'error' : '#2563EB',
            });
          }
        } else if (model === 'SparePartCategory') {
          if (hasDeletedIds) {
            const count = Number(recordData.deleted_count || recordData.deleted_ids.length);
            this.showSummarySnackbar({
              title: this.$t('spare_part_categories_deleted_success', { count }),
              partLabel: [recordData.code, recordData.name].filter(Boolean).join(' — '),
              detail: `${this.$t('spare_part_categories_title')}: -${count} ${this.$t('records')}`,
              actor,
              color: 'error',
            });
          } else {
            const actionText = this.$t(action === 'created' ? 'created' : (action === 'updated' ? 'updated' : 'deleted'));
            const catText = recordData ? this.localizedCategoryName(recordData) : '';
            this.showSummarySnackbar({
              title: `${this.$t('category')}: ${actionText}`,
              partLabel: catText || (recordId ? `#${recordId}` : this.$t('spare_part_categories_title')),
              actor,
              color: action === 'deleted' ? 'error' : '#2563EB',
            });
          }
        }
      }
    },

    onSnackbarVisibility(val) {
      if (!val) {
        window.clearInterval(this.snackbarTimer);
      }
    },
    showSummarySnackbar({ title, partLabel = '', detail = '', stockChange = '', actor = '', color = 'success', barColor = '#2563EB', invoiceRoute = null }) {
      window.clearInterval(this.snackbarTimer);
      this.summarySnackbar = {
        show: true,
        title,
        partLabel,
        detail,
        stockChange,
        actor,
        color,
        barColor,
        invoiceRoute,
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = window.setInterval(() => {
        this.snackbarProgress -= 1.43;
        if (this.snackbarProgress <= 0) {
          window.clearInterval(this.snackbarTimer);
        }
      }, 100);
    },

    // KPI Clickable Filters
    applyKpiFilter(status) {
      this.activeTab = 'catalog';
      if (status === 'all') {
        this.catalogFilters.stock_status = 'all';
      } else {
        this.catalogFilters.stock_status = this.catalogFilters.stock_status === status ? 'all' : status;
      }
    },
    openPeriodStockOutMovements() {
      this.activeTab = 'movements';
      this.movementFilters.type = 'stock_out';
    },
    isPartInvoiced(part) {
      if (!part) return false;
      return (
        Number(part.supplier_invoices_count || 0) > 0 ||
        Number(part.client_invoices_count || 0) > 0 ||
        (part.supplier_invoice_ids?.length || 0) > 0 ||
        (part.client_invoice_ids?.length || 0) > 0
      );
    },
    getMovementInvoiceIds(mv, kind) {
      if (!mv) return [];
      const raw = kind === 'supplier'
        ? [
            mv.supplier_invoice_id,
            mv.supplier_invoice?.id,
            ...(Array.isArray(mv.supplier_invoice_ids) ? mv.supplier_invoice_ids : []),
          ]
        : [
            mv.client_invoice_id,
            mv.client_invoice?.id,
            ...(Array.isArray(mv.client_invoice_ids) ? mv.client_invoice_ids : []),
          ];
      return [...new Set(raw.map(Number).filter(n => Number.isFinite(n) && n > 0))];
    },
    isMovementInvoiced(mv) {
      if (!mv) return false;
      return this.getMovementInvoiceIds(mv, 'supplier').length > 0 || this.getMovementInvoiceIds(mv, 'client').length > 0;
    },
    getCatalogRowClass(item) {
      if (!item) return '';
      const hasSup = Number(item.supplier_invoices_count || 0) > 0 || (item.supplier_invoice_ids?.length || 0) > 0;
      const hasCli = Number(item.client_invoices_count || 0) > 0 || (item.client_invoice_ids?.length || 0) > 0;
      if (!hasSup && !hasCli) return '';
      const classes = ['erp-row-invoiced'];
      if (hasSup && hasCli) {
        classes.push('erp-row-invoiced--both');
      } else if (hasSup) {
        classes.push('erp-row-invoiced--supplier');
      } else {
        classes.push('erp-row-invoiced--client');
      }
      if (this.recentlyInvoicedPartIds?.[item.id]) {
        classes.push('erp-row-invoiced--just-invoiced');
      }
      return classes.join(' ');
    },
    getMovementRowClass(item) {
      if (!item) return '';
      const hasSup = Boolean(item.supplier_invoice_id || item.supplier_invoice?.id);
      const hasCli = Boolean(item.client_invoice_id || item.client_invoice?.id);
      if (!hasSup && !hasCli) return '';
      const classes = ['erp-row-invoiced'];
      if (hasSup && hasCli) {
        classes.push('erp-row-invoiced--both');
      } else if (hasSup) {
        classes.push('erp-row-invoiced--supplier');
      } else {
        classes.push('erp-row-invoiced--client');
      }
      if (this.recentlyInvoicedMovementIds?.[item.id]) {
        classes.push('erp-row-invoiced--just-invoiced');
      }
      return classes.join(' ');
    },
    markRecentlyInvoicedParts(ids = []) {
      const cleanIds = (Array.isArray(ids) ? ids : [ids])
        .map(Number)
        .filter(n => Number.isFinite(n) && n > 0);
      if (!cleanIds.length) return;
      if (!this._recentPartTimers) this._recentPartTimers = {};
      const next = { ...(this.recentlyInvoicedPartIds || {}) };
      cleanIds.forEach((id) => {
        next[id] = true;
        if (this._recentPartTimers[id]) {
          clearTimeout(this._recentPartTimers[id]);
        }
        this._recentPartTimers[id] = setTimeout(() => {
          if (this.recentlyInvoicedPartIds && this.recentlyInvoicedPartIds[id]) {
            const updated = { ...this.recentlyInvoicedPartIds };
            delete updated[id];
            this.recentlyInvoicedPartIds = updated;
          }
          delete this._recentPartTimers[id];
        }, 2600);
      });
      this.recentlyInvoicedPartIds = next;
    },
    markRecentlyInvoicedMovements(ids = []) {
      const cleanIds = (Array.isArray(ids) ? ids : [ids])
        .map(Number)
        .filter(n => Number.isFinite(n) && n > 0);
      if (!cleanIds.length) return;
      if (!this._recentMovementTimers) this._recentMovementTimers = {};
      const next = { ...(this.recentlyInvoicedMovementIds || {}) };
      cleanIds.forEach((id) => {
        next[id] = true;
        if (this._recentMovementTimers[id]) {
          clearTimeout(this._recentMovementTimers[id]);
        }
        this._recentMovementTimers[id] = setTimeout(() => {
          if (this.recentlyInvoicedMovementIds && this.recentlyInvoicedMovementIds[id]) {
            const updated = { ...this.recentlyInvoicedMovementIds };
            delete updated[id];
            this.recentlyInvoicedMovementIds = updated;
          }
          delete this._recentMovementTimers[id];
        }, 2600);
      });
      this.recentlyInvoicedMovementIds = next;
    },
    clearCatalogFilters() {
      this.catalogFilters = {
        search: '',
        category_id: null,
        warehouse_id: null,
        stock_status: 'all',
        condition: 'all',
        invoiceStatusFilter: 'all',
      };
    },
    applyMovementDatePreset(presetKey) {
      const range = getDatePresetRange(presetKey);
      if (!range) return;
      this.movementFilters.date_start = fmtYmd(range.start);
      this.movementFilters.date_end = fmtYmd(range.end);
    },
    clearMovementDateRange() {
      this.movementDateMenu = false;
      this.movementFilters.date_start = '';
      this.movementFilters.date_end = '';
    },
    clearMovementFilters() {
      this.movementDateMenu = false;
      this.movementFilters = {
        search: '',
        type: 'all',
        section_id: null,
        date_start: '',
        date_end: '',
        invoiceStatusFilter: 'all',
      };
    },
    filterCatalogByCategory(catId) {
      this.catalogFilters.category_id = catId;
      this.activeTab = 'catalog';
    },
    filterCatalogByLocation(loc) {
      this.catalogFilters.warehouse_id = loc.warehouseId || null;
      this.activeTab = 'catalog';
    },

    // Dialog Openers & Callbacks
    openPartDialog(part) {
      this.editingPart = part;
      this.partDialog = true;
    },
    onPartSaved({ part, isEdit }) {
      this.showSummarySnackbar({
        title: this.$t(isEdit ? 'spare_part_updated_success' : 'spare_part_created_success'),
        partLabel: part ? `${part.reference} — ${part.name}` : '',
        detail: part?.bin_location ? `${part.warehouse?.name || ''} (${part.bin_location})`.trim() : (part?.warehouse?.name || ''),
        stockChange: part ? `${this.main.formatDisplayNumber(part.current_stock)} ${part.unit || 'pcs'} • ${this.main.formatDisplayNumber(part.stock_value)} ${this.main.currency}` : '',
        color: 'success',
      });
    },
    onInlineCategoryCreated(cat) {
      this.showSummarySnackbar({
        title: this.$t('spare_part_category_created_success'),
        partLabel: this.localizedCategoryName(cat),
        color: 'success',
      });
    },
    openStockDialog(part, mode = 'stock_out') {
      this.stockDialogPart = part;
      this.stockDialogMode = mode;
      this.stockDialog = true;
    },
    onMovementCompleted({ spare_part, movement, low_stock_alert, mode }) {
      const mLabel = this.$t(`spare_part_movement_${movement?.type || mode}`);
      const unit = spare_part?.unit || 'pcs';
      const delta = Number(movement?.quantity_delta || 0);
      this.showSummarySnackbar({
        title: `${mLabel} — ${movement?.reference || ''}`,
        partLabel: spare_part ? `${spare_part.reference} — ${spare_part.name}` : '',
        detail: [
          movement?.recipient_name || movement?.supplier?.name,
          movement?.machine_name,
          movement?.work_order_ref ? `OT: ${movement.work_order_ref}` : '',
          low_stock_alert ? this.$t('spare_part_low_stock_alert_triggered') : '',
        ].filter(Boolean).join(' • '),
        stockChange: `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${unit} (${this.main.formatDisplayNumber(movement?.stock_before)} → ${this.main.formatDisplayNumber(movement?.stock_after)})`,
        color: low_stock_alert ? 'warning' : 'success',
      });
    },
    openHistoryDialog(part, initialMovement = null) {
      this.historyDialogPart = part;
      this.historyInitialMovement = initialMovement;
      this.historyDialog = true;
    },
    openPrintableMovement(mv) {
      const part = this.spareStore.getPartById(mv.spare_part_id) || mv.spare_part || { id: mv.spare_part_id, reference: '', name: '' };
      this.openHistoryDialog(part, mv);
    },
    openPartHistoryFromMovement(mv) {
      const part = this.spareStore.getPartById(mv.spare_part_id) || mv.spare_part || { id: mv.spare_part_id, reference: '', name: '' };
      this.openHistoryDialog(part, null);
    },
    onOpenStockFromHistory({ part, mode }) {
      this.historyDialog = false;
      this.openStockDialog(part, mode);
    },
    eligibleSupplierMovementsCount(items) {
      return (items || []).filter((m) => m && !m.supplier_invoice_id).length;
    },
    eligibleClientMovementsCount(items) {
      return (items || []).filter((m) => m && !m.client_invoice_id).length;
    },
    openInvoiceDialog(sourceMode, initialKind, records) {
      this.invoiceSourceMode = sourceMode;
      this.invoiceInitialKind = initialKind;
      this.invoiceSelectedRecords = Array.isArray(records) ? [...records] : [];
      this.invoiceDialog = true;
    },
    async onInvoiceCreated({ kind, invoice, movementIds }) {
      const selectedSnapshot = [...(this.invoiceSelectedRecords || [])];
      const sourceModeSnapshot = this.invoiceSourceMode;
      this.selectedPartIds = [];
      this.selectedMovementIds = [];

      const refreshTasks = [
        this.spareStore.fetchParts(this.spareStore.lastPartsParams || {}, { force: true }),
        this.spareStore.fetchSummary({}, { force: true }),
      ];
      if (this.spareStore.hasLoadedMovements || this.activeTab === 'movements') {
        refreshTasks.push(this.spareStore.fetchMovements(this.spareStore.lastMovementsParams || {}, { force: true }));
      }
      await Promise.allSettled(refreshTasks);

      const partIdsFromItems = Array.isArray(invoice?.spare_part_items)
        ? invoice.spare_part_items.map(it => Number(it?.spare_part_id))
        : [];
      const partIdsFromSelection = sourceModeSnapshot === 'catalog'
        ? selectedSnapshot.map(r => Number(r?.id))
        : selectedSnapshot.map(r => Number(r?.spare_part_id));
      const invoicedPartIds = [...new Set([...partIdsFromItems, ...partIdsFromSelection])]
        .filter(n => Number.isFinite(n) && n > 0);

      const invoicedMovementIds = [
        ...new Set([
          ...(Array.isArray(movementIds) ? movementIds : []),
          ...(Array.isArray(invoice?.spare_part_movement_ids) ? invoice.spare_part_movement_ids : []),
          ...(Array.isArray(invoice?.spare_part_items) ? invoice.spare_part_items.map(it => Number(it?.spare_part_movement_id)) : []),
        ].map(Number).filter(n => Number.isFinite(n) && n > 0)),
      ];

      this.markRecentlyInvoicedParts(invoicedPartIds);
      this.markRecentlyInvoicedMovements(invoicedMovementIds);

      const isSupplier = kind === 'supplier';
      const accent = isSupplier ? '#E65100' : '#00838F';
      const tracking = this.formatInvoiceBadge(invoice, invoice?.id);
      const partnerName = isSupplier ? (invoice?.supplier?.name || '') : (invoice?.client?.name || '');
      const totalTtc = Number(invoice?.total_ttc ?? invoice?.total_price ?? 0);

      this.showSummarySnackbar({
        title: this.$t('sp_invoice_created_success'),
        partLabel: `${isSupplier ? this.$t('supplier_invoice') : this.$t('client_invoice')} • ${tracking}`,
        detail: partnerName,
        stockChange: `${this.main.formatDisplayNumber(totalTtc)} ${this.main.currency}`,
        actor: this.auth.user?.name || '',
        color: 'success',
        barColor: accent,
        invoiceRoute: this.buildInvoiceRoute(kind, invoice?.id),
      });
    },
    buildInvoiceRoute(kind, invoiceIds) {
      const isSupplier = kind === 'supplier';
      const rawList = Array.isArray(invoiceIds) ? invoiceIds : [invoiceIds];
      const ids = [...new Set(rawList.map(Number).filter(n => Number.isFinite(n) && n > 0))];
      if (ids.length > 0) {
        if (isSupplier && this.canViewSupplierInvoice) {
          return { name: 'view_supplier_invoice', query: { ids: JSON.stringify(ids) } };
        }
        if (!isSupplier && this.canViewClientInvoice) {
          return { name: 'view_client_invoice', query: { ids: JSON.stringify(ids) } };
        }
      }
      return { name: isSupplier ? 'list_supplier_invoice' : 'list_client_invoice' };
    },
    navigateToInvoice(kind, invoiceIds) {
      const route = this.buildInvoiceRoute(kind, invoiceIds);
      this.$router.push(route);
    },
    openSnackbarInvoiceRoute() {
      const route = this.summarySnackbar.invoiceRoute;
      this.summarySnackbar.show = false;
      if (route) {
        this.$router.push(route);
      }
    },
    formatInvoiceBadge(inv, id) {
      const raw = inv?.tracking_numbers;
      if (Array.isArray(raw) && raw.length) return raw.join(', ');
      if (typeof raw === 'string' && raw.trim()) {
        try {
          const parsed = JSON.parse(raw);
          if (Array.isArray(parsed) && parsed.length) return parsed.join(', ');
        } catch (e) { /* use raw */ }
        return raw.trim();
      }
      return id ? `#${id}` : this.$t('invoiced');
    },

    // Category CRUD
    openCategoryDialog(cat) {
      this.editingCategory = cat;
      this.catFormError = '';
      this.categoryForm = cat
        ? {
            name_fr: cat.name_fr || cat.name || '',
            name_en: cat.name_en || cat.name || '',
            name_es: cat.name_es || cat.name || '',
            code: cat.code || '',
            icon: cat.icon || 'mdi-cog-outline',
            color: cat.color || '#2563EB',
            description: cat.description || '',
          }
        : {
            name_fr: '',
            name_en: '',
            name_es: '',
            code: '',
            icon: 'mdi-cog-outline',
            color: '#2563EB',
            description: '',
          };
      this.categoryDialog = true;
    },
    async saveCategory() {
      const hasName = (this.categoryForm.name_fr || this.categoryForm.name_en || this.categoryForm.name_es || '').trim();
      if (!hasName) {
        this.catFormError = this.$t('spare_part_category_name_required');
        return;
      }
      this.savingCategory = true;
      this.catFormError = '';
      try {
        const wasEdit = Boolean(this.editingCategory);
        const payload = {
          name_fr: this.categoryForm.name_fr?.trim() || null,
          name_en: this.categoryForm.name_en?.trim() || null,
          name_es: this.categoryForm.name_es?.trim() || null,
          code: this.categoryForm.code?.trim() || null,
          icon: this.categoryForm.icon || 'mdi-cog-outline',
          color: this.categoryForm.color || '#2563EB',
          description: this.categoryForm.description?.trim() || null,
        };
        const saved = wasEdit
          ? await this.spareStore.updateCategory(this.editingCategory.id, payload)
          : await this.spareStore.createCategory(payload);

        if (saved && saved.id) {
          mitt.emit('model-changed', {
            model: 'SparePartCategory',
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(saved.id),
            record_data: saved,
            _local: true,
          });
        }
        this.categoryDialog = false;
        this.showSummarySnackbar({
          title: this.$t(wasEdit ? 'spare_part_category_updated_success' : 'spare_part_category_created_success'),
          partLabel: this.localizedCategoryName(saved),
          color: 'success',
        });
      } catch (err) {
        this.catFormError = err.response?.data?.message || this.$t('error_occurred');
      } finally {
        this.savingCategory = false;
      }
    },

    // Delete Flows (Single & Bulk)
    confirmDeletePart(part) {
      this.deleteType = 'part';
      this.deleteBulk = false;
      this.deleteTarget = part;
      this.deleteTargets = [];
      this.deleteDialog = true;
    },
    confirmBulkDeleteParts(items) {
      if (!Array.isArray(items) || items.length === 0) return;
      this.deleteType = 'part';
      this.deleteBulk = true;
      this.deleteTarget = null;
      this.deleteTargets = [...items];
      this.deleteDialog = true;
    },
    confirmDeleteCategory(cat) {
      this.deleteType = 'category';
      this.deleteBulk = false;
      this.deleteTarget = cat;
      this.deleteTargets = [];
      this.deleteDialog = true;
    },
    confirmBulkDeleteCategories(items) {
      if (!Array.isArray(items) || items.length === 0) return;
      this.deleteType = 'category';
      this.deleteBulk = true;
      this.deleteTarget = null;
      this.deleteTargets = [...items];
      this.deleteDialog = true;
    },
    async executeDelete() {
      if (this.deleteBulk) {
        if (!this.deleteTargets.length) return;
        this.deleting = true;
        const targets = [...this.deleteTargets];
        const ids = targets.map(t => Number(t.id)).filter(Boolean);
        try {
          if (this.deleteType === 'category') {
            const res = await this.spareStore.bulkDeleteCategories(ids);
            const count = Number(res?.deleted_count ?? ids.length);
            const names = targets.map(c => this.localizedCategoryName(c));
            const preview = names.slice(0, 3).join(', ') + (names.length > 3 ? ` +${names.length - 3}` : '');
            this.selectedCategoryIds = [];
            mitt.emit('model-changed', {
              model: 'SparePartCategory',
              action: 'deleted',
              record_id: 0,
              record_data: {
                deleted_ids: res?.deleted_ids || ids,
                deleted_count: count,
                code: `${count}×`,
                name: preview,
              },
              _local: true,
            });
            this.showSummarySnackbar({
              title: this.$t('spare_part_categories_deleted_success', { count }),
              partLabel: preview,
              detail: `${this.$t('spare_part_categories_title')}: -${count} ${this.$t('records')}`,
              actor: this.auth.user?.name || '',
              color: 'success',
            });
          } else {
            const res = await this.spareStore.bulkDeleteParts(ids);
            const count = Number(res?.deleted_count ?? ids.length);
            const labels = targets.map(p => p.reference || p.name || `#${p.id}`);
            const preview = labels.slice(0, 3).join(', ') + (labels.length > 3 ? ` +${labels.length - 3}` : '');
            this.selectedPartIds = [];
            mitt.emit('model-changed', {
              model: 'SparePart',
              action: 'deleted',
              record_id: 0,
              record_data: {
                deleted_ids: res?.deleted_ids || ids,
                deleted_count: count,
                reference: `${count}×`,
                name: preview,
              },
              _local: true,
            });
            this.showSummarySnackbar({
              title: this.$t('spare_parts_deleted_success', { count }),
              partLabel: preview,
              detail: `${this.$t('spare_parts_catalog')}: -${count} ${this.$t('records')}`,
              actor: this.auth.user?.name || '',
              color: 'success',
            });
          }
          this.deleteDialog = false;
          this.deleteBulk = false;
          this.deleteTarget = null;
          this.deleteTargets = [];
        } catch (err) {
          this.showSummarySnackbar({
            title: this.$t('error_occurred'),
            detail: err.response?.data?.message || '',
            color: 'error',
          });
        } finally {
          this.deleting = false;
        }
        return;
      }

      if (!this.deleteTarget) return;
      this.deleting = true;
      const target = this.deleteTarget;
      const targetId = Number(target.id);
      try {
        if (this.deleteType === 'category') {
          await this.spareStore.deleteCategory(targetId);
          this.selectedCategoryIds = this.selectedCategoryIds.filter(id => Number(id) !== targetId);
          mitt.emit('model-changed', {
            model: 'SparePartCategory',
            action: 'deleted',
            record_id: targetId,
            record_data: null,
            _local: true,
          });
          this.showSummarySnackbar({
            title: this.$t('spare_part_category_deleted_success'),
            partLabel: this.localizedCategoryName(target),
            actor: this.auth.user?.name || '',
            color: 'success',
          });
        } else {
          await this.spareStore.deletePart(targetId);
          this.selectedPartIds = this.selectedPartIds.filter(id => Number(id) !== targetId);
          mitt.emit('model-changed', {
            model: 'SparePart',
            action: 'deleted',
            record_id: targetId,
            record_data: null,
            _local: true,
          });
          this.showSummarySnackbar({
            title: this.$t('spare_part_deleted_success'),
            partLabel: `${target.reference} — ${target.name}`,
            actor: this.auth.user?.name || '',
            color: 'success',
          });
        }
        this.deleteDialog = false;
        this.deleteTarget = null;
      } catch (err) {
        this.showSummarySnackbar({
          title: this.$t('error_occurred'),
          detail: err.response?.data?.message || '',
          color: 'error',
        });
      } finally {
        this.deleting = false;
      }
    },

    // SpareDataTable Accessors & Totals
    getCatalogColumnValue(item, key) {
      if (!item) return '—';
      switch (key) {
        case 'reference':
          return item.reference || '—';
        case 'name':
          return item.name || '—';
        case 'category':
          return item.category ? this.localizedCategoryName(item.category) : '—';
        case 'location':
          return [item.warehouse?.name, item.bin_location].filter(Boolean).join(' • ') || '—';
        case 'supplier':
          return item.supplier?.name || '—';
        case 'current_stock':
          return this.$t(`spare_part_status_${item.stock_status || 'in_stock'}`);
        case 'unit_price':
          return `${this.main.formatDisplayNumber(item.unit_price)} ${this.main.currency}`;
        case 'stock_value':
          return `${this.main.formatDisplayNumber(item.stock_value)} ${this.main.currency}`;
        default:
          return item[key] ?? '—';
      }
    },
    getCatalogSortValue(item, key) {
      if (!item) return '';
      if (key === 'current_stock') return Number(item.current_stock || 0);
      if (key === 'unit_price') return Number(item.unit_price || 0);
      if (key === 'stock_value') return Number(item.stock_value || 0);
      if (key === 'category') return item.category ? this.localizedCategoryName(item.category) : '';
      if (key === 'location') return [item.warehouse?.name, item.bin_location].filter(Boolean).join(' ');
      if (key === 'supplier') return item.supplier?.name || '';
      return undefined;
    },
    getCatalogExportValue(item, key) {
      if (!item) return '—';
      if (key === 'reference') {
        return item.oem_reference ? `${item.reference} (OEM: ${item.oem_reference})` : (item.reference || '—');
      }
      if (key === 'name') {
        return [item.name, item.brand, item.machine_compatibility].filter(Boolean).join(' — ') || '—';
      }
      if (key === 'current_stock') {
        return `${this.main.formatDisplayNumber(item.current_stock)} ${item.unit || 'pcs'} (${this.$t(`spare_part_status_${item.stock_status || 'in_stock'}`)})`;
      }
      return this.getCatalogColumnValue(item, key);
    },
    getCatalogSearchText(item) {
      if (!item) return '';
      return [
        item.reference,
        item.oem_reference,
        item.barcode,
        item.name,
        item.brand,
        item.machine_compatibility,
        item.bin_location,
        item.notes,
        item.warehouse?.name,
        item.supplier?.name,
        item.category ? this.localizedCategoryName(item.category) : '',
        this.$t(`spare_part_condition_${item.condition || 'new'}`),
        this.$t(`spare_part_status_${item.stock_status || 'in_stock'}`),
      ]
        .filter(Boolean)
        .join(' ');
    },
    sumCatalogUnits(items) {
      const total = (items || []).reduce((acc, p) => acc + Number(p?.current_stock || 0), 0);
      return Math.round(total * 100) / 100;
    },
    sumCatalogValue(items) {
      const total = (items || []).reduce((acc, p) => acc + Number(p?.stock_value || 0), 0);
      return Math.round(total * 100) / 100;
    },
    countCatalogAlerts(items) {
      return (items || []).filter(p => p?.stock_status === 'low_stock' || p?.stock_status === 'out_of_stock').length;
    },
    conditionColor(cond) {
      if (cond === 'critical') return 'error';
      if (cond === 'refurbished') return 'warning';
      return '#2563EB';
    },

    getMovementColumnValue(item, key) {
      if (!item) return '—';
      switch (key) {
        case 'date':
          return this.main.formateDate(item.date) || '—';
        case 'reference':
          return item.reference || '—';
        case 'type':
          return this.$t(`spare_part_movement_${item.type || 'stock_out'}`);
        case 'spare_part':
          return item.spare_part
            ? `${item.spare_part.reference || ''} — ${item.spare_part.name || ''}`.trim()
            : `#${item.spare_part_id}`;
        case 'quantity_delta': {
          const delta = Number(item.quantity_delta || 0);
          return `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${item.spare_part?.unit || 'pcs'}`;
        }
        case 'context':
          return [
            item.recipient_name || item.workforce?.full_name || item.supplier?.name,
            item.section?.name,
            item.machine_name,
            item.work_order_ref ? `OT: ${item.work_order_ref}` : '',
            item.reason,
          ]
            .filter(Boolean)
            .join(' • ') || '—';
        case 'total_cost':
          return `${this.main.formatDisplayNumber(item.total_cost)} ${this.main.currency}`;
        case 'invoice_status': {
          const parts = [];
          if (item.supplier_invoice_id || item.supplier_invoice) {
            parts.push(`${this.$t('supplier_invoice')}: ${this.formatInvoiceBadge(item.supplier_invoice, item.supplier_invoice_id)}`);
          }
          if (item.client_invoice_id || item.client_invoice) {
            parts.push(`${this.$t('client_invoice')}: ${this.formatInvoiceBadge(item.client_invoice, item.client_invoice_id)}`);
          }
          return parts.length ? parts.join(' | ') : this.$t('not_invoiced');
        }
        default:
          return item[key] ?? '—';
      }
    },
    getMovementSortValue(item, key) {
      if (!item) return '';
      if (key === 'date') return `${item.date || ''}_${String(item.id || 0).padStart(8, '0')}`;
      if (key === 'type') return this.$t(`spare_part_movement_${item.type || 'stock_out'}`);
      if (key === 'quantity_delta') return Number(item.quantity_delta || 0);
      if (key === 'total_cost') return Number(item.total_cost || 0);
      if (key === 'invoice_status') return this.getMovementColumnValue(item, 'invoice_status');
      return undefined;
    },
    getMovementExportValue(item, key) {
      if (!item) return '—';
      if (key === 'quantity_delta') {
        const delta = Number(item.quantity_delta || 0);
        const unit = item.spare_part?.unit || 'pcs';
        return `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${unit} (${this.main.formatDisplayNumber(item.stock_before)} → ${this.main.formatDisplayNumber(item.stock_after)})`;
      }
      return this.getMovementColumnValue(item, key);
    },
    getMovementSearchText(item) {
      if (!item) return '';
      return [
        item.reference,
        item.date,
        this.main.formateDate(item.date),
        item.type,
        this.$t(`spare_part_movement_${item.type || 'stock_out'}`),
        item.spare_part?.reference,
        item.spare_part?.name,
        item.spare_part?.bin_location,
        item.recipient_name,
        item.workforce?.full_name,
        item.supplier?.name,
        item.section?.name,
        item.machine_name,
        item.work_order_ref,
        item.reason,
        item.notes,
        item.creator?.name,
        item.supplier_invoice_id || item.supplier_invoice
          ? `${this.$t('supplier_invoice')} ${this.formatInvoiceBadge(item.supplier_invoice, item.supplier_invoice_id)}`
          : '',
        item.client_invoice_id || item.client_invoice
          ? `${this.$t('client_invoice')} ${this.formatInvoiceBadge(item.client_invoice, item.client_invoice_id)}`
          : '',
        !item.supplier_invoice_id && !item.client_invoice_id ? this.$t('not_invoiced') : '',
      ]
        .filter(Boolean)
        .join(' ');
    },
    sumMovementDelta(items) {
      const total = (items || []).reduce((acc, m) => acc + Number(m?.quantity_delta || 0), 0);
      return Math.round(total * 100) / 100;
    },
    sumMovementCost(items) {
      const total = (items || []).reduce((acc, m) => acc + Number(m?.total_cost || 0), 0);
      return Math.round(total * 100) / 100;
    },
    countMovementsByType(items, type) {
      return (items || []).filter(m => m?.type === type).length;
    },
    formatSignedDelta(val) {
      const n = Number(val || 0);
      return `${n > 0 ? '+' : ''}${this.main.formatDisplayNumber(n)}`;
    },

    getCategoryColumnValue(item, key) {
      if (!item) return '—';
      if (key === 'name') return this.localizedCategoryName(item);
      if (key === 'code') return item.code || '—';
      if (key === 'parts_count') return String(item.parts_count ?? this.countPartsForCategory(item.id));
      return item[key] ?? '—';
    },
    getCategorySortValue(item, key) {
      if (!item) return '';
      if (key === 'name') return this.localizedCategoryName(item);
      if (key === 'parts_count') return Number(item.parts_count ?? this.countPartsForCategory(item.id));
      return undefined;
    },
    getCategoryExportValue(item, key) {
      if (!item) return '—';
      if (key === 'name' && item.description) {
        return `${this.localizedCategoryName(item)} (${item.description})`;
      }
      return this.getCategoryColumnValue(item, key);
    },
    getCategorySearchText(item) {
      if (!item) return '';
      return [
        item.name,
        item.name_fr,
        item.name_en,
        item.name_es,
        item.code,
        item.description,
      ]
        .filter(Boolean)
        .join(' ');
    },
    sumCategoryPartsCount(items) {
      return (items || []).reduce((acc, c) => acc + Number(c?.parts_count ?? this.countPartsForCategory(c?.id)), 0);
    },

    // Display Helpers
    localizedCategoryName(cat) {
      if (!cat) return '—';
      return cat[`name_${this.langCode}`] || cat.name_fr || cat.name_en || cat.name || `#${cat.id}`;
    },
    countPartsForCategory(catId) {
      return (this.spareStore.list || []).filter(p => Number(p.spare_part_category_id) === Number(catId)).length;
    },
    stockStatusColor(status) {
      if (status === 'out_of_stock') return 'error';
      if (status === 'low_stock') return 'warning';
      return 'success';
    },
    stockTextClass(status) {
      if (status === 'out_of_stock') return 'text-error';
      if (status === 'low_stock') return 'text-warning';
      return 'text-high-emphasis';
    },
    stockProgressValue(part) {
      const current = Number(part?.current_stock || 0);
      if (current <= 0) return 0;
      const max = Number(part?.max_stock || 0);
      const min = Number(part?.min_stock || 0);
      const ceiling = max > 0 ? max : (min > 0 ? min * 2 : current);
      if (ceiling <= 0) return 100;
      return Math.min(100, Math.max(4, Math.round((current / ceiling) * 100)));
    },
    movementColor(type) {
      if (type === 'stock_in') return 'success';
      if (type === 'return') return 'warning';
      if (type === 'adjustment') return '#1E40AF';
      return '#2563EB';
    },
    movementIcon(type) {
      if (type === 'stock_in') return 'mdi-package-variant-plus';
      if (type === 'return') return 'mdi-keyboard-return';
      if (type === 'adjustment') return 'mdi-tune-vertical';
      return 'mdi-export';
    },
    hexToRgba(hex, alpha = 0.14) {
      if (!hex || typeof hex !== 'string' || !hex.startsWith('#')) return `rgba(37, 99, 235, ${alpha})`;
      let clean = hex.slice(1);
      if (clean.length === 3) clean = clean.split('').map(c => c + c).join('');
      if (clean.length !== 6) return `rgba(37, 99, 235, ${alpha})`;
      const r = parseInt(clean.slice(0, 2), 16);
      const g = parseInt(clean.slice(2, 4), 16);
      const b = parseInt(clean.slice(4, 6), 16);
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },
  },
};
</script>

<style scoped>
.sp-main-card {
  font-family: 'Inter', sans-serif;
  overflow: hidden;
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}
.sp-hero {
  background: linear-gradient(135deg, #1E40AF 0%, #2563EB 40%, #60A5FA 100%);
  color: #ffffff;
}
.sp-hero-icon,
.sp-dialog-hero-icon {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}
.sp-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: 0.2px;
}
.sp-hero-actions {
  max-width: 100%;
  min-width: 0;
}
@media (max-width: 600px) {
  .sp-hero-icon {
    width: 40px;
    height: 40px;
    border-radius: 12px;
  }
  .sp-hero-title {
    font-size: 17px;
  }
  .sp-hero-actions {
    width: 100%;
  }
}
.sp-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
  gap: 12px;
}
.sp-kpi-card {
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
  transition: transform 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
}
.sp-kpi-card:hover {
  transform: translateY(-1px);
  border-color: rgba(37, 99, 235, 0.35) !important;
}
.sp-kpi-active-cobalt {
  border-color: #2563EB !important;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.18);
}
.sp-kpi-active-warning {
  border-color: #D97706 !important;
  box-shadow: 0 0 0 2px rgba(217, 119, 6, 0.18);
}
.sp-kpi-active-error {
  border-color: #DC2626 !important;
  box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.18);
}
.sp-kpi-pill {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.sp-filter-panel {
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}
.sp-date-range-field :deep(input),
.sp-date-range-field :deep(.v-field) {
  cursor: pointer;
}
.sp-datepicker-menu-card {
  min-width: 310px;
  max-width: 600px;
  border-color: rgba(37, 99, 235, 0.24) !important;
  background: rgb(var(--v-theme-surface));
  overflow: visible !important;
}
.sp-datepicker-menu-card :deep(.vc-container) {
  width: 100%;
  background: transparent;
  border: none;
}
.sp-datepicker-menu-card :deep(.vc-blue) {
  --vc-accent-50: #eff6ff;
  --vc-accent-100: #dbeafe;
  --vc-accent-200: #bfdbfe;
  --vc-accent-300: #93c5fd;
  --vc-accent-400: #60a5fa;
  --vc-accent-500: #3b82f6;
  --vc-accent-600: #2563eb;
  --vc-accent-700: #1d4ed8;
  --vc-accent-800: #1e40af;
  --vc-accent-900: #1e3a8a;
  --vc-highlight-solid-bg: #2563eb;
  --vc-highlight-solid-content-color: #ffffff;
  --vc-highlight-light-bg: rgba(37, 99, 235, 0.14);
  --vc-highlight-outline-border: #2563eb;
}
.sp-date-presets-wrap {
  max-width: 100%;
  overflow-x: auto;
}
.sp-actions-wrapper {
  white-space: nowrap;
  flex-wrap: nowrap;
}
.sp-expand-card {
  border-color: rgba(37, 99, 235, 0.18) !important;
  background: rgb(var(--v-theme-surface));
}
.sp-expand-section-title {
  font-size: 11px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  color: #2563EB;
  display: flex;
  align-items: center;
}
.sp-cat-icon-box {
  width: 32px;
  height: 32px;
  border-radius: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.sp-location-card {
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
  transition: border-color 0.16s ease, background-color 0.16s ease;
}
.sp-location-card:hover {
  border-color: rgba(37, 99, 235, 0.4) !important;
  background: rgba(37, 99, 235, 0.03);
}
.sp-delete-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(220, 38, 38, 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
}
.sp-color-swatch {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  border: 2px solid transparent;
  cursor: pointer;
  transition: transform 0.15s ease, border-color 0.15s ease;
}
.sp-color-swatch.is-selected {
  border-color: rgb(var(--v-theme-on-surface));
  transform: scale(1.15);
}
</style>
