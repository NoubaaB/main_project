<template>
  <v-card class="fm-card" elevation="0">
    <!-- Hero Header -->
    <div class="fm-hero">
      <div class="fm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="fm-hero-icon">
            <v-icon size="28" color="white">mdi-fish</v-icon>
          </div>
          <div>
            <div class="fm-hero-title">{{ $t('fish_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_fish_families_types') }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Toolbar with SegmentedPillToggle (Activity Breakdown style) -->
    <div class="fm-toolbar-card mx-4 mt-3 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
      <div class="d-flex flex-wrap align-center ga-3">
        <SegmentedPillToggle
          v-model="activeTab"
          :items="[
            { value: 'families', label: $t('fish_families'), icon: 'mdi-family-tree', badge: families.length },
            { value: 'types', label: $t('fish_types'), icon: 'mdi-fish', badge: fishTypes.length },
            { value: 'process_types', label: $t('process_types'), icon: 'mdi-cog-outline', badge: processTypes.length }
          ]"
          color="#1565C0"
        />
      </div>
    </div>

    <v-card-text class="pa-4">
      <v-window v-model="activeTab">
        <!-- ============= FISH FAMILIES TAB ============= -->
        <v-window-item value="families">
          <ErpDataTable
            table-key="param_fish_families"
            :items="families"
            :headers="familyHeaders"
            :loading="loadingFamilies"
            color="#1565C0"
            :title="$t('fish_families')"
            :subtitle="$t('fish_management')"
            icon="mdi-family-tree"
            export-filename="fish_families"
            :actions-width="120"
            :get-column-value="getFamilyColumnValue"
            :get-sort-value="getFamilySortValue"
            :can-create="true"
            :create-label="$t('add_fish_family')"
            @create="openFamilyDialog(null)"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#1565C0"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
                @click="openFamilyDialog(null)"
              >
                {{ $t('add_fish_family') }}
              </v-btn>
            </template>

            <template #[`item.fish_types_count`]="{ item }">
              <v-chip color="#1565C0" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.fish_types_count || 0 }}</v-chip>
            </template>
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openFamilyDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteFamily(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= FISH TYPES TAB ============= -->
        <v-window-item value="types">
          <ErpDataTable
            table-key="param_fish_types"
            :items="fishTypes"
            :headers="typeHeaders"
            :loading="loadingTypes"
            color="#1565C0"
            :title="$t('fish_types')"
            :subtitle="$t('fish_management')"
            icon="mdi-fish"
            export-filename="fish_types"
            :actions-width="192"
            :get-column-value="getTypeColumnValue"
            :get-sort-value="getTypeSortValue"
            :can-create="true"
            :create-label="$t('add_fish_type')"
            @create="openTypeDialog(null)"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#1565C0"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
                @click="openTypeDialog(null)"
              >
                {{ $t('add_fish_type') }}
              </v-btn>
            </template>

            <template #[`item.type`]="{ item }">
              <v-chip v-if="item.type" size="small" variant="tonal" :color="item.type === 'fresh' ? '#00897B' : '#1565C0'">{{ $t(item.type) }}</v-chip>
              <span v-else class="text-grey">-</span>
            </template>
            <template #[`item.fish_family`]="{ item }">
              <v-chip v-if="item.fish_family" color="#00897B" size="small" variant="tonal">{{ item.fish_family['name_' + main.lang.short] || item.fish_family.name_en }}</v-chip>
              <span v-else class="text-grey">-</span>
            </template>
            <template #[`item.fish_process_type`]="{ item }">
              <v-chip v-if="item.fish_process_type" size="small" variant="tonal" :color="item.productivity_color || '#1565C0'">{{ item.fish_process_type.name }}</v-chip>
              <span v-else class="text-grey">-</span>
            </template>
            <template #[`item.productivity_color`]="{ item }">
              <div v-if="item.productivity_color" class="d-flex align-center justify-center">
                <div class="fm-color-dot" :style="{ background: item.productivity_color }"></div>
                <span class="text-caption ml-1 fnm-currency-num">{{ item.productivity_color }}</span>
              </div>
              <span v-else class="text-grey">-</span>
            </template>
            <template #[`item.image`]="{ item }">
              <v-avatar v-if="item.image" size="32" rounded="lg"><v-img :src="item.image" :alt="item.name_en" cover></v-img></v-avatar>
              <span v-else class="text-grey">-</span>
            </template>
            <template #[`item.current_prices`]="{ item }">
              <div
                class="fm-current-prices-cell d-flex align-center justify-center flex-wrap ga-1"
                role="button"
                tabindex="0"
                @click="openPriceDialog(item)"
                @keydown.enter.prevent="openPriceDialog(item)"
              >
                <template v-if="hasAnyCurrentFishPrice(item.id)">
                  <v-tooltip
                    v-if="getFishCurrentPrices(item.id).charge.unit_price !== null || getFishCurrentPrices(item.id).charge.categoryRulesCount > 0"
                    :text="buildFishPriceChipTooltip('charge', getFishCurrentPrices(item.id).charge)"
                    location="top"
                  >
                    <template #activator="{ props }">
                      <v-chip
                        v-bind="props"
                        size="x-small"
                        color="#42A5F5"
                        variant="tonal"
                        class="fnm-currency-num font-weight-bold fm-price-chip"
                      >
                        <v-icon start size="12">mdi-cart-arrow-down</v-icon>
                        <span v-if="getFishCurrentPrices(item.id).charge.unit_price !== null">
                          {{ main.formatDisplayNumber(getFishCurrentPrices(item.id).charge.unit_price) }}
                        </span>
                        <v-icon
                          v-if="getFishCurrentPrices(item.id).charge.is_readonly"
                          size="11"
                          class="ms-1"
                        >mdi-lock-outline</v-icon>
                        <span
                          v-if="getFishCurrentPrices(item.id).charge.categoryRulesCount > 0"
                          class="fm-cat-count-tag"
                          :class="{ 'ms-1': getFishCurrentPrices(item.id).charge.unit_price !== null }"
                        >{{ $t('fish_price_category_rules_badge', { count: getFishCurrentPrices(item.id).charge.categoryRulesCount }) }}</span>
                      </v-chip>
                    </template>
                  </v-tooltip>

                  <v-tooltip
                    v-if="getFishCurrentPrices(item.id).production.unit_price !== null || getFishCurrentPrices(item.id).production.categoryRulesCount > 0"
                    :text="buildFishPriceChipTooltip('production', getFishCurrentPrices(item.id).production)"
                    location="top"
                  >
                    <template #activator="{ props }">
                      <v-chip
                        v-bind="props"
                        size="x-small"
                        color="#00897B"
                        variant="tonal"
                        class="fnm-currency-num font-weight-bold fm-price-chip"
                      >
                        <v-icon start size="12">mdi-factory</v-icon>
                        <span v-if="getFishCurrentPrices(item.id).production.unit_price !== null">
                          {{ main.formatDisplayNumber(getFishCurrentPrices(item.id).production.unit_price) }}
                        </span>
                        <v-icon
                          v-if="getFishCurrentPrices(item.id).production.is_readonly"
                          size="11"
                          class="ms-1"
                        >mdi-lock-outline</v-icon>
                        <span
                          v-if="getFishCurrentPrices(item.id).production.categoryRulesCount > 0"
                          class="fm-cat-count-tag"
                          :class="{ 'ms-1': getFishCurrentPrices(item.id).production.unit_price !== null }"
                        >{{ $t('fish_price_category_rules_badge', { count: getFishCurrentPrices(item.id).production.categoryRulesCount }) }}</span>
                      </v-chip>
                    </template>
                  </v-tooltip>

                  <v-tooltip
                    v-if="getFishCurrentPrices(item.id).shipping.unit_price !== null || getFishCurrentPrices(item.id).shipping.categoryRulesCount > 0"
                    :text="buildFishPriceChipTooltip('shipping', getFishCurrentPrices(item.id).shipping)"
                    location="top"
                  >
                    <template #activator="{ props }">
                      <v-chip
                        v-bind="props"
                        size="x-small"
                        color="#4643a0"
                        variant="tonal"
                        class="fnm-currency-num font-weight-bold fm-price-chip fm-chip-shipping"
                      >
                        <v-icon start size="12">mdi-truck-delivery-outline</v-icon>
                        <span v-if="getFishCurrentPrices(item.id).shipping.unit_price !== null">
                          {{ main.formatDisplayNumber(getFishCurrentPrices(item.id).shipping.unit_price) }}
                        </span>
                        <v-icon
                          v-if="getFishCurrentPrices(item.id).shipping.is_readonly"
                          size="11"
                          class="ms-1"
                        >mdi-lock-outline</v-icon>
                        <span
                          v-if="getFishCurrentPrices(item.id).shipping.categoryRulesCount > 0"
                          class="fm-cat-count-tag"
                          :class="{ 'ms-1': getFishCurrentPrices(item.id).shipping.unit_price !== null }"
                        >{{ $t('fish_price_category_rules_badge', { count: getFishCurrentPrices(item.id).shipping.categoryRulesCount }) }}</span>
                      </v-chip>
                    </template>
                  </v-tooltip>
                </template>

                <v-tooltip v-else :text="$t('fish_price_manage_action')" location="top">
                  <template #activator="{ props }">
                    <v-chip
                      v-bind="props"
                      size="x-small"
                      color="#1565C0"
                      variant="tonal"
                      class="fm-price-chip fm-price-chip--empty"
                    >
                      <v-icon start size="12">mdi-tag-plus-outline</v-icon>
                      {{ $t('fish_price_not_configured') }}
                    </v-chip>
                  </template>
                </v-tooltip>
              </div>
            </template>
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('fish_price_manage_action')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openPriceDialog(item)">
                      <v-icon size="15">mdi-tag-multiple-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('wap_config')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="openWapDialog(item)">
                      <v-icon size="15">mdi-calculator</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openTypeDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteType(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= PROCESS TYPES TAB ============= -->
        <v-window-item value="process_types">
          <ErpDataTable
            table-key="param_fish_process_types"
            :items="processTypesList"
            :headers="processHeaders"
            :loading="loadingProcessTypes"
            color="#1565C0"
            :title="$t('process_types')"
            :subtitle="$t('fish_management')"
            icon="mdi-cog-outline"
            export-filename="fish_process_types"
            :actions-width="120"
            :get-column-value="getProcessColumnValue"
            :get-sort-value="getProcessSortValue"
            :can-create="true"
            :create-label="$t('add_process_type')"
            @create="openProcessDialog(null)"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#1565C0"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
                @click="openProcessDialog(null)"
              >
                {{ $t('add_process_type') }}
              </v-btn>
            </template>

            <template #[`item.fish_types_count`]="{ item }">
              <v-chip color="#1565C0" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.fish_types_count || 0 }}</v-chip>
            </template>
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openProcessDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteProcess(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>
      </v-window>
    </v-card-text>

    <!-- ============= FAMILY DIALOG ============= -->
    <v-dialog v-model="familyDialog" max-width="520" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
              <v-icon size="22">mdi-family-tree</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingFamily ? $t('edit_fish_family') : $t('add_fish_family') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('fish_families') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="familyDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-row dense>
            <v-col cols="12"><v-text-field v-model="familyForm.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12"><v-text-field v-model="familyForm.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12"><v-text-field v-model="familyForm.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field></v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="familyDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#1565C0" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="saveFamily" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= FISH TYPE DIALOG ============= -->
    <v-dialog v-model="typeDialog" max-width="720" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
              <v-icon size="22">mdi-fish</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingType ? $t('edit_fish_type') : $t('add_fish_type') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('fish_types') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="typeDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-row dense>
            <v-col cols="12" sm="4">
              <v-text-field v-model="typeForm.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field v-model="typeForm.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field v-model="typeForm.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.name_in_invoice" :label="$t('name_in_invoice')" prepend-inner-icon="mdi-receipt-text-outline" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.scientific_name" :label="$t('scientific_name')" prepend-inner-icon="mdi-dna" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="typeForm.fish_family_id"
                :items="families"
                :item-title="familyTitle"
                item-value="id"
                :label="$t('select_family')"
                prepend-inner-icon="mdi-family-tree"
                variant="outlined"
                density="compact"
                rounded="lg"
                clearable
                chips
                color="#1565C0"
                hide-details="auto"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" color="#1565C0" variant="tonal">{{ item.title }}</v-chip>
                </template>
              </v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="typeForm.type"
                :items="fishTypeOptions"
                item-title="label"
                item-value="value"
                :label="$t('fish_category_type')"
                prepend-inner-icon="mdi-shape-outline"
                variant="outlined"
                density="compact"
                rounded="lg"
                clearable
                chips
                color="#1565C0"
                hide-details="auto"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" :color="item.raw.value === 'fresh' ? '#00897B' : '#1565C0'" variant="tonal">{{ item.title }}</v-chip>
                </template>
              </v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.process" :label="$t('fish_process')" prepend-inner-icon="mdi-cogs" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.image" :label="$t('image_url')" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto" prepend-inner-icon="mdi-image-outline"></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea v-model="typeForm.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto" rows="2"></v-textarea>
            </v-col>
          </v-row>

          <v-divider class="my-4"></v-divider>

          <!-- Productivity Section -->
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#1565C0" class="mr-2" size="20">mdi-chart-line</v-icon>
            {{ $t('productivity_type') }}
          </div>

          <v-row dense>
            <v-col cols="12" sm="8">
              <v-autocomplete
                v-model="typeForm.fish_process_type_id"
                :items="processTypes"
                item-title="name"
                item-value="id"
                :label="$t('select_productivity_type')"
                :placeholder="$t('type_and_enter_to_create')"
                prepend-inner-icon="mdi-chart-line"
                variant="outlined"
                density="compact"
                rounded="lg"
                clearable
                chips
                color="#1565C0"
                hide-details="auto"
                :search="processTypeSearch"
                @update:search="processTypeSearch = $event"
                @keydown.enter.prevent="onProcessTypeEnter"
                :loading="creatingProcessType"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" :color="typeForm.productivity_color || '#1565C0'" variant="tonal">{{ item.title }}</v-chip>
                </template>
                <template #no-data>
                  <v-list-item>
                    <v-list-item-title class="text-caption text-grey">
                      <v-icon size="16" class="mr-1">mdi-keyboard-return</v-icon>
                      {{ $t('type_and_enter_to_create') }}
                    </v-list-item-title>
                  </v-list-item>
                </template>
              </v-autocomplete>

              <!-- Created success message -->
              <v-slide-y-transition>
                <v-alert
                  v-if="processTypeCreatedMsg"
                  type="success"
                  variant="tonal"
                  density="compact"
                  class="mt-2 rounded-lg"
                  closable
                  @click:close="processTypeCreatedMsg = ''"
                >
                  {{ processTypeCreatedMsg }}
                </v-alert>
              </v-slide-y-transition>
            </v-col>
            <v-col cols="12" sm="4">
              <div class="text-caption text-grey mb-1">{{ $t('productivity_color') }}</div>
              <v-menu :close-on-content-click="false" location="bottom">
                <template v-slot:activator="{ props }">
                  <v-btn
                    v-bind="props"
                    variant="outlined"
                    rounded="lg"
                    block
                    class="fm-color-btn"
                    :style="{ borderColor: typeForm.productivity_color || '#ccc' }"
                  >
                    <div class="fm-color-dot mr-2" :style="{ background: typeForm.productivity_color || '#ccc' }"></div>
                    {{ typeForm.productivity_color || $t('select') }}
                  </v-btn>
                </template>
                <v-color-picker
                  v-model="typeForm.productivity_color"
                  :modes="['hexa']"
                  show-swatches
                  swatches-max-height="120"
                  elevation="4"
                  rounded="lg"
                ></v-color-picker>
              </v-menu>
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="typeDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#1565C0" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="saveType" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= PROCESS TYPE DIALOG ============= -->
    <v-dialog v-model="processDialog" max-width="520" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
              <v-icon size="22">mdi-cog-outline</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingProcess ? $t('edit_process_type') : $t('add_process_type') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('fish_process_types') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="processDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-text-field v-model="processForm.name" :label="$t('name')" prepend-inner-icon="mdi-format-title" variant="outlined" density="compact" rounded="lg" color="#1565C0" class="mb-3" hide-details="auto"></v-text-field>
          <v-textarea v-model="processForm.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto" rows="3"></v-textarea>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="processDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#1565C0" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="saveProcess" :loading="saving">{{ $t('save') }}</v-btn>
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

    <!-- ============= WAP CONFIGURATION DIALOG ============= -->
    <v-dialog v-model="wapDialog" max-width="940" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header" style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(255,255,255,0.2); color: #fff;">
                <v-icon size="24">mdi-calculator</v-icon>
              </div>
              <div>
                <div class="param-dialog-title text-h6 font-weight-bold">{{ $t('wap_config') }} - {{ selectedFishTypeForWap ? (selectedFishTypeForWap['name_' + main.lang.short] || selectedFishTypeForWap.name_en) : '' }}</div>
                <div class="param-dialog-subtitle text-caption" style="opacity:.85">{{ $t('parameters') }} • {{ $t('weighted_average_price') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="closeWapDialog" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <!-- WAP Rule Form -->
          <v-card variant="outlined" class="rounded-xl pa-4 mb-4" style="border-color: rgba(162, 30, 229, 0.25); background: rgba(162, 30, 229, 0.03)">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="text-subtitle-2 font-weight-bold d-flex align-center" style="color: #a21ee5">
                <v-icon size="18" color="#a21ee5" class="mr-1">{{ editingWapRule ? 'mdi-pencil-outline' : 'mdi-plus-circle-outline' }}</v-icon>
                {{ editingWapRule ? $t('edit_wap_rule') : $t('add_wap_rule') }}
              </div>
              <v-chip
                size="x-small"
                color="#a21ee5"
                :variant="wapForm.warehouse_selection === '__GLOBAL__' ? 'flat' : 'tonal'"
                :class="['font-weight-bold', { 'text-white': wapForm.warehouse_selection === '__GLOBAL__' }]"
              >
                <v-icon start size="12">{{ wapForm.warehouse_selection === '__GLOBAL__' ? 'mdi-earth' : 'mdi-warehouse' }}</v-icon>
                {{ wapForm.warehouse_selection === '__GLOBAL__' ? $t('global_default_rule') : $t('chamber_override_rule') }}
              </v-chip>
            </div>
            <v-row dense>
              <v-col cols="12" sm="7">
                <v-autocomplete
                  v-model="wapForm.warehouse_selection"
                  :items="wapWarehouseOptions"
                  item-title="label"
                  item-value="value"
                  :label="$t('wap_scope') + ' *'"
                  prepend-inner-icon="mdi-warehouse"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#a21ee5"
                  class="mb-2"
                  hide-details="auto"
                >
                  <template #item="{ item, props }">
                    <v-list-item v-bind="props" :title="item.raw.label">
                      <template #prepend>
                        <v-icon size="17" :color="item.raw.isGlobal ? '#a21ee5' : (item.raw.stock_type === 'third_party' ? '#00838F' : '#a21ee5')">
                          {{ item.raw.isGlobal ? 'mdi-earth' : 'mdi-warehouse' }}
                        </v-icon>
                      </template>
                      <template #append>
                        <v-chip
                          size="x-small"
                          :color="item.raw.isGlobal ? '#a21ee5' : (item.raw.stock_type === 'third_party' ? '#00838F' : '#a21ee5')"
                          :variant="item.raw.isGlobal ? 'flat' : 'tonal'"
                          :class="{ 'text-white': item.raw.isGlobal }"
                        >
                          {{ item.raw.isGlobal ? $t('global_default_rule') : (item.raw.stock_type === 'third_party' ? $t('client_partner_stock') : $t('company_stock')) }}
                        </v-chip>
                      </template>
                    </v-list-item>
                  </template>
                </v-autocomplete>
              </v-col>
              <v-col cols="12" sm="5">
                <v-text-field
                  v-model.number="wapForm.wap"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="$t('wap') + ' (MAD/Kg) *'"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#a21ee5"
                  class="mb-2"
                  hide-details="auto"
                  prepend-inner-icon="mdi-cash"
                ></v-text-field>
              </v-col>
              <v-col cols="12" class="mt-1">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold" style="color: #a21ee5;">
                    <v-icon size="15" color="#a21ee5" class="mr-1">mdi-calendar-clock-outline</v-icon>
                    {{ $t('wap_duration_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="wapForm.period_mode"
                    size="small"
                    :items="[
                      { value: 'ongoing', label: $t('wap_ongoing_label'), icon: 'mdi-infinity' },
                      { value: 'date_range', label: $t('wap_dated_range_label'), icon: 'mdi-calendar-range' }
                    ]"
                    color="#a21ee5"
                  />
                </div>
                <v-alert
                  density="compact"
                  variant="tonal"
                  :color="wapForm.period_mode === 'ongoing' ? 'success' : '#a21ee5'"
                  class="rounded-lg text-caption mb-3"
                  :icon="wapForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-range'"
                >
                  {{ wapForm.period_mode === 'ongoing' ? $t('wap_ongoing_hint') : $t('wap_dated_hint') }}
                </v-alert>
                <!-- Extended Calendar -->
                <DatePicker
                  v-if="wapForm.period_mode === 'date_range'"
                  v-model.range="wapDateRangeVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  color="purple"
                  class="rounded-lg mb-2"
                />
                <DatePicker
                  v-else
                  v-model="wapSingleDateVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  color="purple"
                  class="rounded-lg mb-2"
                />
                <div class="d-flex align-center flex-wrap ga-3 text-caption mt-2">
                  <v-chip size="small" color="#a21ee5" variant="tonal" class="font-weight-bold">
                    <v-icon start size="14">mdi-calendar-start</v-icon>
                    {{ $t('date_start') }}: {{ wapStartDateDisplay }}
                  </v-chip>
                  <v-icon size="14" color="grey">mdi-arrow-right</v-icon>
                  <v-chip
                    size="small"
                    :color="wapForm.period_mode === 'ongoing' ? 'success' : '#a21ee5'"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    <v-icon start size="14">{{ wapForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-end' }}</v-icon>
                    {{ $t('date_end') }}: {{ wapEndDateDisplay }}
                  </v-chip>
                </div>
              </v-col>
              <v-col cols="12" class="d-flex align-center justify-end mt-3 ga-2">
                <v-btn v-if="editingWapRule" variant="tonal" rounded="lg" size="small" @click="resetWapForm" class="text-capitalize">{{ $t('cancel') }}</v-btn>
                <v-btn color="#a21ee5" variant="flat" rounded="lg" size="small" :loading="savingWapRule" @click="saveWapRule" prepend-icon="mdi-check" class="text-white text-capitalize font-weight-bold">
                  {{ editingWapRule ? $t('update') : $t('save') }}
                </v-btn>
              </v-col>
            </v-row>
          </v-card>

          <!-- Existing Rules Table -->
          <div class="text-subtitle-2 font-weight-bold mb-2">{{ $t('wap_by_date_range') }}</div>
          <ErpDataTable
            table-key="param_fish_wap"
            :items="wapsList"
            :headers="wapHeaders"
            :loading="loadingWaps"
            color="#a21ee5"
            :title="$t('wap_by_date_range')"
            :subtitle="selectedFishTypeForWap ? (selectedFishTypeForWap['name_' + main.lang.short] || selectedFishTypeForWap.name_en) : ''"
            icon="mdi-calculator"
            export-filename="fish_wap_rules"
            :fullscreen-in-dialog="true"
            max-height="360px"
            :actions-width="100"
            :get-column-value="getWapColumnValue"
            :get-sort-value="getWapSortValue"
            :can-create="false"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#a21ee5"
                variant="tonal"
                rounded="pill"
                size="small"
                prepend-icon="mdi-chart-timeline-variant"
                @click="wapChartModalDialog = true"
                class="erp-dt-btn text-capitalize font-weight-bold"
              >
                {{ $t('wap_chart_statistics') }}
              </v-btn>
            </template>

            <template #[`item.warehouse`]="{ item }">
              <v-chip
                v-if="!item.warehouse_id"
                size="small"
                color="#a21ee5"
                variant="flat"
                class="text-white font-weight-bold"
              >
                <v-icon start size="13">mdi-earth</v-icon>
                {{ $t('all_company_chambers_global') }}
              </v-chip>
              <v-chip
                v-else
                size="small"
                color="#a21ee5"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="13">mdi-warehouse</v-icon>
                {{ item.warehouse ? item.warehouse.name : ('#' + item.warehouse_id) }}
              </v-chip>
            </template>
            <template #[`item.rule_status`]="{ item }">
              <v-chip
                size="x-small"
                :color="!item.date_end ? 'success' : '#a21ee5'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ !item.date_end ? 'mdi-infinity' : 'mdi-calendar-range' }}</v-icon>
                {{ !item.date_end ? $t('ongoing') : $t('wap_dated_badge') }}
              </v-chip>
            </template>
            <template #[`item.date_start`]="{ item }">
              <span>{{ main.formateDate(item.date_start) }}</span>
            </template>
            <template #[`item.date_end`]="{ item }">
              <v-chip size="x-small" :color="item.date_end ? '#a21ee5' : 'success'" variant="tonal" class="font-weight-bold">
                <v-icon v-if="!item.date_end" start size="12">mdi-infinity</v-icon>
                {{ item.date_end ? main.formateDate(item.date_end) : $t('ongoing') }}
              </v-chip>
            </template>
            <template #[`item.wap`]="{ item }">
              <b class="fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(item.wap) }} MAD/Kg</b>
            </template>
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="editWapRule(item)">
                      <v-icon size="14">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteWapRule(item)">
                      <v-icon size="14">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="closeWapDialog" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= WAP CHART & STATISTICS DIALOG ============= -->
    <v-dialog v-model="wapChartModalDialog" max-width="920" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header" style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(255,255,255,0.2); color: #fff;">
                <v-icon size="24">mdi-chart-timeline-variant</v-icon>
              </div>
              <div>
                <div class="param-dialog-title text-h6 font-weight-bold">{{ $t('wap_chart_statistics') }} - {{ selectedFishTypeForWap ? (selectedFishTypeForWap['name_' + main.lang.short] || selectedFishTypeForWap.name_en) : '' }}</div>
                <div class="param-dialog-subtitle text-caption" style="opacity:.85">{{ $t('parameters') }} • {{ $t('visual_analytics') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="wapChartModalDialog = false" />
          </div>
        </div>
        <v-card-text class="param-dialog-body">
          <!-- Loading Skeleton (Zero CLS: mirrors 4 KPI cards + 350px evolution chart) -->
          <template v-if="loadingWaps">
            <v-row dense class="mb-4">
              <v-col v-for="k in 4" :key="'wap-kpi-sk-' + k" cols="12" sm="3">
                <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                  <div class="skel-bone d-block mx-auto mb-2" style="width: 56%; height: 12px;"></div>
                  <div class="skel-bone d-block mx-auto" style="width: 78%; height: 24px;"></div>
                </v-card>
              </v-col>
            </v-row>
            <v-card variant="outlined" class="pa-4 rounded-xl" style="border-color: rgba(162, 30, 229, 0.25)">
              <div class="d-flex align-center ga-2 mb-3">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 18px; height: 18px;"></div>
                <div class="skel-bone" style="width: 148px; height: 16px;"></div>
              </div>
              <div class="skel-bone rounded-xl d-block w-100" style="height: 350px;"></div>
            </v-card>
          </template>

          <template v-else>
            <!-- Summary Statistics Cards -->
            <v-row dense class="mb-4">
              <v-col cols="12" sm="3">
                <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                  <div class="text-caption text-medium-emphasis">{{ $t('min_wap') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(wapStats.min) }} MAD/Kg</div>
                </v-card>
              </v-col>
              <v-col cols="12" sm="3">
                <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                  <div class="text-caption text-medium-emphasis">{{ $t('avg_wap') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(wapStats.avg) }} MAD/Kg</div>
                </v-card>
              </v-col>
              <v-col cols="12" sm="3">
                <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                  <div class="text-caption text-medium-emphasis">{{ $t('max_wap') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(wapStats.max) }} MAD/Kg</div>
                </v-card>
              </v-col>
              <v-col cols="12" sm="3">
                <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                  <div class="text-caption text-medium-emphasis">{{ $t('active_rules') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ wapsList.length }}</div>
                </v-card>
              </v-col>
            </v-row>

            <!-- ApexChart for WAP Evolution -->
            <v-card variant="outlined" class="pa-4 rounded-xl" style="border-color: rgba(162, 30, 229, 0.25)">
              <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center" style="color: #a21ee5">
                <v-icon size="18" class="mr-1">mdi-chart-line</v-icon>
                {{ $t('wap_evolution') }}
              </div>
              <apexchart
                v-if="wapChartSeries.length && wapChartSeries[0].data.length"
                type="line"
                :height="350"
                :options="wapChartOptions"
                :series="wapChartSeries"
              ></apexchart>
              <div v-else class="text-center text-caption text-grey pa-8">
                <v-icon size="40" color="grey" class="mb-2">mdi-chart-line</v-icon>
                <div>{{ $t('no_data_available') }}</div>
              </div>
            </v-card>
          </template>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn color="#a21ee5" variant="flat" rounded="lg" class="text-white text-capitalize font-weight-bold" @click="wapChartModalDialog = false">{{ $t('close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= FISH UNIT PRICES MODAL ============= -->
    <v-dialog v-model="priceDialog" max-width="1040" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="fm-price-dialog-hero">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="fm-price-hero-icon">
                <v-icon size="24" color="white">mdi-tag-multiple-outline</v-icon>
              </div>
              <div>
                <div class="text-h6 font-weight-bold" style="line-height: 1.2;">
                  {{ $t('fish_price_modal_title') }} — {{ selectedFishLabel }}
                </div>
                <div class="text-caption" style="opacity: 0.85;">
                  {{ $t('fish_price_modal_subtitle') }}
                </div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="closePriceDialog" />
          </div>
        </div>

        <v-card-text class="pa-5 param-dialog-body" style="max-height: 78vh;">
          <!-- Live Effective Prices Snapshot Strip -->
          <div v-if="selectedFishForPrice" class="fm-snapshot-strip rounded-xl pa-3 mb-4 d-flex flex-wrap align-center justify-space-between ga-3">
            <div class="d-flex align-center ga-2 text-caption font-weight-bold text-medium-emphasis">
              <v-icon size="16" color="#1565C0">mdi-check-decagram-outline</v-icon>
              <span>{{ $t('fish_price_current_prices') }}</span>
            </div>
            <div class="d-flex flex-wrap align-center ga-2">
              <v-chip size="small" color="#42A5F5" variant="tonal" class="fnm-currency-num font-weight-bold">
                <v-icon start size="14">mdi-cart-arrow-down</v-icon>
                {{ $t('fish_price_module_charge') }}:
                <span class="ms-1">
                  {{ selectedCurrentFishPrices.charge.unit_price !== null ? main.formatDisplayNumber(selectedCurrentFishPrices.charge.unit_price) + ' ' + currencyLabel : $t('fish_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentFishPrices.charge.is_readonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
                <span v-if="selectedCurrentFishPrices.charge.categoryRulesCount > 0" class="fm-cat-count-tag ms-1">
                  {{ $t('fish_price_category_rules_badge', { count: selectedCurrentFishPrices.charge.categoryRulesCount }) }}
                </span>
              </v-chip>

              <v-chip size="small" color="#00897B" variant="tonal" class="fnm-currency-num font-weight-bold">
                <v-icon start size="14">mdi-factory</v-icon>
                {{ $t('fish_price_module_production') }}:
                <span class="ms-1">
                  {{ selectedCurrentFishPrices.production.unit_price !== null ? main.formatDisplayNumber(selectedCurrentFishPrices.production.unit_price) + ' ' + currencyLabel : $t('fish_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentFishPrices.production.is_readonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
                <span v-if="selectedCurrentFishPrices.production.categoryRulesCount > 0" class="fm-cat-count-tag ms-1">
                  {{ $t('fish_price_category_rules_badge', { count: selectedCurrentFishPrices.production.categoryRulesCount }) }}
                </span>
              </v-chip>

              <v-chip size="small" color="#4643a0" variant="tonal" class="fnm-currency-num font-weight-bold fm-chip-shipping">
                <v-icon start size="14">mdi-truck-delivery-outline</v-icon>
                {{ $t('fish_price_module_shipping') }}:
                <span class="ms-1">
                  {{ selectedCurrentFishPrices.shipping.unit_price !== null ? main.formatDisplayNumber(selectedCurrentFishPrices.shipping.unit_price) + ' ' + currencyLabel : $t('fish_price_not_configured') }}
                </span>
                <v-icon v-if="selectedCurrentFishPrices.shipping.is_readonly" size="13" class="ms-1">mdi-lock-outline</v-icon>
                <span v-if="selectedCurrentFishPrices.shipping.categoryRulesCount > 0" class="fm-cat-count-tag ms-1">
                  {{ $t('fish_price_category_rules_badge', { count: selectedCurrentFishPrices.shipping.categoryRulesCount }) }}
                </span>
              </v-chip>
            </div>
          </div>

          <!-- Rule Form Card (AddCharge-style inputs) -->
          <v-card variant="outlined" class="rounded-xl pa-4 mb-4 fm-price-form-card">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="text-subtitle-2 font-weight-bold d-flex align-center fm-accent-text">
                <v-icon size="18" :color="activeModuleColor" class="mr-1">
                  {{ editingPriceRule ? 'mdi-pencil-outline' : 'mdi-plus-circle-outline' }}
                </v-icon>
                {{ editingPriceRule ? ($t('edit') + ' • ' + $t('fish_price_modal_title')) : $t('fish_price_modal_title') }}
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
                  :color="priceForm.is_readonly ? '#1565C0' : '#F59E0B'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-pencil-outline' }}</v-icon>
                  {{ priceForm.is_readonly ? $t('fish_price_mode_readonly') : $t('fish_price_mode_optional') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="priceForm.period_mode === 'ongoing' ? 'success' : '#1565C0'"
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
                  <div class="text-caption font-weight-bold fm-accent-text d-flex align-center">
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
                  <div class="text-caption font-weight-bold fm-accent-text d-flex align-center">
                    <v-icon size="15" :color="priceForm.is_readonly ? '#1565C0' : '#F59E0B'" class="mr-1">
                      {{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-shield-edit-outline' }}
                    </v-icon>
                    {{ $t('fish_price_enforcement_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="priceForm.is_readonly"
                    size="small"
                    :color="priceForm.is_readonly ? '#1565C0' : '#F59E0B'"
                    :items="[
                      { value: false, label: $t('fish_price_mode_optional'), icon: 'mdi-pencil-outline' },
                      { value: true, label: $t('fish_price_mode_readonly'), icon: 'mdi-lock-outline' }
                    ]"
                  />
                </div>
                <div
                  class="fm-enforcement-hint rounded-lg px-3 py-2 d-flex align-center ga-2 text-caption"
                  :class="priceForm.is_readonly ? 'fm-enforcement-hint--readonly' : 'fm-enforcement-hint--optional'"
                >
                  <v-icon size="16" :color="priceForm.is_readonly ? '#1565C0' : '#F59E0B'">
                    {{ priceForm.is_readonly ? 'mdi-lock-outline' : 'mdi-information-outline' }}
                  </v-icon>
                  <span>{{ priceForm.is_readonly ? $t('fish_price_mode_readonly_hint') : $t('fish_price_mode_optional_hint') }}</span>
                </div>
              </v-col>

              <!-- 5. Duration Mode & VCalendar -->
              <v-col cols="12" class="mt-1">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold fm-accent-text d-flex align-center">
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
                  <v-chip size="small" :color="activeModuleColor" variant="tonal" class="font-weight-bold fnm-currency-num">
                    <v-icon start size="14">mdi-calendar-start</v-icon>
                    {{ $t('date_start') }}: {{ priceStartDateDisplay }}
                  </v-chip>
                  <v-icon size="14" :color="activeModuleColor">mdi-arrow-right</v-icon>
                  <v-chip
                    size="small"
                    :color="priceForm.period_mode === 'ongoing' ? 'success' : activeModuleColor"
                    variant="tonal"
                    class="font-weight-bold fnm-currency-num"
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
              <v-icon size="18" color="#1565C0">mdi-history</v-icon>
              <span>{{ $t('price_history') }}</span>
            </div>
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="text-caption text-medium-emphasis">{{ $t('fish_price_filter_module') }}:</span>
              <SegmentedPillToggle
                v-model="priceModuleFilter"
                size="x-small"
                color="#1565C0"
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
            table-key="param_fish_type_prices"
            :items="filteredPriceRulesList"
            :headers="priceHeaders"
            :loading="loadingPriceRules"
            color="#1565C0"
            :title="$t('price_history')"
            :subtitle="selectedFishLabel"
            icon="mdi-tag-multiple-outline"
            export-filename="fish_type_prices"
            :fullscreen-in-dialog="true"
            max-height="360px"
            :actions-width="100"
            :get-column-value="getPriceRuleColumnValue"
            :get-sort-value="getPriceRuleSortValue"
            :can-create="false"
            empty-icon="mdi-tag-off-outline"
            :empty-title="$t('fish_price_no_rules')"
          >
            <template #[`item.module`]="{ item }">
              <v-chip
                size="x-small"
                :color="getModuleColor(item.module)"
                variant="tonal"
                class="font-weight-bold"
                :class="{ 'fm-chip-shipping': item.module === 'shipping' }"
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
                  :class="{ 'fm-chip-shipping': item.module === 'shipping' }"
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
                color="#1565C0"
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
                :color="item.is_readonly ? '#1565C0' : '#F59E0B'"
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
                :color="!item.date_end ? 'success' : '#1565C0'"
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
                :color="item.date_end ? '#1565C0' : 'success'"
                variant="tonal"
                class="font-weight-bold fnm-currency-num"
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
                class="fnm-currency-num font-weight-bold"
                :class="{ 'fm-chip-shipping': item.module === 'shipping' }"
              >
                {{ main.formatDisplayNumber(item.unit_price) }} {{ currencyLabel }}
              </v-chip>
            </template>

            <template #[`item.notes`]="{ item }">
              <v-tooltip v-if="item.notes" :text="item.notes" location="top" max-width="320">
                <template #activator="{ props }">
                  <span v-bind="props" class="fm-notes-cell text-caption text-medium-emphasis">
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
                      color="#1565C0"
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
          <v-btn @click="closePriceDialog" variant="tonal" color="#1565C0" rounded="lg" class="text-capitalize font-weight-bold">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= DELETE FISH UNIT PRICE RULE DIALOG ============= -->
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
          {{ $t('fish_price_confirm_delete') }}
          <div v-if="deletePriceTarget" class="mt-2 pa-3 rounded-lg fm-delete-target-box">
            <div class="font-weight-bold mb-1">
              {{ selectedFishLabel }} • {{ getModuleLabel(deletePriceTarget.module) }} • {{ formatPriceRulePeriodLabel(deletePriceTarget) }}
            </div>
            <div class="text-caption text-medium-emphasis fnm-currency-num">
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

    <!-- Summary Snackbar (Rule 5) -->
    <v-snackbar v-model="snackbar.show" :timeout="5000" location="top right" color="surface" rounded="lg" elevation="12" min-width="320" max-width="420">
      <v-progress-linear :model-value="snackbarProgress" :color="snackbar.accent || '#1565C0'" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="snackbar.color === 'error' ? 'error' : (snackbar.accent || 'success')" class="mr-2">{{ snackbar.color === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle' }}</v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ snackbar.text }}</span>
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
import VueApexCharts from 'vue3-apexcharts';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useWarehouse } from '@/stores/Warehouse';
import { useFishProcessType } from '@/stores/FishProcessType';
import { useFishFamily } from '@/stores/FishFamily';
import { useFishType, normalizeFishPriceRule } from '@/stores/FishType';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useShippingCategory } from '@/stores/ShippingCategory';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import { filterWarehousesByScope, normalizeStockType } from '@/utils/warehouseSelectHelper';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';

const fishMgmtTabMixin = createSegmentedTabMixin({
  routeNames: 'fish_management',
  prop: 'activeTab',
  defaultTab: 'families',
  toQuery: (val) => (val === 'types' || val === 'process_types' ? val : null),
  fromQuery: (q) => (q === 'types' || q === 'process_types' ? q : 'families'),
});

const FISH_PRICE_MODULE_META = Object.freeze({
  charge: { color: '#42A5F5', icon: 'mdi-cart-arrow-down', labelKey: 'fish_price_module_charge', calendar: 'indigo' },
  production: { color: '#00897B', icon: 'mdi-factory', labelKey: 'fish_price_module_production', calendar: 'teal' },
  shipping: { color: '#4643a0', icon: 'mdi-truck-delivery-outline', labelKey: 'fish_price_module_shipping', calendar: 'purple' },
});

function sortFishPriceRules(rows) {
  return [...rows].sort((a, b) => {
    const dsA = String(a?.date_start || '').substring(0, 10);
    const dsB = String(b?.date_start || '').substring(0, 10);
    if (dsA !== dsB) return dsA < dsB ? 1 : -1;
    return Number(b?.id || 0) - Number(a?.id || 0);
  });
}

export default {
  name: 'FishManagement',
  mixins: [fishMgmtTabMixin],
  components: { apexchart: VueApexCharts, SegmentedPillToggle, ErpDataTable },
  data() {
    return {
      activeTab: 'families',
      families: [],
      loadingFamilies: false,
      familyDialog: false,
      editingFamily: null,
      familyForm: { name_fr: '', name_en: '', name_es: '' },
      fishTypes: [],
      loadingTypes: false,
      typeDialog: false,
      editingType: null,
      typeForm: {
        name_fr: '', name_en: '', name_es: '', name_in_invoice: '',
        scientific_name: '', image: '', description: '', process: '', type: null,
        fish_family_id: null, fish_process_type_id: null,
        productivity_color: '#1E88E5',
      },
      processTypesList: [],
      loadingProcessTypes: false,
      processDialog: false,
      editingProcess: null,
      processForm: { name: '', description: '' },
      processTypeSearch: '',
      creatingProcessType: false,
      processTypeCreatedMsg: '',
      confirmDeleteDialog: false,
      deleteTarget: null,
      deleteEntityType: null,
      saving: false,
      // WAP Configuration state
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      wapDialog: false,
      wapChartModalDialog: false,
      selectedFishTypeForWap: null,
      loadingWaps: false,
      wapsList: [],
      warehousesList: [],
      editingWapRule: null,
      wapForm: { warehouse_selection: '__GLOBAL__', wap: null, period_mode: 'ongoing' },
      wapSingleDateVC: new Date(),
      wapDateRangeVC: { start: new Date(), end: new Date() },
      savingWapRule: false,
      // Fish Unit Prices Modal state
      priceDialog: false,
      selectedFishForPrice: null,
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
      snackbar: { show: false, text: '', detail: '', color: 'success', accent: '#1565C0' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    warehouseStore() { return useWarehouse(); },
    fishProcessTypeStore() { return useFishProcessType(); },
    fishFamilyStore() { return useFishFamily(); },
    fishTypeStore() { return useFishType(); },
    chargeCategoryStore() { return useChargeCategory(); },
    productionCategoryStore() { return useProductionCategory(); },
    shippingCategoryStore() { return useShippingCategory(); },
    currencyLabel() { return this.main.currency || 'Dh'; },
    selectedFishLabel() {
      const fish = this.selectedFishForPrice;
      if (!fish) return '';
      const short = this.main.lang?.short || 'en';
      return fish['name_' + short] || fish.name_fr || fish.name_en || fish.name_es || `#${fish.id}`;
    },
    selectedCurrentFishPrices() {
      void this.fishTypeStore.priceVersion;
      if (!this.selectedFishForPrice?.id) {
        return {
          charge: { rule: null, unit_price: null, is_readonly: false, categoryRulesCount: 0 },
          production: { rule: null, unit_price: null, is_readonly: false, categoryRulesCount: 0 },
          shipping: { rule: null, unit_price: null, is_readonly: false, categoryRulesCount: 0 },
        };
      }
      return this.fishTypeStore.getCurrentPricesForFish(this.selectedFishForPrice.id);
    },
    activeModuleColor() {
      return FISH_PRICE_MODULE_META[this.priceForm.module]?.color || '#1565C0';
    },
    priceCalendarColor() {
      return FISH_PRICE_MODULE_META[this.priceForm.module]?.calendar || 'indigo';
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
    processTypes() { return this.fishProcessTypeStore.getList; },
    wapWarehouseOptions() {
      const globalOpt = {
        value: '__GLOBAL__',
        label: this.$t('all_company_chambers_global'),
        isGlobal: true,
        stock_type: 'company',
      };
      const merchandiseChambers = filterWarehousesByScope(this.warehousesList || [], 'merchandise');
      const sortedChambers = [...merchandiseChambers].sort((a, b) => {
        const aThird = normalizeStockType(a.stock_type) === 'third_party' ? 1 : 0;
        const bThird = normalizeStockType(b.stock_type) === 'third_party' ? 1 : 0;
        if (aThird !== bThird) return aThird - bThird;
        return String(a.name || '').localeCompare(String(b.name || ''));
      }).map(w => ({
        value: w.id,
        label: w.name,
        isGlobal: false,
        stock_type: normalizeStockType(w.stock_type),
      }));
      return [globalOpt, ...sortedChambers];
    },
    fishTypeOptions() {
      return [
        { value: 'fresh', label: this.$t('fresh') },
        { value: 'frozen', label: this.$t('frozen') },
      ];
    },
    familyHeaders() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: 200, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: 200, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'start', width: 200, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('fish_types_count'), key: 'fish_types_count', align: 'center', width: 150, minWidth: 120, skeletonType: 'chip', skeletonWidth: 70 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 120, minWidth: 120, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    typeHeaders() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('fish_category_type'), key: 'type', align: 'center', width: 135, minWidth: 110, skeletonType: 'chip', skeletonWidth: 78 },
        { title: this.$t('fish_families'), key: 'fish_family', align: 'center', width: 165, minWidth: 135, skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('image'), key: 'image', align: 'center', width: 95, minWidth: 85, sortable: false, filterable: false, skeletonType: 'avatar' },
        { title: this.$t('productivity_type'), key: 'fish_process_type', align: 'center', width: 170, minWidth: 140, skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('productivity_color'), key: 'productivity_color', align: 'center', width: 145, minWidth: 120, skeletonType: 'text', skeletonWidth: 82 },
        { title: this.$t('fish_price_current_prices'), key: 'current_prices', align: 'center', width: 260, minWidth: 220, skeletonType: 'chip', skeletonWidth: 195 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 192, minWidth: 192, skeletonType: 'actions', skeletonCount: 4 },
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
    processHeaders() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start', width: 220, minWidth: 160, skeletonType: 'text' },
        { title: this.$t('description'), key: 'description', align: 'start', width: 320, minWidth: 180, skeletonType: 'text' },
        { title: this.$t('fish_types_count'), key: 'fish_types_count', align: 'center', width: 150, minWidth: 120, skeletonType: 'chip', skeletonWidth: 70 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 120, minWidth: 120, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    wapHeaders() {
      return [
        { title: this.$t('wap_scope'), key: 'warehouse', align: 'center', width: 210, minWidth: 165, skeletonType: 'chip', skeletonWidth: 120 },
        { title: this.$t('wap_rule_status'), key: 'rule_status', align: 'center', width: 130, minWidth: 110, skeletonType: 'chip', skeletonWidth: 86 },
        { title: this.$t('date_start'), key: 'date_start', align: 'center', width: 130, minWidth: 110, skeletonType: 'text', skeletonWidth: 88 },
        { title: this.$t('date_end'), key: 'date_end', align: 'center', width: 135, minWidth: 110, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('wap'), key: 'wap', align: 'end', width: 150, minWidth: 125, skeletonType: 'text', skeletonWidth: 92 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 100, minWidth: 100, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    wapStartDateDisplay() {
      const d = this.wapForm.period_mode === 'date_range'
        ? (this.wapDateRangeVC?.start || this.wapDateRangeVC)
        : this.wapSingleDateVC;
      return this.formatLocalDate(d) || '-';
    },
    wapEndDateDisplay() {
      if (this.wapForm.period_mode === 'ongoing') return this.$t('ongoing');
      return this.formatLocalDate(this.wapDateRangeVC?.end) || '-';
    },
    wapStats() {
      if (!this.wapsList.length) return { min: 0, max: 0, avg: 0 };
      const vals = this.wapsList.map(w => Number(w.wap || 0)).filter(v => v > 0);
      if (!vals.length) return { min: 0, max: 0, avg: 0 };
      const min = Math.min(...vals);
      const max = Math.max(...vals);
      const avg = vals.reduce((a, b) => a + b, 0) / vals.length;
      return {
        min: Math.round(min * 100) / 100,
        max: Math.round(max * 100) / 100,
        avg: Math.round(avg * 100) / 100,
      };
    },
    wapChartSeries() {
      if (!this.wapsList.length) return [];
      const warehouseGroups = {};
      this.wapsList.forEach(item => {
        const whName = item.warehouse
          ? item.warehouse.name
          : (item.warehouse_id ? (this.$t('warehouse') + ' #' + item.warehouse_id) : this.$t('global_default_rule'));
        if (!warehouseGroups[whName]) warehouseGroups[whName] = [];

        const price = Number(item.wap || 0);
        const startDate = item.date_start ? item.date_start.substring(0, 10) : '';
        if (startDate) {
          warehouseGroups[whName].push({ x: startDate, y: price });
        }
        if (item.date_end) {
          const endDate = item.date_end.substring(0, 10);
          warehouseGroups[whName].push({ x: endDate, y: price });
        }
      });

      return Object.entries(warehouseGroups).map(([whName, points]) => {
        points.sort((a, b) => new Date(a.x) - new Date(b.x));
        return {
          name: whName,
          data: points,
        };
      });
    },
    wapChartOptions() {
      return {
        chart: {
          type: 'line',
          toolbar: { show: true },
          zoom: { enabled: true },
        },
        stroke: {
          width: 3,
          curve: 'stepline',
        },
        markers: {
          size: 6,
          hover: { size: 8 },
        },
        colors: ['#9342F5', '#1565C0', '#26A69A', '#FF9800', '#EF5350', '#AB47BC'],
        xaxis: {
          type: 'category',
          title: { text: this.$t('date'), style: { fontSize: '11px', fontWeight: 600 } },
          labels: { rotate: -45, style: { fontSize: '10px' } },
        },
        yaxis: {
          title: { text: 'WAP (MAD/Kg)', style: { fontSize: '11px', fontWeight: 600 } },
          labels: { formatter: val => this.main.formatDisplayNumber(val) + ' MAD/Kg' },
        },
        tooltip: {
          shared: true,
          y: { formatter: val => this.main.formatDisplayNumber(val) + ' MAD/Kg' },
        },
        legend: { position: 'top', fontSize: '12px' },
      };
    },
  },
  mounted() {
    this._isActive = true;
    this.loadInitialData();
    this.fishTypeStore.ensurePricesLoaded();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.loadInitialData(true);
      this.fishTypeStore.ensurePricesLoaded(true);
    } else if (!this.fishTypeStore.pricesLoaded) {
      this.fishTypeStore.ensurePricesLoaded();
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
    async loadInitialData(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      await Promise.all([
        this.fetchFamilies(),
        this.fetchTypes(),
        this.fetchProcessTypes(),
      ]);
      this._hasLoaded = true;
      this._lastWsSeq = getWsReconnectSeq();
    },
    familyTitle(item) {
      return item['name_' + this.main.lang.short] || item.name_en;
    },
    getFamilyColumnValue(item, key) {
      if (key === 'fish_types_count') return String(item.fish_types_count ?? 0);
      return item[key] ?? '';
    },
    getFamilySortValue(item, key) {
      if (key === 'fish_types_count') return Number(item.fish_types_count ?? 0);
      return undefined;
    },
    getTypeColumnValue(item, key) {
      if (key === 'type') return item.type ? this.$t(item.type) : '—';
      if (key === 'fish_family') return item.fish_family ? (item.fish_family['name_' + this.main.lang.short] || item.fish_family.name_en || '—') : '—';
      if (key === 'fish_process_type') return item.fish_process_type ? item.fish_process_type.name : '—';
      if (key === 'productivity_color') return item.productivity_color || '—';
      if (key === 'image') return item.image || '—';
      if (key === 'current_prices') {
        const p = this.getFishCurrentPrices(item.id);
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
        return parts.length ? parts.join(' | ') : this.$t('fish_price_not_configured');
      }
      return item[key] ?? '';
    },
    getTypeSortValue(item, key) {
      if (key === 'type') return item.type ? this.$t(item.type) : null;
      if (key === 'fish_family') return item.fish_family ? (item.fish_family['name_' + this.main.lang.short] || item.fish_family.name_en || null) : null;
      if (key === 'fish_process_type') return item.fish_process_type?.name || null;
      if (key === 'current_prices') {
        const p = this.getFishCurrentPrices(item.id);
        const firstVal = p.charge.unit_price ?? p.production.unit_price ?? p.shipping.unit_price;
        return firstVal !== null ? Number(firstVal) : -1;
      }
      return undefined;
    },
    getProcessColumnValue(item, key) {
      if (key === 'fish_types_count') return String(item.fish_types_count ?? 0);
      return item[key] ?? '';
    },
    getProcessSortValue(item, key) {
      if (key === 'fish_types_count') return Number(item.fish_types_count ?? 0);
      return undefined;
    },
    getWapColumnValue(item, key) {
      if (key === 'warehouse') {
        return !item.warehouse_id
          ? this.$t('all_company_chambers_global')
          : (item.warehouse ? item.warehouse.name : `#${item.warehouse_id}`);
      }
      if (key === 'rule_status') return !item.date_end ? this.$t('ongoing') : this.$t('wap_dated_badge');
      if (key === 'date_start') return item.date_start ? this.main.formateDate(item.date_start) : '—';
      if (key === 'date_end') return item.date_end ? this.main.formateDate(item.date_end) : this.$t('ongoing');
      if (key === 'wap') return `${this.main.formatDisplayNumber(item.wap ?? 0)} MAD/Kg`;
      return item[key] ?? '';
    },
    getWapSortValue(item, key) {
      if (key === 'warehouse') {
        return !item.warehouse_id
          ? this.$t('all_company_chambers_global')
          : (item.warehouse ? item.warehouse.name : `#${item.warehouse_id}`);
      }
      if (key === 'rule_status') return !item.date_end ? 1 : 0;
      if (key === 'date_start') {
        return item.date_start ? new Date(String(item.date_start).substring(0, 10) + 'T00:00:00').getTime() : null;
      }
      if (key === 'date_end') {
        return item.date_end ? new Date(String(item.date_end).substring(0, 10) + 'T00:00:00').getTime() : Number.MAX_SAFE_INTEGER;
      }
      if (key === 'wap') return Number(item.wap ?? 0);
      return undefined;
    },
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(data);
      const isBulkEvent = Boolean(isBulk || isBulkSummary || (requiresRefresh && !recordId));
      const isRemote = !isLocal && this._isActive && data.actor_id && this.auth?.user?.id && Number(data.actor_id) !== Number(this.auth.user.id);
      if (model === 'FishFamily') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchFamilies();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const payload = { action, record_id: recordId, record_data: recordData };
          const res = patchUnscopedList(this.families, payload);
          if (res.needsFullRefresh) {
            this.fetchFamilies();
          } else if (this.fishFamilyStore.list !== this.families && Array.isArray(this.fishFamilyStore.list)) {
            patchUnscopedList(this.fishFamilyStore.list, payload);
          }
        }
        if (isRemote) this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', recordData?.name_en || this.$t('fish_families'), '#1565C0');
        return;
      }
      if (model === 'FishType') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchTypes();
          this.fetchFamilies();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const payload = { action, record_id: recordId, record_data: recordData };
          const res = patchUnscopedList(this.fishTypes, payload);
          if (res.needsFullRefresh) {
            this.fetchTypes();
            this.fetchFamilies();
          } else if (this.fishTypeStore.list !== this.fishTypes && Array.isArray(this.fishTypeStore.list)) {
            patchUnscopedList(this.fishTypeStore.list, payload);
          }
        }
        if (isRemote) this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', recordData?.name_en || this.$t('fish_types'), '#1565C0');
        return;
      }
      if (model === 'FishProcessType') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchProcessTypes();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const payload = { action, record_id: recordId, record_data: recordData };
          const res = patchUnscopedList(this.processTypesList, payload);
          if (res.needsFullRefresh) {
            this.fetchProcessTypes();
          } else if (this.fishProcessTypeStore.list !== this.processTypesList && Array.isArray(this.fishProcessTypeStore.list)) {
            patchUnscopedList(this.fishProcessTypeStore.list, payload);
          }
        }
        if (isRemote) this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', recordData?.name || this.$t('process_types'), '#1565C0');
        return;
      }
      if (model === 'Warehouse') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchWarehouses();
        } else if (this.warehousesList.length) {
          const res = patchUnscopedList(this.warehousesList, { action, record_id: recordId, record_data: recordData });
          if (res.needsFullRefresh) this.fetchWarehouses();
        }
        return;
      }
      if (model === 'FishTypeWap') {
        if (this.selectedFishTypeForWap) {
          if (isBulkEvent || (action !== 'deleted' && !recordData)) {
            this.fetchWapRules(this.selectedFishTypeForWap.id);
          } else if (action === 'deleted' || Number(recordData?.fish_type_id) === Number(this.selectedFishTypeForWap.id)) {
            const res = patchUnscopedList(this.wapsList, { action, record_id: recordId, record_data: recordData });
            if (res.needsFullRefresh) this.fetchWapRules(this.selectedFishTypeForWap.id);
          }
        }
        if (isRemote) {
          this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', this.$t('wap_config'), '#a21ee5');
        }
        return;
      }
      if (model === 'FishTypePrice') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fishTypeStore.ensurePricesLoaded(true);
          if (this.priceDialog && this.selectedFishForPrice?.id) {
            this.fetchPriceRules(this.selectedFishForPrice.id);
          }
          if (isRemote) {
            this.showSnackbar(
              `${this.$t('realtime_sync')}: ${this.$t('fish_price_modal_title')}`,
              'success',
              this.$t('ai_snackbar_updated_by', { user: data.user_name || this.$t('system') }),
              '#1565C0'
            );
          }
          return;
        }

        this._lastWsSeq = getWsReconnectSeq();
        this.fishTypeStore.patchPriceFromWs(action, recordId, recordData);

        if (this.priceDialog && this.selectedFishForPrice?.id) {
          const ftId = Number(this.selectedFishForPrice.id);
          if (action === 'deleted' || Number(recordData?.fish_type_id) === ftId) {
            const normalized = recordData ? normalizeFishPriceRule({ ...recordData, id: recordId || recordData.id }) : null;
            const res = patchUnscopedList(this.priceRulesList, {
              action,
              record_id: recordId,
              record_data: normalized || recordData,
            });
            if (res.needsFullRefresh) {
              this.fetchPriceRules(ftId);
            } else if (res.changed) {
              this.priceRulesList = sortFishPriceRules(this.priceRulesList);
            }
          }
        }

        if (isRemote && action) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          const fishMatch = recordData?.fish_type_id
            ? this.fishTypes.find((f) => Number(f.id) === Number(recordData.fish_type_id))
            : null;
          const short = this.main.lang?.short || 'en';
          const fishName = fishMatch
            ? (fishMatch['name_' + short] || fishMatch.name_fr || fishMatch.name_en)
            : (recordId ? `#${recordId}` : '');
          this.showSnackbar(
            `${this.$t('fish_price_modal_title')}: ${actionText}`,
            action === 'deleted' ? 'error' : 'success',
            fishName,
            '#1565C0'
          );
        }
      }
    },

    // -- Fish Families --
    async fetchFamilies() {
      this.loadingFamilies = true;
      try {
        const res = await axios.get('/api/fish-families');
        this.families = res.data.fish_families || [];
        this.fishFamilyStore.list = this.families;
      } catch (e) { console.error(e); }
      this.loadingFamilies = false;
    },
    openFamilyDialog(item) {
      this.editingFamily = item;
      this.familyForm = item
        ? { name_fr: item.name_fr, name_en: item.name_en, name_es: item.name_es }
        : { name_fr: '', name_en: '', name_es: '' };
      this.familyDialog = true;
    },
    async saveFamily() {
      this.saving = true;
      try {
        const wasEditFam = Boolean(this.editingFamily);
        const res = wasEditFam
          ? await axios.put(`/api/fish-families/${this.editingFamily.id}`, this.familyForm)
          : await axios.post('/api/fish-families', this.familyForm);
        const saved = res.data?.fish_family || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEditFam ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.families, payload);
          if (this.fishFamilyStore.list !== this.families && Array.isArray(this.fishFamilyStore.list)) {
            patchUnscopedList(this.fishFamilyStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishFamily', ...payload, _local: true });
        } else {
          this.fetchFamilies();
        }
        this.showSnackbar(this.$t(wasEditFam ? 'record_updated_success' : 'record_added_success'), 'success', this.familyForm.name_en || this.familyForm.name_fr, '#1565C0');
        this.familyDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.saving = false;
    },
    deleteFamily(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'family';
      this.confirmDeleteDialog = true;
    },

    // -- Fish Types --
    async fetchTypes() {
      this.loadingTypes = true;
      try {
        const res = await axios.get('/api/fish-types');
        this.fishTypes = res.data.fish_types || [];
        this.fishTypeStore.list = this.fishTypes;
      } catch (e) { console.error(e); }
      this.loadingTypes = false;
    },
    openTypeDialog(item) {
      this.editingType = item;
      this.processTypeCreatedMsg = '';
      this.processTypeSearch = '';
      if (item) {
        this.typeForm = {
          name_fr: item.name_fr, name_en: item.name_en, name_es: item.name_es,
          name_in_invoice: item.name_in_invoice,
          scientific_name: item.scientific_name || '',
          image: item.image || '',
          description: item.description || '',
          process: item.process || '',
          type: item.type || null,
          fish_family_id: item.fish_family_id,
          fish_process_type_id: item.fish_process_type_id,
          productivity_color: item.productivity_color || '#1E88E5',
        };
      } else {
        this.typeForm = {
          name_fr: '', name_en: '', name_es: '', name_in_invoice: '',
          scientific_name: '', image: '', description: '', process: '', type: null,
          fish_family_id: null, fish_process_type_id: null,
          productivity_color: '#1E88E5',
        };
      }
      this.typeDialog = true;
    },
    async saveType() {
      this.saving = true;
      try {
        const wasEditType = Boolean(this.editingType);
        const res = wasEditType
          ? await axios.put(`/api/fish-types/${this.editingType.id}`, this.typeForm)
          : await axios.post('/api/fish-types', this.typeForm);
        const saved = res.data?.fish_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEditType ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.fishTypes, payload);
          if (this.fishTypeStore.list !== this.fishTypes && Array.isArray(this.fishTypeStore.list)) {
            patchUnscopedList(this.fishTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishType', ...payload, _local: true });
        } else {
          this.fetchTypes();
          this.fetchFamilies();
        }
        this.showSnackbar(this.$t(wasEditType ? 'record_updated_success' : 'record_added_success'), 'success', this.typeForm.name_en || this.typeForm.name_fr, '#1565C0');
        this.typeDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.saving = false;
    },
    deleteType(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'type';
      this.confirmDeleteDialog = true;
    },

    // -- Process Types --
    async fetchProcessTypes() {
      this.loadingProcessTypes = true;
      try {
        const res = await axios.get('/api/fish-process-types');
        this.processTypesList = res.data.fish_process_types || [];
        // Also update the store for the autocomplete
        this.fishProcessTypeStore.list = this.processTypesList;
      } catch (e) { console.error(e); }
      this.loadingProcessTypes = false;
    },
    openProcessDialog(item) {
      this.editingProcess = item;
      this.processForm = item
        ? { name: item.name, description: item.description || '' }
        : { name: '', description: '' };
      this.processDialog = true;
    },
    async saveProcess() {
      this.saving = true;
      try {
        const wasEditProc = Boolean(this.editingProcess);
        const res = wasEditProc
          ? await axios.put(`/api/fish-process-types/${this.editingProcess.id}`, this.processForm)
          : await axios.post('/api/fish-process-types', this.processForm);
        const saved = res.data?.fish_process_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEditProc ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.processTypesList, payload);
          if (this.fishProcessTypeStore.list !== this.processTypesList && Array.isArray(this.fishProcessTypeStore.list)) {
            patchUnscopedList(this.fishProcessTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishProcessType', ...payload, _local: true });
        } else {
          this.fetchProcessTypes();
        }
        this.showSnackbar(this.$t(wasEditProc ? 'record_updated_success' : 'record_added_success'), 'success', this.processForm.name, '#1565C0');
        this.processDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.saving = false;
    },
    deleteProcess(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'process';
      this.confirmDeleteDialog = true;
    },

    // -- Process Type Create-on-Enter --
    async onProcessTypeEnter() {
      const name = (this.processTypeSearch || '').trim();
      if (!name) return;
      // Check if already exists
      const existing = this.processTypes.find(pt => pt.name.toLowerCase() === name.toLowerCase());
      if (existing) {
        this.typeForm.fish_process_type_id = existing.id;
        this.processTypeSearch = '';
        return;
      }
      // Create new
      this.creatingProcessType = true;
      try {
        const res = await axios.post('/api/fish-process-types', { name, description: null });
        const created = res.data.fish_process_type;
        this.fishProcessTypeStore.addFishProcessType(created);
        this.typeForm.fish_process_type_id = created.id;
        this.processTypeCreatedMsg = `${this.$t('process_type_created')}: ${created.name}`;
        this.processTypeSearch = '';
        // Auto-clear message after 3s
        setTimeout(() => { this.processTypeCreatedMsg = ''; }, 3000);
      } catch (e) { console.error(e); }
      this.creatingProcessType = false;
    },

    // -- Delete --
    async executeDelete() {
      this.confirmDeleteDialog = false;
      const item = this.deleteTarget;
      if (!item) return;
      try {
        if (this.deleteEntityType === 'family') {
          await axios.delete(`/api/fish-families/${item.id}`);
          const payload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.families, payload);
          if (this.fishFamilyStore.list !== this.families && Array.isArray(this.fishFamilyStore.list)) {
            patchUnscopedList(this.fishFamilyStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishFamily', ...payload, _local: true });
          this.showSnackbar(this.$t('deleted_successfully'), 'success', item.name_en || item.name_fr || '', '#1565C0');
        } else if (this.deleteEntityType === 'type') {
          await axios.delete(`/api/fish-types/${item.id}`);
          const payload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.fishTypes, payload);
          if (this.fishTypeStore.list !== this.fishTypes && Array.isArray(this.fishTypeStore.list)) {
            patchUnscopedList(this.fishTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishType', ...payload, _local: true });
          this.showSnackbar(this.$t('deleted_successfully'), 'success', item.name_en || item.name_fr || '', '#1565C0');
        } else if (this.deleteEntityType === 'process') {
          await axios.delete(`/api/fish-process-types/${item.id}`);
          const payload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.processTypesList, payload);
          if (this.fishProcessTypeStore.list !== this.processTypesList && Array.isArray(this.fishProcessTypeStore.list)) {
            patchUnscopedList(this.fishProcessTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishProcessType', ...payload, _local: true });
          this.showSnackbar(this.$t('deleted_successfully'), 'success', item.name || '', '#1565C0');
        }
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.deleteTarget = null;
      this.deleteEntityType = null;
    },

    // -- WAP Configuration Methods --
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
    async fetchWarehouses() {
      try {
        this.warehousesList = await this.warehouseStore.fetchWarehouses();
      } catch (e) { console.error(e); }
    },
    async openWapDialog(item) {
      this.selectedFishTypeForWap = item;
      this.wapDialog = true;
      this.resetWapForm();
      await this.fetchWarehouses();
      this.fetchWapRules(item.id);
    },
    closeWapDialog() {
      this.wapDialog = false;
      this.selectedFishTypeForWap = null;
      this.wapsList = [];
      this.resetWapForm();
    },
    async fetchWapRules(fishTypeId) {
      this.loadingWaps = true;
      try {
        const res = await axios.get(`/api/fish-types/${fishTypeId}/waps`);
        this.wapsList = res.data.waps || [];
      } catch (e) { console.error(e); }
      this.loadingWaps = false;
    },
    resetWapForm() {
      this.editingWapRule = null;
      this.wapForm = { warehouse_selection: '__GLOBAL__', wap: null, period_mode: 'ongoing' };
      const today = new Date();
      this.wapSingleDateVC = today;
      this.wapDateRangeVC = { start: today, end: today };
    },
    editWapRule(item) {
      this.editingWapRule = item;
      const startStr = item.date_start ? String(item.date_start).substring(0, 10) : '';
      const endStr = item.date_end ? String(item.date_end).substring(0, 10) : '';
      const start = startStr ? new Date(startStr + 'T00:00:00') : new Date();
      const end = endStr ? new Date(endStr + 'T00:00:00') : new Date();
      this.wapSingleDateVC = start;
      this.wapDateRangeVC = { start, end };
      this.wapForm = {
        warehouse_selection: item.warehouse_id ? item.warehouse_id : '__GLOBAL__',
        wap: item.wap,
        period_mode: item.date_end ? 'date_range' : 'ongoing',
      };
    },
    async saveWapRule() {
      const hasScope = this.wapForm.warehouse_selection !== null && this.wapForm.warehouse_selection !== undefined && this.wapForm.warehouse_selection !== '';
      const hasValidWap = this.wapForm.wap !== null && this.wapForm.wap !== undefined && this.wapForm.wap !== '' && Number(this.wapForm.wap) >= 0;
      if (!this.selectedFishTypeForWap || !hasScope || !hasValidWap) {
        this.showSnackbar(this.$t('please_fill_all_required_fields'), 'error', '', '#a21ee5');
        return;
      }
      const startStr = this.wapStartDateDisplay;
      const endStr = this.wapForm.period_mode === 'date_range' ? this.formatLocalDate(this.wapDateRangeVC?.end) : null;
      if (!startStr || startStr === '-' || (this.wapForm.period_mode === 'date_range' && !endStr)) {
        this.showSnackbar(this.$t('please_fill_all_required_fields'), 'error', '', '#a21ee5');
        return;
      }
      this.savingWapRule = true;
      try {
        const resolvedWarehouseId = this.wapForm.warehouse_selection === '__GLOBAL__' ? null : Number(this.wapForm.warehouse_selection);
        const payload = {
          warehouse_id: resolvedWarehouseId,
          date_start: startStr,
          date_end: endStr,
          wap: Number(this.wapForm.wap),
        };

        const wasEditWap = Boolean(this.editingWapRule);
        const res = wasEditWap
          ? await axios.put(`/api/fish-type-waps/${this.editingWapRule.id}`, payload)
          : await axios.post(`/api/fish-types/${this.selectedFishTypeForWap.id}/waps`, payload);
        const savedWap = res.data?.wap || res.data?.fish_type_wap || res.data?.data;
        if (savedWap && savedWap.id) {
          const wsPayload = { action: wasEditWap ? 'updated' : 'created', record_id: Number(savedWap.id), record_data: savedWap };
          patchUnscopedList(this.wapsList, wsPayload);
          mitt.emit('model-changed', { model: 'FishTypeWap', ...wsPayload, _local: true });
        } else {
          this.fetchWapRules(this.selectedFishTypeForWap.id);
        }
        const scopeLabel = resolvedWarehouseId
          ? (this.warehousesList.find(w => Number(w.id) === resolvedWarehouseId)?.name || `#${resolvedWarehouseId}`)
          : this.$t('global_default_rule');
        const periodLabel = endStr ? `${startStr} → ${endStr}` : `${startStr} → ${this.$t('ongoing')}`;
        const fishLabel = this.selectedFishTypeForWap['name_' + (this.main.lang?.short || 'en')] || this.selectedFishTypeForWap.name_en;
        this.showSnackbar(
          this.$t('wap_rule_saved'),
          'success',
          `${fishLabel} • ${scopeLabel} • ${this.main.formatDisplayNumber(payload.wap)} MAD/Kg (${periodLabel})`,
          '#a21ee5'
        );
        this.resetWapForm();
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#a21ee5');
      }
      this.savingWapRule = false;
    },
    async deleteWapRule(item) {
      try {
        await axios.delete(`/api/fish-type-waps/${item.id}`);
        const wsPayload = { action: 'deleted', record_id: Number(item.id), record_data: null };
        patchUnscopedList(this.wapsList, wsPayload);
        mitt.emit('model-changed', { model: 'FishTypeWap', ...wsPayload, _local: true });
        const scopeLabel = item.warehouse ? item.warehouse.name : this.$t('global_default_rule');
        this.showSnackbar(this.$t('wap_rule_deleted'), 'success', `${scopeLabel} • ${this.main.formatDisplayNumber(item.wap)} MAD/Kg`, '#a21ee5');
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#a21ee5');
      }
    },
    showSnackbar(text, color = 'success', detail = '', accent = '#1565C0') {
      clearInterval(this.snackbarTimer);
      this.snackbar = { show: true, text, detail, color, accent };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 2;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
        }
      }, 100);
    },

    // -- Fish Unit Prices Configuration Methods --
    getModuleColor(mod) {
      return FISH_PRICE_MODULE_META[mod]?.color || '#1565C0';
    },
    getModuleIcon(mod) {
      return FISH_PRICE_MODULE_META[mod]?.icon || 'mdi-tag-outline';
    },
    getModuleLabel(mod) {
      const key = FISH_PRICE_MODULE_META[mod]?.labelKey;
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
    getFishCurrentPrices(fishTypeId) {
      void this.fishTypeStore.priceVersion;
      return this.fishTypeStore.getCurrentPricesForFish(fishTypeId);
    },
    hasAnyCurrentFishPrice(fishTypeId) {
      const p = this.getFishCurrentPrices(fishTypeId);
      return (
        p.charge.unit_price !== null || p.charge.categoryRulesCount > 0 ||
        p.production.unit_price !== null || p.production.categoryRulesCount > 0 ||
        p.shipping.unit_price !== null || p.shipping.categoryRulesCount > 0
      );
    },
    buildFishPriceChipTooltip(mod, entry) {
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
      this.selectedFishForPrice = item;
      this.priceModuleFilter = 'all';
      this.priceDialog = true;
      this.resetPriceForm();
      this.fetchPriceRules(item.id);
    },
    closePriceDialog() {
      this.priceDialog = false;
      this.selectedFishForPrice = null;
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
    async fetchPriceRules(fishTypeId) {
      this.loadingPriceRules = true;
      try {
        const res = await axios.get(`/api/fish-types/${fishTypeId}/prices`);
        const raw =
          res.data?.fish_type_prices ??
          res.data?.prices ??
          (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);
        const normalized = raw.map(normalizeFishPriceRule).filter(Boolean);
        this.priceRulesList = sortFishPriceRules(normalized);
        const otherFishRules = this.fishTypeStore.prices.filter(
          (r) => Number(r.fish_type_id) !== Number(fishTypeId)
        );
        this.fishTypeStore.setPrices([...otherFishRules, ...normalized]);
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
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
      if (!this.selectedFishForPrice?.id) return;
      const rawPrice = this.priceForm.unit_price;
      const parsedPrice = (rawPrice === null || rawPrice === undefined || rawPrice === '') ? null : Number(rawPrice);
      if (parsedPrice === null || !Number.isFinite(parsedPrice) || parsedPrice < 0) {
        this.priceFormError = this.$t('fish_price_required_error');
        this.showSnackbar(this.$t('error_occurred'), 'error', this.$t('fish_price_required_error'), this.activeModuleColor);
        return;
      }

      const startStr = this.priceStartDateDisplay;
      const isOngoing = this.priceForm.period_mode === 'ongoing';
      const endStr = isOngoing ? null : this.formatLocalDate(this.priceDateRangeVC?.end);
      if (!startStr || startStr === '-' || (!isOngoing && !endStr)) {
        this.priceFormError = this.$t('please_fill_all_required_fields');
        this.showSnackbar(this.$t('error_occurred'), 'error', this.$t('please_fill_all_required_fields'), this.activeModuleColor);
        return;
      }

      const cleanedCategoryIds = Array.isArray(this.priceForm.category_ids)
        ? Array.from(new Set(this.priceForm.category_ids.map(Number).filter((n) => Number.isInteger(n) && n > 0))).sort((a, b) => a - b)
        : [];

      this.priceFormError = '';
      this.savingPriceRule = true;
      try {
        const payload = {
          fish_type_id: Number(this.selectedFishForPrice.id),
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
          ? await axios.put(`/api/fish-type-prices/${this.editingPriceRule.id}`, payload)
          : await axios.post(`/api/fish-types/${this.selectedFishForPrice.id}/prices`, payload);

        const rawSaved = res.data?.fish_type_price || res.data?.data || res.data;
        const saved = normalizeFishPriceRule(rawSaved);
        const wsAction = wasEdit ? 'updated' : 'created';
        if (saved && saved.id) {
          patchUnscopedList(this.priceRulesList, {
            action: wsAction,
            record_id: saved.id,
            record_data: saved,
          });
          this.priceRulesList = sortFishPriceRules(this.priceRulesList);
          this.fishTypeStore.patchPriceFromWs(wsAction, saved.id, saved);
          mitt.emit('model-changed', {
            model: 'FishTypePrice',
            action: wsAction,
            record_id: saved.id,
            record_data: saved,
            _local: true,
          });
        } else {
          await this.fetchPriceRules(this.selectedFishForPrice.id);
        }

        const effectiveRule = saved || payload;
        const detailParts = [
          this.selectedFishLabel,
          this.getModuleLabel(effectiveRule.module),
          this.formatRuleCategoriesLabel(effectiveRule),
          `${this.main.formatDisplayNumber(effectiveRule.unit_price)} ${this.currencyLabel}`,
          this.formatPriceRulePeriodLabel(effectiveRule),
        ];

        this.showSnackbar(
          this.$t(wasEdit ? 'fish_price_updated' : 'fish_price_saved'),
          'success',
          detailParts.join(' • '),
          this.getModuleColor(effectiveRule.module)
        );
        this.resetPriceForm();
      } catch (e) {
        console.error(e);
        const msg = e.response?.data?.message || this.$t('an_error_occurred');
        this.priceFormError = msg;
        this.showSnackbar(this.$t('error_occurred'), 'error', msg, this.activeModuleColor);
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
        await axios.delete(`/api/fish-type-prices/${targetId}`);
        patchUnscopedList(this.priceRulesList, { action: 'deleted', record_id: targetId, record_data: null });
        this.fishTypeStore.patchPriceFromWs('deleted', targetId, null);
        mitt.emit('model-changed', {
          model: 'FishTypePrice',
          action: 'deleted',
          record_id: targetId,
          record_data: null,
          _local: true,
        });

        if (this.editingPriceRule && Number(this.editingPriceRule.id) === targetId) {
          this.resetPriceForm();
        }

        const detailParts = [
          this.selectedFishLabel,
          this.getModuleLabel(target.module),
          this.formatPriceRulePeriodLabel(target),
        ];

        this.showSnackbar(
          this.$t('fish_price_deleted'),
          'success',
          detailParts.join(' • '),
          '#1565C0'
        );
        this.deletePriceDialog = false;
        this.deletePriceTarget = null;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('error_occurred'), 'error', e.response?.data?.message || this.$t('an_error_occurred'), '#1565C0');
      }
      this.deletingPriceRule = false;
    },
  },
};
</script>

<style scoped>
.fm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.fm-hero { background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.fm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.fm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.fm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.fm-color-dot { width: 18px; height: 18px; border-radius: 50%; border: 2px solid rgba(0,0,0,.12); display: inline-block; flex-shrink: 0; }
.fm-color-btn { text-transform: none; font-weight: 500; letter-spacing: 0; min-height: 40px; }
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

.fm-price-dialog-hero {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
}
.fm-price-hero-icon {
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

.fm-snapshot-strip {
  border: 1px solid rgba(21, 101, 192, 0.22);
  background: rgba(21, 101, 192, 0.05);
}

.fm-price-form-card {
  border-color: rgba(21, 101, 192, 0.25) !important;
  background: rgba(21, 101, 192, 0.025);
}

.fm-accent-text {
  color: #1565C0;
}

.fm-enforcement-hint--readonly {
  background: rgba(21, 101, 192, 0.08);
  border: 1px solid rgba(21, 101, 192, 0.24);
  color: #0D47A1;
}

.fm-enforcement-hint--optional {
  background: rgba(245, 158, 11, 0.09);
  border: 1px solid rgba(245, 158, 11, 0.28);
  color: #92400E;
}

.fm-delete-target-box {
  background: rgba(21, 101, 192, 0.08);
  border: 1px solid rgba(21, 101, 192, 0.18);
  color: #1565C0;
}

.fm-current-prices-cell {
  cursor: pointer;
  padding: 2px 4px;
  border-radius: 8px;
  transition: background-color 0.15s ease;
}

.fm-current-prices-cell:hover {
  background: rgba(21, 101, 192, 0.08);
}

.fm-price-chip {
  cursor: pointer;
}

.fm-price-chip--empty {
  opacity: 0.78;
}

.fm-cat-count-tag {
  font-size: 10px;
  opacity: 0.88;
}

.fm-notes-cell {
  display: inline-block;
  max-width: 145px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
}

:deep(.v-theme--dark) .fm-accent-text,
.v-theme--dark .fm-accent-text {
  color: #90CAF9;
}

:deep(.v-theme--dark) .fm-snapshot-strip,
.v-theme--dark .fm-snapshot-strip {
  background: rgba(66, 165, 245, 0.09);
  border-color: rgba(66, 165, 245, 0.24);
}

:deep(.v-theme--dark) .fm-price-form-card,
.v-theme--dark .fm-price-form-card {
  background: rgba(66, 165, 245, 0.05);
  border-color: rgba(66, 165, 245, 0.24) !important;
}

:deep(.v-theme--dark) .fm-enforcement-hint--readonly,
.v-theme--dark .fm-enforcement-hint--readonly {
  background: rgba(66, 165, 245, 0.14);
  border-color: rgba(66, 165, 245, 0.3);
  color: #BBDEFB;
}

:deep(.v-theme--dark) .fm-enforcement-hint--optional,
.v-theme--dark .fm-enforcement-hint--optional {
  background: rgba(245, 158, 11, 0.14);
  border-color: rgba(245, 158, 11, 0.32);
  color: #FDE68A;
}

:deep(.v-theme--dark) .fm-delete-target-box,
.v-theme--dark .fm-delete-target-box {
  background: rgba(66, 165, 245, 0.14);
  border-color: rgba(66, 165, 245, 0.28);
  color: #BBDEFB;
}

:deep(.v-theme--dark) .fm-chip-shipping,
.v-theme--dark .fm-chip-shipping {
  color: #B39DDB !important;
}
</style>
