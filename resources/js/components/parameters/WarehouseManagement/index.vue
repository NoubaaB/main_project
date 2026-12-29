<template>
  <v-card class="wm-card" elevation="0">
    <!-- Hero Header -->
    <div class="wm-hero">
      <div class="wm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="wm-hero-icon">
            <v-icon size="28" color="white">mdi-warehouse</v-icon>
          </div>
          <div>
            <div class="wm-hero-title">{{ $t('warehouse_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_warehouses_categories') }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Toolbar with SegmentedPillToggle (Activity Breakdown style) -->
    <div class="wm-toolbar-card mx-4 mt-3 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
      <div class="d-flex flex-wrap align-center ga-3">
        <SegmentedPillToggle
          v-model="activeTab"
          :items="[
            { value: 'warehouses', label: $t('warehouses'), icon: 'mdi-warehouse', badge: warehouses.length },
            { value: 'categories', label: $t('categories'), icon: 'mdi-tag-multiple-outline', badge: categories.length },
            { value: 'sejour', label: $t('sejour_rates'), icon: 'mdi-calendar-clock', badge: sejourRates.length }
          ]"
          color="#a21ee5"
        />
      </div>
    </div>

    <v-card-text class="pa-4">
      <!-- ============= WAREHOUSES TAB ============= -->
      <v-window v-model="activeTab">
        <v-window-item value="warehouses">
          <ErpDataTable
            table-key="param_warehouses"
            :items="filteredWarehouses"
            :total-records-count="warehouses.length"
            :headers="warehouseHeaders"
            :loading="loadingWarehouses"
            color="#a21ee5"
            :title="$t('warehouses')"
            :subtitle="$t('warehouse_management')"
            icon="mdi-warehouse"
            export-filename="warehouses"
            :actions-width="156"
            :external-filter-count="externalWarehouseFilterCount"
            :get-column-value="getWarehouseColumnValue"
            :get-sort-value="getWarehouseSortValue"
            :can-create="true"
            :create-label="$t('add_warehouse')"
            @clear-filters="clearWarehouseFilters"
            @create="openWarehouseDialog(null)"
          >
            <template #toolbar-left-extra>
              <SegmentedPillToggle
                v-model="stockRegimeFilter"
                size="small"
                :items="[
                  { value: 'all', label: $t('all_stock'), icon: 'mdi-layers-outline' },
                  { value: 'company', label: $t('company_stock'), icon: 'mdi-domain', badge: companyCount },
                  { value: 'third_party', label: $t('client_partner_stock'), icon: 'mdi-handshake-outline', badge: thirdPartyCount },
                  { value: 'spare_parts', label: $t('spare_parts_stock'), icon: 'mdi-tools', badge: sparePartsCount }
                ]"
                :color="stockRegimeFilter === 'spare_parts' ? '#2563EB' : (stockRegimeFilter === 'third_party' ? '#00838F' : '#a21ee5')"
              />
              <v-autocomplete
                v-model="partnerFilter"
                :items="partnerFilterOptions"
                item-title="title"
                item-value="key"
                :label="$t('filter_by_partner')"
                prepend-inner-icon="mdi-account-search-outline"
                variant="outlined"
                density="compact"
                rounded="pill"
                clearable
                color="#a21ee5"
                hide-details
                class="wm-partner-filter"
                style="min-width: 210px; max-width: 260px;"
              >
                <template #item="{ item, props }">
                  <v-list-item v-bind="props" :title="item.raw.name">
                    <template #prepend>
                      <v-icon size="16" :color="item.raw.kind === 'client' ? '#00838F' : '#E65100'">
                        {{ item.raw.kind === 'client' ? 'mdi-account-tie' : 'mdi-truck-outline' }}
                      </v-icon>
                    </template>
                    <template #append>
                      <v-chip size="x-small" :color="item.raw.kind === 'client' ? '#00838F' : '#E65100'" variant="tonal">
                        {{ item.raw.kind === 'client' ? $t('client') : $t('supplier') }}
                      </v-chip>
                    </template>
                  </v-list-item>
                </template>
              </v-autocomplete>
            </template>

            <template #toolbar-right-extra>
              <v-btn
                color="#a21ee5"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
                @click="openWarehouseDialog(null)"
              >
                {{ $t('add_warehouse') }}
              </v-btn>
            </template>

            <template #[`item.stock_type`]="{ item }">
              <v-chip :color="getStockTypeMeta(item).color" size="small" variant="tonal" class="font-weight-bold">
                <v-icon start size="14">{{ getStockTypeMeta(item).icon }}</v-icon>
                {{ getStockTypeMeta(item).label }}
              </v-chip>
            </template>
            <template #[`item.partner`]="{ item }">
              <span v-if="isSpareParts(item)" class="text-caption text-medium-emphasis">—</span>
              <div v-else-if="getLinkedPartnerInfo(item)" class="d-flex align-center justify-center flex-wrap ga-1">
                <v-chip
                  v-if="getLinkedPartnerInfo(item).clientName"
                  size="small"
                  color="#00838F"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="13">mdi-account-tie</v-icon>
                  {{ getLinkedPartnerInfo(item).clientName }}
                </v-chip>
                <v-chip
                  v-if="getLinkedPartnerInfo(item).supplierName"
                  size="small"
                  color="#E65100"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="13">mdi-truck-outline</v-icon>
                  {{ getLinkedPartnerInfo(item).supplierName }}
                </v-chip>
              </div>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>
            <template #[`item.warehouse_type`]="{ item }">
              <span v-if="isSpareParts(item) || !item.warehouse_type" class="text-caption text-medium-emphasis">—</span>
              <span v-else>{{ item.warehouse_type }}</span>
            </template>
            <template #[`item.has_sejour`]="{ item }">
              <span v-if="isSpareParts(item)" class="text-caption text-medium-emphasis">—</span>
              <v-chip v-else :color="item.has_sejour ? 'warning' : 'grey'" size="small" variant="tonal">{{ item.has_sejour ? $t('yes') : $t('no') }}</v-chip>
            </template>
            <template #[`item.allow_production_effect`]="{ item }">
              <span v-if="isSpareParts(item)" class="text-caption text-medium-emphasis">—</span>
              <v-chip v-else :color="item.allow_production_effect ? '#a21ee5' : 'grey'" size="small" variant="tonal">{{ item.allow_production_effect ? $t('yes') : $t('no') }}</v-chip>
            </template>
            <template #[`item.operation_service_fee`]="{ item }">
              <span v-if="isSpareParts(item) || !item.has_sejour" class="text-caption text-medium-emphasis">—</span>
              <span v-else class="fnm-currency-num">{{ item.operation_service_fee + ' DH' }}</span>
            </template>
            <template #[`item.category`]="{ item }">
              <v-chip v-if="item.category?.name" :color="categoryColor(item.category.name)" size="small" variant="tonal">{{ item.category.name }}</v-chip>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell d-flex align-center justify-center ga-1">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="openWarehouseDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteWarehouse(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <FileContextMenu
                  :sections="getWarehouseMenuSections(item)"
                  btn-color="#a21ee5"
                  btn-size="28"
                  :icon-size="15"
                />
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= CATEGORIES TAB ============= -->
        <v-window-item value="categories">
          <ErpDataTable
            table-key="param_warehouse_categories"
            :items="categories"
            :headers="categoryHeaders"
            :loading="loadingCategories"
            color="#a21ee5"
            :title="$t('categories')"
            :subtitle="$t('warehouse_management')"
            icon="mdi-tag-multiple-outline"
            export-filename="warehouse_categories"
            :actions-width="120"
            :get-column-value="getCategoryColumnValue"
            :get-sort-value="getCategorySortValue"
            :can-create="true"
            :create-label="$t('add_category')"
            @create="openCategoryDialog(null)"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#a21ee5"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
                @click="openCategoryDialog(null)"
              >
                {{ $t('add_category') }}
              </v-btn>
            </template>

            <template #[`item.warehouse_count`]="{ item }">
              <v-chip color="#a21ee5" size="small" variant="tonal" class="font-weight-bold fnm-currency-num">{{ item.warehouse_count || 0 }}</v-chip>
            </template>
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="openCategoryDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteCategory(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= SEJOUR RATES TAB ============= -->
        <v-window-item value="sejour">
          <v-row>
            <v-col cols="12" md="4">
              <!-- Warehouse selector + DatePicker range -->
              <v-autocomplete
                v-model="selectedSejourWarehouse"
                :items="sejourWarehouses"
                item-title="name"
                item-value="id"
                :label="$t('select_warehouse')"
                prepend-inner-icon="mdi-warehouse"
                chips
                density="compact"
                variant="outlined"
                rounded
                color="#a21ee5"
                class="mb-4"
                hide-details="auto"
                @update:model-value="fetchSejourRates"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" color="#a21ee5" variant="tonal">{{ item.title }}</v-chip>
                </template>
                <template #item="{ item, props }">
                  <v-list-item v-bind="props" :title="item.raw.name">
                    <template #append>
                      <v-chip
                        size="x-small"
                        :color="getStockTypeMeta(item.raw).color"
                        variant="tonal"
                      >
                        {{ isThirdParty(item.raw) ? (getLinkedPartnerSummary(item.raw) || $t('client_partner_stock')) : getStockTypeMeta(item.raw).label }}
                      </v-chip>
                    </template>
                  </v-list-item>
                </template>
              </v-autocomplete>

              <!-- Range Date Picker for rate config -->
              <template v-if="selectedSejourWarehouse">
                <v-switch
                  v-model="rateOpenEnded"
                  :label="$t('open_ended')"
                  color="warning"
                  density="compact"
                  hide-details
                  class="mb-2"
                ></v-switch>

                <DatePicker
                  :is-dark="main.is_dark"
                  v-model.range="rateDateRange"
                  mode="date"
                  color="purple"
                  :locale="main.lang.short"
                  expanded
                  v-if="!rateOpenEnded"
                />
                <DatePicker
                  :is-dark="main.is_dark"
                  v-model="rateDateRange.start"
                  mode="date"
                  color="purple"
                  :locale="main.lang.short"
                  expanded
                  v-if="rateOpenEnded"
                />
                <div class="text-center mt-3" role="group">
                  <v-chip color="#a21ee5" variant="tonal" class="mr-2">
                    <v-icon left small class="mr-2">mdi-calendar-start</v-icon>
                    <span>{{ main.formateDate(rateDateRange.start) }}</span>
                  </v-chip>
                  <v-divider vertical></v-divider>
                  <v-chip :color="rateOpenEnded ? 'warning' : '#a21ee5'" variant="tonal" class="ml-2">
                    <span>{{ rateOpenEnded ? $t('ongoing') : main.formateDate(rateDateRange.end) }}</span>
                    <v-icon left small class="ml-2">{{ rateOpenEnded ? 'mdi-infinity' : 'mdi-calendar-end' }}</v-icon>
                  </v-chip>
                </div>

                <!-- Overlap error -->
                <v-alert v-if="overlapError" type="error" variant="tonal" density="compact" class="mt-3" closable @click:close="overlapError = false">
                  {{ $t('date_overlap_error') }}
                </v-alert>

                <!-- Fee inputs -->
                <v-text-field
                  v-model.number="rateForm.weight_unit"
                  :label="$t('weight_unit') + ' (KG)'"
                  prepend-inner-icon="mdi-scale"
                  variant="outlined" density="compact" rounded color="#a21ee5" class="mt-4"
                  type="number" step="1" min="1" hide-details="auto"
                  suffix="KG"
                ></v-text-field>
                <v-text-field
                  v-model.number="rateForm.daily_rate_per_kg"
                  :label="$t('sejour_unit_price') + ' (DH/' + formatWeightUnit(rateForm.weight_unit) + ' KG)'"
                  prepend-inner-icon="mdi-cash"
                  variant="outlined" density="compact" rounded color="#a21ee5" class="mt-3"
                  type="number" step="0.0001" hide-details="auto"
                ></v-text-field>
                <v-text-field
                  v-model.number="rateForm.service_unit_price"
                  :label="$t('service_unit_price') + ' (DH/' + formatWeightUnit(rateForm.weight_unit) + ' KG)'"
                  prepend-inner-icon="mdi-cash-check"
                  variant="outlined" density="compact" rounded color="#a21ee5" class="mt-3"
                  type="number" step="0.0001" hide-details="auto"
                ></v-text-field>

                <div class="d-flex ga-3 mt-4">
                  <v-btn color="#a21ee5" prepend-icon="mdi-content-save" rounded block @click="saveRate" :loading="saving">
                    {{ editingRate ? $t('update_rate') : $t('add_rate') }}
                  </v-btn>
                </div>
                <v-btn v-if="editingRate" color="grey" variant="text" size="small" block class="mt-1" @click="cancelEditRate">
                  {{ $t('cancel') }}
                </v-btn>
              </template>
            </v-col>

            <v-col cols="12" md="8">
              <!-- Empty state when no warehouse selected -->
              <div v-if="!selectedSejourWarehouse" class="sejour-empty-state">
                <div class="sejour-empty-icon">
                  <v-icon size="64" color="grey-lighten-1">mdi-warehouse</v-icon>
                </div>
                <h3 class="text-h5 font-weight-bold mt-5 mb-2" style="color: rgba(var(--v-theme-on-surface), .75)">
                  {{ $t('no_warehouse_selected') }}
                </h3>
                <p class="text-body-1 text-medium-emphasis mx-auto" style="max-width: 420px; line-height: 1.7">
                  {{ $t('no_warehouse_selected_hint') }}
                </p>
                <v-icon size="32" color="#a21ee5" class="mt-4 sejour-empty-arrow">mdi-arrow-left-bold</v-icon>
              </div>

              <!-- Rates Table -->
              <ErpDataTable
                v-if="selectedSejourWarehouse"
                table-key="param_warehouse_sejour_rates"
                :items="sejourRates"
                :headers="rateHeaders"
                :loading="loadingRates"
                color="#a21ee5"
                :title="$t('sejour_rates')"
                :subtitle="selectedSejourWarehouseName"
                icon="mdi-calendar-clock"
                export-filename="warehouse_sejour_rates"
                max-height="calc(100vh - 340px)"
                :actions-width="110"
                :get-column-value="getRateColumnValue"
                :get-sort-value="getRateSortValue"
                :can-create="false"
              >
                <template #toolbar-right-extra>
                  <v-btn
                    color="#a21ee5"
                    variant="flat"
                    rounded="pill"
                    size="small"
                    prepend-icon="mdi-plus"
                    class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
                    @click="openRateDialog(null)"
                  >
                    {{ $t('add_rate') }}
                  </v-btn>
                </template>

                <template #[`item.start_date`]="{ item }">
                  {{ main.formateDate(item.start_date) }}
                </template>
                <template #[`item.end_date`]="{ item }">
                  <v-chip v-if="!item.end_date" color="warning" size="small" variant="tonal">
                    <v-icon start size="14">mdi-infinity</v-icon>{{ $t('ongoing') }}
                  </v-chip>
                  <span v-else>{{ main.formateDate(item.end_date) }}</span>
                </template>
                <template #[`item.daily_rate_per_kg`]="{ item }">
                  <span class="font-weight-bold fnm-currency-num" style="color:#a21ee5">{{ item.daily_rate_per_kg }} DH/{{ formatWeightUnit(item.weight_unit) }} KG</span>
                </template>
                <template #[`item.weight_unit`]="{ item }">
                  <v-chip color="#a21ee5" size="small" variant="tonal" class="font-weight-bold fnm-currency-num">{{ formatWeightUnit(item.weight_unit || 1000) }} KG</v-chip>
                </template>
                <template #[`item.service_unit_price`]="{ item }">
                  <span class="font-weight-bold fnm-currency-num" style="color:#a21ee5">{{ item.service_unit_price || 0 }} DH/{{ formatWeightUnit(item.weight_unit) }} KG</span>
                </template>
                <template #[`item.actions`]="{ item }">
                  <div class="param-actions-cell">
                    <v-tooltip :text="$t('edit')" location="top">
                      <template #activator="{ props }">
                        <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="openRateDialog(item)">
                          <v-icon size="15">mdi-pencil</v-icon>
                        </v-btn>
                      </template>
                    </v-tooltip>
                    <v-tooltip :text="$t('delete')" location="top">
                      <template #activator="{ props }">
                        <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteRate(item)">
                          <v-icon size="15">mdi-delete-outline</v-icon>
                        </v-btn>
                      </template>
                    </v-tooltip>
                  </div>
                </template>
              </ErpDataTable>
            </v-col>
          </v-row>
        </v-window-item>
      </v-window>
    </v-card-text>

    <!-- ============= WAREHOUSE DIALOG ============= -->
    <v-dialog v-model="warehouseDialog" max-width="740" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header" style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(255,255,255,0.2); color: #fff;">
                <v-icon size="24">mdi-warehouse</v-icon>
              </div>
              <div>
                <div class="param-dialog-title text-h6 font-weight-bold">{{ editingWarehouse ? $t('edit_warehouse') : $t('add_warehouse') }}</div>
                <div class="param-dialog-subtitle text-caption" style="opacity:.85">{{ $t('parameters') }} • {{ $t('warehouse_management') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="warehouseDialog = false" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <v-alert
            v-if="warehouseApiError"
            type="error"
            variant="tonal"
            density="compact"
            rounded="xl"
            closable
            class="mb-3 text-caption"
            @click:close="warehouseApiError = ''"
          >
            <div class="font-weight-bold">{{ warehouseApiError }}</div>
            <ul v-if="warehouseExtraValidationErrors.length" class="ps-4 mt-1 mb-0">
              <li v-for="(err, idx) in warehouseExtraValidationErrors" :key="idx">{{ err }}</li>
            </ul>
          </v-alert>

          <v-row dense>
            <v-col cols="12">
              <v-text-field
                v-model="warehouseForm.name"
                :label="$t('name') + ' *'"
                prepend-inner-icon="mdi-warehouse"
                variant="outlined"
                density="compact"
                rounded
                clearable
                color="#a21ee5"
                hide-details="auto"
                :error-messages="warehouseNameError || warehouseFieldErrors.name"
                @update:model-value="warehouseFieldErrors.name = null"
                class="mb-2"
              ></v-text-field>
            </v-col>

            <!-- Stock Regime Selector (Company Stock vs Client/Partner Stock vs Spare Parts Stock) -->
            <v-col cols="12" class="mb-2">
              <div class="text-caption font-weight-bold mb-2 d-flex align-center ga-1" style="color:#a21ee5">
                <v-icon size="16" color="#a21ee5">mdi-domain</v-icon>
                <span>{{ $t('stock_regime') }}</span>
              </div>
              <v-row dense>
                <v-col cols="12" sm="4">
                  <div
                    class="wm-regime-card pa-3 rounded-xl border cursor-pointer h-100"
                    :class="{ 'is-selected-company': normalizedFormStockType === 'company' }"
                    @click="setStockType('company')"
                  >
                    <div class="d-flex align-center justify-space-between mb-1">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="20" color="#a21ee5">mdi-domain</v-icon>
                        <span class="text-body-2 font-weight-bold">{{ $t('company_stock') }}</span>
                      </div>
                      <v-icon size="16" :color="normalizedFormStockType === 'company' ? '#a21ee5' : 'grey'">
                        {{ normalizedFormStockType === 'company' ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}
                      </v-icon>
                    </div>
                    <div class="text-caption text-medium-emphasis">{{ $t('company_stock_desc') }}</div>
                  </div>
                </v-col>
                <v-col cols="12" sm="4">
                  <div
                    class="wm-regime-card pa-3 rounded-xl border cursor-pointer h-100"
                    :class="{ 'is-selected-partner': normalizedFormStockType === 'third_party' }"
                    @click="setStockType('third_party')"
                  >
                    <div class="d-flex align-center justify-space-between mb-1">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="20" color="#00838F">mdi-handshake-outline</v-icon>
                        <span class="text-body-2 font-weight-bold">{{ $t('client_partner_stock') }}</span>
                      </div>
                      <v-icon size="16" :color="normalizedFormStockType === 'third_party' ? '#00838F' : 'grey'">
                        {{ normalizedFormStockType === 'third_party' ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}
                      </v-icon>
                    </div>
                    <div class="text-caption text-medium-emphasis">{{ $t('client_stock_desc') }}</div>
                  </div>
                </v-col>
                <v-col cols="12" sm="4">
                  <div
                    class="wm-regime-card pa-3 rounded-xl border cursor-pointer h-100"
                    :class="{ 'is-selected-spare-parts': normalizedFormStockType === 'spare_parts' }"
                    @click="setStockType('spare_parts')"
                  >
                    <div class="d-flex align-center justify-space-between mb-1">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="20" color="#2563EB">mdi-tools</v-icon>
                        <span class="text-body-2 font-weight-bold">{{ $t('spare_parts_stock') }}</span>
                      </div>
                      <v-icon size="16" :color="normalizedFormStockType === 'spare_parts' ? '#2563EB' : 'grey'">
                        {{ normalizedFormStockType === 'spare_parts' ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}
                      </v-icon>
                    </div>
                    <div class="text-caption text-medium-emphasis">{{ $t('spare_parts_stock_desc') }}</div>
                  </div>
                </v-col>
              </v-row>
            </v-col>

            <!-- Spare Parts Exclusive Scope Banner (when stock_type === 'spare_parts') -->
            <v-col v-if="normalizedFormStockType === 'spare_parts'" cols="12" class="mb-2">
              <v-alert
                color="#2563EB"
                variant="tonal"
                density="compact"
                rounded="xl"
                icon="mdi-tools"
                class="text-caption"
              >
                <div class="font-weight-bold mb-1">{{ $t('spare_parts_warehouse_scope_title') }}</div>
                <div>{{ $t('spare_parts_warehouse_scope_banner') }}</div>
              </v-alert>
            </v-col>

            <!-- Partner Link Controls (when stock_type === 'third_party') -->
            <v-col v-if="normalizedFormStockType === 'third_party'" cols="12" class="mb-2">
              <div class="pa-3 rounded-xl border" style="background: rgba(0, 131, 143, 0.04); border-color: rgba(0, 131, 143, 0.25) !important;">
                <div class="d-flex align-center ga-2 mb-2">
                  <v-icon size="18" color="#00838F">mdi-link-variant</v-icon>
                  <span class="text-caption font-weight-bold" style="color:#00838F">{{ $t('partner_link') }}</span>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="6">
                    <v-autocomplete
                      v-model="warehouseForm.client_id"
                      :items="clientOptions"
                      item-title="name"
                      item-value="id"
                      :label="$t('linked_client')"
                      :placeholder="$t('select_linked_client')"
                      prepend-inner-icon="mdi-account-tie"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      color="#00838F"
                      hide-details="auto"
                    ></v-autocomplete>
                  </v-col>
                  <v-col cols="12" sm="6">
                    <v-autocomplete
                      v-model="warehouseForm.supplier_id"
                      :items="supplierOptions"
                      item-title="name"
                      item-value="id"
                      :label="$t('linked_supplier')"
                      :placeholder="$t('select_linked_supplier')"
                      prepend-inner-icon="mdi-truck-outline"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      color="#E65100"
                      hide-details="auto"
                    ></v-autocomplete>
                  </v-col>
                </v-row>
              </div>
            </v-col>

            <v-col cols="12" :sm="normalizedFormStockType === 'spare_parts' ? 12 : 6">
              <v-select
                v-model="warehouseForm.warehouse_category_id"
                :items="categories"
                item-title="name"
                item-value="id"
                :label="$t('category')"
                prepend-inner-icon="mdi-tag-outline"
                variant="outlined"
                density="compact"
                rounded
                :color="normalizedFormStockType === 'spare_parts' ? '#2563EB' : '#a21ee5'"
                hide-details="auto"
                clearable
                class="mb-2"
              ></v-select>
            </v-col>
            <v-col v-if="normalizedFormStockType !== 'spare_parts'" cols="12" sm="6">
              <v-select
                v-model="warehouseForm.warehouse_type"
                :items="['FishType','GuanoType','PackageType']"
                :label="$t('warehouse_type')"
                prepend-inner-icon="mdi-shape"
                variant="outlined"
                density="compact"
                rounded
                color="#a21ee5"
                hide-details="auto"
                clearable
                class="mb-2"
              ></v-select>
            </v-col>
            <v-col cols="12">
              <v-textarea
                v-model="warehouseForm.description"
                :label="$t('description')"
                prepend-inner-icon="mdi-text"
                variant="outlined"
                density="compact"
                rounded
                clearable
                :color="normalizedFormStockType === 'spare_parts' ? '#2563EB' : '#a21ee5'"
                hide-details="auto"
                rows="2"
                class="mb-2"
              ></v-textarea>
            </v-col>

            <!-- Séjour Billing Section (Applies to Company & Client/Partner Merchandise Stock only) -->
            <v-col v-if="normalizedFormStockType !== 'spare_parts'" cols="12" class="mb-1">
              <div class="pa-3 rounded-xl border bg-surface">
                <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
                  <div>
                    <div class="text-body-2 font-weight-bold d-flex align-center ga-1">
                      <v-icon size="17" color="warning">mdi-calendar-clock</v-icon>
                      <span>{{ $t('has_sejour') }}</span>
                    </div>
                    <div class="text-caption text-medium-emphasis">{{ $t('sejour_applies_to_all_regimes_hint') }}</div>
                  </div>
                  <v-switch v-model="warehouseForm.has_sejour" color="warning" density="compact" hide-details></v-switch>
                </div>
                <v-expand-transition>
                  <div v-if="warehouseForm.has_sejour" class="mt-3">
                    <v-text-field
                      v-model.number="warehouseForm.operation_service_fee"
                      :label="$t('operation_service_fee') + ' (DH)'"
                      prepend-inner-icon="mdi-cash"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      color="#a21ee5"
                      hide-details="auto"
                      type="number"
                    ></v-text-field>
                  </div>
                </v-expand-transition>
              </div>
            </v-col>

            <v-col v-if="normalizedFormStockType !== 'spare_parts'" cols="12">
              <v-divider class="my-2"></v-divider>
              <div class="text-caption font-weight-bold mb-2" style="color:#a21ee5">{{ $t('enabled_fields') }}</div>
              <v-switch v-model="warehouseForm.allow_production_effect" :label="$t('allow_production_effect')" color="#a21ee5" density="compact" hide-details></v-switch>
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-spacer></v-spacer>
          <v-btn @click="warehouseDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn
            color="#a21ee5"
            variant="flat"
            rounded="lg"
            class="text-white text-capitalize font-weight-bold"
            @click="saveWarehouse"
            :loading="saving"
            :disabled="!(warehouseForm.name && warehouseForm.name.trim()) || !!warehouseNameError"
          >
            {{ $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= CATEGORY DIALOG ============= -->
    <v-dialog v-model="categoryDialog" max-width="480" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(162, 30, 229, 0.12); color: #a21ee5;">
              <v-icon size="22">mdi-tag-multiple-outline</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingCategory ? $t('edit_category') : $t('add_category') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('warehouse_categories') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="categoryDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-row dense>
            <v-col cols="12">
              <v-text-field v-model="categoryForm.name" :label="$t('name')" prepend-inner-icon="mdi-tag-outline" variant="outlined" density="compact" rounded clearable color="#a21ee5" hide-details="auto" :error-messages="categoryNameError" class="mb-2"></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea v-model="categoryForm.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded clearable color="#a21ee5" hide-details="auto" rows="3"></v-textarea>
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="categoryDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#a21ee5" variant="flat" rounded="lg" class="text-white text-capitalize font-weight-bold" @click="saveCategory" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= CONFIRM DELETE DIALOG ============= -->
    <v-dialog v-model="confirmDeleteDialog" max-width="440">
      <v-card class="param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(239, 68, 68, 0.12); color: #ef4444; width: 56px; height: 56px;">
            <v-icon size="28">mdi-trash-can-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            {{ $t('confirm_delete_message') }}
          </div>
          <div class="d-flex align-center ga-3 justify-center">
            <v-btn variant="tonal" rounded="lg" class="text-capitalize px-5" @click="confirmDeleteDialog = false">{{ $t('cancel') }}</v-btn>
            <v-btn color="error" variant="flat" rounded="lg" class="text-capitalize font-weight-bold px-6" elevation="2" @click="executeDelete">{{ $t('delete') }}</v-btn>
          </div>
        </div>
      </v-card>
    </v-dialog>
    <!-- Summary Snackbar (Rule 5) -->
    <v-snackbar v-model="snackbar.show" :timeout="5000" location="top right" color="surface" rounded="lg" elevation="12" min-width="320" max-width="420">
      <v-progress-linear :model-value="snackbarProgress" color="#a21ee5" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="snackbar.success ? 'success' : 'error'" class="mr-2">{{ snackbar.success ? 'mdi-check-circle' : 'mdi-alert-circle' }}</v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ snackbar.message }}</span>
      </div>
      <div v-if="snackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ snackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="snackbar.show = false"></v-btn>
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useWarehouse } from '@/stores/Warehouse';
import { useClient } from '@/stores/Client';
import { useSupplier } from '@/stores/Supplier';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import { normalizeStockType, isSparePartsWarehouse } from '@/utils/warehouseSelectHelper';

const warehouseMgmtTabMixin = createSegmentedTabMixin({
  routeNames: 'warehouse_management',
  prop: 'activeTab',
  defaultTab: 'warehouses',
  toQuery: (val) => (val === 'categories' || val === 'sejour' ? val : null),
  fromQuery: (q) => (q === 'categories' || q === 'sejour' ? q : 'warehouses'),
});

export default {
  name: 'WarehouseManagement',
  mixins: [warehouseMgmtTabMixin],
  components: { SegmentedPillToggle, ErpDataTable },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      activeTab: 'warehouses',
      warehouses: [],
      loadingWarehouses: false,
      warehouseDialog: false,
      editingWarehouse: null,
      warehouseApiError: '',
      warehouseFieldErrors: {},
      stockRegimeFilter: 'all',
      partnerFilter: null,
      warehouseForm: {
        name: '',
        description: '',
        warehouse_type: null,
        warehouse_category_id: null,
        stock_type: 'company',
        client_id: null,
        supplier_id: null,
        has_sejour: false,
        operation_service_fee: 0,
        allow_production_effect: false,
      },
      categories: [],
      loadingCategories: false,
      categoryDialog: false,
      editingCategory: null,
      categoryForm: { name: '', description: '' },
      selectedSejourWarehouse: null,
      sejourRates: [],
      loadingRates: false,
      editingRate: null,
      rateForm: { daily_rate_per_kg: 0, service_unit_price: 0, weight_unit: 1000 },
      rateDateRange: { start: new Date(), end: new Date() },
      rateOpenEnded: false,
      overlapError: false,
      confirmDeleteDialog: false,
      deleteTarget: null,
      deleteEntityType: null,
      saving: false,
      snackbar: { show: false, message: '', detail: '', success: true },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    warehouseStore() { return useWarehouse(); },
    clientStore() { return useClient(); },
    supplierStore() { return useSupplier(); },
    clientOptions() {
      return [...(this.clientStore.list || [])].sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
    },
    supplierOptions() {
      return [...(this.supplierStore.list || [])].sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
    },
    partnerFilterOptions() {
      const clients = this.clientOptions.map(c => ({
        key: `client:${c.id}`,
        id: c.id,
        kind: 'client',
        name: c.name,
        title: `${c.name} (${this.$t('client')})`,
      }));
      const suppliers = this.supplierOptions.map(s => ({
        key: `supplier:${s.id}`,
        id: s.id,
        kind: 'supplier',
        name: s.name,
        title: `${s.name} (${this.$t('supplier')})`,
      }));
      return [...clients, ...suppliers];
    },
    normalizedFormStockType() {
      return normalizeStockType(this.warehouseForm.stock_type);
    },
    warehouseExtraValidationErrors() {
      const errs = Object.values(this.warehouseFieldErrors || {})
        .flat()
        .map(v => String(v || '').trim())
        .filter(Boolean);
      return errs.filter(msg => msg !== this.warehouseApiError);
    },
    companyCount() {
      return this.warehouses.filter(w => normalizeStockType(w.stock_type) === 'company').length;
    },
    thirdPartyCount() {
      return this.warehouses.filter(w => normalizeStockType(w.stock_type) === 'third_party').length;
    },
    sparePartsCount() {
      return this.warehouses.filter(w => normalizeStockType(w.stock_type) === 'spare_parts').length;
    },
    warehouseHeaders() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('stock_type'), key: 'stock_type', align: 'center', width: 175, minWidth: 145, skeletonType: 'chip', skeletonWidth: 118 },
        { title: this.$t('linked_partner'), key: 'partner', align: 'center', width: 185, minWidth: 145, skeletonType: 'chips', skeletonCount: 1, skeletonWidth: 110 },
        { title: this.$t('description'), key: 'description', align: 'start', width: 210, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('category'), key: 'category', align: 'center', width: 140, minWidth: 115, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('warehouse_type'), key: 'warehouse_type', align: 'center', width: 145, minWidth: 120, skeletonType: 'text', skeletonWidth: 92 },
        { title: this.$t('has_sejour'), key: 'has_sejour', align: 'center', width: 125, minWidth: 105, skeletonType: 'chip', skeletonWidth: 64 },
        { title: this.$t('allow_production_effect'), key: 'allow_production_effect', align: 'center', width: 165, minWidth: 130, skeletonType: 'chip', skeletonWidth: 64 },
        { title: this.$t('operation_service_fee'), key: 'operation_service_fee', align: 'end', width: 165, minWidth: 130, skeletonType: 'text', skeletonWidth: 82 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 156, minWidth: 156, skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
    categoryHeaders() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start', width: 220, minWidth: 160, skeletonType: 'text' },
        { title: this.$t('description'), key: 'description', align: 'start', width: 320, minWidth: 180, skeletonType: 'text' },
        { title: this.$t('warehouses'), key: 'warehouse_count', align: 'center', width: 150, minWidth: 120, skeletonType: 'chip', skeletonWidth: 70 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 120, minWidth: 120, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    rateHeaders() {
      return [
        { title: this.$t('start_date'), key: 'start_date', align: 'center', width: 135, minWidth: 115, skeletonType: 'text', skeletonWidth: 92 },
        { title: this.$t('end_date'), key: 'end_date', align: 'center', width: 140, minWidth: 115, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('weight_unit'), key: 'weight_unit', align: 'center', width: 130, minWidth: 110, skeletonType: 'chip', skeletonWidth: 84 },
        { title: this.$t('sejour_unit_price'), key: 'daily_rate_per_kg', align: 'end', width: 175, minWidth: 140, skeletonType: 'text', skeletonWidth: 98 },
        { title: this.$t('service_unit_price'), key: 'service_unit_price', align: 'end', width: 175, minWidth: 140, skeletonType: 'text', skeletonWidth: 98 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 110, minWidth: 110, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    sejourWarehouses() {
      return this.warehouses.filter(w => w.has_sejour && !this.isSpareParts(w));
    },
    selectedSejourWarehouseName() {
      if (!this.selectedSejourWarehouse) return '';
      return this.warehouses.find(w => Number(w.id) === Number(this.selectedSejourWarehouse))?.name || '';
    },
    filteredWarehouses() {
      return this.warehouses.filter(item => {
        const st = normalizeStockType(item.stock_type);
        if (this.stockRegimeFilter === 'company' && st !== 'company') return false;
        if (this.stockRegimeFilter === 'third_party' && st !== 'third_party') return false;
        if (this.stockRegimeFilter === 'spare_parts' && st !== 'spare_parts') return false;
        if (this.partnerFilter) {
          const [kind, rawId] = String(this.partnerFilter).split(':');
          const id = Number(rawId);
          if (kind === 'client' && Number(item.client_id) !== id) return false;
          if (kind === 'supplier' && Number(item.supplier_id) !== id) return false;
        }
        return true;
      });
    },
    externalWarehouseFilterCount() {
      return (this.stockRegimeFilter !== 'all' ? 1 : 0) + (this.partnerFilter ? 1 : 0);
    },
    warehouseNameError() {
      const name = (this.warehouseForm.name || '').trim().toLowerCase();
      if (!name) return '';
      const dup = this.warehouses.find(w => w.name.toLowerCase() === name && (!this.editingWarehouse || w.id !== this.editingWarehouse.id));
      return dup ? this.$t('name_already_exists') : '';
    },
    categoryNameError() {
      const name = (this.categoryForm.name || '').trim().toLowerCase();
      if (!name) return '';
      const dup = this.categories.find(c => c.name.toLowerCase() === name && (!this.editingCategory || c.id !== this.editingCategory.id));
      return dup ? this.$t('name_already_exists') : '';
    },
  },
  mounted() {
    this._isActive = true;
    this.loadInitialData();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.loadInitialData(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onModelChanged);
    clearInterval(this.snackbarTimer);
  },
  methods: {
    formatNum(v) { return this.main.formatDisplayNumber(v); },
    async loadInitialData(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      await Promise.all([
        this.fetchWarehouses(),
        this.fetchCategories(),
        (!this.clientStore.list.length || force) ? this.clientStore.fetchClients() : Promise.resolve(),
        (!this.supplierStore.list.length || force) ? this.supplierStore.fetchSuppliers() : Promise.resolve(),
      ]);
      this._hasLoaded = true;
      this._lastWsSeq = getWsReconnectSeq();
    },
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(data);
      const isBulkEvent = Boolean(isBulk || isBulkSummary || (requiresRefresh && !recordId));
      const isRemote = !isLocal && this._isActive && data.actor_id && this.auth?.user?.id && Number(data.actor_id) !== Number(this.auth.user.id);
      if (model === 'Warehouse') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchWarehouses();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const res = patchUnscopedList(this.warehouses, { action, record_id: recordId, record_data: recordData });
          if (res.needsFullRefresh) {
            this.fetchWarehouses();
          } else if (this.selectedSejourWarehouse && Number(this.selectedSejourWarehouse) === Number(recordId)) {
            if (action === 'deleted' || isSparePartsWarehouse(recordData) || !recordData?.has_sejour) {
              this.selectedSejourWarehouse = null;
              this.sejourRates = [];
            }
          }
        }
        if (isRemote) {
          this.showSnackbar(true, this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), recordData?.name || this.$t('warehouse'));
        }
        return;
      }
      if (model === 'WarehouseCategory') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchCategories();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const res = patchUnscopedList(this.categories, { action, record_id: recordId, record_data: recordData });
          if (res.needsFullRefresh) {
            this.fetchCategories();
          } else if (action === 'updated' && recordData) {
            this.warehouses.forEach((w, idx) => {
              if (Number(w.warehouse_category_id) === Number(recordId)) {
                this.warehouses.splice(idx, 1, { ...w, category: recordData });
              }
            });
          }
        }
        if (isRemote) {
          this.showSnackbar(true, this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), recordData?.name || this.$t('category'));
        }
        return;
      }
      if (model === 'SejourRate') {
        if (this.selectedSejourWarehouse) {
          if (isBulkEvent || (action !== 'deleted' && !recordData)) {
            this.fetchSejourRates();
          } else if (action === 'deleted' || Number(recordData?.warehouse_id) === Number(this.selectedSejourWarehouse)) {
            const res = patchUnscopedList(this.sejourRates, { action, record_id: recordId, record_data: recordData });
            if (res.needsFullRefresh) this.fetchSejourRates();
          }
        }
        this._lastWsSeq = getWsReconnectSeq();
        if (isRemote) {
          this.showSnackbar(true, this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), this.$t('sejour_rates'));
        }
        return;
      }
      if (model === 'Client' && isBulkEvent) this.clientStore.fetchClients();
      if (model === 'Supplier' && isBulkEvent) this.supplierStore.fetchSuppliers();
    },
    isSpareParts(item) {
      return isSparePartsWarehouse(item);
    },
    isThirdParty(item) {
      return Boolean(item && normalizeStockType(item.stock_type) === 'third_party');
    },
    getStockTypeMeta(item) {
      const st = normalizeStockType(item?.stock_type);
      if (st === 'spare_parts') {
        return { color: '#2563EB', icon: 'mdi-tools', label: this.$t('spare_parts_stock') };
      }
      if (st === 'third_party') {
        return { color: '#00838F', icon: 'mdi-handshake-outline', label: this.$t('client_partner_stock') };
      }
      return { color: '#a21ee5', icon: 'mdi-domain', label: this.$t('company_stock') };
    },
    getWarehouseColumnValue(item, key) {
      const spare = this.isSpareParts(item);
      if (key === 'stock_type') return this.getStockTypeMeta(item).label;
      if (key === 'category') return item.category?.name || '—';
      if (spare && ['partner', 'warehouse_type', 'has_sejour', 'allow_production_effect', 'operation_service_fee'].includes(key)) {
        return '—';
      }
      if (key === 'has_sejour' || key === 'allow_production_effect') {
        return item[key] ? this.$t('yes') : this.$t('no');
      }
      if (key === 'partner') {
        const info = this.getLinkedPartnerInfo(item);
        if (!info) return '—';
        return [info.clientName, info.supplierName].filter(Boolean);
      }
      if (key === 'warehouse_type') {
        return item.warehouse_type || '—';
      }
      if (key === 'operation_service_fee') {
        return item.has_sejour ? `${item.operation_service_fee ?? 0} DH` : '—';
      }
      return item[key] ?? '';
    },
    getWarehouseSortValue(item, key) {
      const spare = this.isSpareParts(item);
      if (key === 'stock_type') return this.getStockTypeMeta(item).label;
      if (key === 'category') return item.category?.name || null;
      if (spare && ['partner', 'warehouse_type', 'has_sejour', 'allow_production_effect', 'operation_service_fee'].includes(key)) {
        return null;
      }
      if (key === 'has_sejour' || key === 'allow_production_effect') {
        return Boolean(item[key]);
      }
      if (key === 'partner') {
        return this.getLinkedPartnerSummary(item) || null;
      }
      if (key === 'warehouse_type') {
        return item.warehouse_type || null;
      }
      if (key === 'operation_service_fee') {
        return item.has_sejour ? Number(item.operation_service_fee || 0) : null;
      }
      return undefined;
    },
    getCategoryColumnValue(item, key) {
      if (key === 'warehouse_count') return String(item.warehouse_count ?? 0);
      return item[key] ?? '';
    },
    getCategorySortValue(item, key) {
      if (key === 'warehouse_count') return Number(item.warehouse_count ?? 0);
      return undefined;
    },
    getRateColumnValue(item, key) {
      if (key === 'start_date') return item.start_date ? this.main.formateDate(item.start_date) : '—';
      if (key === 'end_date') return item.end_date ? this.main.formateDate(item.end_date) : this.$t('ongoing');
      if (key === 'weight_unit') return `${this.formatWeightUnit(item.weight_unit || 1000)} KG`;
      if (key === 'daily_rate_per_kg') return `${item.daily_rate_per_kg ?? 0} DH/${this.formatWeightUnit(item.weight_unit)} KG`;
      if (key === 'service_unit_price') return `${item.service_unit_price ?? 0} DH/${this.formatWeightUnit(item.weight_unit)} KG`;
      return item[key] ?? '';
    },
    getRateSortValue(item, key) {
      if (key === 'start_date') {
        return item.start_date ? new Date(String(item.start_date).substring(0, 10) + 'T00:00:00').getTime() : null;
      }
      if (key === 'end_date') {
        return item.end_date ? new Date(String(item.end_date).substring(0, 10) + 'T00:00:00').getTime() : Number.MAX_SAFE_INTEGER;
      }
      if (key === 'weight_unit') return Number(item.weight_unit || 1000);
      if (key === 'daily_rate_per_kg') return Number(item.daily_rate_per_kg ?? 0);
      if (key === 'service_unit_price') return Number(item.service_unit_price ?? 0);
      return undefined;
    },
    clearWarehouseFilters() {
      this.stockRegimeFilter = 'all';
      this.partnerFilter = null;
    },
    setStockType(type) {
      const normalized = normalizeStockType(type);
      this.warehouseForm.stock_type = normalized;
      this.warehouseApiError = '';
      this.warehouseFieldErrors = {};
      if (normalized !== 'third_party') {
        this.warehouseForm.client_id = null;
        this.warehouseForm.supplier_id = null;
      }
      if (normalized === 'spare_parts') {
        this.warehouseForm.warehouse_type = null;
        this.warehouseForm.has_sejour = false;
        this.warehouseForm.operation_service_fee = 0;
        this.warehouseForm.allow_production_effect = false;
      }
    },
    getLinkedPartnerInfo(item) {
      if (!item || normalizeStockType(item.stock_type) !== 'third_party') return null;
      const clientName = item.client?.name || (item.client_id ? this.clientStore.list.find(c => Number(c.id) === Number(item.client_id))?.name : null) || null;
      const supplierName = item.supplier?.name || (item.supplier_id ? this.supplierStore.list.find(s => Number(s.id) === Number(item.supplier_id))?.name : null) || null;
      if (!clientName && !supplierName) return null;
      return { clientName, supplierName };
    },
    getLinkedPartnerSummary(item) {
      const info = this.getLinkedPartnerInfo(item);
      if (!info) return '';
      return [info.clientName, info.supplierName].filter(Boolean).join(' • ');
    },
    formatWeightUnit(v) {
      const n = Number(v) || 1000;
      return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 }).format(n);
    },
    categoryColor(cat) {
      if (!cat) return 'grey';
      const c = cat.toLowerCase();
      if (c === 'local') return 'success';
      if (c === 'foreign') return '#a21ee5';
      if (c === 'client') return '#00838F';
      return '#a21ee5';
    },

    // -- Warehouses --
    async fetchWarehouses() {
      this.loadingWarehouses = true;
      try {
        this.warehouses = await this.warehouseStore.fetchWarehouses();
      } catch (e) { console.error(e); }
      this.loadingWarehouses = false;
    },
    openWarehouseDialog(item) {
      this.editingWarehouse = item;
      this.warehouseApiError = '';
      this.warehouseFieldErrors = {};
      const st = item ? normalizeStockType(item.stock_type) : 'company';
      const isThirdParty = st === 'third_party';
      const isSpareParts = st === 'spare_parts';
      this.warehouseForm = item
        ? {
            name: item.name,
            description: item.description,
            warehouse_type: isSpareParts ? null : item.warehouse_type,
            warehouse_category_id: item.warehouse_category_id,
            stock_type: st,
            client_id: isThirdParty ? (item.client_id ?? null) : null,
            supplier_id: isThirdParty ? (item.supplier_id ?? null) : null,
            has_sejour: isSpareParts ? false : Boolean(item.has_sejour),
            operation_service_fee: isSpareParts ? 0 : (item.operation_service_fee || 0),
            allow_production_effect: isSpareParts ? false : Boolean(item.allow_production_effect),
          }
        : {
            name: '',
            description: '',
            warehouse_type: null,
            warehouse_category_id: null,
            stock_type: 'company',
            client_id: null,
            supplier_id: null,
            has_sejour: false,
            operation_service_fee: 0,
            allow_production_effect: false,
          };
      this.warehouseDialog = true;
    },
    buildWarehouseDetail(wh) {
      const regime = this.getStockTypeMeta(wh).label;
      const partner = this.getLinkedPartnerSummary(wh);
      const sejour = !this.isSpareParts(wh) && wh.has_sejour ? this.$t('has_sejour') : '';
      return [wh.name, regime, partner, sejour].filter(Boolean).join(' • ');
    },
    async saveWarehouse() {
      if (!(this.warehouseForm.name && this.warehouseForm.name.trim()) || this.warehouseNameError) return;
      this.saving = true;
      this.warehouseApiError = '';
      this.warehouseFieldErrors = {};
      const stockType = normalizeStockType(this.warehouseForm.stock_type);
      const isThirdParty = stockType === 'third_party';
      const isSpareParts = stockType === 'spare_parts';
      const payload = {
        ...this.warehouseForm,
        name: String(this.warehouseForm.name).trim(),
        stock_type: stockType,
        client_id: isThirdParty ? (this.warehouseForm.client_id || null) : null,
        supplier_id: isThirdParty ? (this.warehouseForm.supplier_id || null) : null,
        warehouse_type: isSpareParts ? null : (this.warehouseForm.warehouse_type || null),
        has_sejour: isSpareParts ? false : Boolean(this.warehouseForm.has_sejour),
        operation_service_fee: isSpareParts ? 0 : (this.warehouseForm.has_sejour ? Number(this.warehouseForm.operation_service_fee || 0) : 0),
        allow_production_effect: isSpareParts ? false : Boolean(this.warehouseForm.allow_production_effect),
      };
      try {
        if (this.editingWarehouse) {
          const updated = await this.warehouseStore.updateWarehouse(this.editingWarehouse.id, payload);
          if (updated && updated.id) {
            const wsPayload = { action: 'updated', record_id: Number(updated.id), record_data: updated };
            if (this.warehouses !== this.warehouseStore.list) patchUnscopedList(this.warehouses, wsPayload);
            if (this.selectedSejourWarehouse && Number(this.selectedSejourWarehouse) === Number(updated.id)) {
              if (isSparePartsWarehouse(updated) || !updated.has_sejour) {
                this.selectedSejourWarehouse = null;
                this.sejourRates = [];
              }
            }
            mitt.emit('model-changed', { model: 'Warehouse', ...wsPayload, _local: true });
          }
          this.showSnackbar(true, this.$t('warehouse_updated'), this.buildWarehouseDetail(updated || payload));
        } else {
          const created = await this.warehouseStore.createWarehouse(payload);
          if (created && created.id) {
            const wsPayload = { action: 'created', record_id: Number(created.id), record_data: created };
            if (this.warehouses !== this.warehouseStore.list) patchUnscopedList(this.warehouses, wsPayload);
            mitt.emit('model-changed', { model: 'Warehouse', ...wsPayload, _local: true });
          }
          this.showSnackbar(true, this.$t('warehouse_created'), this.buildWarehouseDetail(created || payload));
        }
        this.warehouseDialog = false;
      } catch (e) {
        console.error(e);
        const resData = e.response?.data || {};
        const errors = resData.errors && typeof resData.errors === 'object' ? resData.errors : {};
        this.warehouseFieldErrors = errors;
        const firstFieldErr = Object.values(errors).flat().find(Boolean);
        this.warehouseApiError = resData.message || firstFieldErr || this.$t('error_occurred');
        this.showSnackbar(false, this.$t('error_occurred'), this.warehouseApiError);
      }
      this.saving = false;
    },
    async deleteWarehouse(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'warehouse';
      this.confirmDeleteDialog = true;
    },

    // -- Categories --
    async fetchCategories() {
      this.loadingCategories = true;
      try {
        this.categories = await this.warehouseStore.fetchCategories(true);
      } catch (e) { console.error(e); }
      this.loadingCategories = false;
    },
    openCategoryDialog(item) {
      this.editingCategory = item;
      this.categoryForm = item
        ? { name: item.name, description: item.description }
        : { name: '', description: '' };
      this.categoryDialog = true;
    },
    async saveCategory() {
      if (this.categoryNameError) return;
      this.saving = true;
      try {
        const wasEditCat = Boolean(this.editingCategory);
        const res = wasEditCat
          ? await axios.put(`/api/warehouse-categories/${this.editingCategory.id}`, this.categoryForm)
          : await axios.post('/api/warehouse-categories', this.categoryForm);
        const saved = res.data?.warehouse_category || res.data?.category || res.data?.data || res.data;
        if (saved && saved.id) {
          const wsPayload = { action: wasEditCat ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.categories, wsPayload);
          if (this.warehouseStore.categories !== this.categories && Array.isArray(this.warehouseStore.categories)) {
            patchUnscopedList(this.warehouseStore.categories, wsPayload);
          }
          if (wasEditCat) {
            this.warehouses.forEach((w, idx) => {
              if (Number(w.warehouse_category_id) === Number(saved.id)) {
                this.warehouses.splice(idx, 1, { ...w, category: saved });
              }
            });
          }
          mitt.emit('model-changed', { model: 'WarehouseCategory', ...wsPayload, _local: true });
        } else {
          this.fetchCategories();
        }
        this.showSnackbar(true, this.$t(wasEditCat ? 'category_updated' : 'category_created'), this.categoryForm.name);
        this.categoryDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(false, this.$t('error_occurred'), e.response?.data?.message || '');
      }
      this.saving = false;
    },
    async deleteCategory(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'category';
      this.confirmDeleteDialog = true;
    },

    // -- Sejour Rates --
    async fetchSejourRates() {
      if (!this.selectedSejourWarehouse) return;
      this.loadingRates = true;
      this.sejourResult = null;
      try {
        const res = await axios.get(`/api/warehouses/${this.selectedSejourWarehouse}/sejour-rates`);
        this.sejourRates = res.data.rates || [];
      } catch (e) { console.error(e); }
      this.loadingRates = false;
    },
    openRateDialog(item) {
      this.editingRate = item;
      this.overlapError = false;
      if (item) {
        this.rateOpenEnded = !item.end_date;
        const startStr = String(item.start_date || '').substring(0, 10);
        const endStr = item.end_date ? String(item.end_date).substring(0, 10) : '';
        this.rateDateRange = {
          start: startStr ? new Date(startStr + 'T00:00:00') : new Date(),
          end: endStr ? new Date(endStr + 'T00:00:00') : new Date(),
        };
        this.rateForm = { daily_rate_per_kg: item.daily_rate_per_kg, service_unit_price: item.service_unit_price || 0, weight_unit: item.weight_unit || 1000 };
      } else {
        this.rateOpenEnded = false;
        this.rateForm = { daily_rate_per_kg: 0, service_unit_price: 0, weight_unit: 1000 };
        this.rateDateRange = { start: new Date(), end: new Date() };
      }
    },
    cancelEditRate() {
      this.editingRate = null;
      this.rateOpenEnded = false;
      this.overlapError = false;
      this.rateForm = { daily_rate_per_kg: 0, service_unit_price: 0, weight_unit: 1000 };
      this.rateDateRange = { start: new Date(), end: new Date() };
    },
    formatDateForApi(d) {
      if (!d) return null;
      if (typeof d === 'string') return d.substring(0, 10);
      const dt = d instanceof Date ? d : new Date(d);
      if (isNaN(dt.getTime())) return null;
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    async saveRate() {
      this.saving = true;
      this.overlapError = false;
      try {
        const payload = {
          start_date: this.formatDateForApi(this.rateDateRange.start),
          end_date: this.rateOpenEnded ? null : this.formatDateForApi(this.rateDateRange.end),
          daily_rate_per_kg: this.rateForm.daily_rate_per_kg,
          service_unit_price: this.rateForm.service_unit_price,
          weight_unit: this.rateForm.weight_unit,
        };
        const whName = this.warehouses.find(w => Number(w.id) === Number(this.selectedSejourWarehouse))?.name || '';
        const detail = [whName, payload.start_date, payload.end_date || this.$t('ongoing')].filter(Boolean).join(' • ');
        const wasEditRate = Boolean(this.editingRate);
        const res = wasEditRate
          ? await axios.put(`/api/warehouses/sejour-rates/${this.editingRate.id}`, payload)
          : await axios.post(`/api/warehouses/${this.selectedSejourWarehouse}/sejour-rates`, payload);
        const savedRate = res.data?.rate || res.data?.sejour_rate || res.data?.data;
        if (savedRate && savedRate.id) {
          const wsPayload = { action: wasEditRate ? 'updated' : 'created', record_id: Number(savedRate.id), record_data: savedRate };
          patchUnscopedList(this.sejourRates, wsPayload);
          mitt.emit('model-changed', { model: 'SejourRate', ...wsPayload, _local: true });
        } else {
          this.fetchSejourRates();
        }
        this.showSnackbar(true, this.$t(wasEditRate ? 'rate_updated' : 'rate_created'), detail);
        this.cancelEditRate();
      } catch (e) {
        if (e.response && e.response.status === 422 && e.response.data?.error === 'date_overlap') {
          this.overlapError = true;
        }
        console.error(e);
        this.showSnackbar(false, this.$t('error_occurred'), e.response?.data?.message || '');
      }
      this.saving = false;
    },
    async deleteRate(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'rate';
      this.confirmDeleteDialog = true;
    },
    async executeDelete() {
      this.confirmDeleteDialog = false;
      const item = this.deleteTarget;
      if (!item) return;
      try {
        if (this.deleteEntityType === 'warehouse') {
          await this.warehouseStore.deleteWarehouse(item.id);
          const wsPayload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          if (this.warehouses !== this.warehouseStore.list) patchUnscopedList(this.warehouses, wsPayload);
          if (this.selectedSejourWarehouse && Number(this.selectedSejourWarehouse) === Number(item.id)) {
            this.selectedSejourWarehouse = null;
            this.sejourRates = [];
          }
          mitt.emit('model-changed', { model: 'Warehouse', ...wsPayload, _local: true });
          this.showSnackbar(true, this.$t('warehouse_deleted'), item.name || '');
        } else if (this.deleteEntityType === 'category') {
          await axios.delete(`/api/warehouse-categories/${item.id}`);
          const wsPayload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.categories, wsPayload);
          if (this.warehouseStore.categories !== this.categories && Array.isArray(this.warehouseStore.categories)) {
            patchUnscopedList(this.warehouseStore.categories, wsPayload);
          }
          mitt.emit('model-changed', { model: 'WarehouseCategory', ...wsPayload, _local: true });
          this.showSnackbar(true, this.$t('category_deleted'), item.name || '');
        } else if (this.deleteEntityType === 'rate') {
          await axios.delete(`/api/warehouses/sejour-rates/${item.id}`);
          const wsPayload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.sejourRates, wsPayload);
          mitt.emit('model-changed', { model: 'SejourRate', ...wsPayload, _local: true });
          this.showSnackbar(true, this.$t('rate_deleted'), item.start_date || '');
        }
      } catch (e) {
        console.error(e);
        this.showSnackbar(false, this.$t('error_occurred'), e.response?.data?.message || '');
      }
      this.deleteTarget = null;
      this.deleteEntityType = null;
    },
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.showSnackbar(true, this.$t('copy_success'), String(text));
        }).catch(() => {
          this.showSnackbar(false, String(text));
        });
      }
    },
    getWarehouseMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions
      const commonItems = [
        {
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: '#a21ee5',
          action: () => this.openWarehouseDialog(item)
        },
        {
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: '#a21ee5',
          action: () => this.copyToClipboard(item.name)
        }
      ];

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Workflows & Stock
      sections.push({
        key: 'workflows',
        subheader: this.$t('workflows_quality'),
        items: [
          this.isSpareParts(item)
            ? {
                title: this.$t('spare_parts'),
                icon: 'mdi-tools',
                color: '#2563EB',
                action: () => this.$router.push({ name: 'spare_parts_management' })
              }
            : {
                title: this.$t('warehouses'),
                icon: 'mdi-warehouse',
                color: '#a21ee5',
                shortcut: 'Alt + W',
                action: () => this.$router.push({ path: '/warehouses' })
              }
        ]
      });

      // 3. Danger Zone
      sections.push({
        key: 'danger',
        subheader: this.$t('danger_zone'),
        items: [
          {
            title: this.$t('delete'),
            icon: 'mdi-delete-outline',
            color: 'error',
            shortcut: 'DELETE',
            destructive: true,
            action: () => this.deleteWarehouse(item)
          }
        ]
      });

      return sections;
    },
    showSnackbar(success, message, detail = '') {
      clearInterval(this.snackbarTimer);
      this.snackbar = { show: true, success, message, detail };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 2;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
        }
      }, 100);
    },
  },
};
</script>

