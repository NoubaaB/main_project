<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="onDialogModelUpdate"
    max-width="1240"
    persistent
    scrollable
  >
    <v-card class="bulk-dialog-card rounded-xl overflow-hidden" :style="dialogCssVars">
      <!-- ═══════════════════════════════════════════
           CLAUDE.md GRADIENT HERO HEADER
      ════════════════════════════════════════════ -->
      <div class="bulk-hero px-5 py-4" :style="{ background: heroGradient, color: '#fff' }">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3">
            <div class="bulk-hero-icon">
              <v-icon color="white" size="24">mdi-pencil-box-multiple-outline</v-icon>
            </div>
            <div>
              <div class="d-flex align-center flex-wrap ga-2">
                <span class="bulk-hero-title">{{ $t('bulk_edit') }}</span>
                <v-chip
                  size="x-small"
                  color="white"
                  variant="outlined"
                  class="font-weight-bold text-white"
                  style="border-color: rgba(255, 255, 255, 0.4);"
                >
                  {{ moduleLabel }}
                </v-chip>
              </div>
              <div class="text-caption mt-1" style="opacity: 0.92;">
                {{ selectedRecords.length }} {{ $t('selected') }}
                &bull; {{ checkedEditableRecords.length }} {{ $t('bulk_checked_short') }}
                &bull; {{ editableRecords.length }} {{ $t('editable') }}
                <span v-if="invoicedRecordsCount > 0">
                  &bull; {{ invoicedRecordsCount }} {{ $t('invoiced') }}
                </span>
              </div>
            </div>
          </div>

          <div class="d-flex align-center flex-wrap ga-2">
            <v-chip
              v-if="modifiedParentRecordsCount > 0"
              size="small"
              color="rgba(255, 255, 255, 0.2)"
              class="text-white font-weight-bold"
              prepend-icon="mdi-file-document-edit-outline"
            >
              {{ $t('bulk_summary_records_chip', { count: modifiedParentRecordsCount }) }}
            </v-chip>
            <v-chip
              v-if="detailHeroCounterChip"
              size="small"
              color="rgba(255, 255, 255, 0.2)"
              class="text-white font-weight-bold"
              prepend-icon="mdi-format-list-checks"
            >
              {{ detailHeroCounterChip }}
            </v-chip>
            <v-btn
              icon="mdi-close"
              variant="text"
              color="white"
              size="small"
              @click="close"
            ></v-btn>
          </div>
        </div>
      </div>

      <!-- ═══════════════════════════════════════════
           2-TAB NAVIGATION
      ════════════════════════════════════════════ -->
      <v-tabs
        v-model="activeSectionTab"
        :color="effectiveColor"
        density="comfortable"
        class="px-4 bulk-tabs-bar"
      >
        <v-tab value="parent" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-file-document-edit-outline</v-icon>
          <span>{{ $t('bulk_tab_record_fields') }}</span>
          <v-chip
            size="x-small"
            :color="modifiedParentRecordsCount > 0 ? 'success' : effectiveColor"
            variant="tonal"
            class="ml-2 font-weight-bold"
          >
            {{ modifiedParentRecordsCount > 0 ? $t('bulk_modified_count', { count: modifiedParentRecordsCount }) : selectedRecords.length }}
          </v-chip>
        </v-tab>

        <v-tab value="details" class="text-none font-weight-bold">
          <v-icon start size="18">mdi-format-list-checks</v-icon>
          <span>{{ detailTabLabel }}</span>
          <v-chip
            size="x-small"
            :color="hasPendingDetailChanges ? 'success' : effectiveColor"
            variant="tonal"
            class="ml-2 font-weight-bold"
          >
            <template v-if="detailMode === 'add_line'">+{{ checkedAddLineRecords.length }}</template>
            <template v-else-if="detailMode === 'update_matching' && modifiedDetailRowsCount > 0">
              {{ $t('bulk_modified_count', { count: modifiedDetailRowsCount }) }}
            </template>
            <template v-else>{{ detailRowsAll.length }}</template>
          </v-chip>
        </v-tab>
      </v-tabs>

      <!-- ═══════════════════════════════════════════
           SCROLLABLE DIALOG BODY
      ════════════════════════════════════════════ -->
      <v-card-text class="pa-4 pa-sm-5 bulk-dialog-body" style="max-height: 73vh;">
        <!-- Invoiced lock warning -->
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

        <!-- Production note-only mode info notice -->
        <v-alert
          v-if="isProductionNoteOnlyMode && rawInvoicedRecordsCount > 0"
          :color="effectiveColor"
          variant="tonal"
          density="compact"
          rounded="lg"
          class="mb-4"
          icon="mdi-note-edit-outline"
        >
          {{ $t('bulk_production_note_only_hint') }}
        </v-alert>

        <!-- Error Alert -->
        <v-alert
          v-if="errorMsg"
          type="error"
          variant="tonal"
          density="compact"
          rounded="lg"
          class="mb-4"
          closable
          @click:close="errorMsg = ''"
        >
          {{ errorMsg }}
        </v-alert>

        <!-- ══════════════════════════════════════════════════════════════════
             TAB 1: RECORD FIELDS (MASTER -> LIVE APPLIED TO CHECKED ROWS)
        ══════════════════════════════════════════════════════════════════ -->
        <div v-if="activeSectionTab === 'parent'">
          <!-- Step A: Select Fields to Change -->
          <div class="bulk-panel pa-3 pa-sm-4 rounded-xl mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <div class="bulk-step-badge" :style="stepBadgeStyle">A</div>
                <v-icon size="18" :color="effectiveColor">mdi-checkbox-multiple-marked-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_select_fields_to_update') }}</span>
              </div>

              <div class="d-flex align-center ga-2">
                <v-btn
                  v-if="activeParentFieldKeys.length < availableFields.length"
                  size="x-small"
                  variant="tonal"
                  :color="effectiveColor"
                  rounded
                  prepend-icon="mdi-select-all"
                  @click="selectAllParentFields"
                >
                  {{ $t('select_all') }}
                </v-btn>
                <v-btn
                  v-if="activeParentFieldKeys.length > 0"
                  size="x-small"
                  variant="text"
                  color="warning"
                  rounded
                  prepend-icon="mdi-close-circle-outline"
                  @click="clearParentFields"
                >
                  {{ $t('clear') }}
                </v-btn>
              </div>
            </div>

            <div class="d-flex flex-wrap ga-2">
              <v-chip
                v-for="def in availableFields"
                :key="'pf-chip-' + def.key"
                size="small"
                :color="isParentFieldActive(def.key) ? effectiveColor : undefined"
                :variant="isParentFieldActive(def.key) ? 'flat' : 'tonal'"
                :class="['cursor-pointer font-weight-medium', isParentFieldActive(def.key) ? 'text-white' : '']"
                @click="toggleParentField(def.key)"
              >
                <v-icon start size="14">{{ isParentFieldActive(def.key) ? 'mdi-check-circle' : def.icon }}</v-icon>
                <span>{{ def.label }}</span>
                <span v-if="def.required" class="ml-1 font-weight-bold">*</span>
                <v-chip
                  v-if="parentFieldModifiedCount(def.key) > 0"
                  size="x-small"
                  :color="isParentFieldActive(def.key) ? 'white' : 'success'"
                  :variant="isParentFieldActive(def.key) ? 'flat' : 'tonal'"
                  class="ml-1 font-weight-bold px-1"
                  style="height: 16px;"
                >
                  <span :style="isParentFieldActive(def.key) ? { color: effectiveColor } : {}">
                    {{ parentFieldModifiedCount(def.key) }}
                  </span>
                </v-chip>
              </v-chip>
            </div>
          </div>

          <!-- Guidance banner when no parent field selected yet -->
          <div
            v-if="activeParentFieldKeys.length === 0"
            class="bulk-hint-banner pa-3 px-4 rounded-xl mb-4 d-flex align-center ga-3"
          >
            <v-icon size="20" :color="effectiveColor">mdi-cursor-default-click-outline</v-icon>
            <span class="text-caption font-weight-medium">
              {{ $t('bulk_select_at_least_one_change') }}
            </span>
          </div>

          <!-- Step B: Master "Apply to All Checked Records" Control Grid -->
          <div v-else class="bulk-panel pa-4 rounded-xl mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center flex-wrap ga-2">
                <div class="bulk-step-badge" :style="stepBadgeStyle">B</div>
                <v-icon size="18" :color="effectiveColor">mdi-lightning-bolt-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_master_apply_title') }}</span>
                <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                  {{ $t('bulk_checked_count', { checked: checkedEditableRecords.length, total: editableRecords.length }) }}
                </v-chip>
              </div>

              <div class="d-flex align-center ga-2">
                <span class="text-caption text-medium-emphasis d-none d-md-inline">
                  {{ $t('bulk_master_input_hint') }}
                </span>
                <v-btn
                  v-if="modifiedParentRecordsCount > 0"
                  size="x-small"
                  variant="tonal"
                  color="warning"
                  rounded
                  prepend-icon="mdi-restore"
                  @click="restoreAllParentRows"
                >
                  {{ $t('bulk_restore_all') }}
                </v-btn>
              </div>
            </div>

            <v-row dense>
              <v-col
                v-for="fieldKey in activeParentFieldKeys"
                :key="'pm-' + fieldKey"
                cols="12"
                :sm="getParentMasterColSm(fieldKey)"
                :md="getParentMasterColMd(fieldKey)"
              >
                <div class="bulk-master-field-card pa-3 rounded-xl h-100 d-flex flex-column justify-space-between">
                  <div>
                    <div class="d-flex align-center justify-space-between ga-1 mb-2">
                      <div class="d-flex align-center ga-1 text-caption font-weight-bold">
                        <v-icon size="15" :color="effectiveColor">{{ getFieldDef(fieldKey)?.icon }}</v-icon>
                        <span>{{ getFieldDef(fieldKey)?.label }}</span>
                        <span v-if="getFieldDef(fieldKey)?.required" class="text-error">*</span>
                      </div>
                      <div class="d-flex align-center ga-1">
                        <v-btn
                          icon="mdi-arrow-down-bold-circle-outline"
                          size="x-small"
                          variant="text"
                          :color="effectiveColor"
                          :disabled="!canReapplyParentMaster(fieldKey)"
                          :title="$t('bulk_reapply_to_checked')"
                          @click="reapplyParentMaster(fieldKey)"
                        ></v-btn>
                        <v-btn
                          icon="mdi-close"
                          size="x-small"
                          variant="text"
                          :title="$t('bulk_remove_field')"
                          @click="removeParentField(fieldKey)"
                        ></v-btn>
                      </div>
                    </div>

                    <!-- Master Input (AddCharge Style) -->
                    <v-menu
                      v-if="getFieldDef(fieldKey)?.type === 'date'"
                      v-model="masterDateMenus[fieldKey]"
                      :close-on-content-click="false"
                      location="bottom"
                    >
                      <template #activator="{ props }">
                        <v-text-field
                          v-bind="props"
                          :model-value="parentMasterValues[fieldKey] ? main.formateDate(parentMasterValues[fieldKey]) : ''"
                          :label="getFieldDef(fieldKey).label"
                          :placeholder="$t('bulk_enter_or_pick_value')"
                          variant="outlined"
                          density="compact"
                          rounded
                          clearable
                          readonly
                          hide-details="auto"
                          :color="effectiveColor"
                          :prepend-inner-icon="getFieldDef(fieldKey).icon"
                          @click:clear="onParentMasterChange(fieldKey, null)"
                        ></v-text-field>
                      </template>
                      <v-card class="rounded-xl pa-2">
                        <DatePicker
                          v-model="masterDatePickerObjs[fieldKey]"
                          mode="date"
                          :color="vcalendarColor"
                          :max-date="new Date()"
                          :is-dark="main.is_dark"
                          :locale="main.lang?.short || 'en'"
                          @update:model-value="val => onParentMasterDatePicked(fieldKey, val)"
                        />
                      </v-card>
                    </v-menu>

                    <v-autocomplete
                      v-else-if="getFieldDef(fieldKey)?.type === 'select'"
                      :model-value="parentMasterValues[fieldKey]"
                      :items="getFieldOptions(getFieldDef(fieldKey))"
                      item-title="_displayName"
                      item-value="id"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      hide-details="auto"
                      :loading="loadingOptions"
                      :color="effectiveColor"
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    ></v-autocomplete>

                    <v-autocomplete
                      v-else-if="getFieldDef(fieldKey)?.type === 'multiselect'"
                      :model-value="parentMasterValues[fieldKey] || []"
                      :items="getFieldOptions(getFieldDef(fieldKey))"
                      item-title="_displayName"
                      item-value="id"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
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
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    >
                      <template #chip="{ props: chipProps, item }">
                        <v-chip v-bind="chipProps" :color="effectiveColor" variant="tonal" size="x-small">
                          {{ item.title }}
                        </v-chip>
                      </template>
                    </v-autocomplete>

                    <v-combobox
                      v-else-if="getFieldDef(fieldKey)?.type === 'tags'"
                      :model-value="parentMasterValues[fieldKey] || []"
                      :items="[]"
                      :delimiters="[',']"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      multiple
                      chips
                      closable-chips
                      hide-details="auto"
                      :color="effectiveColor"
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    >
                      <template #chip="{ props: chipProps, item }">
                        <v-chip v-bind="chipProps" :color="effectiveColor" variant="tonal" size="x-small">
                          {{ item.title }}
                        </v-chip>
                      </template>
                    </v-combobox>

                    <v-select
                      v-else-if="getFieldDef(fieldKey)?.type === 'enum'"
                      :model-value="parentMasterValues[fieldKey]"
                      :items="getFieldDef(fieldKey).items"
                      item-title="label"
                      item-value="value"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      hide-details="auto"
                      :color="effectiveColor"
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    ></v-select>

                    <v-text-field
                      v-else-if="getFieldDef(fieldKey)?.type === 'number'"
                      :model-value="parentMasterValues[fieldKey]"
                      type="number"
                      step="0.01"
                      min="0"
                      max="100"
                      suffix="%"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      hide-details="auto"
                      :color="effectiveColor"
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    ></v-text-field>

                    <v-select
                      v-else-if="getFieldDef(fieldKey)?.type === 'boolean'"
                      :model-value="parentMasterValues[fieldKey]"
                      :items="booleanItems"
                      item-title="label"
                      item-value="value"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      hide-details="auto"
                      :color="effectiveColor"
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    ></v-select>

                    <v-textarea
                      v-else
                      :model-value="parentMasterValues[fieldKey]"
                      :label="getFieldDef(fieldKey).label"
                      :placeholder="$t('bulk_enter_or_pick_value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      rows="1"
                      auto-grow
                      :maxlength="1000"
                      hide-details="auto"
                      :color="effectiveColor"
                      :prepend-inner-icon="getFieldDef(fieldKey).icon"
                      @update:model-value="val => onParentMasterChange(fieldKey, val)"
                    ></v-textarea>
                  </div>

                  <!-- Clickable Current Values Chips -->
                  <div class="mt-2 pt-2 bulk-dashed-top">
                    <div class="d-flex align-center justify-space-between mb-1">
                      <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                        <v-icon size="13" :color="effectiveColor">mdi-tag-multiple-outline</v-icon>
                        {{ $t('current_values') }}
                      </span>
                      <span class="text-caption text-medium-emphasis" style="font-size: 11px;">
                        {{ $t('click_to_fill') }}
                      </span>
                    </div>
                    <div class="d-flex flex-wrap ga-1">
                      <v-chip
                        v-for="group in getGroupedValuesForField(getFieldDef(fieldKey))"
                        :key="group.key"
                        size="x-small"
                        variant="tonal"
                        :color="effectiveColor"
                        class="cursor-pointer font-weight-medium"
                        @click="applyGroupedParentValue(fieldKey, group.rawValue)"
                      >
                        <span class="text-truncate" style="max-width: 150px;">{{ group.label }}</span>
                        <span class="ml-1 font-weight-bold">(&times;{{ group.count }})</span>
                      </v-chip>
                    </div>
                  </div>
                </div>
              </v-col>
            </v-row>
          </div>

          <!-- Step C: Interactive Selected Records Table (Always Visible) -->
          <div class="bulk-panel rounded-xl overflow-hidden">
            <div class="pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
              <div class="d-flex align-center flex-wrap ga-2">
                <div class="bulk-step-badge" :style="stepBadgeStyle">C</div>
                <v-icon size="18" :color="effectiveColor">mdi-table-edit</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_selected_records_table') }}</span>
                <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                  {{ checkedEditableRecords.length }} / {{ editableRecords.length }} {{ $t('bulk_checked_short') }}
                </v-chip>
                <v-chip
                  v-if="modifiedParentRecordsCount > 0"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('bulk_modified_count', { count: modifiedParentRecordsCount }) }}
                </v-chip>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <v-text-field
                  v-model="parentSearch"
                  :placeholder="$t('bulk_search_records_placeholder')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  hide-details
                  prepend-inner-icon="mdi-magnify"
                  :color="effectiveColor"
                  style="min-width: 260px; max-width: 340px;"
                ></v-text-field>

                <v-btn
                  size="x-small"
                  variant="tonal"
                  :color="effectiveColor"
                  rounded
                  :disabled="editableRecords.length === 0 || allEditableParentsChecked"
                  @click="checkAllEditableParents"
                >
                  {{ $t('bulk_check_all_editable') }}
                </v-btn>
                <v-btn
                  size="x-small"
                  variant="text"
                  color="warning"
                  rounded
                  :disabled="checkedEditableRecords.length === 0"
                  @click="uncheckAllParents"
                >
                  {{ $t('bulk_uncheck_all') }}
                </v-btn>
              </div>
            </div>

            <div class="bulk-table-scroll">
              <v-table density="compact" class="bulk-interactive-table">
                <thead>
                  <tr>
                    <th style="width: 44px;" class="text-center">
                      <v-checkbox-btn
                        :model-value="allEditableParentsChecked"
                        :indeterminate="someEditableParentsChecked && !allEditableParentsChecked"
                        :disabled="editableRecords.length === 0"
                        :color="effectiveColor"
                        @update:model-value="toggleAllEditableParents"
                      ></v-checkbox-btn>
                    </th>
                    <th style="min-width: 215px;">#ID &bull; {{ $t('tracking_number') }}</th>
                    <th style="min-width: 155px;">{{ $t('date') }} / {{ partnerHeaderLabel }}</th>
                    <th
                      v-for="fieldKey in activeParentFieldKeys"
                      :key="'pth-' + fieldKey"
                      :style="{ minWidth: getParentColMinWidth(fieldKey) }"
                    >
                      <div class="d-flex align-center ga-1">
                        <v-icon size="14" :color="effectiveColor">{{ getFieldDef(fieldKey)?.icon }}</v-icon>
                        <span>{{ getFieldDef(fieldKey)?.label }}</span>
                        <span v-if="getFieldDef(fieldKey)?.required" class="text-error">*</span>
                      </div>
                    </th>
                    <th style="width: 110px;" class="text-center">{{ $t('status') }}</th>
                    <th style="width: 52px;" class="text-center">{{ $t('actions') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="filteredParentRecords.length === 0">
                    <td :colspan="5 + activeParentFieldKeys.length" class="text-center py-6 text-caption text-medium-emphasis">
                      {{ $t('bulk_no_matching_records') }}
                    </td>
                  </tr>

                  <tr
                    v-for="rec in paginatedParentRecords"
                    :key="'pr-' + rec.id"
                    :class="{
                      'bulk-row-locked': !isRecordEditable(rec),
                      'bulk-row-checked': isRecordEditable(rec) && isParentRecordChecked(rec.id),
                      'bulk-row-modified': isRecordEditable(rec) && isParentRowModified(rec.id),
                    }"
                  >
                    <!-- Checkbox -->
                    <td class="text-center">
                      <v-checkbox-btn
                        v-if="isRecordEditable(rec)"
                        :model-value="isParentRecordChecked(rec.id)"
                        :color="effectiveColor"
                        @update:model-value="val => setParentRecordChecked(rec.id, val)"
                      ></v-checkbox-btn>
                      <v-tooltip v-else location="top">
                        <template #activator="{ props }">
                          <v-icon v-bind="props" size="18" color="warning">mdi-lock</v-icon>
                        </template>
                        <span>{{ $t('invoiced') }}</span>
                      </v-tooltip>
                    </td>

                    <!-- #ID & Tracking -->
                    <td>
                      <div class="d-flex align-center ga-1">
                        <span class="font-weight-bold text-body-2">#{{ rec.id }}</span>
                        <v-chip
                          v-if="isParentRowModified(rec.id)"
                          size="x-small"
                          color="success"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ $t('bulk_modified_badge') }}
                        </v-chip>
                      </div>
                      <div class="text-caption text-medium-emphasis text-truncate" style="max-width: 210px;">
                        {{ getRecordTrackingSummary(rec) }}
                      </div>
                    </td>

                    <!-- Context Date / Partner / Totals -->
                    <td>
                      <div class="text-caption font-weight-medium">
                        {{ rec.date ? main.formateDate(rec.date) : '—' }}
                        &bull; {{ getRecordPartnerSummary(rec) }}
                      </div>
                      <div class="text-caption text-medium-emphasis fnm-currency-num">
                        {{ main.formatDisplayNumber(rec.total_weight || 0) }} Kg
                        &bull; {{ main.formatDisplayNumber(rec.total_price || 0) }} {{ main.currency }}
                      </div>
                    </td>

                    <!-- Interactive Row Inputs for Active Fields -->
                    <td
                      v-for="fieldKey in activeParentFieldKeys"
                      :key="'pcell-' + rec.id + '-' + fieldKey"
                      :class="{
                        'bulk-cell-modified': isParentCellModified(rec.id, fieldKey),
                        'bulk-cell-error': isParentCellInvalid(rec.id, fieldKey),
                      }"
                    >
                      <template v-if="getFieldDef(fieldKey)">
                        <!-- Date Cell -->
                        <v-menu
                          v-if="getFieldDef(fieldKey).type === 'date'"
                          v-model="rowDateMenus[rec.id + ':' + fieldKey]"
                          :close-on-content-click="false"
                          location="bottom"
                        >
                          <template #activator="{ props }">
                            <v-text-field
                              v-bind="props"
                              :model-value="getParentDraftVal(rec.id, fieldKey) ? main.formateDate(getParentDraftVal(rec.id, fieldKey)) : ''"
                              variant="outlined"
                              density="compact"
                              rounded
                              readonly
                              :clearable="isRecordEditable(rec) && !getFieldDef(fieldKey).required"
                              :disabled="!isRecordEditable(rec)"
                              :error="isParentCellInvalid(rec.id, fieldKey)"
                              hide-details="auto"
                              :color="effectiveColor"
                              prepend-inner-icon="mdi-calendar"
                              @click="prepareRowDatePicker(rec.id, fieldKey)"
                              @click:clear="onParentRowInput(rec.id, fieldKey, null)"
                            ></v-text-field>
                          </template>
                          <v-card v-if="isRecordEditable(rec)" class="rounded-xl pa-2">
                            <DatePicker
                              v-model="rowDatePickerObjs[rec.id + ':' + fieldKey]"
                              mode="date"
                              :color="vcalendarColor"
                              :max-date="new Date()"
                              :is-dark="main.is_dark"
                              :locale="main.lang?.short || 'en'"
                              @update:model-value="val => onParentRowDatePicked(rec.id, fieldKey, val)"
                            />
                          </v-card>
                        </v-menu>

                        <!-- Select / Autocomplete Cell -->
                        <v-autocomplete
                          v-else-if="getFieldDef(fieldKey).type === 'select'"
                          :model-value="getParentDraftVal(rec.id, fieldKey)"
                          :items="getFieldOptions(getFieldDef(fieldKey))"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="isRecordEditable(rec) && !getFieldDef(fieldKey).required"
                          :disabled="!isRecordEditable(rec)"
                          :error="isParentCellInvalid(rec.id, fieldKey)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        ></v-autocomplete>

                        <!-- MultiSelect Trucks Cell -->
                        <v-autocomplete
                          v-else-if="getFieldDef(fieldKey).type === 'multiselect'"
                          :model-value="getParentDraftVal(rec.id, fieldKey) || []"
                          :items="getFieldOptions(getFieldDef(fieldKey))"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="isRecordEditable(rec)"
                          :disabled="!isRecordEditable(rec)"
                          multiple
                          chips
                          :closable-chips="isRecordEditable(rec)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        >
                          <template #chip="{ props: chipProps, item }">
                            <v-chip v-bind="chipProps" :color="effectiveColor" variant="tonal" size="x-small">
                              {{ item.title }}
                            </v-chip>
                          </template>
                        </v-autocomplete>

                        <!-- Tracking Tags Combobox Cell -->
                        <v-combobox
                          v-else-if="getFieldDef(fieldKey).type === 'tags'"
                          :model-value="getParentDraftVal(rec.id, fieldKey) || []"
                          :items="[]"
                          :delimiters="[',']"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="isRecordEditable(rec)"
                          :disabled="!isRecordEditable(rec)"
                          multiple
                          chips
                          :closable-chips="isRecordEditable(rec)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        >
                          <template #chip="{ props: chipProps, item }">
                            <v-chip v-bind="chipProps" :color="effectiveColor" variant="tonal" size="x-small">
                              {{ item.title }}
                            </v-chip>
                          </template>
                        </v-combobox>

                        <!-- Enum Select Cell -->
                        <v-select
                          v-else-if="getFieldDef(fieldKey).type === 'enum'"
                          :model-value="getParentDraftVal(rec.id, fieldKey)"
                          :items="getFieldDef(fieldKey).items"
                          item-title="label"
                          item-value="value"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="isRecordEditable(rec)"
                          :disabled="!isRecordEditable(rec)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        ></v-select>

                        <!-- Number Cell (tva_rate) -->
                        <v-text-field
                          v-else-if="getFieldDef(fieldKey).type === 'number'"
                          :model-value="getParentDraftVal(rec.id, fieldKey)"
                          type="number"
                          step="0.01"
                          min="0"
                          max="100"
                          suffix="%"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="isRecordEditable(rec)"
                          :disabled="!isRecordEditable(rec)"
                          :error="isParentCellInvalid(rec.id, fieldKey)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        ></v-text-field>

                        <!-- Boolean Cell -->
                        <v-select
                          v-else-if="getFieldDef(fieldKey).type === 'boolean'"
                          :model-value="getParentDraftVal(rec.id, fieldKey)"
                          :items="booleanItems"
                          item-title="label"
                          item-value="value"
                          variant="outlined"
                          density="compact"
                          rounded
                          :disabled="!isRecordEditable(rec)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        ></v-select>

                        <!-- Text / Observation Cell -->
                        <v-textarea
                          v-else
                          :model-value="getParentDraftVal(rec.id, fieldKey)"
                          variant="outlined"
                          density="compact"
                          rounded
                          rows="1"
                          auto-grow
                          :maxlength="1000"
                          :clearable="isRecordEditable(rec)"
                          :disabled="!isRecordEditable(rec)"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onParentRowInput(rec.id, fieldKey, val)"
                        ></v-textarea>

                        <!-- Original hint under modified cell -->
                        <div
                          v-if="isParentCellModified(rec.id, fieldKey)"
                          class="text-caption text-medium-emphasis mt-1 text-truncate"
                          style="font-size: 10px; max-width: 210px;"
                        >
                          {{ $t('bulk_was_label') }}: {{ formatParentOriginalCell(rec, fieldKey) }}
                        </div>
                        <div
                          v-if="isParentCellInvalid(rec.id, fieldKey)"
                          class="text-caption text-error mt-1"
                          style="font-size: 10px;"
                        >
                          {{ $t('bulk_required_field_invalid') }}
                        </div>
                      </template>
                    </td>

                    <!-- Status Chip -->
                    <td class="text-center">
                      <v-chip
                        v-if="!isRecordEditable(rec)"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        prepend-icon="mdi-lock"
                      >
                        {{ $t('invoiced') }}
                      </v-chip>
                      <v-chip
                        v-else-if="isParentRowModified(rec.id)"
                        size="x-small"
                        color="success"
                        variant="tonal"
                        prepend-icon="mdi-pencil-outline"
                      >
                        {{ $t('bulk_modified_badge') }}
                      </v-chip>
                      <v-chip v-else size="x-small" :color="effectiveColor" variant="tonal">
                        {{ $t('editable') }}
                      </v-chip>
                    </td>

                    <!-- Row Restore -->
                    <td class="text-center">
                      <v-btn
                        v-if="isParentRowModified(rec.id)"
                        icon="mdi-restore"
                        size="x-small"
                        variant="text"
                        :color="effectiveColor"
                        :title="$t('bulk_restore_row')"
                        @click="restoreParentRow(rec.id)"
                      ></v-btn>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </div>

            <!-- Parent Table Pagination -->
            <div
              v-if="filteredParentRecords.length > parentPageSize"
              class="pa-2 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-t"
            >
              <span class="text-caption text-medium-emphasis">
                {{ $t('bulk_pagination_showing', parentPaginationRange) }}
              </span>
              <div class="d-flex align-center ga-1">
                <v-btn
                  size="x-small"
                  variant="tonal"
                  :color="effectiveColor"
                  rounded
                  icon="mdi-chevron-left"
                  :disabled="parentPage <= 1"
                  @click="parentPage--"
                ></v-btn>
                <span class="text-caption font-weight-bold px-2">
                  {{ $t('page') }} {{ parentPage }} {{ $t('of') }} {{ parentTotalPages }}
                </span>
                <v-btn
                  size="x-small"
                  variant="tonal"
                  :color="effectiveColor"
                  rounded
                  icon="mdi-chevron-right"
                  :disabled="parentPage >= parentTotalPages"
                  @click="parentPage++"
                ></v-btn>
              </div>
            </div>
          </div>
        </div>

        <!-- ══════════════════════════════════════════════════════════════════
             TAB 2: DETAIL LINES (DETAIL CHARGE / PRODUCTION / SHIPPING)
        ══════════════════════════════════════════════════════════════════ -->
        <div v-else>
          <!-- Mode Selector + Recalculate Switch + Live Impact KPI Strip -->
          <div class="bulk-panel pa-3 pa-sm-4 rounded-xl mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-3">
              <v-btn-toggle
                :model-value="detailMode"
                mandatory
                density="compact"
                rounded="lg"
                :color="effectiveColor"
                variant="outlined"
                class="bulk-mode-toggle"
                @update:model-value="onDetailModeChange"
              >
                <v-btn value="update_matching" size="small" class="text-none font-weight-bold">
                  <v-icon start size="16">mdi-pencil-outline</v-icon>
                  {{ $t('bulk_detail_mode_update') }}
                </v-btn>
                <v-btn value="add_line" size="small" class="text-none font-weight-bold">
                  <v-icon start size="16">mdi-plus-box-outline</v-icon>
                  {{ $t('bulk_detail_mode_add') }}
                </v-btn>
                <v-btn value="off" size="small" class="text-none font-weight-bold">
                  <v-icon start size="16">mdi-cancel</v-icon>
                  {{ $t('bulk_detail_mode_off') }}
                </v-btn>
              </v-btn-toggle>

              <div class="d-flex align-center flex-wrap ga-3">
                <v-switch
                  v-if="detailMode !== 'off'"
                  :model-value="recalculatePrices"
                  :color="effectiveColor"
                  density="compact"
                  hide-details
                  inset
                  :label="$t('bulk_recalculate_prices')"
                  @update:model-value="onToggleRecalculatePrices"
                ></v-switch>
              </div>
            </div>

            <div v-if="detailMode !== 'off'" class="text-caption text-medium-emphasis mt-2">
              {{ $t('bulk_recalculate_prices_hint') }}
            </div>

            <!-- Live Impact KPI Strip -->
            <div class="d-flex align-center flex-wrap ga-2 mt-3 pt-3 bulk-dashed-top">
              <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1 mr-1">
                <v-icon size="15" :color="effectiveColor">mdi-chart-timeline-variant</v-icon>
                {{ $t('bulk_detail_impact_kpi') }}:
              </span>

              <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                <template v-if="detailMode === 'add_line'">
                  {{ detailTotalsSummary.count }} {{ $t('detail_lines') }} &rarr; {{ detailTotalsSummary.count + checkedAddLineRecords.length }} {{ $t('detail_lines') }}
                </template>
                <template v-else>
                  {{ detailImpactSummary.targetCount }} / {{ editableDetailRowsAll.length }} {{ $t('detail_lines') }}
                </template>
              </v-chip>

              <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold fnm-currency-num">
                {{ $t('weight') }}: {{ main.formatDisplayNumber(detailImpactSummary.currentWeight) }} Kg
                <template v-if="Math.abs(detailImpactSummary.weightDelta) >= 0.01">
                  &rarr; {{ main.formatDisplayNumber(detailImpactSummary.projectedWeight) }} Kg
                  ({{ detailImpactSummary.weightDelta > 0 ? '+' : '' }}{{ main.formatDisplayNumber(detailImpactSummary.weightDelta) }})
                </template>
              </v-chip>

              <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold fnm-currency-num">
                {{ $t('total_price') }}: {{ main.formatDisplayNumber(detailImpactSummary.currentPrice) }} {{ main.currency }}
                <template v-if="Math.abs(detailImpactSummary.priceDelta) >= 0.01">
                  &rarr; {{ main.formatDisplayNumber(detailImpactSummary.projectedPrice) }} {{ main.currency }}
                  ({{ detailImpactSummary.priceDelta > 0 ? '+' : '' }}{{ main.formatDisplayNumber(detailImpactSummary.priceDelta) }})
                </template>
              </v-chip>
            </div>
          </div>

          <!-- ─────────────────────────────────────────────
               MODE A: EDIT EXISTING DETAIL LINES
          ────────────────────────────────────────────── -->
          <template v-if="detailMode === 'update_matching'">
            <!-- Step 1: Target Detail Filter Bar (dynamically filters & auto-checks matching editable rows) -->
            <div class="bulk-panel pa-3 pa-sm-4 rounded-xl mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="bulk-step-badge" :style="stepBadgeStyle">1</div>
                  <v-icon size="18" :color="effectiveColor">mdi-filter-variant</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_target_filter') }}</span>
                </div>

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
                    prepend-icon="mdi-filter-off-outline"
                    @click="resetDetailFilter(true)"
                  >
                    {{ $t('bulk_detail_filter_all') }}
                  </v-btn>
                </div>
              </div>

              <v-row dense>
                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    :model-value="detailFilter.detail_category_id"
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
                    prepend-inner-icon="mdi-layers-outline"
                    @update:model-value="val => onDetailFilterFieldChange('detail_category_id', val)"
                  ></v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-select
                    :model-value="detailFilter.stockable_type"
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
                    prepend-inner-icon="mdi-shape-plus-outline"
                    @update:model-value="val => onDetailFilterTypeChange(val)"
                  ></v-select>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    :model-value="detailFilter.stockable_id"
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
                    prepend-inner-icon="mdi-fish"
                    @update:model-value="val => onDetailFilterFieldChange('stockable_id', val)"
                  ></v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    :model-value="detailFilter.warehouse_id"
                    :items="warehouseOptions"
                    item-title="_displayName"
                    item-value="id"
                    :label="$t('warehouse')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-warehouse"
                    @update:model-value="val => onDetailFilterFieldChange('warehouse_id', val)"
                  ></v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-select
                    :model-value="detailFilter.warehouse_operation"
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
                    prepend-inner-icon="mdi-transfer"
                    @update:model-value="val => onDetailFilterFieldChange('warehouse_operation', val)"
                  ></v-select>
                </v-col>
              </v-row>
            </div>

            <!-- Step 2: Detail Fields Selector Strip -->
            <div class="bulk-panel pa-3 pa-sm-4 rounded-xl mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="bulk-step-badge" :style="stepBadgeStyle">2</div>
                  <v-icon size="18" :color="effectiveColor">mdi-tune-variant</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_fields_to_update') }}</span>
                </div>
                <div class="d-flex align-center ga-2">
                  <v-btn
                    v-if="activeDetailFieldKeys.length < availableDetailFields.length"
                    size="x-small"
                    variant="tonal"
                    :color="effectiveColor"
                    rounded
                    prepend-icon="mdi-select-all"
                    @click="selectAllDetailFields"
                  >
                    {{ $t('select_all') }}
                  </v-btn>
                  <v-btn
                    v-if="activeDetailFieldKeys.length > 0"
                    variant="text"
                    size="x-small"
                    color="warning"
                    rounded
                    prepend-icon="mdi-close-circle-outline"
                    @click="clearDetailFields"
                  >
                    {{ $t('clear') }}
                  </v-btn>
                </div>
              </div>

              <div class="d-flex flex-wrap ga-2">
                <v-chip
                  v-for="df in availableDetailFields"
                  :key="'df-chip-' + df.key"
                  size="small"
                  :color="activeDetailFieldKeys.includes(df.key) ? effectiveColor : undefined"
                  :variant="activeDetailFieldKeys.includes(df.key) ? 'flat' : 'tonal'"
                  :class="['cursor-pointer font-weight-medium', activeDetailFieldKeys.includes(df.key) ? 'text-white' : '']"
                  @click="toggleDetailUpdateField(df.key)"
                >
                  <v-icon start size="14">{{ activeDetailFieldKeys.includes(df.key) ? 'mdi-check-circle' : df.icon }}</v-icon>
                  <span>{{ df.label }}</span>
                  <v-chip
                    v-if="detailFieldModifiedCount(df.key) > 0"
                    size="x-small"
                    :color="activeDetailFieldKeys.includes(df.key) ? 'white' : 'success'"
                    :variant="activeDetailFieldKeys.includes(df.key) ? 'flat' : 'tonal'"
                    class="ml-1 font-weight-bold px-1"
                    style="height: 16px;"
                  >
                    <span :style="activeDetailFieldKeys.includes(df.key) ? { color: effectiveColor } : {}">
                      {{ detailFieldModifiedCount(df.key) }}
                    </span>
                  </v-chip>
                </v-chip>
              </div>
            </div>

            <!-- Step 3: Master Detail Input Grid (Live Applied to Checked Detail Rows) -->
            <div v-if="activeDetailFieldKeys.length > 0" class="bulk-panel pa-4 rounded-xl mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center flex-wrap ga-2">
                  <div class="bulk-step-badge" :style="stepBadgeStyle">3</div>
                  <v-icon size="18" :color="effectiveColor">mdi-lightning-bolt-outline</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_master_title') }}</span>
                  <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                    {{ $t('bulk_checked_count', { checked: checkedEditableDetailRows.length, total: matchedEditableDetailRows.length }) }}
                  </v-chip>
                </div>

                <v-btn
                  v-if="modifiedDetailRowsCount > 0"
                  size="x-small"
                  variant="tonal"
                  color="warning"
                  rounded
                  prepend-icon="mdi-restore"
                  @click="restoreAllDetailRows"
                >
                  {{ $t('bulk_restore_all') }}
                </v-btn>
              </div>

              <v-row dense>
                <v-col
                  v-for="dk in activeDetailFieldKeys"
                  :key="'dm-' + dk"
                  cols="12"
                  :sm="dk === 'stockable' ? 12 : 6"
                  :md="dk === 'stockable' ? 8 : 4"
                >
                  <div class="bulk-master-field-card pa-3 rounded-xl h-100 d-flex flex-column justify-space-between">
                    <div>
                      <div class="d-flex align-center justify-space-between ga-1 mb-2">
                        <div class="d-flex align-center ga-1 text-caption font-weight-bold">
                          <v-icon size="15" :color="effectiveColor">{{ getDetailFieldDef(dk)?.icon }}</v-icon>
                          <span>{{ getDetailFieldDef(dk)?.label }}</span>
                        </div>
                        <div class="d-flex align-center ga-1">
                          <v-btn
                            icon="mdi-arrow-down-bold-circle-outline"
                            size="x-small"
                            variant="text"
                            :color="effectiveColor"
                            :disabled="!canReapplyDetailMaster(dk)"
                            :title="$t('bulk_reapply_to_checked')"
                            @click="reapplyDetailMaster(dk)"
                          ></v-btn>
                          <v-btn
                            icon="mdi-close"
                            size="x-small"
                            variant="text"
                            :title="$t('bulk_remove_field')"
                            @click="removeDetailField(dk)"
                          ></v-btn>
                        </div>
                      </div>

                      <!-- Detail Category -->
                      <v-autocomplete
                        v-if="dk === 'detail_category_id'"
                        :model-value="detailMasterValues.detail_category_id"
                        :items="detailCategoryOptions"
                        item-title="_displayName"
                        item-value="id"
                        :label="$t('detail_category')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-layers-outline"
                        @update:model-value="val => onDetailMasterChange('detail_category_id', val)"
                      ></v-autocomplete>

                      <!-- Stockable (Article Kind + Article / Text Description) -->
                      <div v-else-if="dk === 'stockable'">
                        <v-row dense>
                          <v-col cols="12" sm="5">
                            <v-select
                              :model-value="detailMasterValues.stockable_type"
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
                              prepend-inner-icon="mdi-shape-plus-outline"
                              @update:model-value="onDetailMasterStockableTypeChange"
                            ></v-select>
                          </v-col>
                          <v-col cols="12" sm="7">
                            <v-text-field
                              v-if="detailMasterValues.stockable_type === 'text'"
                              :model-value="detailMasterValues.article_description"
                              :label="$t('article_description')"
                              :placeholder="$t('bulk_enter_or_pick_value')"
                              variant="outlined"
                              density="compact"
                              rounded
                              clearable
                              :maxlength="1000"
                              hide-details="auto"
                              :color="effectiveColor"
                              prepend-inner-icon="mdi-text-short"
                              @update:model-value="onDetailMasterArticleDescChange"
                            ></v-text-field>
                            <v-autocomplete
                              v-else
                              :model-value="detailMasterValues.stockable_id"
                              :items="getStockableItems(detailMasterValues.stockable_type)"
                              item-title="_displayName"
                              item-value="id"
                              :label="$t('article')"
                              :placeholder="$t('bulk_select_article_to_apply')"
                              :disabled="!detailMasterValues.stockable_type"
                              variant="outlined"
                              density="compact"
                              rounded
                              clearable
                              hide-details="auto"
                              :color="effectiveColor"
                              prepend-inner-icon="mdi-fish"
                              @update:model-value="onDetailMasterStockableIdChange"
                            ></v-autocomplete>
                          </v-col>
                        </v-row>
                      </div>

                      <!-- Package Type -->
                      <v-autocomplete
                        v-else-if="dk === 'package_type_id'"
                        :model-value="detailMasterValues.package_type_id"
                        :items="packageTypeOptions"
                        item-title="_displayName"
                        item-value="id"
                        :label="$t('package_type')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-package-variant-closed"
                        @update:model-value="val => onDetailMasterChange('package_type_id', val)"
                      ></v-autocomplete>

                      <!-- Numeric Fields -->
                      <v-text-field
                        v-else-if="dk === 'nbr_box'"
                        :model-value="detailMasterValues.nbr_box"
                        type="number"
                        step="1"
                        min="0"
                        :label="$t('nbr_boxes')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-cube-outline"
                        @update:model-value="val => onDetailMasterChange('nbr_box', val)"
                      ></v-text-field>

                      <v-text-field
                        v-else-if="dk === 'weight'"
                        :model-value="detailMasterValues.weight"
                        type="number"
                        step="0.01"
                        min="0"
                        suffix="Kg"
                        :label="$t('weight')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-weight-kilogram"
                        @update:model-value="val => onDetailMasterChange('weight', val)"
                      ></v-text-field>

                      <v-text-field
                        v-else-if="dk === 'weight_invoice'"
                        :model-value="detailMasterValues.weight_invoice"
                        type="number"
                        step="0.01"
                        min="0"
                        suffix="Kg"
                        :label="$t('weight_invoice')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-scale-balance"
                        @update:model-value="val => onDetailMasterChange('weight_invoice', val)"
                      ></v-text-field>

                      <v-text-field
                        v-else-if="dk === 'unit_price'"
                        :model-value="detailMasterValues.unit_price"
                        type="number"
                        step="0.01"
                        min="0"
                        :suffix="main.currency"
                        :label="$t('unit_price')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-currency-usd"
                        @update:model-value="val => onDetailMasterChange('unit_price', val)"
                      ></v-text-field>

                      <v-text-field
                        v-else-if="dk === 'total_price'"
                        :model-value="detailMasterValues.total_price"
                        type="number"
                        step="0.01"
                        min="0"
                        :suffix="main.currency"
                        :label="$t('total_price')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-cash-multiple"
                        @update:model-value="val => onDetailMasterChange('total_price', val)"
                      ></v-text-field>

                      <!-- Warehouse -->
                      <v-autocomplete
                        v-else-if="dk === 'warehouse_id'"
                        :model-value="detailMasterValues.warehouse_id"
                        :items="detailMasterWarehouseOptions"
                        item-title="_displayName"
                        item-value="id"
                        :label="$t('warehouse')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        :hint="detailMasterRegimeHintText"
                        :persistent-hint="Boolean(detailMasterRegimeHintText)"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-warehouse"
                        @update:model-value="val => onDetailMasterChange('warehouse_id', val)"
                      ></v-autocomplete>

                      <!-- Warehouse Operation -->
                      <v-select
                        v-else-if="dk === 'warehouse_operation'"
                        :model-value="detailMasterValues.warehouse_operation"
                        :items="warehouseOperationItems"
                        item-title="label"
                        item-value="value"
                        :label="$t('warehouse_operation')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-transfer"
                        @update:model-value="val => onDetailMasterChange('warehouse_operation', val)"
                      ></v-select>

                      <!-- Truck -->
                      <v-autocomplete
                        v-else-if="dk === 'truck_id'"
                        :model-value="detailMasterValues.truck_id"
                        :items="truckOptions"
                        item-title="_displayName"
                        item-value="id"
                        :label="$t('truck')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-truck"
                        @update:model-value="val => onDetailMasterChange('truck_id', val)"
                      ></v-autocomplete>

                      <!-- Detail Supplier (Charge only) -->
                      <v-autocomplete
                        v-else-if="dk === 'supplier_id'"
                        :model-value="detailMasterValues.supplier_id"
                        :items="supplierOptions"
                        item-title="_displayName"
                        item-value="id"
                        :label="$t('detail_supplier')"
                        :placeholder="$t('bulk_enter_or_pick_value')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        hide-details="auto"
                        :color="effectiveColor"
                        prepend-inner-icon="mdi-account"
                        @update:model-value="val => onDetailMasterChange('supplier_id', val)"
                      ></v-autocomplete>
                    </div>

                    <!-- Clickable Current Detail Values Chips -->
                    <div
                      v-if="getGroupedValuesForDetailField(dk).length > 0"
                      class="mt-2 pt-2 bulk-dashed-top"
                    >
                      <div class="d-flex align-center justify-space-between mb-1">
                        <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                          <v-icon size="13" :color="effectiveColor">mdi-tag-multiple-outline</v-icon>
                          {{ $t('current_values') }}
                        </span>
                        <span class="text-caption text-medium-emphasis" style="font-size: 11px;">
                          {{ $t('click_to_fill') }}
                        </span>
                      </div>
                      <div class="d-flex flex-wrap ga-1">
                        <v-chip
                          v-for="chip in getGroupedValuesForDetailField(dk)"
                          :key="chip.chipKey"
                          size="x-small"
                          variant="tonal"
                          :color="effectiveColor"
                          class="cursor-pointer font-weight-medium"
                          @click="applyDetailMasterChip(dk, chip.rawValue, chip.extra)"
                        >
                          <span class="text-truncate" style="max-width: 150px;">{{ chip.text }}</span>
                          <span class="ml-1 font-weight-bold">(&times;{{ chip.count }})</span>
                        </v-chip>
                      </div>
                    </div>
                  </div>
                </v-col>
              </v-row>
            </div>

            <!-- Step 4: Live Detail Lines Interactive Table -->
            <div class="bulk-panel rounded-xl overflow-hidden">
              <div class="pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
                <div class="d-flex align-center flex-wrap ga-2">
                  <div class="bulk-step-badge" :style="stepBadgeStyle">4</div>
                  <v-icon size="18" :color="effectiveColor">mdi-format-list-bulleted-square</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_lines_table') }}</span>
                  <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                    {{ checkedEditableDetailRows.length }} / {{ matchedEditableDetailRows.length }} {{ $t('bulk_checked_short') }}
                  </v-chip>
                  <v-chip
                    v-if="modifiedDetailRowsCount > 0"
                    size="x-small"
                    color="success"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ $t('bulk_modified_count', { count: modifiedDetailRowsCount }) }}
                  </v-chip>
                </div>

                <div class="d-flex align-center flex-wrap ga-2">
                  <v-text-field
                    v-model="detailSearch"
                    :placeholder="$t('bulk_search_details_placeholder')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details
                    prepend-inner-icon="mdi-magnify"
                    :color="effectiveColor"
                    style="min-width: 260px; max-width: 340px;"
                  ></v-text-field>

                  <v-btn
                    size="x-small"
                    variant="tonal"
                    :color="effectiveColor"
                    rounded
                    :disabled="matchedEditableDetailRows.length === 0 || allMatchedEditableDetailsChecked"
                    @click="checkAllMatchedEditableDetails"
                  >
                    {{ $t('bulk_check_all_editable') }}
                  </v-btn>
                  <v-btn
                    size="x-small"
                    variant="text"
                    color="warning"
                    rounded
                    :disabled="checkedEditableDetailRows.length === 0"
                    @click="uncheckAllDetails"
                  >
                    {{ $t('bulk_uncheck_all') }}
                  </v-btn>
                </div>
              </div>

              <div class="bulk-table-scroll">
                <v-table density="compact" class="bulk-interactive-table">
                  <thead>
                    <tr>
                      <th style="width: 44px;" class="text-center">
                        <v-checkbox-btn
                          :model-value="allMatchedEditableDetailsChecked"
                          :indeterminate="someMatchedEditableDetailsChecked && !allMatchedEditableDetailsChecked"
                          :disabled="matchedEditableDetailRows.length === 0"
                          :color="effectiveColor"
                          @update:model-value="toggleAllMatchedEditableDetails"
                        ></v-checkbox-btn>
                      </th>
                      <th style="min-width: 115px;">#{{ moduleShortCode }} &bull; {{ $t('type_line') }}</th>
                      <th v-if="!activeDetailFieldKeys.includes('detail_category_id')" style="min-width: 140px;">{{ $t('detail_category') }}</th>
                      <th v-if="!activeDetailFieldKeys.includes('stockable')" style="min-width: 165px;">{{ $t('article') }}</th>
                      <th v-if="!activeDetailFieldKeys.includes('weight')" class="text-right" style="min-width: 95px;">{{ $t('weight') }}</th>
                      <th v-if="!activeDetailFieldKeys.includes('unit_price')" class="text-right" style="min-width: 95px;">{{ $t('unit_price') }}</th>
                      <th v-if="!activeDetailFieldKeys.includes('total_price')" class="text-right" style="min-width: 115px;">{{ $t('total_price') }}</th>

                      <!-- Active Editable Detail Field Columns -->
                      <th
                        v-for="dk in activeDetailFieldKeys"
                        :key="'dth-' + dk"
                        :style="{ minWidth: getDetailColMinWidth(dk) }"
                      >
                        <div class="d-flex align-center ga-1">
                          <v-icon size="14" :color="effectiveColor">{{ getDetailFieldDef(dk)?.icon }}</v-icon>
                          <span>{{ getDetailFieldDef(dk)?.label }}</span>
                        </div>
                      </th>

                      <th style="width: 52px;" class="text-center">{{ $t('actions') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-if="filteredDetailRows.length === 0">
                      <td :colspan="9 + activeDetailFieldKeys.length" class="text-center py-6 text-caption text-medium-emphasis">
                        {{ $t('bulk_no_matching_details') }}
                      </td>
                    </tr>

                    <tr
                      v-for="row in paginatedDetailRows"
                      :key="row._rowKey"
                      :class="{
                        'bulk-row-locked': row.isInvoiced,
                        'bulk-row-checked': !row.isInvoiced && isDetailRowChecked(row.id),
                        'bulk-row-modified': !row.isInvoiced && isDetailRowModified(row.id),
                      }"
                    >
                      <!-- Checkbox -->
                      <td class="text-center">
                        <v-checkbox-btn
                          v-if="!row.isInvoiced"
                          :model-value="isDetailRowChecked(row.id)"
                          :color="effectiveColor"
                          @update:model-value="val => setDetailRowChecked(row.id, val)"
                        ></v-checkbox-btn>
                        <v-tooltip v-else location="top">
                          <template #activator="{ props }">
                            <v-icon v-bind="props" size="18" color="warning">mdi-lock</v-icon>
                          </template>
                          <span>{{ $t('invoiced') }}</span>
                        </v-tooltip>
                      </td>

                      <!-- Parent #ID & Detail #ID -->
                      <td>
                        <div class="font-weight-bold text-caption">#{{ row.parentId }}</div>
                        <div class="text-caption text-medium-emphasis" style="font-size: 11px;">
                          {{ $t('type_line') }} #{{ row.id }}
                        </div>
                      </td>

                      <!-- Read-only Context Columns when not currently active in editor -->
                      <td v-if="!activeDetailFieldKeys.includes('detail_category_id')" class="text-caption">
                        {{ row.categoryName }}
                      </td>
                      <td v-if="!activeDetailFieldKeys.includes('stockable')" class="text-caption">
                        <div class="font-weight-medium text-truncate" style="max-width: 175px;">{{ row.articleName }}</div>
                        <div v-if="row.warehouseName !== '—'" class="text-medium-emphasis" style="font-size: 11px;">
                          {{ row.warehouseName }}
                        </div>
                      </td>
                      <td v-if="!activeDetailFieldKeys.includes('weight')" class="text-right text-caption fnm-currency-num">
                        {{ getDetailDraftVal(row.id, 'weight') !== null ? main.formatDisplayNumber(getDetailDraftVal(row.id, 'weight')) + ' Kg' : '—' }}
                      </td>
                      <td v-if="!activeDetailFieldKeys.includes('unit_price')" class="text-right text-caption fnm-currency-num">
                        {{ getDetailDraftVal(row.id, 'unit_price') !== null ? main.formatDisplayNumber(getDetailDraftVal(row.id, 'unit_price')) : '—' }}
                      </td>
                      <td v-if="!activeDetailFieldKeys.includes('total_price')" class="text-right text-caption fnm-currency-num font-weight-bold">
                        <span :class="{ 'text-success': isDetailTotalChanged(row.id) }">
                          {{ getDetailDraftVal(row.id, 'total_price') !== null ? main.formatDisplayNumber(getDetailDraftVal(row.id, 'total_price')) + ' ' + main.currency : '—' }}
                        </span>
                      </td>

                      <!-- Interactive Input Cells for Active Detail Fields -->
                      <td
                        v-for="dk in activeDetailFieldKeys"
                        :key="'dcell-' + row.id + '-' + dk"
                        :class="{
                          'bulk-cell-modified': isDetailCellModified(row.id, dk),
                          'bulk-cell-error': isDetailCellInvalid(row.id, dk),
                        }"
                      >
                        <!-- Detail Category -->
                        <v-autocomplete
                          v-if="dk === 'detail_category_id'"
                          :model-value="getDetailDraftVal(row.id, 'detail_category_id')"
                          :items="detailCategoryOptions"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'detail_category_id', val)"
                        ></v-autocomplete>

                        <!-- Stockable (Kind + Article/Text) -->
                        <div v-else-if="dk === 'stockable'" class="d-flex align-center ga-1">
                          <v-select
                            :model-value="getDetailDraftVal(row.id, 'stockable_type')"
                            :items="articleTypeInputItems"
                            item-title="label"
                            item-value="value"
                            variant="outlined"
                            density="compact"
                            rounded
                            :disabled="row.isInvoiced"
                            hide-details="auto"
                            :color="effectiveColor"
                            style="min-width: 120px; max-width: 135px;"
                            @update:model-value="val => onDetailRowStockableTypeChange(row.id, val)"
                          ></v-select>
                          <v-text-field
                            v-if="getDetailDraftVal(row.id, 'stockable_type') === 'text'"
                            :model-value="getDetailDraftVal(row.id, 'article_description')"
                            variant="outlined"
                            density="compact"
                            rounded
                            :clearable="!row.isInvoiced"
                            :disabled="row.isInvoiced"
                            :maxlength="1000"
                            hide-details="auto"
                            :color="effectiveColor"
                            style="min-width: 160px;"
                            @update:model-value="val => onDetailRowInput(row.id, 'article_description', val)"
                          ></v-text-field>
                          <v-autocomplete
                            v-else
                            :model-value="getDetailDraftVal(row.id, 'stockable_id')"
                            :items="getStockableItems(getDetailDraftVal(row.id, 'stockable_type'))"
                            item-title="_displayName"
                            item-value="id"
                            variant="outlined"
                            density="compact"
                            rounded
                            :clearable="!row.isInvoiced"
                            :disabled="row.isInvoiced"
                            :error="isDetailCellInvalid(row.id, 'stockable')"
                            hide-details="auto"
                            :color="effectiveColor"
                            style="min-width: 170px;"
                            @update:model-value="val => onDetailRowInput(row.id, 'stockable_id', val)"
                          ></v-autocomplete>
                        </div>

                        <!-- Package Type -->
                        <v-autocomplete
                          v-else-if="dk === 'package_type_id'"
                          :model-value="getDetailDraftVal(row.id, 'package_type_id')"
                          :items="packageTypeOptions"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'package_type_id', val)"
                        ></v-autocomplete>

                        <!-- Numeric Detail Inputs -->
                        <v-text-field
                          v-else-if="dk === 'nbr_box'"
                          :model-value="getDetailDraftVal(row.id, 'nbr_box')"
                          type="number"
                          step="1"
                          min="0"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'nbr_box', val)"
                        ></v-text-field>

                        <v-text-field
                          v-else-if="dk === 'weight'"
                          :model-value="getDetailDraftVal(row.id, 'weight')"
                          type="number"
                          step="0.01"
                          min="0"
                          suffix="Kg"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'weight', val)"
                        ></v-text-field>

                        <v-text-field
                          v-else-if="dk === 'weight_invoice'"
                          :model-value="getDetailDraftVal(row.id, 'weight_invoice')"
                          type="number"
                          step="0.01"
                          min="0"
                          suffix="Kg"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'weight_invoice', val)"
                        ></v-text-field>

                        <v-text-field
                          v-else-if="dk === 'unit_price'"
                          :model-value="getDetailDraftVal(row.id, 'unit_price')"
                          type="number"
                          step="0.01"
                          min="0"
                          :suffix="main.currency"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'unit_price', val)"
                        ></v-text-field>

                        <v-text-field
                          v-else-if="dk === 'total_price'"
                          :model-value="getDetailDraftVal(row.id, 'total_price')"
                          type="number"
                          step="0.01"
                          min="0"
                          :suffix="main.currency"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'total_price', val)"
                        ></v-text-field>

                        <!-- Warehouse -->
                        <v-autocomplete
                          v-else-if="dk === 'warehouse_id'"
                          :model-value="getDetailDraftVal(row.id, 'warehouse_id')"
                          :items="getWarehouseOptionsForDetailRow(row.id)"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'warehouse_id', val)"
                        ></v-autocomplete>

                        <!-- Warehouse Operation -->
                        <v-select
                          v-else-if="dk === 'warehouse_operation'"
                          :model-value="getDetailDraftVal(row.id, 'warehouse_operation')"
                          :items="warehouseOperationItems"
                          item-title="label"
                          item-value="value"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'warehouse_operation', val)"
                        ></v-select>

                        <!-- Truck -->
                        <v-autocomplete
                          v-else-if="dk === 'truck_id'"
                          :model-value="getDetailDraftVal(row.id, 'truck_id')"
                          :items="truckOptions"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'truck_id', val)"
                        ></v-autocomplete>

                        <!-- Detail Supplier -->
                        <v-autocomplete
                          v-else-if="dk === 'supplier_id'"
                          :model-value="getDetailDraftVal(row.id, 'supplier_id')"
                          :items="supplierOptions"
                          item-title="_displayName"
                          item-value="id"
                          variant="outlined"
                          density="compact"
                          rounded
                          :clearable="!row.isInvoiced"
                          :disabled="row.isInvoiced"
                          hide-details="auto"
                          :color="effectiveColor"
                          @update:model-value="val => onDetailRowInput(row.id, 'supplier_id', val)"
                        ></v-autocomplete>

                        <div
                          v-if="isDetailCellModified(row.id, dk)"
                          class="text-caption text-medium-emphasis mt-1 text-truncate"
                          style="font-size: 10px; max-width: 210px;"
                        >
                          {{ $t('bulk_was_label') }}: {{ formatDetailOriginalCell(row, dk) }}
                        </div>
                        <div
                          v-if="isDetailCellInvalid(row.id, dk)"
                          class="text-caption text-error mt-1"
                          style="font-size: 10px;"
                        >
                          {{ $t('bulk_required_detail_stockable') }}
                        </div>
                      </td>

                      <!-- Row Restore -->
                      <td class="text-center">
                        <v-btn
                          v-if="isDetailRowModified(row.id)"
                          icon="mdi-restore"
                          size="x-small"
                          variant="text"
                          :color="effectiveColor"
                          :title="$t('bulk_restore_row')"
                          @click="restoreDetailRow(row.id)"
                        ></v-btn>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </div>

              <!-- Detail Table Pagination -->
              <div
                v-if="filteredDetailRows.length > detailPageSize"
                class="pa-2 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-t"
              >
                <span class="text-caption text-medium-emphasis">
                  {{ $t('bulk_pagination_showing', detailPaginationRange) }}
                </span>
                <div class="d-flex align-center ga-1">
                  <v-btn
                    size="x-small"
                    variant="tonal"
                    :color="effectiveColor"
                    rounded
                    icon="mdi-chevron-left"
                    :disabled="detailPage <= 1"
                    @click="detailPage--"
                  ></v-btn>
                  <span class="text-caption font-weight-bold px-2">
                    {{ $t('page') }} {{ detailPage }} {{ $t('of') }} {{ detailTotalPages }}
                  </span>
                  <v-btn
                    size="x-small"
                    variant="tonal"
                    :color="effectiveColor"
                    rounded
                    icon="mdi-chevron-right"
                    :disabled="detailPage >= detailTotalPages"
                    @click="detailPage++"
                  ></v-btn>
                </div>
              </div>
            </div>
          </template>

          <!-- ─────────────────────────────────────────────
               MODE B: ADD NEW DETAIL LINE TO CHECKED RECORDS
          ────────────────────────────────────────────── -->
          <template v-else-if="detailMode === 'add_line'">
            <div class="bulk-panel pa-4 rounded-xl mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" :color="effectiveColor">mdi-plus-box-outline</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_new_line') }}</span>
                </div>
                <v-chip
                  v-if="addLineComputedTotalPrice !== null"
                  size="small"
                  color="success"
                  variant="tonal"
                  class="font-weight-bold fnm-currency-num"
                >
                  <v-icon start size="14">mdi-calculator</v-icon>
                  {{ $t('total_price') }}: {{ main.formatDisplayNumber(addLineComputedTotalPrice) }} {{ main.currency }}
                </v-chip>
              </div>

              <v-row dense>
                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    v-model="addLineForm.detail_category_id"
                    :items="detailCategoryOptions"
                    item-title="_displayName"
                    item-value="id"
                    :label="$t('detail_category') + ' *'"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    :error="!addLineForm.detail_category_id"
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-layers-outline"
                    @update:model-value="onAddLineCategoryChange"
                  ></v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-select
                    v-model="addLineForm.stockable_type"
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
                    prepend-inner-icon="mdi-shape-plus-outline"
                    @update:model-value="onAddLineStockableTypeChange"
                  ></v-select>
                </v-col>

                <v-col
                  v-if="addLineForm.stockable_type && addLineForm.stockable_type !== 'text'"
                  cols="12"
                  sm="6"
                  md="4"
                >
                  <v-autocomplete
                    v-model="addLineForm.stockable_id"
                    :items="getStockableItems(addLineForm.stockable_type)"
                    item-title="_displayName"
                    item-value="id"
                    :label="$t('article') + ' *'"
                    :error="!addLineForm.stockable_id"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-fish"
                  ></v-autocomplete>
                </v-col>

                <v-col
                  v-if="!addLineForm.stockable_type || addLineForm.stockable_type === 'text'"
                  cols="12"
                  sm="6"
                  md="4"
                >
                  <v-text-field
                    v-model="addLineForm.article_description"
                    :label="$t('article_description')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    :maxlength="1000"
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-text-short"
                  ></v-text-field>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    v-model="addLineForm.package_type_id"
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
                    prepend-inner-icon="mdi-package-variant-closed"
                  ></v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-text-field
                    :model-value="addLineForm.nbr_box"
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
                    prepend-inner-icon="mdi-cube-outline"
                    @update:model-value="val => onAddLineDriverInput('nbr_box', val)"
                  ></v-text-field>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-text-field
                    :model-value="addLineForm.weight"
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
                    prepend-inner-icon="mdi-weight-kilogram"
                    @update:model-value="val => onAddLineDriverInput('weight', val)"
                  ></v-text-field>
                </v-col>

                <v-col v-if="module === 'charge'" cols="12" sm="6" md="4">
                  <v-text-field
                    :model-value="addLineForm.weight_invoice"
                    type="number"
                    step="0.01"
                    min="0"
                    suffix="Kg"
                    :label="$t('weight_invoice')"
                    :placeholder="addLineForm.weight !== null ? String(addLineForm.weight) : ''"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-scale-balance"
                    @update:model-value="val => { addLineForm.weight_invoice = toNullableNumber(val); }"
                  ></v-text-field>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-text-field
                    :model-value="addLineForm.unit_price"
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
                    prepend-inner-icon="mdi-currency-usd"
                    @update:model-value="val => onAddLineDriverInput('unit_price', val)"
                  ></v-text-field>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-text-field
                    :model-value="addLineForm.total_price"
                    type="number"
                    step="0.01"
                    min="0"
                    :suffix="main.currency"
                    :label="$t('total_price')"
                    :placeholder="addLineComputedTotalPrice !== null ? String(addLineComputedTotalPrice) : ''"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-cash-multiple"
                    @update:model-value="onAddLineTotalPriceInput"
                  ></v-text-field>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    v-model="addLineForm.warehouse_id"
                    :items="addLineWarehouseOptions"
                    item-title="_displayName"
                    item-value="id"
                    :label="$t('warehouse')"
                    :hint="addLineRegimeHintText"
                    :persistent-hint="Boolean(addLineRegimeHintText)"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-warehouse"
                  ></v-autocomplete>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-select
                    v-model="addLineForm.warehouse_operation"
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
                    prepend-inner-icon="mdi-transfer"
                  ></v-select>
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-autocomplete
                    v-model="addLineForm.truck_id"
                    :items="truckOptions"
                    item-title="_displayName"
                    item-value="id"
                    :label="$t('truck')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-truck"
                  ></v-autocomplete>
                </v-col>

                <v-col v-if="module === 'charge'" cols="12" sm="6" md="4">
                  <v-autocomplete
                    v-model="addLineForm.supplier_id"
                    :items="supplierOptions"
                    item-title="_displayName"
                    item-value="id"
                    :label="$t('detail_supplier')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    hide-details="auto"
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-account"
                  ></v-autocomplete>
                </v-col>
              </v-row>
            </div>

            <!-- Add Line Target Records Preview Table -->
            <div class="bulk-panel rounded-xl overflow-hidden">
              <div class="pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" :color="effectiveColor">mdi-table-eye</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_add_line_preview') }}</span>
                  <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                    {{ checkedAddLineRecords.length }} / {{ detailCapableEditableRecords.length }} {{ $t('bulk_checked_short') }}
                  </v-chip>
                </div>
              </div>

              <div class="bulk-table-scroll">
                <v-table density="compact" class="bulk-interactive-table">
                  <thead>
                    <tr>
                      <th style="width: 44px;" class="text-center">
                        <v-checkbox-btn
                          :model-value="allEditableParentsChecked"
                          :indeterminate="someEditableParentsChecked && !allEditableParentsChecked"
                          :disabled="detailCapableEditableRecords.length === 0"
                          :color="effectiveColor"
                          @update:model-value="toggleAllEditableParents"
                        ></v-checkbox-btn>
                      </th>
                      <th>#ID &bull; {{ $t('tracking_number') }}</th>
                      <th>{{ $t('date') }} / {{ partnerHeaderLabel }}</th>
                      <th class="text-center">{{ $t('bulk_current_lines') }}</th>
                      <th class="text-right">{{ $t('bulk_projected_weight') }}</th>
                      <th class="text-right">{{ $t('bulk_projected_price') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="rec in (selectedRecords || []).slice(0, 60)"
                      :key="'addp-' + rec.id"
                      :class="{
                        'bulk-row-locked': isRecordInvoiced(rec),
                        'bulk-row-checked': !isRecordInvoiced(rec) && isParentRecordChecked(rec.id),
                      }"
                    >
                      <td class="text-center">
                        <v-checkbox-btn
                          v-if="!isRecordInvoiced(rec)"
                          :model-value="isParentRecordChecked(rec.id)"
                          :color="effectiveColor"
                          @update:model-value="val => setParentRecordChecked(rec.id, val)"
                        ></v-checkbox-btn>
                        <v-icon v-else size="16" color="warning">mdi-lock</v-icon>
                      </td>
                      <td>
                        <div class="font-weight-bold text-caption">#{{ rec.id }}</div>
                        <div class="text-caption text-medium-emphasis">{{ getRecordTrackingSummary(rec) }}</div>
                      </td>
                      <td class="text-caption">
                        {{ rec.date ? main.formateDate(rec.date) : '—' }} &bull; {{ getRecordPartnerSummary(rec) }}
                      </td>
                      <td class="text-center text-caption">
                        {{ getRecordDetailsList(rec).length }}
                        <span v-if="!isRecordInvoiced(rec) && isParentRecordChecked(rec.id)" class="text-success font-weight-bold">
                          &rarr; {{ getRecordDetailsList(rec).length + 1 }}
                        </span>
                      </td>
                      <td class="text-right text-caption fnm-currency-num">
                        {{ main.formatDisplayNumber(rec.total_weight || 0) }} Kg
                        <template v-if="!isRecordInvoiced(rec) && isParentRecordChecked(rec.id) && Number(addLineForm.weight || 0) > 0">
                          &rarr;
                          <strong :style="{ color: effectiveColor }">
                            {{ main.formatDisplayNumber(Number(rec.total_weight || 0) + Number(addLineForm.weight || 0)) }} Kg
                          </strong>
                        </template>
                      </td>
                      <td class="text-right text-caption fnm-currency-num">
                        {{ main.formatDisplayNumber(rec.total_price || 0) }} {{ main.currency }}
                        <template v-if="!isRecordInvoiced(rec) && isParentRecordChecked(rec.id) && (addLineEffectivePrice || 0) > 0">
                          &rarr;
                          <strong class="text-success">
                            {{ main.formatDisplayNumber(Number(rec.total_price || 0) + Number(addLineEffectivePrice || 0)) }} {{ main.currency }}
                          </strong>
                        </template>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </div>
            </div>
          </template>

          <!-- ─────────────────────────────────────────────
               MODE C: OFF (PREVIEW EXISTING DETAIL SUMMARY)
          ────────────────────────────────────────────── -->
          <div v-else class="bulk-panel pa-4 rounded-xl">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" :color="effectiveColor">mdi-chart-box-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('bulk_detail_current_summary') }}</span>
              </div>
              <div class="d-flex flex-wrap ga-2">
                <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold">
                  {{ detailTotalsSummary.count }} {{ $t('detail_lines') }}
                </v-chip>
                <v-chip size="x-small" :color="effectiveColor" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ main.formatDisplayNumber(detailTotalsSummary.weight) }} Kg
                </v-chip>
                <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ main.formatDisplayNumber(detailTotalsSummary.price) }} {{ main.currency }}
                </v-chip>
              </div>
            </div>

            <div class="text-caption text-medium-emphasis mb-3">
              {{ $t('bulk_select_at_least_one_change') }}
            </div>

            <div v-for="grp in detailCurrentValueGroups" :key="grp.key" class="d-flex align-center flex-wrap ga-1.5 mb-2">
              <span class="text-caption text-medium-emphasis font-weight-medium mr-1" style="min-width: 120px;">
                {{ grp.label }}:
              </span>
              <v-chip
                v-for="item in grp.items"
                :key="item.chipKey"
                size="x-small"
                variant="tonal"
                :color="effectiveColor"
                class="cursor-pointer font-weight-medium"
                @click="applyDetailSummaryChipFromOff(grp.key, item.rawValue, item.extra)"
              >
                <span>{{ item.text }}</span>
                <span class="ml-1 font-weight-bold">(&times;{{ item.count }})</span>
              </v-chip>
            </div>
          </div>
        </div>
      </v-card-text>

      <!-- ═══════════════════════════════════════════
           STICKY FOOTER
      ════════════════════════════════════════════ -->
      <v-divider :color="effectiveColor"></v-divider>

      <v-card-actions class="bulk-dialog-footer px-5 py-3 d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center flex-wrap ga-2 text-caption">
          <v-chip
            v-if="modifiedParentRecordsCount > 0"
            size="small"
            color="success"
            variant="tonal"
            prepend-icon="mdi-file-document-edit-outline"
            class="font-weight-bold"
          >
            {{ $t('bulk_summary_records_chip', { count: modifiedParentRecordsCount }) }}
          </v-chip>

          <v-chip
            v-if="detailMode === 'update_matching' && modifiedDetailRowsCount > 0"
            size="small"
            color="success"
            variant="tonal"
            prepend-icon="mdi-format-list-checks"
            class="font-weight-bold"
          >
            {{ $t('bulk_summary_details_updated_chip', { count: modifiedDetailRowsCount }) }}
          </v-chip>

          <v-chip
            v-else-if="detailMode === 'add_line' && checkedAddLineRecords.length > 0"
            size="small"
            :color="effectiveColor"
            variant="tonal"
            prepend-icon="mdi-plus-box-outline"
            class="font-weight-bold"
          >
            {{ $t('bulk_summary_details_added_chip', { count: checkedAddLineRecords.length }) }}
          </v-chip>

          <span v-if="!hasAnyPendingChanges" class="text-medium-emphasis">
            {{ $t('bulk_no_changes_yet') }}
          </span>
          <span v-else-if="hasValidationIssues" class="text-error font-weight-medium d-flex align-center ga-1">
            <v-icon size="15" color="error">mdi-alert-circle-outline</v-icon>
            {{ validationSummaryMessage }}
          </span>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            color="red-lighten-1"
            variant="text"
            rounded
            :disabled="submitting"
            @click="close"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            :color="effectiveColor"
            variant="flat"
            rounded
            class="font-weight-bold text-white px-5"
            :loading="submitting"
            :disabled="!canSubmit"
            prepend-icon="mdi-check-all"
            @click="submit"
          >
            {{ $t('apply') }} ({{ targetRecordIds.length }})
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
import {
  filterWarehousesByScope,
  filterWarehousesByAllowedStockRegimes,
  isWarehouseAllowedByStockRegimes,
  normalizeAllowedStockRegimes,
  getStockRegimeMeta,
} from '@/utils/warehouseSelectHelper';

