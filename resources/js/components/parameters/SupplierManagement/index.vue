<template>
  <v-card class="sm-card" elevation="0">
    <!-- Hero Header (Supplier Module Color #E65100) -->
    <div class="sm-hero">
      <div class="sm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="sm-hero-icon">
            <v-icon size="28" color="white">mdi-truck-delivery</v-icon>
          </div>
          <div>
            <div class="sm-hero-title">{{ $t('supplier_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_suppliers_and_plafonds_desc') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <!-- Top Toolbar (Count, Active Filters, & Add) -->
      <div class="param-top-toolbar mb-4">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-chip color="#E65100" variant="tonal" size="small" class="font-weight-bold">
            <v-icon start size="14">mdi-truck-delivery-outline</v-icon>
            {{ filteredItems.length }} {{ $t('records') || 'enregistrements' }}
          </v-chip>
          <v-chip v-if="plafondCount > 0" color="#E65100" variant="outlined" size="small" class="font-weight-bold">
            <v-icon start size="14">mdi-shield-check</v-icon>
            {{ plafondCount }} {{ $t('plafond_active') }}
          </v-chip>
          <v-btn
            v-if="hasActiveColumnFilters"
            variant="tonal"
            color="warning"
            rounded="lg"
            size="small"
            prepend-icon="mdi-filter-off"
            @click="clearAllColumnFilters"
          >
            {{ $t('clear_filters') }}
          </v-btn>
        </div>
        <v-spacer></v-spacer>
        <v-btn
          color="#E65100"
          prepend-icon="mdi-plus"
          rounded="xl"
          variant="flat"
          height="38"
          class="text-white font-weight-bold param-add-btn"
          @click="openDialog(null)"
        >
          {{ $t('add_supplier') }}
        </v-btn>
      </div>

      <!-- Data Table with Column Filters -->
      <v-data-table
        :headers="headers"
        :items="filteredItems"
        :loading="loading ? '#E65100' : false"
        :multi-sort="true"
        density="comfortable"
        class="rounded-xl param-table"
        hover
      >
        <template v-slot:loading>
          <tr v-for="r in 6" :key="'supp-skel-' + r" class="app-skeleton-table-row">
            <td
              v-for="col in headers"
              :key="'supp-c-' + col.key + '-' + r"
              class="pa-3"
              :class="col.align === 'center' ? 'text-center' : 'text-left'"
            >
              <div v-if="col.key === 'name'" class="d-flex align-center ga-2 py-1">
                <v-skeleton-loader type="avatar" width="32" height="32" class="app-skel-cell flex-shrink-0" />
                <div class="d-flex flex-column ga-1">
                  <v-skeleton-loader type="text" :width="r % 2 === 0 ? 128 : 112" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="84" class="app-skel-cell" />
                </div>
              </div>
              <div v-else-if="col.key === 'phone'" class="d-flex flex-column ga-1">
                <v-skeleton-loader type="text" width="104" class="app-skel-cell" />
                <v-skeleton-loader type="text" width="136" class="app-skel-cell" />
              </div>
              <div v-else-if="col.key === 'city'" class="d-flex flex-column ga-1">
                <v-skeleton-loader type="text" width="82" class="app-skel-cell" />
                <v-skeleton-loader type="text" width="122" class="app-skel-cell" />
              </div>
              <div v-else-if="col.key === 'warehouses'" class="d-flex align-center ga-1">
                <v-skeleton-loader type="chip" width="96" class="app-skel-cell" />
                <v-skeleton-loader type="chip" width="80" class="app-skel-cell" />
              </div>
              <div v-else-if="col.key === 'bank_rib'" class="d-flex flex-column ga-1 py-1">
                <v-skeleton-loader type="text" width="110" class="app-skel-cell" />
                <v-skeleton-loader type="chip" width="115" class="app-skel-cell" />
              </div>
              <v-skeleton-loader
                v-else-if="col.key === 'payment_delay_days'"
                type="chip"
                width="86"
                class="app-skel-cell mx-auto"
              />
              <div v-else-if="col.key === 'plafond'" class="d-flex flex-column align-center ga-1 py-1">
                <v-skeleton-loader type="chip" width="104" class="app-skel-cell" />
                <v-skeleton-loader type="chip" width="82" class="app-skel-cell" />
              </div>
              <v-skeleton-loader
                v-else-if="col.key === 'active_status'"
                type="chip"
                width="76"
                class="app-skel-cell mx-auto"
              />
              <div v-else-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                <v-skeleton-loader v-for="a in 3" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
              </div>
              <v-skeleton-loader
                v-else
                type="text"
                width="95"
                class="app-skel-cell"
              />
            </td>
          </tr>
        </template>
        <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
          <tr>
            <th v-for="col in columns" :key="col.key" class="param-th">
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
            <th v-for="col in columns" :key="col.key + '-f'" class="param-filter-th">
              <v-autocomplete
                v-if="col.key !== 'actions'"
                v-model="columnFilters[col.key]"
                :items="getColumnOptions(col.key)"
                density="compact"
                variant="outlined"
                color="#E65100"
                class="param-filter-input"
                hide-details
                clearable
                multiple
                chips
                closable-chips
                :placeholder="$t('filter')"
              >
                <template #chip="{ item, props }">
                  <v-chip v-bind="props" size="x-small" color="#E65100" variant="tonal" closable>
                    {{ item.title }}
                  </v-chip>
                </template>
              </v-autocomplete>
            </th>
          </tr>
        </template>

        <!-- Name column -->
        <template v-slot:[`item.name`]="{ item }">
          <div class="d-flex align-center ga-2 py-1">
            <v-avatar size="32" color="rgba(230, 81, 0, 0.12)">
              <v-icon size="18" color="#E65100">mdi-truck-outline</v-icon>
            </v-avatar>
            <div>
              <div class="font-weight-bold text-body-2">{{ item.name }}</div>
              <div v-if="item.ice" class="text-caption text-medium-emphasis">
                ICE: <strong>{{ item.ice }}</strong>
              </div>
            </div>
          </div>
        </template>

        <!-- Contact (Phone / Email) -->
        <template v-slot:[`item.phone`]="{ item }">
          <div>
            <div v-if="item.phone" class="d-flex align-center ga-1 text-caption">
              <v-icon size="13" color="#E65100">mdi-phone</v-icon>
              <span>{{ item.phone }}</span>
            </div>
            <div v-if="item.email" class="d-flex align-center ga-1 text-caption text-medium-emphasis">
              <v-icon size="13">mdi-email-outline</v-icon>
              <span>{{ item.email }}</span>
            </div>
            <span v-if="!item.phone && !item.email" class="text-caption text-medium-emphasis">-</span>
          </div>
        </template>

        <!-- City / Address -->
        <template v-slot:[`item.city`]="{ item }">
          <div>
            <span v-if="item.city" class="font-weight-medium">{{ item.city }}</span>
            <span v-else class="text-medium-emphasis">-</span>
            <div v-if="item.address" class="text-caption text-medium-emphasis text-truncate" style="max-width: 160px;">
              {{ item.address }}
            </div>
          </div>
        </template>

        <!-- Linked Storage Chambers -->
        <template v-slot:[`item.warehouses`]="{ item }">
          <div v-if="getPartnerWarehouses(item).length > 0" class="d-flex flex-wrap ga-1 py-1">
            <v-tooltip
              v-for="wh in getPartnerWarehouses(item)"
              :key="'sup-wh-' + wh.id"
              :text="$t('rename_chamber')"
              location="top"
            >
              <template #activator="{ props }">
                <v-chip
                  v-bind="props"
                  size="x-small"
                  color="#E65100"
                  variant="tonal"
                  class="font-weight-bold cursor-pointer"
                  @click.stop="openDialog(item, { focusChambers: true })"
                >
                  <v-icon start size="11">mdi-snowflake</v-icon>
                  <span>{{ wh.name }}</span>
                  <v-icon v-if="wh.has_sejour" end size="10" color="warning">mdi-calendar-clock</v-icon>
                </v-chip>
              </template>
            </v-tooltip>
          </div>
          <v-chip
            v-else
            size="x-small"
            variant="tonal"
            color="grey"
            class="font-weight-medium cursor-pointer"
            @click.stop="openDialog(item, { focusChambers: true })"
          >
            <v-icon start size="11">mdi-warehouse</v-icon>
            {{ $t('no_linked_chambers') }}
          </v-chip>
        </template>

        <!-- Bank / RIB Identity -->
        <template v-slot:[`item.bank_rib`]="{ item }">
          <div v-if="item.rib || item.bank_name || item.iban || item.bank_agency" class="d-flex flex-column ga-1 py-1">
            <div v-if="item.bank_name || item.bank_agency" class="d-flex align-center ga-1 text-caption">
              <v-icon size="13" color="#E65100">mdi-bank-outline</v-icon>
              <span class="font-weight-bold text-truncate" style="max-width: 160px;">{{ item.bank_name || '-' }}</span>
              <span v-if="item.bank_agency" class="text-medium-emphasis text-truncate" style="max-width: 100px;">({{ item.bank_agency }})</span>
            </div>
            <div v-if="item.rib" class="d-flex align-center ga-1">
              <v-tooltip :text="$t('copy_rib')" location="top">
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#E65100"
                    variant="tonal"
                    class="font-weight-bold font-monospace cursor-pointer"
                    @click.stop="copyToClipboard(item.rib, $t('rib'))"
                  >
                    <span class="rib-chip-text">{{ formatRib(item.rib) }}</span>
                    <v-icon end size="11">mdi-content-copy</v-icon>
                  </v-chip>
                </template>
              </v-tooltip>
            </div>
            <div v-else-if="item.iban" class="d-flex align-center ga-1">
              <v-tooltip :text="$t('copy_reference')" location="top">
                <template #activator="{ props }">
                  <v-chip
                    v-bind="props"
                    size="x-small"
                    color="#E65100"
                    variant="tonal"
                    class="font-weight-bold font-monospace cursor-pointer"
                    @click.stop="copyToClipboard(item.iban, $t('iban'))"
                  >
                    <span>{{ item.iban }}</span>
                    <v-icon end size="11">mdi-content-copy</v-icon>
                  </v-chip>
                </template>
              </v-tooltip>
            </div>
            <div v-else class="d-flex align-center">
              <v-chip size="x-small" variant="tonal" color="warning" class="font-weight-medium">
                <v-icon start size="11">mdi-alert-circle-outline</v-icon>
                {{ $t('rib_missing') }}
              </v-chip>
            </div>
          </div>
          <v-chip
            v-else
            size="x-small"
            variant="tonal"
            color="warning"
            class="font-weight-medium cursor-pointer"
            @click="openDialog(item)"
          >
            <v-icon start size="11">mdi-bank-off-outline</v-icon>
            {{ $t('rib_missing') }}
          </v-chip>
        </template>

        <!-- Payment Delay -->
        <template v-slot:[`item.payment_delay_days`]="{ item }">
          <v-chip
            v-if="item.payment_delay_days === 0 || item.payment_delay_days === '0'"
            size="x-small"
            color="success"
            variant="tonal"
            class="font-weight-bold"
          >
            <v-icon start size="11">mdi-cash-fast</v-icon>
            {{ $t('immediate') }}
          </v-chip>
          <v-chip
            v-else-if="item.payment_delay_days !== null && item.payment_delay_days !== undefined && Number(item.payment_delay_days) > 0"
            size="x-small"
            color="#E65100"
            variant="tonal"
            class="font-weight-bold fnm-currency-num"
          >
            <v-icon start size="11">mdi-calendar-clock-outline</v-icon>
            {{ $t('delay_days_short', { days: item.payment_delay_days }) }}
          </v-chip>
          <span v-else class="text-caption text-medium-emphasis">-</span>
        </template>

        <!-- Plafond Configuration Status -->
        <template v-slot:[`item.plafond`]="{ item }">
          <div v-if="item.enable_plafond" class="d-flex flex-column ga-1 py-1">
            <div class="d-flex align-center ga-1">
              <v-chip size="x-small" color="#E65100" variant="flat" class="font-weight-bold text-white">
                <v-icon start size="11">mdi-cash-lock</v-icon>
                {{ formatCurrency(item.plafond_amount) }}
              </v-chip>
              <v-chip size="x-small" variant="tonal" :color="item.plafond_mode === 'yearly' ? 'purple' : 'orange'">
                {{ item.plafond_mode === 'yearly' ? $t('yearly') : $t('monthly') }}
              </v-chip>
            </div>
            <div>
              <v-chip
                size="x-small"
                variant="outlined"
                :color="item.block_on_plafond ? 'error' : 'warning'"
                class="font-weight-bold"
              >
                <v-icon start size="11">{{ item.block_on_plafond ? 'mdi-cancel' : 'mdi-alert' }}</v-icon>
                {{ item.block_on_plafond ? $t('blocking') : $t('warning_only') }}
              </v-chip>
            </div>
          </div>
          <v-chip v-else size="x-small" variant="tonal" color="grey">
            {{ $t('disabled') }}
          </v-chip>
        </template>

        <!-- Active Status -->
        <template v-slot:[`item.active_status`]="{ item }">
          <v-chip
            size="x-small"
            :color="item.active_status !== false ? 'success' : 'grey'"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ item.active_status !== false ? $t('active') : $t('inactive') }}
          </v-chip>
        </template>

        <!-- Actions -->
        <template v-slot:[`item.actions`]="{ item }">
          <div class="param-actions-cell d-flex align-center justify-center ga-1">
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#E65100" class="param-action-btn" @click="openDialog(item)">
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
            <FileContextMenu
              :sections="getSupplierMenuSections(item)"
              btn-color="#E65100"
              btn-size="28"
              :icon-size="15"
            />
          </div>
        </template>
      </v-data-table>
    </v-card-text>

    <!-- Edit/Add Dialog -->
    <v-dialog v-model="dialog" max-width="760" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <!-- Dialog Header -->
        <div class="param-dialog-header" style="background: linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%);">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(255,255,255,0.2); color: #fff;">
                <v-icon size="24">{{ editing ? 'mdi-pencil-box-outline' : 'mdi-truck-plus-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title text-h6 font-weight-bold">{{ editing ? $t('edit_supplier') : $t('add_supplier') }}</div>
                <div class="param-dialog-subtitle text-caption" style="opacity:.8">{{ $t('manage_supplier_info_and_plafond') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="dialog = false" />
          </div>
        </div>

        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <v-form ref="formRef" @submit.prevent="save">
            <!-- Section 1: General Supplier Information -->
            <div class="text-subtitle-2 font-weight-bold text-supplier mb-3 d-flex align-center ga-2">
              <v-icon size="18" color="#E65100">mdi-information-outline</v-icon>
              <span>{{ $t('general_information') }}</span>
            </div>

            <v-row dense>
              <!-- Name (Required) -->
              <v-col cols="12" sm="8">
                <v-text-field
                  v-model="form.name"
                  :label="$t('supplier_name') + ' *'"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-account"
                  :rules="[v => !!v || $t('is_required', { type: $t('name') })]"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- ICE -->
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.ice"
                  :label="$t('ice')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-card-account-details-outline"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- Phone -->
              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.phone"
                  :label="$t('phone')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-phone"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- Email -->
              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.email"
                  :label="$t('email')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-email-outline"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- Address -->
              <v-col cols="12" sm="8">
                <v-text-field
                  v-model="form.address"
                  :label="$t('address')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-map-marker-outline"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- City -->
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.city"
                  :label="$t('city')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-city"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- Country -->
              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.country"
                  :label="$t('country')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-earth"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- Website -->
              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.website"
                  :label="$t('website')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#E65100"
                  prepend-inner-icon="mdi-web"
                  hide-details="auto"
                  class="mb-3"
                ></v-text-field>
              </v-col>

              <!-- Description -->
              <v-col cols="12">
                <v-textarea
                  v-model="form.description"
                  :label="$t('description')"
                  variant="outlined"
                  density="compact"
                  rounded
                  rows="2"
                  color="#E65100"
                  prepend-inner-icon="mdi-text"
                  hide-details="auto"
                  class="mb-3"
                ></v-textarea>
              </v-col>

              <!-- Active Status Switch -->
              <v-col cols="12">
                <v-switch
                  v-model="form.active_status"
                  :label="$t('active_status')"
                  color="#E65100"
                  hide-details
                  density="compact"
                ></v-switch>
              </v-col>
            </v-row>

            <v-divider class="my-4" color="#E65100" style="opacity: 0.2;"></v-divider>

            <!-- Section 1B: Storage Chambers (Create Mode vs Edit Mode) -->
            <div ref="chambersSectionRef" class="pa-4 rounded-xl border mb-4" style="background: rgba(230, 81, 0, 0.04); border-color: rgba(230, 81, 0, 0.25) !important;">
              <!-- CREATE MODE: Create Storage Chamber Toggle & Setup -->
              <template v-if="!editing">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="22" color="#E65100">mdi-warehouse</v-icon>
                    <div>
                      <span class="text-subtitle-2 font-weight-bold text-supplier">{{ $t('create_storage_chamber') }}</span>
                      <div class="text-caption text-medium-emphasis">{{ $t('create_chamber_hint') }}</div>
                    </div>
                  </div>
                  <v-switch
                    v-model="form.create_chamber"
                    :label="$t('create_chamber_with_supplier_name')"
                    color="#E65100"
                    hide-details
                    density="compact"
                    @update:model-value="onToggleCreateChamber"
                  ></v-switch>
                </div>

                <v-expand-transition>
                  <div v-show="form.create_chamber" class="pt-3 mt-3 border-t" style="border-color: rgba(230, 81, 0, 0.15) !important;">
                    <v-row dense align="center">
                      <v-col cols="12" sm="6">
                        <v-text-field
                          v-model="form.chamber_name"
                          :label="$t('chamber_name') + ' *'"
                          :placeholder="form.name || $t('chamber_name')"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          color="#E65100"
                          prepend-inner-icon="mdi-snowflake"
                          :rules="form.create_chamber ? [v => !!(v && String(v).trim()) || $t('is_required', { type: $t('chamber_name') })] : []"
                          hide-details="auto"
                          class="mb-2"
                          @update:model-value="onChamberNameInput"
                        >
                          <template v-if="form.name && form.chamber_name !== form.name" #append-inner>
                            <v-tooltip :text="$t('use_partner_name')" location="top">
                              <template #activator="{ props }">
                                <v-btn
                                  v-bind="props"
                                  icon="mdi-account-arrow-left-outline"
                                  size="x-small"
                                  variant="text"
                                  color="#E65100"
                                  @click.stop="resetChamberNameToPartner"
                                ></v-btn>
                              </template>
                            </v-tooltip>
                          </template>
                        </v-text-field>
                      </v-col>
                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="form.chamber_category_id"
                          :items="warehouseCategories"
                          item-title="name"
                          item-value="id"
                          :label="$t('chamber_category')"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          color="#E65100"
                          prepend-inner-icon="mdi-tag-outline"
                          :loading="warehouseStore.categoriesLoading"
                          hide-details="auto"
                          class="mb-2"
                        ></v-autocomplete>
                      </v-col>
                      <v-col cols="12">
                        <div class="d-flex align-center justify-space-between pa-2 px-3 rounded-lg border bg-surface">
                          <div>
                            <div class="text-body-2 font-weight-bold d-flex align-center ga-1">
                              <v-icon size="16" color="warning">mdi-calendar-clock</v-icon>
                              <span>{{ $t('chamber_has_sejour') }}</span>
                            </div>
                            <div class="text-caption text-medium-emphasis">{{ $t('sejour_applies_to_all_regimes_hint') }}</div>
                          </div>
                          <v-switch
                            v-model="form.chamber_has_sejour"
                            color="warning"
                            hide-details
                            density="compact"
                          ></v-switch>
                        </div>
                      </v-col>
                      <v-col v-if="chamberNameDuplicateWarning" cols="12" class="mt-2">
                        <v-alert density="compact" variant="tonal" color="warning" class="rounded-lg text-caption" icon="mdi-alert-outline">
                          {{ chamberNameDuplicateWarning }}
                        </v-alert>
                      </v-col>
                    </v-row>
                  </div>
                </v-expand-transition>
              </template>

              <!-- EDIT MODE: Manage Existing Linked Chambers & Add New Chambers -->
              <template v-else>
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="22" color="#E65100">mdi-warehouse</v-icon>
                    <div>
                      <div class="d-flex align-center ga-2">
                        <span class="text-subtitle-2 font-weight-bold text-supplier">{{ $t('linked_chambers') }}</span>
                        <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold fnm-currency-num">
                          {{ editableChambers.length }}
                        </v-chip>
                      </div>
                      <div class="text-caption text-medium-emphasis">{{ $t('create_chamber_hint') }}</div>
                    </div>
                  </div>
                  <v-btn
                    size="small"
                    color="#E65100"
                    variant="tonal"
                    rounded="lg"
                    :prepend-icon="showAddChamberForm ? 'mdi-close' : 'mdi-plus'"
                    class="font-weight-bold"
                    @click="toggleAddChamberForm"
                  >
                    {{ showAddChamberForm ? $t('cancel') : $t('add_linked_chamber') }}
                  </v-btn>
                </div>

                <!-- Existing Linked Chambers List -->
                <div v-if="editableChambers.length > 0" class="d-flex flex-column ga-2 mb-2">
                  <div
                    v-for="ch in editableChambers"
                    :key="'edit-sup-ch-' + ch.id"
                    class="pa-3 rounded-lg border bg-surface"
                  >
                    <v-row dense align="center">
                      <v-col cols="12" sm="5">
                        <v-text-field
                          v-model="ch.name"
                          :label="$t('chamber_name')"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          color="#E65100"
                          prepend-inner-icon="mdi-snowflake"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="12" sm="4">
                        <v-autocomplete
                          v-model="ch.warehouse_category_id"
                          :items="warehouseCategories"
                          item-title="name"
                          item-value="id"
                          :label="$t('chamber_category')"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          color="#E65100"
                          prepend-inner-icon="mdi-tag-outline"
                          hide-details="auto"
                        ></v-autocomplete>
                      </v-col>
                      <v-col cols="8" sm="2">
                        <v-switch
                          v-model="ch.has_sejour"
                          :label="$t('sejour')"
                          color="warning"
                          density="compact"
                          hide-details
                        ></v-switch>
                      </v-col>
                      <v-col cols="4" sm="1" class="d-flex justify-end">
                        <v-tooltip :text="$t('rename_chamber')" location="top">
                          <template #activator="{ props }">
                            <v-btn
                              v-bind="props"
                              icon="mdi-content-save-outline"
                              size="small"
                              :variant="isChamberDirty(ch) ? 'flat' : 'tonal'"
                              color="#E65100"
                              :class="{ 'text-white': isChamberDirty(ch) }"
                              :disabled="!isChamberDirty(ch) || !(ch.name && String(ch.name).trim())"
                              :loading="ch.saving"
                              @click="saveLinkedChamber(ch)"
                            ></v-btn>
                          </template>
                        </v-tooltip>
                      </v-col>
                    </v-row>
                    <div class="d-flex align-center ga-2 mt-1 flex-wrap">
                      <v-chip size="x-small" color="#E65100" variant="tonal">
                        {{ $t('third_party_stock') }}
                      </v-chip>
                      <v-chip v-if="Number(ch.total_weight || 0) > 0" size="x-small" color="success" variant="tonal" class="fnm-currency-num">
                        {{ main.formatDisplayNumber(ch.total_weight) }} Kg
                      </v-chip>
                    </div>
                  </div>
                </div>
                <v-alert
                  v-else
                  density="compact"
                  variant="tonal"
                  color="#E65100"
                  class="rounded-lg text-caption mb-2"
                  icon="mdi-warehouse"
                >
                  {{ $t('no_linked_chambers') }}
                </v-alert>

                <!-- Add Another Chamber Inline Form -->
                <v-expand-transition>
                  <div v-show="showAddChamberForm" class="pa-3 rounded-lg border bg-surface mt-2">
                    <div class="text-caption font-weight-bold text-supplier mb-2 d-flex align-center ga-1">
                      <v-icon size="15" color="#E65100">mdi-plus-circle-outline</v-icon>
                      <span>{{ $t('add_linked_chamber') }}</span>
                    </div>
                    <v-row dense align="center">
                      <v-col cols="12" sm="5">
                        <v-text-field
                          v-model="newChamberForm.name"
                          :label="$t('chamber_name') + ' *'"
                          :placeholder="(form.name || '') + ' - 2'"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          color="#E65100"
                          prepend-inner-icon="mdi-snowflake"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="12" sm="4">
                        <v-autocomplete
                          v-model="newChamberForm.warehouse_category_id"
                          :items="warehouseCategories"
                          item-title="name"
                          item-value="id"
                          :label="$t('chamber_category')"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          color="#E65100"
                          prepend-inner-icon="mdi-tag-outline"
                          hide-details="auto"
                        ></v-autocomplete>
                      </v-col>
                      <v-col cols="12" sm="3">
                        <div class="d-flex align-center justify-space-between ga-2">
                          <v-switch
                            v-model="newChamberForm.has_sejour"
                            :label="$t('sejour')"
                            color="warning"
                            density="compact"
                            hide-details
                          ></v-switch>
                          <v-btn
                            color="#E65100"
                            variant="flat"
                            rounded="lg"
                            size="small"
                            class="text-white font-weight-bold"
                            :loading="addingChamber"
                            :disabled="!(newChamberForm.name && newChamberForm.name.trim())"
                            prepend-icon="mdi-plus"
                            @click="addLinkedChamber"
                          >
                            {{ $t('add_chamber') }}
                          </v-btn>
                        </div>
                      </v-col>
                    </v-row>
                  </div>
                </v-expand-transition>
              </template>
            </div>

            <!-- Section 2: Banking / RIB Identity Statement -->
            <div class="pa-4 rounded-xl border mb-4" style="background: rgba(230, 81, 0, 0.04); border-color: rgba(230, 81, 0, 0.2) !important;">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <v-icon size="22" color="#E65100">mdi-bank-outline</v-icon>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold text-supplier">{{ $t('banking_rib_statement') }}</span>
                    <div class="text-caption text-medium-emphasis">{{ $t('banking_rib_statement_desc') }}</div>
                  </div>
                </div>
                <v-chip
                  size="x-small"
                  :color="ribDigitCount === 24 ? 'success' : (form.rib ? '#E65100' : 'grey')"
                  variant="tonal"
                  class="font-weight-bold fnm-currency-num"
                >
                  <v-icon start size="12">{{ ribDigitCount === 24 ? 'mdi-check-decagram' : 'mdi-numeric' }}</v-icon>
                  {{ form.rib ? `${ribDigitCount}/24 ${$t('digits')}` : $t('rib_24_digits_short') }}
                </v-chip>
              </div>

              <v-row dense>
                <!-- Bank Name Combobox -->
                <v-col cols="12" sm="6">
                  <v-combobox
                    v-model="form.bank_name"
                    :items="bankNameOptions"
                    :label="$t('bank_name')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-bank-outline"
                    :loading="bankNameStore.loading"
                    hide-details="auto"
                    class="mb-3"
                  ></v-combobox>
                </v-col>

                <!-- Bank Agency -->
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="form.bank_agency"
                    :label="$t('bank_agency')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-source-branch"
                    hide-details="auto"
                    class="mb-3"
                  ></v-text-field>
                </v-col>

                <!-- Bank Account Holder -->
                <v-col cols="12">
                  <v-text-field
                    v-model="form.bank_account_holder"
                    :label="$t('bank_account_holder')"
                    :placeholder="form.name || ''"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-account-card-outline"
                    hide-details="auto"
                    class="mb-3"
                  >
                    <template v-if="!form.bank_account_holder && form.name" #append-inner>
                      <v-tooltip :text="$t('use_partner_name')" location="top">
                        <template #activator="{ props }">
                          <v-btn
                            v-bind="props"
                            icon="mdi-account-arrow-left-outline"
                            size="x-small"
                            variant="text"
                            color="#E65100"
                            @click.stop="form.bank_account_holder = form.name"
                          ></v-btn>
                        </template>
                      </v-tooltip>
                    </template>
                  </v-text-field>
                </v-col>

                <!-- RIB (24 digits hint + quick copy) -->
                <v-col cols="12">
                  <v-text-field
                    v-model="form.rib"
                    :label="$t('rib_label')"
                    :hint="$t('rib_24_digits_hint')"
                    persistent-hint
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-credit-card-outline"
                    hide-details="auto"
                    class="mb-3"
                  >
                    <template #append-inner>
                      <div class="d-flex align-center ga-1">
                        <v-chip
                          v-if="form.rib"
                          size="x-small"
                          :color="ribDigitCount === 24 ? 'success' : '#E65100'"
                          variant="tonal"
                          class="font-weight-bold fnm-currency-num"
                        >
                          {{ ribDigitCount }}/24
                        </v-chip>
                        <v-tooltip v-if="form.rib" :text="$t('copy_rib')" location="top">
                          <template #activator="{ props }">
                            <v-btn
                              v-bind="props"
                              icon="mdi-content-copy"
                              size="x-small"
                              variant="text"
                              color="#E65100"
                              @click.stop="copyToClipboard(form.rib, $t('rib'))"
                            ></v-btn>
                          </template>
                        </v-tooltip>
                      </div>
                    </template>
                  </v-text-field>
                </v-col>

                <!-- IBAN -->
                <v-col cols="12" sm="7">
                  <v-text-field
                    v-model="form.iban"
                    :label="$t('iban')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-earth"
                    hide-details="auto"
                    class="mb-2"
                  ></v-text-field>
                </v-col>

                <!-- SWIFT / BIC -->
                <v-col cols="12" sm="5">
                  <v-text-field
                    v-model="form.swift_code"
                    :label="$t('swift_code')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-bank-transfer"
                    hide-details="auto"
                    class="mb-2"
                  ></v-text-field>
                </v-col>
              </v-row>
            </div>

            <!-- Section 3: Payment Delay / Conditions de règlement -->
            <div class="pa-4 rounded-xl border mb-4" style="background: rgba(230, 81, 0, 0.04); border-color: rgba(230, 81, 0, 0.2) !important;">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <v-icon size="22" color="#E65100">mdi-calendar-clock-outline</v-icon>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold text-supplier">{{ $t('payment_delay_terms') }}</span>
                    <div class="text-caption text-medium-emphasis">{{ $t('payment_delay_terms_desc') }}</div>
                  </div>
                </div>
                <v-chip
                  size="x-small"
                  :color="parsedPaymentDelay === 0 ? 'success' : (parsedPaymentDelay !== null ? '#E65100' : 'grey')"
                  variant="tonal"
                  class="font-weight-bold fnm-currency-num"
                >
                  {{ parsedPaymentDelay === 0 ? $t('immediate') : (parsedPaymentDelay !== null ? $t('delay_days_short', { days: parsedPaymentDelay }) : $t('not_configured')) }}
                </v-chip>
              </div>

              <v-row dense align="center">
                <v-col cols="12" sm="5">
                  <v-text-field
                    v-model="form.payment_delay_days"
                    :label="$t('payment_delay_days')"
                    type="number"
                    min="0"
                    step="1"
                    :suffix="$t('days_unit')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    prepend-inner-icon="mdi-clock-outline"
                    :rules="paymentDelayRules"
                    hide-details="auto"
                    class="mb-2"
                  ></v-text-field>
                </v-col>
                <v-col cols="12" sm="7">
                  <div class="d-flex align-center flex-wrap ga-1 mb-2 pl-sm-2">
                    <span class="text-caption text-medium-emphasis mr-1">{{ $t('payment_delay_presets') }}:</span>
                    <v-chip
                      v-for="preset in paymentDelayPresets"
                      :key="'sup-delay-' + preset"
                      size="small"
                      :color="parsedPaymentDelay === preset ? '#E65100' : '#E65100'"
                      :variant="parsedPaymentDelay === preset ? 'flat' : 'tonal'"
                      :class="['font-weight-bold cursor-pointer', { 'text-white': parsedPaymentDelay === preset }]"
                      @click="toggleDelayPreset(preset)"
                    >
                      {{ preset === 0 ? $t('immediate_0d') : $t('delay_days_short', { days: preset }) }}
                    </v-chip>
                  </div>
                </v-col>
                <v-col cols="12">
                  <v-alert
                    density="compact"
                    variant="tonal"
                    color="#E65100"
                    class="rounded-lg text-caption"
                    icon="mdi-calendar-check-outline"
                  >
                    <span v-if="parsedPaymentDelay !== null">
                      {{ $t('payment_delay_preview_configured', { days: parsedPaymentDelay, sample_date: previewDueDateSample }) }}
                    </span>
                    <span v-else>
                      {{ $t('payment_delay_preview_none') }}
                    </span>
                  </v-alert>
                </v-col>
              </v-row>
            </div>

            <!-- Section 4: Plafond Configuration (Supplier Debt Limit) -->
            <div class="pa-4 rounded-xl border mb-2" style="background: rgba(230, 81, 0, 0.04); border-color: rgba(230, 81, 0, 0.2) !important;">
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center ga-2">
                  <v-icon size="22" color="#E65100">mdi-shield-lock-outline</v-icon>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold text-supplier">{{ $t('supplier_debt_plafond_configuration') }}</span>
                    <div class="text-caption text-medium-emphasis">{{ $t('supplier_debt_plafond_subtitle') }}</div>
                  </div>
                </div>
                <v-switch
                  v-model="form.enable_plafond"
                  color="#E65100"
                  hide-details
                  density="compact"
                ></v-switch>
              </div>

              <!-- Expanded Plafond Fields -->
              <v-expand-transition>
                <div v-show="form.enable_plafond" class="pt-2">
                  <v-row dense>
                    <!-- Plafond Amount -->
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model.number="form.plafond_amount"
                        :label="$t('max_plafond_amount') + ' (' + (main.currency || 'MAD') + ') *'"
                        type="number"
                        min="0"
                        step="100"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        prepend-inner-icon="mdi-cash-multiple"
                        :rules="form.enable_plafond ? [v => (v !== null && v !== undefined && v !== '') || $t('is_required', { type: $t('amount') }), v => Number(v) > 0 || $t('must_be_positive')] : []"
                        hide-details="auto"
                        class="mb-3"
                      ></v-text-field>
                    </v-col>

                    <!-- Plafond Mode: Monthly vs Yearly -->
                    <v-col cols="12" sm="6">
                      <v-select
                        v-model="form.plafond_mode"
                        :items="plafondModeOptions"
                        :label="$t('calculation_mode')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#E65100"
                        prepend-inner-icon="mdi-calendar-repeat"
                        hide-details="auto"
                        class="mb-3"
                      ></v-select>
                    </v-col>

                    <!-- Block On Plafond Switch -->
                    <v-col cols="12">
                      <div class="d-flex align-center justify-space-between pa-3 rounded-lg border bg-surface mt-1">
                        <div>
                          <div class="font-weight-bold text-body-2 d-flex align-center ga-1">
                            <v-icon size="16" :color="form.block_on_plafond ? 'error' : '#E65100'">
                              {{ form.block_on_plafond ? 'mdi-lock-alert' : 'mdi-bell-alert-outline' }}
                            </v-icon>
                            <span>{{ $t('block_on_plafond') }}</span>
                          </div>
                          <div class="text-caption text-medium-emphasis">
                            {{ form.block_on_plafond ? $t('block_on_supplier_plafond_active_desc') : $t('block_on_supplier_plafond_warning_desc') }}
                          </div>
                        </div>
                        <v-switch
                          v-model="form.block_on_plafond"
                          :color="form.block_on_plafond ? 'error' : '#E65100'"
                          hide-details
                          density="compact"
                        ></v-switch>
                      </div>
                    </v-col>

                    <!-- Contextual Explanation Alert -->
                    <v-col cols="12" class="mt-2">
                      <v-alert
                        density="compact"
                        variant="tonal"
                        color="#E65100"
                        class="rounded-lg text-caption"
                        icon="mdi-information"
                      >
                        <span v-if="form.plafond_mode === 'monthly'">
                          {{ $t('supplier_monthly_plafond_rule_hint') }}
                        </span>
                        <span v-else>
                          {{ $t('supplier_yearly_plafond_rule_hint') }}
                        </span>
                      </v-alert>
                    </v-col>
                  </v-row>
                </div>
              </v-expand-transition>
            </div>
          </v-form>
        </v-card-text>

        <!-- Dialog Actions -->
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4" @click="dialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn
            color="#E65100"
            variant="flat"
            rounded="lg"
            class="px-5 text-white font-weight-bold"
            @click="save"
            :loading="saving"
            :disabled="!form.name"
            prepend-icon="mdi-content-save"
          >
            {{ $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(244, 67, 54, 0.12); color: #f44336; width: 56px; height: 56px;">
            <v-icon size="32">mdi-alert-circle-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('confirm_delete_supplier_message') }}
          </div>
          <div v-if="deleteTarget" class="pa-3 rounded-lg text-left" style="background: rgba(244,67,54,.06); border: 1px solid rgba(244, 67, 54, 0.15);">
            <div class="font-weight-bold">{{ deleteTarget.name }}</div>
            <div v-if="deleteTarget.usage_count > 0" class="text-caption text-error mt-1">
              <v-icon size="14">mdi-alert</v-icon>
              {{ deleteTarget.usage_count }} {{ $t('associated_vouchers_exist') }}
            </div>
          </div>
        </div>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" rounded="lg" color="grey" class="px-4" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="error" variant="flat" rounded="lg" class="px-5 font-weight-bold" @click="executeDelete" :loading="deleting" prepend-icon="mdi-delete">{{ $t('delete') }}</v-btn>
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
      max-width="420"
      @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#E65100" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.color || '#E65100'" class="mr-2">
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
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplier } from '@/stores/Supplier';
import { useWarehouse } from '@/stores/Warehouse';
import { useBankName } from '@/stores/BankName';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'SupplierManagement',
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      loading: false,
      dialog: false,
      editing: null,
      saving: false,
      deleteDialog: false,
      deleteTarget: null,
      deleting: false,
      columnFilters: {},
      paymentDelayPresets: [0, 15, 30, 45, 60, 90],
      chamberNameManuallyEdited: false,
      editableChambers: [],
      showAddChamberForm: false,
      addingChamber: false,
      newChamberForm: {
        name: '',
        warehouse_category_id: null,
        has_sejour: true,
      },
      form: {
        name: '',
        ice: '',
        phone: '',
        email: '',
        address: '',
        city: '',
        country: '',
        website: '',
        description: '',
        active_status: true,
        create_chamber: false,
        chamber_name: '',
        chamber_category_id: null,
        chamber_has_sejour: true,
        bank_name: '',
        bank_agency: '',
        bank_account_holder: '',
        rib: '',
        iban: '',
        swift_code: '',
        payment_delay_days: null,
        enable_plafond: false,
        plafond_amount: null,
        block_on_plafond: false,
        plafond_mode: 'monthly',
        plafond_blocking_scope: 'past_unpaid',
      },
      summarySnackbar: { show: false, title: '', detail: '', color: '#E65100' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  watch: {
    'form.name'(newVal) {
      if (!this.editing && !this.chamberNameManuallyEdited) {
        this.form.chamber_name = newVal || '';
      }
    },
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    supplierStore() { return useSupplier(); },
    warehouseStore() { return useWarehouse(); },
    bankNameStore() { return useBankName(); },
    items() { return this.supplierStore.list || []; },
    warehouseCategories() {
      if (Array.isArray(this.auth?.warehouse_categories) && this.auth.warehouse_categories.length > 0) {
        return this.auth.warehouse_categories;
      }
      return this.warehouseStore.categories || [];
    },
    chamberNameDuplicateWarning() {
      if (this.editing || !this.form.create_chamber) return '';
      const candidate = String(this.form.chamber_name || '').trim().toLowerCase();
      if (!candidate) return '';
      const exists = (this.warehouseStore.list || []).find(w => String(w.name || '').trim().toLowerCase() === candidate);
      return exists ? `${this.$t('name_already_exists')}: ${exists.name}` : '';
    },
    bankNameOptions() {
      return (this.bankNameStore.list || []).map(b => b.name).filter(Boolean);
    },
    ribDigitCount() {
      return String(this.form.rib || '').replace(/\s+/g, '').replace(/[^0-9]/g, '').length;
    },
    parsedPaymentDelay() {
      const raw = this.form.payment_delay_days;
      if (raw === null || raw === undefined || raw === '') return null;
      const n = Number(raw);
      return Number.isFinite(n) && n >= 0 ? Math.floor(n) : null;
    },
    previewDueDateSample() {
      const days = this.parsedPaymentDelay ?? 0;
      const d = new Date();
      d.setDate(d.getDate() + days);
      return this.main.formateDate(d);
    },
    paymentDelayRules() {
      return [
        v => (v === null || v === undefined || v === '') || (Number.isInteger(Number(v)) && Number(v) >= 0) || this.$t('must_be_non_negative'),
      ];
    },
    headers() {
      return [
        { title: this.$t('supplier'), key: 'name', align: 'start' },
        { title: this.$t('contact'), key: 'phone', align: 'start' },
        { title: this.$t('city'), key: 'city', align: 'start' },
        { title: this.$t('linked_chambers'), key: 'warehouses', align: 'start', sortable: false },
        { title: this.$t('bank_rib'), key: 'bank_rib', align: 'start', sortable: false },
        { title: this.$t('payment_delay'), key: 'payment_delay_days', align: 'center' },
        { title: this.$t('debt_plafond'), key: 'plafond', align: 'center', sortable: false },
        { title: this.$t('status'), key: 'active_status', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px', minWidth: '144px' },
      ];
    },
    plafondModeOptions() {
      return [
        { title: this.$t('monthly') + ' (Approche mensuelle)', value: 'monthly' },
        { title: this.$t('yearly') + ' (Approche annuelle cumulée)', value: 'yearly' },
      ];
    },
    plafondCount() {
      return this.items.filter(s => s.enable_plafond).length;
    },
    hasActiveColumnFilters() {
      return Object.values(this.columnFilters).some(v => Array.isArray(v) ? v.length > 0 : !!v);
    },
    filteredItems() {
      if (!this.hasActiveColumnFilters) return this.items;
      return this.items.filter(item => {
        for (const [key, filterValues] of Object.entries(this.columnFilters)) {
          if (!filterValues || (Array.isArray(filterValues) && filterValues.length === 0)) continue;
          if (key === 'warehouses') {
            const whs = this.getPartnerWarehouses(item);
            if (Array.isArray(filterValues)) {
              if (whs.length === 0) {
                if (!filterValues.includes(this.$t('no_linked_chambers'))) return false;
              } else if (!whs.some(w => filterValues.includes(w.name))) {
                return false;
              }
            }
            continue;
          }
          let val = '';
          if (key === 'active_status') {
            val = item.active_status !== false ? this.$t('active') : this.$t('inactive');
          } else if (key === 'plafond') {
            val = item.enable_plafond ? (item.plafond_mode === 'yearly' ? this.$t('yearly') : this.$t('monthly')) : this.$t('disabled');
          } else if (key === 'bank_rib') {
            val = this.getBankFilterValue(item);
          } else if (key === 'payment_delay_days') {
            val = this.getPaymentDelayFilterValue(item);
          } else {
            val = String(item[key] || '');
          }
          if (Array.isArray(filterValues)) {
            if (!filterValues.includes(val)) return false;
          } else if (typeof filterValues === 'string') {
            if (!val.toLowerCase().includes(filterValues.toLowerCase())) return false;
          }
        }
        return true;
      });
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchItems();
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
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
    _onMC(d) {
      if (!d) return;
      const { model, action, recordData, isBulk, isLocal } = extractWsPayload(d);
      if (model === 'Supplier') {
        if (isBulk || (action !== 'deleted' && !recordData)) {
          this.fetchItems(true);
          return;
        }
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && d.actor_id && this.auth?.user?.id && Number(d.actor_id) !== Number(this.auth.user.id)) {
          this.triggerSummarySnackbar(
            this.$t('ai_snackbar_updated_by', { user: d.user_name || '-' }),
            recordData?.name || this.$t('supplier'),
            '#E65100'
          );
        }
        return;
      }
      if (model === 'Warehouse') {
        if (isBulk) {
          this.fetchItems(true);
          return;
        }
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && d.actor_id && this.auth?.user?.id && Number(d.actor_id) !== Number(this.auth.user.id)) {
          this.triggerSummarySnackbar(
            this.$t('ai_snackbar_updated_by', { user: d.user_name || '-' }),
            recordData?.name || this.$t('warehouse'),
            '#E65100'
          );
        }
        return;
      }
      if (model === 'WarehouseCategory' && isBulk) this.warehouseStore.fetchCategories(true);
      if (model === 'BankName' && isBulk) this.bankNameStore.fetchAll();
    },
    getPartnerWarehouses(item) {
      if (!item || !item.id) return [];
      const map = new Map();
      (this.warehouseStore.list || []).forEach(w => {
        if (Number(w.supplier_id) === Number(item.id)) {
          map.set(Number(w.id), w);
        }
      });
      if (Array.isArray(item.warehouses)) {
        item.warehouses.forEach(w => {
          if (w && w.id && !map.has(Number(w.id))) {
            map.set(Number(w.id), w);
          }
        });
      }
      return Array.from(map.values()).sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
    },
    onToggleCreateChamber(enabled) {
      if (enabled && !this.form.chamber_name && this.form.name) {
        this.form.chamber_name = this.form.name;
        this.chamberNameManuallyEdited = false;
      }
    },
    onChamberNameInput(val) {
      const next = String(val || '');
      if (next.trim() !== String(this.form.name || '').trim()) {
        this.chamberNameManuallyEdited = true;
      } else if (!next.trim()) {
        this.chamberNameManuallyEdited = false;
      }
    },
    resetChamberNameToPartner() {
      this.chamberNameManuallyEdited = false;
      this.form.chamber_name = this.form.name || '';
    },
    toggleAddChamberForm() {
      this.showAddChamberForm = !this.showAddChamberForm;
      if (this.showAddChamberForm) {
        const count = this.editableChambers.length;
        this.newChamberForm = {
          name: count === 0 ? (this.form.name || '') : `${this.form.name || ''} - ${count + 1}`,
          warehouse_category_id: null,
          has_sejour: true,
        };
      }
    },
    isChamberDirty(ch) {
      return (
        String(ch.name || '').trim() !== String(ch.original_name || '').trim() ||
        (ch.warehouse_category_id ?? null) !== (ch.original_category_id ?? null) ||
        Boolean(ch.has_sejour) !== Boolean(ch.original_has_sejour)
      );
    },
    async saveLinkedChamber(ch) {
      const cleanName = String(ch.name || '').trim();
      if (!cleanName || !this.editing) return;
      ch.saving = true;
      try {
        const updated = await this.warehouseStore.updateWarehouse(ch.id, {
          name: cleanName,
          warehouse_category_id: ch.warehouse_category_id || null,
          has_sejour: Boolean(ch.has_sejour),
          stock_type: 'third_party',
          supplier_id: this.editing.id,
        });
        ch.name = updated?.name || cleanName;
        ch.original_name = ch.name;
        ch.original_category_id = updated?.warehouse_category_id ?? ch.warehouse_category_id ?? null;
        ch.original_has_sejour = Boolean(updated?.has_sejour ?? ch.has_sejour);
        this.triggerSummarySnackbar(this.$t('chamber_renamed_success'), ch.name, '#E65100');
      } catch (e) {
        console.error(e);
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummarySnackbar(this.$t('error_occurred'), msg, 'error');
      } finally {
        ch.saving = false;
      }
    },
    async addLinkedChamber() {
      const cleanName = String(this.newChamberForm.name || '').trim();
      if (!cleanName || !this.editing) return;
      this.addingChamber = true;
      try {
        const created = await this.warehouseStore.createWarehouse({
          name: cleanName,
          warehouse_category_id: this.newChamberForm.warehouse_category_id || null,
          has_sejour: Boolean(this.newChamberForm.has_sejour),
          stock_type: 'third_party',
          supplier_id: this.editing.id,
        });
        if (created) {
          this.editableChambers.push({
            id: created.id,
            name: created.name,
            original_name: created.name,
            warehouse_category_id: created.warehouse_category_id ?? null,
            original_category_id: created.warehouse_category_id ?? null,
            has_sejour: Boolean(created.has_sejour),
            original_has_sejour: Boolean(created.has_sejour),
            total_weight: created.total_weight || 0,
            saving: false,
          });
          this.triggerSummarySnackbar(this.$t('chamber_created_and_linked', { name: created.name }), this.form.name, '#E65100');
        }
        this.showAddChamberForm = false;
        this.newChamberForm = { name: '', warehouse_category_id: null, has_sejour: true };
      } catch (e) {
        console.error(e);
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummarySnackbar(this.$t('error_occurred'), msg, 'error');
      } finally {
        this.addingChamber = false;
      }
    },
    formatRib(val) {
      const clean = String(val || '').replace(/\s+/g, '');
      if (!clean) return '';
      if (/^\d{24}$/.test(clean)) {
        return `${clean.slice(0, 3)} ${clean.slice(3, 6)} ${clean.slice(6, 22)} ${clean.slice(22, 24)}`;
      }
      return String(val).trim();
    },
    getBankFilterValue(item) {
      if (!item.rib && !item.bank_name && !item.iban && !item.bank_agency) {
        return this.$t('rib_missing');
      }
      return [item.bank_name, item.rib ? this.formatRib(item.rib) : item.iban].filter(Boolean).join(' • ') || item.bank_agency || '-';
    },
    getPaymentDelayFilterValue(item) {
      if (item.payment_delay_days === 0 || item.payment_delay_days === '0') {
        return this.$t('immediate');
      }
      if (item.payment_delay_days !== null && item.payment_delay_days !== undefined && Number(item.payment_delay_days) > 0) {
        return this.$t('delay_days_short', { days: item.payment_delay_days });
      }
      return '-';
    },
    toggleDelayPreset(preset) {
      this.form.payment_delay_days = this.parsedPaymentDelay === preset ? null : preset;
    },
    formatCurrency(val) {
      if (val === null || val === undefined || isNaN(val)) return '-';
      return new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(val) + ' ' + (this.main.currency || 'DH');
    },
    getColumnOptions(key) {
      const set = new Set();
      this.items.forEach(item => {
        if (key === 'warehouses') {
          const whs = this.getPartnerWarehouses(item);
          if (whs.length === 0) {
            set.add(this.$t('no_linked_chambers'));
          } else {
            whs.forEach(w => { if (w?.name) set.add(String(w.name)); });
          }
          return;
        }
        let v = '';
        if (key === 'active_status') {
          v = item.active_status !== false ? this.$t('active') : this.$t('inactive');
        } else if (key === 'plafond') {
          v = item.enable_plafond ? (item.plafond_mode === 'yearly' ? this.$t('yearly') : this.$t('monthly')) : this.$t('disabled');
        } else if (key === 'bank_rib') {
          v = this.getBankFilterValue(item);
        } else if (key === 'payment_delay_days') {
          v = this.getPaymentDelayFilterValue(item);
        } else {
          v = item[key];
        }
        if (v !== undefined && v !== null && v !== '') set.add(String(v));
      });
      return Array.from(set).sort();
    },
    clearAllColumnFilters() {
      this.columnFilters = {};
    },
    triggerSummarySnackbar(title, detail = '', color = '#E65100') {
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
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        await Promise.all([
          this.supplierStore.fetchSuppliers(),
          this.warehouseStore.fetchCategories(force),
          this.warehouseStore.fetchWarehouses(),
          this.bankNameStore.fetchAll(),
        ]);
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) {
        console.error(e);
      }
      this.loading = false;
    },
    openDialog(item, opts = {}) {
      this.editing = item;
      this.chamberNameManuallyEdited = false;
      this.showAddChamberForm = false;
      this.newChamberForm = { name: '', warehouse_category_id: null, has_sejour: true };
      if (item) {
        this.form = {
          name: item.name || '',
          ice: item.ice || '',
          phone: item.phone || '',
          email: item.email || '',
          address: item.address || '',
          city: item.city || '',
          country: item.country || '',
          website: item.website || '',
          description: item.description || '',
          active_status: item.active_status !== false,
          create_chamber: false,
          chamber_name: '',
          chamber_category_id: null,
          chamber_has_sejour: true,
          bank_name: item.bank_name || '',
          bank_agency: item.bank_agency || '',
          bank_account_holder: item.bank_account_holder || '',
          rib: item.rib || '',
          iban: item.iban || '',
          swift_code: item.swift_code || '',
          payment_delay_days: item.payment_delay_days !== null && item.payment_delay_days !== undefined ? Number(item.payment_delay_days) : null,
          enable_plafond: !!item.enable_plafond,
          plafond_amount: item.plafond_amount !== null && item.plafond_amount !== undefined ? Number(item.plafond_amount) : null,
          block_on_plafond: !!item.block_on_plafond,
          plafond_mode: item.plafond_mode || 'monthly',
          plafond_blocking_scope: item.plafond_blocking_scope || 'past_unpaid',
        };
        this.editableChambers = this.getPartnerWarehouses(item).map(wh => ({
          id: wh.id,
          name: wh.name || '',
          original_name: wh.name || '',
          warehouse_category_id: wh.warehouse_category_id ?? null,
          original_category_id: wh.warehouse_category_id ?? null,
          has_sejour: Boolean(wh.has_sejour),
          original_has_sejour: Boolean(wh.has_sejour),
          total_weight: wh.total_weight || 0,
          saving: false,
        }));
      } else {
        this.editableChambers = [];
        this.form = {
          name: '',
          ice: '',
          phone: '',
          email: '',
          address: '',
          city: '',
          country: '',
          website: '',
          description: '',
          active_status: true,
          create_chamber: false,
          chamber_name: '',
          chamber_category_id: null,
          chamber_has_sejour: true,
          bank_name: '',
          bank_agency: '',
          bank_account_holder: '',
          rib: '',
          iban: '',
          swift_code: '',
          payment_delay_days: null,
          enable_plafond: false,
          plafond_amount: null,
          block_on_plafond: false,
          plafond_mode: 'monthly',
          plafond_blocking_scope: 'past_unpaid',
        };
      }
      this.dialog = true;
      if (opts && opts.focusChambers) {
        this.$nextTick(() => {
          setTimeout(() => {
            this.$refs.chambersSectionRef?.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }, 120);
        });
      }
    },
    buildSaveSummaryDetail(extraChamberName = null) {
      const bankStr = typeof this.form.bank_name === 'object' && this.form.bank_name !== null
        ? (this.form.bank_name.value || this.form.bank_name.title || '')
        : (this.form.bank_name || '');
      const delayStr = this.parsedPaymentDelay === 0
        ? this.$t('immediate')
        : (this.parsedPaymentDelay !== null ? this.$t('delay_days_short', { days: this.parsedPaymentDelay }) : '');
      const whStr = extraChamberName ? `${this.$t('linked_chamber')}: ${extraChamberName}` : '';
      return [this.form.name, whStr, bankStr, this.form.rib ? this.formatRib(this.form.rib) : '', delayStr]
        .filter(Boolean)
        .join(' • ');
    },
    async save() {
      if (!this.form.name) return;
      if (this.$refs.formRef) {
        const { valid } = await this.$refs.formRef.validate();
        if (!valid) return;
      }
      if (this.form.enable_plafond && (!this.form.plafond_amount || Number(this.form.plafond_amount) <= 0)) {
        this.triggerSummarySnackbar(this.$t('validation_error'), this.$t('plafond_amount_required'), 'error');
        return;
      }
      const bankNameStr = typeof this.form.bank_name === 'object' && this.form.bank_name !== null
        ? String(this.form.bank_name.value || this.form.bank_name.title || '').trim()
        : String(this.form.bank_name || '').trim();
      const { create_chamber, chamber_name, chamber_category_id, chamber_has_sejour, ...baseFields } = this.form;
      const payload = {
        ...baseFields,
        bank_name: bankNameStr || null,
        bank_agency: String(this.form.bank_agency || '').trim() || null,
        bank_account_holder: String(this.form.bank_account_holder || '').trim() || null,
        rib: String(this.form.rib || '').trim() || null,
        iban: String(this.form.iban || '').trim().toUpperCase() || null,
        swift_code: String(this.form.swift_code || '').trim().toUpperCase() || null,
        payment_delay_days: this.parsedPaymentDelay,
      };
      if (!this.editing && create_chamber) {
        payload.create_chamber = true;
        payload.chamber_name = String(chamber_name || this.form.name || '').trim();
        payload.chamber_category_id = chamber_category_id || null;
        payload.chamber_has_sejour = Boolean(chamber_has_sejour);
      }
      this.saving = true;
      try {
        if (this.editing) {
          await this.supplierStore.updateSupplier(this.editing.id, payload);
          const dirtyChambers = this.editableChambers.filter(ch => this.isChamberDirty(ch) && String(ch.name || '').trim());
          for (const ch of dirtyChambers) {
            await this.warehouseStore.updateWarehouse(ch.id, {
              name: String(ch.name).trim(),
              warehouse_category_id: ch.warehouse_category_id || null,
              has_sejour: Boolean(ch.has_sejour),
              stock_type: 'third_party',
              supplier_id: this.editing.id,
            });
          }
          if (this.showAddChamberForm && String(this.newChamberForm.name || '').trim()) {
            await this.warehouseStore.createWarehouse({
              name: String(this.newChamberForm.name).trim(),
              warehouse_category_id: this.newChamberForm.warehouse_category_id || null,
              has_sejour: Boolean(this.newChamberForm.has_sejour),
              stock_type: 'third_party',
              supplier_id: this.editing.id,
            });
          }
          this.triggerSummarySnackbar(this.$t('supplier_updated'), this.buildSaveSummaryDetail(), '#E65100');
        } else {
          const created = await this.supplierStore.createSupplier(payload);
          const createdWh = this.supplierStore.lastCreatedWarehouse;
          this.triggerSummarySnackbar(
            this.$t('supplier_created', { name: created?.name || this.form.name }),
            this.buildSaveSummaryDetail(createdWh?.name || null),
            '#E65100'
          );
        }
        this.dialog = false;
      } catch (e) {
        console.error(e);
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummarySnackbar(this.$t('error_occurred'), msg, 'error');
      }
      this.saving = false;
    },
    confirmDelete(item) {
      this.deleteTarget = item;
      this.deleteDialog = true;
    },
    async executeDelete() {
      this.deleting = true;
      if (!this.deleteTarget) {
        this.deleteDialog = false;
        this.deleting = false;
        return;
      }
      const targetName = this.deleteTarget.name;
      try {
        await this.supplierStore.deleteSupplier(this.deleteTarget.id);
        this.triggerSummarySnackbar(this.$t('supplier_deleted'), targetName, '#E65100');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || this.$t('error_occurred'), 'error');
      }
      this.deleteTarget = null;
      this.deleteDialog = false;
      this.deleting = false;
    },
    copyToClipboard(text, label = null) {
      if (!text) return;
      const title = label ? `${this.$t('copy_reference')} (${label})` : this.$t('copy_reference');
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.triggerSummarySnackbar(title, this.$t('copy_success'), '#E65100');
        }).catch(() => {
          this.triggerSummarySnackbar(title, String(text), '#E65100');
        });
      }
    },
    getSupplierMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions
      const commonItems = [
        {
          title: this.$t('edit'),
          icon: 'mdi-pencil',
          color: '#E65100',
          action: () => this.openDialog(item)
        },
        {
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(item.name)
        }
      ];

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Financial & Invoices
      const financeItems = [
        {
          title: this.$t('invoices'),
          icon: 'mdi-file-document-outline',
          color: '#E65100',
          action: () => this.$router.push({ name: 'list_supplier_invoice', query: { supplier_id: item.id } })
        },
        {
          title: this.$t('linked_chambers'),
          icon: 'mdi-warehouse',
          color: '#E65100',
          action: () => this.openDialog(item, { focusChambers: true })
        }
      ];

      sections.push({
        key: 'workflows',
        subheader: this.$t('workflows_quality'),
        items: financeItems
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
            destructive: true,
            shortcut: 'DELETE',
            action: () => this.confirmDelete(item)
          }
        ]
      });

      return sections;
    },
  },
};
</script>

<style scoped>
.sm-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.sm-hero { background: linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.sm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.sm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.sm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.text-supplier { color: #E65100 !important; }
.param-table { border: 1px solid rgba(var(--v-border-color), .12); }
.param-th { padding: 10px 8px 4px !important; }
.param-th-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; opacity: .7; text-align: center; white-space: nowrap; cursor: pointer; }
.param-filter-row th { padding: 4px 6px 8px !important; }
.param-filter-input :deep(.v-field) { border-radius: 8px !important; font-size: 11px !important; }
.param-filter-input :deep(.v-field__input) { padding: 2px 6px !important; min-height: 28px !important; }
.param-filter-input :deep(.v-chip) { height: 18px !important; font-size: 10px !important; }
.rib-chip-text { letter-spacing: 0.03em; font-variant-numeric: tabular-nums; }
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
.font-monospace { font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important; }
</style>