<style scoped>
.wm-card { border-radius: 20px !important; overflow: visible; position: relative; }
.wm-hero { background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.wm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.wm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.wm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.wm-regime-card { border-color: rgba(var(--v-border-color), .18) !important; background: rgba(var(--v-theme-on-surface), .02); transition: all .18s ease; }
.wm-regime-card.is-selected-company { border-color: #a21ee5 !important; background: rgba(162, 30, 229, .08); }
.wm-regime-card.is-selected-partner { border-color: #00838F !important; background: rgba(0, 131, 143, .08); }
.wm-regime-card.is-selected-spare-parts { border-color: #2563EB !important; background: rgba(37, 99, 235, .08); }
.sejour-empty-state { display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 60px 24px; min-height: 400px; }
.sejour-empty-icon { width: 120px; height: 120px; border-radius: 50%; background: rgba(var(--v-theme-on-surface), .04); border: 2px dashed rgba(var(--v-theme-on-surface), .12); display: flex; align-items: center; justify-content: center; animation: sejour-float 3s ease-in-out infinite; }
@keyframes sejour-float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-8px); } }
.sejour-empty-arrow { animation: sejour-pulse 2s ease-in-out infinite; }
@keyframes sejour-pulse { 0%, 100% { opacity: .3; transform: translateX(0); } 50% { opacity: 1; transform: translateX(-8px); } }
.wm-partner-filter :deep(.v-field) {
  min-height: 34px;
  font-size: 13px;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
