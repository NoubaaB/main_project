<template>
  <v-card class="pm-card" elevation="0">
    <!-- Hero Header -->
    <div class="pm-hero">
      <div class="pm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="pm-hero-icon">
            <v-icon size="28" color="white">mdi-package-variant-closed</v-icon>
          </div>
          <div>
            <div class="pm-hero-title">{{ $t('package_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_package_types') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_package_types"
        :headers="headers"
        :items="items"
        :loading="loading"
        color="#546E7A"
        :title="$t('package_management')"
        :subtitle="$t('manage_package_types')"
        icon="mdi-package-variant-closed"
        export-filename="package_types"
        :actions-width="156"
        :get-column-value="getPackageColumnValue"
        :get-sort-value="getPackageSortValue"
        :search-fields="['name_fr', 'name_en', 'name_es', 'name_in_invoice', 'description', 'size', 'type_emballage']"
        :can-create="true"
        :create-label="$t('add_package_type')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#546E7A"
            variant="flat"
            rounded="pill"
            size="small"
            class="param-add-btn text-white text-capitalize font-weight-bold px-4"
            prepend-icon="mdi-plus"
            @click="openDialog(null)"
          >
            {{ $t('add_package_type') }}
          </v-btn>
        </template>

        <template #[`item.current_prices`]="{ item }">
          <div
            class="pm-current-prices-cell d-flex align-center justify-center flex-wrap ga-1"
            role="button"
            tabindex="0"
            @click="openPriceDialog(item)"
            @keydown.enter.prevent="openPriceDialog(item)"
          >
            <template v-if="hasAnyCurrentPrice(item.id)">
              <v-tooltip v-if="getPackageCurrentPrices(item.id).purchase !== null" :text="buildPkgPriceChipTooltip('purchase', getPackageCurrentPrices(item.id))" location="top">
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#42A5F5"
                    variant="tonal"
                    class="fnm-currency-num font-weight-bold pm-price-chip"
                  >
                    <v-icon start size="12">mdi-cart-arrow-down</v-icon>
                    {{ main.formatDisplayNumber(getPackageCurrentPrices(item.id).purchase) }}
                    <v-icon
                      v-if="getPackageCurrentPrices(item.id).purchaseIsReadonly"
                      size="11"
                      class="ms-1"
                    >mdi-lock-outline</v-icon>
                  </v-chip>
                </template>
              </v-tooltip>

              <v-tooltip v-if="getPackageCurrentPrices(item.id).selling !== null" :text="buildPkgPriceChipTooltip('selling', getPackageCurrentPrices(item.id))" location="top">
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#4643a0"
                    variant="tonal"
                    class="fnm-currency-num font-weight-bold pm-price-chip pm-chip-selling"
                  >
                    <v-icon start size="12">mdi-truck-delivery-outline</v-icon>
                    {{ main.formatDisplayNumber(getPackageCurrentPrices(item.id).selling) }}
                    <v-icon
                      v-if="getPackageCurrentPrices(item.id).sellingIsReadonly"
                      size="11"
                      class="ms-1"
                    >mdi-lock-outline</v-icon>
                  </v-chip>
                </template>
              </v-tooltip>

              <v-tooltip v-if="getPackageCurrentPrices(item.id).production !== null" :text="buildPkgPriceChipTooltip('production', getPackageCurrentPrices(item.id))" location="top">
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#00897B"
                    variant="tonal"
                    class="fnm-currency-num font-weight-bold pm-price-chip"
                  >
                    <v-icon start size="12">mdi-factory</v-icon>
                    {{ main.formatDisplayNumber(getPackageCurrentPrices(item.id).production) }}
                    <v-icon
                      v-if="getPackageCurrentPrices(item.id).productionIsReadonly"
                      size="11"
                      class="ms-1"
                    >mdi-lock-outline</v-icon>
                  </v-chip>
                </template>
              </v-tooltip>
            </template>

            <v-tooltip v-else :text="$t('pkg_price_manage_action')" location="top">
              <template #activator="{ props }">
                <v-chip
                  v-bind="props"
                  size="x-small"
                  color="#546E7A"
                  variant="tonal"
                  class="pm-price-chip pm-price-chip--empty"
                >
                  <v-icon start size="12">mdi-tag-plus-outline</v-icon>
                  {{ $t('pkg_price_not_configured') }}
                </v-chip>
              </template>
            </v-tooltip>
          </div>
        </template>

        <template #[`item.actions`]="{ item }">
          <div class="param-actions-cell">
            <v-tooltip :text="$t('pkg_price_manage_action')" location="top">
              <template #activator="{ props }">
                <v-btn
                  v-bind="props"
                  icon
                  size="28"
                  variant="tonal"
                  color="#546E7A"
                  class="param-action-btn"
                  @click="openPriceDialog(item)"
                >
                  <v-icon size="15">mdi-tag-multiple-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn
                  v-bind="props"
                  icon
                  size="28"
                  variant="tonal"
                  color="#546E7A"
                  class="param-action-btn"
                  @click="openDialog(item)"
                >
                  <v-icon size="15">mdi-pencil</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip :text="$t('delete')" location="top">
              <template #activator="{ props }">
                <v-btn
                  v-bind="props"
                  icon
                  size="28"
                  variant="tonal"
                  color="error"
                  class="param-action-btn param-action-delete"
                  @click="confirmDelete(item)"
                >
                  <v-icon size="15">mdi-delete-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- Edit/Add Package Dialog -->
    <v-dialog v-model="dialog" max-width="680" persistent scrollable>
      <v-card class="rounded-2xl param-dialog-card">
        <!-- Header -->
        <div class="param-dialog-header d-flex align-center justify-space-between pa-5 pb-3">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon" style="background: rgba(84, 110, 122, 0.14); color: #546E7A;">
              <v-icon size="22">mdi-package-variant-closed</v-icon>
            </div>
            <div>
              <div class="param-dialog-title-text">{{ editing ? $t('edit_package_type') : $t('add_package_type') }}</div>
              <div class="param-dialog-subtitle-text">{{ $t('manage_package_types') }}</div>
            </div>
          </div>
          <v-btn icon="mdi-close" variant="text" size="small" rounded="lg" @click="dialog = false"></v-btn>
        </div>
        <v-divider></v-divider>

        <v-card-text class="param-dialog-body pa-6">
          <v-row dense>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_fr"
                :label="$t('name_fr')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_en"
                :label="$t('name_en')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_es"
                :label="$t('name_es')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_in_invoice"
                :label="$t('name_in_invoice')"
                prepend-inner-icon="mdi-receipt-text-outline"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.size"
                :label="$t('size')"
                prepend-inner-icon="mdi-ruler-square"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.type_emballage"
                :label="$t('packaging_type')"
                prepend-inner-icon="mdi-package-variant"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea
                v-model="form.description"
                :label="$t('description')"
                prepend-inner-icon="mdi-text"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                rows="2"
                hide-details="auto"
                class="mb-2"
              ></v-textarea>
            </v-col>
          </v-row>
        </v-card-text>

        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="dialog = false" variant="tonal" color="red-lighten-1" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#546E7A" variant="flat" rounded="lg" class="text-white text-capitalize font-weight-bold" prepend-icon="mdi-content-save" @click="save" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Package Unit Prices Modal (BluePrintFish Enterprise Pattern) -->
    <v-dialog v-model="priceDialog" max-width="960" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="pm-price-dialog-hero">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="pm-price-hero-icon">
                <v-icon size="24" color="white">mdi-tag-multiple-outline</v-icon>
              </div>
              <div>
                <div class="text-h6 font-weight-bold" style="line-height: 1.2;">
                  {{ $t('pkg_price_modal_title') }} — {{ selectedPackageLabel }}
                </div>
                <div class="text-caption" style="opacity: 0.85;">
                  {{ $t('pkg_price_modal_subtitle') }}
                </div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="closePriceDialog" />
          </div>
        </div>

        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <!-- Live Effective Prices Snapshot Strip -->
          <div v-if="selectedPackageForPrice" class="pm-snapshot-strip rounded-xl pa-3 mb-4 d-flex flex-wrap align-center justify-space-between ga-3">
            <div class="d-flex align-center ga-2 text-caption font-weight-bold text-medium-emphasis">
              <v-icon size="16" color="#546E7A">mdi-check-decagram-outline</v-icon>
              <span>{{ $t('pkg_price_current_prices') }}</span>
            </div>
            <div class="d-flex flex-wrap align-center ga-2">
              <v-chip size="small" color="#42A5F5" variant="tonal" class="fnm-currency-num font-weight-bold">
                <v-icon start size="14">mdi-cart-arrow-down</v-icon>
                {{ $t('pkg_price_purchase') }}:
                <span class="ms-1">
                  {{ selectedCurrentPrices.purchase !== null ? main.formatDisplayNumber(selectedCurrentPrices.purchase) + ' ' + currencyLabel : $t('pkg_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentPrices.purchaseIsReadonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
              </v-chip>
              <v-chip size="small" color="#4643a0" variant="tonal" class="fnm-currency-num font-weight-bold pm-chip-selling">
                <v-icon start size="14">mdi-truck-delivery-outline</v-icon>
                {{ $t('pkg_price_selling') }}:
                <span class="ms-1">
                  {{ selectedCurrentPrices.selling !== null ? main.formatDisplayNumber(selectedCurrentPrices.selling) + ' ' + currencyLabel : $t('pkg_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentPrices.sellingIsReadonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
              </v-chip>
              <v-chip size="small" color="#00897B" variant="tonal" class="fnm-currency-num font-weight-bold">
                <v-icon start size="14">mdi-factory</v-icon>
                {{ $t('pkg_price_production') }}:
                <span class="ms-1">
                  {{ selectedCurrentPrices.production !== null ? main.formatDisplayNumber(selectedCurrentPrices.production) + ' ' + currencyLabel : $t('pkg_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentPrices.productionIsReadonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
              </v-chip>
            </div>
          </div>

          <!-- Rule Form Card (AddCharge-style inputs) -->
          <v-card variant="outlined" class="rounded-xl pa-4 mb-4 pm-price-form-card">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="text-subtitle-2 font-weight-bold d-flex align-center pm-accent-text">
                <v-icon size="18" color="#546E7A" class="mr-1">
                  {{ editingPriceRule ? 'mdi-pencil-outline' : 'mdi-plus-circle-outline' }}
                </v-icon>
                {{ editingPriceRule ? ($t('edit') + ' • ' + $t('pkg_price_modal_title')) : $t('pkg_price_modal_title') }}
              </div>
              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip
                  size="x-small"
                  :color="priceForm.is_readonly ? '#546E7A' : '#F59E0B'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-pencil-outline' }}</v-icon>
                  {{ priceForm.is_readonly ? $t('fish_price_mode_readonly') : $t('fish_price_mode_optional') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="priceForm.period_mode === 'ongoing' ? 'success' : '#546E7A'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ priceForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-range' }}</v-icon>
                  {{ priceForm.period_mode === 'ongoing' ? $t('ongoing') : $t('wap_dated_badge') }}
                </v-chip>
              </div>
            </div>

            <v-alert
              v-if="priceFormError"
              type="error"
              variant="tonal"
              density="compact"
              rounded="lg"
              closable
              class="mb-3 text-caption"
              @click:close="priceFormError = ''"
            >
              {{ priceFormError }}
            </v-alert>

            <v-row dense>
              <!-- Purchase Unit Price (Charges — #42A5F5) -->
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="priceForm.purchase_unit_price"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="$t('pkg_price_purchase') + ' (' + currencyLabel + ')'"
                  :hint="$t('pkg_price_purchase_hint')"
                  persistent-hint
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#546E7A"
                  class="mb-2"
                  @update:modelValue="priceFormError = ''"
                >
                  <template #prepend-inner>
                    <v-icon size="18" color="#42A5F5">mdi-cart-arrow-down</v-icon>
                  </template>
                </v-text-field>
              </v-col>

              <!-- Selling Unit Price (Shippings — #4643a0) -->
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="priceForm.selling_unit_price"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="$t('pkg_price_selling') + ' (' + currencyLabel + ')'"
                  :hint="$t('pkg_price_selling_hint')"
                  persistent-hint
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#546E7A"
                  class="mb-2"
                  @update:modelValue="priceFormError = ''"
                >
                  <template #prepend-inner>
                    <v-icon size="18" color="#4643a0">mdi-truck-delivery-outline</v-icon>
                  </template>
                </v-text-field>
              </v-col>

              <!-- Production Unit Price (Production Packaging — #00897B) -->
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="priceForm.production_unit_price"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="$t('pkg_price_production') + ' (' + currencyLabel + ')'"
                  :hint="$t('pkg_price_production_hint')"
                  persistent-hint
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#546E7A"
                  class="mb-2"
                  @update:modelValue="priceFormError = ''"
                >
                  <template #prepend-inner>
                    <v-icon size="18" color="#00897B">mdi-factory</v-icon>
                  </template>
                </v-text-field>
              </v-col>

              <!-- Optional Notes -->
              <v-col cols="12" class="mt-1">
                <v-text-field
                  v-model="priceForm.notes"
                  :label="$t('notes')"
                  prepend-inner-icon="mdi-note-text-outline"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#546E7A"
                  maxlength="500"
                  counter="500"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <!-- Input Behavior (Optional vs Readonly) -->
              <v-col cols="12" class="mt-1 mb-2">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold pm-accent-text d-flex align-center">
                    <v-icon size="15" :color="priceForm.is_readonly ? '#546E7A' : '#F59E0B'" class="mr-1">
                      {{ priceForm.is_readonly ? 'mdi-shield-lock-outline' : 'mdi-shield-edit-outline' }}
                    </v-icon>
                    {{ $t('fish_price_enforcement_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="priceForm.is_readonly"
                    size="small"
                    :color="priceForm.is_readonly ? '#546E7A' : '#F59E0B'"
                    :items="[
                      { value: false, label: $t('fish_price_mode_optional'), icon: 'mdi-pencil-outline' },
                      { value: true, label: $t('fish_price_mode_readonly'), icon: 'mdi-lock-outline' }
                    ]"
                  />
                </div>
                <div
                  class="pm-enforcement-hint rounded-lg px-3 py-2 d-flex align-center ga-2 text-caption"
                  :class="priceForm.is_readonly ? 'pm-enforcement-hint--readonly' : 'pm-enforcement-hint--optional'"
                >
                  <v-icon size="16" :color="priceForm.is_readonly ? '#546E7A' : '#F59E0B'">
                    {{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-information-outline' }}
                  </v-icon>
                  <span>{{ priceForm.is_readonly ? $t('pkg_price_mode_readonly_hint') : $t('pkg_price_mode_optional_hint') }}</span>
                </div>
              </v-col>

              <!-- Validity Mode & VCalendar -->
              <v-col cols="12" class="mt-2">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold pm-accent-text d-flex align-center">
                    <v-icon size="15" color="#546E7A" class="mr-1">mdi-calendar-clock-outline</v-icon>
                    {{ $t('wap_duration_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="priceForm.period_mode"
                    size="small"
                    :items="[
                      { value: 'ongoing', label: $t('wap_ongoing_label'), icon: 'mdi-infinity' },
                      { value: 'date_range', label: $t('wap_dated_range_label'), icon: 'mdi-calendar-range' }
                    ]"
                    color="#546E7A"
                  />
                </div>

                <!-- VCalendar DatePicker (CLAUDE.md Rule 4: color="gray" for Package module, NEVER "blue") -->
                <DatePicker
                  v-if="priceForm.period_mode === 'date_range'"
                  v-model.range="priceDateRangeVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  color="gray"
                  class="rounded-lg mb-2"
                />
                <DatePicker
                  v-else
                  v-model="priceSingleDateVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  color="gray"
                  class="rounded-lg mb-2"
                />

                <!-- Formatted Start / End Chip Preview -->
                <div class="d-flex align-center flex-wrap ga-3 text-caption mt-2">
                  <v-chip size="small" color="#546E7A" variant="tonal" class="font-weight-bold fnm-currency-num">
                    <v-icon start size="14">mdi-calendar-start</v-icon>
                    {{ $t('date_start') }}: {{ priceStartDateDisplay }}
                  </v-chip>
                  <v-icon size="14" color="#546E7A">mdi-arrow-right</v-icon>
                  <v-chip
                    size="small"
                    :color="priceForm.period_mode === 'ongoing' ? 'success' : '#546E7A'"
                    variant="tonal"
                    class="font-weight-bold fnm-currency-num"
                  >
                    <v-icon start size="14">{{ priceForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-end' }}</v-icon>
                    {{ $t('date_end') }}: {{ priceEndDateDisplay }}
                  </v-chip>
                </div>
              </v-col>

              <!-- Form Submit / Reset Actions -->
              <v-col cols="12" class="d-flex align-center justify-end mt-3 ga-2">
                <v-btn
                  v-if="editingPriceRule"
                  variant="tonal"
                  color="red-lighten-1"
                  rounded="lg"
                  size="small"
                  class="text-capitalize"
                  @click="resetPriceForm"
                >
                  {{ $t('cancel') }}
                </v-btn>
                <v-btn
                  color="#546E7A"
                  variant="flat"
                  rounded="lg"
                  size="small"
                  :loading="savingPriceRule"
                  prepend-icon="mdi-check"
                  class="text-white text-capitalize font-weight-bold"
                  @click="savePriceRule"
                >
                  {{ editingPriceRule ? $t('update') : $t('save') }}
                </v-btn>
              </v-col>
            </v-row>
          </v-card>

          <!-- Price History Table -->
          <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center ga-2">
            <v-icon size="18" color="#546E7A">mdi-history</v-icon>
            <span>{{ $t('price_history') }}</span>
          </div>
          <ErpDataTable
            table-key="param_package_type_prices"
            :items="priceRulesList"
            :headers="priceHeaders"
            :loading="loadingPriceRules"
            color="#546E7A"
            :title="$t('price_history')"
            :subtitle="selectedPackageLabel"
            icon="mdi-tag-multiple-outline"
            export-filename="package_type_prices"
            :fullscreen-in-dialog="true"
            max-height="360px"
            :actions-width="100"
            :get-column-value="getPriceRuleColumnValue"
            :get-sort-value="getPriceRuleSortValue"
            :can-create="false"
            empty-icon="mdi-tag-off-outline"
            :empty-title="$t('pkg_price_no_rules')"
          >
            <template #[`item.mode`]="{ item }">
              <v-chip
                size="x-small"
                :color="item.is_readonly ? '#546E7A' : '#F59E0B'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ item.is_readonly ? 'mdi-lock-outline' : 'mdi-pencil-outline' }}</v-icon>
                {{ item.is_readonly ? $t('fish_price_mode_readonly') : $t('fish_price_mode_optional') }}
              </v-chip>
            </template>

            <template #[`item.rule_status`]="{ item }">
              <v-chip
                size="x-small"
                :color="!item.date_end ? 'success' : '#546E7A'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ !item.date_end ? 'mdi-infinity' : 'mdi-calendar-range' }}</v-icon>
                {{ !item.date_end ? $t('ongoing') : $t('wap_dated_badge') }}
              </v-chip>
            </template>

            <template #[`item.date_start`]="{ item }">
              <span class="fnm-currency-num">{{ item.date_start ? main.formateDate(item.date_start) : '—' }}</span>
            </template>

            <template #[`item.date_end`]="{ item }">
              <v-chip
                size="x-small"
                :color="item.date_end ? '#546E7A' : 'success'"
                variant="tonal"
                class="font-weight-bold fnm-currency-num"
              >
                <v-icon v-if="!item.date_end" start size="12">mdi-infinity</v-icon>
                {{ item.date_end ? main.formateDate(item.date_end) : $t('ongoing') }}
              </v-chip>
            </template>

            <template #[`item.purchase_unit_price`]="{ item }">
              <v-chip
                v-if="item.purchase_unit_price !== null && item.purchase_unit_price !== undefined"
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                class="fnm-currency-num font-weight-bold"
              >
                {{ main.formatDisplayNumber(item.purchase_unit_price) }} {{ currencyLabel }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <template #[`item.selling_unit_price`]="{ item }">
              <v-chip
                v-if="item.selling_unit_price !== null && item.selling_unit_price !== undefined"
                size="x-small"
                color="#4643a0"
                variant="tonal"
                class="fnm-currency-num font-weight-bold pm-chip-selling"
              >
                {{ main.formatDisplayNumber(item.selling_unit_price) }} {{ currencyLabel }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <template #[`item.production_unit_price`]="{ item }">
              <v-chip
                v-if="item.production_unit_price !== null && item.production_unit_price !== undefined"
                size="x-small"
                color="#00897B"
                variant="tonal"
                class="fnm-currency-num font-weight-bold"
              >
                {{ main.formatDisplayNumber(item.production_unit_price) }} {{ currencyLabel }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <template #[`item.notes`]="{ item }">
              <v-tooltip v-if="item.notes" :text="item.notes" location="top" max-width="320">
                <template #activator="{ props }">
                  <span v-bind="props" class="pm-notes-cell text-caption text-medium-emphasis">
                    {{ item.notes }}
                  </span>
                </template>
              </v-tooltip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="#546E7A"
                      class="param-action-btn"
                      @click="editPriceRule(item)"
                    >
                      <v-icon size="14">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon
                      size="28"
                      variant="tonal"
                      color="error"
                      class="param-action-btn param-action-delete"
                      @click="confirmDeletePriceRule(item)"
                    >
                      <v-icon size="14">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-card-text>

        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-5">
          <v-spacer></v-spacer>
          <v-btn @click="closePriceDialog" variant="tonal" color="#546E7A" rounded="lg" class="text-capitalize font-weight-bold">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Package Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-2xl param-dialog-card">
        <div class="pa-5 pb-3 d-flex align-center ga-3">
          <div class="param-dialog-icon" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
            <v-icon size="24">mdi-alert-circle-outline</v-icon>
          </div>
          <div>
            <div class="text-h6 font-weight-bold" style="line-height: 1.2;">{{ $t('confirm_delete') }}</div>
            <div class="text-caption text-medium-emphasis">{{ $t('cannot_be_undone') }}</div>
          </div>
        </div>
        <v-divider></v-divider>
        <v-card-text class="pa-5 text-body-2">
          {{ $t('confirm_delete_message') }}
          <div v-if="deleteTarget" class="mt-2 font-weight-bold pa-2 rounded-lg pm-delete-target-box">
            "{{ deleteTarget['name_' + main.lang.short] || deleteTarget.name_fr || deleteTarget.name_en }}"
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="deleteDialog = false" variant="tonal" color="red-lighten-1" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" prepend-icon="mdi-delete" @click="executeDelete">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Unit Price Rule Dialog -->
    <v-dialog v-model="deletePriceDialog" max-width="440">
      <v-card class="rounded-2xl param-dialog-card">
        <div class="pa-5 pb-3 d-flex align-center ga-3">
          <div class="param-dialog-icon" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
            <v-icon size="24">mdi-alert-circle-outline</v-icon>
          </div>
          <div>
            <div class="text-h6 font-weight-bold" style="line-height: 1.2;">{{ $t('confirm_delete') }}</div>
            <div class="text-caption text-medium-emphasis">{{ $t('cannot_be_undone') }}</div>
          </div>
        </div>
        <v-divider></v-divider>
        <v-card-text class="pa-5 text-body-2">
          {{ $t('confirm_delete_message') }}
          <div v-if="deletePriceTarget" class="mt-2 pa-3 rounded-lg pm-delete-target-box">
            <div class="font-weight-bold mb-1">
              {{ selectedPackageLabel }} • {{ formatRulePeriodLabel(deletePriceTarget) }}
            </div>
            <div class="text-caption text-medium-emphasis fnm-currency-num">
              {{ formatRulePricesSummary(deletePriceTarget) }}
            </div>
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="deletePriceDialog = false" variant="tonal" color="red-lighten-1" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" prepend-icon="mdi-delete" :loading="deletingPriceRule" @click="executeDeletePriceRule">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar with Countdown Progress Bar (Rule 5 & AddCharge style) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="440"
      @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#546E7A" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.color || 'success'" class="mr-2">
          {{ summarySnackbar.color === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <div v-if="summarySnackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ summarySnackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { usePackageType, normalizePriceRule } from '@/stores/PackageType';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

function parseOptionalPrice(val) {
  if (val === null || val === undefined || val === '') return null;
  const num = Number(val);
  return Number.isFinite(num) ? num : null;
}

function sortPriceRules(rows) {
  return [...rows].sort((a, b) => {
    const dsA = String(a?.date_start || '').substring(0, 10);
    const dsB = String(b?.date_start || '').substring(0, 10);
    if (dsA !== dsB) return dsA < dsB ? 1 : -1;
    return Number(b?.id || 0) - Number(a?.id || 0);
  });
}

export default {
  name: 'PackageManagement',
  components: { ErpDataTable, SegmentedPillToggle },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      _wsDirty: false,
      items: [],
      loading: false,
      dialog: false,
      editing: null,
      saving: false,
      form: { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', size: '', description: '', type_emballage: '' },
      deleteDialog: false,
      deleteTarget: null,

      // Package Unit Prices Modal state
      priceDialog: false,
      selectedPackageForPrice: null,
      loadingPriceRules: false,
      priceRulesList: [],
      editingPriceRule: null,
      savingPriceRule: false,
      priceFormError: '',
      priceForm: {
        purchase_unit_price: null,
        selling_unit_price: null,
        production_unit_price: null,
        is_readonly: false,
        notes: '',
        period_mode: 'ongoing',
      },
      priceSingleDateVC: new Date(),
      priceDateRangeVC: { start: new Date(), end: new Date() },
      deletePriceDialog: false,
      deletePriceTarget: null,
      deletingPriceRule: false,

      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    packageTypeStore() { return usePackageType(); },
    currencyLabel() { return this.main.currency || 'Dh'; },
    selectedPackageLabel() {
      const pkg = this.selectedPackageForPrice;
      if (!pkg) return '';
      const short = this.main.lang?.short || 'en';
      return pkg['name_' + short] || pkg.name_fr || pkg.name_en || pkg.name_es || `#${pkg.id}`;
    },
    selectedCurrentPrices() {
      // Touch priceVersion for instant reactivity on store/WS updates
      void this.packageTypeStore.priceVersion;
      if (!this.selectedPackageForPrice?.id) {
        return {
          purchase: null,
          selling: null,
          production: null,
          purchaseIsReadonly: false,
          sellingIsReadonly: false,
          productionIsReadonly: false,
        };
      }
      return this.packageTypeStore.getCurrentPricesForPackage(this.selectedPackageForPrice.id);
    },
    headers() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'center', width: 160, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'center', width: 160, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'center', width: 160, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'center', width: 170, minWidth: 160, skeletonType: 'text' },
        { title: this.$t('size'), key: 'size', align: 'center', width: 100, minWidth: 90, skeletonType: 'text', skeletonWidth: 48 },
        { title: this.$t('packaging_type'), key: 'type_emballage', align: 'center', width: 150, minWidth: 140, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('pkg_price_current_prices'), key: 'current_prices', align: 'center', width: 250, minWidth: 210, skeletonType: 'chip', skeletonWidth: 180 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 156, minWidth: 156, skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
    priceHeaders() {
      return [
        { title: this.$t('fish_price_enforcement_mode'), key: 'mode', align: 'center', width: 152, minWidth: 136, skeletonType: 'chip', skeletonWidth: 112 },
        { title: this.$t('wap_rule_status'), key: 'rule_status', align: 'center', width: 120, minWidth: 105, skeletonType: 'chip', skeletonWidth: 84 },
        { title: this.$t('date_start'), key: 'date_start', align: 'center', width: 120, minWidth: 105, skeletonType: 'text', skeletonWidth: 84 },
        { title: this.$t('date_end'), key: 'date_end', align: 'center', width: 125, minWidth: 105, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('pkg_price_purchase'), key: 'purchase_unit_price', align: 'end', width: 135, minWidth: 115, skeletonType: 'text', skeletonWidth: 86 },
        { title: this.$t('pkg_price_selling'), key: 'selling_unit_price', align: 'end', width: 135, minWidth: 115, skeletonType: 'text', skeletonWidth: 86 },
        { title: this.$t('pkg_price_production'), key: 'production_unit_price', align: 'end', width: 140, minWidth: 120, skeletonType: 'text', skeletonWidth: 88 },
        { title: this.$t('notes'), key: 'notes', align: 'start', width: 160, minWidth: 120, skeletonType: 'text', skeletonWidth: 100 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 100, minWidth: 100, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    priceStartDateDisplay() {
      const d = this.priceForm.period_mode === 'date_range'
        ? (this.priceDateRangeVC?.start || this.priceDateRangeVC)
        : this.priceSingleDateVC;
      return this.formatLocalDate(d) || '-';
    },
    priceEndDateDisplay() {
      if (this.priceForm.period_mode === 'ongoing') return this.$t('ongoing');
      return this.formatLocalDate(this.priceDateRangeVC?.end) || '-';
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchItems();
    this.packageTypeStore.ensurePricesLoaded();
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || this._wsDirty || hasMissedWsSince(this._lastWsSeq)) {
      this._wsDirty = false;
      this.fetchItems(true);
      this.packageTypeStore.ensurePricesLoaded(true);
    } else if (!this.packageTypeStore.pricesLoaded) {
      this.packageTypeStore.ensurePricesLoaded();
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    getPackageCurrentPrices(packageTypeId) {
      void this.packageTypeStore.priceVersion;
      return this.packageTypeStore.getCurrentPricesForPackage(packageTypeId);
    },
    hasAnyCurrentPrice(packageTypeId) {
      const p = this.getPackageCurrentPrices(packageTypeId);
      return p.purchase !== null || p.selling !== null || p.production !== null;
    },
    buildPkgPriceChipTooltip(role, prices) {
      const meta = {
        purchase: { labelKey: 'pkg_price_purchase', hintKey: 'pkg_price_purchase_hint', readonlyKey: 'purchaseIsReadonly' },
        selling: { labelKey: 'pkg_price_selling', hintKey: 'pkg_price_selling_hint', readonlyKey: 'sellingIsReadonly' },
        production: { labelKey: 'pkg_price_production', hintKey: 'pkg_price_production_hint', readonlyKey: 'productionIsReadonly' },
      }[role];
      if (!meta) return '';
      return [
        this.$t(meta.labelKey),
        this.$t(meta.hintKey),
        prices?.[meta.readonlyKey] ? this.$t('fish_price_mode_readonly') : this.$t('fish_price_mode_optional'),
      ].join(' • ');
    },
    formatLocalDate(d) {
      if (!d) return null;
      if (typeof d === 'string') return d.substring(0, 10);
      const dt = d instanceof Date ? d : new Date(d);
      if (Number.isNaN(dt.getTime())) return null;
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    formatRulePeriodLabel(rule) {
      if (!rule) return '';
      const start = rule.date_start ? this.main.formateDate(rule.date_start) : '-';
      const end = rule.date_end ? this.main.formateDate(rule.date_end) : this.$t('ongoing');
      return `${start} → ${end}`;
    },
    formatRulePricesSummary(rule) {
      if (!rule) return '';
      const parts = [];
      if (rule.purchase_unit_price !== null && rule.purchase_unit_price !== undefined) {
        parts.push(`${this.$t('pkg_price_purchase')}: ${this.main.formatDisplayNumber(rule.purchase_unit_price)} ${this.currencyLabel}`);
      }
      if (rule.selling_unit_price !== null && rule.selling_unit_price !== undefined) {
        parts.push(`${this.$t('pkg_price_selling')}: ${this.main.formatDisplayNumber(rule.selling_unit_price)} ${this.currencyLabel}`);
      }
      if (rule.production_unit_price !== null && rule.production_unit_price !== undefined) {
        parts.push(`${this.$t('pkg_price_production')}: ${this.main.formatDisplayNumber(rule.production_unit_price)} ${this.currencyLabel}`);
      }
      return parts.join(' • ');
    },
    extractRecalcCount(recalculation) {
      if (!recalculation || typeof recalculation !== 'object') return 0;
      return Number(
        recalculation.productions_count ??
        recalculation.updated_productions_count ??
        recalculation.recalculated_count ??
        recalculation.updated_count ??
        0
      ) || 0;
    },
    triggerSummarySnackbar(title, detail = '', color = 'success') {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, title, detail, color };
      this.snackbarProgress = 100;
      const duration = 6000;
      const interval = 50;
      const step = (interval / duration) * 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= step;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.summarySnackbar.show = false;
        }
      }, interval);
    },
    _onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      const isOtherActor = Number(d.actor_id || 0) !== Number(useAuth().user?.id || 0);

      if (model === 'PackageTypePrice') {
        if (isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData)) {
          this.packageTypeStore.ensurePricesLoaded(true);
          if (this.priceDialog && this.selectedPackageForPrice?.id) {
            this.fetchPriceRules(this.selectedPackageForPrice.id);
          }
          if (!isLocal && this._isActive && isOtherActor) {
            const actor = d.user_name || this.$t('system');
            this.triggerSummarySnackbar(
              `${this.$t('realtime_sync')}: ${this.$t('pkg_price_modal_title')}`,
              this.$t('ai_snackbar_updated_by', { user: actor }),
              '#546E7A'
            );
          }
          return;
        }

        this._lastWsSeq = getWsReconnectSeq();
        this.packageTypeStore.patchPriceFromWs(action, recordId, recordData);

        if (this.priceDialog && this.selectedPackageForPrice?.id) {
          const pkgId = Number(this.selectedPackageForPrice.id);
          if (action === 'deleted' || Number(recordData?.package_type_id) === pkgId) {
            const normalized = recordData ? normalizePriceRule({ ...recordData, id: recordId || recordData.id }) : null;
            const res = patchUnscopedList(this.priceRulesList, {
              action,
              record_id: recordId,
              record_data: normalized || recordData,
            });
            if (res.needsFullRefresh) {
              this.fetchPriceRules(pkgId);
            } else if (res.changed) {
              this.priceRulesList = sortPriceRules(this.priceRulesList);
            }
          }
        }

        if (!isLocal && this._isActive && action && isOtherActor) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          const pkgMatch = recordData?.package_type_id
            ? this.items.find((p) => Number(p.id) === Number(recordData.package_type_id))
            : null;
          const short = this.main.lang?.short || 'en';
          const pkgName = pkgMatch
            ? (pkgMatch['name_' + short] || pkgMatch.name_fr || pkgMatch.name_en)
            : (recordId ? `#${recordId}` : '');
          this.triggerSummarySnackbar(
            `${this.$t('pkg_price_modal_title')}: ${actionText}`,
            pkgName,
            action === 'deleted' ? 'error' : '#546E7A'
          );
        }
        return;
      }

      if (model === 'PackageType') {
        if (isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData)) {
          if (this._isActive) {
            this.fetchItems(true);
          } else {
            this._wsDirty = true;
          }
          if (!isLocal && this._isActive && isOtherActor) {
            const actor = d.user_name || this.$t('system');
            this.triggerSummarySnackbar(
              `${this.$t('realtime_sync')}: ${this.$t('package_type')}`,
              this.$t('ai_snackbar_updated_by', { user: actor }),
              '#546E7A'
            );
          }
          return;
        }
        this._lastWsSeq = getWsReconnectSeq();
        const payload = { action, record_id: recordId, record_data: recordData };
        const res = patchUnscopedList(this.items, payload);
        if (res.needsFullRefresh) {
          if (this._isActive) this.fetchItems(true);
          else this._wsDirty = true;
          return;
        }
        const pkgStore = usePackageType();
        if (pkgStore.list !== this.items && Array.isArray(pkgStore.list)) {
          patchUnscopedList(pkgStore.list, payload);
        }
        if (!isLocal && this._isActive && action && isOtherActor) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          this.triggerSummarySnackbar(
            `${this.$t('package_type')}: ${actionText}`,
            recordData?.name_fr || recordData?.name_en || (recordId ? `#${recordId}` : ''),
            action === 'deleted' ? 'error' : '#546E7A'
          );
        }
      }
    },
    getPackageColumnValue(item, key) {
      if (key === 'current_prices') {
        const p = this.getPackageCurrentPrices(item.id);
        const parts = [];
        if (p.purchase !== null) parts.push(`${this.$t('pkg_price_purchase')}: ${this.main.formatDisplayNumber(p.purchase)}${p.purchaseIsReadonly ? ` (${this.$t('fish_price_mode_readonly')})` : ''}`);
        if (p.selling !== null) parts.push(`${this.$t('pkg_price_selling')}: ${this.main.formatDisplayNumber(p.selling)}${p.sellingIsReadonly ? ` (${this.$t('fish_price_mode_readonly')})` : ''}`);
        if (p.production !== null) parts.push(`${this.$t('pkg_price_production')}: ${this.main.formatDisplayNumber(p.production)}${p.productionIsReadonly ? ` (${this.$t('fish_price_mode_readonly')})` : ''}`);
        return parts.length ? parts.join(' | ') : this.$t('pkg_price_not_configured');
      }
      const val = item[key];
      return val === null || val === undefined ? '' : val;
    },
    getPackageSortValue(item, key) {
      if (key === 'size') {
        const s = item.size !== null && item.size !== undefined ? String(item.size).trim() : '';
        if (s !== '' && /^-?\d+(\.\d+)?$/.test(s)) return Number(s);
        return s;
      }
      if (key === 'current_prices') {
        const p = this.getPackageCurrentPrices(item.id);
        const firstVal = p.purchase ?? p.selling ?? p.production;
        return firstVal !== null ? Number(firstVal) : -1;
      }
      return undefined;
    },
    getPriceRuleColumnValue(item, key) {
      if (key === 'mode') return item.is_readonly ? this.$t('fish_price_mode_readonly') : this.$t('fish_price_mode_optional');
      if (key === 'rule_status') return !item.date_end ? this.$t('ongoing') : this.$t('wap_dated_badge');
      if (key === 'date_start') return item.date_start ? this.main.formateDate(item.date_start) : '—';
      if (key === 'date_end') return item.date_end ? this.main.formateDate(item.date_end) : this.$t('ongoing');
      if (key === 'purchase_unit_price') {
        return item.purchase_unit_price !== null && item.purchase_unit_price !== undefined
          ? `${this.main.formatDisplayNumber(item.purchase_unit_price)} ${this.currencyLabel}`
          : '—';
      }
      if (key === 'selling_unit_price') {
        return item.selling_unit_price !== null && item.selling_unit_price !== undefined
          ? `${this.main.formatDisplayNumber(item.selling_unit_price)} ${this.currencyLabel}`
          : '—';
      }
      if (key === 'production_unit_price') {
        return item.production_unit_price !== null && item.production_unit_price !== undefined
          ? `${this.main.formatDisplayNumber(item.production_unit_price)} ${this.currencyLabel}`
          : '—';
      }
      if (key === 'notes') return item.notes || '—';
      return item[key] ?? '';
    },
    getPriceRuleSortValue(item, key) {
      if (key === 'mode') return item.is_readonly ? 1 : 0;
      if (key === 'rule_status') return !item.date_end ? 1 : 0;
      if (key === 'date_start') {
        return item.date_start ? new Date(String(item.date_start).substring(0, 10) + 'T00:00:00').getTime() : null;
      }
      if (key === 'date_end') {
        return item.date_end ? new Date(String(item.date_end).substring(0, 10) + 'T00:00:00').getTime() : Number.MAX_SAFE_INTEGER;
      }
      if (key === 'purchase_unit_price') return item.purchase_unit_price !== null && item.purchase_unit_price !== undefined ? Number(item.purchase_unit_price) : -1;
      if (key === 'selling_unit_price') return item.selling_unit_price !== null && item.selling_unit_price !== undefined ? Number(item.selling_unit_price) : -1;
      if (key === 'production_unit_price') return item.production_unit_price !== null && item.production_unit_price !== undefined ? Number(item.production_unit_price) : -1;
      return undefined;
    },
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const r = await axios.get('/api/package-types');
        this.items = r.data.package_types || [];
        usePackageType().list = this.items;
        this._hasLoaded = true;
        this._wsDirty = false;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      this.form = item
        ? {
            name_fr: item.name_fr,
            name_en: item.name_en || '',
            name_es: item.name_es || '',
            name_in_invoice: item.name_in_invoice || '',
            size: item.size || '',
            description: item.description || '',
            type_emballage: item.type_emballage || '',
          }
        : {
            name_fr: '',
            name_en: '',
            name_es: '',
            name_in_invoice: '',
            size: '',
            description: '',
            type_emballage: '',
          };
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const payload = {
          ...this.form,
          size: this.form.size !== null && this.form.size !== undefined ? String(this.form.size) : '',
        };
        const displayName = this.form.name_fr || this.form.name_en || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/package-types/${this.editing.id}`, payload)
          : await axios.post('/api/package-types', payload);
        const saved = res.data?.package_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const wsPayload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.items, wsPayload);
          const pkgStore = usePackageType();
          if (pkgStore.list !== this.items && Array.isArray(pkgStore.list)) {
            patchUnscopedList(pkgStore.list, wsPayload);
          }
          mitt.emit('model-changed', { model: 'PackageType', ...wsPayload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'package_type_updated' : 'package_type_created'), displayName, 'success');
        this.dialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || 'Error', 'error');
      }
      this.saving = false;
    },
    confirmDelete(item) { this.deleteTarget = item; this.deleteDialog = true; },
    async executeDelete() {
      this.deleteDialog = false;
      if (!this.deleteTarget) return;
      const targetId = Number(this.deleteTarget.id);
      const targetName = this.deleteTarget.name_fr || this.deleteTarget.name_en || '';
      try {
        await axios.delete(`/api/package-types/${targetId}`);
        const wsPayload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.items, wsPayload);
        const pkgStore = usePackageType();
        if (pkgStore.list !== this.items && Array.isArray(pkgStore.list)) {
          patchUnscopedList(pkgStore.list, wsPayload);
        }
        mitt.emit('model-changed', { model: 'PackageType', ...wsPayload, _local: true });
        this.triggerSummarySnackbar(this.$t('package_type_deleted'), targetName, 'success');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), 'Delete failed', 'error');
      }
      this.deleteTarget = null;
    },

    // -- Package Unit Prices Modal Methods --
    openPriceDialog(item) {
      this.selectedPackageForPrice = item;
      this.priceDialog = true;
      this.resetPriceForm();
      this.fetchPriceRules(item.id);
    },
    closePriceDialog() {
      this.priceDialog = false;
      this.selectedPackageForPrice = null;
      this.priceRulesList = [];
      this.resetPriceForm();
    },
    resetPriceForm() {
      this.editingPriceRule = null;
      this.priceFormError = '';
      this.priceForm = {
        purchase_unit_price: null,
        selling_unit_price: null,
        production_unit_price: null,
        is_readonly: false,
        notes: '',
        period_mode: 'ongoing',
      };
      const today = new Date();
      this.priceSingleDateVC = today;
      this.priceDateRangeVC = { start: today, end: today };
    },
    async fetchPriceRules(packageTypeId) {
      this.loadingPriceRules = true;
      try {
        const res = await axios.get(`/api/package-types/${packageTypeId}/prices`);
        const raw =
          res.data?.package_type_prices ??
          res.data?.prices ??
          (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);
        const normalized = raw.map(normalizePriceRule).filter(Boolean);
        this.priceRulesList = sortPriceRules(normalized);
        // Merge fresh package rules into global cache store without dropping other packages
        const otherPkgRules = this.packageTypeStore.prices.filter(
          (r) => Number(r.package_type_id) !== Number(packageTypeId)
        );
        this.packageTypeStore.setPrices([...otherPkgRules, ...normalized]);
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || '', 'error');
      }
      this.loadingPriceRules = false;
    },
    editPriceRule(item) {
      this.editingPriceRule = item;
      this.priceFormError = '';
      const startStr = item.date_start ? String(item.date_start).substring(0, 10) : '';
      const endStr = item.date_end ? String(item.date_end).substring(0, 10) : '';
      const start = startStr ? new Date(startStr + 'T00:00:00') : new Date();
      const end = endStr ? new Date(endStr + 'T00:00:00') : new Date();
      this.priceSingleDateVC = start;
      this.priceDateRangeVC = { start, end };
      this.priceForm = {
        purchase_unit_price: item.purchase_unit_price !== null && item.purchase_unit_price !== undefined ? item.purchase_unit_price : null,
        selling_unit_price: item.selling_unit_price !== null && item.selling_unit_price !== undefined ? item.selling_unit_price : null,
        production_unit_price: item.production_unit_price !== null && item.production_unit_price !== undefined ? item.production_unit_price : null,
        is_readonly: Boolean(item.is_readonly),
        notes: item.notes || '',
        period_mode: item.date_end ? 'date_range' : 'ongoing',
      };
    },
    async savePriceRule() {
      if (!this.selectedPackageForPrice?.id) return;
      const purchase = parseOptionalPrice(this.priceForm.purchase_unit_price);
      const selling = parseOptionalPrice(this.priceForm.selling_unit_price);
      const production = parseOptionalPrice(this.priceForm.production_unit_price);

      if (purchase === null && selling === null && production === null) {
        this.priceFormError = this.$t('pkg_price_at_least_one_required');
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('pkg_price_at_least_one_required'), 'error');
        return;
      }
      if ((purchase !== null && purchase < 0) || (selling !== null && selling < 0) || (production !== null && production < 0)) {
        this.priceFormError = this.$t('please_fill_all_required_fields');
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('please_fill_all_required_fields'), 'error');
        return;
      }

      const startStr = this.priceStartDateDisplay;
      const isOngoing = this.priceForm.period_mode === 'ongoing';
      const endStr = isOngoing ? null : this.formatLocalDate(this.priceDateRangeVC?.end);
      if (!startStr || startStr === '-' || (!isOngoing && !endStr)) {
        this.priceFormError = this.$t('please_fill_all_required_fields');
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('please_fill_all_required_fields'), 'error');
        return;
      }

      this.priceFormError = '';
      this.savingPriceRule = true;
      try {
        const payload = {
          package_type_id: Number(this.selectedPackageForPrice.id),
          is_ongoing: isOngoing,
          date_start: startStr,
          date_end: endStr,
          purchase_unit_price: purchase,
          selling_unit_price: selling,
          production_unit_price: production,
          is_readonly: Boolean(this.priceForm.is_readonly),
          notes: (this.priceForm.notes || '').trim() || null,
        };

        const wasEdit = Boolean(this.editingPriceRule);
        const res = wasEdit
          ? await axios.put(`/api/package-type-prices/${this.editingPriceRule.id}`, payload)
          : await axios.post(`/api/package-types/${this.selectedPackageForPrice.id}/prices`, payload);

        const rawSaved = res.data?.package_type_price || res.data?.data || res.data;
        const saved = normalizePriceRule(rawSaved);
        const wsAction = wasEdit ? 'updated' : 'created';
        if (saved && saved.id) {
          patchUnscopedList(this.priceRulesList, {
            action: wsAction,
            record_id: saved.id,
            record_data: saved,
          });
          this.priceRulesList = sortPriceRules(this.priceRulesList);
          this.packageTypeStore.patchPriceFromWs(wsAction, saved.id, saved);
          mitt.emit('model-changed', {
            model: 'PackageTypePrice',
            action: wsAction,
            record_id: saved.id,
            record_data: saved,
            _local: true,
          });
        } else {
          await this.fetchPriceRules(this.selectedPackageForPrice.id);
        }

        const recalcCount = this.extractRecalcCount(res.data?.recalculation);
        const detailParts = [
          this.selectedPackageLabel,
          this.formatRulePeriodLabel(saved || payload),
        ];
        const summaryPrices = this.formatRulePricesSummary(saved || payload);
        if (summaryPrices) detailParts.push(summaryPrices);
        if (recalcCount > 0) {
          detailParts.push(`${recalcCount} ${this.$t('productions_updated')}`);
        }

        this.triggerSummarySnackbar(
          this.$t(wasEdit ? 'pkg_price_updated' : 'pkg_price_saved'),
          detailParts.join(' • '),
          'success'
        );
        this.resetPriceForm();
      } catch (e) {
        console.error(e);
        const msg = e.response?.data?.message || this.$t('an_error_occurred');
        this.priceFormError = msg;
        this.triggerSummarySnackbar(this.$t('error_occurred'), msg, 'error');
      }
      this.savingPriceRule = false;
    },
    confirmDeletePriceRule(item) {
      this.deletePriceTarget = item;
      this.deletePriceDialog = true;
    },
    async executeDeletePriceRule() {
      if (!this.deletePriceTarget?.id) return;
      const target = this.deletePriceTarget;
      const targetId = Number(target.id);
      this.deletingPriceRule = true;
      try {
        const res = await axios.delete(`/api/package-type-prices/${targetId}`);
        patchUnscopedList(this.priceRulesList, { action: 'deleted', record_id: targetId, record_data: null });
        this.packageTypeStore.patchPriceFromWs('deleted', targetId, null);
        mitt.emit('model-changed', {
          model: 'PackageTypePrice',
          action: 'deleted',
          record_id: targetId,
          record_data: null,
          _local: true,
        });

        if (this.editingPriceRule && Number(this.editingPriceRule.id) === targetId) {
          this.resetPriceForm();
        }

        const recalcCount = this.extractRecalcCount(res.data?.recalculation);
        const detailParts = [
          this.selectedPackageLabel,
          this.formatRulePeriodLabel(target),
        ];
        if (recalcCount > 0) {
          detailParts.push(`${recalcCount} ${this.$t('productions_updated')}`);
        }

        this.triggerSummarySnackbar(
          this.$t('pkg_price_deleted'),
          detailParts.join(' • '),
          'success'
        );
        this.deletePriceDialog = false;
        this.deletePriceTarget = null;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || this.$t('an_error_occurred'), 'error');
      }
      this.deletingPriceRule = false;
    },
  },
};
</script>

<style scoped>
.pm-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.pm-hero { background: linear-gradient(135deg, #37474F 0%, #546E7A 40%, #78909C 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.pm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.pm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.pm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }

.pm-price-dialog-hero {
  background: linear-gradient(135deg, #37474F 0%, #546E7A 40%, #78909C 100%);
}
.pm-price-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.16);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.pm-snapshot-strip {
  border: 1px solid rgba(84, 110, 122, 0.22);
  background: rgba(84, 110, 122, 0.05);
}

.pm-price-form-card {
  border-color: rgba(84, 110, 122, 0.26) !important;
  background: rgba(84, 110, 122, 0.03);
}

.pm-accent-text {
  color: #546E7A;
}

.pm-enforcement-hint--readonly {
  background: rgba(84, 110, 122, 0.09);
  border: 1px solid rgba(84, 110, 122, 0.28);
  color: #37474F;
}

.pm-enforcement-hint--optional {
  background: rgba(245, 158, 11, 0.09);
  border: 1px solid rgba(245, 158, 11, 0.28);
  color: #92400E;
}

.pm-delete-target-box {
  background: rgba(84, 110, 122, 0.08);
  border: 1px solid rgba(84, 110, 122, 0.18);
  color: #546E7A;
}

.pm-current-prices-cell {
  cursor: pointer;
  padding: 2px 4px;
  border-radius: 8px;
  transition: background-color 0.15s ease;
}

.pm-current-prices-cell:hover {
  background: rgba(84, 110, 122, 0.08);
}

.pm-price-chip {
  cursor: pointer;
}

.pm-price-chip--empty {
  opacity: 0.78;
}

.pm-notes-cell {
  display: inline-block;
  max-width: 155px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
}

.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

:deep(.v-theme--dark) .pm-accent-text,
.v-theme--dark .pm-accent-text {
  color: #B0BEC5;
}

:deep(.v-theme--dark) .pm-snapshot-strip,
.v-theme--dark .pm-snapshot-strip {
  background: rgba(120, 144, 156, 0.11);
  border-color: rgba(144, 164, 174, 0.26);
}

:deep(.v-theme--dark) .pm-price-form-card,
.v-theme--dark .pm-price-form-card {
  background: rgba(120, 144, 156, 0.06);
  border-color: rgba(144, 164, 174, 0.26) !important;
}

:deep(.v-theme--dark) .pm-enforcement-hint--readonly,
.v-theme--dark .pm-enforcement-hint--readonly {
  background: rgba(120, 144, 156, 0.16);
  border-color: rgba(144, 164, 174, 0.34);
  color: #CFD8DC;
}

:deep(.v-theme--dark) .pm-enforcement-hint--optional,
.v-theme--dark .pm-enforcement-hint--optional {
  background: rgba(245, 158, 11, 0.14);
  border-color: rgba(245, 158, 11, 0.32);
  color: #FDE68A;
}

:deep(.v-theme--dark) .pm-delete-target-box,
.v-theme--dark .pm-delete-target-box {
  background: rgba(120, 144, 156, 0.14);
  border-color: rgba(120, 144, 156, 0.28);
  color: #CFD8DC;
}

:deep(.v-theme--dark) .pm-chip-selling,
.v-theme--dark .pm-chip-selling {
  color: #B39DDB !important;
}
</style>
