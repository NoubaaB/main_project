<template>
  <v-card class="gm-card" elevation="0">
    <!-- Hero Header -->
    <div class="gm-hero">
      <div class="gm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="gm-hero-icon">
            <v-icon size="28" color="white">mdi-leaf</v-icon>
          </div>
          <div>
            <div class="gm-hero-title">{{ $t('guano_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_guano_types') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_guano_types"
        :items="items"
        :headers="headers"
        :loading="loading"
        color="#388E3C"
        :title="$t('guano_management')"
        :subtitle="$t('manage_guano_types')"
        icon="mdi-leaf"
        export-filename="guano_types"
        :actions-width="156"
        :get-column-value="getColumnValue"
        :get-sort-value="getSortValue"
        :can-create="true"
        :create-label="$t('add_guano_type')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#388E3C"
            variant="flat"
            rounded="pill"
            size="small"
            class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
            prepend-icon="mdi-plus"
            @click="openDialog(null)"
          >
            {{ $t('add_guano_type') }}
          </v-btn>
        </template>

        <template #[`item.image`]="{ item }">
          <v-avatar v-if="item.image" size="32" rounded="lg"><v-img :src="item.image" cover></v-img></v-avatar>
          <span v-else class="text-medium-emphasis">-</span>
        </template>

        <template #[`item.current_prices`]="{ item }">
          <div
            class="gm-current-prices-cell d-flex align-center justify-center flex-wrap ga-1"
            role="button"
            tabindex="0"
            @click="openPriceDialog(item)"
            @keydown.enter.prevent="openPriceDialog(item)"
          >
            <template v-if="hasAnyCurrentGuanoPrice(item.id)">
              <v-tooltip
                v-if="getGuanoCurrentPrices(item.id).charge.unit_price !== null || getGuanoCurrentPrices(item.id).charge.categoryRulesCount > 0"
                :text="buildGuanoPriceChipTooltip('charge', getGuanoCurrentPrices(item.id).charge)"
                location="top"
              >
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#42A5F5"
                    variant="tonal"
                    class="gm-currency-num font-weight-bold gm-price-chip"
                  >
                    <v-icon start size="12">mdi-cart-arrow-down</v-icon>
                    <span v-if="getGuanoCurrentPrices(item.id).charge.unit_price !== null">
                      {{ main.formatDisplayNumber(getGuanoCurrentPrices(item.id).charge.unit_price) }}
                    </span>
                    <v-icon
                      v-if="getGuanoCurrentPrices(item.id).charge.is_readonly"
                      size="11"
                      class="ms-1"
                    >mdi-lock-outline</v-icon>
                    <span
                      v-if="getGuanoCurrentPrices(item.id).charge.categoryRulesCount > 0"
                      class="gm-cat-count-tag"
                      :class="{ 'ms-1': getGuanoCurrentPrices(item.id).charge.unit_price !== null }"
                    >{{ $t('fish_price_category_rules_badge', { count: getGuanoCurrentPrices(item.id).charge.categoryRulesCount }) }}</span>
                  </v-chip>
                </template>
              </v-tooltip>

              <v-tooltip
                v-if="getGuanoCurrentPrices(item.id).production.unit_price !== null || getGuanoCurrentPrices(item.id).production.categoryRulesCount > 0"
                :text="buildGuanoPriceChipTooltip('production', getGuanoCurrentPrices(item.id).production)"
                location="top"
              >
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#00897B"
                    variant="tonal"
                    class="gm-currency-num font-weight-bold gm-price-chip"
                  >
                    <v-icon start size="12">mdi-factory</v-icon>
                    <span v-if="getGuanoCurrentPrices(item.id).production.unit_price !== null">
                      {{ main.formatDisplayNumber(getGuanoCurrentPrices(item.id).production.unit_price) }}
                    </span>
                    <v-icon
                      v-if="getGuanoCurrentPrices(item.id).production.is_readonly"
                      size="11"
                      class="ms-1"
                    >mdi-lock-outline</v-icon>
                    <span
                      v-if="getGuanoCurrentPrices(item.id).production.categoryRulesCount > 0"
                      class="gm-cat-count-tag"
                      :class="{ 'ms-1': getGuanoCurrentPrices(item.id).production.unit_price !== null }"
                    >{{ $t('fish_price_category_rules_badge', { count: getGuanoCurrentPrices(item.id).production.categoryRulesCount }) }}</span>
                  </v-chip>
                </template>
              </v-tooltip>

              <v-tooltip
                v-if="getGuanoCurrentPrices(item.id).shipping.unit_price !== null || getGuanoCurrentPrices(item.id).shipping.categoryRulesCount > 0"
                :text="buildGuanoPriceChipTooltip('shipping', getGuanoCurrentPrices(item.id).shipping)"
                location="top"
              >
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#4643a0"
                    variant="tonal"
                    class="gm-currency-num font-weight-bold gm-price-chip gm-chip-shipping"
                  >
                    <v-icon start size="12">mdi-truck-delivery-outline</v-icon>
                    <span v-if="getGuanoCurrentPrices(item.id).shipping.unit_price !== null">
                      {{ main.formatDisplayNumber(getGuanoCurrentPrices(item.id).shipping.unit_price) }}
                    </span>
                    <v-icon
                      v-if="getGuanoCurrentPrices(item.id).shipping.is_readonly"
                      size="11"
                      class="ms-1"
                    >mdi-lock-outline</v-icon>
                    <span
                      v-if="getGuanoCurrentPrices(item.id).shipping.categoryRulesCount > 0"
                      class="gm-cat-count-tag"
                      :class="{ 'ms-1': getGuanoCurrentPrices(item.id).shipping.unit_price !== null }"
                    >{{ $t('fish_price_category_rules_badge', { count: getGuanoCurrentPrices(item.id).shipping.categoryRulesCount }) }}</span>
                  </v-chip>
                </template>
              </v-tooltip>
            </template>

            <v-tooltip v-else :text="$t('guano_price_manage_action')" location="top">
              <template #activator="{ props }">
                <v-chip
                  v-bind="props"
                  size="x-small"
                  color="#388E3C"
                  variant="tonal"
                  class="gm-price-chip gm-price-chip--empty"
                >
                  <v-icon start size="12">mdi-tag-plus-outline</v-icon>
                  {{ $t('guano_price_not_configured') }}
                </v-chip>
              </template>
            </v-tooltip>
          </div>
        </template>

        <template #[`item.actions`]="{ item }">
          <div class="param-actions-cell">
            <v-tooltip :text="$t('guano_price_manage_action')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#388E3C" class="param-action-btn" @click="openPriceDialog(item)">
                  <v-icon size="15">mdi-tag-multiple-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#388E3C" class="param-action-btn" @click="openDialog(item)">
                  <v-icon size="15">mdi-pencil</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
            <v-tooltip :text="$t('delete')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="confirmDelete(item)">
                  <v-icon size="15">mdi-delete-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- Edit/Add Dialog -->
    <v-dialog v-model="dialog" max-width="600" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(56, 142, 60, 0.15); color: #388E3C;">
                <v-icon size="24">{{ editing ? 'mdi-pencil-box-outline' : 'mdi-plus-circle-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">{{ editing ? $t('edit_guano_type') : $t('add_guano_type') }}</div>
                <div class="param-dialog-subtitle">{{ $t('manage_guano_types') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="dialog = false" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <v-row dense>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_in_invoice" :label="$t('name_in_invoice')" prepend-inner-icon="mdi-receipt-text-outline" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.scientific_name" :label="$t('scientific_name')" prepend-inner-icon="mdi-leaf" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.image" :label="$t('image_url')" variant="outlined" density="compact" rounded="lg" color="#388E3C" prepend-inner-icon="mdi-image-outline" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12"><v-textarea v-model="form.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#388E3C" rows="2" auto-grow hide-details="auto"></v-textarea></v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" color="red-lighten-1" rounded="lg" class="px-4" @click="dialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="#388E3C" variant="flat" rounded="lg" class="px-5 text-white font-weight-bold" @click="save" :loading="saving" prepend-icon="mdi-content-save">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(244, 67, 54, 0.12); color: #f44336; width: 56px; height: 56px;">
            <v-icon size="32">mdi-alert-circle-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('confirm_delete_message') }}
          </div>
          <div v-if="deleteTarget" class="pa-3 rounded-lg text-left" style="background: rgba(244,67,54,.06); border: 1px solid rgba(244, 67, 54, 0.15);">
            <div class="font-weight-bold">{{ deleteTarget.name_fr || deleteTarget.name_en || deleteTarget.name_es }}</div>
            <div class="text-caption text-medium-emphasis" v-if="deleteTarget.scientific_name">{{ deleteTarget.scientific_name }}</div>
          </div>
        </div>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" rounded="lg" color="red-lighten-1" class="px-4" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="error" variant="flat" rounded="lg" class="px-5 font-weight-bold" @click="executeDelete" prepend-icon="mdi-delete">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= GUANO UNIT PRICES MODAL ============= -->
    <v-dialog v-model="priceDialog" max-width="1040" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="gm-price-dialog-hero">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="gm-price-hero-icon">
                <v-icon size="24" color="white">mdi-tag-multiple-outline</v-icon>
              </div>
              <div>
                <div class="text-h6 font-weight-bold" style="line-height: 1.2;">
                  {{ $t('guano_price_modal_title') }} — {{ selectedGuanoLabel }}
                </div>
                <div class="text-caption" style="opacity: 0.85;">
                  {{ $t('guano_price_modal_subtitle') }}
                </div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="closePriceDialog" />
          </div>
        </div>

        <v-card-text class="pa-5 param-dialog-body" style="max-height: 78vh;">
          <!-- Live Effective Prices Snapshot Strip -->
          <div v-if="selectedGuanoForPrice" class="gm-snapshot-strip rounded-xl pa-3 mb-4 d-flex flex-wrap align-center justify-space-between ga-3">
            <div class="d-flex align-center ga-2 text-caption font-weight-bold text-medium-emphasis">
              <v-icon size="16" color="#388E3C">mdi-check-decagram-outline</v-icon>
              <span>{{ $t('guano_price_current_prices') }}</span>
            </div>
            <div class="d-flex flex-wrap align-center ga-2">
              <v-chip size="small" color="#42A5F5" variant="tonal" class="gm-currency-num font-weight-bold">
                <v-icon start size="14">mdi-cart-arrow-down</v-icon>
                {{ $t('fish_price_module_charge') }}:
                <span class="ms-1">
                  {{ selectedCurrentGuanoPrices.charge.unit_price !== null ? main.formatDisplayNumber(selectedCurrentGuanoPrices.charge.unit_price) + ' ' + currencyLabel : $t('guano_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentGuanoPrices.charge.is_readonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
                <span v-if="selectedCurrentGuanoPrices.charge.categoryRulesCount > 0" class="gm-cat-count-tag ms-1">
                  {{ $t('fish_price_category_rules_badge', { count: selectedCurrentGuanoPrices.charge.categoryRulesCount }) }}
                </span>
              </v-chip>

              <v-chip size="small" color="#00897B" variant="tonal" class="gm-currency-num font-weight-bold">
                <v-icon start size="14">mdi-factory</v-icon>
                {{ $t('fish_price_module_production') }}:
                <span class="ms-1">
                  {{ selectedCurrentGuanoPrices.production.unit_price !== null ? main.formatDisplayNumber(selectedCurrentGuanoPrices.production.unit_price) + ' ' + currencyLabel : $t('guano_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentGuanoPrices.production.is_readonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
                <span v-if="selectedCurrentGuanoPrices.production.categoryRulesCount > 0" class="gm-cat-count-tag ms-1">
                  {{ $t('fish_price_category_rules_badge', { count: selectedCurrentGuanoPrices.production.categoryRulesCount }) }}
                </span>
              </v-chip>

              <v-chip size="small" color="#4643a0" variant="tonal" class="gm-currency-num font-weight-bold gm-chip-shipping">
                <v-icon start size="14">mdi-truck-delivery-outline</v-icon>
                {{ $t('fish_price_module_shipping') }}:
                <span class="ms-1">
                  {{ selectedCurrentGuanoPrices.shipping.unit_price !== null ? main.formatDisplayNumber(selectedCurrentGuanoPrices.shipping.unit_price) + ' ' + currencyLabel : $t('guano_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentGuanoPrices.shipping.is_readonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
                <span v-if="selectedCurrentGuanoPrices.shipping.categoryRulesCount > 0" class="gm-cat-count-tag ms-1">
                  {{ $t('fish_price_category_rules_badge', { count: selectedCurrentGuanoPrices.shipping.categoryRulesCount }) }}
                </span>
              </v-chip>
            </div>
          </div>

          <!-- Rule Form Card (AddCharge-style inputs) -->
          <v-card variant="outlined" class="rounded-xl pa-4 mb-4 gm-price-form-card">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="text-subtitle-2 font-weight-bold d-flex align-center gm-accent-text">
                <v-icon size="18" :color="activeModuleColor" class="mr-1">
                  {{ editingPriceRule ? 'mdi-pencil-outline' : 'mdi-plus-circle-outline' }}
                </v-icon>
                {{ editingPriceRule ? ($t('edit') + ' • ' + $t('guano_price_modal_title')) : $t('guano_price_modal_title') }}
              </div>
              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip
                  size="x-small"
                  :color="activeModuleColor"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ priceForm.category_ids.length ? 'mdi-shape-outline' : 'mdi-earth' }}</v-icon>
                  {{ priceForm.category_ids.length ? $t('fish_price_scope_categories') : $t('fish_price_scope_global') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="priceForm.is_readonly ? '#388E3C' : '#F59E0B'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-pencil-outline' }}</v-icon>
                  {{ priceForm.is_readonly ? $t('fish_price_mode_readonly') : $t('fish_price_mode_optional') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="priceForm.period_mode === 'ongoing' ? 'success' : '#388E3C'"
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
              <!-- 1. Module Selector -->
              <v-col cols="12" class="mb-2">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div class="text-caption font-weight-bold gm-accent-text d-flex align-center">
                    <v-icon size="15" :color="activeModuleColor" class="mr-1">mdi-view-grid-outline</v-icon>
                    {{ $t('fish_price_module') }} *
                  </div>
                  <SegmentedPillToggle
                    v-model="priceForm.module"
                    size="small"
                    :color="activeModuleColor"
                    :items="[
                      { value: 'charge', label: $t('fish_price_module_charge'), icon: 'mdi-cart-arrow-down' },
                      { value: 'production', label: $t('fish_price_module_production'), icon: 'mdi-factory' },
                      { value: 'shipping', label: $t('fish_price_module_shipping'), icon: 'mdi-truck-delivery-outline' }
                    ]"
                    @update:modelValue="onPriceModuleChange"
                  />
                </div>
              </v-col>

              <!-- 2. Module Categories Multi-Select -->
              <v-col cols="12" sm="8">
                <v-autocomplete
                  v-model="priceForm.category_ids"
                  :items="activeModuleCategoryOptions"
                  item-title="label"
                  item-value="id"
                  :label="$t('fish_price_categories')"
                  :placeholder="$t('fish_price_all_categories')"
                  :hint="$t('fish_price_categories_hint')"
                  persistent-hint
                  prepend-inner-icon="mdi-shape-outline"
                  variant="outlined"
                  density="compact"
                  rounded
                  multiple
                  chips
                  closable-chips
                  clearable
                  :color="activeModuleColor"
                  class="mb-2"
                >
                  <template #chip="{ props, item }">
                    <v-chip
                      v-bind="props"
                      size="small"
                      :color="activeModuleColor"
                      variant="tonal"
                      class="font-weight-medium"
                    >
                      {{ item.title }}
                    </v-chip>
                  </template>
                </v-autocomplete>
              </v-col>

              <!-- 3. Unit Price -->
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="priceForm.unit_price"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="$t('unit_price') + ' *'"
                  :suffix="currencyLabel"
                  prepend-inner-icon="mdi-cash"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  :color="activeModuleColor"
                  hide-details="auto"
                  class="mb-2"
                  @update:modelValue="priceFormError = ''"
                ></v-text-field>
              </v-col>

              <!-- 4. Enforcement Mode (Optional vs Readonly) -->
              <v-col cols="12" class="mt-1 mb-2">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold gm-accent-text d-flex align-center">
                    <v-icon size="15" :color="priceForm.is_readonly ? '#388E3C' : '#F59E0B'" class="mr-1">
                      {{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-shield-edit-outline' }}
                    </v-icon>
                    {{ $t('fish_price_enforcement_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="priceForm.is_readonly"
                    size="small"
                    :color="priceForm.is_readonly ? '#388E3C' : '#F59E0B'"
                    :items="[
                      { value: false, label: $t('fish_price_mode_optional'), icon: 'mdi-pencil-outline' },
                      { value: true, label: $t('fish_price_mode_readonly'), icon: 'mdi-lock-outline' }
                    ]"
                  />
                </div>
                <div
                  class="gm-enforcement-hint rounded-lg px-3 py-2 d-flex align-center ga-2 text-caption"
                  :class="priceForm.is_readonly ? 'gm-enforcement-hint--readonly' : 'gm-enforcement-hint--optional'"
                >
                  <v-icon size="16" :color="priceForm.is_readonly ? '#388E3C' : '#F59E0B'">
                    {{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-information-outline' }}
                  </v-icon>
                  <span>{{ priceForm.is_readonly ? $t('guano_price_mode_readonly_hint') : $t('fish_price_mode_optional_hint') }}</span>
                </div>
              </v-col>

              <!-- 5. Duration Mode & VCalendar -->
              <v-col cols="12" class="mt-1">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold gm-accent-text d-flex align-center">
                    <v-icon size="15" :color="activeModuleColor" class="mr-1">mdi-calendar-clock-outline</v-icon>
                    {{ $t('wap_duration_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="priceForm.period_mode"
                    size="small"
                    :color="activeModuleColor"
                    :items="[
                      { value: 'ongoing', label: $t('wap_ongoing_label'), icon: 'mdi-infinity' },
                      { value: 'date_range', label: $t('wap_dated_range_label'), icon: 'mdi-calendar-range' }
                    ]"
                  />
                </div>

                <!-- VCalendar DatePicker (CLAUDE.md Rule 4: indigo/teal/purple — ZERO literal blue) -->
                <DatePicker
                  v-if="priceForm.period_mode === 'date_range'"
                  v-model.range="priceDateRangeVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  :color="priceCalendarColor"
                  class="rounded-lg mb-2"
                />
                <DatePicker
                  v-else
                  v-model="priceSingleDateVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  :color="priceCalendarColor"
                  class="rounded-lg mb-2"
                />

                <!-- Formatted Start / End Chip Preview -->
                <div class="d-flex align-center flex-wrap ga-3 text-caption mt-2 mb-2">
                  <v-chip size="small" :color="activeModuleColor" variant="tonal" class="font-weight-bold gm-currency-num">
                    <v-icon start size="14">mdi-calendar-start</v-icon>
                    {{ $t('date_start') }}: {{ priceStartDateDisplay }}
                  </v-chip>
                  <v-icon size="14" :color="activeModuleColor">mdi-arrow-right</v-icon>
                  <v-chip
                    size="small"
                    :color="priceForm.period_mode === 'ongoing' ? 'success' : activeModuleColor"
                    variant="tonal"
                    class="font-weight-bold gm-currency-num"
                  >
                    <v-icon start size="14">{{ priceForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-end' }}</v-icon>
                    {{ $t('date_end') }}: {{ priceEndDateDisplay }}
                  </v-chip>
                </div>
              </v-col>

              <!-- 6. Optional Notes -->
              <v-col cols="12" class="mt-1">
                <v-text-field
                  v-model="priceForm.notes"
                  :label="$t('notes')"
                  prepend-inner-icon="mdi-note-text-outline"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  :color="activeModuleColor"
                  maxlength="500"
                  counter="500"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <!-- Form Submit / Reset Actions -->
              <v-col cols="12" class="d-flex align-center justify-end mt-2 ga-2">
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
                  :color="activeModuleColor"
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

          <!-- Price History Table Header + Module Filter -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
            <div class="text-subtitle-2 font-weight-bold d-flex align-center ga-2">
              <v-icon size="18" color="#388E3C">mdi-history</v-icon>
              <span>{{ $t('price_history') }}</span>
            </div>
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="text-caption text-medium-emphasis">{{ $t('fish_price_filter_module') }}:</span>
              <SegmentedPillToggle
                v-model="priceModuleFilter"
                size="x-small"
                color="#388E3C"
                :items="[
                  { value: 'all', label: $t('fish_price_all_modules'), badge: priceRulesList.length },
                  { value: 'charge', label: $t('fish_price_module_charge'), icon: 'mdi-cart-arrow-down' },
                  { value: 'production', label: $t('fish_price_module_production'), icon: 'mdi-factory' },
                  { value: 'shipping', label: $t('fish_price_module_shipping'), icon: 'mdi-truck-delivery-outline' }
                ]"
              />
            </div>
          </div>

          <ErpDataTable
            table-key="param_guano_type_prices"
            :items="filteredPriceRulesList"
            :headers="priceHeaders"
            :loading="loadingPriceRules"
            color="#388E3C"
            :title="$t('price_history')"
            :subtitle="selectedGuanoLabel"
            icon="mdi-tag-multiple-outline"
            export-filename="guano_type_prices"
            :fullscreen-in-dialog="true"
            max-height="360px"
            :actions-width="100"
            :get-column-value="getPriceRuleColumnValue"
            :get-sort-value="getPriceRuleSortValue"
            :can-create="false"
            empty-icon="mdi-tag-off-outline"
            :empty-title="$t('guano_price_no_rules')"
          >
            <template #[`item.module`]="{ item }">
              <v-chip
                size="x-small"
                :color="getModuleColor(item.module)"
                variant="tonal"
                class="font-weight-bold"
                :class="{ 'gm-chip-shipping': item.module === 'shipping' }"
              >
                <v-icon start size="12">{{ getModuleIcon(item.module) }}</v-icon>
                {{ getModuleLabel(item.module) }}
              </v-chip>
            </template>

            <template #[`item.categories`]="{ item }">
              <div v-if="Array.isArray(item.category_ids) && item.category_ids.length > 0" class="d-flex align-center justify-center flex-wrap ga-1">
                <v-chip
                  v-for="catId in item.category_ids.slice(0, 2)"
                  :key="item.id + '-cat-' + catId"
                  size="x-small"
                  :color="getModuleColor(item.module)"
                  variant="tonal"
                  class="font-weight-medium"
                  :class="{ 'gm-chip-shipping': item.module === 'shipping' }"
                >
                  {{ resolveCategoryName(item.module, catId) }}
                </v-chip>
                <v-tooltip
                  v-if="item.category_ids.length > 2"
                  :text="formatRuleCategoriesLabel(item)"
                  location="top"
                  max-width="320"
                >
                  <template #activator="{ props }">
                    <v-chip
                      v-bind="props"
                      size="x-small"
                      :color="getModuleColor(item.module)"
                      variant="outlined"
                      class="font-weight-bold"
                    >
                      +{{ item.category_ids.length - 2 }}
                    </v-chip>
                  </template>
                </v-tooltip>
              </div>
              <v-chip
                v-else
                size="x-small"
                color="#388E3C"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-earth</v-icon>
                {{ $t('fish_price_all_categories') }}
              </v-chip>
            </template>

            <template #[`item.enforcement_mode`]="{ item }">
              <v-chip
                size="x-small"
                :color="item.is_readonly ? '#388E3C' : '#F59E0B'"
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
                :color="!item.date_end ? 'success' : '#388E3C'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ !item.date_end ? 'mdi-infinity' : 'mdi-calendar-range' }}</v-icon>
                {{ !item.date_end ? $t('ongoing') : $t('wap_dated_badge') }}
              </v-chip>
            </template>

            <template #[`item.date_start`]="{ item }">
              <span class="gm-currency-num">{{ item.date_start ? main.formateDate(item.date_start) : '—' }}</span>
            </template>

            <template #[`item.date_end`]="{ item }">
              <v-chip
                size="x-small"
                :color="item.date_end ? '#388E3C' : 'success'"
                variant="tonal"
                class="font-weight-bold gm-currency-num"
              >
                <v-icon v-if="!item.date_end" start size="12">mdi-infinity</v-icon>
                {{ item.date_end ? main.formateDate(item.date_end) : $t('ongoing') }}
              </v-chip>
            </template>

            <template #[`item.unit_price`]="{ item }">
              <v-chip
                size="x-small"
                :color="getModuleColor(item.module)"
                variant="tonal"
                class="gm-currency-num font-weight-bold"
                :class="{ 'gm-chip-shipping': item.module === 'shipping' }"
              >
                {{ main.formatDisplayNumber(item.unit_price) }} {{ currencyLabel }}
              </v-chip>
            </template>

            <template #[`item.notes`]="{ item }">
              <v-tooltip v-if="item.notes" :text="item.notes" location="top" max-width="320">
                <template #activator="{ props }">
                  <span v-bind="props" class="gm-notes-cell text-caption text-medium-emphasis">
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
                      color="#388E3C"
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
          <v-btn @click="closePriceDialog" variant="tonal" color="#388E3C" rounded="lg" class="text-capitalize font-weight-bold">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= DELETE GUANO UNIT PRICE RULE DIALOG ============= -->
    <v-dialog v-model="deletePriceDialog" max-width="440">
      <v-card class="rounded-xl param-dialog-card">
        <div class="pa-5 pb-3 d-flex align-center ga-3">
          <div class="param-dialog-icon-badge" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
            <v-icon size="24">mdi-alert-circle-outline</v-icon>
          </div>
          <div>
            <div class="text-h6 font-weight-bold" style="line-height: 1.2;">{{ $t('confirm_delete') }}</div>
            <div class="text-caption text-medium-emphasis">{{ $t('cannot_be_undone') }}</div>
          </div>
        </div>
        <v-divider></v-divider>
        <v-card-text class="pa-5 text-body-2">
          {{ $t('guano_price_confirm_delete') }}
          <div v-if="deletePriceTarget" class="mt-2 pa-3 rounded-lg gm-delete-target-box">
            <div class="font-weight-bold mb-1">
              {{ selectedGuanoLabel }} • {{ getModuleLabel(deletePriceTarget.module) }} • {{ formatPriceRulePeriodLabel(deletePriceTarget) }}
            </div>
            <div class="text-caption text-medium-emphasis gm-currency-num">
              {{ formatRuleCategoriesLabel(deletePriceTarget) }} • {{ main.formatDisplayNumber(deletePriceTarget.unit_price) }} {{ currencyLabel }}
            </div>
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-5 d-flex align-center justify-end ga-2">
          <v-btn @click="deletePriceDialog = false" variant="tonal" color="red-lighten-1" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" prepend-icon="mdi-delete" :loading="deletingPriceRule" @click="executeDeletePriceRule">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="420"
      @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" :color="summarySnackbar.accent || '#388E3C'" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.color === 'error' ? 'error' : (summarySnackbar.accent || 'success')" class="mr-2">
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
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useGuanoType, normalizeGuanoPriceRule } from '@/stores/GuanoType';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useShippingCategory } from '@/stores/ShippingCategory';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

const GUANO_PRICE_MODULE_META = Object.freeze({
  charge: { color: '#42A5F5', icon: 'mdi-cart-arrow-down', labelKey: 'fish_price_module_charge', calendar: 'indigo' },
  production: { color: '#00897B', icon: 'mdi-factory', labelKey: 'fish_price_module_production', calendar: 'teal' },
  shipping: { color: '#4643a0', icon: 'mdi-truck-delivery-outline', labelKey: 'fish_price_module_shipping', calendar: 'purple' },
});

function sortGuanoPriceRules(rows) {
  return [...rows].sort((a, b) => {
    const dsA = String(a?.date_start || '').substring(0, 10);
    const dsB = String(b?.date_start || '').substring(0, 10);
    if (dsA !== dsB) return dsA < dsB ? 1 : -1;
    return Number(b?.id || 0) - Number(a?.id || 0);
  });
}

export default {
  name: 'GuanoManagement',
  components: { ErpDataTable, SegmentedPillToggle },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      items: [], loading: false,
      dialog: false, editing: null, saving: false,
      form: { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', scientific_name: '', image: '', description: '' },
      deleteDialog: false, deleteTarget: null,
      // Guano Unit Prices Modal state
      priceDialog: false,
      selectedGuanoForPrice: null,
      loadingPriceRules: false,
      priceRulesList: [],
      priceModuleFilter: 'all',
      editingPriceRule: null,
      savingPriceRule: false,
      priceFormError: '',
      priceForm: {
        module: 'charge',
        category_ids: [],
        unit_price: null,
        is_readonly: false,
        period_mode: 'ongoing',
        notes: '',
      },
      priceSingleDateVC: new Date(),
      priceDateRangeVC: { start: new Date(), end: new Date() },
      deletePriceDialog: false,
      deletePriceTarget: null,
      deletingPriceRule: false,
      summarySnackbar: { show: false, title: '', detail: '', color: 'success', accent: '#388E3C' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    guanoTypeStore() { return useGuanoType(); },
    chargeCategoryStore() { return useChargeCategory(); },
    productionCategoryStore() { return useProductionCategory(); },
    shippingCategoryStore() { return useShippingCategory(); },
    currencyLabel() { return this.main.currency || 'Dh'; },
    selectedGuanoLabel() {
      const guano = this.selectedGuanoForPrice;
      if (!guano) return '';
      const short = this.main.lang?.short || 'en';
      return guano['name_' + short] || guano.name_fr || guano.name_en || guano.name_es || guano.name || `#${guano.id}`;
    },
    selectedCurrentGuanoPrices() {
      void this.guanoTypeStore.priceVersion;
      if (!this.selectedGuanoForPrice?.id) {
        return {
          charge: { rule: null, unit_price: null, is_readonly: false, categoryRulesCount: 0 },
          production: { rule: null, unit_price: null, is_readonly: false, categoryRulesCount: 0 },
          shipping: { rule: null, unit_price: null, is_readonly: false, categoryRulesCount: 0 },
        };
      }
      return this.guanoTypeStore.getCurrentPricesForGuano(this.selectedGuanoForPrice.id);
    },
    activeModuleColor() {
      return GUANO_PRICE_MODULE_META[this.priceForm.module]?.color || '#388E3C';
    },
    priceCalendarColor() {
      return GUANO_PRICE_MODULE_META[this.priceForm.module]?.calendar || 'indigo';
    },
    activeModuleCategoryOptions() {
      const list = this.getCategoriesForModule(this.priceForm.module);
      const lang = this.main.lang?.short || this.main.lang?.code || 'en';
      return list.map((cat) => ({
        id: Number(cat.id),
        label: cat['name_' + lang] || cat.name_fr || cat.name_en || cat.name_es || cat.name || `#${cat.id}`,
      }));
    },
    filteredPriceRulesList() {
      if (this.priceModuleFilter === 'all') return this.priceRulesList;
      return this.priceRulesList.filter((r) => r.module === this.priceModuleFilter);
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
    headers() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'start', width: 200, minWidth: 155, skeletonType: 'text' },
        { title: this.$t('image'), key: 'image', align: 'center', width: 95, minWidth: 85, sortable: false, filterable: false, skeletonType: 'avatar' },
        { title: this.$t('guano_price_current_prices'), key: 'current_prices', align: 'center', width: 260, minWidth: 220, skeletonType: 'chip', skeletonWidth: 195 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 156, minWidth: 156, skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
    priceHeaders() {
      return [
        { title: this.$t('fish_price_module'), key: 'module', align: 'center', width: 125, minWidth: 110, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('fish_price_categories'), key: 'categories', align: 'center', width: 195, minWidth: 155, skeletonType: 'chip', skeletonWidth: 130 },
        { title: this.$t('fish_price_enforcement_mode'), key: 'enforcement_mode', align: 'center', width: 155, minWidth: 135, skeletonType: 'chip', skeletonWidth: 115 },
        { title: this.$t('wap_rule_status'), key: 'rule_status', align: 'center', width: 115, minWidth: 100, skeletonType: 'chip', skeletonWidth: 80 },
        { title: this.$t('date_start'), key: 'date_start', align: 'center', width: 115, minWidth: 100, skeletonType: 'text', skeletonWidth: 84 },
        { title: this.$t('date_end'), key: 'date_end', align: 'center', width: 120, minWidth: 100, skeletonType: 'chip', skeletonWidth: 84 },
        { title: this.$t('unit_price'), key: 'unit_price', align: 'end', width: 130, minWidth: 110, skeletonType: 'text', skeletonWidth: 86 },
        { title: this.$t('notes'), key: 'notes', align: 'start', width: 150, minWidth: 115, skeletonType: 'text', skeletonWidth: 96 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 100, minWidth: 100, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchItems();
    this.guanoTypeStore.ensurePricesLoaded();
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchItems(true);
      this.guanoTypeStore.ensurePricesLoaded(true);
    } else if (!this.guanoTypeStore.pricesLoaded) {
      this.guanoTypeStore.ensurePricesLoaded();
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
    _onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      const isBulkEvent = Boolean(isBulk || isBulkSummary || (requiresRefresh && !recordId));
      const isRemote = !isLocal && this._isActive && d.actor_id && this.auth?.user?.id && Number(d.actor_id) !== Number(this.auth.user.id);

      if (model === 'GuanoType') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchItems(true);
          return;
        }
        this._lastWsSeq = getWsReconnectSeq();
        const payload = { action, record_id: recordId, record_data: recordData };
        const res = patchUnscopedList(this.items, payload);
        if (res.needsFullRefresh) {
          this.fetchItems(true);
          return;
        }
        if (this.guanoTypeStore.list !== this.items && Array.isArray(this.guanoTypeStore.list)) {
          patchUnscopedList(this.guanoTypeStore.list, payload);
        }
        if (!isLocal && this._isActive && action && !(d.actor_id && this.auth?.user?.id && Number(d.actor_id) === Number(this.auth.user.id))) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          this.triggerSummarySnackbar(
            `${this.$t('guano_type')}: ${actionText}`,
            recordData?.name_fr || recordData?.name_en || (recordId ? `#${recordId}` : ''),
            action === 'deleted' ? 'error' : 'success',
            '#388E3C'
          );
        }
        return;
      }

      if (model === 'GuanoTypePrice') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.guanoTypeStore.ensurePricesLoaded(true);
          if (this.priceDialog && this.selectedGuanoForPrice?.id) {
            this.fetchPriceRules(this.selectedGuanoForPrice.id);
          }
          if (isRemote) {
            this.triggerSummarySnackbar(
              `${this.$t('realtime_sync')}: ${this.$t('guano_price_modal_title')}`,
              this.$t('ai_snackbar_updated_by', { user: d.user_name || this.$t('system') }),
              'success',
              '#388E3C'
            );
          }
          return;
        }

        this._lastWsSeq = getWsReconnectSeq();
        this.guanoTypeStore.patchPriceFromWs(action, recordId, recordData);

        if (this.priceDialog && this.selectedGuanoForPrice?.id) {
          const gtId = Number(this.selectedGuanoForPrice.id);
          if (action === 'deleted' || Number(recordData?.guano_type_id) === gtId) {
            const normalized = recordData ? normalizeGuanoPriceRule({ ...recordData, id: recordId || recordData.id }) : null;
            const res = patchUnscopedList(this.priceRulesList, {
              action,
              record_id: recordId,
              record_data: normalized || recordData,
            });
            if (res.needsFullRefresh) {
              this.fetchPriceRules(gtId);
            } else if (res.changed) {
              this.priceRulesList = sortGuanoPriceRules(this.priceRulesList);
            }
          }
        }

        if (isRemote && action) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          const guanoMatch = recordData?.guano_type_id
            ? this.items.find((g) => Number(g.id) === Number(recordData.guano_type_id))
            : null;
          const short = this.main.lang?.short || 'en';
          const guanoName = guanoMatch
            ? (guanoMatch['name_' + short] || guanoMatch.name_fr || guanoMatch.name_en || guanoMatch.name)
            : (recordId ? `#${recordId}` : '');
          this.triggerSummarySnackbar(
            `${this.$t('guano_price_modal_title')}: ${actionText}`,
            guanoName,
            action === 'deleted' ? 'error' : 'success',
            '#388E3C'
          );
        }
      }
    },
    triggerSummarySnackbar(title, detail = '', color = 'success', accent = '#388E3C') {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, title, detail, color, accent: accent || '#388E3C' };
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
    formatLocalDate(d) {
      if (!d) return null;
      if (typeof d === 'string') return d.substring(0, 10);
      const dt = d instanceof Date ? d : new Date(d);
      if (isNaN(dt.getTime())) return null;
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    getColumnValue(item, key) {
      if (key === 'image') return item.image || '—';
      if (key === 'current_prices') {
        const p = this.getGuanoCurrentPrices(item.id);
        const parts = [];
        for (const mod of ['charge', 'production', 'shipping']) {
          const entry = p[mod];
          if (entry.unit_price !== null || entry.categoryRulesCount > 0) {
            const valPart = entry.unit_price !== null ? `${this.main.formatDisplayNumber(entry.unit_price)} ${this.currencyLabel}` : '';
            const catPart = entry.categoryRulesCount > 0 ? this.$t('fish_price_category_rules_badge', { count: entry.categoryRulesCount }) : '';
            const lockPart = entry.is_readonly ? ` (${this.$t('fish_price_mode_readonly')})` : '';
            parts.push(`${this.getModuleLabel(mod)}: ${[valPart, catPart].filter(Boolean).join(' ')}${lockPart}`);
          }
        }
        return parts.length ? parts.join(' | ') : this.$t('guano_price_not_configured');
      }
      return item[key] ?? '';
    },
    getSortValue(item, key) {
      if (key === 'image') return item.image ? 1 : 0;
      if (key === 'current_prices') {
        const p = this.getGuanoCurrentPrices(item.id);
        const firstVal = p.charge.unit_price ?? p.production.unit_price ?? p.shipping.unit_price;
        return firstVal !== null ? Number(firstVal) : -1;
      }
      return undefined;
    },
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const r = await axios.get('/api/guano-types');
        this.items = r.data.guano_types || [];
        this.guanoTypeStore.list = this.items;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      this.form = item
        ? { name_fr: item.name_fr, name_en: item.name_en || '', name_es: item.name_es || '', name_in_invoice: item.name_in_invoice || '', scientific_name: item.scientific_name || '', image: item.image || '', description: item.description || '' }
        : { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', scientific_name: '', image: '', description: '' };
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const displayName = this.form.name_fr || this.form.name_en || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/guano-types/${this.editing.id}`, this.form)
          : await axios.post('/api/guano-types', this.form);
        const saved = res.data?.guano_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.items, payload);
          if (this.guanoTypeStore.list !== this.items && Array.isArray(this.guanoTypeStore.list)) {
            patchUnscopedList(this.guanoTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'GuanoType', ...payload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'guano_type_updated' : 'guano_type_created'), displayName, 'success', '#388E3C');
        this.dialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || this.$t('an_error_occurred'), 'error', '#388E3C');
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
        await axios.delete(`/api/guano-types/${targetId}`);
        const payload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.items, payload);
        if (this.guanoTypeStore.list !== this.items && Array.isArray(this.guanoTypeStore.list)) {
          patchUnscopedList(this.guanoTypeStore.list, payload);
        }
        mitt.emit('model-changed', { model: 'GuanoType', ...payload, _local: true });
        this.triggerSummarySnackbar(this.$t('guano_type_deleted'), targetName, 'success', '#388E3C');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || this.$t('an_error_occurred'), 'error', '#388E3C');
      }
      this.deleteTarget = null;
    },

    // -- Guano Unit Prices Configuration Methods --
    getModuleColor(mod) {
      return GUANO_PRICE_MODULE_META[mod]?.color || '#388E3C';
    },
    getModuleIcon(mod) {
      return GUANO_PRICE_MODULE_META[mod]?.icon || 'mdi-tag-outline';
    },
    getModuleLabel(mod) {
      const key = GUANO_PRICE_MODULE_META[mod]?.labelKey;
      return key ? this.$t(key) : String(mod || '');
    },
    getCategoriesForModule(mod) {
      if (mod === 'charge') return Array.isArray(this.chargeCategoryStore?.list) ? this.chargeCategoryStore.list : [];
      if (mod === 'production') return Array.isArray(this.productionCategoryStore?.list) ? this.productionCategoryStore.list : [];
      if (mod === 'shipping') return Array.isArray(this.shippingCategoryStore?.list) ? this.shippingCategoryStore.list : [];
      return [];
    },
    resolveCategoryName(mod, categoryId) {
      const list = this.getCategoriesForModule(mod);
      const found = list.find((c) => Number(c.id) === Number(categoryId));
      if (!found) return `#${categoryId}`;
      const lang = this.main.lang?.short || this.main.lang?.code || 'en';
      return found['name_' + lang] || found.name_fr || found.name_en || found.name_es || found.name || `#${categoryId}`;
    },
    formatRuleCategoriesLabel(rule) {
      if (!rule || !Array.isArray(rule.category_ids) || rule.category_ids.length === 0) {
        return this.$t('fish_price_all_categories');
      }
      return rule.category_ids.map((id) => this.resolveCategoryName(rule.module, id)).join(', ');
    },
    formatPriceRulePeriodLabel(rule) {
      if (!rule) return '';
      const start = rule.date_start ? this.main.formateDate(rule.date_start) : '-';
      const end = rule.date_end ? this.main.formateDate(rule.date_end) : this.$t('ongoing');
      return `${start} → ${end}`;
    },
    getGuanoCurrentPrices(guanoTypeId) {
      void this.guanoTypeStore.priceVersion;
      return this.guanoTypeStore.getCurrentPricesForGuano(guanoTypeId);
    },
    hasAnyCurrentGuanoPrice(guanoTypeId) {
      const p = this.getGuanoCurrentPrices(guanoTypeId);
      return (
        p.charge.unit_price !== null || p.charge.categoryRulesCount > 0 ||
        p.production.unit_price !== null || p.production.categoryRulesCount > 0 ||
        p.shipping.unit_price !== null || p.shipping.categoryRulesCount > 0
      );
    },
    buildGuanoPriceChipTooltip(mod, entry) {
      const parts = [this.getModuleLabel(mod)];
      if (entry.unit_price !== null) {
        parts.push(`${this.main.formatDisplayNumber(entry.unit_price)} ${this.currencyLabel}`);
        parts.push(entry.is_readonly ? this.$t('fish_price_mode_readonly') : this.$t('fish_price_mode_optional'));
      }
      if (entry.categoryRulesCount > 0) {
        parts.push(`${this.$t('fish_price_scope_categories')} (${this.$t('fish_price_category_rules_badge', { count: entry.categoryRulesCount })})`);
      }
      return parts.join(' • ');
    },
    getPriceRuleColumnValue(item, key) {
      if (key === 'module') return this.getModuleLabel(item.module);
      if (key === 'categories') return this.formatRuleCategoriesLabel(item);
      if (key === 'enforcement_mode') return item.is_readonly ? this.$t('fish_price_mode_readonly') : this.$t('fish_price_mode_optional');
      if (key === 'rule_status') return !item.date_end ? this.$t('ongoing') : this.$t('wap_dated_badge');
      if (key === 'date_start') return item.date_start ? this.main.formateDate(item.date_start) : '—';
      if (key === 'date_end') return item.date_end ? this.main.formateDate(item.date_end) : this.$t('ongoing');
      if (key === 'unit_price') return `${this.main.formatDisplayNumber(item.unit_price ?? 0)} ${this.currencyLabel}`;
      if (key === 'notes') return item.notes || '—';
      return item[key] ?? '';
    },
    getPriceRuleSortValue(item, key) {
      if (key === 'module') return this.getModuleLabel(item.module);
      if (key === 'categories') return this.formatRuleCategoriesLabel(item);
      if (key === 'enforcement_mode') return item.is_readonly ? 1 : 0;
      if (key === 'rule_status') return !item.date_end ? 1 : 0;
      if (key === 'date_start') {
        return item.date_start ? new Date(String(item.date_start).substring(0, 10) + 'T00:00:00').getTime() : null;
      }
      if (key === 'date_end') {
        return item.date_end ? new Date(String(item.date_end).substring(0, 10) + 'T00:00:00').getTime() : Number.MAX_SAFE_INTEGER;
      }
      if (key === 'unit_price') return item.unit_price !== null && item.unit_price !== undefined ? Number(item.unit_price) : -1;
      return undefined;
    },
    openPriceDialog(item) {
      this.selectedGuanoForPrice = item;
      this.priceModuleFilter = 'all';
      this.priceDialog = true;
      this.resetPriceForm();
      this.fetchPriceRules(item.id);
    },
    closePriceDialog() {
      this.priceDialog = false;
      this.selectedGuanoForPrice = null;
      this.priceRulesList = [];
      this.priceModuleFilter = 'all';
      this.resetPriceForm();
    },
    onPriceModuleChange() {
      this.priceForm.category_ids = [];
      this.priceFormError = '';
    },
    resetPriceForm() {
      this.editingPriceRule = null;
      this.priceFormError = '';
      this.priceForm = {
        module: 'charge',
        category_ids: [],
        unit_price: null,
        is_readonly: false,
        period_mode: 'ongoing',
        notes: '',
      };
      const today = new Date();
      this.priceSingleDateVC = today;
      this.priceDateRangeVC = { start: today, end: today };
    },
    async fetchPriceRules(guanoTypeId) {
      this.loadingPriceRules = true;
      try {
        const res = await axios.get(`/api/guano-types/${guanoTypeId}/prices`);
        const raw =
          res.data?.guano_type_prices ??
          res.data?.prices ??
          (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);
        const normalized = raw.map(normalizeGuanoPriceRule).filter(Boolean);
        this.priceRulesList = sortGuanoPriceRules(normalized);
        const otherGuanoRules = this.guanoTypeStore.prices.filter(
          (r) => Number(r.guano_type_id) !== Number(guanoTypeId)
        );
        this.guanoTypeStore.setPrices([...otherGuanoRules, ...normalized]);
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || '', 'error', '#388E3C');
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
        module: item.module || 'charge',
        category_ids: Array.isArray(item.category_ids)
          ? item.category_ids.map(Number).filter((n) => Number.isInteger(n) && n > 0)
          : [],
        unit_price: item.unit_price !== null && item.unit_price !== undefined ? item.unit_price : null,
        is_readonly: Boolean(item.is_readonly),
        period_mode: item.date_end ? 'date_range' : 'ongoing',
        notes: item.notes || '',
      };
    },
    async savePriceRule() {
      if (!this.selectedGuanoForPrice?.id) return;
      const rawPrice = this.priceForm.unit_price;
      const parsedPrice = (rawPrice === null || rawPrice === undefined || rawPrice === '') ? null : Number(rawPrice);
      if (parsedPrice === null || !Number.isFinite(parsedPrice) || parsedPrice < 0) {
        this.priceFormError = this.$t('fish_price_required_error');
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('fish_price_required_error'), 'error', this.activeModuleColor);
        return;
      }

      const startStr = this.priceStartDateDisplay;
      const isOngoing = this.priceForm.period_mode === 'ongoing';
      const endStr = isOngoing ? null : this.formatLocalDate(this.priceDateRangeVC?.end);
      if (!startStr || startStr === '-' || (!isOngoing && !endStr)) {
        this.priceFormError = this.$t('please_fill_all_required_fields');
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('please_fill_all_required_fields'), 'error', this.activeModuleColor);
        return;
      }

      const cleanedCategoryIds = Array.isArray(this.priceForm.category_ids)
        ? Array.from(new Set(this.priceForm.category_ids.map(Number).filter((n) => Number.isInteger(n) && n > 0))).sort((a, b) => a - b)
        : [];

      this.priceFormError = '';
      this.savingPriceRule = true;
      try {
        const payload = {
          guano_type_id: Number(this.selectedGuanoForPrice.id),
          module: this.priceForm.module,
          category_ids: cleanedCategoryIds.length ? cleanedCategoryIds : null,
          is_ongoing: isOngoing,
          date_start: startStr,
          date_end: endStr,
          unit_price: parsedPrice,
          is_readonly: Boolean(this.priceForm.is_readonly),
          notes: (this.priceForm.notes || '').trim() || null,
        };

        const wasEdit = Boolean(this.editingPriceRule);
        const res = wasEdit
          ? await axios.put(`/api/guano-type-prices/${this.editingPriceRule.id}`, payload)
          : await axios.post(`/api/guano-types/${this.selectedGuanoForPrice.id}/prices`, payload);

        const rawSaved = res.data?.guano_type_price || res.data?.data || res.data;
        const saved = normalizeGuanoPriceRule(rawSaved);
        const wsAction = wasEdit ? 'updated' : 'created';
        if (saved && saved.id) {
          patchUnscopedList(this.priceRulesList, {
            action: wsAction,
            record_id: saved.id,
            record_data: saved,
          });
          this.priceRulesList = sortGuanoPriceRules(this.priceRulesList);
          this.guanoTypeStore.patchPriceFromWs(wsAction, saved.id, saved);
          mitt.emit('model-changed', {
            model: 'GuanoTypePrice',
            action: wsAction,
            record_id: saved.id,
            record_data: saved,
            _local: true,
          });
        } else {
          await this.fetchPriceRules(this.selectedGuanoForPrice.id);
        }

        const effectiveRule = saved || payload;
        const detailParts = [
          this.selectedGuanoLabel,
          this.getModuleLabel(effectiveRule.module),
          this.formatRuleCategoriesLabel(effectiveRule),
          `${this.main.formatDisplayNumber(effectiveRule.unit_price)} ${this.currencyLabel}`,
          this.formatPriceRulePeriodLabel(effectiveRule),
        ];

        this.triggerSummarySnackbar(
          this.$t(wasEdit ? 'guano_price_updated' : 'guano_price_saved'),
          detailParts.join(' • '),
          'success',
          this.getModuleColor(effectiveRule.module)
        );
        this.resetPriceForm();
      } catch (e) {
        console.error(e);
        const msg = e.response?.data?.message || this.$t('an_error_occurred');
        this.priceFormError = msg;
        this.triggerSummarySnackbar(this.$t('error_occurred'), msg, 'error', this.activeModuleColor);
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
        await axios.delete(`/api/guano-type-prices/${targetId}`);
        patchUnscopedList(this.priceRulesList, { action: 'deleted', record_id: targetId, record_data: null });
        this.guanoTypeStore.patchPriceFromWs('deleted', targetId, null);
        mitt.emit('model-changed', {
          model: 'GuanoTypePrice',
          action: 'deleted',
          record_id: targetId,
          record_data: null,
          _local: true,
        });

        if (this.editingPriceRule && Number(this.editingPriceRule.id) === targetId) {
          this.resetPriceForm();
        }

        const detailParts = [
          this.selectedGuanoLabel,
          this.getModuleLabel(target.module),
          this.formatPriceRulePeriodLabel(target),
        ];

        this.triggerSummarySnackbar(
          this.$t('guano_price_deleted'),
          detailParts.join(' • '),
          'success',
          '#388E3C'
        );
        this.deletePriceDialog = false;
        this.deletePriceTarget = null;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || this.$t('an_error_occurred'), 'error', '#388E3C');
      }
      this.deletingPriceRule = false;
    },
  },
};
</script>

<style scoped>
.gm-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.gm-hero { background: linear-gradient(135deg, #2E7D32 0%, #388E3C 40%, #66BB6A 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.gm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.gm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.gm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.gm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

.gm-price-dialog-hero {
  background: linear-gradient(135deg, #2E7D32 0%, #388E3C 40%, #66BB6A 100%);
}
.gm-price-hero-icon {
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

.gm-snapshot-strip {
  border: 1px solid rgba(56, 142, 60, 0.24);
  background: rgba(56, 142, 60, 0.05);
}

.gm-price-form-card {
  border-color: rgba(56, 142, 60, 0.26) !important;
  background: rgba(56, 142, 60, 0.025);
}

.gm-accent-text {
  color: #2E7D32;
}

.gm-enforcement-hint--readonly {
  background: rgba(56, 142, 60, 0.09);
  border: 1px solid rgba(56, 142, 60, 0.26);
  color: #1B5E20;
}

.gm-enforcement-hint--optional {
  background: rgba(245, 158, 11, 0.09);
  border: 1px solid rgba(245, 158, 11, 0.28);
  color: #92400E;
}

.gm-delete-target-box {
  background: rgba(56, 142, 60, 0.08);
  border: 1px solid rgba(56, 142, 60, 0.2);
  color: #2E7D32;
}

.gm-current-prices-cell {
  cursor: pointer;
  padding: 2px 4px;
  border-radius: 8px;
  transition: background-color 0.15s ease;
}

.gm-current-prices-cell:hover {
  background: rgba(56, 142, 60, 0.09);
}

.gm-price-chip {
  cursor: pointer;
}

.gm-price-chip--empty {
  opacity: 0.78;
}

.gm-cat-count-tag {
  font-size: 10px;
  opacity: 0.88;
}

.gm-notes-cell {
  display: inline-block;
  max-width: 145px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
}

:deep(.v-theme--dark) .gm-accent-text,
.v-theme--dark .gm-accent-text {
  color: #81C784;
}

:deep(.v-theme--dark) .gm-snapshot-strip,
.v-theme--dark .gm-snapshot-strip {
  background: rgba(102, 187, 106, 0.09);
  border-color: rgba(102, 187, 106, 0.26);
}

:deep(.v-theme--dark) .gm-price-form-card,
.v-theme--dark .gm-price-form-card {
  background: rgba(102, 187, 106, 0.05);
  border-color: rgba(102, 187, 106, 0.26) !important;
}

:deep(.v-theme--dark) .gm-enforcement-hint--readonly,
.v-theme--dark .gm-enforcement-hint--readonly {
  background: rgba(102, 187, 106, 0.14);
  border-color: rgba(102, 187, 106, 0.32);
  color: #C8E6C9;
}

:deep(.v-theme--dark) .gm-enforcement-hint--optional,
.v-theme--dark .gm-enforcement-hint--optional {
  background: rgba(245, 158, 11, 0.14);
  border-color: rgba(245, 158, 11, 0.32);
  color: #FDE68A;
}

:deep(.v-theme--dark) .gm-delete-target-box,
.v-theme--dark .gm-delete-target-box {
  background: rgba(102, 187, 106, 0.14);
  border-color: rgba(102, 187, 106, 0.28);
  color: #C8E6C9;
}

:deep(.v-theme--dark) .gm-chip-shipping,
.v-theme--dark .gm-chip-shipping {
  color: #B39DDB !important;
}
</style>
