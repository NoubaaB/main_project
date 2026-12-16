<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="onDialogUpdate"
    max-width="1120"
    width="95vw"
    scrollable
  >
    <v-card class="rounded-xl overflow-hidden bg-surface sp-history-card" elevation="16">
      <!-- Cobalt Hero Header -->
      <div class="sp-history-hero px-4 px-sm-5 py-3 text-white d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="sp-history-hero-icon flex-shrink-0">
            <v-icon size="24" color="white">mdi-history</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-truncate d-flex align-center ga-2 flex-wrap">
              <span>{{ activePart?.reference || '' }} — {{ activePart?.name || $t('spare_part_history') }}</span>
              <v-chip
                v-if="activePart"
                size="x-small"
                color="white"
                variant="outlined"
                class="font-weight-bold fnm-currency-num"
                style="border-color: rgba(255,255,255,0.45);"
              >
                {{ main.formatDisplayNumber(activePart.current_stock) }} {{ activePart.unit || 'pcs' }}
              </v-chip>
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.85;">
              {{ partSubtitle }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-btn
            v-if="viewMode === 'print'"
            v-print="printConfig"
            color="white"
            variant="flat"
            size="small"
            rounded="lg"
            class="font-weight-bold"
            style="color: #2563EB !important;"
            prepend-icon="mdi-printer"
          >
            {{ $t('print_now') }}
          </v-btn>
          <v-btn icon variant="text" color="white" size="small" @click="close">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>
      </div>

      <v-divider></v-divider>

      <!-- Sub-toolbar: Segmented View Switcher + Quick Stock Actions -->
      <div class="px-4 px-sm-5 py-3 border-b d-flex flex-wrap align-center justify-space-between ga-3 bg-surface">
        <SegmentedPillToggle
          v-model="viewMode"
          :items="[
            { value: 'ledger', label: $t('spare_part_movement_ledger'), icon: 'mdi-format-list-bulleted', badge: partMovements.length },
            { value: 'print', label: $t('spare_part_printable_bon'), icon: 'mdi-printer-outline' },
          ]"
          color="#2563EB"
          size="small"
        />

        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            v-if="canStockIn && activePart"
            size="small"
            color="success"
            variant="tonal"
            rounded="lg"
            prepend-icon="mdi-package-variant-plus"
            @click="$emit('open-stock-dialog', { part: activePart, mode: 'stock_in' })"
          >
            {{ $t('spare_part_mode_stock_in') }}
          </v-btn>
          <v-btn
            v-if="canStockOut && activePart && Number(activePart.current_stock || 0) > 0"
            size="small"
            color="#2563EB"
            variant="tonal"
            rounded="lg"
            prepend-icon="mdi-export"
            @click="$emit('open-stock-dialog', { part: activePart, mode: 'stock_out' })"
          >
            {{ $t('spare_part_mode_stock_out') }}
          </v-btn>
        </div>
      </div>

      <v-card-text class="pa-4 pa-sm-5">
        <!-- Part Executive Summary Strip -->
        <div v-if="activePart" class="sp-part-summary-grid mb-4">
          <div class="sp-summary-box rounded-xl border pa-3">
            <div class="text-caption text-medium-emphasis">{{ $t('spare_part_current_stock') }}</div>
            <div class="d-flex align-center ga-2 mt-1">
              <span class="text-h6 font-weight-bold fnm-currency-num text-high-emphasis">
                {{ main.formatDisplayNumber(activePart.current_stock) }} {{ activePart.unit || 'pcs' }}
              </span>
              <v-chip size="x-small" :color="stockStatusColor(activePart.stock_status)" variant="tonal" class="font-weight-bold">
                {{ $t(`spare_part_status_${activePart.stock_status || 'in_stock'}`) }}
              </v-chip>
            </div>
          </div>

          <div class="sp-summary-box rounded-xl border pa-3">
            <div class="text-caption text-medium-emphasis">{{ $t('spare_part_min_max_stock') }}</div>
            <div class="text-subtitle-1 font-weight-bold fnm-currency-num text-high-emphasis mt-1">
              {{ main.formatDisplayNumber(activePart.min_stock) }} / {{ activePart.max_stock != null ? main.formatDisplayNumber(activePart.max_stock) : '—' }}
              <span class="text-caption font-weight-normal">{{ activePart.unit || 'pcs' }}</span>
            </div>
          </div>

          <div class="sp-summary-box rounded-xl border pa-3">
            <div class="text-caption text-medium-emphasis">{{ $t('spare_part_unit_price') }}</div>
            <div class="text-subtitle-1 font-weight-bold fnm-currency-num text-high-emphasis mt-1">
              {{ main.formatDisplayNumber(activePart.unit_price) }} {{ main.currency }}
            </div>
          </div>

          <div class="sp-summary-box rounded-xl border pa-3">
            <div class="text-caption text-medium-emphasis">{{ $t('spare_part_stock_value') }}</div>
            <div class="text-subtitle-1 font-weight-bold fnm-currency-num text-success mt-1">
              {{ main.formatDisplayNumber(activePart.stock_value) }} {{ main.currency }}
            </div>
          </div>
        </div>

        <!-- TAB 1: MOVEMENT LEDGER -->
        <div v-if="viewMode === 'ledger'">
          <SpareDataTable
            table-key="spare_part_history_ledger"
            :items="typeFilteredMovements"
            :headers="ledgerHeaders"
            :loading="loading"
            color="#2563EB"
            :title="activePart ? `${activePart.reference} — ${activePart.name}` : $t('spare_part_movement_ledger')"
            :subtitle="$t('spare_part_movement_ledger')"
            icon="mdi-history"
            selectable
            expandable
            show-footer
            :fullscreen-in-dialog="true"
            v-model:selected="selectedMovementIds"
            v-model:search="searchQuery"
            :search-placeholder="$t('spare_part_search_movements')"
            :total-records-count="partMovements.length"
            :external-filter-count="typeFilter !== 'all' ? 1 : 0"
            :get-column-value="getLedgerColumnValue"
            :get-sort-value="getLedgerSortValue"
            :get-export-value="getLedgerExportValue"
            :get-search-text="getLedgerSearchText"
            :actions-width="84"
            :export-filename="ledgerExportFilename"
            :items-per-page="10"
            default-density="compact"
            max-height="380px"
            empty-icon="mdi-swap-vertical-bold"
            :empty-title="$t('spare_part_no_movements')"
            @clear-filters="clearLedgerFilters"
          >
            <template #toolbar-left-extra>
              <v-select
                v-model="typeFilter"
                :items="typeFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('spare_part_movement_type')"
                prepend-inner-icon="mdi-swap-vertical"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details
                style="min-width: 175px; max-width: 220px;"
              ></v-select>
            </template>

            <template #fullscreen-kpis="{ filteredItems, selected }">
              <v-chip
                v-if="activePart"
                size="small"
                variant="tonal"
                :color="stockStatusColor(activePart.stock_status)"
                class="font-weight-bold fnm-currency-num"
              >
                <v-icon start size="14">mdi-layers-triple-outline</v-icon>
                {{ main.formatDisplayNumber(activePart.current_stock) }} {{ activePart.unit || 'pcs' }}
              </v-chip>
              <v-chip size="small" variant="tonal" color="#2563EB" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-swap-vertical-bold</v-icon>
                {{ formatSignedDelta(sumLedgerDelta(filteredItems)) }} {{ activePart?.unit || 'pcs' }}
              </v-chip>
              <v-chip size="small" variant="tonal" color="success" class="font-weight-bold fnm-currency-num">
                <v-icon start size="14">mdi-cash-multiple</v-icon>
                {{ main.formatDisplayNumber(sumLedgerCost(filteredItems)) }} {{ main.currency }}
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
              <span class="text-caption font-weight-medium fnm-currency-num text-high-emphasis">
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
                {{ movementLabel(item.type) }}
              </v-chip>
            </template>

            <template #[`item.quantity_delta`]="{ item }">
              <div class="d-flex flex-column align-end">
                <span
                  class="font-weight-bold fnm-currency-num text-body-2"
                  :class="Number(item.quantity_delta) >= 0 ? 'text-success' : 'text-error'"
                >
                  {{ Number(item.quantity_delta) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(item.quantity_delta) }}
                  {{ activePart?.unit || 'pcs' }}
                </span>
                <span class="text-caption text-medium-emphasis fnm-currency-num">
                  {{ main.formatDisplayNumber(item.stock_before) }} → {{ main.formatDisplayNumber(item.stock_after) }}
                </span>
              </div>
            </template>

            <template #[`item.context`]="{ item }">
              <div class="text-caption text-start">
                <div v-if="item.recipient_name || item.workforce?.full_name" class="font-weight-medium text-high-emphasis text-truncate">
                  <v-icon size="12" color="#2563EB" class="mr-1">mdi-account-hard-hat-outline</v-icon>
                  {{ item.recipient_name || item.workforce?.full_name }}
                </div>
                <div v-else-if="item.supplier?.name" class="font-weight-medium text-high-emphasis text-truncate">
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

            <template #[`item.actions`]="{ item }">
              <div class="d-inline-flex align-center justify-center">
                <v-tooltip :text="$t('spare_part_print_voucher')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#2563EB"
                      @click.stop="openPrintableForMovement(item)"
                    >
                      <v-icon size="15">mdi-printer-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>

            <template #expanded-row="{ item }">
              <div class="sp-expand-card rounded-xl border pa-3 bg-surface">
                <v-row dense>
                  <v-col cols="12" md="4">
                    <div class="sp-expand-section-title mb-2">
                      <v-icon size="14" color="#2563EB" class="mr-1">mdi-swap-vertical-bold</v-icon>
                      {{ $t('spare_part_bon_movement_details') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_stock_before') }}:</span>
                        <span class="font-weight-semibold fnm-currency-num text-high-emphasis">
                          {{ main.formatDisplayNumber(item.stock_before) }} {{ activePart?.unit || 'pcs' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_movement_delta') }}:</span>
                        <span
                          class="font-weight-bold fnm-currency-num"
                          :class="Number(item.quantity_delta) >= 0 ? 'text-success' : 'text-error'"
                        >
                          {{ Number(item.quantity_delta) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(item.quantity_delta) }} {{ activePart?.unit || 'pcs' }}
                        </span>
                      </div>
                      <div class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('spare_part_stock_after') }}:</span>
                        <span class="font-weight-black fnm-currency-num text-high-emphasis">
                          {{ main.formatDisplayNumber(item.stock_after) }} {{ activePart?.unit || 'pcs' }}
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
                      <v-icon size="14" color="#2563EB" class="mr-1">mdi-account-hard-hat-outline</v-icon>
                      {{ $t('spare_part_assignment_reason') }}
                    </div>
                    <div class="d-flex flex-column ga-1 text-caption">
                      <div v-if="item.type === 'stock_in'" class="d-flex justify-space-between ga-2">
                        <span class="text-medium-emphasis">{{ $t('supplier') }}:</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ item.supplier?.name || activePart?.supplier?.name || '—' }}</span>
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
                      <v-icon size="14" color="#2563EB" class="mr-1">mdi-text-box-outline</v-icon>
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
                      <div class="d-flex align-center ga-1 mt-1">
                        <v-btn
                          size="x-small"
                          variant="tonal"
                          color="#2563EB"
                          rounded="lg"
                          prepend-icon="mdi-printer-outline"
                          @click="openPrintableForMovement(item)"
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
                <span class="erp-tfoot-metric__val">{{ formatSignedDelta(sumLedgerDelta(items)) }}</span>
                <span class="erp-tfoot-metric__unit">{{ activePart?.unit || 'pcs' }}</span>
              </div>
            </template>

            <template #[`footer.total_cost`]="{ items }">
              <div class="erp-tfoot-metric erp-tfoot-metric--money">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(sumLedgerCost(items)) }}</span>
                <span class="erp-tfoot-metric__unit">{{ main.currency }}</span>
              </div>
            </template>

            <template #no-data="{ hasFilters, clearFilters }">
              <div class="pa-6 text-center text-medium-emphasis">
                <v-icon size="38" color="#2563EB" class="mb-2">mdi-swap-vertical-bold</v-icon>
                <div class="text-subtitle-2 font-weight-bold text-high-emphasis">{{ $t('spare_part_no_movements') }}</div>
                <v-btn
                  v-if="hasFilters"
                  variant="tonal"
                  color="warning"
                  rounded="lg"
                  size="small"
                  class="mt-3"
                  prepend-icon="mdi-filter-off"
                  @click="clearFilters"
                >
                  {{ $t('clear_filters') }}
                </v-btn>
              </div>
            </template>
          </SpareDataTable>
        </div>

        <!-- TAB 2: PRINTABLE BON DE SORTIE / MOUVEMENT PIÈCE -->
        <div v-else>
          <!-- Print Controls -->
          <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4 pa-3 rounded-xl border bg-surface">
            <div class="d-flex flex-wrap align-center ga-3 flex-grow-1">
              <SegmentedPillToggle
                v-model="printScope"
                :items="[
                  { value: 'voucher', label: $t('spare_part_print_single_bon'), icon: 'mdi-receipt-text-outline' },
                  { value: 'ledger', label: $t('spare_part_print_full_card'), icon: 'mdi-file-table-outline' },
                ]"
                color="#2563EB"
                size="x-small"
              />

              <v-autocomplete
                v-if="printScope === 'voucher' && partMovements.length > 0"
                v-model="selectedMovementId"
                :items="movementPrintOptions"
                item-title="title"
                item-value="value"
                :label="$t('spare_part_select_voucher')"
                prepend-inner-icon="mdi-receipt-text-outline"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details
                style="min-width: 260px; max-width: 380px;"
              ></v-autocomplete>
            </div>

            <v-btn
              v-print="printConfig"
              color="#2563EB"
              variant="flat"
              rounded="lg"
              class="text-white font-weight-bold"
              prepend-icon="mdi-printer"
            >
              {{ $t('print_now') }}
            </v-btn>
          </div>

          <!-- Printable Paper Sheet Preview -->
          <div class="sp-print-preview-frame pa-3 pa-sm-5 rounded-xl border">
            <div id="spare-part-printable-bon" class="sp-bon-paper">
              <!-- Paper Header -->
              <div class="sp-bon-header d-flex align-start justify-space-between pb-3 mb-4">
                <div class="d-flex align-center ga-3">
                  <img
                    v-if="companyLogoUrl"
                    :src="companyLogoUrl"
                    alt="Logo"
                    class="sp-bon-logo"
                  />
                  <div>
                    <div class="sp-bon-company">{{ companySettings.companyName || 'Jupiter ERP' }}</div>
                    <div v-if="companySettings.companyAddress" class="sp-bon-meta">{{ companySettings.companyAddress }}</div>
                    <div class="sp-bon-meta">
                      <span v-if="companySettings.phoneNumber">Tél: {{ companySettings.phoneNumber }}</span>
                      <span v-if="companySettings.ice"> • ICE: {{ companySettings.ice }}</span>
                      <span v-if="companySettings.rc"> • RC: {{ companySettings.rc }}</span>
                    </div>
                  </div>
                </div>

                <div class="text-right">
                  <div class="sp-bon-badge">
                    {{ printDocumentTitle }}
                  </div>
                  <div v-if="printScope === 'voucher' && activeMovement" class="sp-bon-ref mt-1 fnm-currency-num">
                    N° {{ activeMovement.reference }}
                  </div>
                  <div class="sp-bon-meta mt-1">
                    {{ $t('date') }}: {{ printScope === 'voucher' && activeMovement ? main.formateDate(activeMovement.date) : main.formateDate(new Date()) }}
                  </div>
                </div>
              </div>

              <!-- Part Identification Strip -->
              <div v-if="activePart" class="sp-bon-section mb-4">
                <div class="sp-bon-section-title">{{ $t('spare_part_bon_part_info') }}</div>
                <table class="sp-bon-grid-table">
                  <tbody>
                    <tr>
                      <td class="lbl">{{ $t('spare_part_reference') }}</td>
                      <td class="val fnm-currency-num"><strong>{{ activePart.reference }}</strong></td>
                      <td class="lbl">{{ $t('spare_part_oem_ref') }}</td>
                      <td class="val">{{ activePart.oem_reference || '—' }}</td>
                    </tr>
                    <tr>
                      <td class="lbl">{{ $t('spare_part_name') }}</td>
                      <td class="val"><strong>{{ activePart.name }}</strong></td>
                      <td class="lbl">{{ $t('spare_part_brand') }}</td>
                      <td class="val">{{ activePart.brand || '—' }}</td>
                    </tr>
                    <tr>
                      <td class="lbl">{{ $t('category') }}</td>
                      <td class="val">{{ localizedCategoryName(activePart.category) }}</td>
                      <td class="lbl">{{ $t('warehouse') }} / {{ $t('spare_part_bin_location') }}</td>
                      <td class="val">{{ [activePart.warehouse?.name, activePart.bin_location].filter(Boolean).join(' • ') || '—' }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <!-- SINGLE VOUCHER VIEW (BON DE SORTIE / MOUVEMENT) -->
              <template v-if="printScope === 'voucher'">
                <div v-if="activeMovement" class="sp-bon-section mb-4">
                  <div class="sp-bon-section-title">{{ $t('spare_part_bon_movement_details') }}</div>
                  <table class="sp-bon-grid-table">
                    <tbody>
                      <tr>
                        <td class="lbl">{{ $t('spare_part_movement_type') }}</td>
                        <td class="val"><strong>{{ movementLabel(activeMovement.type) }}</strong></td>
                        <td class="lbl">{{ $t('quantity') }}</td>
                        <td class="val fnm-currency-num">
                          <strong>
                            {{ Number(activeMovement.quantity_delta) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(activeMovement.quantity_delta) }}
                            {{ activePart?.unit || 'pcs' }}
                          </strong>
                        </td>
                      </tr>
                      <tr>
                        <td class="lbl">{{ $t('spare_part_stock_before') }}</td>
                        <td class="val fnm-currency-num">{{ main.formatDisplayNumber(activeMovement.stock_before) }} {{ activePart?.unit || 'pcs' }}</td>
                        <td class="lbl">{{ $t('spare_part_stock_after') }}</td>
                        <td class="val fnm-currency-num"><strong>{{ main.formatDisplayNumber(activeMovement.stock_after) }} {{ activePart?.unit || 'pcs' }}</strong></td>
                      </tr>
                      <tr>
                        <td class="lbl">{{ $t('spare_part_unit_cost') }}</td>
                        <td class="val fnm-currency-num">{{ main.formatDisplayNumber(activeMovement.unit_cost) }} {{ main.currency }}</td>
                        <td class="lbl">{{ $t('spare_part_movement_value') }}</td>
                        <td class="val fnm-currency-num"><strong>{{ main.formatDisplayNumber(activeMovement.total_cost) }} {{ main.currency }}</strong></td>
                      </tr>
                      <tr v-if="activeMovement.type === 'stock_in'">
                        <td class="lbl">{{ $t('supplier') }}</td>
                        <td class="val" colspan="3">{{ activeMovement.supplier?.name || activePart?.supplier?.name || '—' }}</td>
                      </tr>
                      <tr v-else>
                        <td class="lbl">{{ $t('spare_part_technician') }} / {{ $t('spare_part_recipient_name') }}</td>
                        <td class="val">{{ activeMovement.recipient_name || activeMovement.workforce?.full_name || '—' }}</td>
                        <td class="lbl">{{ $t('section') }}</td>
                        <td class="val">{{ activeMovement.section?.name || '—' }}</td>
                      </tr>
                      <tr v-if="activeMovement.type !== 'stock_in'">
                        <td class="lbl">{{ $t('spare_part_machine_equipment') }}</td>
                        <td class="val">{{ activeMovement.machine_name || '—' }}</td>
                        <td class="lbl">{{ $t('spare_part_work_order_ref') }}</td>
                        <td class="val fnm-currency-num">{{ activeMovement.work_order_ref || '—' }}</td>
                      </tr>
                      <tr>
                        <td class="lbl">{{ $t('spare_part_reason') }}</td>
                        <td class="val" colspan="3">{{ activeMovement.reason || '—' }}</td>
                      </tr>
                      <tr v-if="activeMovement.notes">
                        <td class="lbl">{{ $t('notes') }}</td>
                        <td class="val" colspan="3">{{ activeMovement.notes }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <div v-else class="pa-6 text-center sp-bon-meta">
                  {{ $t('spare_part_no_movements') }}
                </div>
              </template>

              <!-- FULL LEDGER VIEW -->
              <template v-else>
                <div class="sp-bon-section mb-4">
                  <div class="sp-bon-section-title">{{ $t('spare_part_movement_ledger') }} ({{ partMovements.length }})</div>
                  <table class="sp-bon-list-table">
                    <thead>
                      <tr>
                        <th>{{ $t('date') }}</th>
                        <th>{{ $t('spare_part_voucher_ref') }}</th>
                        <th>{{ $t('spare_part_movement_type') }}</th>
                        <th class="text-right">{{ $t('quantity') }}</th>
                        <th class="text-right">{{ $t('spare_part_stock_after') }}</th>
                        <th>{{ $t('spare_part_recipient_or_supplier') }}</th>
                        <th>{{ $t('spare_part_machine_equipment') }}</th>
                        <th class="text-right">{{ $t('total') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="m in partMovements" :key="'p-' + m.id">
                        <td class="fnm-currency-num">{{ main.formateDate(m.date) }}</td>
                        <td class="fnm-currency-num">{{ m.reference }}</td>
                        <td>{{ movementLabel(m.type) }}</td>
                        <td class="text-right fnm-currency-num">
                          {{ Number(m.quantity_delta) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(m.quantity_delta) }}
                        </td>
                        <td class="text-right fnm-currency-num">{{ main.formatDisplayNumber(m.stock_after) }}</td>
                        <td>{{ m.recipient_name || m.workforce?.full_name || m.supplier?.name || '—' }}</td>
                        <td>{{ [m.section?.name, m.machine_name, m.work_order_ref].filter(Boolean).join(' • ') || '—' }}</td>
                        <td class="text-right fnm-currency-num">{{ main.formatDisplayNumber(m.total_cost) }} {{ main.currency }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </template>

              <!-- Signatures Row -->
              <div class="sp-bon-signatures mt-6 pt-4">
                <div class="sp-bon-sig-box">
                  <div class="sp-bon-sig-title">{{ $t('spare_part_sig_storekeeper') }}</div>
                  <div class="sp-bon-sig-sub">{{ activeMovement?.creator?.name || auth.user?.name || '' }}</div>
                  <div class="sp-bon-sig-line"></div>
                </div>
                <div class="sp-bon-sig-box">
                  <div class="sp-bon-sig-title">{{ $t('spare_part_sig_recipient') }}</div>
                  <div class="sp-bon-sig-sub">{{ activeMovement?.recipient_name || activeMovement?.workforce?.full_name || '—' }}</div>
                  <div class="sp-bon-sig-line"></div>
                </div>
                <div class="sp-bon-sig-box">
                  <div class="sp-bon-sig-title">{{ $t('spare_part_sig_maintenance') }}</div>
                  <div class="sp-bon-sig-sub">&nbsp;</div>
                  <div class="sp-bon-sig-line"></div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </v-card-text>

      <v-divider></v-divider>

      <v-card-actions class="pa-4 px-5 d-flex align-center justify-end">
        <v-btn variant="tonal" color="red-lighten-1" rounded="lg" @click="close">
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import print from 'vue3-print-nb';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import SpareDataTable from './SpareDataTable.vue';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSparePart } from '@/stores/SparePart';
import { useCompanySettings } from '@/stores/CompanySettings';

export default {
  name: 'SparePartHistoryDialog',
  directives: { print },
  components: { SegmentedPillToggle, SpareDataTable },
  props: {
    modelValue: { type: Boolean, default: false },
    part: { type: Object, default: null },
    initialMovement: { type: Object, default: null },
  },
  emits: ['update:modelValue', 'open-stock-dialog'],
  data() {
    return {
      loading: false,
      viewMode: 'ledger',
      printScope: 'voucher',
      selectedMovementId: null,
      selectedMovementIds: [],
      searchQuery: '',
      typeFilter: 'all',
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    spareStore() { return useSparePart(); },
    companySettings() { return useCompanySettings(); },
    canStockIn() { return this.auth.hasPermission('spare_parts.stock_in'); },
    canStockOut() { return this.auth.hasPermission('spare_parts.stock_out'); },
    langCode() { return this.main.lang?.short || this.main.lang?.code || 'fr'; },
    companyLogoUrl() {
      return this.companySettings.logoInvoiceBodyUrl || this.companySettings.logoInvoiceUrl || '';
    },
    activePart() {
      if (this.spareStore.currentPart && this.part && Number(this.spareStore.currentPart.id) === Number(this.part.id)) {
        return this.spareStore.currentPart;
      }
      if (this.part && this.part.id) {
        return this.spareStore.getPartById(this.part.id) || this.part;
      }
      return null;
    },
    partMovements() {
      if (Array.isArray(this.activePart?.movements)) {
        return this.activePart.movements;
      }
      const pId = Number(this.activePart?.id || 0);
      if (!pId) return [];
      return (this.spareStore.movements || []).filter(m => Number(m.spare_part_id) === pId);
    },
    partSubtitle() {
      if (!this.activePart) return '';
      const bits = [
        this.localizedCategoryName(this.activePart.category),
        this.activePart.warehouse?.name,
        this.activePart.bin_location,
        this.activePart.brand,
      ].filter(v => v && v !== '—');
      return bits.join(' • ');
    },
    typeFilterOptions() {
      return [
        { value: 'all', title: this.$t('all') },
        { value: 'stock_in', title: this.$t('spare_part_movement_stock_in') },
        { value: 'stock_out', title: this.$t('spare_part_movement_stock_out') },
        { value: 'return', title: this.$t('spare_part_movement_return') },
        { value: 'adjustment', title: this.$t('spare_part_movement_adjustment') },
      ];
    },
    typeFilteredMovements() {
      let rows = this.partMovements;
      if (this.typeFilter && this.typeFilter !== 'all') {
        rows = rows.filter(m => m.type === this.typeFilter);
      }
      return rows;
    },
    ledgerExportFilename() {
      const ref = (this.activePart?.reference || 'spare_part').replace(/[^a-zA-Z0-9_-]/g, '_');
      return `${ref}_movements`;
    },
    ledgerHeaders() {
      return [
        { title: this.$t('date'), key: 'date', align: 'center', width: 115, skeletonType: 'text', skeletonWidth: '72%' },
        { title: this.$t('spare_part_voucher_ref'), key: 'reference', align: 'center', width: 140, skeletonType: 'chip', skeletonWidth: 94 },
        { title: this.$t('spare_part_movement_type'), key: 'type', align: 'center', width: 135, skeletonType: 'chip', skeletonWidth: 92 },
        { title: this.$t('quantity'), key: 'quantity_delta', align: 'end', width: 150, skeletonType: 'text', skeletonWidth: '68%' },
        { title: this.$t('spare_part_assignment_reason'), key: 'context', align: 'start', width: 225, skeletonType: 'text' },
        { title: this.$t('total'), key: 'total_cost', align: 'end', width: 130, skeletonType: 'text', skeletonWidth: '70%' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: 84, skeletonType: 'actions', skeletonCount: 1 },
      ];
    },
    movementPrintOptions() {
      return this.partMovements.map(m => ({
        value: m.id,
        title: `${m.reference} (${this.movementLabel(m.type)} • ${this.main.formateDate(m.date)})`,
      }));
    },
    activeMovement() {
      if (this.selectedMovementId) {
        const found = this.partMovements.find(m => Number(m.id) === Number(this.selectedMovementId));
        if (found) return found;
      }
      return this.initialMovement || this.partMovements[0] || null;
    },
    printDocumentTitle() {
      if (this.printScope === 'ledger') {
        return this.$t('spare_part_bon_title_ledger');
      }
      const mType = this.activeMovement?.type || 'stock_out';
      return this.$t(`spare_part_bon_title_${mType}`);
    },
    printConfig() {
      return {
        id: 'spare-part-printable-bon',
        popTitle: `${this.activePart?.reference || 'SparePart'} - ${this.printDocumentTitle}`,
      };
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.openAndLoad();
      }
    },
    initialMovement(mv) {
      if (this.modelValue && mv?.id) {
        this.selectedMovementId = mv.id;
        this.viewMode = 'print';
        this.printScope = 'voucher';
      }
    },
  },
  methods: {
    async openAndLoad() {
      this.searchQuery = '';
      this.typeFilter = 'all';
      this.selectedMovementIds = [];
      if (this.initialMovement && this.initialMovement.id) {
        this.selectedMovementId = this.initialMovement.id;
        this.viewMode = 'print';
        this.printScope = 'voucher';
      } else {
        this.selectedMovementId = null;
        this.viewMode = 'ledger';
        this.printScope = 'voucher';
      }

      if (this.part && this.part.id) {
        this.loading = true;
        try {
          const detail = await this.spareStore.fetchPartDetail(this.part.id);
          if (detail?.movements?.length && !this.selectedMovementId) {
            this.selectedMovementId = detail.movements[0].id;
          }
        } catch (err) {
          console.error('[SparePartHistoryDialog] fetchPartDetail error:', err);
        } finally {
          this.loading = false;
        }
      }
    },
    openPrintableForMovement(mv) {
      this.selectedMovementId = mv.id;
      this.printScope = 'voucher';
      this.viewMode = 'print';
    },
    clearLedgerFilters() {
      this.searchQuery = '';
      this.typeFilter = 'all';
    },
    getLedgerColumnValue(item, key) {
      if (!item) return '—';
      switch (key) {
        case 'date':
          return this.main.formateDate(item.date) || '—';
        case 'reference':
          return item.reference || '—';
        case 'type':
          return this.movementLabel(item.type);
        case 'quantity_delta': {
          const delta = Number(item.quantity_delta || 0);
          return `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${this.activePart?.unit || 'pcs'}`;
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
        default:
          return item[key] ?? '—';
      }
    },
    getLedgerSortValue(item, key) {
      if (!item) return '';
      if (key === 'date') return `${item.date || ''}_${String(item.id || 0).padStart(8, '0')}`;
      if (key === 'type') return this.movementLabel(item.type);
      if (key === 'quantity_delta') return Number(item.quantity_delta || 0);
      if (key === 'total_cost') return Number(item.total_cost || 0);
      return undefined;
    },
    getLedgerExportValue(item, key) {
      if (!item) return '—';
      if (key === 'quantity_delta') {
        const delta = Number(item.quantity_delta || 0);
        const unit = this.activePart?.unit || 'pcs';
        return `${delta > 0 ? '+' : ''}${this.main.formatDisplayNumber(delta)} ${unit} (${this.main.formatDisplayNumber(item.stock_before)} → ${this.main.formatDisplayNumber(item.stock_after)})`;
      }
      return this.getLedgerColumnValue(item, key);
    },
    getLedgerSearchText(item) {
      if (!item) return '';
      return [
        item.reference,
        item.date,
        this.main.formateDate(item.date),
        item.type,
        this.movementLabel(item.type),
        item.recipient_name,
        item.workforce?.full_name,
        item.supplier?.name,
        item.section?.name,
        item.machine_name,
        item.work_order_ref,
        item.reason,
        item.notes,
        item.creator?.name,
      ]
        .filter(Boolean)
        .join(' ');
    },
    sumLedgerDelta(items) {
      const total = (items || []).reduce((acc, m) => acc + Number(m?.quantity_delta || 0), 0);
      return Math.round(total * 100) / 100;
    },
    sumLedgerCost(items) {
      const total = (items || []).reduce((acc, m) => acc + Number(m?.total_cost || 0), 0);
      return Math.round(total * 100) / 100;
    },
    formatSignedDelta(val) {
      const n = Number(val || 0);
      return `${n > 0 ? '+' : ''}${this.main.formatDisplayNumber(n)}`;
    },
    localizedCategoryName(cat) {
      if (!cat) return '—';
      return cat[`name_${this.langCode}`] || cat.name_fr || cat.name_en || cat.name || '—';
    },
    stockStatusColor(status) {
      if (status === 'out_of_stock') return 'error';
      if (status === 'low_stock') return 'warning';
      return 'success';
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
    movementLabel(type) {
      return this.$t(`spare_part_movement_${type || 'stock_out'}`);
    },
    onDialogUpdate(val) {
      if (!val) this.close();
    },
    close() {
      this.$emit('update:modelValue', false);
    },
  },
};
</script>

<style scoped>
.sp-history-hero {
  background: linear-gradient(135deg, #1E40AF 0%, #2563EB 40%, #60A5FA 100%);
}
.sp-history-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}
.sp-part-summary-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 12px;
}
.sp-summary-box {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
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
.sp-print-preview-frame {
  background: rgba(var(--v-theme-on-surface), 0.04);
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
  overflow-x: auto;
}
.sp-bon-paper {
  background: #ffffff;
  color: #0f172a;
  max-width: 840px;
  margin: 0 auto;
  padding: 28px 32px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 4px 20px rgba(15, 23, 42, 0.08);
  font-family: 'Inter', sans-serif;
}
.sp-bon-header {
  border-bottom: 2px solid #2563EB;
}
.sp-bon-logo {
  max-height: 54px;
  max-width: 140px;
  object-fit: contain;
}
.sp-bon-company {
  font-size: 16px;
  font-weight: 800;
  color: #1e293b;
}
.sp-bon-meta {
  font-size: 11px;
  color: #475569;
}
.sp-bon-badge {
  display: inline-block;
  background: #2563EB;
  color: #ffffff;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.5px;
  text-transform: uppercase;
  padding: 5px 12px;
  border-radius: 6px;
}
.sp-bon-ref {
  font-size: 14px;
  font-weight: 800;
  color: #1E40AF;
}
.sp-bon-section-title {
  font-size: 11px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: #1E40AF;
  margin-bottom: 6px;
}
.sp-bon-grid-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.sp-bon-grid-table td {
  padding: 6px 10px;
  border: 1px solid #cbd5e1;
}
.sp-bon-grid-table td.lbl {
  background: #f8fafc;
  color: #475569;
  font-weight: 600;
  width: 22%;
}
.sp-bon-grid-table td.val {
  color: #0f172a;
  width: 28%;
}
.sp-bon-list-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 11px;
}
.sp-bon-list-table th {
  background: #1E40AF;
  color: #ffffff;
  padding: 6px 8px;
  text-align: left;
  font-weight: 700;
  border: 1px solid #1E40AF;
}
.sp-bon-list-table td {
  padding: 5px 8px;
  border: 1px solid #cbd5e1;
  color: #0f172a;
}
.sp-bon-signatures {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 16px;
  border-top: 1px dashed #cbd5e1;
}
.sp-bon-sig-box {
  text-align: center;
}
.sp-bon-sig-title {
  font-size: 11px;
  font-weight: 700;
  color: #1e293b;
}
.sp-bon-sig-sub {
  font-size: 10px;
  color: #64748b;
  margin-top: 2px;
}
.sp-bon-sig-line {
  height: 44px;
  border-bottom: 1px solid #94a3b8;
  margin: 0 12px;
}

@media print {
  body * {
    visibility: hidden;
  }
  #spare-part-printable-bon,
  #spare-part-printable-bon * {
    visibility: visible;
  }
  #spare-part-printable-bon {
    position: absolute;
    left: 0;
    top: 0;
    width: 100% !important;
    max-width: 100% !important;
    box-shadow: none !important;
    border: none !important;
    padding: 0 !important;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  @page {
    size: A4 portrait;
    margin: 10mm;
  }
}
</style>