const MODULE_COLORS = {
  charge: '#42A5F5',
  production: '#00897B',
  shipping: '#4643a0',
};

const MODULE_GRADIENTS = {
  charge: 'linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%)',
  production: 'linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%)',
  shipping: 'linear-gradient(135deg, #372e7d 0%, #4643a0 40%, #6c66bb 100%)',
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

const REQUIRED_PARENT_KEYS = new Set([
  'date',
  'charge_category_id',
  'production_category_id',
  'shipping_category_id',
]);

function hexToRgba(hex, alpha) {
  const clean = String(hex || '#42A5F5').replace('#', '');
  if (clean.length !== 6) return `rgba(66, 165, 245, ${alpha})`;
  const r = parseInt(clean.slice(0, 2), 16);
  const g = parseInt(clean.slice(2, 4), 16);
  const b = parseInt(clean.slice(4, 6), 16);
  if ([r, g, b].some(Number.isNaN)) return `rgba(66, 165, 245, ${alpha})`;
  return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

function toNullableNumber(val) {
  if (val === null || val === undefined || val === '') return null;
  const num = Number(val);
  return Number.isFinite(num) ? Math.round(num * 10000) / 10000 : null;
}

function areNumbersEqual(a, b) {
  const na = toNullableNumber(a);
  const nb = toNullableNumber(b);
  if (na === null && nb === null) return true;
  if (na === null || nb === null) return false;
  return Math.abs(na - nb) <= 1e-4;
}

function cloneFieldValue(val) {
  if (Array.isArray(val)) return [...val];
  return val;
}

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
    module: {
      type: String,
      required: true,
      validator: v => ['charge', 'production', 'shipping'].includes(v),
    },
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

      // Tab 1: Parent record fields
      activeParentFieldKeys: [],
      parentMasterValues: {},
      parentMasterTouched: {},
      parentRowDrafts: {},
      parentRowOriginals: {},
      checkedParentIds: [],
      parentSearch: '',
      parentPage: 1,
      parentPageSize: 15,
      masterDateMenus: {},
      masterDatePickerObjs: {},
      rowDateMenus: {},
      rowDatePickerObjs: {},

      // Tab 2: Detail lines
      detailMode: 'off', // 'off' | 'update_matching' | 'add_line'
      recalculatePrices: true,
      detailFilter: {
        detail_category_id: null,
        stockable_type: null,
        stockable_id: null,
        warehouse_id: null,
        warehouse_operation: null,
      },
      detailSearch: '',
      detailPage: 1,
      detailPageSize: 15,
      activeDetailFieldKeys: [],
      detailMasterValues: defaultDetailForm(),
      detailMasterTouched: {},
      detailRowDrafts: {},
      detailRowOriginals: {},
      detailRowManualTotal: {},
      detailRowManualWeightInvoice: {},
      checkedDetailIds: [],
      addLineForm: defaultDetailForm(),
      addLineManualTotal: false,

      // Async & request state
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
    heroGradient() {
      return MODULE_GRADIENTS[this.module] || MODULE_GRADIENTS.charge;
    },
    dialogCssVars() {
      return {
        '--bulk-accent': this.effectiveColor,
        '--bulk-accent-soft': hexToRgba(this.effectiveColor, 0.08),
        '--bulk-accent-mid': hexToRgba(this.effectiveColor, 0.16),
        '--bulk-accent-border': hexToRgba(this.effectiveColor, 0.35),
      };
    },
    stepBadgeStyle() {
      return {
        background: hexToRgba(this.effectiveColor, 0.14),
        color: this.effectiveColor,
      };
    },
    vcalendarColor() {
      if (this.module === 'production') return 'teal';
      if (this.module === 'shipping') return 'purple';
      return 'blue';
    },
    langCode() {
      return this.main.lang?.code || 'en';
    },
    moduleLabel() {
      if (this.module === 'production') return this.$t('production');
      if (this.module === 'shipping') return this.$t('shipping');
      return this.$t('charge');
    },
    moduleShortCode() {
      if (this.module === 'production') return 'P';
      if (this.module === 'shipping') return 'S';
      return 'C';
    },
    detailTabLabel() {
      if (this.module === 'production') return this.$t('bulk_detail_production_tab');
      if (this.module === 'shipping') return this.$t('bulk_detail_shipping_tab');
      return this.$t('bulk_detail_charge_tab');
    },
    partnerHeaderLabel() {
      if (this.module === 'shipping') return this.$t('client');
      return this.$t('supplier');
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
        { label: this.$t('fish_type'), value: 'FishType' },
        { label: this.$t('guano_type'), value: 'GuanoType' },
        { label: this.$t('package_type'), value: 'PackageType' },
        { label: this.$t('bulk_article_text'), value: 'text' },
      ];
    },
    articleTypeFilterItems() {
      return this.articleTypeInputItems;
    },
    availableFields() {
      if (this.module === 'charge') {
        return [
          { key: 'date', label: this.$t('date'), type: 'date', icon: 'mdi-calendar', required: true },
          { key: 'charge_category_id', label: this.$t('category'), type: 'select', store: 'chargeCategory', relKey: 'charge_category', icon: 'mdi-shape-outline', required: true },
          { key: 'supplier_id', label: this.$t('supplier'), type: 'select', store: 'supplier', relKey: 'supplier', icon: 'mdi-account' },
          { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery', icon: 'mdi-ferry' },
          { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship', icon: 'mdi-sail-boat' },
          { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin', icon: 'mdi-map-marker' },
          { key: 'truck_ids', label: this.$t('trucks'), type: 'multiselect', store: 'truck', relKey: 'trucks', icon: 'mdi-truck' },
          { key: 'reception_tracking_number', label: this.$t('reception_tracking_number'), type: 'tags', icon: 'mdi-barcode' },
          { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags', icon: 'mdi-tag-text-outline' },
          { key: 'description', label: this.$t('description'), type: 'text', icon: 'mdi-text-box-outline' },
          { key: 'tva_rate', label: this.$t('tva_rate'), type: 'number', icon: 'mdi-percent-outline' },
          { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean', icon: 'mdi-file-check-outline' },
        ];
      }
      if (this.module === 'production') {
        return [
          { key: 'date', label: this.$t('date'), type: 'date', icon: 'mdi-calendar', required: true },
          { key: 'production_category_id', label: this.$t('category'), type: 'select', store: 'productionCategory', relKey: 'production_category', icon: 'mdi-shape-outline', required: true },
          {
            key: 'production_type',
            label: this.$t('production_type'),
            type: 'enum',
            icon: 'mdi-factory',
            items: [
              { label: this.$t('intern'), value: 'intern' },
              { label: this.$t('extern'), value: 'extern' },
              { label: this.$t('standard'), value: 'standard' },
              { label: this.$t('sous_traitance'), value: 'sous_traitance' },
              { label: this.$t('guano'), value: 'guano' },
            ],
          },
          { key: 'supplier_id', label: this.$t('supplier'), type: 'select', store: 'supplier', relKey: 'supplier', icon: 'mdi-account' },
          { key: 'client_id', label: this.$t('client'), type: 'select', store: 'client', relKey: 'client', icon: 'mdi-account-tie' },
          { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery', icon: 'mdi-ferry' },
          { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship', icon: 'mdi-sail-boat' },
          { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin', icon: 'mdi-map-marker' },
          { key: 'charge_id', label: this.$t('charge'), type: 'select', store: 'charge', relKey: 'charge', itemTitle: '_label', icon: 'mdi-link-variant' },
          { key: 'reception_tracking_number', label: this.$t('reception_tracking_number'), type: 'tags', icon: 'mdi-barcode' },
          { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags', icon: 'mdi-tag-text-outline' },
          { key: 'production_tracking_number', label: this.$t('production_tracking_number'), type: 'tags', icon: 'mdi-barcode-scan' },
          { key: 'observation', label: this.$t('observation'), type: 'text', icon: 'mdi-text-box-outline' },
          { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean', icon: 'mdi-file-check-outline' },
        ];
      }
      return [
        { key: 'date', label: this.$t('date'), type: 'date', icon: 'mdi-calendar', required: true },
        { key: 'shipping_category_id', label: this.$t('category'), type: 'select', store: 'shippingCategory', relKey: 'shipping_category', icon: 'mdi-shape-outline', required: true },
        { key: 'client_id', label: this.$t('client'), type: 'select', store: 'client', relKey: 'client', icon: 'mdi-account-tie' },
        { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery', icon: 'mdi-ferry' },
        { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship', icon: 'mdi-sail-boat' },
        { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin', icon: 'mdi-map-marker' },
        { key: 'truck_ids', label: this.$t('trucks'), type: 'multiselect', store: 'truck', relKey: 'trucks', icon: 'mdi-truck' },
        { key: 'shipping_tracking_number', label: this.$t('shipping_tracking_number'), type: 'tags', icon: 'mdi-barcode' },
        { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags', icon: 'mdi-tag-text-outline' },
        {
          key: 'direction',
          label: this.$t('direction'),
          type: 'enum',
          icon: 'mdi-swap-horizontal',
          items: [
            { label: this.$t('local'), value: 'local' },
            { label: this.$t('export'), value: 'export' },
          ],
        },
        { key: 'description', label: this.$t('description'), type: 'text', icon: 'mdi-text-box-outline' },
        { key: 'tva_rate', label: this.$t('tva_rate'), type: 'number', icon: 'mdi-percent-outline' },
        { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean', icon: 'mdi-file-check-outline' },
      ];
    },
    availableDetailFields() {
      const fields = [
        { key: 'detail_category_id', label: this.$t('detail_category'), icon: 'mdi-layers-outline' },
        { key: 'stockable', label: `${this.$t('article')} / ${this.$t('description')}`, icon: 'mdi-fish' },
        { key: 'package_type_id', label: this.$t('package_type'), icon: 'mdi-package-variant-closed' },
        { key: 'nbr_box', label: this.$t('nbr_boxes'), icon: 'mdi-cube-outline' },
        { key: 'weight', label: this.$t('weight'), icon: 'mdi-weight-kilogram' },
      ];
      if (this.module === 'charge') {
        fields.push({ key: 'weight_invoice', label: this.$t('weight_invoice'), icon: 'mdi-scale-balance' });
      }
      fields.push(
        { key: 'unit_price', label: this.$t('unit_price'), icon: 'mdi-currency-usd' },
        { key: 'total_price', label: this.$t('total_price'), icon: 'mdi-cash-multiple' },
        { key: 'warehouse_id', label: this.$t('warehouse'), icon: 'mdi-warehouse' },
        { key: 'warehouse_operation', label: this.$t('warehouse_operation'), icon: 'mdi-transfer' },
        { key: 'truck_id', label: this.$t('truck'), icon: 'mdi-truck' }
      );
      if (this.module === 'charge') {
        fields.push({ key: 'supplier_id', label: this.$t('detail_supplier'), icon: 'mdi-account' });
      }
      return fields;
    },
    detailCategoryOptions() {
      const store = this.module === 'charge'
        ? useDetailChargeCategory()
        : (this.module === 'production' ? useDetailProductionCategory() : useDetailShippingCategory());
      return (store?.list || []).map(item => ({
        ...item,
        id: Number(item.id),
        _displayName: this.getLocalizedName(item),
      }));
    },
    detailCategoryById() {
      const m = new Map();
      (this.detailCategoryOptions || []).forEach(c => {
        if (c && c.id != null) m.set(Number(c.id), c);
      });
      return m;
    },
    rawMerchandiseWarehouses() {
      return filterWarehousesByScope(useWarehouse()?.list || [], 'merchandise');
    },
    warehouseOptions() {
      return this.rawMerchandiseWarehouses.map(w => ({
        ...w,
        id: Number(w.id),
        _displayName: w.name || `#${w.id}`,
      }));
    },
    addLineDetailCategory() {
      const id = this.addLineForm?.detail_category_id;
      return id ? (this.detailCategoryById.get(Number(id)) || null) : null;
    },
    addLineRegimeHintText() {
      const regimes = normalizeAllowedStockRegimes(this.addLineDetailCategory?.allowed_stock_regimes);
      if (!regimes.length) return '';
      const labels = regimes.map(r => getStockRegimeMeta(r, (k, p) => this.$t(k, p)).title);
      return `${this.$t('warehouse_filtered_by_regime_hint')}: ${labels.join(', ')}`;
    },
    detailMasterRegimeHintText() {
      const masterCatId = this.detailMasterValues?.detail_category_id ?? this.detailFilter?.detail_category_id ?? null;
      let restrictedCats = [];
      if (masterCatId) {
        const cat = this.detailCategoryById.get(Number(masterCatId));
        if (cat && normalizeAllowedStockRegimes(cat.allowed_stock_regimes).length > 0) {
          restrictedCats = [cat];
        }
      } else {
        const checkedRows = this.checkedEditableDetailRows || [];
        const catIds = [...new Set(
          checkedRows
            .map(r => this.detailRowDrafts[r.id]?.detail_category_id ?? r.detailCategoryId)
            .filter(Boolean)
            .map(Number)
        )];
        restrictedCats = catIds
          .map(id => this.detailCategoryById.get(id))
          .filter(c => normalizeAllowedStockRegimes(c?.allowed_stock_regimes).length > 0);
      }
      if (!restrictedCats.length) return '';
      const commonRegimes = ['company', 'third_party', 'packaging'].filter(r =>
        restrictedCats.every(c => normalizeAllowedStockRegimes(c.allowed_stock_regimes).includes(r))
      );
      if (!commonRegimes.length) return this.$t('warehouse_filtered_by_regime_hint');
      const labels = commonRegimes.map(r => getStockRegimeMeta(r, (k, p) => this.$t(k, p)).title);
      return `${this.$t('warehouse_filtered_by_regime_hint')}: ${labels.join(', ')}`;
    },
    addLineWarehouseOptions() {
      return this.getWarehouseOptionsForCategory(this.addLineForm?.detail_category_id, null);
    },
    detailMasterWarehouseOptions() {
      const preserveId = this.detailMasterValues?.warehouse_id ?? null;
      const masterCatId = this.detailMasterValues?.detail_category_id ?? this.detailFilter?.detail_category_id ?? null;
      if (masterCatId) {
        return this.getWarehouseOptionsForCategory(masterCatId, preserveId);
      }
      const checkedRows = this.checkedEditableDetailRows || [];
      if (!checkedRows.length) {
        return this.warehouseOptions;
      }
      const catIds = [...new Set(
        checkedRows
          .map(r => this.detailRowDrafts[r.id]?.detail_category_id ?? r.detailCategoryId)
          .filter(Boolean)
          .map(Number)
      )];
      if (catIds.length === 1) {
        return this.getWarehouseOptionsForCategory(catIds[0], preserveId);
      }
      const restrictedCats = catIds
        .map(id => this.detailCategoryById.get(id))
        .filter(c => normalizeAllowedStockRegimes(c?.allowed_stock_regimes).length > 0);
      if (!restrictedCats.length) {
        return this.warehouseOptions;
      }
      const allowedList = this.rawMerchandiseWarehouses.filter(w =>
        restrictedCats.every(c => isWarehouseAllowedByStockRegimes(w, c.allowed_stock_regimes))
      );
      if (preserveId != null && !allowedList.some(w => Number(w.id) === Number(preserveId))) {
        const orig = this.rawMerchandiseWarehouses.find(w => Number(w.id) === Number(preserveId));
        if (orig) {
          allowedList.push({ ...orig, _preservedOutsideRegime: true });
        }
      }
      return allowedList.map(w => ({
        ...w,
        id: Number(w.id),
        _displayName: w._preservedOutsideRegime
          ? `${w.name || '#' + w.id} (${this.$t('historical_warehouse_outside_regime')})`
          : (w.name || `#${w.id}`),
      }));
    },
    packageTypeOptions() {
      return (usePackageType()?.list || []).map(p => ({
        ...p,
        id: Number(p.id),
        _displayName: this.getLocalizedName(p),
      }));
    },
    truckOptions() {
      return (useTruck()?.list || []).map(t => ({
        ...t,
        id: Number(t.id),
        _displayName: t.registration_plate || t.name || t[`name_${this.langCode}`] || t.matricule || `#${t.id}`,
      }));
    },
    supplierOptions() {
      return (useSupplier()?.list || []).map(s => ({
        ...s,
        id: Number(s.id),
        _displayName: s.name || `#${s.id}`,
      }));
    },
    isProductionNoteOnlyMode() {
      return this.module === 'production'
        && this.detailMode === 'off'
        && this.activeParentFieldKeys.length > 0
        && this.activeParentFieldKeys.every(k => k === 'observation' || k === 'description');
    },
    rawInvoicedRecordsCount() {
      return (this.selectedRecords || []).filter(r => this.isRecordInvoiced(r)).length;
    },
    editableRecords() {
      return (this.selectedRecords || []).filter(r => this.isRecordEditable(r));
    },
    detailCapableEditableRecords() {
      return (this.selectedRecords || []).filter(r => !this.isRecordInvoiced(r));
    },
    invoicedRecordsCount() {
      return (this.selectedRecords || []).length - this.editableRecords.length;
    },
    checkedParentSet() {
      return new Set((this.checkedParentIds || []).map(Number));
    },
    checkedEditableRecords() {
      return this.editableRecords.filter(r => this.checkedParentSet.has(Number(r.id)));
    },
    checkedAddLineRecords() {
      return this.detailCapableEditableRecords.filter(r => this.checkedParentSet.has(Number(r.id)));
    },
    allEditableParentsChecked() {
      if (this.editableRecords.length === 0) return false;
      return this.editableRecords.every(r => this.checkedParentSet.has(Number(r.id)));
    },
    someEditableParentsChecked() {
      return this.editableRecords.some(r => this.checkedParentSet.has(Number(r.id)));
    },
    filteredParentRecords() {
      const q = (this.parentSearch || '').trim().toLowerCase();
      const rows = this.selectedRecords || [];
      if (!q) return rows;
      return rows.filter(rec => {
        const hay = [
          `#${rec.id}`,
          String(rec.id),
          this.getRecordTrackingSummary(rec),
          this.getRecordPartnerSummary(rec),
          rec.date ? this.main.formateDate(rec.date) : '',
        ].join(' ').toLowerCase();
        return hay.includes(q);
      });
    },
    parentTotalPages() {
      return Math.max(1, Math.ceil(this.filteredParentRecords.length / this.parentPageSize));
    },
    paginatedParentRecords() {
      const page = Math.min(this.parentPage, this.parentTotalPages);
      const start = (page - 1) * this.parentPageSize;
      return this.filteredParentRecords.slice(start, start + this.parentPageSize);
    },
    parentPaginationRange() {
      const total = this.filteredParentRecords.length;
      if (total === 0) return { from: 0, to: 0, total: 0 };
      const page = Math.min(this.parentPage, this.parentTotalPages);
      const from = (page - 1) * this.parentPageSize + 1;
      const to = Math.min(total, page * this.parentPageSize);
      return { from, to, total };
    },
    modifiedParentEntries() {
      const entries = [];
      for (const rec of this.checkedEditableRecords) {
        const changed = this.getChangedParentFieldsForRow(rec.id);
        if (Object.keys(changed).length > 0) {
          entries.push({ id: Number(rec.id), fields: changed });
        }
      }
      return entries;
    },
    modifiedParentRecordsCount() {
      return this.modifiedParentEntries.length;
    },
    invalidCheckedParentCells() {
      const invalid = [];
      for (const rec of this.checkedEditableRecords) {
        for (const fk of this.activeParentFieldKeys) {
          if (this.isParentCellInvalid(rec.id, fk)) {
            invalid.push({ id: Number(rec.id), fieldKey: fk });
          }
        }
      }
      return invalid;
    },

    // Detail Lines Computations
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
            ? this.getLocalizedName(catObj)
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
            ? this.getLocalizedName(pkgObj)
            : (d.package_type_id ? (this.packageTypeOptions.find(p => Number(p.id) === Number(d.package_type_id))?._displayName || `#${d.package_type_id}`) : '—');

          const whObj = d.warehouse;
          const warehouseName = whObj?.name
            || (d.warehouse_id ? ((useWarehouse()?.list || []).find(w => Number(w.id) === Number(d.warehouse_id))?.name || `#${d.warehouse_id}`) : '—');

          const truckObj = d.truck;
          const truckName = truckObj
            ? (truckObj.registration_plate || truckObj.name || `#${d.truck_id}`)
            : (d.truck_id ? (this.truckOptions.find(t => Number(t.id) === Number(d.truck_id))?._displayName || `#${d.truck_id}`) : '—');

          const supObj = d.supplier;
          const supplierName = supObj?.name
            || (d.supplier_id ? (this.supplierOptions.find(s => Number(s.id) === Number(d.supplier_id))?._displayName || `#${d.supplier_id}`) : '—');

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
            nbrBox: toNullableNumber(d.nbr_box),
            weight: toNullableNumber(d.weight),
            weightInvoice: toNullableNumber(d.weight_invoice),
            unitPrice: toNullableNumber(d.unit_price),
            totalPrice: toNullableNumber(d.total_price),
            warehouseId: d.warehouse_id ? Number(d.warehouse_id) : null,
            warehouseName,
            warehouseOperation: d.warehouse_operation || null,
            truckId: d.truck_id ? Number(d.truck_id) : null,
            truckName,
            supplierId: d.supplier_id ? Number(d.supplier_id) : null,
            supplierName,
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
    checkedDetailSet() {
      return new Set((this.checkedDetailIds || []).map(Number));
    },
    checkedEditableDetailRows() {
      return this.matchedEditableDetailRows.filter(r => this.checkedDetailSet.has(Number(r.id)));
    },
    allMatchedEditableDetailsChecked() {
      if (this.matchedEditableDetailRows.length === 0) return false;
      return this.matchedEditableDetailRows.every(r => this.checkedDetailSet.has(Number(r.id)));
    },
    someMatchedEditableDetailsChecked() {
      return this.matchedEditableDetailRows.some(r => this.checkedDetailSet.has(Number(r.id)));
    },
    filteredDetailRows() {
      const base = this.detailMode === 'update_matching' ? this.matchedDetailRows : this.detailRowsAll;
      const q = (this.detailSearch || '').trim().toLowerCase();
      if (!q) return base;
      return base.filter(r => {
        const hay = [
          `#${r.parentId}`,
          `#${r.id}`,
          r.categoryName,
          r.articleName,
          r.packageName,
          r.warehouseName,
          r.truckName,
          r.supplierName,
        ].join(' ').toLowerCase();
        return hay.includes(q);
      });
    },
    detailTotalPages() {
      return Math.max(1, Math.ceil(this.filteredDetailRows.length / this.detailPageSize));
    },
    paginatedDetailRows() {
      const page = Math.min(this.detailPage, this.detailTotalPages);
      const start = (page - 1) * this.detailPageSize;
      return this.filteredDetailRows.slice(start, start + this.detailPageSize);
    },
    detailPaginationRange() {
      const total = this.filteredDetailRows.length;
      if (total === 0) return { from: 0, to: 0, total: 0 };
      const page = Math.min(this.detailPage, this.detailTotalPages);
      const from = (page - 1) * this.detailPageSize + 1;
      const to = Math.min(total, page * this.detailPageSize);
      return { from, to, total };
    },
    detailTotalsSummary() {
      const rows = this.matchedDetailRows;
      return {
        count: rows.length,
        weight: rows.reduce((s, r) => s + Number(r.weight || 0), 0),
        price: rows.reduce((s, r) => s + Number(r.totalPrice || 0), 0),
      };
    },
    addLineComputedTotalPrice() {
      if (!this.recalculatePrices) return null;
      const w = Number(this.addLineForm.weight || 0);
      const nbr = Number(this.addLineForm.nbr_box || 0);
      const upRaw = this.addLineForm.unit_price;
      const up = Number(upRaw || 0);
      if (upRaw !== null && upRaw !== '' && up === 0 && (w > 0 || nbr > 0)) return 0;
      if (w > 0 && up > 0) return Math.round(w * up * 100) / 100;
      if (nbr > 0 && up > 0) return Math.round(nbr * up * 100) / 100;
      return null;
    },
    addLineEffectivePrice() {
      const explicit = toNullableNumber(this.addLineForm.total_price);
      if (explicit !== null) return explicit;
      return this.addLineComputedTotalPrice || 0;
    },
    detailImpactSummary() {
      if (this.detailMode === 'add_line') {
        const currentWeight = this.detailRowsAll.reduce((s, r) => s + Number(r.weight || 0), 0);
        const currentPrice = this.detailRowsAll.reduce((s, r) => s + Number(r.totalPrice || 0), 0);
        const addedCount = this.checkedAddLineRecords.length;
        const addedWeight = Number(this.addLineForm.weight || 0) * addedCount;
        const addedPrice = Number(this.addLineEffectivePrice || 0) * addedCount;
        return {
          targetCount: addedCount,
          currentWeight,
          projectedWeight: currentWeight + addedWeight,
          weightDelta: addedWeight,
          currentPrice,
          projectedPrice: currentPrice + addedPrice,
          priceDelta: addedPrice,
        };
      }

      const scopeRows = this.detailMode === 'update_matching' ? this.checkedEditableDetailRows : this.detailRowsAll;
      let currentWeight = 0;
      let projectedWeight = 0;
      let currentPrice = 0;
      let projectedPrice = 0;

      for (const row of scopeRows) {
        const origW = Number(row.weight || 0);
        const origP = Number(row.totalPrice || 0);
        const draft = this.detailRowDrafts[row.id];
        const newW = draft ? Number(draft.weight ?? 0) : origW;
        const newP = draft ? Number(draft.total_price ?? 0) : origP;
        currentWeight += origW;
        projectedWeight += newW;
        currentPrice += origP;
        projectedPrice += newP;
      }

      return {
        targetCount: scopeRows.length,
        currentWeight,
        projectedWeight,
        weightDelta: projectedWeight - currentWeight,
        currentPrice,
        projectedPrice,
        priceDelta: projectedPrice - currentPrice,
      };
    },
    detailCurrentValueGroups() {
      const rows = this.detailRowsAll;
      const collectGroup = (key, label, fn) => {
        const map = new Map();
        for (const r of rows) {
          const res = fn(r);
          if (!res) continue;
          if (!map.has(res.chipKey)) {
            map.set(res.chipKey, {
              chipKey: res.chipKey,
              text: res.text,
              rawValue: res.rawValue,
              extra: res.extra || null,
              count: 0,
            });
          }
          map.get(res.chipKey).count += 1;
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
    modifiedDetailEntries() {
      if (this.detailMode !== 'update_matching') return [];
      const entries = [];
      for (const row of this.checkedEditableDetailRows) {
        const updates = this.getChangedDetailFieldsForRow(row.id);
        if (Object.keys(updates).length > 0) {
          entries.push({ id: row.id, parentId: row.parentId, updates });
        }
      }
      return entries;
    },
    modifiedDetailRowsCount() {
      return this.modifiedDetailEntries.length;
    },
    invalidCheckedDetailCells() {
      if (this.detailMode !== 'update_matching') return [];
      const invalid = [];
      for (const row of this.checkedEditableDetailRows) {
        if (this.activeDetailFieldKeys.includes('stockable') && this.isDetailCellInvalid(row.id, 'stockable')) {
          invalid.push({ id: row.id, fieldKey: 'stockable' });
        }
      }
      return invalid;
    },
    hasPendingDetailChanges() {
      if (this.detailMode === 'update_matching') {
        return this.modifiedDetailEntries.length > 0;
      }
      if (this.detailMode === 'add_line') {
        return Boolean(this.addLineForm.detail_category_id) && this.checkedAddLineRecords.length > 0;
      }
      return false;
    },
    detailHeroCounterChip() {
      if (this.detailMode === 'add_line') {
        return `+${this.checkedAddLineRecords.length} ${this.$t('detail_lines')}`;
      }
      if (this.detailMode === 'update_matching' && this.modifiedDetailRowsCount > 0) {
        return this.$t('bulk_summary_details_updated_chip', { count: this.modifiedDetailRowsCount });
      }
      return '';
    },
    targetRecordIds() {
      const set = new Set();
      for (const e of this.modifiedParentEntries) {
        set.add(Number(e.id));
      }
      if (this.detailMode === 'update_matching') {
        for (const d of this.modifiedDetailEntries) {
          set.add(Number(d.parentId));
        }
      } else if (this.detailMode === 'add_line') {
        for (const r of this.checkedAddLineRecords) {
          set.add(Number(r.id));
        }
      }
      return Array.from(set);
    },
    hasAnyPendingChanges() {
      return this.modifiedParentEntries.length > 0 || this.hasPendingDetailChanges;
    },
    hasInvalidAddLine() {
      if (this.detailMode !== 'add_line') return false;
      if (!this.addLineForm.detail_category_id) return true;
      if (this.addLineForm.stockable_type && this.addLineForm.stockable_type !== 'text' && !this.addLineForm.stockable_id) {
        return true;
      }
      return false;
    },
    hasValidationIssues() {
      return this.invalidCheckedParentCells.length > 0
        || this.invalidCheckedDetailCells.length > 0
        || this.hasInvalidAddLine;
    },
    validationSummaryMessage() {
      if (this.invalidCheckedParentCells.length > 0) return this.$t('bulk_required_field_invalid');
      if (this.invalidCheckedDetailCells.length > 0) return this.$t('bulk_required_detail_stockable');
      if (this.detailMode === 'add_line' && !this.addLineForm.detail_category_id) {
        return this.$t('bulk_add_line_requires_category');
      }
      if (this.hasInvalidAddLine) return this.$t('bulk_required_detail_stockable');
      return '';
    },
    canSubmit() {
      if (this.submitting) return false;
      if (!this.hasAnyPendingChanges) return false;
      if (this.hasValidationIssues) return false;
      return this.targetRecordIds.length > 0;
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.initDialogState();
      }
    },
    parentSearch() {
      this.parentPage = 1;
    },
    detailSearch() {
      this.detailPage = 1;
    },
  },
  methods: {
    initDialogState() {
      this.errorMsg = '';
      this.activeSectionTab = 'parent';

      // Start cleanly with NO invalid pre-selected fields
      this.activeParentFieldKeys = [];
      this.parentMasterValues = {};
      this.parentMasterTouched = {};
      this.masterDateMenus = {};
      this.masterDatePickerObjs = {};
      this.rowDateMenus = {};
      this.rowDatePickerObjs = {};
      this.parentSearch = '';
      this.parentPage = 1;

      const drafts = {};
      const originals = {};
      const checkedParents = [];

      for (const rec of this.selectedRecords || []) {
        const id = Number(rec.id);
        const orig = {};
        const draft = {};
        for (const def of this.availableFields) {
          const raw = this.extractFieldRaw(rec, def);
          orig[def.key] = cloneFieldValue(raw);
          draft[def.key] = cloneFieldValue(raw);
        }
        originals[id] = orig;
        drafts[id] = draft;
        if (!this.isRecordInvoiced(rec)) {
          checkedParents.push(id);
        }
      }
      this.parentRowOriginals = originals;
      this.parentRowDrafts = drafts;
      this.checkedParentIds = checkedParents;

      // Detail lines init
      this.detailMode = 'off';
      this.recalculatePrices = true;
      this.resetDetailFilter(false);
      this.detailSearch = '';
      this.detailPage = 1;
      this.activeDetailFieldKeys = [];
      this.detailMasterValues = defaultDetailForm();
      this.detailMasterTouched = {};
      this.addLineForm = defaultDetailForm();
      this.addLineManualTotal = false;

      this.initDetailRowSnapshots();
      this.ensureAllOptionsLoaded();
    },
    initDetailRowSnapshots() {
      const drafts = {};
      const originals = {};
      const manual = {};
      const manualWi = {};
      const checked = [];

      for (const row of this.detailRowsAll) {
        const snap = {
          detail_category_id: row.detailCategoryId,
          stockable_type: row.stockableType || 'text',
          stockable_id: row.stockableId,
          article_description: row.articleDescription || '',
          package_type_id: row.packageTypeId,
          nbr_box: row.nbrBox,
          weight: row.weight,
          weight_invoice: row.weightInvoice,
          unit_price: row.unitPrice,
          total_price: row.totalPrice,
          warehouse_id: row.warehouseId,
          warehouse_operation: row.warehouseOperation,
          truck_id: row.truckId,
          supplier_id: row.supplierId,
        };
        originals[row.id] = { ...snap };
        drafts[row.id] = { ...snap };
        manual[row.id] = false;
        manualWi[row.id] = false;
        if (!row.isInvoiced) {
          checked.push(row.id);
        }
      }
      this.detailRowOriginals = originals;
      this.detailRowDrafts = drafts;
      this.detailRowManualTotal = manual;
      this.detailRowManualWeightInvoice = manualWi;
      this.checkedDetailIds = checked;
    },
    getLocalizedName(item) {
      if (!item) return '';
      return item[`name_${this.langCode}`] || item.name || item.name_fr || item.name_en || item.name_es || `#${item.id}`;
    },
    normalizeMorphShort(raw) {
      if (!raw) return '';
      const s = String(raw);
      if (s.includes('FishType')) return 'FishType';
      if (s.includes('GuanoType')) return 'GuanoType';
      if (s.includes('PackageType')) return 'PackageType';
      return s;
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
    isRecordEditable(r) {
      if (!this.isRecordInvoiced(r)) return true;
      return this.isProductionNoteOnlyMode;
    },
    getRecordDetailsList(rec) {
      const colKey = DETAIL_COLLECTION_KEY[this.module];
      return Array.isArray(rec?.[colKey]) ? rec[colKey] : [];
    },
    getRecordTrackingSummary(rec) {
      const trackingArr = rec.reception_tracking_number || rec.production_tracking_number || rec.shipping_tracking_number;
      const joined = Array.isArray(trackingArr) ? trackingArr.filter(Boolean).join(', ') : (trackingArr || '');
      if (rec._tracking && rec._tracking !== '-') return rec._tracking;
      return joined || rec.tracking_number || rec.tracking || `#${rec.id}`;
    },
    getRecordPartnerSummary(rec) {
      if (this.module === 'shipping') {
        return rec.client?.name || rec._clients || '—';
      }
      return rec.supplier?.name || rec._suppliers || rec.client?.name || '—';
    },

    // ─── Parent Field Helpers & Live Cascade ───────────────────────────────────
    getFieldDef(key) {
      return this.availableFields.find(f => f.key === key) || null;
    },
    getParentMasterColSm(key) {
      const t = this.getFieldDef(key)?.type;
      return (t === 'text' || t === 'tags' || t === 'multiselect') ? 12 : 6;
    },
    getParentMasterColMd(key) {
      const t = this.getFieldDef(key)?.type;
      return (t === 'text' || t === 'tags' || t === 'multiselect') ? 6 : 4;
    },
    getParentColMinWidth(key) {
      const t = this.getFieldDef(key)?.type;
      if (t === 'number' || t === 'boolean') return '135px';
      if (t === 'text' || t === 'tags' || t === 'multiselect') return '235px';
      return '190px';
    },
    isParentFieldActive(key) {
      return this.activeParentFieldKeys.includes(key);
    },
    defaultMasterValueForField(key) {
      const t = this.getFieldDef(key)?.type;
      if (t === 'multiselect' || t === 'tags') return [];
      return null;
    },
    toggleParentField(key) {
      if (this.isParentFieldActive(key)) {
        this.removeParentField(key);
        return;
      }
      this.activeParentFieldKeys.push(key);
      this.parentMasterValues[key] = this.defaultMasterValueForField(key);
      this.parentMasterTouched[key] = false;
      this.ensureOptionsForField(this.getFieldDef(key));
      this.reconcileCheckedParentsForLockMode();
    },
    selectAllParentFields() {
      for (const def of this.availableFields) {
        if (!this.isParentFieldActive(def.key)) {
          this.activeParentFieldKeys.push(def.key);
          this.parentMasterValues[def.key] = this.defaultMasterValueForField(def.key);
          this.parentMasterTouched[def.key] = false;
          this.ensureOptionsForField(def);
        }
      }
      this.reconcileCheckedParentsForLockMode();
    },
    removeParentField(key) {
      this.activeParentFieldKeys = this.activeParentFieldKeys.filter(k => k !== key);
      delete this.parentMasterValues[key];
      delete this.parentMasterTouched[key];
      delete this.masterDatePickerObjs[key];
      for (const rec of this.selectedRecords || []) {
        const id = Number(rec.id);
        if (this.parentRowDrafts[id] && this.parentRowOriginals[id]) {
          this.parentRowDrafts[id][key] = cloneFieldValue(this.parentRowOriginals[id][key]);
        }
      }
      this.reconcileCheckedParentsForLockMode();
    },
    clearParentFields() {
      for (const key of [...this.activeParentFieldKeys]) {
        this.removeParentField(key);
      }
    },
    reconcileCheckedParentsForLockMode() {
      const editableSet = new Set(this.editableRecords.map(r => Number(r.id)));
      this.checkedParentIds = this.checkedParentIds.filter(id => editableSet.has(Number(id)));
      for (const rec of this.selectedRecords || []) {
        const id = Number(rec.id);
        if (!editableSet.has(id) && this.parentRowDrafts[id] && this.parentRowOriginals[id]) {
          for (const fk of Object.keys(this.parentRowDrafts[id])) {
            this.parentRowDrafts[id][fk] = cloneFieldValue(this.parentRowOriginals[id][fk]);
          }
        }
      }
    },
    normalizeParentInputValue(def, val) {
      if (!def) return val;
      if (def.type === 'multiselect') {
        return Array.isArray(val) ? val.map(Number).filter(n => Number.isFinite(n) && n > 0) : [];
      }
      if (def.type === 'tags') {
        return Array.isArray(val)
          ? val.map(v => String(v ?? '').trim()).filter(Boolean)
          : [];
      }
      if (def.type === 'number') {
        return toNullableNumber(val);
      }
      if (def.type === 'boolean') {
        return (val === true || val === false) ? val : null;
      }
      if (def.type === 'date') {
        return val ? (normalizeYmd(val) || null) : null;
      }
      if (def.type === 'text') {
        return val === null || val === undefined ? '' : String(val);
      }
      if (def.type === 'select') {
        return val !== null && val !== undefined && val !== '' ? Number(val) : null;
      }
      return val === '' || val === undefined ? null : val;
    },
    onParentMasterDatePicked(fieldKey, val) {
      const ymd = val ? normalizeYmd(val) : null;
      this.masterDateMenus[fieldKey] = false;
      if (ymd) {
        this.onParentMasterChange(fieldKey, ymd);
      }
    },
    onParentMasterChange(fieldKey, rawVal) {
      const def = this.getFieldDef(fieldKey);
      const normalized = this.normalizeParentInputValue(def, rawVal);

      // Guard required fields against accidental null overwrite on clear
      if (def?.required && (normalized === null || normalized === '')) {
        this.parentMasterValues[fieldKey] = null;
        this.parentMasterTouched[fieldKey] = false;
        this.masterDatePickerObjs[fieldKey] = null;
        return;
      }
      if (def?.type === 'boolean' && normalized === null) {
        this.parentMasterValues[fieldKey] = null;
        this.parentMasterTouched[fieldKey] = false;
        return;
      }

      this.parentMasterValues[fieldKey] = cloneFieldValue(normalized);
      this.parentMasterTouched[fieldKey] = true;
      this.cascadeParentMasterValue(fieldKey, normalized);
    },
    cascadeParentMasterValue(fieldKey, val) {
      const editableSet = new Set(this.editableRecords.map(r => Number(r.id)));
      for (const id of this.checkedParentIds) {
        const numId = Number(id);
        if (!editableSet.has(numId) || !this.parentRowDrafts[numId]) continue;
        this.parentRowDrafts[numId][fieldKey] = cloneFieldValue(val);
      }
    },
    canReapplyParentMaster(fieldKey) {
      if (!this.parentMasterTouched[fieldKey]) return false;
      const def = this.getFieldDef(fieldKey);
      const val = this.parentMasterValues[fieldKey];
      if (def?.required && (val === null || val === undefined || val === '')) return false;
      return this.checkedEditableRecords.length > 0;
    },
    reapplyParentMaster(fieldKey) {
      if (!this.canReapplyParentMaster(fieldKey)) return;
      this.cascadeParentMasterValue(fieldKey, this.parentMasterValues[fieldKey]);
    },
    applyGroupedParentValue(fieldKey, rawValue) {
      const def = this.getFieldDef(fieldKey);
      if (def?.type === 'date') {
        const ymd = rawValue ? normalizeYmd(rawValue) : null;
        this.masterDatePickerObjs[fieldKey] = ymd ? new Date(`${ymd}T00:00:00`) : null;
        this.onParentMasterChange(fieldKey, ymd);
        return;
      }
      this.onParentMasterChange(fieldKey, cloneFieldValue(rawValue));
    },
    getParentDraftVal(recId, fieldKey) {
      return this.parentRowDrafts[Number(recId)]?.[fieldKey];
    },
    onParentRowInput(recId, fieldKey, rawVal) {
      const id = Number(recId);
      const def = this.getFieldDef(fieldKey);
      if (!this.parentRowDrafts[id]) return;
      this.parentRowDrafts[id][fieldKey] = this.normalizeParentInputValue(def, rawVal);
    },
    prepareRowDatePicker(recId, fieldKey) {
      const menuKey = `${recId}:${fieldKey}`;
      const ymd = this.getParentDraftVal(recId, fieldKey);
      this.rowDatePickerObjs[menuKey] = ymd ? new Date(`${ymd}T00:00:00`) : null;
    },
    onParentRowDatePicked(recId, fieldKey, val) {
      const menuKey = `${recId}:${fieldKey}`;
      if (val) {
        this.onParentRowInput(recId, fieldKey, normalizeYmd(val));
      }
      this.rowDateMenus[menuKey] = false;
    },
    isParentRecordChecked(recId) {
      return this.checkedParentSet.has(Number(recId));
    },
    setParentRecordChecked(recId, checked) {
      const id = Number(recId);
      const set = new Set(this.checkedParentIds.map(Number));
      if (checked) set.add(id);
      else set.delete(id);
      this.checkedParentIds = Array.from(set);
    },
    toggleAllEditableParents(checked) {
      if (checked) {
        this.checkAllEditableParents();
      } else {
        this.uncheckAllParents();
      }
    },
    checkAllEditableParents() {
      const targets = (this.activeSectionTab === 'details' && this.detailMode === 'add_line')
        ? this.detailCapableEditableRecords
        : this.editableRecords;
      this.checkedParentIds = targets.map(r => Number(r.id));
    },
    uncheckAllParents() {
      this.checkedParentIds = [];
    },
    areParentValuesEqual(def, a, b) {
      if (!def) return true;
      if (def.type === 'multiselect') {
        const arrA = Array.isArray(a) ? [...a].map(Number).sort((x, y) => x - y) : [];
        const arrB = Array.isArray(b) ? [...b].map(Number).sort((x, y) => x - y) : [];
        return JSON.stringify(arrA) === JSON.stringify(arrB);
      }
      if (def.type === 'tags') {
        const arrA = Array.isArray(a) ? a.map(v => String(v ?? '').trim()).filter(Boolean) : [];
        const arrB = Array.isArray(b) ? b.map(v => String(v ?? '').trim()).filter(Boolean) : [];
        return JSON.stringify(arrA) === JSON.stringify(arrB);
      }
      if (def.type === 'number') {
        return areNumbersEqual(a, b);
      }
      if (def.type === 'date') {
        return (normalizeYmd(a) || null) === (normalizeYmd(b) || null);
      }
      if (def.type === 'text') {
        const sA = a === null || a === undefined ? '' : String(a);
        const sB = b === null || b === undefined ? '' : String(b);
        return sA === sB;
      }
      if (def.type === 'boolean') {
        return Boolean(a) === Boolean(b) && (a === null || a === undefined) === (b === null || b === undefined);
      }
      return (a ?? null) === (b ?? null);
    },
    isParentCellModified(recId, fieldKey) {
      const id = Number(recId);
      const def = this.getFieldDef(fieldKey);
      const orig = this.parentRowOriginals[id]?.[fieldKey];
      const draft = this.parentRowDrafts[id]?.[fieldKey];
      return !this.areParentValuesEqual(def, orig, draft);
    },
    isParentRowModified(recId) {
      return this.activeParentFieldKeys.some(fk => this.isParentCellModified(recId, fk));
    },
    parentFieldModifiedCount(fieldKey) {
      return this.checkedEditableRecords.filter(r => this.isParentCellModified(r.id, fieldKey)).length;
    },
    isParentCellInvalid(recId, fieldKey) {
      const id = Number(recId);
      if (!this.checkedParentSet.has(id)) return false;
      const rec = (this.selectedRecords || []).find(r => Number(r.id) === id);
      if (!rec || !this.isRecordEditable(rec)) return false;
      const def = this.getFieldDef(fieldKey);
      const val = this.getParentDraftVal(id, fieldKey);
      if (def?.required) {
        if (val === null || val === undefined || val === '') return true;
        if (def.type === 'date') {
          const today = normalizeYmd(new Date());
          if (!/^\d{4}-\d{2}-\d{2}$/.test(val) || (today && val > today)) return true;
        }
      }
      if (def?.type === 'number' && val !== null && val !== undefined && val !== '') {
        const n = Number(val);
        if (!Number.isFinite(n) || n < 0 || n > 100) return true;
      }
      return false;
    },
    getChangedParentFieldsForRow(recId) {
      const id = Number(recId);
      const out = {};
      for (const fk of this.activeParentFieldKeys) {
        if (!this.isParentCellModified(id, fk)) continue;
        const def = this.getFieldDef(fk);
        let val = this.parentRowDrafts[id]?.[fk];
        if (def?.type === 'text') {
          val = (val !== null && val !== undefined && String(val).trim() !== '') ? String(val) : null;
        } else if (def?.type === 'multiselect' || def?.type === 'tags') {
          val = Array.isArray(val) ? [...val] : [];
        }
        out[fk] = val ?? null;
      }
      return out;
    },
    restoreParentRow(recId) {
      const id = Number(recId);
      if (!this.parentRowDrafts[id] || !this.parentRowOriginals[id]) return;
      for (const fk of Object.keys(this.parentRowOriginals[id])) {
        this.parentRowDrafts[id][fk] = cloneFieldValue(this.parentRowOriginals[id][fk]);
      }
    },
    restoreAllParentRows() {
      for (const rec of this.selectedRecords || []) {
        this.restoreParentRow(rec.id);
      }
      for (const fk of this.activeParentFieldKeys) {
        this.parentMasterValues[fk] = this.defaultMasterValueForField(fk);
        this.parentMasterTouched[fk] = false;
        this.masterDatePickerObjs[fk] = null;
      }
    },
    formatParentOriginalCell(rec, fieldKey) {
      const def = this.getFieldDef(fieldKey);
      const orig = this.parentRowOriginals[Number(rec.id)]?.[fieldKey];
      return this.formatFieldValue(rec, def, orig);
    },

    // ─── Store & Field Options ─────────────────────────────────────────────────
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
        return list.map(t => ({
          ...t,
          id: Number(t.id),
          _displayName: t.registration_plate || t.name || t[`name_${this.langCode}`] || t.matricule || `#${t.id}`,
        }));
      }
      return list.map(item => ({
        ...item,
        id: Number(item.id),
        _displayName: this.getLocalizedName(item),
      }));
    },
    getStockableItems(type) {
      let list = [];
      if (type === 'FishType') list = useFishType()?.list || [];
      else if (type === 'GuanoType') list = useGuanoType()?.list || [];
      else if (type === 'PackageType') list = usePackageType()?.list || [];
      return list.map(it => ({
        ...it,
        id: Number(it.id),
        _displayName: it[`name_${this.langCode}`] || it.name || it.name_in_invoice || it.name_fr || it.name_en || `#${it.id}`,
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
            const lbl = [`#${c.id}`, trk, dt, sup].filter(Boolean).join(' · ');
            return { ...c, id: Number(c.id), _label: lbl, _displayName: lbl };
          });
        } catch (e) {
          console.error('BulkUpdateDialog load charges error:', e);
        } finally {
          this.loadingOptions = false;
        }
        return;
      }
      const store = this.getStoreByKey(def.store);
      if (store && (!store.list || store.list.length === 0)) {
        const loader = store.fetch || store.fetchSuppliers || store.fetchClients || store.fetchWarehouses;
        if (typeof loader === 'function') {
          this.loadingOptions = true;
          try {
            await loader.call(store);
          } catch (e) {
            console.error(`BulkUpdateDialog load ${def.store} error:`, e);
          } finally {
            this.loadingOptions = false;
          }
        }
      }
    },
    async ensureAllOptionsLoaded() {
      const wh = useWarehouse();
      if (wh && (!wh.list || !wh.list.length) && typeof wh.fetchWarehouses === 'function') {
        try { await wh.fetchWarehouses(); } catch (_) {}
      }
      const sup = useSupplier();
      if (sup && (!sup.list || !sup.list.length) && typeof sup.fetchSuppliers === 'function') {
        try { await sup.fetchSuppliers(); } catch (_) {}
      }
      const cli = useClient();
      if (cli && (!cli.list || !cli.list.length) && typeof cli.fetchClients === 'function') {
        try { await cli.fetchClients(); } catch (_) {}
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
        if (Array.isArray(val)) return val.map(v => String(v ?? '').trim()).filter(Boolean);
        if (typeof val === 'string' && val.trim()) {
          try {
            const parsed = JSON.parse(val);
            if (Array.isArray(parsed)) return parsed.map(v => String(v ?? '').trim()).filter(Boolean);
          } catch (_) {}
          return val.split(',').map(s => s.trim()).filter(Boolean);
        }
        return [];
      }
      if (def.key === 'date') return normalizeYmd(rec.date) || null;
      if (def.type === 'select') {
        const rel = def.relKey ? rec[def.relKey] : null;
        const val = rec[def.key] ?? rel?.id ?? null;
        return val !== null && val !== undefined && val !== '' ? Number(val) : null;
      }
      if (def.key === 'observation') return (rec.observation ?? rec.description ?? '') || '';
      if (def.type === 'text') return rec[def.key] ?? '';
      if (def.type === 'number') return toNullableNumber(rec[def.key]);
      if (def.type === 'boolean') return rec[def.key] === null || rec[def.key] === undefined ? null : Boolean(rec[def.key]);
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
        if (Array.isArray(raw) && raw.length) {
          return raw.map(id => this.truckOptions.find(t => t.id === Number(id))?._displayName || `#${id}`).join(', ');
        }
        return '—';
      }
      if (def.type === 'tags') {
        return Array.isArray(raw) && raw.length ? raw.join(', ') : '—';
      }
      if (def.type === 'select') {
        const rel = def.relKey ? rec[def.relKey] : null;
        if (rel && Number(rel.id) === Number(raw)) {
          if (rel.name || rel[`name_${this.langCode}`]) return this.getLocalizedName(rel);
          if (rel.tracking_number) return `#${rel.id} · ${rel.tracking_number}`;
        }
        if (raw !== null && raw !== undefined) {
          const opt = this.getFieldOptions(def).find(o => Number(o.id) === Number(raw));
          return opt ? (opt._displayName || opt.name || `#${raw}`) : `#${raw}`;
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

    // ─── Tab 2: Detail Mode, Filter, Master Cascade & Live Recalc ──────────────
    onDetailModeChange(mode) {
      this.detailMode = mode;
      if (mode === 'add_line') {
        const capSet = new Set(this.detailCapableEditableRecords.map(r => Number(r.id)));
        this.checkedParentIds = this.checkedParentIds.filter(id => capSet.has(Number(id)));
      }
      this.reconcileCheckedParentsForLockMode();
      if (mode === 'update_matching') {
        this.checkedDetailIds = this.matchedEditableDetailRows.map(r => r.id);
      }
    },
    onToggleRecalculatePrices(val) {
      this.recalculatePrices = Boolean(val);
      if (this.detailMode === 'update_matching') {
        for (const row of this.checkedEditableDetailRows) {
          const draft = this.detailRowDrafts[row.id];
          const orig = this.detailRowOriginals[row.id];
          if (!draft || !orig) continue;
          if (this.recalculatePrices) {
            if (!this.detailRowManualTotal[row.id] && this.hasPriceDriverChanged(row.id)) {
              draft.total_price = this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, draft.total_price);
            }
          } else if (!this.detailRowManualTotal[row.id]) {
            draft.total_price = orig.total_price;
          }
        }
      } else if (this.detailMode === 'add_line' && this.recalculatePrices && !this.addLineManualTotal) {
        this.addLineForm.total_price = this.addLineComputedTotalPrice;
      }
    },
    resetDetailFilter(autoCheck = true) {
      this.detailFilter = {
        detail_category_id: null,
        stockable_type: null,
        stockable_id: null,
        warehouse_id: null,
        warehouse_operation: null,
      };
      this.detailPage = 1;
      if (autoCheck) {
        this.$nextTick(() => {
          this.checkedDetailIds = this.matchedEditableDetailRows.map(r => r.id);
        });
      }
    },
    onDetailFilterTypeChange(val) {
      this.detailFilter.stockable_type = val || null;
      this.detailFilter.stockable_id = null;
      this.detailPage = 1;
      this.$nextTick(() => {
        this.checkedDetailIds = this.matchedEditableDetailRows.map(r => r.id);
      });
    },
    onDetailFilterFieldChange(key, val) {
      this.detailFilter[key] = val === '' || val === undefined ? null : val;
      this.detailPage = 1;
      this.$nextTick(() => {
        this.checkedDetailIds = this.matchedEditableDetailRows.map(r => r.id);
      });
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
    getDetailFieldDef(key) {
      return this.availableDetailFields.find(f => f.key === key) || null;
    },
    getDetailColMinWidth(key) {
      if (key === 'stockable') return '305px';
      if (['nbr_box', 'weight', 'weight_invoice', 'unit_price', 'total_price'].includes(key)) return '130px';
      return '175px';
    },
    toggleDetailUpdateField(key) {
      if (this.activeDetailFieldKeys.includes(key)) {
        this.removeDetailField(key);
        return;
      }
      this.activeDetailFieldKeys.push(key);
    },
    selectAllDetailFields() {
      for (const df of this.availableDetailFields) {
        if (!this.activeDetailFieldKeys.includes(df.key)) {
          this.activeDetailFieldKeys.push(df.key);
        }
      }
    },
    removeDetailField(key) {
      this.activeDetailFieldKeys = this.activeDetailFieldKeys.filter(k => k !== key);
      if (key === 'stockable') {
        this.detailMasterValues.stockable_type = null;
        this.detailMasterValues.stockable_id = null;
        this.detailMasterValues.article_description = '';
      } else {
        this.detailMasterValues[key] = null;
      }
      delete this.detailMasterTouched[key];

      for (const row of this.detailRowsAll) {
        const draft = this.detailRowDrafts[row.id];
        const orig = this.detailRowOriginals[row.id];
        if (!draft || !orig) continue;
        if (key === 'stockable') {
          draft.stockable_type = orig.stockable_type;
          draft.stockable_id = orig.stockable_id;
          draft.article_description = orig.article_description;
        } else {
          draft[key] = orig[key];
          if (key === 'total_price') {
            this.detailRowManualTotal[row.id] = false;
            if (this.recalculatePrices && this.hasPriceDriverChanged(row.id)) {
              draft.total_price = this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, orig.total_price);
            }
          } else if (key === 'weight_invoice') {
            this.detailRowManualWeightInvoice[row.id] = false;
            if (this.module === 'charge' && this.shouldSyncWeightInvoice(orig, false)) {
              draft.weight_invoice = Number(draft.weight || 0) > 0 ? draft.weight : null;
            }
          } else if (['weight', 'nbr_box', 'unit_price'].includes(key) && this.recalculatePrices && !this.detailRowManualTotal[row.id]) {
            draft.total_price = this.hasPriceDriverChanged(row.id)
              ? this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, orig.total_price)
              : orig.total_price;
          }
        }
      }
    },
    clearDetailFields() {
      for (const dk of [...this.activeDetailFieldKeys]) {
        this.removeDetailField(dk);
      }
    },
    computeLineTotalPrice(weight, nbrBox, unitPrice, fallbackTotal) {
      const w = Number(weight || 0);
      const nbr = Number(nbrBox || 0);
      const up = Number(unitPrice || 0);
      if (unitPrice !== null && unitPrice !== undefined && unitPrice !== '' && up === 0) {
        return 0;
      }
      if (w > 0 && up > 0) return Math.round(w * up * 100) / 100;
      if (nbr > 0 && up > 0) return Math.round(nbr * up * 100) / 100;
      return fallbackTotal ?? null;
    },
    shouldSyncWeightInvoice(orig, isManual) {
      if (this.module !== 'charge' || isManual) return false;
      const oldW = Number(orig?.weight || 0);
      const oldWi = orig?.weight_invoice;
      return oldWi === null || oldWi === undefined || oldWi === '' || Math.abs(Number(oldWi) - oldW) < 0.009;
    },
    hasPriceDriverChanged(detailId) {
      const orig = this.detailRowOriginals[detailId];
      const draft = this.detailRowDrafts[detailId];
      if (!orig || !draft) return false;
      return !areNumbersEqual(orig.weight, draft.weight)
        || !areNumbersEqual(orig.nbr_box, draft.nbr_box)
        || !areNumbersEqual(orig.unit_price, draft.unit_price);
    },
    onDetailMasterChange(fieldKey, rawVal) {
      const isNum = ['nbr_box', 'weight', 'weight_invoice', 'unit_price', 'total_price'].includes(fieldKey);
      const isId = ['detail_category_id', 'package_type_id', 'warehouse_id', 'truck_id', 'supplier_id'].includes(fieldKey);
      let normalized = rawVal;
      if (isNum) normalized = toNullableNumber(rawVal);
      else if (isId) normalized = rawVal !== null && rawVal !== undefined && rawVal !== '' ? Number(rawVal) : null;
      else normalized = rawVal === '' || rawVal === undefined ? null : rawVal;

      if (fieldKey === 'detail_category_id' && normalized === null) {
        this.detailMasterValues.detail_category_id = null;
        this.detailMasterTouched.detail_category_id = false;
        return;
      }

      this.detailMasterValues[fieldKey] = normalized;
      this.detailMasterTouched[fieldKey] = true;
      this.cascadeDetailMasterValue(fieldKey, normalized);
    },
    cascadeDetailMasterValue(fieldKey, normalized) {
      for (const row of this.checkedEditableDetailRows) {
        const draft = this.detailRowDrafts[row.id];
        const orig = this.detailRowOriginals[row.id];
        if (!draft) continue;
        draft[fieldKey] = normalized;

        if (fieldKey === 'weight_invoice') {
          this.detailRowManualWeightInvoice[row.id] = normalized !== null;
        } else if (fieldKey === 'weight' && this.shouldSyncWeightInvoice(orig, this.detailRowManualWeightInvoice[row.id])) {
          draft.weight_invoice = Number(normalized || 0) > 0 ? normalized : null;
        }

        if (fieldKey === 'total_price') {
          if (normalized !== null) {
            this.detailRowManualTotal[row.id] = true;
          } else {
            this.detailRowManualTotal[row.id] = false;
            if (this.recalculatePrices) {
              draft.total_price = this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, draft.total_price);
            }
          }
        } else if (['weight', 'nbr_box', 'unit_price'].includes(fieldKey) && this.recalculatePrices) {
          this.detailRowManualTotal[row.id] = false;
          draft.total_price = this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, draft.total_price);
        }
      }
    },
    onDetailMasterStockableTypeChange(val) {
      const nextType = val || null;
      this.detailMasterValues.stockable_type = nextType;
      this.detailMasterValues.stockable_id = null;
      if (nextType === 'text') {
        this.detailMasterTouched.stockable = true;
        for (const row of this.checkedEditableDetailRows) {
          const draft = this.detailRowDrafts[row.id];
          if (!draft) continue;
          draft.stockable_type = 'text';
          draft.stockable_id = null;
        }
      } else {
        this.detailMasterValues.article_description = '';
        this.detailMasterTouched.stockable = false;
      }
    },
    onDetailMasterStockableIdChange(val) {
      const id = val !== null && val !== undefined && val !== '' ? Number(val) : null;
      this.detailMasterValues.stockable_id = id;
      if (id && this.detailMasterValues.stockable_type && this.detailMasterValues.stockable_type !== 'text') {
        this.detailMasterTouched.stockable = true;
        this.cascadeDetailMasterStockable();
      }
    },
    onDetailMasterArticleDescChange(val) {
      const text = val === null || val === undefined ? '' : String(val);
      this.detailMasterValues.article_description = text;
      this.detailMasterTouched.stockable = true;
      this.cascadeDetailMasterStockable();
    },
    cascadeDetailMasterStockable() {
      const t = this.detailMasterValues.stockable_type;
      const sid = this.detailMasterValues.stockable_id;
      const desc = this.detailMasterValues.article_description || '';
      if (!t) return;
      for (const row of this.checkedEditableDetailRows) {
        const draft = this.detailRowDrafts[row.id];
        if (!draft) continue;
        if (t === 'text') {
          draft.stockable_type = 'text';
          draft.stockable_id = null;
          draft.article_description = desc;
        } else if (sid) {
          draft.stockable_type = t;
          draft.stockable_id = Number(sid);
          draft.article_description = '';
        }
      }
    },
    canReapplyDetailMaster(dk) {
      if (this.checkedEditableDetailRows.length === 0) return false;
      if (dk === 'stockable') {
        const t = this.detailMasterValues.stockable_type;
        if (!t) return false;
        return t === 'text' ? true : Boolean(this.detailMasterValues.stockable_id);
      }
      if (dk === 'detail_category_id') return Boolean(this.detailMasterValues.detail_category_id);
      return Boolean(this.detailMasterTouched[dk]);
    },
    reapplyDetailMaster(dk) {
      if (!this.canReapplyDetailMaster(dk)) return;
      if (dk === 'stockable') {
        this.cascadeDetailMasterStockable();
      } else {
        this.cascadeDetailMasterValue(dk, this.detailMasterValues[dk]);
      }
    },
    applyDetailMasterChip(dk, rawValue, extra) {
      if (dk === 'stockable' && extra) {
        this.detailMasterValues.stockable_type = extra.stockable_type || 'text';
        this.detailMasterValues.stockable_id = extra.stockable_type === 'text' ? null : (rawValue ? Number(rawValue) : null);
        this.detailMasterValues.article_description = extra.stockable_type === 'text' ? (extra.article_description || '') : '';
        this.detailMasterTouched.stockable = true;
        this.cascadeDetailMasterStockable();
        return;
      }
      this.onDetailMasterChange(dk, rawValue);
    },
    applyDetailSummaryChipFromOff(groupKey, rawValue, extra) {
      this.detailMode = 'update_matching';
      this.checkedDetailIds = this.matchedEditableDetailRows.map(r => r.id);
      if (!this.activeDetailFieldKeys.includes(groupKey)) {
        this.activeDetailFieldKeys.push(groupKey);
      }
      this.$nextTick(() => {
        this.applyDetailMasterChip(groupKey, rawValue, extra);
      });
    },
    getGroupedValuesForDetailField(dk) {
      const rows = this.matchedDetailRows;
      const map = new Map();
      for (const r of rows) {
        let chipKey = null;
        let text = null;
        let rawValue = null;
        let extra = null;

        if (dk === 'detail_category_id' && r.detailCategoryId) {
          chipKey = String(r.detailCategoryId);
          text = r.categoryName;
          rawValue = r.detailCategoryId;
        } else if (dk === 'stockable') {
          chipKey = `${r.stockableType}:${r.stockableId ?? r.articleDescription}`;
          text = r.articleName;
          rawValue = r.stockableId;
          extra = { stockable_type: r.stockableType, article_description: r.articleDescription };
        } else if (dk === 'package_type_id' && r.packageTypeId) {
          chipKey = String(r.packageTypeId);
          text = r.packageName;
          rawValue = r.packageTypeId;
        } else if (dk === 'warehouse_id' && r.warehouseId) {
          chipKey = String(r.warehouseId);
          text = r.warehouseName;
          rawValue = r.warehouseId;
        } else if (dk === 'warehouse_operation' && r.warehouseOperation) {
          chipKey = r.warehouseOperation;
          text = r.warehouseOperation === 'stock_in' ? this.$t('stock_in') : this.$t('stock_out');
          rawValue = r.warehouseOperation;
        } else if (dk === 'truck_id' && r.truckId) {
          chipKey = String(r.truckId);
          text = r.truckName;
          rawValue = r.truckId;
        } else if (dk === 'supplier_id' && r.supplierId) {
          chipKey = String(r.supplierId);
          text = r.supplierName;
          rawValue = r.supplierId;
        } else if (['nbr_box', 'weight', 'weight_invoice', 'unit_price', 'total_price'].includes(dk)) {
          const propMap = {
            nbr_box: 'nbrBox',
            weight: 'weight',
            weight_invoice: 'weightInvoice',
            unit_price: 'unitPrice',
            total_price: 'totalPrice',
          };
          const val = r[propMap[dk]];
          if (val !== null && val !== undefined) {
            chipKey = String(val);
            const suffix = (dk === 'weight' || dk === 'weight_invoice')
              ? ' Kg'
              : ((dk === 'unit_price' || dk === 'total_price') ? ` ${this.main.currency}` : '');
            text = `${this.main.formatDisplayNumber(val)}${suffix}`;
            rawValue = val;
          }
        }

        if (!chipKey) continue;
        if (!map.has(chipKey)) {
          map.set(chipKey, { chipKey, text, rawValue, extra, count: 0 });
        }
        map.get(chipKey).count += 1;
      }
      return Array.from(map.values()).sort((a, b) => b.count - a.count).slice(0, 12);
    },

    // Detail Row Direct Editing & Helpers
    getDetailDraftVal(detailId, key) {
      return this.detailRowDrafts[Number(detailId)]?.[key];
    },
    onDetailRowStockableTypeChange(detailId, val) {
      const id = Number(detailId);
      const draft = this.detailRowDrafts[id];
      if (!draft) return;
      draft.stockable_type = val || 'text';
      draft.stockable_id = null;
      if (draft.stockable_type !== 'text') {
        draft.article_description = '';
      }
    },
    onDetailRowInput(detailId, fieldKey, rawVal) {
      const id = Number(detailId);
      const draft = this.detailRowDrafts[id];
      const orig = this.detailRowOriginals[id];
      if (!draft || !orig) return;

      const isNum = ['nbr_box', 'weight', 'weight_invoice', 'unit_price', 'total_price'].includes(fieldKey);
      const isId = ['detail_category_id', 'stockable_id', 'package_type_id', 'warehouse_id', 'truck_id', 'supplier_id'].includes(fieldKey);
      let normalized = rawVal;
      if (isNum) normalized = toNullableNumber(rawVal);
      else if (isId) normalized = rawVal !== null && rawVal !== undefined && rawVal !== '' ? Number(rawVal) : null;
      else if (fieldKey === 'article_description') normalized = rawVal === null || rawVal === undefined ? '' : String(rawVal);
      else normalized = rawVal === '' || rawVal === undefined ? null : rawVal;

      draft[fieldKey] = normalized;

      if (fieldKey === 'weight_invoice') {
        this.detailRowManualWeightInvoice[id] = normalized !== null;
      } else if (fieldKey === 'weight' && this.shouldSyncWeightInvoice(orig, this.detailRowManualWeightInvoice[id])) {
        draft.weight_invoice = Number(normalized || 0) > 0 ? normalized : null;
      }

      if (fieldKey === 'total_price') {
        if (normalized !== null) {
          this.detailRowManualTotal[id] = true;
        } else {
          this.detailRowManualTotal[id] = false;
          if (this.recalculatePrices) {
            draft.total_price = this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, orig.total_price);
          }
        }
      } else if (['weight', 'nbr_box', 'unit_price'].includes(fieldKey) && this.recalculatePrices) {
        this.detailRowManualTotal[id] = false;
        draft.total_price = this.computeLineTotalPrice(draft.weight, draft.nbr_box, draft.unit_price, orig.total_price);
      }
    },
    isDetailRowChecked(detailId) {
      return this.checkedDetailSet.has(Number(detailId));
    },
    setDetailRowChecked(detailId, checked) {
      const id = Number(detailId);
      const set = new Set(this.checkedDetailIds.map(Number));
      if (checked) set.add(id);
      else set.delete(id);
      this.checkedDetailIds = Array.from(set);
    },
    toggleAllMatchedEditableDetails(checked) {
      if (checked) this.checkAllMatchedEditableDetails();
      else this.uncheckAllDetails();
    },
    checkAllMatchedEditableDetails() {
      this.checkedDetailIds = this.matchedEditableDetailRows.map(r => r.id);
    },
    uncheckAllDetails() {
      this.checkedDetailIds = [];
    },
    isDetailCellModified(detailId, dk) {
      const id = Number(detailId);
      const orig = this.detailRowOriginals[id];
      const draft = this.detailRowDrafts[id];
      if (!orig || !draft) return false;
      if (dk === 'stockable') {
        return (orig.stockable_type || 'text') !== (draft.stockable_type || 'text')
          || (orig.stockable_id ?? null) !== (draft.stockable_id ?? null)
          || (orig.article_description || '') !== (draft.article_description || '');
      }
      if (['nbr_box', 'weight', 'weight_invoice', 'unit_price', 'total_price'].includes(dk)) {
        return !areNumbersEqual(orig[dk], draft[dk]);
      }
      return (orig[dk] ?? null) !== (draft[dk] ?? null);
    },
    isDetailTotalChanged(detailId) {
      return this.isDetailCellModified(detailId, 'total_price');
    },
    isDetailRowModified(detailId) {
      return this.activeDetailFieldKeys.some(dk => this.isDetailCellModified(detailId, dk));
    },
    detailFieldModifiedCount(dk) {
      return this.checkedEditableDetailRows.filter(r => this.isDetailCellModified(r.id, dk)).length;
    },
    isDetailCellInvalid(detailId, dk) {
      const id = Number(detailId);
      if (!this.checkedDetailSet.has(id)) return false;
      const draft = this.detailRowDrafts[id];
      if (!draft) return false;
      if (dk === 'stockable') {
        return draft.stockable_type && draft.stockable_type !== 'text' && !draft.stockable_id;
      }
      if (dk === 'detail_category_id') {
        return !draft.detail_category_id;
      }
      return false;
    },
    restoreDetailRow(detailId) {
      const id = Number(detailId);
      if (!this.detailRowDrafts[id] || !this.detailRowOriginals[id]) return;
      this.detailRowDrafts[id] = { ...this.detailRowOriginals[id] };
      this.detailRowManualTotal[id] = false;
      this.detailRowManualWeightInvoice[id] = false;
    },
    restoreAllDetailRows() {
      for (const row of this.detailRowsAll) {
        this.restoreDetailRow(row.id);
      }
      this.detailMasterValues = defaultDetailForm();
      this.detailMasterTouched = {};
    },
    formatDetailOriginalCell(row, dk) {
      if (dk === 'detail_category_id') return row.categoryName;
      if (dk === 'stockable') return row.articleName;
      if (dk === 'package_type_id') return row.packageName;
      if (dk === 'warehouse_id') return row.warehouseName;
      if (dk === 'warehouse_operation') {
        return row.warehouseOperation ? (row.warehouseOperation === 'stock_in' ? this.$t('stock_in') : this.$t('stock_out')) : '—';
      }
      if (dk === 'truck_id') return row.truckName;
      if (dk === 'supplier_id') return row.supplierName;
      const propMap = {
        nbr_box: 'nbrBox',
        weight: 'weight',
        weight_invoice: 'weightInvoice',
        unit_price: 'unitPrice',
        total_price: 'totalPrice',
      };
      const val = row[propMap[dk]];
      return val !== null && val !== undefined ? this.main.formatDisplayNumber(val) : '—';
    },
    getChangedDetailFieldsForRow(detailId) {
      const id = Number(detailId);
      const draft = this.detailRowDrafts[id];
      const catFk = DETAIL_CATEGORY_FK[this.module];
      const out = {};
      if (!draft) return out;

      for (const dk of this.activeDetailFieldKeys) {
        if (!this.isDetailCellModified(id, dk)) continue;

        if (dk === 'detail_category_id') {
          if (draft.detail_category_id) out[catFk] = Number(draft.detail_category_id);
        } else if (dk === 'stockable') {
          if (draft.stockable_type && draft.stockable_type !== 'text') {
            out.stockable_type = draft.stockable_type;
            out.stockable_id = draft.stockable_id ? Number(draft.stockable_id) : null;
            out.article_description = null;
          } else {
            out.stockable_type = 'text';
            out.stockable_id = null;
            out.article_description = draft.article_description?.trim() ? draft.article_description.trim() : null;
          }
        } else if (dk === 'total_price') {
          // Only include total_price if user explicitly edited/cleared total_price OR recalculatePrices is off
          if (this.detailRowManualTotal[id] || !this.recalculatePrices) {
            out.total_price = toNullableNumber(draft.total_price);
          }
        } else if (['nbr_box', 'weight', 'weight_invoice', 'unit_price'].includes(dk)) {
          out[dk] = toNullableNumber(draft[dk]);
        } else if (['package_type_id', 'warehouse_id', 'truck_id', 'supplier_id'].includes(dk)) {
          out[dk] = draft[dk] ? Number(draft[dk]) : null;
        } else if (dk === 'warehouse_operation') {
          out.warehouse_operation = draft.warehouse_operation || null;
        }
      }

      // Also honor explicit manual total_price override even if total_price chip wasn't the trigger
      if (this.detailRowManualTotal[id] && this.activeDetailFieldKeys.includes('total_price') && !('total_price' in out)) {
        if (this.isDetailCellModified(id, 'total_price')) {
          out.total_price = toNullableNumber(draft.total_price);
        }
      }

      return out;
    },

    // Add New Detail Line Helpers
    getWarehouseOptionsForCategory(catId, preserveWarehouseId = null) {
      const cat = catId ? this.detailCategoryById.get(Number(catId)) : null;
      const filtered = filterWarehousesByAllowedStockRegimes(
        this.rawMerchandiseWarehouses,
        cat?.allowed_stock_regimes,
        { preserveWarehouseId }
      );
      return filtered.map(w => ({
        ...w,
        id: Number(w.id),
        _displayName: w._preservedOutsideRegime
          ? `${w.name || '#' + w.id} (${this.$t('historical_warehouse_outside_regime')})`
          : (w.name || `#${w.id}`),
      }));
    },
    getWarehouseOptionsForDetailRow(detailId) {
      const id = Number(detailId);
      const draft = this.detailRowDrafts[id];
      const orig = this.detailRowOriginals[id];
      const effectiveCatId = draft?.detail_category_id ?? orig?.detail_category_id ?? null;
      const preserveWhId = draft?.warehouse_id ?? orig?.warehouse_id ?? null;
      return this.getWarehouseOptionsForCategory(effectiveCatId, preserveWhId);
    },
    onAddLineCategoryChange(catId) {
      const cat = catId ? this.detailCategoryById.get(Number(catId)) : null;
      if (this.addLineForm.warehouse_id != null && cat) {
        const wh = this.rawMerchandiseWarehouses.find(w => Number(w.id) === Number(this.addLineForm.warehouse_id));
        if (!isWarehouseAllowedByStockRegimes(wh, cat.allowed_stock_regimes)) {
          this.addLineForm.warehouse_id = null;
        }
      }
    },
    onAddLineStockableTypeChange(val) {
      this.addLineForm.stockable_id = null;
      if (val && val !== 'text') {
        this.addLineForm.article_description = '';
      }
    },
    onAddLineDriverInput(fieldKey, rawVal) {
      this.addLineForm[fieldKey] = toNullableNumber(rawVal);
      if (this.recalculatePrices && !this.addLineManualTotal) {
        this.addLineForm.total_price = this.addLineComputedTotalPrice;
      }
    },
    onAddLineTotalPriceInput(rawVal) {
      const num = toNullableNumber(rawVal);
      this.addLineForm.total_price = num;
      this.addLineManualTotal = num !== null;
      if (num === null && this.recalculatePrices) {
        this.addLineForm.total_price = this.addLineComputedTotalPrice;
      }
    },
    buildNewDetailPayload() {
      const src = this.addLineForm;
      const catFk = DETAIL_CATEGORY_FK[this.module];
      const out = {
        [catFk]: Number(src.detail_category_id),
      };

      if (src.stockable_type && src.stockable_type !== 'text') {
        out.stockable_type = src.stockable_type;
        out.stockable_id = src.stockable_id ? Number(src.stockable_id) : null;
        out.article_description = null;
      } else {
        out.stockable_type = 'text';
        out.stockable_id = null;
        if (src.article_description?.trim()) {
          out.article_description = src.article_description.trim();
        }
      }

      if (src.package_type_id) out.package_type_id = Number(src.package_type_id);
      if (src.nbr_box !== null && src.nbr_box !== '') out.nbr_box = Number(src.nbr_box);
      if (src.weight !== null && src.weight !== '') out.weight = Number(src.weight);
      if (this.module === 'charge' && src.weight_invoice !== null && src.weight_invoice !== '') {
        out.weight_invoice = Number(src.weight_invoice);
      }
      if (src.unit_price !== null && src.unit_price !== '') out.unit_price = Number(src.unit_price);
      if (src.total_price !== null && src.total_price !== '') out.total_price = Number(src.total_price);
      if (src.warehouse_id) out.warehouse_id = Number(src.warehouse_id);
      if (src.warehouse_operation) out.warehouse_operation = src.warehouse_operation;
      if (src.truck_id) out.truck_id = Number(src.truck_id);
      if (this.module === 'charge' && src.supplier_id) out.supplier_id = Number(src.supplier_id);

      return out;
    },

    // Payload Uniformity Helpers
    arePayloadsIdentical(list) {
      if (!list.length) return true;
      const firstStr = this.canonicalizePayload(list[0]);
      for (let i = 1; i < list.length; i++) {
        if (this.canonicalizePayload(list[i]) !== firstStr) return false;
      }
      return true;
    },
    canonicalizePayload(obj) {
      const sorted = {};
      for (const k of Object.keys(obj).sort()) {
        const v = obj[k];
        sorted[k] = Array.isArray(v) ? [...v] : v;
      }
      return JSON.stringify(sorted);
    },

    onDialogModelUpdate(v) {
      this.$emit('update:modelValue', v);
    },
    close() {
      this.$emit('update:modelValue', false);
    },
    async submit() {
      if (!this.canSubmit) return;

      this.submitting = true;
      this.errorMsg = '';
      try {
        const endpoint = MODULE_ENDPOINTS[this.module];
        const responseKey = MODULE_RESPONSE_KEYS[this.module];
        const ids = [...this.targetRecordIds];

        const body = { ids };

        // 1. Parent Record Fields (uniform `fields` vs per-row `record_updates`)
        const parentEntries = this.modifiedParentEntries;
        let emittedFieldsSummary = {};
        if (parentEntries.length > 0) {
          const allTargetIdsCovered = parentEntries.length === ids.length;
          if (allTargetIdsCovered && this.arePayloadsIdentical(parentEntries.map(e => e.fields))) {
            body.fields = parentEntries[0].fields;
            emittedFieldsSummary = parentEntries[0].fields;
          } else {
            body.record_updates = parentEntries.map(e => ({ id: e.id, fields: e.fields }));
            emittedFieldsSummary = parentEntries.reduce((acc, e) => ({ ...acc, ...e.fields }), {});
          }
        }

        // 2. Detail Operations (`update_matching` or `add_line`)
        if (this.detailMode === 'update_matching' && this.modifiedDetailEntries.length > 0) {
          const cleanFilter = {};
          for (const [k, v] of Object.entries(this.detailFilter)) {
            if (v !== null && v !== '' && v !== undefined) {
              cleanFilter[k] = v;
            }
          }
          const detailEntries = this.modifiedDetailEntries;
          const detailIds = detailEntries.map(e => Number(e.id));

          if (this.arePayloadsIdentical(detailEntries.map(e => e.updates))) {
            body.detail_operations = {
              mode: 'update_matching',
              detail_ids: detailIds,
              recalculate_prices: this.recalculatePrices,
              filter: cleanFilter,
              updates: detailEntries[0].updates,
            };
          } else {
            body.detail_operations = {
              mode: 'update_matching',
              detail_ids: detailIds,
              recalculate_prices: this.recalculatePrices,
              filter: cleanFilter,
              detail_updates: detailEntries.map(e => ({ id: Number(e.id), updates: e.updates })),
            };
          }
        } else if (this.detailMode === 'add_line') {
          body.detail_operations = {
            mode: 'add_line',
            recalculate_prices: this.recalculatePrices,
            new_detail: this.buildNewDetailPayload(),
          };
        }

        const res = await axios.post(endpoint, body);
        const updatedRecords = res.data?.records || res.data?.[responseKey] || [];
        this.$emit('updated', {
          updated_count: res.data?.updated_count ?? updatedRecords.length,
          detail_updated_count: res.data?.detail_updated_count ?? 0,
          detail_added_count: res.data?.detail_added_count ?? 0,
          skipped_invoiced_ids: res.data?.skipped_invoiced_ids || [],
          changed_fields: res.data?.changed_fields || Object.keys(emittedFieldsSummary),
          warehouse_touched: Boolean(res.data?.warehouse_touched),
          records: updatedRecords,
          fields: emittedFieldsSummary,
          detail_operations: body.detail_operations || null,
        });
        this.close();
      } catch (e) {
        this.errorMsg = e.response?.data?.message || e.message || this.$t('an_error_occurred');
      } finally {
        this.submitting = false;
      }
    },
  },
};
</script>

<style scoped>
.bulk-dialog-card {
  font-family: 'Inter', sans-serif;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}

.bulk-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.24);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.bulk-hero-title {
  font-size: 17px;
  font-weight: 800;
  letter-spacing: 0.2px;
  line-height: 1.2;
}

.bulk-tabs-bar {
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-surface), 1);
}

.bulk-panel {
  background: rgba(var(--v-theme-surface), 1);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}

.bulk-master-field-card {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
  transition: border-color 0.18s ease;
}

.bulk-master-field-card:hover {
  border-color: var(--bulk-accent-border);
}

.bulk-step-badge {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  font-size: 11px;
  font-weight: 800;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.bulk-hint-banner {
  background: var(--bulk-accent-soft);
  border: 1px solid var(--bulk-accent-border);
}

.bulk-dashed-top {
  border-top: 1px dashed rgba(var(--v-theme-on-surface), 0.12);
}

.bulk-table-scroll {
  overflow-x: auto;
  width: 100%;
}

.bulk-interactive-table :deep(th) {
  font-size: 11px !important;
  font-weight: 700 !important;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  white-space: nowrap;
  background: rgba(var(--v-theme-on-surface), 0.025);
  padding: 8px 10px !important;
}

.bulk-interactive-table :deep(td) {
  padding: 8px 10px !important;
  vertical-align: middle;
}

.bulk-row-locked {
  opacity: 0.65;
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.bulk-row-modified {
  background: var(--bulk-accent-soft);
}

.bulk-cell-modified {
  background: var(--bulk-accent-mid);
  box-shadow: inset 2px 0 0 var(--bulk-accent);
}

.bulk-cell-error {
  background: rgba(244, 67, 54, 0.08);
  box-shadow: inset 2px 0 0 rgb(244, 67, 54);
}

.bulk-mode-toggle {
  height: auto !important;
  flex-wrap: wrap;
}

.bulk-dialog-footer {
  background: rgba(var(--v-theme-surface), 1);
}
</style>
