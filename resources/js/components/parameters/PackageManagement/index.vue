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
      <!-- Parameter Top Toolbar with Global Search & Stats -->
      <div class="param-top-toolbar d-flex align-center justify-space-between mb-4 flex-wrap ga-3">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-chip size="small" variant="tonal" color="#546E7A" class="font-weight-bold fnm-currency-num px-3" rounded="lg">
            <v-icon start size="14">mdi-package-variant-closed</v-icon>
            {{ filteredItems.length }} {{ $t('records') }}
          </v-chip>

          <v-btn
            v-if="hasActiveFilters"
            variant="tonal"
            color="warning"
            rounded="lg"
            size="small"
            prepend-icon="mdi-filter-off"
            @click="columnFilters = {}"
          >
            {{ $t('clear_filters') }}
          </v-btn>
        </div>

        <v-btn
          color="#546E7A"
          variant="flat"
          rounded="xl"
          height="38"
          class="param-add-btn text-white text-capitalize font-weight-bold px-4"
          prepend-icon="mdi-plus"
          @click="openDialog(null)"
        >
          {{ $t('add_package_type') }}
        </v-btn>
      </div>

      <v-data-table
        :headers="headers"
        :items="filteredItems"
        :loading="loading ? '#546E7A' : false"
        :multi-sort="true"
        density="comfortable"
        class="rounded-xl param-table"
        hover
      >
        <template v-slot:loading>
          <tr v-for="r in 6" :key="'pm-skel-' + r" class="app-skeleton-table-row">
            <td v-for="col in headers" :key="'pm-c-' + col.key + '-' + r" class="pa-3 text-center">
              <div v-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                <v-skeleton-loader v-for="a in 3" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
              </div>
              <div v-else-if="col.key === 'components'" class="d-flex align-center justify-center ga-1">
                <v-skeleton-loader type="chip" width="84" class="app-skel-cell" />
                <v-skeleton-loader type="chip" width="76" class="app-skel-cell" />
              </div>
              <v-skeleton-loader
                v-else-if="col.key === 'type_emballage'"
                type="chip"
                width="88"
                class="app-skel-cell mx-auto"
              />
              <v-skeleton-loader
                v-else
                type="text"
                :width="col.key === 'size' ? 48 : (col.key === 'name_in_invoice' ? (r % 2 === 0 ? 120 : 104) : (r % 2 === 0 ? 108 : 94))"
                class="app-skel-cell mx-auto"
              />
            </td>
          </tr>
        </template>
        <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
          <tr>
            <th v-for="col in columns" :key="col.key" class="param-th" :style="col.width ? { width: col.width } : {}">
              <div
                class="param-th-label"
                @click="col.sortable !== false ? toggleSort(col) : null"
                :style="{ cursor: col.sortable !== false ? 'pointer' : 'default' }"
              >
                {{ col.title }}
                <v-icon v-if="isSorted(col)" size="14" class="ms-1">{{ getSortIcon(col) }}</v-icon>
              </div>
            </th>
          </tr>
          <tr class="param-filter-row">
            <th v-for="col in columns" :key="col.key + '-f'" class="param-filter-th" :style="col.width ? { width: col.width } : {}">
              <v-autocomplete
                v-if="col.key !== 'actions'"
                v-model="columnFilters[col.key]"
                :items="getColumnOptions(col.key)"
                density="compact"
                variant="outlined"
                color="#546E7A"
                class="param-filter-input"
                style="color:#546E7A"
                hide-details
                clearable
                multiple
                chips
                closable-chips
                :placeholder="$t('filter')"
              >
                <template #chip="{ item, props }">
                  <v-chip v-bind="props" size="x-small" color="#546E7A" variant="tonal" closable>{{ item.title }}</v-chip>
                </template>
              </v-autocomplete>
            </th>
          </tr>
        </template>
        <template v-slot:[`item.components`]="{ item }">
          <div v-if="item.components && item.components.length" class="d-flex flex-wrap ga-1 justify-center">
            <v-chip
              v-for="comp in item.components"
              :key="comp.id"
              size="x-small"
              color="#546E7A"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ comp.target_package_type ? (comp.target_package_type['name_' + main.lang.short] || comp.target_package_type.name_fr) : `#${comp.target_package_type_id}` }}
              <span class="fnm-currency-num ms-1">({{ Number(comp.multiplier) }}x)</span>
            </v-chip>
          </div>
          <span v-else class="text-grey text-caption">-</span>
        </template>
        <template v-slot:[`item.actions`]="{ item }">
          <div class="param-actions-cell">
            <v-tooltip :text="$t('secondary_packaging_config')" location="top">
              <template #activator="{ props }">
                <v-btn
                  v-bind="props"
                  icon
                  size="28"
                  variant="tonal"
                  color="#546E7A"
                  class="param-action-btn"
                  @click="openSecondaryDialog(item)"
                >
                  <v-icon size="15">mdi-layers-outline</v-icon>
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
      </v-data-table>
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

          <v-divider class="my-4"></v-divider>

          <!-- Linked Package Components Section -->
          <div class="d-flex align-center justify-space-between mb-3">
            <div class="text-subtitle-2 font-weight-bold d-flex align-center" style="color: #546E7A;">
              <v-icon size="18" color="#546E7A" class="mr-1">mdi-link-variant</v-icon>
              {{ $t('linked_packages') }}
            </div>
            <v-btn size="small" color="#546E7A" variant="tonal" rounded="lg" prepend-icon="mdi-plus" @click="addLinkedPackageComponent">
              {{ $t('add_linked_package') }}
            </v-btn>
          </div>

          <div v-if="form.components && form.components.length">
            <v-card v-for="(comp, cIdx) in form.components" :key="cIdx" variant="outlined" class="pa-3 rounded-xl mb-2" style="border-color: rgba(84, 110, 122, 0.25); background: rgba(84, 110, 122, 0.02)">
              <div class="d-flex align-center ga-2">
                <v-autocomplete
                  v-model="comp.target_package_type_id"
                  :items="targetPackageOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('target_package_type')"
                  prepend-inner-icon="mdi-package-variant-closed"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#546E7A"
                  hide-details
                  class="flex-grow-1"
                ></v-autocomplete>

                <v-text-field
                  v-model.number="comp.multiplier"
                  type="number"
                  step="0.0001"
                  min="0.0001"
                  :label="$t('multiplier')"
                  prepend-inner-icon="mdi-close"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#546E7A"
                  hide-details
                  style="max-width: 140px"
                ></v-text-field>

                <v-btn
                  icon="mdi-delete-outline"
                  size="small"
                  variant="tonal"
                  color="error"
                  class="param-action-delete"
                  rounded="lg"
                  @click="removeLinkedPackageComponent(cIdx)"
                ></v-btn>
              </div>
            </v-card>
          </div>
          <div v-else class="text-caption text-grey text-center pa-4 rounded-xl" style="border: 1px dashed rgba(84, 110, 122, 0.3); background: rgba(84, 110, 122, 0.02)">
            {{ $t('no_data') }} — {{ $t('add_linked_package') }}
          </div>
        </v-card-text>

        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="dialog = false" variant="tonal" color="grey-darken-1" rounded="lg">{{ $t('cancel') }}</v-btn>
          <v-btn color="#546E7A" variant="flat" rounded="lg" prepend-icon="mdi-content-save" @click="save" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Secondary Packaging Configuration Dialog with DatePicker (WAP-like UX) -->
    <v-dialog v-model="secondaryDialog" max-width="1060" persistent scrollable>
      <v-card class="rounded-2xl param-dialog-card">
        <div class="param-dialog-header d-flex align-center justify-space-between pa-4 px-6 pb-3">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon" style="background: rgba(84, 110, 122, 0.14); color: #546E7A;">
              <v-icon size="22">mdi-layers-outline</v-icon>
            </div>
            <div>
              <div class="param-dialog-title-text">{{ $t('secondary_packaging_config') }}</div>
              <div class="param-dialog-subtitle-text font-weight-bold" style="color: #546E7A;">
                {{ selectedPackage ? (selectedPackage['name_' + main.lang.short] || selectedPackage.name_fr || selectedPackage.name_en) : '' }}
              </div>
            </div>
          </div>

          <!-- Segmented Pill Tabs for fast mode switching -->
          <div class="d-flex align-center ga-2">
            <v-btn-toggle
              v-model="secondaryActiveTab"
              mandatory
              density="compact"
              rounded="xl"
              color="#546E7A"
              variant="outlined"
            >
              <v-btn value="config" size="small" prepend-icon="mdi-tune-variant" class="text-caption font-weight-bold">
                {{ editingSecondaryRule ? $t('edit_secondary_rule') : $t('rule_configuration') }}
              </v-btn>
              <v-btn value="history" size="small" prepend-icon="mdi-history" class="text-caption font-weight-bold">
                {{ $t('rule_history') }} ({{ secondaryRulesList.length }})
              </v-btn>
            </v-btn-toggle>
            <v-btn icon="mdi-close" variant="text" size="small" rounded="lg" @click="secondaryDialog = false"></v-btn>
          </div>
        </div>
        <v-divider></v-divider>

        <v-card-text class="param-dialog-body pa-5">
          <!-- TAB 1: RULE CONFIGURATION (2 COLUMNS: LEFT = DATE + COST SUMMARY; RIGHT = COMPONENTS) -->
          <div v-if="secondaryActiveTab === 'config'">
            <v-row dense>
              <!-- LEFT COLUMN: DATE SELECTION & EXECUTIVE COST SUMMARY & ACTIONS -->
              <v-col cols="12" md="5">
                <!-- Date Card -->
                <v-card variant="outlined" class="rounded-xl pa-4 mb-3" style="border-color: rgba(84, 110, 122, 0.25); background: rgba(84, 110, 122, 0.02)">
                  <div class="d-flex align-center justify-space-between mb-2">
                    <div class="text-caption font-weight-bold d-flex align-center text-blue-grey-darken-2">
                      <v-icon size="16" color="#546E7A" class="mr-1">mdi-calendar-range</v-icon>
                      {{ $t('period') }}
                    </div>
                    <v-checkbox
                      v-model="secondaryForm.is_range"
                      :label="$t('date_range')"
                      density="compact"
                      hide-details
                      color="#546E7A"
                    ></v-checkbox>
                  </div>

                  <DatePicker
                    v-if="secondaryForm.is_range"
                    v-model.range="secondaryDateRangeVC"
                    expanded
                    :is-dark="main.is_dark"
                    mode="date"
                    color="gray"
                    class="rounded-lg mb-2"
                  />
                  <DatePicker
                    v-else
                    v-model="secondarySingleDateVC"
                    expanded
                    :is-dark="main.is_dark"
                    mode="date"
                    color="gray"
                    class="rounded-lg mb-2"
                  />

                  <div class="d-flex align-center justify-space-between text-caption px-1 pt-1">
                    <div>
                      <span class="text-grey">{{ $t('start_date') }}:</span>
                      <span class="text-blue-grey-darken-2 font-weight-bold ms-1">{{ secondaryStartDateDisplay }}</span>
                    </div>
                    <div>
                      <span class="text-grey">{{ $t('end_date') }}:</span>
                      <span class="text-blue-grey-darken-2 font-weight-bold ms-1">{{ secondaryEndDateDisplay }}</span>
                    </div>
                  </div>
                </v-card>

                <!-- Cost Summary Card -->
                <v-card variant="tonal" class="rounded-xl pa-4" style="background: rgba(84, 110, 122, 0.08); border: 1px solid rgba(84, 110, 122, 0.2)">
                  <div class="text-caption font-weight-bold text-uppercase tracking-wider text-blue-grey mb-1">
                    {{ $t('unit_cost_per_package') }}
                  </div>
                  <div class="d-flex align-baseline ga-2 mb-3">
                    <span class="text-h4 font-weight-black" style="color: #37474F;">{{ calculatedUnitCost }}</span>
                    <span class="text-subtitle-1 font-weight-bold text-blue-grey">DH / package</span>
                  </div>

                  <div class="d-flex align-center ga-2 mb-3 text-caption text-medium-emphasis">
                    <v-icon size="14">mdi-package-variant</v-icon>
                    <span>{{ secondaryForm.components.filter(c => c.qte > 0).length }} active component(s)</span>
                  </div>

                  <div class="d-flex align-center ga-2">
                    <v-btn
                      v-if="editingSecondaryRule"
                      variant="tonal"
                      color="grey-darken-1"
                      size="small"
                      rounded="lg"
                      @click="resetSecondaryForm"
                    >
                      {{ $t('cancel') }}
                    </v-btn>
                    <v-btn
                      color="#546E7A"
                      variant="flat"
                      rounded="lg"
                      class="flex-grow-1"
                      :loading="savingSecondaryRule"
                      @click="saveSecondaryRule"
                      prepend-icon="mdi-content-save"
                    >
                      {{ editingSecondaryRule ? $t('update') : $t('save') }}
                    </v-btn>
                  </div>
                </v-card>
              </v-col>

              <!-- RIGHT COLUMN: COMPONENTS BREAKDOWN -->
              <v-col cols="12" md="7">
                <v-card variant="outlined" class="rounded-xl pa-4" style="border-color: rgba(84, 110, 122, 0.25); background: rgba(84, 110, 122, 0.02)">
                  <div class="d-flex align-center justify-space-between mb-3">
                    <div class="text-caption font-weight-bold d-flex align-center text-blue-grey-darken-2">
                      <v-icon size="16" color="#546E7A" class="mr-1">mdi-format-list-checks</v-icon>
                      {{ $t('components_breakdown') }}
                    </div>
                    <v-btn size="x-small" color="#546E7A" variant="tonal" rounded="lg" prepend-icon="mdi-plus" @click="addSecondaryComponent">
                      {{ $t('add_component') }}
                    </v-btn>
                  </div>

                  <div class="ga-2 d-flex flex-column">
                    <v-card
                      v-for="(comp, cIdx) in secondaryForm.components"
                      :key="comp.key || cIdx"
                      variant="outlined"
                      class="pa-2 px-3 rounded-lg"
                      style="border-color: rgba(84, 110, 122, 0.2); background: rgba(var(--v-theme-surface), 0.95)"
                    >
                      <div class="d-flex align-center justify-space-between mb-1">
                        <div class="text-caption font-weight-bold text-truncate flex-grow-1 mr-2">
                          <v-text-field
                            v-if="comp.is_custom"
                            v-model="comp.name"
                            :placeholder="$t('component_name')"
                            variant="underlined"
                            density="compact"
                            hide-details
                            color="#546E7A"
                            class="text-caption font-weight-bold pa-0 ma-0"
                          ></v-text-field>
                          <span v-else style="color: #455A64;">{{ comp.name }}</span>
                        </div>
                        <div class="d-flex align-center ga-2">
                          <span class="text-caption font-weight-bold" style="color: #546E7A;">
                            {{ (Number(comp.qte || 0) * Number(comp.price || 0)).toFixed(3) }} DH
                          </span>
                          <v-btn
                            v-if="comp.is_custom"
                            icon="mdi-close-circle"
                            size="x-small"
                            variant="text"
                            color="error"
                            @click="removeSecondaryComponent(cIdx)"
                            :title="$t('remove_component')"
                          ></v-btn>
                        </div>
                      </div>
                      <v-row dense>
                        <v-col cols="4">
                          <v-combobox
                            v-model="comp.unit"
                            :items="['U', 'Kg', 'g', 'm', 'Rouleau', 'Pièce', 'Carton', 'L']"
                            :label="$t('measure')"
                            prepend-inner-icon="mdi-ruler"
                            variant="outlined"
                            density="compact"
                            rounded="lg"
                            color="#546E7A"
                            hide-details
                          ></v-combobox>
                        </v-col>
                        <v-col cols="4">
                          <v-text-field
                            v-model.number="comp.qte"
                            type="number"
                            step="0.001"
                            min="0"
                            :label="$t('qte')"
                            prepend-inner-icon="mdi-numeric"
                            variant="outlined"
                            density="compact"
                            rounded="lg"
                            color="#546E7A"
                            hide-details
                          ></v-text-field>
                        </v-col>
                        <v-col cols="4">
                          <v-text-field
                            v-model.number="comp.price"
                            type="number"
                            step="0.001"
                            min="0"
                            :label="$t('price') + ' (DH)'"
                            prepend-inner-icon="mdi-cash"
                            variant="outlined"
                            density="compact"
                            rounded="lg"
                            color="#546E7A"
                            hide-details
                          ></v-text-field>
                        </v-col>
                      </v-row>
                    </v-card>
                  </div>
                </v-card>
              </v-col>
            </v-row>
          </div>

          <!-- TAB 2: RULES HISTORY DATATABLE -->
          <div v-else>
            <div class="d-flex align-center justify-space-between mb-3">
              <div class="text-subtitle-2 font-weight-bold d-flex align-center ga-2">
                <v-icon size="18" color="#546E7A">mdi-history</v-icon>
                <span>{{ $t('secondary_packaging_config') }} — {{ $t('rule_history') }}</span>
              </div>
              <v-btn
                size="small"
                color="#546E7A"
                variant="flat"
                rounded="lg"
                prepend-icon="mdi-plus"
                @click="resetSecondaryForm(); secondaryActiveTab = 'config'"
              >
                {{ $t('add_secondary_rule') }}
              </v-btn>
            </div>

            <v-data-table
              :headers="secondaryHeaders"
              :items="secondaryRulesList"
              :loading="loadingSecondaryRules ? '#546E7A' : false"
              :multi-sort="true"
              density="compact"
              class="rounded-xl param-table"
              hover
            >
              <template v-slot:loading>
                <tr v-for="r in 5" :key="'pm-sec-skel-' + r" class="app-skeleton-table-row">
                  <td v-for="col in secondaryHeaders" :key="'pm-sec-c-' + col.key + '-' + r" class="pa-3 text-center">
                    <div v-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                      <v-skeleton-loader v-for="a in 2" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
                    </div>
                    <div v-else-if="col.key === 'breakdown'" class="d-flex align-center justify-center ga-1">
                      <v-skeleton-loader type="chip" width="94" class="app-skel-cell" />
                      <v-skeleton-loader type="chip" width="82" class="app-skel-cell" />
                    </div>
                    <v-skeleton-loader
                      v-else-if="col.key === 'date_end'"
                      type="chip"
                      width="90"
                      class="app-skel-cell mx-auto"
                    />
                    <v-skeleton-loader
                      v-else
                      type="text"
                      :width="col.key === 'unit_cost' ? 78 : 86"
                      class="app-skel-cell mx-auto"
                    />
                  </td>
                </tr>
              </template>
              <template v-slot:[`item.date_start`]="{ item }">
                <span>{{ main.formateDate(item.date_start) }}</span>
              </template>
              <template v-slot:[`item.date_end`]="{ item }">
                <v-chip size="x-small" :color="item.date_end ? '#546E7A' : 'success'" variant="tonal" class="font-weight-bold">
                  {{ item.date_end ? main.formateDate(item.date_end) : $t('open_ended') }}
                </v-chip>
              </template>
              <template v-slot:[`item.breakdown`]="{ item }">
                <div class="text-caption ga-1 d-flex flex-wrap">
                  <template v-if="item.resolved_components && item.resolved_components.length">
                    <v-chip
                      v-for="(comp, cIdx) in item.resolved_components.filter(c => c.qte > 0)"
                      :key="cIdx"
                      size="x-small"
                      variant="tonal"
                      color="#546E7A"
                      class="font-weight-medium"
                    >
                      {{ comp.name }} ({{ comp.unit || 'U' }}): {{ comp.qte }}x{{ comp.price }}
                    </v-chip>
                  </template>
                  <template v-else>
                    <v-chip size="x-small" variant="tonal" color="#546E7A" v-if="item.caisses_qte > 0">Caisses (U): {{ item.caisses_qte }}x{{ item.caisses_price }}</v-chip>
                    <v-chip size="x-small" variant="tonal" color="#546E7A" v-if="item.cellophane_qte > 0">Cello (Kg): {{ item.cellophane_qte }}x{{ item.cellophane_price }}</v-chip>
                    <v-chip size="x-small" variant="tonal" color="#546E7A" v-if="item.plastique_qte > 0">Plast (Kg): {{ item.plastique_qte }}x{{ item.plastique_price }}</v-chip>
                    <v-chip size="x-small" variant="tonal" color="#546E7A" v-if="item.strapex_qte > 0">Strap (m): {{ item.strapex_qte }}x{{ item.strapex_price }}</v-chip>
                    <v-chip size="x-small" variant="tonal" color="#546E7A" v-if="item.palletes_qte > 0">Pallet (U): {{ item.palletes_qte }}x{{ item.palletes_price }}</v-chip>
                    <v-chip size="x-small" variant="tonal" color="#546E7A" v-if="item.scotch_qte > 0">Scotch (Rouleau): {{ item.scotch_qte }}x{{ item.scotch_price }}</v-chip>
                  </template>
                </div>
              </template>
              <template v-slot:[`item.unit_cost`]="{ item }">
                <b class="fnm-currency-num" style="color: #546E7A;">{{ main.formatDisplayNumber(item.unit_cost) }} DH</b>
              </template>
              <template v-slot:[`item.actions`]="{ item }">
                <div class="param-actions-cell">
                  <v-tooltip :text="$t('edit')" location="top">
                    <template #activator="{ props }">
                      <v-btn
                        v-bind="props"
                        icon
                        size="26"
                        variant="tonal"
                        color="#546E7A"
                        class="param-action-btn"
                        @click="editSecondaryRule(item)"
                      >
                        <v-icon size="13">mdi-pencil</v-icon>
                      </v-btn>
                    </template>
                  </v-tooltip>
                  <v-tooltip :text="$t('delete')" location="top">
                    <template #activator="{ props }">
                      <v-btn
                        v-bind="props"
                        icon
                        size="26"
                        variant="tonal"
                        color="error"
                        class="param-action-btn param-action-delete"
                        @click="deleteSecondaryRule(item)"
                      >
                        <v-icon size="13">mdi-delete-outline</v-icon>
                      </v-btn>
                    </template>
                  </v-tooltip>
                </div>
              </template>
            </v-data-table>
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end">
          <v-btn @click="secondaryDialog = false" variant="tonal" color="grey-darken-1" rounded="lg">{{ $t('close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-2xl param-dialog-card">
        <div class="pa-5 pb-3 d-flex align-center ga-3">
          <div class="param-dialog-icon" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
            <v-icon size="24">mdi-alert-circle-outline</v-icon>
          </div>
          <div>
            <div class="text-h6 font-weight-bold" style="line-height: 1.2;">{{ $t('confirm_delete') }}</div>
            <div class="text-caption text-medium-emphasis">{{ $t('cannot_be_undone') || 'This action cannot be undone' }}</div>
          </div>
        </div>
        <v-divider></v-divider>
        <v-card-text class="pa-5 text-body-2">
          {{ $t('confirm_delete_message') }}
          <div v-if="deleteTarget" class="mt-2 font-weight-bold pa-2 rounded-lg" style="background: rgba(var(--v-border-color), 0.05); color: #546E7A;">
            "{{ deleteTarget['name_' + main.lang.short] || deleteTarget.name_fr || deleteTarget.name_en }}"
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="deleteDialog = false" variant="tonal" color="grey-darken-1" rounded="lg">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="lg" prepend-icon="mdi-delete" @click="executeDelete">{{ $t('delete') }}</v-btn>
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
      max-width="400"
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
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { usePackageType } from '@/stores/PackageType';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'PackageManagement',
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      _wsDirty: false,
      items: [], loading: false,
      search: '',
      dialog: false, editing: null, saving: false,
      form: { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', size: '', description: '', type_emballage: '', components: [] },
      columnFilters: {},
      deleteDialog: false, deleteTarget: null,
      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,

      // Secondary Packaging Configuration State with DatePicker
      secondaryDialog: false,
      secondaryActiveTab: 'config',
      selectedPackage: null,
      loadingSecondaryRules: false,
      secondaryRulesList: [],
      editingSecondaryRule: null,
      savingSecondaryRule: false,
      secondarySingleDateVC: new Date(),
      secondaryDateRangeVC: { start: new Date(), end: new Date() },
      secondaryForm: {
        is_range: false,
        components: [],
      },
    };
  },
  computed: {
    main() { return useMain(); },
    headers() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'center' },
        { title: this.$t('name_en'), key: 'name_en', align: 'center' },
        { title: this.$t('name_es'), key: 'name_es', align: 'center' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'center' },
        { title: this.$t('size'), key: 'size', align: 'center', width: '90px' },
        { title: this.$t('packaging_type'), key: 'type_emballage', align: 'center' },
        { title: this.$t('linked_packages'), key: 'components', align: 'center', sortable: false },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px' },
      ];
    },
    targetPackageOptions() {
      const currentId = this.editing ? this.editing.id : null;
      return this.items
        .filter(i => i.id !== currentId)
        .map(i => ({
          title: i['name_' + this.main.lang.short] || i.name_fr || i.name_en || `#${i.id}`,
          value: i.id
        }));
    },
    secondaryHeaders() {
      return [
        { title: this.$t('start_date'), key: 'date_start', align: 'center' },
        { title: this.$t('end_date'), key: 'date_end', align: 'center' },
        { title: this.$t('secondary_packaging'), key: 'breakdown', align: 'center' },
        { title: this.$t('unit_cost_per_package'), key: 'unit_cost', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px' },
      ];
    },
    secondaryStartDateDisplay() {
      if (this.secondaryForm.is_range) {
        if (!this.secondaryDateRangeVC) return '-';
        const d = this.secondaryDateRangeVC.start || this.secondaryDateRangeVC;
        return d ? (typeof d === 'string' ? d.substring(0, 10) : new Date(d).toISOString().substring(0, 10)) : '-';
      } else {
        if (!this.secondarySingleDateVC) return '-';
        const d = this.secondarySingleDateVC;
        return d ? (typeof d === 'string' ? d.substring(0, 10) : new Date(d).toISOString().substring(0, 10)) : '-';
      }
    },
    secondaryEndDateDisplay() {
      if (!this.secondaryForm.is_range) return this.$t('open_ended');
      if (!this.secondaryDateRangeVC || !this.secondaryDateRangeVC.end) return '-';
      const d = this.secondaryDateRangeVC.end;
      return d ? (typeof d === 'string' ? d.substring(0, 10) : new Date(d).toISOString().substring(0, 10)) : '-';
    },
    calculatedUnitCost() {
      if (!this.secondaryForm.components) return 0;
      const total = this.secondaryForm.components.reduce((sum, c) => {
        return sum + (Number(c.qte || 0) * Number(c.price || 0));
      }, 0);
      return Math.round(total * 10000) / 10000;
    },
    filteredItems() {
      let list = this.items.filter(item => Object.entries(this.columnFilters).every(([key, sel]) => {
        if (!sel || !sel.length) return true;
        return sel.includes(String(item[key] ?? ''));
      }));
      if (this.search && this.search.trim()) {
        const q = this.search.toLowerCase().trim();
        list = list.filter(item => {
          return (item.name_fr && item.name_fr.toLowerCase().includes(q)) ||
                 (item.name_en && item.name_en.toLowerCase().includes(q)) ||
                 (item.name_es && item.name_es.toLowerCase().includes(q)) ||
                 (item.name_in_invoice && item.name_in_invoice.toLowerCase().includes(q)) ||
                 (item.size && String(item.size).toLowerCase().includes(q)) ||
                 (item.type_emballage && item.type_emballage.toLowerCase().includes(q));
        });
      }
      return list;
    },
    hasActiveFilters() { return Object.values(this.columnFilters).some(f => f && f.length > 0); },
  },
  mounted() {
    this._isActive = true;
    this.fetchItems();
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || this._wsDirty || hasMissedWsSince(this._lastWsSeq)) {
      this._wsDirty = false;
      this.fetchItems(true);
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
              'info'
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
            action === 'deleted' ? 'error' : 'info'
          );
        }
      }
      if (model === 'PackageSecondaryConfig' && this.selectedPackage) {
        if (isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData)) {
          this.fetchSecondaryRules();
        } else if (action === 'deleted' || Number(recordData?.package_type_id) === Number(this.selectedPackage.id)) {
          const res = patchUnscopedList(this.secondaryRulesList, { action, record_id: recordId, record_data: recordData });
          if (res.needsFullRefresh) {
            this.fetchSecondaryRules();
          }
        }
        if (!isLocal && this._isActive && action && isOtherActor) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          this.triggerSummarySnackbar(
            `${this.$t('secondary_packaging_config')}: ${actionText}`,
            '',
            action === 'deleted' ? 'error' : 'info'
          );
        }
      }
    },
    getColumnOptions(key) { const set = new Set(); this.items.forEach(i => set.add(String(i[key] ?? ''))); return [...set].sort(); },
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
            components: (item.components || []).map(c => ({
              target_package_type_id: c.target_package_type_id,
              multiplier: Number(c.multiplier ?? 1.0)
            }))
          }
        : {
            name_fr: '',
            name_en: '',
            name_es: '',
            name_in_invoice: '',
            size: '',
            description: '',
            type_emballage: '',
            components: []
          };
      this.dialog = true;
    },
    addLinkedPackageComponent() {
      if (!this.form.components) this.form.components = [];
      this.form.components.push({
        target_package_type_id: null,
        multiplier: 1.0000
      });
    },
    removeLinkedPackageComponent(index) {
      if (this.form.components) {
        this.form.components.splice(index, 1);
      }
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

    // Secondary Packaging Configuration Methods
    defaultSecondaryComponents() {
      return [
        { key: 'caisses', name: this.$t('caisses'), unit: 'U', qte: 0, price: 0, is_custom: false },
        { key: 'cellophane', name: this.$t('cellophane'), unit: 'Kg', qte: 0, price: 0, is_custom: false },
        { key: 'plastique', name: this.$t('plastique'), unit: 'Kg', qte: 0, price: 0, is_custom: false },
        { key: 'strapex', name: this.$t('strapex'), unit: 'm', qte: 0, price: 0, is_custom: false },
        { key: 'palletes', name: this.$t('palletes'), unit: 'U', qte: 0, price: 0, is_custom: false },
        { key: 'scotch', name: this.$t('scotch'), unit: 'Rouleau', qte: 0, price: 0, is_custom: false },
      ];
    },
    openSecondaryDialog(pkg) {
      this.selectedPackage = pkg;
      this.secondaryActiveTab = 'config';
      this.resetSecondaryForm();
      this.fetchSecondaryRules();
      this.secondaryDialog = true;
    },
    resetSecondaryForm() {
      this.editingSecondaryRule = null;
      this.secondarySingleDateVC = new Date();
      this.secondaryDateRangeVC = { start: new Date(), end: new Date() };
      this.secondaryForm = {
        is_range: false,
        components: this.defaultSecondaryComponents(),
      };
    },
    addSecondaryComponent() {
      if (!this.secondaryForm.components) this.secondaryForm.components = [];
      this.secondaryForm.components.push({
        key: 'comp_' + Date.now(),
        name: '',
        unit: 'U',
        qte: 0,
        price: 0,
        is_custom: true,
      });
    },
    removeSecondaryComponent(idx) {
      if (this.secondaryForm.components) {
        this.secondaryForm.components.splice(idx, 1);
      }
    },
    async fetchSecondaryRules() {
      if (!this.selectedPackage) return;
      this.loadingSecondaryRules = true;
      try {
        const res = await axios.get('/api/package-secondary-configs', { params: { package_type_id: this.selectedPackage.id } });
        this.secondaryRulesList = res.data.package_secondary_configs || [];
      } catch (e) { console.error(e); }
      this.loadingSecondaryRules = false;
    },
    editSecondaryRule(rule) {
      this.editingSecondaryRule = rule;
      this.secondaryActiveTab = 'config';
      const s = rule.date_start ? new Date(rule.date_start) : new Date();
      const e = rule.date_end ? new Date(rule.date_end) : null;
      this.secondaryForm.is_range = !!rule.date_end;
      if (rule.date_end) {
        this.secondaryDateRangeVC = { start: s, end: e };
      } else {
        this.secondarySingleDateVC = s;
      }
      let comps = rule.resolved_components || rule.components;
      if (!comps || !comps.length) {
        comps = [
          { key: 'caisses', name: this.$t('caisses'), unit: 'U', qte: Number(rule.caisses_qte || 0), price: Number(rule.caisses_price || 0), is_custom: false },
          { key: 'cellophane', name: this.$t('cellophane'), unit: 'Kg', qte: Number(rule.cellophane_qte || 0), price: Number(rule.cellophane_price || 0), is_custom: false },
          { key: 'plastique', name: this.$t('plastique'), unit: 'Kg', qte: Number(rule.plastique_qte || 0), price: Number(rule.plastique_price || 0), is_custom: false },
          { key: 'strapex', name: this.$t('strapex'), unit: 'm', qte: Number(rule.strapex_qte || 0), price: Number(rule.strapex_price || 0), is_custom: false },
          { key: 'palletes', name: this.$t('palletes'), unit: 'U', qte: Number(rule.palletes_qte || 0), price: Number(rule.palletes_price || 0), is_custom: false },
          { key: 'scotch', name: this.$t('scotch'), unit: 'Rouleau', qte: Number(rule.scotch_qte || 0), price: Number(rule.scotch_price || 0), is_custom: false },
        ];
      } else {
        comps = comps.map(c => ({
          key: c.key || ('comp_' + Math.random()),
          name: c.name || '',
          unit: c.unit || 'U',
          qte: Number(c.qte || 0),
          price: Number(c.price || 0),
          is_custom: !!c.is_custom,
        }));
      }
      this.secondaryForm.components = comps;
    },
    async saveSecondaryRule() {
      if (!this.selectedPackage) return;
      this.savingSecondaryRule = true;
      try {
        const startDate = this.secondaryStartDateDisplay;
        const endDate = this.secondaryForm.is_range ? this.secondaryEndDateDisplay : null;

        const payload = {
          package_type_id: this.selectedPackage.id,
          date_start: startDate,
          date_end: endDate,
          components: this.secondaryForm.components || [],
        };

        const wasEditRule = Boolean(this.editingSecondaryRule);
        const res = wasEditRule
          ? await axios.put(`/api/package-secondary-configs/${this.editingSecondaryRule.id}`, payload)
          : await axios.post('/api/package-secondary-configs', payload);
        const recalc = res.data?.recalculation;
        const countInfo = recalc ? ` (${recalc.productions_count} ${this.$t('productions_updated')})` : '';
        this.triggerSummarySnackbar(
          this.$t('secondary_packaging_config') + ': ' + this.$t(wasEditRule ? 'updated' : 'created') + countInfo,
          startDate,
          'success'
        );
        const savedRule = res.data?.package_secondary_config || res.data?.config || res.data?.data;
        if (savedRule && savedRule.id) {
          const wsPayload = { action: wasEditRule ? 'updated' : 'created', record_id: Number(savedRule.id), record_data: savedRule };
          patchUnscopedList(this.secondaryRulesList, wsPayload);
          mitt.emit('model-changed', { model: 'PackageSecondaryConfig', ...wsPayload, _local: true });
        } else {
          await this.fetchSecondaryRules();
        }
        this.resetSecondaryForm();
        this.secondaryActiveTab = 'history';
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || 'Error saving secondary rule', 'error');
      }
      this.savingSecondaryRule = false;
    },
    async deleteSecondaryRule(rule) {
      try {
        const res = await axios.delete(`/api/package-secondary-configs/${rule.id}`);
        const recalc = res.data?.recalculation;
        const countInfo = recalc ? ` (${recalc.productions_count} ${this.$t('productions_updated')})` : '';
        const wsPayload = { action: 'deleted', record_id: Number(rule.id), record_data: null };
        patchUnscopedList(this.secondaryRulesList, wsPayload);
        mitt.emit('model-changed', { model: 'PackageSecondaryConfig', ...wsPayload, _local: true });
        this.triggerSummarySnackbar(this.$t('secondary_packaging_config') + ': ' + this.$t('deleted') + countInfo, '', 'success');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), 'Delete failed', 'error');
      }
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
.param-table :deep(.v-data-table-rows-loading),
.param-table :deep(.v-data-table-rows-loading > td) {
  display: contents !important;
}
.param-table :deep(.app-skeleton-table-row > td) {
  height: var(--v-table-row-height, 44px);
  vertical-align: middle;
}
.param-table :deep(.app-skeleton-table-row:not(:last-child) > td) {
  border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.app-skel-cell :deep(.v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
}
.app-skel-cell :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__text) {
  height: 13px !important;
  border-radius: 6px !important;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
