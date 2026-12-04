<template>
  <v-dialog :model-value="modelValue" @update:model-value="v => $emit('update:modelValue', v)" max-width="940" persistent scrollable>
    <v-card class="rounded-xl overflow-hidden">
      <!-- Gradient Hero Header -->
      <div
        class="d-flex align-center justify-space-between px-5 py-4"
        :style="{ background: `linear-gradient(135deg, ${effectiveColor} 0%, ${effectiveColor}dd 100%)`, color: '#fff' }"
      >
        <div class="d-flex align-center ga-3">
          <v-avatar size="40" color="rgba(255,255,255,0.2)">
            <v-icon color="white" size="22">mdi-pencil-box-multiple-outline</v-icon>
          </v-avatar>
          <div>
            <div class="text-subtitle-1 font-weight-bold" style="line-height: 1.2;">{{ $t('bulk_edit') }}</div>
            <div class="text-caption" style="opacity: 0.92;">
              {{ selectedRecords.length }} {{ $t('selected') }} · {{ editableRecords.length }} {{ $t('editable') || $t('records') }}
              <span v-if="invoicedRecordsCount > 0"> · {{ invoicedRecordsCount }} {{ $t('invoiced') }}</span>
            </div>
          </div>
        </div>
        <div class="d-flex align-center ga-2">
          <v-chip v-if="activeParentFieldKeys.length" size="small" color="rgba(255,255,255,0.2)" class="text-white font-weight-bold">
            {{ activeParentFieldKeys.length }} {{ $t('field') }}
          </v-chip>
          <v-chip v-if="detailMode !== 'off'" size="small" color="rgba(255,255,255,0.2)" class="text-white font-weight-bold">
            {{ detailMode === 'add_line' ? '+ ' + $t('bulk_detail_mode_add') : $t('bulk_detail_mode_update') }}
          </v-chip>
          <v-btn icon="mdi-close" variant="text" color="white" size="small" @click="close"></v-btn>
        </div>
      </div>

      <!-- Mode Switcher Tabs -->
      <v-tabs
        v-model="activeSectionTab"
        :color="effectiveColor"
        density="comfortable"
        class="px-4"
        style="border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08);"
      >
        <v-tab value="parent" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-file-document-edit-outline</v-icon>
          {{ $t('bulk_tab_record_fields') }}
          <v-chip v-if="activeParentFieldKeys.length" size="x-small" :color="effectiveColor" variant="tonal" class="ml-2 font-weight-bold">
            {{ activeParentFieldKeys.length }}
          </v-chip>
        </v-tab>
        <v-tab value="details" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-format-list-checks</v-icon>
          {{ $t('bulk_tab_detail_lines') }}
          <v-chip size="x-small" :color="detailMode !== 'off' ? 'success' : effectiveColor" variant="tonal" class="ml-2 font-weight-bold">
            {{ detailRowsAll.length }}
          </v-chip>
        </v-tab>
      </v-tabs>

      <v-card-text class="pa-5" style="max-height: 70vh;">
        <!-- Invoiced warning banner -->
        <v-alert
          v-if="invoicedRecordsCount > 0"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="lg"
          class="mb-4"
          icon="mdi-lock-outline"
        >
          <span v-if="editableRecords.length === 0">{{ $t('no_editable_records') }}</span>
          <span v-else>{{ $t('skipped_invoiced_warning', { count: invoicedRecordsCount }) }}</span>
        </v-alert>

        <!-- Error alert -->
        <v-alert v-if="errorMsg" type="error" variant="tonal" density="compact" rounded="lg" class="mb-4" closable @click:close="errorMsg = ''">
          {{ errorMsg }}
        </v-alert>

        <!-- ═══════════════════════════════════════════
             TAB 1: MULTI-FIELD PARENT RECORD EDITOR
        ════════════════════════════════════════════ -->
        <div v-if="activeSectionTab === 'parent'">
          <!-- Toggle chips for selecting MULTIPLE fields -->
          <div class="pa-3 rounded-lg mb-4" style="background: rgba(var(--v-theme-on-surface), 0.03); border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="16" :color="effectiveColor">mdi-checkbox-multiple-marked-outline</v-icon>
                {{ $t('bulk_select_fields_to_update') }}
              </span>
              <v-btn
                v-if="activeParentFieldKeys.length"
                variant="text"
                size="x-small"
                color="warning"
                rounded
                prepend-icon="mdi-close-circle-outline"
                @click="clearParentFields"
              >
                {{ $t('bulk_clear_fields') }}
              </v-btn>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <v-chip
                v-for="def in availableFields"
                :key="def.key"
                size="small"
                :color="isParentFieldActive(def.key) ? effectiveColor : undefined"
                :variant="isParentFieldActive(def.key) ? 'flat' : 'tonal'"
                :prepend-icon="isParentFieldActive(def.key) ? 'mdi-check-circle' : 'mdi-plus-circle-outline'"
                class="cursor-pointer font-weight-medium"
                @click="toggleParentField(def.key)"
              >
                {{ def.label }}
              </v-chip>
            </div>
          </div>

          <!-- Empty state if user turned off all parent fields -->
          <v-alert
            v-if="activeParentFieldKeys.length === 0"
            type="info"
            variant="tonal"
            density="compact"
            rounded="lg"
            class="mb-4"
            icon="mdi-information-outline"
          >
            {{ $t('bulk_select_at_least_one_change') }}
          </v-alert>

          <!-- Active Multi-Field Cards -->
          <div v-for="fieldKey in activeParentFieldKeys" :key="'pf-' + fieldKey" class="mb-4 pa-4 rounded-xl" style="border: 1px solid rgba(var(--v-theme-on-surface), 0.12); background: rgba(var(--v-theme-surface), 1);">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" :color="effectiveColor">mdi-form-textbox</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ getFieldDef(fieldKey)?.label }}</span>
              </div>
              <v-btn
                icon="mdi-close"
                size="x-small"
                variant="text"
                color="medium-emphasis"
                :title="$t('bulk_remove_field')"
                @click="removeParentField(fieldKey)"
              ></v-btn>
            </div>

            <!-- AddCharge-styled dynamic input -->
            <template v-if="getFieldDef(fieldKey)">
              <v-menu
                v-if="getFieldDef(fieldKey).type === 'date'"
                v-model="dateMenus[fieldKey]"
                :close-on-content-click="false"
                location="bottom"
              >
                <template #activator="{ props }">
                  <v-text-field
                    v-bind="props"
                    :model-value="parentValues[fieldKey] ? main.formateDate(parentValues[fieldKey]) : ''"
                    :label="getFieldDef(fieldKey).label"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    readonly
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-calendar"
                    @click:clear="parentValues[fieldKey] = null; datePickerObjs[fieldKey] = null"
                  ></v-text-field>
                </template>
                <v-card class="rounded-xl pa-2">
                  <DatePicker
                    v-model="datePickerObjs[fieldKey]"
                    mode="date"
                    :color="vcalendarColor"
                    :max-date="new Date()"
                    :is-dark="main.is_dark"
                    :locale="main.lang?.short || 'en'"
                    @update:model-value="val => onParentDatePicked(fieldKey, val)"
                  />
                </v-card>
              </v-menu>

              <v-autocomplete
                v-else-if="getFieldDef(fieldKey).type === 'select'"
                v-model="parentValues[fieldKey]"
                :items="getFieldOptions(getFieldDef(fieldKey))"
                :item-title="getFieldDef(fieldKey).itemTitle || 'name'"
                :item-value="getFieldDef(fieldKey).itemValue || 'id'"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                hide-details="auto"
                :loading="loadingOptions"
                :color="effectiveColor"
              ></v-autocomplete>

              <v-autocomplete
                v-else-if="getFieldDef(fieldKey).type === 'multiselect'"
                v-model="parentValues[fieldKey]"
                :items="getFieldOptions(getFieldDef(fieldKey))"
                :item-title="getFieldDef(fieldKey).itemTitle || 'name'"
                :item-value="getFieldDef(fieldKey).itemValue || 'id'"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                multiple
                chips
                closable-chips
                hide-details="auto"
                :loading="loadingOptions"
                :color="effectiveColor"
              ></v-autocomplete>

              <v-combobox
                v-else-if="getFieldDef(fieldKey).type === 'tags'"
                v-model="parentValues[fieldKey]"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                multiple
                chips
                closable-chips
                hide-details="auto"
                :color="effectiveColor"
              ></v-combobox>

              <v-select
                v-else-if="getFieldDef(fieldKey).type === 'enum'"
                v-model="parentValues[fieldKey]"
                :items="getFieldDef(fieldKey).items"
                item-title="label"
                item-value="value"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                hide-details="auto"
                :color="effectiveColor"
              ></v-select>

              <v-text-field
                v-else-if="getFieldDef(fieldKey).type === 'number'"
                v-model.number="parentValues[fieldKey]"
                type="number"
                step="0.01"
                min="0"
                max="100"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                hide-details="auto"
                :color="effectiveColor"
              ></v-text-field>

              <v-select
                v-else-if="getFieldDef(fieldKey).type === 'boolean'"
                v-model="parentValues[fieldKey]"
                :items="booleanItems"
                item-title="label"
                item-value="value"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                hide-details="auto"
                :color="effectiveColor"
              ></v-select>

              <v-textarea
                v-else
                v-model="parentValues[fieldKey]"
                :label="getFieldDef(fieldKey).label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                rows="2"
                auto-grow
                hide-details="auto"
                :color="effectiveColor"
              ></v-textarea>
            </template>

            <!-- Grouped Current Values per field (clickable to pre-fill) -->
            <div class="mt-3 pt-2" style="border-top: 1px dashed rgba(var(--v-theme-on-surface), 0.1);">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                  <v-icon size="14" :color="effectiveColor">mdi-tag-multiple-outline</v-icon>
                  {{ $t('current_values') }}
                </span>
                <span class="text-caption text-medium-emphasis">{{ $t('click_to_fill') }}</span>
              </div>
              <div class="d-flex flex-wrap ga-1.5">
                <v-chip
                  v-for="group in getGroupedValuesForField(getFieldDef(fieldKey))"
                  :key="group.key"
                  size="x-small"
                  variant="tonal"
                  :color="effectiveColor"
                  class="cursor-pointer font-weight-medium"
                  @click="applyGroupedParentValue(fieldKey, group.rawValue)"
                >
                  <span>{{ group.label }}</span>
                  <span class="ml-1 font-weight-bold">(×{{ group.count }})</span>
                </v-chip>
              </div>
            </div>
          </div>

          <!-- Expandable Per-Record Breakdown -->
          <v-expansion-panels v-if="selectedRecords.length" v-model="breakdownPanel" variant="accordion" class="mt-2">
            <v-expansion-panel class="rounded-lg" elevation="0" style="border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
              <v-expansion-panel-title class="text-caption font-weight-bold py-2" style="min-height: 40px;">
                <v-icon size="16" class="mr-2" :color="effectiveColor">mdi-format-list-bulleted</v-icon>
                {{ $t('records_breakdown') }} ({{ selectedRecords.length }})
              </v-expansion-panel-title>
              <v-expansion-panel-text>
                <v-table density="compact" class="text-caption">
                  <thead>
                    <tr>
                      <th>#ID</th>
                      <th>{{ $t('date') }}</th>
                      <th>{{ $t('tracking_number') }}</th>
                      <th v-for="fk in activeParentFieldKeys.slice(0, 4)" :key="'th-' + fk">{{ getFieldDef(fk)?.label }}</th>
                      <th>{{ $t('status') || $t('invoice') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="rec in recordBreakdown" :key="rec.id">
                      <td class="font-weight-bold">#{{ rec.id }}</td>
                      <td>{{ rec.date ? main.formateDate(rec.date) : '—' }}</td>
                      <td>{{ rec.tracking }}</td>
                      <td v-for="fk in activeParentFieldKeys.slice(0, 4)" :key="'td-' + rec.id + '-' + fk">{{ rec.previewValues[fk] || '—' }}</td>
                      <td>
                        <v-chip v-if="rec.isInvoiced" size="x-small" color="warning" variant="tonal" prepend-icon="mdi-lock">
                          {{ $t('invoiced') }}
                        </v-chip>
                        <v-chip v-else size="x-small" color="success" variant="tonal">
                          {{ $t('editable') || $t('not_invoiced') }}
                        </v-chip>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </v-expansion-panel-text>
            </v-expansion-panel>
          </v-expansion-panels>
        </div>

        <!-- ═══════════════════════════════════════════
             TAB 2: DETAIL LINES BULK OPERATIONS
        ════════════════════════════════════════════ -->
        <div v-else>
          <!-- Detail Operation Mode Selector -->
          <div class="pa-3 rounded-xl mb-4" style="background: rgba(var(--v-theme-on-surface), 0.03); border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-btn-toggle
                  v-model="detailMode"
                  mandatory
                  density="compact"
                  rounded="lg"
                  :color="effectiveColor"
                  variant="outlined"
                >
                  <v-btn value="off" size="small" class="text-none">
                    <v-icon start size="15">mdi-cancel</v-icon>
                    {{ $t('bulk_detail_mode_off') }}
                  </v-btn>
                  <v-btn value="update_matching" size="small" class="text-none">
                    <v-icon start size="15">mdi-pencil-outline</v-icon>
                    {{ $t('bulk_detail_mode_update') }}
                  </v-btn>
                  <v-btn value="add_line" size="small" class="text-none">
                    <v-icon start size="15">mdi-plus-box-outline</v-icon>
                    {{ $t('bulk_detail_mode_add') }}
                  </v-btn>
                </v-btn-toggle>
              </div>
              <v-switch
                v-if="detailMode !== 'off'"
                v-model="recalculatePrices"
                :color="effectiveColor"
                density="compact"
                hide-details
                inset
                :label="$t('bulk_recalculate_prices')"
              ></v-switch>
            </div>
            <div v-if="detailMode !== 'off'" class="text-caption text-medium-emphasis mt-2">
              {{ $t('bulk_recalculate_prices_hint') }}
            </div>
          </div>

          <!-- Target Filter Panel (only when updating matching details) -->
          <div v-if="detailMode === 'update_matching'" class="pa-4 rounded-xl mb-4" style="border: 1px solid rgba(var(--v-theme-on-surface), 0.12);">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <span class="text-subtitle-2 font-weight-bold d-flex align-center ga-2">
                <v-icon size="18" :color="effectiveColor">mdi-filter-variant</v-icon>
                {{ $t('bulk_detail_target_filter') }}
              </span>
              <div class="d-flex align-center ga-2">
                <v-chip
                  size="small"
                  :color="matchedEditableDetailRows.length > 0 ? 'success' : 'warning'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('bulk_detail_matching_summary', { matched: matchedEditableDetailRows.length, total: editableDetailRowsAll.length }) }}
                </v-chip>
                <v-btn
                  v-if="hasDetailFilter"
                  variant="text"
                  size="x-small"
                  color="warning"
                  rounded
                  @click="resetDetailFilter"
                >
                  {{ $t('bulk_detail_filter_all') }}
                </v-btn>
              </div>
            </div>

            <v-row dense>
              <v-col cols="12" sm="6" md="3">
                <v-autocomplete
                  v-model="detailFilter.detail_category_id"
                  :items="detailCategoryOptions"
                  item-title="_displayName"
                  item-value="id"
                  :label="$t('detail_category')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>
              <v-col cols="12" sm="6" md="3">
                <v-select
                  v-model="detailFilter.stockable_type"
                  :items="articleTypeFilterItems"
                  item-title="label"
                  item-value="value"
                  :label="$t('bulk_article_kind')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                  @update:model-value="detailFilter.stockable_id = null"
                ></v-select>
              </v-col>
              <v-col cols="12" sm="6" md="3">
                <v-autocomplete
                  v-model="detailFilter.stockable_id"
                  :items="getStockableItems(detailFilter.stockable_type)"
                  item-title="_displayName"
                  item-value="id"
                  :label="$t('article')"
                  :disabled="!detailFilter.stockable_type || detailFilter.stockable_type === 'text'"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>
              <v-col cols="12" sm="6" md="3">
                <v-autocomplete
                  v-model="detailFilter.warehouse_id"
                  :items="warehouseOptions"
                  item-title="name"
                  item-value="id"
                  :label="$t('warehouse')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>
              <v-col cols="12" sm="6" md="3">
                <v-select
                  v-model="detailFilter.warehouse_operation"
                  :items="warehouseOperationItems"
                  item-title="label"
                  item-value="value"
                  :label="$t('warehouse_operation')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-select>
              </v-col>
            </v-row>
          </div>

          <!-- Detail Update Field Selector OR New Line Editor -->
          <div v-if="detailMode !== 'off'" class="pa-4 rounded-xl mb-4" style="border: 1px solid rgba(var(--v-theme-on-surface), 0.12);">
            <template v-if="detailMode === 'update_matching'">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <span class="text-subtitle-2 font-weight-bold d-flex align-center ga-2">
                  <v-icon size="18" :color="effectiveColor">mdi-tune-variant</v-icon>
                  {{ $t('bulk_detail_fields_to_update') }}
                </span>
                <v-btn
                  v-if="activeDetailFieldKeys.length"
                  variant="text"
                  size="x-small"
                  color="warning"
                  rounded
                  @click="activeDetailFieldKeys = []"
                >
                  {{ $t('bulk_clear_fields') }}
                </v-btn>
              </div>
              <div class="d-flex flex-wrap ga-2 mb-4">
                <v-chip
                  v-for="df in availableDetailFields"
                  :key="'df-' + df.key"
                  size="small"
                  :color="activeDetailFieldKeys.includes(df.key) ? effectiveColor : undefined"
                  :variant="activeDetailFieldKeys.includes(df.key) ? 'flat' : 'tonal'"
                  :prepend-icon="activeDetailFieldKeys.includes(df.key) ? 'mdi-check-circle' : 'mdi-plus-circle-outline'"
                  class="cursor-pointer font-weight-medium"
                  @click="toggleDetailUpdateField(df.key)"
                >
                  {{ df.label }}
                </v-chip>
              </div>
            </template>
            <template v-else>
              <div class="d-flex align-center ga-2 mb-3">
                <v-icon size="18" :color="effectiveColor">mdi-plus-box-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_new_line') }}</span>
              </div>
            </template>

            <!-- Detail Inputs Grid (matching AddCharge styling) -->
            <v-row v-if="detailMode === 'add_line' || activeDetailFieldKeys.length > 0" dense>
              <v-col v-if="showDetailInput('detail_category_id')" cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="detailForm.detail_category_id"
                  :items="detailCategoryOptions"
                  item-title="_displayName"
                  item-value="id"
                  :label="$t('detail_category') + (detailMode === 'add_line' ? ' *' : '')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>

              <v-col v-if="showDetailInput('stockable')" cols="12" sm="6" md="4">
                <v-select
                  v-model="detailForm.stockable_type"
                  :items="articleTypeInputItems"
                  item-title="label"
                  item-value="value"
                  :label="$t('bulk_article_kind')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                  @update:model-value="onDetailStockableTypeChange"
                ></v-select>
              </v-col>

              <v-col v-if="showDetailInput('stockable') && detailForm.stockable_type && detailForm.stockable_type !== 'text'" cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="detailForm.stockable_id"
                  :items="getStockableItems(detailForm.stockable_type)"
                  item-title="_displayName"
                  item-value="id"
                  :label="$t('article')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>

              <v-col v-if="showDetailInput('article_description') || (showDetailInput('stockable') && detailForm.stockable_type === 'text')" cols="12" sm="6" md="4">
                <v-text-field
                  v-model="detailForm.article_description"
                  :label="$t('article_description') || $t('description')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-text-field>
              </v-col>

              <v-col v-if="showDetailInput('package_type_id')" cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="detailForm.package_type_id"
                  :items="packageTypeOptions"
                  item-title="_displayName"
                  item-value="id"
                  :label="$t('package_type')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>

              <v-col v-if="showDetailInput('nbr_box')" cols="12" sm="6" md="4">
                <v-text-field
                  v-model.number="detailForm.nbr_box"
                  type="number"
                  step="1"
                  min="0"
                  :label="$t('nbr_boxes')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-text-field>
              </v-col>

              <v-col v-if="showDetailInput('weight')" cols="12" sm="6" md="4">
                <v-text-field
                  v-model.number="detailForm.weight"
                  type="number"
                  step="0.01"
                  min="0"
                  suffix="Kg"
                  :label="$t('weight')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-text-field>
              </v-col>

              <v-col v-if="module === 'charge' && showDetailInput('weight_invoice')" cols="12" sm="6" md="4">
                <v-text-field
                  v-model.number="detailForm.weight_invoice"
                  type="number"
                  step="0.01"
                  min="0"
                  suffix="Kg"
                  :label="$t('weight_invoice')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-text-field>
              </v-col>

              <v-col v-if="showDetailInput('unit_price')" cols="12" sm="6" md="4">
                <v-text-field
                  v-model.number="detailForm.unit_price"
                  type="number"
                  step="0.01"
                  min="0"
                  :suffix="main.currency"
                  :label="$t('unit_price')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-text-field>
              </v-col>

              <v-col v-if="showDetailInput('total_price')" cols="12" sm="6" md="4">
                <v-text-field
                  v-model.number="detailForm.total_price"
                  type="number"
                  step="0.01"
                  min="0"
                  :suffix="main.currency"
                  :label="$t('total_price')"
                  :placeholder="computedPreviewTotalPrice !== null ? String(computedPreviewTotalPrice) : ''"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-text-field>
              </v-col>

              <v-col v-if="showDetailInput('warehouse_id')" cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="detailForm.warehouse_id"
                  :items="warehouseOptions"
                  item-title="name"
                  item-value="id"
                  :label="$t('warehouse')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>

              <v-col v-if="showDetailInput('warehouse_operation')" cols="12" sm="6" md="4">
                <v-select
                  v-model="detailForm.warehouse_operation"
                  :items="warehouseOperationItems"
                  item-title="label"
                  item-value="value"
                  :label="$t('warehouse_operation')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-select>
              </v-col>

              <v-col v-if="showDetailInput('truck_id')" cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="detailForm.truck_id"
                  :items="truckOptions"
                  item-title="name"
                  item-value="id"
                  :label="$t('truck')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>

              <v-col v-if="module === 'charge' && showDetailInput('supplier_id')" cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="detailForm.supplier_id"
                  :items="supplierOptions"
                  item-title="name"
                  item-value="id"
                  :label="$t('detail_supplier')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details="auto"
                  :color="effectiveColor"
                ></v-autocomplete>
              </v-col>
            </v-row>
          </div>

          <!-- Grouped Current Detail Values + Metrics Summary -->
          <div class="pa-3 rounded-xl mb-3" style="background: rgba(var(--v-theme-on-surface), 0.03); border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="16" :color="effectiveColor">mdi-chart-box-outline</v-icon>
                {{ $t('bulk_detail_current_summary') }}
              </span>
              <div class="d-flex flex-wrap ga-2 text-caption">
                <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                  {{ detailTotalsSummary.count }} {{ $t('detail_lines') }}
                </v-chip>
                <v-chip size="x-small" color="teal" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ main.formatDisplayNumber(detailTotalsSummary.weight) }} Kg
                </v-chip>
                <v-chip size="x-small" color="deep-orange" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ main.formatDisplayNumber(detailTotalsSummary.price) }} {{ main.currency }}
                </v-chip>
              </div>
            </div>

            <div v-for="grp in detailCurrentValueGroups" :key="grp.key" class="d-flex align-center flex-wrap ga-1.5 mb-2">
              <span class="text-caption text-medium-emphasis font-weight-medium mr-1" style="min-width: 110px;">{{ grp.label }}:</span>
              <v-chip
                v-for="item in grp.items"
                :key="item.chipKey"
                size="x-small"
                variant="tonal"
                :color="effectiveColor"
                class="cursor-pointer font-weight-medium"
                @click="applyDetailSummaryChip(grp.key, item.rawValue, item.extra)"
              >
                <span>{{ item.text }}</span>
                <span class="ml-1 font-weight-bold">(×{{ item.count }})</span>
              </v-chip>
            </div>
          </div>

          <!-- Expandable Existing Detail Lines Table -->
          <v-expansion-panels v-model="detailPreviewPanel" variant="accordion">
            <v-expansion-panel class="rounded-lg" elevation="0" style="border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
              <v-expansion-panel-title class="text-caption font-weight-bold py-2" style="min-height: 40px;">
                <v-icon size="16" class="mr-2" :color="effectiveColor">mdi-table-eye</v-icon>
                {{ $t('bulk_detail_preview_table') }} ({{ displayedDetailRows.length }})
              </v-expansion-panel-title>
              <v-expansion-panel-text>
                <div v-if="displayedDetailRows.length === 0" class="text-caption text-medium-emphasis py-2">
                  {{ $t('bulk_no_matching_details') }}
                </div>
                <v-table v-else density="compact" class="text-caption">
                  <thead>
                    <tr>
                      <th>#</th>
                      <th>{{ $t('detail_category') }}</th>
                      <th>{{ $t('article') }}</th>
                      <th>{{ $t('package_type') }}</th>
                      <th class="text-right">{{ $t('nbr_boxes') }}</th>
                      <th class="text-right">{{ $t('weight') }}</th>
                      <th v-if="module === 'charge'" class="text-right">{{ $t('weight_invoice') }}</th>
                      <th class="text-right">{{ $t('unit_price') }}</th>
                      <th class="text-right">{{ $t('total_price') }}</th>
                      <th>{{ $t('warehouse') }}</th>
                      <th>{{ $t('warehouse_operation') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="row in displayedDetailRows.slice(0, 80)" :key="row._rowKey">
                      <td class="font-weight-bold">
                        #{{ row.parentId }}
                        <v-icon v-if="row.isInvoiced" size="12" color="warning" class="ml-1">mdi-lock</v-icon>
                      </td>
                      <td>{{ row.categoryName }}</td>
                      <td>{{ row.articleName }}</td>
                      <td>{{ row.packageName }}</td>
                      <td class="text-right fnm-currency-num">{{ row.nbrBox ?? '—' }}</td>
                      <td class="text-right fnm-currency-num">{{ row.weight !== null ? main.formatDisplayNumber(row.weight) : '—' }}</td>
                      <td v-if="module === 'charge'" class="text-right fnm-currency-num">{{ row.weightInvoice !== null ? main.formatDisplayNumber(row.weightInvoice) : '—' }}</td>
                      <td class="text-right fnm-currency-num">{{ row.unitPrice !== null ? main.formatDisplayNumber(row.unitPrice) : '—' }}</td>
                      <td class="text-right fnm-currency-num font-weight-bold">{{ row.totalPrice !== null ? main.formatDisplayNumber(row.totalPrice) : '—' }}</td>
                      <td>{{ row.warehouseName }}</td>
                      <td>
                        <v-chip v-if="row.warehouseOperation" size="x-small" :color="row.warehouseOperation === 'stock_in' ? 'success' : 'orange'" variant="tonal">
                          {{ row.warehouseOperation === 'stock_in' ? $t('stock_in') : $t('stock_out') }}
                        </v-chip>
                        <span v-else>—</span>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </v-expansion-panel-text>
            </v-expansion-panel>
          </v-expansion-panels>
        </div>
      </v-card-text>

      <v-divider></v-divider>

      <v-card-actions class="pa-4 d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="text-caption text-medium-emphasis d-flex align-center flex-wrap ga-2">
          <span v-if="activeParentFieldKeys.length">
            {{ activeParentFieldKeys.length }} {{ $t('field') }}
          </span>
          <span v-if="detailMode === 'update_matching'">
            · {{ $t('bulk_detail_matching_summary', { matched: matchedEditableDetailRows.length, total: editableDetailRowsAll.length }) }}
          </span>
          <span v-else-if="detailMode === 'add_line'">
            · +{{ editableRecords.length }} {{ $t('detail_lines') }}
          </span>
        </div>
        <div class="d-flex align-center ga-2">
          <v-btn variant="text" rounded @click="close" :disabled="submitting">{{ $t('cancel') }}</v-btn>
          <v-btn
            :color="effectiveColor"
            variant="flat"
            rounded
            :loading="submitting"
            :disabled="!canSubmit"
            prepend-icon="mdi-check"
            @click="submit"
          >
            {{ $t('apply') }} ({{ editableRecords.length }})
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import axios from 'axios';
import { DatePicker } from 'v-calendar';
import { useMain } from '@/stores/Main';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useShippingCategory } from '@/stores/ShippingCategory';
import { useDetailChargeCategory } from '@/stores/DetailChargeCategory';
import { useDetailProductionCategory } from '@/stores/DetailProductionCategory';
import { useDetailShippingCategory } from '@/stores/DetailShippingCategory';
import { useFishType } from '@/stores/FishType';
import { useGuanoType } from '@/stores/GuanoType';
import { usePackageType } from '@/stores/PackageType';
import { useWarehouse } from '@/stores/Warehouse';
import { useSupplier } from '@/stores/Supplier';
import { useClient } from '@/stores/Client';
import { useFishery } from '@/stores/Fishery';
import { useShip } from '@/stores/Ship';
import { useOrigin } from '@/stores/Origin';
import { useTruck } from '@/stores/Truck';
import { normalizeYmd } from '@/utils/wsTablePatch';

const MODULE_COLORS = {
  charge: '#42A5F5',
  production: '#00897B',
  shipping: '#4643a0',
};

const MODULE_ENDPOINTS = {
  charge: '/api/charge/bulk-update',
  production: '/api/productions/bulk-update',
  shipping: '/api/shipping/bulk-update',
};

const MODULE_RESPONSE_KEYS = {
  charge: 'charges',
  production: 'productions',
  shipping: 'shippings',
};

const DETAIL_COLLECTION_KEY = {
  charge: 'detail_charges',
  production: 'detail_productions',
  shipping: 'detail_shippings',
};

const DETAIL_CATEGORY_FK = {
  charge: 'detail_charge_category_id',
  production: 'detail_production_category_id',
  shipping: 'detail_shipping_category_id',
};

const DETAIL_CATEGORY_REL = {
  charge: 'detail_charge_category',
  production: 'detail_production_category',
  shipping: 'detail_shipping_category',
};

function defaultDetailForm() {
  return {
    detail_category_id: null,
    stockable_type: null,
    stockable_id: null,
    article_description: '',
    package_type_id: null,
    nbr_box: null,
    weight: null,
    weight_invoice: null,
    unit_price: null,
    total_price: null,
    warehouse_id: null,
    warehouse_operation: null,
    truck_id: null,
    supplier_id: null,
  };
}

export default {
  name: 'BulkUpdateDialog',
  components: { DatePicker },
  props: {
    modelValue: { type: Boolean, default: false },
    module: { type: String, required: true, validator: v => ['charge', 'production', 'shipping'].includes(v) },
    selectedRecords: { type: Array, default: () => [] },
    moduleColor: { type: String, default: '' },
  },
  emits: ['update:modelValue', 'updated'],
  setup() {
    return { main: useMain() };
  },
  data() {
    return {
      activeSectionTab: 'parent',
      activeParentFieldKeys: ['date'],
      parentValues: {},
      dateMenus: {},
      datePickerObjs: {},
      breakdownPanel: undefined,
      detailPreviewPanel: 0,
      detailMode: 'off', // 'off' | 'update_matching' | 'add_line'
      recalculatePrices: true,
      detailFilter: {
        detail_category_id: null,
        stockable_type: null,
        stockable_id: null,
        warehouse_id: null,
        warehouse_operation: null,
      },
      activeDetailFieldKeys: [],
      detailForm: defaultDetailForm(),
      submitting: false,
      loadingOptions: false,
      errorMsg: '',
      chargeOptions: [],
    };
  },
  computed: {
    effectiveColor() {
      return this.moduleColor || MODULE_COLORS[this.module] || '#42A5F5';
    },
    vcalendarColor() {
      if (this.module === 'production') return 'teal';
      if (this.module === 'shipping') return 'purple';
      return 'blue';
    },
    langCode() {
      return this.main.lang?.code || 'en';
    },
    booleanItems() {
      return [
        { label: this.$t('yes'), value: true },
        { label: this.$t('no'), value: false },
      ];
    },
    warehouseOperationItems() {
      return [
        { label: this.$t('stock_in'), value: 'stock_in' },
        { label: this.$t('stock_out'), value: 'stock_out' },
      ];
    },
    articleTypeInputItems() {
      return [
        { label: this.$t('fish_type') || 'Fish', value: 'FishType' },
        { label: this.$t('guano_type') || 'Guano', value: 'GuanoType' },
        { label: this.$t('package_type') || 'Package', value: 'PackageType' },
        { label: this.$t('bulk_article_text'), value: 'text' },
      ];
    },
    articleTypeFilterItems() {
      return this.articleTypeInputItems;
    },
    availableFields() {
      if (this.module === 'charge') {
        return [
          { key: 'date', label: this.$t('date'), type: 'date' },
          { key: 'charge_category_id', label: this.$t('category'), type: 'select', store: 'chargeCategory', relKey: 'charge_category' },
          { key: 'supplier_id', label: this.$t('supplier'), type: 'select', store: 'supplier', relKey: 'supplier' },
          { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery' },
          { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship' },
          { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin' },
          { key: 'truck_ids', label: this.$t('trucks'), type: 'multiselect', store: 'truck', relKey: 'trucks' },
          { key: 'reception_tracking_number', label: this.$t('reception_tracking_number'), type: 'tags' },
          { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags' },
          { key: 'description', label: this.$t('description'), type: 'text' },
          { key: 'tva_rate', label: this.$t('tva_rate'), type: 'number' },
          { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean' },
        ];
      }
      if (this.module === 'production') {
        return [
          { key: 'date', label: this.$t('date'), type: 'date' },
          { key: 'production_category_id', label: this.$t('category'), type: 'select', store: 'productionCategory', relKey: 'production_category' },
          {
            key: 'production_type',
            label: this.$t('production_type'),
            type: 'enum',
            items: [
              { label: 'Intern', value: 'intern' },
              { label: 'Extern', value: 'extern' },
              { label: 'Standard', value: 'standard' },
              { label: 'Sous-traitance', value: 'sous_traitance' },
              { label: 'Guano', value: 'guano' },
            ],
          },
          { key: 'supplier_id', label: this.$t('supplier'), type: 'select', store: 'supplier', relKey: 'supplier' },
          { key: 'client_id', label: this.$t('client'), type: 'select', store: 'client', relKey: 'client' },
          { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery' },
          { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship' },
          { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin' },
          { key: 'charge_id', label: this.$t('charge'), type: 'select', store: 'charge', relKey: 'charge', itemTitle: '_label' },
          { key: 'reception_tracking_number', label: this.$t('reception_tracking_number'), type: 'tags' },
          { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags' },
          { key: 'production_tracking_number', label: this.$t('production_tracking_number'), type: 'tags' },
          { key: 'observation', label: this.$t('observation'), type: 'text' },
          { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean' },
        ];
      }
      return [
        { key: 'date', label: this.$t('date'), type: 'date' },
        { key: 'shipping_category_id', label: this.$t('category'), type: 'select', store: 'shippingCategory', relKey: 'shipping_category' },
        { key: 'client_id', label: this.$t('client'), type: 'select', store: 'client', relKey: 'client' },
        { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery' },
        { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship' },
        { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin' },
        { key: 'truck_ids', label: this.$t('trucks'), type: 'multiselect', store: 'truck', relKey: 'trucks' },
        { key: 'shipping_tracking_number', label: this.$t('shipping_tracking_number') || this.$t('tracking_number'), type: 'tags' },
        { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags' },
        {
          key: 'direction',
          label: this.$t('direction'),
          type: 'enum',
          items: [
            { label: this.$t('local'), value: 'local' },
            { label: this.$t('export'), value: 'export' },
          ],
        },
        { key: 'description', label: this.$t('description'), type: 'text' },
        { key: 'tva_rate', label: this.$t('tva_rate'), type: 'number' },
        { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean' },
      ];
    },
    availableDetailFields() {
      const fields = [
        { key: 'detail_category_id', label: this.$t('detail_category') },
        { key: 'stockable', label: this.$t('article') },
        { key: 'article_description', label: this.$t('article_description') || this.$t('description') },
        { key: 'package_type_id', label: this.$t('package_type') },
        { key: 'nbr_box', label: this.$t('nbr_boxes') },
        { key: 'weight', label: this.$t('weight') },
      ];
      if (this.module === 'charge') {
        fields.push({ key: 'weight_invoice', label: this.$t('weight_invoice') });
      }
      fields.push(
        { key: 'unit_price', label: this.$t('unit_price') },
        { key: 'total_price', label: this.$t('total_price') },
        { key: 'warehouse_id', label: this.$t('warehouse') },
        { key: 'warehouse_operation', label: this.$t('warehouse_operation') },
        { key: 'truck_id', label: this.$t('truck') }
      );
      if (this.module === 'charge') {
        fields.push({ key: 'supplier_id', label: this.$t('detail_supplier') });
      }
      return fields;
    },
    detailCategoryOptions() {
      const store = this.module === 'charge'
        ? useDetailChargeCategory()
        : (this.module === 'production' ? useDetailProductionCategory() : useDetailShippingCategory());
      const l = this.langCode;
      return (store?.list || []).map(item => ({
        ...item,
        _displayName: item[`name_${l}`] || item.name || `#${item.id}`,
      }));
    },
    warehouseOptions() {
      return useWarehouse()?.list || [];
    },
    packageTypeOptions() {
      const l = this.langCode;
      return (usePackageType()?.list || []).map(p => ({
        ...p,
        _displayName: p[`name_${l}`] || p.name || `#${p.id}`,
      }));
    },
    truckOptions() {
      return (useTruck()?.list || []).map(t => ({ ...t, name: t.registration_plate || t.name || t.matricule || `#${t.id}` }));
    },
    supplierOptions() {
      return useSupplier()?.list || [];
    },
    editableRecords() {
      const onlyNote = this.detailMode === 'off'
        && this.activeParentFieldKeys.length > 0
        && this.activeParentFieldKeys.every(k => k === 'observation' || k === 'description');
      return (this.selectedRecords || []).filter(r => {
        if (!this.isRecordInvoiced(r)) return true;
        return this.module === 'production' && onlyNote;
      });
    },
    invoicedRecordsCount() {
      return (this.selectedRecords || []).length - this.editableRecords.length;
    },
    hasDetailFilter() {
      return Object.values(this.detailFilter).some(v => v !== null && v !== '' && v !== undefined);
    },
    detailRowsAll() {
      const colKey = DETAIL_COLLECTION_KEY[this.module];
      const catFk = DETAIL_CATEGORY_FK[this.module];
      const catRel = DETAIL_CATEGORY_REL[this.module];
      const l = this.langCode;
      const rows = [];
      for (const rec of this.selectedRecords || []) {
        const list = Array.isArray(rec[colKey]) ? rec[colKey] : [];
        const isInvoiced = this.isRecordInvoiced(rec);
        for (const d of list) {
          const shortMorph = this.normalizeMorphShort(d.stockable_type);
          const catObj = d[catRel];
          const categoryName = catObj
            ? (catObj[`name_${l}`] || catObj.name || `#${d[catFk]}`)
            : (this.detailCategoryOptions.find(c => Number(c.id) === Number(d[catFk]))?._displayName || (d[catFk] ? `#${d[catFk]}` : '—'));
          const stockObj = d.stockable;
          let articleName = '—';
          if (stockObj) {
            articleName = stockObj[`name_${l}`] || stockObj.name || stockObj.name_in_invoice || `#${d.stockable_id}`;
          } else if (d.stockable_id && shortMorph) {
            const opt = this.getStockableItems(shortMorph).find(x => Number(x.id) === Number(d.stockable_id));
            articleName = opt?._displayName || `${shortMorph} #${d.stockable_id}`;
          } else if (d.article_description) {
            articleName = d.article_description;
          }
          const pkgObj = d.package_type;
          const packageName = pkgObj
            ? (pkgObj[`name_${l}`] || pkgObj.name || `#${d.package_type_id}`)
            : (d.package_type_id ? (this.packageTypeOptions.find(p => Number(p.id) === Number(d.package_type_id))?._displayName || `#${d.package_type_id}`) : '—');
          const whObj = d.warehouse;
          const warehouseName = whObj?.name
            || (d.warehouse_id ? (this.warehouseOptions.find(w => Number(w.id) === Number(d.warehouse_id))?.name || `#${d.warehouse_id}`) : '—');

          rows.push({
            _rowKey: `${rec.id}-${d.id}`,
            id: Number(d.id),
            parentId: Number(rec.id),
            isInvoiced,
            detailCategoryId: d[catFk] ? Number(d[catFk]) : null,
            categoryName,
            stockableType: shortMorph || 'text',
            stockableId: d.stockable_id ? Number(d.stockable_id) : null,
            articleDescription: d.article_description || '',
            articleName,
            packageTypeId: d.package_type_id ? Number(d.package_type_id) : null,
            packageName,
            nbrBox: d.nbr_box !== null && d.nbr_box !== undefined ? Number(d.nbr_box) : null,
            weight: d.weight !== null && d.weight !== undefined ? Number(d.weight) : null,
            weightInvoice: d.weight_invoice !== null && d.weight_invoice !== undefined ? Number(d.weight_invoice) : null,
            unitPrice: d.unit_price !== null && d.unit_price !== undefined ? Number(d.unit_price) : null,
            totalPrice: d.total_price !== null && d.total_price !== undefined ? Number(d.total_price) : null,
            warehouseId: d.warehouse_id ? Number(d.warehouse_id) : null,
            warehouseName,
            warehouseOperation: d.warehouse_operation || null,
          });
        }
      }
      return rows;
    },
    editableDetailRowsAll() {
      return this.detailRowsAll.filter(r => !r.isInvoiced);
    },
    matchedDetailRows() {
      if (this.detailMode !== 'update_matching') return this.detailRowsAll;
      return this.detailRowsAll.filter(row => this.matchesDetailFilter(row));
    },
    matchedEditableDetailRows() {
      return this.matchedDetailRows.filter(r => !r.isInvoiced);
    },
    displayedDetailRows() {
      return this.detailMode === 'update_matching' ? this.matchedDetailRows : this.detailRowsAll;
    },
    detailTotalsSummary() {
      const rows = this.displayedDetailRows;
      return {
        count: rows.length,
        weight: rows.reduce((s, r) => s + Number(r.weight || 0), 0),
        price: rows.reduce((s, r) => s + Number(r.totalPrice || 0), 0),
      };
    },
    detailCurrentValueGroups() {
      const rows = this.displayedDetailRows;
      const collectGroup = (key, label, fn) => {
        const map = new Map();
        for (const r of rows) {
          const res = fn(r);
          if (!res) continue;
          const k = res.chipKey;
          if (!map.has(k)) map.set(k, { chipKey: k, text: res.text, rawValue: res.rawValue, extra: res.extra || null, count: 0 });
          map.get(k).count += 1;
        }
        return { key, label, items: Array.from(map.values()).sort((a, b) => b.count - a.count) };
      };
      return [
        collectGroup('detail_category_id', this.$t('detail_category'), r => r.detailCategoryId ? ({
          chipKey: String(r.detailCategoryId),
          text: r.categoryName,
          rawValue: r.detailCategoryId,
        }) : null),
        collectGroup('stockable', this.$t('article'), r => ({
          chipKey: `${r.stockableType}:${r.stockableId ?? r.articleDescription}`,
          text: r.articleName,
          rawValue: r.stockableId,
          extra: { stockable_type: r.stockableType, article_description: r.articleDescription },
        })),
        collectGroup('package_type_id', this.$t('package_type'), r => r.packageTypeId ? ({
          chipKey: String(r.packageTypeId),
          text: r.packageName,
          rawValue: r.packageTypeId,
        }) : null),
        collectGroup('warehouse_id', this.$t('warehouse'), r => r.warehouseId ? ({
          chipKey: String(r.warehouseId),
          text: r.warehouseName,
          rawValue: r.warehouseId,
        }) : null),
        collectGroup('warehouse_operation', this.$t('warehouse_operation'), r => r.warehouseOperation ? ({
          chipKey: r.warehouseOperation,
          text: r.warehouseOperation === 'stock_in' ? this.$t('stock_in') : this.$t('stock_out'),
          rawValue: r.warehouseOperation,
        }) : null),
        collectGroup('unit_price', this.$t('unit_price'), r => r.unitPrice !== null ? ({
          chipKey: String(r.unitPrice),
          text: `${this.main.formatDisplayNumber(r.unitPrice)} ${this.main.currency}`,
          rawValue: r.unitPrice,
        }) : null),
      ].filter(g => g.items.length > 0);
    },
    computedPreviewTotalPrice() {
      if (!this.recalculatePrices) return null;
      const w = Number(this.detailForm.weight || 0);
      const nbr = Number(this.detailForm.nbr_box || 0);
      const up = Number(this.detailForm.unit_price || 0);
      if (w > 0 && up > 0) return Math.round(w * up * 100) / 100;
      if (nbr > 0 && up > 0) return Math.round(nbr * up * 100) / 100;
      return null;
    },
    recordBreakdown() {
      return (this.selectedRecords || []).map(rec => {
        const trackingArr = rec.reception_tracking_number || rec.production_tracking_number || rec.shipping_tracking_number;
        const joinedTracking = Array.isArray(trackingArr) ? trackingArr.filter(Boolean).join(', ') : (trackingArr || '');
        const tracking = (rec._tracking && rec._tracking !== '-')
          ? rec._tracking
          : (joinedTracking || rec.tracking_number || rec.tracking || `#${rec.id}`);
        const previewValues = {};
        for (const fk of this.activeParentFieldKeys) {
          const def = this.getFieldDef(fk);
          const raw = this.extractFieldRaw(rec, def);
          previewValues[fk] = this.formatFieldValue(rec, def, raw);
        }
        return {
          id: rec.id,
          date: rec.date,
          tracking,
          previewValues,
          isInvoiced: this.isRecordInvoiced(rec),
        };
      });
    },
    hasValidParentChanges() {
      if (!this.activeParentFieldKeys.length) return false;
      return this.activeParentFieldKeys.every(fk => {
        const def = this.getFieldDef(fk);
        const val = this.parentValues[fk];
        if (def?.type === 'boolean') return val === true || val === false;
        if (def?.type === 'number') return val !== null && val !== '' && val !== undefined;
        return val !== undefined;
      });
    },
    hasValidDetailOperations() {
      if (this.detailMode === 'off') return false;
      if (this.detailMode === 'add_line') {
        return Boolean(this.detailForm.detail_category_id);
      }
      return this.activeDetailFieldKeys.length > 0 && this.matchedEditableDetailRows.length > 0;
    },
    canSubmit() {
      if (this.submitting || !this.editableRecords.length) return false;
      const hasParent = this.activeParentFieldKeys.length > 0;
      const hasDetails = this.detailMode !== 'off';
      if (!hasParent && !hasDetails) return false;
      if (hasParent && !this.hasValidParentChanges) return false;
      if (hasDetails && !this.hasValidDetailOperations) return false;
      return true;
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.errorMsg = '';
        this.activeSectionTab = 'parent';
        const defaultField = this.availableFields[0]?.key || 'date';
        this.activeParentFieldKeys = [defaultField];
        this.parentValues = { [defaultField]: this.defaultValueForField(defaultField) };
        this.dateMenus = {};
        this.datePickerObjs = {};
        this.detailMode = 'off';
        this.recalculatePrices = true;
        this.activeDetailFieldKeys = [];
        this.resetDetailFilter();
        this.detailForm = defaultDetailForm();
        this.ensureAllOptionsLoaded();
      }
    },
  },
  methods: {
    normalizeMorphShort(raw) {
      if (!raw) return '';
      const s = String(raw);
      if (s.includes('FishType')) return 'FishType';
      if (s.includes('GuanoType')) return 'GuanoType';
      if (s.includes('PackageType')) return 'PackageType';
      return s;
    },
    getFieldDef(key) {
      return this.availableFields.find(f => f.key === key) || null;
    },
    isParentFieldActive(key) {
      return this.activeParentFieldKeys.includes(key);
    },
    defaultValueForField(key) {
      const t = this.getFieldDef(key)?.type;
      if (t === 'multiselect' || t === 'tags') return [];
      if (t === 'boolean') return true;
      return null;
    },
    toggleParentField(key) {
      if (this.isParentFieldActive(key)) {
        this.removeParentField(key);
        return;
      }
      this.activeParentFieldKeys.push(key);
      this.parentValues[key] = this.defaultValueForField(key);
      this.ensureOptionsForField(this.getFieldDef(key));
    },
    removeParentField(key) {
      this.activeParentFieldKeys = this.activeParentFieldKeys.filter(k => k !== key);
      delete this.parentValues[key];
      delete this.datePickerObjs[key];
    },
    clearParentFields() {
      this.activeParentFieldKeys = [];
      this.parentValues = {};
      this.datePickerObjs = {};
    },
    onParentDatePicked(fieldKey, val) {
      if (val) {
        this.parentValues[fieldKey] = normalizeYmd(val);
      }
      this.dateMenus[fieldKey] = false;
    },
    isRecordInvoiced(r) {
      if (!r) return false;
      return Boolean(
        r._is_invoiced ||
        r.invoice_id ||
        r.supplier_invoice_id ||
        r.client_invoice_id ||
        r.supplier_invoice?.id ||
        r.client_invoice?.id
      );
    },
    getStoreByKey(storeKey) {
      switch (storeKey) {
        case 'chargeCategory': return useChargeCategory();
        case 'productionCategory': return useProductionCategory();
        case 'shippingCategory': return useShippingCategory();
        case 'supplier': return useSupplier();
        case 'client': return useClient();
        case 'fishery': return useFishery();
        case 'ship': return useShip();
        case 'origin': return useOrigin();
        case 'truck': return useTruck();
        default: return null;
      }
    },
    getFieldOptions(def) {
      if (!def) return [];
      if (def.store === 'charge') return this.chargeOptions;
      const store = this.getStoreByKey(def.store);
      const list = store?.list || [];
      if (def.store === 'truck') {
        return list.map(t => ({ ...t, name: t.registration_plate || t.name || t.matricule || `#${t.id}` }));
      }
      return list;
    },
    getStockableItems(type) {
      const l = this.langCode;
      let list = [];
      if (type === 'FishType') list = useFishType()?.list || [];
      else if (type === 'GuanoType') list = useGuanoType()?.list || [];
      else if (type === 'PackageType') list = usePackageType()?.list || [];
      return list.map(it => ({
        ...it,
        _displayName: it[`name_${l}`] || it.name || it.name_in_invoice || `#${it.id}`,
      }));
    },
    async ensureOptionsForField(def) {
      if (!def || !def.store) return;
      if (def.store === 'charge') {
        if (this.chargeOptions.length) return;
        this.loadingOptions = true;
        try {
          const res = await axios.get('/api/charges/get_charges', { params: { per_page: 200 } });
          const rows = Array.isArray(res.data?.charges)
            ? res.data.charges
            : (Array.isArray(res.data?.data) ? res.data.data : (Array.isArray(res.data) ? res.data : []));
          this.chargeOptions = rows.map(c => {
            const trk = Array.isArray(c.reception_tracking_number)
              ? c.reception_tracking_number.filter(Boolean).join(', ')
              : (c.reception_tracking_number || c.tracking_number || '');
            const dt = c.date ? this.main.formateDate(c.date) : '';
            const sup = c.supplier?.name || '';
            return { ...c, _label: [`#${c.id}`, trk, dt, sup].filter(Boolean).join(' · ') };
          });
        } catch (e) {
          console.error('BulkUpdateDialog load charges error:', e);
        } finally {
          this.loadingOptions = false;
        }
        return;
      }
      const store = this.getStoreByKey(def.store);
      if (store && (!store.list || store.list.length === 0) && typeof store.fetch === 'function') {
        this.loadingOptions = true;
        try {
          await store.fetch();
        } catch (e) {
          console.error(`BulkUpdateDialog load ${def.store} error:`, e);
        } finally {
          this.loadingOptions = false;
        }
      }
    },
    async ensureAllOptionsLoaded() {
      const wh = useWarehouse();
      if (wh && (!wh.list || !wh.list.length) && typeof wh.fetchWarehouses === 'function') {
        try { await wh.fetchWarehouses(); } catch (_) {}
      }
      for (const fk of this.activeParentFieldKeys) {
        await this.ensureOptionsForField(this.getFieldDef(fk));
      }
    },
    extractFieldRaw(rec, def) {
      if (!rec || !def) return null;
      if (def.key === 'truck_ids') {
        if (Array.isArray(rec.trucks) && rec.trucks.length) return rec.trucks.map(t => Number(t.id ?? t)).filter(Boolean);
        if (Array.isArray(rec.truck_ids)) return rec.truck_ids.map(Number).filter(Boolean);
        return [];
      }
      if (def.type === 'tags') {
        const val = rec[def.key];
        if (Array.isArray(val)) return [...val];
        if (typeof val === 'string' && val.trim()) {
          try {
            const parsed = JSON.parse(val);
            if (Array.isArray(parsed)) return parsed;
          } catch (_) {}
          return val.split(',').map(s => s.trim()).filter(Boolean);
        }
        return [];
      }
      if (def.key === 'date') return normalizeYmd(rec.date) || null;
      if (def.type === 'select') {
        const rel = def.relKey ? rec[def.relKey] : null;
        return rec[def.key] ?? rel?.id ?? null;
      }
      if (def.key === 'observation') return rec.observation ?? rec.description ?? null;
      return rec[def.key] ?? null;
    },
    formatFieldValue(rec, def, raw) {
      if (!def) return '—';
      if (def.type === 'boolean') {
        if (raw === null || raw === undefined) return '—';
        return raw ? this.$t('yes') : this.$t('no');
      }
      if (def.key === 'date') return raw ? this.main.formateDate(raw) : '—';
      if (def.key === 'truck_ids') {
        if (Array.isArray(rec.trucks) && rec.trucks.length) {
          return rec.trucks.map(t => t.registration_plate || t.name || t.matricule || `#${t.id}`).join(', ');
        }
        return Array.isArray(raw) && raw.length ? raw.map(id => `#${id}`).join(', ') : '—';
      }
      if (def.type === 'tags') {
        return Array.isArray(raw) && raw.length ? raw.join(', ') : '—';
      }
      if (def.type === 'select') {
        const rel = def.relKey ? rec[def.relKey] : null;
        if (rel?.name) return rel[`name_${this.langCode}`] || rel.name;
        if (rel?.tracking_number) return `#${rel.id} · ${rel.tracking_number}`;
        if (raw !== null && raw !== undefined) {
          const opt = this.getFieldOptions(def).find(o => Number(o.id) === Number(raw));
          return opt ? (opt[def.itemTitle || 'name'] || opt.name || `#${raw}`) : `#${raw}`;
        }
        return '—';
      }
      if (def.type === 'enum') {
        const found = def.items?.find(i => i.value === raw);
        return found ? found.label : (raw || '—');
      }
      return raw !== null && raw !== undefined && raw !== '' ? String(raw) : '—';
    },
    getGroupedValuesForField(def) {
      if (!def) return [];
      const map = new Map();
      for (const rec of this.selectedRecords || []) {
        const raw = this.extractFieldRaw(rec, def);
        const label = this.formatFieldValue(rec, def, raw);
        const key = `${label}::${JSON.stringify(raw ?? null)}`;
        if (!map.has(key)) map.set(key, { key, label, rawValue: raw, count: 0 });
        map.get(key).count += 1;
      }
      return Array.from(map.values()).sort((a, b) => b.count - a.count);
    },
    applyGroupedParentValue(fieldKey, rawValue) {
      const def = this.getFieldDef(fieldKey);
      if (def?.type === 'date') {
        this.parentValues[fieldKey] = rawValue ? normalizeYmd(rawValue) : null;
        this.datePickerObjs[fieldKey] = rawValue ? new Date(`${normalizeYmd(rawValue)}T00:00:00`) : null;
      } else if (Array.isArray(rawValue)) {
        this.parentValues[fieldKey] = [...rawValue];
      } else {
        this.parentValues[fieldKey] = rawValue;
      }
    },
    resetDetailFilter() {
      this.detailFilter = {
        detail_category_id: null,
        stockable_type: null,
        stockable_id: null,
        warehouse_id: null,
        warehouse_operation: null,
      };
    },
    matchesDetailFilter(row) {
      const f = this.detailFilter;
      if (f.detail_category_id && Number(row.detailCategoryId) !== Number(f.detail_category_id)) return false;
      if (f.stockable_type) {
        if (f.stockable_type === 'text' && row.stockableType !== 'text') return false;
        if (f.stockable_type !== 'text' && row.stockableType !== f.stockable_type) return false;
      }
      if (f.stockable_id && Number(row.stockableId) !== Number(f.stockable_id)) return false;
      if (f.warehouse_id && Number(row.warehouseId) !== Number(f.warehouse_id)) return false;
      if (f.warehouse_operation && row.warehouseOperation !== f.warehouse_operation) return false;
      return true;
    },
    toggleDetailUpdateField(key) {
      const idx = this.activeDetailFieldKeys.indexOf(key);
      if (idx === -1) {
        this.activeDetailFieldKeys.push(key);
      } else {
        this.activeDetailFieldKeys.splice(idx, 1);
      }
    },
    showDetailInput(key) {
      if (this.detailMode === 'add_line') return true;
      return this.activeDetailFieldKeys.includes(key);
    },
    onDetailStockableTypeChange(val) {
      this.detailForm.stockable_id = null;
      if (val !== 'text') {
        this.detailForm.article_description = '';
      }
    },
    applyDetailSummaryChip(groupKey, rawValue, extra) {
      if (this.detailMode === 'off') {
        this.detailMode = 'update_matching';
      }
      if (this.detailMode === 'update_matching' && !this.activeDetailFieldKeys.includes(groupKey)) {
        this.activeDetailFieldKeys.push(groupKey);
      }
      if (groupKey === 'stockable' && extra) {
        this.detailForm.stockable_type = extra.stockable_type || 'text';
        this.detailForm.stockable_id = extra.stockable_type === 'text' ? null : (rawValue ?? null);
        this.detailForm.article_description = extra.stockable_type === 'text' ? (extra.article_description || '') : '';
        return;
      }
      this.detailForm[groupKey] = rawValue;
    },
    buildDetailPayloadObject(isCreate) {
      const src = this.detailForm;
      const include = (key) => isCreate || this.activeDetailFieldKeys.includes(key);
      const out = {};

      if (include('detail_category_id') && src.detail_category_id) {
        out.detail_category_id = Number(src.detail_category_id);
      }
      if (include('stockable')) {
        out.stockable_type = src.stockable_type || null;
        if (src.stockable_type && src.stockable_type !== 'text') {
          out.stockable_id = src.stockable_id ? Number(src.stockable_id) : null;
          out.article_description = null;
        } else {
          out.stockable_id = null;
          if (src.article_description) out.article_description = src.article_description;
        }
      }
      if (include('article_description') && !(include('stockable') && src.stockable_type !== 'text')) {
        out.article_description = src.article_description || null;
      }
      if (include('package_type_id')) {
        out.package_type_id = src.package_type_id ? Number(src.package_type_id) : null;
      }
      if (include('nbr_box')) {
        out.nbr_box = src.nbr_box !== null && src.nbr_box !== '' ? Number(src.nbr_box) : null;
      }
      if (include('weight')) {
        out.weight = src.weight !== null && src.weight !== '' ? Number(src.weight) : null;
      }
      if (this.module === 'charge' && include('weight_invoice')) {
        out.weight_invoice = src.weight_invoice !== null && src.weight_invoice !== '' ? Number(src.weight_invoice) : null;
      }
      if (include('unit_price')) {
        out.unit_price = src.unit_price !== null && src.unit_price !== '' ? Number(src.unit_price) : null;
      }
      if (include('total_price')) {
        out.total_price = src.total_price !== null && src.total_price !== '' ? Number(src.total_price) : null;
      }
      if (include('warehouse_id')) {
        out.warehouse_id = src.warehouse_id ? Number(src.warehouse_id) : null;
      }
      if (include('warehouse_operation')) {
        out.warehouse_operation = src.warehouse_operation || null;
      }
      if (include('truck_id')) {
        out.truck_id = src.truck_id ? Number(src.truck_id) : null;
      }
      if (this.module === 'charge' && include('supplier_id')) {
        out.supplier_id = src.supplier_id ? Number(src.supplier_id) : null;
      }

      return out;
    },
    close() {
      this.$emit('update:modelValue', false);
    },
    async submit() {
      if (!this.canSubmit) return;
      if (this.detailMode === 'add_line' && !this.detailForm.detail_category_id) {
        this.errorMsg = this.$t('bulk_add_line_requires_category');
        return;
      }

      this.submitting = true;
      this.errorMsg = '';
      try {
        const endpoint = MODULE_ENDPOINTS[this.module];
        const responseKey = MODULE_RESPONSE_KEYS[this.module];
        const ids = this.editableRecords.map(r => Number(r.id));

        const fieldsPayload = {};
        for (const fk of this.activeParentFieldKeys) {
          fieldsPayload[fk] = this.parentValues[fk] ?? null;
        }

        const body = { ids };
        if (Object.keys(fieldsPayload).length > 0) {
          body.fields = fieldsPayload;
        }

        if (this.detailMode === 'update_matching') {
          const cleanFilter = {};
          for (const [k, v] of Object.entries(this.detailFilter)) {
            if (v !== null && v !== '' && v !== undefined) {
              cleanFilter[k] = v;
            }
          }
          body.detail_operations = {
            mode: 'update_matching',
            recalculate_prices: this.recalculatePrices,
            filter: cleanFilter,
            updates: this.buildDetailPayloadObject(false),
          };
        } else if (this.detailMode === 'add_line') {
          body.detail_operations = {
            mode: 'add_line',
            recalculate_prices: this.recalculatePrices,
            new_detail: this.buildDetailPayloadObject(true),
          };
        }

        const res = await axios.post(endpoint, body);
        const updatedRecords = res.data?.records || res.data?.[responseKey] || [];
        this.$emit('updated', {
          updated_count: res.data?.updated_count ?? updatedRecords.length,
          detail_updated_count: res.data?.detail_updated_count ?? 0,
          detail_added_count: res.data?.detail_added_count ?? 0,
          skipped_invoiced_ids: res.data?.skipped_invoiced_ids || [],
          changed_fields: res.data?.changed_fields || Object.keys(fieldsPayload),
          warehouse_touched: Boolean(res.data?.warehouse_touched),
          records: updatedRecords,
          fields: fieldsPayload,
          detail_operations: body.detail_operations || null,
        });
        this.close();
      } catch (e) {
        this.errorMsg = e.response?.data?.message || e.message || 'Bulk update failed';
      } finally {
        this.submitting = false;
      }
    },
  },
};
</script>
