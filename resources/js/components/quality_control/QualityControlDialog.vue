<template>
  <v-dialog
    v-model="dialogModel"
    max-width="1180"
    :fullscreen="$vuetify.display.smAndDown"
    persistent
    scrollable
  >
    <v-card
      class="qcd-card d-flex flex-column"
      :class="$vuetify.display.smAndDown ? 'rounded-0' : 'rounded-xl'"
      elevation="0"
    >
      <!-- ZONE 1A: Compact Petrol-Cyan Hero Header + Multi-Lot Switcher -->
      <div class="qcd-hero">
        <div class="qcd-hero-glow"></div>
        <div class="qcd-hero-top">
          <div class="d-flex align-center ga-3 flex-wrap" style="min-width: 0;">
            <div class="qcd-hero-icon">
              <v-icon size="26" color="white">
                {{ isEditing ? 'mdi-clipboard-edit-outline' : 'mdi-clipboard-check-outline' }}
              </v-icon>
            </div>
            <div style="min-width: 0;">
              <div class="d-flex align-center flex-wrap ga-2">
                <span class="qcd-hero-title">
                  {{ isEditing ? $t('qc_edit_inspection') : $t('qc_new_inspection') }}
                </span>
                <v-chip
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="13">{{ sourceTypeIcon(activeSourceType) }}</v-icon>
                  {{ heroSourceLabel }}
                </v-chip>
                <v-chip
                  v-if="isEditing && (form.reference_code || existingQcId)"
                  size="x-small"
                  color="white"
                  variant="outlined"
                  class="font-weight-bold qcd-mono"
                >
                  {{ form.reference_code || ('QC #' + existingQcId) }}
                </v-chip>
              </div>
              <div v-if="heroSubtitle" class="text-white text-caption mt-1" style="opacity: .84;">
                {{ heroSubtitle }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-1 flex-shrink-0">
            <v-btn
              v-if="qcList.length > 1"
              size="small"
              variant="tonal"
              color="white"
              rounded="pill"
              prepend-icon="mdi-printer-outline"
              class="text-none font-weight-medium mr-1"
              @click="printAllLots"
            >
              {{ $t('qc_print_all') }} ({{ qcList.length }})
            </v-btn>
            <v-btn icon variant="text" color="white" size="small" @click="close">
              <v-icon>mdi-close</v-icon>
            </v-btn>
          </div>
        </div>

        <!-- Multi-Lot Switcher Pills (for Sources with 1+ existing inspections) -->
        <div v-if="qcList.length > 0" class="qcd-lot-strip">
          <div class="d-flex align-center ga-2 flex-nowrap overflow-x-auto pb-1">
            <span class="text-caption text-white font-weight-medium flex-shrink-0" style="opacity: .8;">
              {{ $t('qc_inspection_history') }}:
            </span>
            <button
              v-for="qc in qcList"
              :key="qc.id"
              type="button"
              class="qcd-lot-pill"
              :class="{ 'qcd-lot-pill--active': Number(existingQcId) === Number(qc.id) }"
              @click="selectExistingQc(qc)"
            >
              <span
                class="qcd-lot-dot"
                :style="{ background: conformityColorHex(qc.conformity_status) }"
              ></span>
              <span class="qcd-lot-pill-text">
                {{ qc.species || qc.reference_code || ('#' + qc.id) }}
              </span>
              <span v-if="qc.conformity_score != null" class="qcd-lot-pill-score">
                {{ Math.round(Number(qc.conformity_score)) }}%
              </span>
            </button>

            <button
              v-if="canCreate"
              type="button"
              class="qcd-lot-pill qcd-lot-pill--add"
              :class="{ 'qcd-lot-pill--active': !isEditing }"
              @click="startNewLotInspection"
            >
              <v-icon size="14">mdi-plus</v-icon>
              <span>{{ $t('qc_add_lot_inspection') }}</span>
            </button>
          </div>
        </div>
      </div>

      <!-- ZONE 1B: Sticky Live Conformity Bar (always visible above scroll region) -->
      <div class="qcd-sticky-bar">
        <div class="d-flex align-center flex-wrap ga-2">
          <!-- Animated Conformity Score Pill -->
          <div
            class="qcd-conformity-pill"
            :class="'qcd-conformity-pill--' + liveEval.conformity_status"
          >
            <v-icon size="16" :color="conformityColorHex(liveEval.conformity_status)">
              {{ liveEval.critical_failed ? 'mdi-shield-alert' : conformityIcon(liveEval.conformity_status) }}
            </v-icon>
            <span v-if="liveEval.critical_failed" class="font-weight-bold text-error">
              {{ $t('qc_conformity_fail') }} · {{ $t('qc_critical_ccp') }}
            </span>
            <span v-else class="font-weight-bold">
              <template v-if="liveEval.conformity_score !== null && liveEval.conformity_score !== undefined">
                {{ Math.round(liveEval.conformity_score) }}% ·
              </template>
              {{ $t('qc_conformity_' + (liveEval.conformity_status || 'pending')) }}
            </span>
          </div>

          <v-chip
            v-if="liveEval.overall_grade"
            size="small"
            :color="gradeColor(liveEval.overall_grade)"
            variant="flat"
            class="font-weight-bold text-white"
          >
            <v-icon start size="14">{{ gradeIcon(liveEval.overall_grade) }}</v-icon>
            {{ $t('qc_grade_' + liveEval.overall_grade) }}
          </v-chip>

          <v-chip
            v-if="effectiveDecision"
            size="small"
            :color="decisionColor(effectiveDecision)"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ $t('qc_decision_' + effectiveDecision) }}
          </v-chip>
        </div>

        <!-- Required Parameters Progress -->
        <div class="qcd-progress-wrap">
          <div class="d-flex align-center justify-space-between text-caption mb-1">
            <span class="text-medium-emphasis font-weight-medium">{{ $t('qc_required_progress') }}</span>
            <span
              class="font-weight-bold"
              :class="requiredProgressPercent === 100 ? 'text-success' : ''"
            >
              {{ liveEval.required_completed }} / {{ liveEval.required_total }}
            </span>
          </div>
          <v-progress-linear
            :model-value="requiredProgressPercent"
            :color="requiredProgressPercent === 100 ? 'success' : '#0E7490'"
            height="6"
            rounded
          />
        </div>

        <!-- Quick Toolbar Actions -->
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-tooltip :text="$t('qc_optimal_filled_hint')" location="bottom">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-if="canModifyForm && applicableParameters.length > 0"
                v-bind="tipProps"
                size="small"
                variant="tonal"
                color="#0E7490"
                rounded="pill"
                prepend-icon="mdi-auto-fix"
                class="text-none font-weight-bold"
                @click="fillAllOptimal"
              >
                {{ $t('qc_set_all_optimal') }}
              </v-btn>
            </template>
          </v-tooltip>

          <v-btn
            v-if="isEditing"
            size="small"
            variant="outlined"
            color="#0E7490"
            rounded="pill"
            prepend-icon="mdi-printer-outline"
            class="text-none font-weight-medium"
            @click="printCurrent"
          >
            {{ $t('qc_print_certificate') }}
          </v-btn>
        </div>
      </div>

      <!-- ZONE 2: Scrollable 2-Column Split Pane -->
      <v-card-text class="qcd-body pa-4 pa-sm-5">
        <v-row v-if="loadingInit">
          <!-- LEFT RAIL SKELETON: Source Picker + Compact Inputs -->
          <v-col cols="12" md="4">
            <div class="qcd-rail-card pa-4">
              <div class="d-flex align-center ga-2 mb-2">
                <div class="skel-bone flex-shrink-0" style="width: 17px; height: 17px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 132px; height: 13px;"></div>
              </div>

              <!-- 2x2 Source Picker Grid -->
              <div class="qcd-source-grid mb-3">
                <div v-for="s in 4" :key="'qcd-skel-src-' + s" class="skel-bone" style="width: 100%; height: 34px; border-radius: 10px;"></div>
              </div>

              <div class="skel-bone mb-4" style="width: 100%; height: 40px; border-radius: 8px;"></div>

              <v-divider class="mb-4" />

              <!-- Template Select Skeleton -->
              <div class="d-flex align-center ga-2 mb-2">
                <div class="skel-bone flex-shrink-0" style="width: 17px; height: 17px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 120px; height: 13px;"></div>
              </div>
              <div class="skel-bone mb-4" style="width: 100%; height: 40px; border-radius: 8px;"></div>

              <v-divider class="mb-4" />

              <!-- Lot Context & 4 Compact Inputs -->
              <div class="d-flex align-center ga-2 mb-3">
                <div class="skel-bone flex-shrink-0" style="width: 17px; height: 17px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 112px; height: 13px;"></div>
              </div>

              <div class="qcd-storage-pills mb-3">
                <div v-for="st in 3" :key="'qcd-skel-st-' + st" class="skel-bone" style="width: 100%; height: 34px; border-radius: 10px;"></div>
              </div>

              <div class="d-flex flex-column ga-3">
                <div v-for="f in 4" :key="'qcd-skel-inp-' + f" class="skel-bone" style="width: 100%; height: 40px; border-radius: 8px;"></div>
              </div>
            </div>
          </v-col>

          <!-- RIGHT MAIN PANE SKELETON: Score Summary Bar + 3 Checklist Category Cards -->
          <v-col cols="12" md="8">
            <!-- Top Checklist Score Summary Bar -->
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone flex-shrink-0" style="width: 18px; height: 18px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 176px; height: 14px;"></div>
                <div class="skel-bone skel-pill" style="width: 48px; height: 20px;"></div>
              </div>
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-pill" style="width: 72px; height: 20px;"></div>
                <div class="skel-bone skel-pill" style="width: 78px; height: 20px;"></div>
              </div>
            </div>

            <!-- 3 Checklist Category Cards -->
            <div class="d-flex flex-column ga-3 mb-4">
              <div v-for="g in 3" :key="'qcd-skel-grp-' + g" class="qcd-cat-group">
                <div class="qcd-cat-header" style="cursor: default;">
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone flex-shrink-0" style="width: 30px; height: 30px; border-radius: 9px;"></div>
                    <div class="skel-bone" style="width: 138px; height: 14px;"></div>
                    <div class="skel-bone skel-pill" style="width: 28px; height: 18px;"></div>
                  </div>
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone skel-pill" style="width: 58px; height: 18px;"></div>
                    <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
                  </div>
                </div>
                <div class="qcd-cat-body pa-3 d-flex flex-column ga-3">
                  <div v-for="p in 2" :key="'qcd-skel-param-' + g + '-' + p" class="qcd-param-card">
                    <div class="d-flex align-center justify-space-between ga-2 mb-2">
                      <div class="d-flex align-center ga-2">
                        <div class="skel-bone skel-circle flex-shrink-0" style="width: 18px; height: 18px;"></div>
                        <div class="skel-bone" :style="{ width: p === 1 ? '148px' : '124px', height: '13px' }"></div>
                      </div>
                      <div class="skel-bone skel-pill" style="width: 64px; height: 20px;"></div>
                    </div>
                    <v-row v-if="p === 1" dense>
                      <v-col v-for="b in 4" :key="'qcd-skel-eu-' + g + '-' + b" cols="6" sm="3">
                        <div class="skel-bone" style="width: 100%; height: 36px; border-radius: 10px;"></div>
                      </v-col>
                    </v-row>
                    <v-row v-else dense align="center">
                      <v-col cols="12" sm="5">
                        <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 8px;"></div>
                      </v-col>
                      <v-col cols="12" sm="7">
                        <div class="skel-bone skel-pill mb-2" style="width: 100%; height: 8px;"></div>
                        <div class="d-flex justify-space-between">
                          <div class="skel-bone" style="width: 34px; height: 10px;"></div>
                          <div class="skel-bone" style="width: 44px; height: 10px;"></div>
                          <div class="skel-bone" style="width: 34px; height: 10px;"></div>
                        </div>
                      </v-col>
                    </v-row>
                  </div>
                </div>
              </div>
            </div>

            <!-- Conclusion Card Skeleton -->
            <div class="qcd-conclusion-card pa-4">
              <div class="d-flex align-center justify-space-between ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="skel-bone flex-shrink-0" style="width: 18px; height: 18px; border-radius: 4px;"></div>
                  <div class="skel-bone" style="width: 104px; height: 14px;"></div>
                </div>
                <div class="skel-bone skel-pill" style="width: 142px; height: 24px;"></div>
              </div>
              <v-row dense>
                <v-col v-for="v in 3" :key="'qcd-skel-verdict-' + v" cols="12" sm="4">
                  <div class="qcd-verdict-tile">
                    <div class="skel-bone mb-2" style="width: 72px; height: 11px;"></div>
                    <div class="skel-bone skel-pill" style="width: 86px; height: 24px;"></div>
                  </div>
                </v-col>
              </v-row>
            </div>
          </v-col>
        </v-row>

        <v-row v-else>
          <!-- LEFT RAIL: Lot Context, Source Picker & Template -->
          <v-col cols="12" md="4">
            <div class="qcd-rail-card pa-4">
              <!-- Source Module & Record Picker (when opened from QualityControlWorkspace) -->
              <template v-if="allowSourcePicker && !isEditing">
                <div class="qcd-section-title mb-2">
                  <v-icon size="17" color="#0E7490">mdi-source-branch</v-icon>
                  <span>{{ $t('qc_select_source_type') }}</span>
                </div>

                <div class="qcd-source-grid mb-3">
                  <button
                    v-for="src in sourceModuleOptions"
                    :key="src.value"
                    type="button"
                    class="qcd-source-btn"
                    :class="{ 'qcd-source-btn--active': activeSourceType === src.value }"
                    :style="activeSourceType === src.value ? { borderColor: src.color, background: src.bg, color: src.color } : undefined"
                    @click="onSelectSourceType(src.value)"
                  >
                    <v-icon size="16">{{ src.icon }}</v-icon>
                    <span>{{ src.label }}</span>
                  </button>
                </div>

                <v-autocomplete
                  v-if="activeSourceType !== 'standalone'"
                  v-model="selectedSourceId"
                  :items="sourceOptions"
                  item-title="displayLabel"
                  item-value="id"
                  :label="$t('qc_select_source_record')"
                  :loading="loadingSourceOptions"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  prepend-inner-icon="mdi-file-link-outline"
                  hide-details="auto"
                  clearable
                  class="mb-4"
                  @update:model-value="onSourceRecordPicked"
                >
                  <template #item="{ props: itemProps, item }">
                    <v-list-item v-bind="itemProps" :subtitle="item.raw.subtitle" />
                  </template>
                </v-autocomplete>

                <v-divider class="mb-4" />
              </template>

              <!-- Checklist Template Selector -->
              <div class="qcd-section-title mb-2">
                <v-icon size="17" color="#0E7490">mdi-clipboard-list-outline</v-icon>
                <span>{{ $t('qc_template_select') }}</span>
              </div>
              <v-select
                v-model="form.quality_template_id"
                :items="templateOptions"
                item-title="title"
                item-value="value"
                :label="$t('qc_template_select')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#0E7490"
                prepend-inner-icon="mdi-file-document-check-outline"
                hide-details="auto"
                :disabled="!canModifyForm"
                class="mb-4"
                @update:model-value="onTemplateChanged"
              />

              <v-divider class="mb-4" />

              <!-- Lot & Traceability Metadata -->
              <div class="qcd-section-title mb-3">
                <v-icon size="17" color="#0E7490">mdi-package-variant-closed</v-icon>
                <span>{{ $t('qc_lot_context') }}</span>
              </div>

              <!-- Storage Type Segmented Pills -->
              <div class="mb-3">
                <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                  {{ $t('qc_storage_type') }}
                </div>
                <div class="qcd-storage-pills">
                  <button
                    v-for="st in storageTypeOptions"
                    :key="st.value"
                    type="button"
                    class="qcd-storage-btn"
                    :class="{ 'qcd-storage-btn--active': form.storage_type === st.value }"
                    :disabled="!canModifyForm"
                    @click="onStorageTypeChange(st.value)"
                  >
                    <v-icon size="15">{{ st.icon }}</v-icon>
                    <span>{{ st.label }}</span>
                  </button>
                </div>
              </div>

              <div class="d-flex flex-column ga-3">
                <v-text-field
                  v-model="form.lot_id"
                  :label="$t('qc_lot_id')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  prepend-inner-icon="mdi-identifier"
                  hide-details="auto"
                  :readonly="!canModifyForm"
                />

                <v-combobox
                  v-model="form.species"
                  :items="speciesSuggestions"
                  :label="$t('qc_species')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  prepend-inner-icon="mdi-fish"
                  hide-details="auto"
                  clearable
                  :readonly="!canModifyForm"
                />

                <v-text-field
                  v-model="form.quantity_kg"
                  :label="$t('qc_quantity_kg')"
                  type="number"
                  step="0.01"
                  min="0"
                  suffix="Kg"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  prepend-inner-icon="mdi-weight-kilogram"
                  hide-details="auto"
                  :readonly="!canModifyForm"
                />

                <v-select
                  v-model="form.inspection_type"
                  :items="inspectionTypeOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_inspection_type')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  prepend-inner-icon="mdi-clipboard-pulse-outline"
                  hide-details="auto"
                  :disabled="!canModifyForm"
                />

                <!-- Catch Date -->
                <v-menu v-model="catchDateMenu" :close-on-content-click="false" location="bottom">
                  <template #activator="{ props: menuProps }">
                    <v-text-field
                      v-bind="canModifyForm ? menuProps : {}"
                      v-model="form.catch_date"
                      :label="$t('qc_catch_date')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      prepend-inner-icon="mdi-calendar-outline"
                      hide-details="auto"
                      readonly
                      :clearable="canModifyForm"
                      @click:clear="form.catch_date = ''"
                    />
                  </template>
                  <v-date-picker
                    v-model="catchDatePicker"
                    color="#0E7490"
                    :max="maxPickerDate"
                    @update:model-value="onCatchDatePick"
                  />
                </v-menu>

                <!-- Inspection Date -->
                <v-menu v-model="inspDateMenu" :close-on-content-click="false" location="bottom">
                  <template #activator="{ props: menuProps }">
                    <v-text-field
                      v-bind="canModifyForm ? menuProps : {}"
                      v-model="form.inspection_date"
                      :label="$t('qc_inspection_date') + ' *'"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      prepend-inner-icon="mdi-calendar-check"
                      hide-details="auto"
                      readonly
                    />
                  </template>
                  <v-date-picker
                    v-model="inspDatePicker"
                    color="#0E7490"
                    :max="maxPickerDate"
                    @update:model-value="onInspDatePick"
                  />
                </v-menu>

                <v-text-field
                  v-model="form.inspector_name"
                  :label="$t('qc_inspector')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  prepend-inner-icon="mdi-account-hard-hat"
                  hide-details="auto"
                  :readonly="!canModifyForm"
                />
              </div>
            </div>
          </v-col>

          <!-- RIGHT MAIN PANE: Dynamic Parameter Evaluation Checklist + Conclusion -->
          <v-col cols="12" md="8">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="qcd-section-title">
                <v-icon size="18" color="#0E7490">mdi-format-list-checks</v-icon>
                <span>{{ $t('qc_checklist_evaluation') }}</span>
                <v-chip size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold ml-1">
                  {{ liveEval.evaluated_params_count }} / {{ applicableParameters.length }}
                </v-chip>
              </div>

              <div v-if="liveEval.failed_params_count > 0 || liveEval.warning_params_count > 0" class="d-flex align-center ga-2">
                <v-chip v-if="liveEval.failed_params_count > 0" size="x-small" color="error" variant="tonal" class="font-weight-bold">
                  <v-icon start size="12">mdi-close-circle</v-icon>
                  {{ liveEval.failed_params_count }} {{ $t('qc_fail') }}
                </v-chip>
                <v-chip v-if="liveEval.warning_params_count > 0" size="x-small" color="warning" variant="tonal" class="font-weight-bold">
                  <v-icon start size="12">mdi-alert-circle</v-icon>
                  {{ liveEval.warning_params_count }} {{ $t('qc_conformity_warning') }}
                </v-chip>
              </div>
            </div>

            <!-- Empty Parameters Fallback -->
            <div v-if="applicableParameters.length === 0" class="qcd-empty-params mb-4">
              <v-icon size="42" color="#0E7490" class="mb-2">mdi-tune-variant</v-icon>
              <div class="text-subtitle-2 font-weight-bold mb-1">
                {{ $t('qc_no_parameters_configured') }}
              </div>
              <div class="text-caption text-medium-emphasis mb-3">
                {{ $t('qc_configure_in_parameters') }}
              </div>
              <v-btn
                v-if="auth.hasPermission('settings.quality')"
                size="small"
                variant="tonal"
                color="#0E7490"
                rounded="pill"
                prepend-icon="mdi-cog-outline"
                class="text-none font-weight-bold"
                @click="goToQualityParameters"
              >
                {{ $t('quality_management') }}
              </v-btn>
            </div>

            <!-- Collapsible Category Parameter Groups -->
            <div v-else class="d-flex flex-column ga-3 mb-4">
              <div
                v-for="group in groupedParameters"
                :key="group.key"
                class="qcd-cat-group"
              >
                <!-- Category Header -->
                <button
                  type="button"
                  class="qcd-cat-header"
                  @click="toggleCategory(group.key)"
                >
                  <div class="d-flex align-center ga-2">
                    <div class="qcd-cat-icon" :style="{ background: group.color + '1A', color: group.color }">
                      <v-icon size="17">{{ group.icon }}</v-icon>
                    </div>
                    <span class="font-weight-bold text-body-2">{{ group.label }}</span>
                    <v-chip size="x-small" variant="tonal" :color="group.color" class="font-weight-bold">
                      {{ group.params.length }}
                    </v-chip>
                  </div>

                  <div class="d-flex align-center ga-2">
                    <v-chip v-if="group.stats.pass > 0" size="x-small" color="success" variant="tonal" class="font-weight-bold">
                      {{ group.stats.pass }} {{ $t('qc_pass') }}
                    </v-chip>
                    <v-chip v-if="group.stats.warning > 0" size="x-small" color="warning" variant="tonal" class="font-weight-bold">
                      {{ group.stats.warning }}
                    </v-chip>
                    <v-chip v-if="group.stats.fail > 0" size="x-small" color="error" variant="flat" class="font-weight-bold text-white">
                      {{ group.stats.fail }} {{ $t('qc_fail') }}
                    </v-chip>
                    <v-icon size="18" class="text-medium-emphasis">
                      {{ collapsedCategories[group.key] ? 'mdi-chevron-down' : 'mdi-chevron-up' }}
                    </v-icon>
                  </div>
                </button>

                <!-- Category Parameters List -->
                <v-expand-transition>
                  <div v-show="!collapsedCategories[group.key]" class="qcd-cat-body pa-3 d-flex flex-column ga-3">
                    <div
                      v-for="param in group.params"
                      :key="param.id"
                      class="qcd-param-card"
                      :class="'qcd-param-card--' + getParamEval(param).status"
                    >
                      <!-- Parameter Header Line -->
                      <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-2">
                        <div class="d-flex align-center flex-wrap ga-2" style="min-width: 0;">
                          <v-icon size="18" :color="paramStatusColor(getParamEval(param).status)">
                            {{ param.icon || group.icon }}
                          </v-icon>
                          <span class="font-weight-bold text-body-2">
                            {{ getLocalized(param, 'name') }}
                            <span v-if="param.is_required" class="text-error font-weight-bold ml-1">*</span>
                          </span>
                          <v-tooltip v-if="param.is_critical" :text="$t('qc_critical_ccp_hint')" location="top">
                            <template #activator="{ props: ccpProps }">
                              <v-chip
                                v-bind="ccpProps"
                                size="x-small"
                                color="error"
                                variant="tonal"
                                prepend-icon="mdi-shield-alert-outline"
                                class="font-weight-bold"
                              >
                                {{ $t('qc_critical_ccp') }}
                              </v-chip>
                            </template>
                          </v-tooltip>
                        </div>

                        <div class="d-flex align-center ga-1 flex-shrink-0">
                          <v-chip
                            v-if="getParamEval(param).status !== 'n_a'"
                            size="x-small"
                            :color="paramStatusColor(getParamEval(param).status)"
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            <v-icon start size="12">{{ paramStatusIcon(getParamEval(param).status) }}</v-icon>
                            {{ paramStatusLabel(param, getParamEval(param).status) }}
                          </v-chip>

                          <v-tooltip
                            v-if="param.input_type === 'eu_grade'"
                            :text="$t('qc_observation_guide')"
                            location="top"
                          >
                            <template #activator="{ props: guideProps }">
                              <v-btn
                                v-bind="guideProps"
                                icon
                                size="24"
                                variant="text"
                                :color="guideOpen[param.id] ? '#0E7490' : 'grey'"
                                @click="toggleGuide(param.id)"
                              >
                                <v-icon size="16">mdi-book-open-variant-outline</v-icon>
                              </v-btn>
                            </template>
                          </v-tooltip>

                          <v-tooltip v-if="canModifyForm" :text="$t('qc_notes')" location="top">
                            <template #activator="{ props: noteProps }">
                              <v-btn
                                v-bind="noteProps"
                                icon
                                size="24"
                                variant="text"
                                :color="(paramInputs[param.id]?.notes || noteOpen[param.id]) ? '#0E7490' : 'grey'"
                                @click="toggleNote(param.id)"
                              >
                                <v-icon size="15">
                                  {{ paramInputs[param.id]?.notes ? 'mdi-note-text' : 'mdi-note-plus-outline' }}
                                </v-icon>
                              </v-btn>
                            </template>
                          </v-tooltip>
                        </div>
                      </div>

                      <div
                        v-if="getLocalized(param, 'description')"
                        class="text-caption text-medium-emphasis mb-2"
                      >
                        {{ getLocalized(param, 'description') }}
                      </div>

                      <!-- 1. NUMERIC RANGE CONTROL + VISUAL TARGET BAR -->
                      <div v-if="param.input_type === 'numeric_range'">
                        <v-row dense align="center">
                          <v-col cols="12" sm="5">
                            <v-text-field
                              :model-value="paramInputs[param.id]?.value"
                              type="number"
                              step="any"
                              :suffix="param.unit || ''"
                              :placeholder="numericPlaceholder(param)"
                              variant="outlined"
                              density="compact"
                              rounded="lg"
                              color="#0E7490"
                              hide-details
                              :readonly="!canModifyForm"
                              @update:model-value="setParamValue(param, $event)"
                            />
                          </v-col>
                          <v-col cols="12" sm="7">
                            <div class="qcd-range-viz">
                              <div class="qcd-range-track">
                                <div
                                  class="qcd-range-warn"
                                  :style="numericRangeMetrics(param).warnStyle"
                                ></div>
                                <div
                                  class="qcd-range-safe"
                                  :style="numericRangeMetrics(param).safeStyle"
                                ></div>
                                <div
                                  v-if="numericRangeMetrics(param).targetPct !== null"
                                  class="qcd-range-target"
                                  :style="{ left: numericRangeMetrics(param).targetPct + '%' }"
                                ></div>
                                <div
                                  v-if="numericRangeMetrics(param).dotPct !== null"
                                  class="qcd-range-dot"
                                  :class="'qcd-range-dot--' + getParamEval(param).status"
                                  :style="{ left: numericRangeMetrics(param).dotPct + '%' }"
                                ></div>
                              </div>
                              <div class="d-flex align-center justify-space-between qcd-range-labels">
                                <span>
                                  {{ param.min_value != null ? (param.min_value + (param.unit ? ' ' + param.unit : '')) : '—' }}
                                </span>
                                <span v-if="param.target_value != null" class="font-weight-bold" style="color: #0E7490;">
                                  ◎ {{ param.target_value }}{{ param.unit ? ' ' + param.unit : '' }}
                                </span>
                                <span>
                                  {{ param.max_value != null ? (param.max_value + (param.unit ? ' ' + param.unit : '')) : '—' }}
                                </span>
                              </div>
                            </div>
                          </v-col>
                        </v-row>
                      </div>

                      <!-- 2. EU 103/76 GRADE CONTROL (4 Tactile Buttons + Observation Guide) -->
                      <div v-else-if="param.input_type === 'eu_grade'">
                        <v-row dense>
                          <v-col v-for="g in euGrades" :key="g" cols="6" sm="3">
                            <v-tooltip
                              :text="getEuGradeDescription(param, g)"
                              location="top"
                              max-width="260"
                              :disabled="!getEuGradeDescription(param, g)"
                            >
                              <template #activator="{ props: euTipProps }">
                                <button
                                  v-bind="euTipProps"
                                  type="button"
                                  class="qcd-eu-btn"
                                  :class="{ 'qcd-eu-btn--active': paramInputs[param.id]?.value === g }"
                                  :style="paramInputs[param.id]?.value === g ? euGradeActiveStyle(g) : undefined"
                                  :disabled="!canModifyForm"
                                  @click="toggleSelectableValue(param, g)"
                                >
                                  <v-icon
                                    size="16"
                                    :color="paramInputs[param.id]?.value === g ? gradeColor(g) : 'grey'"
                                  >
                                    {{ gradeIcon(g) }}
                                  </v-icon>
                                  <span class="qcd-eu-label">{{ $t('qc_grade_' + g) }}</span>
                                </button>
                              </template>
                            </v-tooltip>
                          </v-col>
                        </v-row>

                        <!-- Selected grade brief hint or expandable full observation guide -->
                        <div
                          v-if="paramInputs[param.id]?.value && !guideOpen[param.id] && getEuGradeDescription(param, paramInputs[param.id].value)"
                          class="qcd-eu-selected-hint mt-2"
                        >
                          <v-icon size="14" :color="gradeColor(paramInputs[param.id].value)" class="mr-1">
                            mdi-eye-check-outline
                          </v-icon>
                          <span>{{ getEuGradeDescription(param, paramInputs[param.id].value) }}</span>
                        </div>

                        <v-expand-transition>
                          <div v-show="guideOpen[param.id]" class="qcd-eu-guide mt-2">
                            <div
                              v-for="g in euGrades"
                              :key="'guide-' + g"
                              class="qcd-eu-guide-row"
                              :class="{ 'qcd-eu-guide-row--active': paramInputs[param.id]?.value === g }"
                              @click="canModifyForm && setParamValue(param, g)"
                            >
                              <v-chip size="x-small" :color="gradeColor(g)" variant="flat" class="font-weight-bold text-white flex-shrink-0">
                                {{ $t('qc_grade_' + g) }}
                              </v-chip>
                              <span class="text-caption">{{ getEuGradeDescription(param, g) || '—' }}</span>
                            </div>
                          </div>
                        </v-expand-transition>
                      </div>

                      <!-- 3. BOOLEAN 3-STATE TOGGLE (Pass / Fail / N/A) + Auto Remark on Fail -->
                      <div v-else-if="param.input_type === 'boolean'">
                        <div class="qcd-bool-group">
                          <button
                            type="button"
                            class="qcd-bool-btn"
                            :class="{ 'qcd-bool-btn--pass': paramInputs[param.id]?.value === true }"
                            :disabled="!canModifyForm"
                            @click="setParamValue(param, true)"
                          >
                            <v-icon size="16">mdi-check-circle-outline</v-icon>
                            <span>{{ $t('qc_pass') }}</span>
                          </button>
                          <button
                            type="button"
                            class="qcd-bool-btn"
                            :class="{ 'qcd-bool-btn--fail': paramInputs[param.id]?.value === false }"
                            :disabled="!canModifyForm"
                            @click="setParamValue(param, false)"
                          >
                            <v-icon size="16">mdi-close-circle-outline</v-icon>
                            <span>{{ $t('qc_fail') }}</span>
                          </button>
                          <button
                            type="button"
                            class="qcd-bool-btn"
                            :class="{ 'qcd-bool-btn--na': paramInputs[param.id]?.value === null || paramInputs[param.id]?.value === undefined }"
                            :disabled="!canModifyForm"
                            @click="setParamValue(param, null)"
                          >
                            <v-icon size="16">mdi-minus-circle-outline</v-icon>
                            <span>{{ $t('qc_n_a') }}</span>
                          </button>
                        </div>

                        <v-expand-transition>
                          <div v-if="getParamEval(param).status === 'fail'" class="mt-2">
                            <v-text-field
                              :model-value="paramInputs[param.id]?.notes"
                              :label="$t('qc_remark_if_failed')"
                              variant="outlined"
                              density="compact"
                              rounded="lg"
                              color="error"
                              prepend-inner-icon="mdi-comment-alert-outline"
                              hide-details
                              :readonly="!canModifyForm"
                              @update:model-value="setParamNotes(param.id, $event)"
                            />
                          </div>
                        </v-expand-transition>
                      </div>

                      <!-- 4. SCORE SCALE (Clickable Numeric Pill Scale) -->
                      <div v-else-if="param.input_type === 'score_scale'">
                        <div class="d-flex align-center flex-wrap ga-2">
                          <button
                            v-for="scoreVal in getScaleRange(param)"
                            :key="scoreVal"
                            type="button"
                            class="qcd-scale-btn"
                            :class="{ 'qcd-scale-btn--active': Number(paramInputs[param.id]?.value) === scoreVal }"
                            :style="Number(paramInputs[param.id]?.value) === scoreVal ? scaleActiveStyle(param, scoreVal) : undefined"
                            :disabled="!canModifyForm"
                            @click="toggleSelectableValue(param, scoreVal)"
                          >
                            {{ scoreVal }}
                          </button>
                          <span class="text-caption text-medium-emphasis ml-1">
                            / {{ param.scale_max ?? 5 }}
                          </span>
                        </div>
                      </div>

                      <!-- 5. SELECT (Option Pills when <= 4 else Outlined Select) -->
                      <div v-else-if="param.input_type === 'select'">
                        <div v-if="getSelectOptions(param).length <= 4" class="d-flex flex-wrap ga-2">
                          <button
                            v-for="opt in getSelectOptions(param)"
                            :key="opt.value"
                            type="button"
                            class="qcd-option-btn"
                            :class="{ 'qcd-option-btn--active': paramInputs[param.id]?.value === opt.value }"
                            :style="paramInputs[param.id]?.value === opt.value ? optionActiveStyle(opt) : undefined"
                            :disabled="!canModifyForm"
                            @click="toggleSelectableValue(param, opt.value)"
                          >
                            <span
                              class="qcd-option-dot"
                              :style="{ background: optionColor(opt) }"
                            ></span>
                            <span>{{ opt.label }}</span>
                          </button>
                        </div>
                        <v-select
                          v-else
                          :model-value="paramInputs[param.id]?.value"
                          :items="getSelectOptions(param)"
                          item-title="label"
                          item-value="value"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details
                          clearable
                          :disabled="!canModifyForm"
                          @update:model-value="setParamValue(param, $event)"
                        />
                      </div>

                      <!-- 6. TEXT INPUT -->
                      <div v-else>
                        <v-text-field
                          :model-value="paramInputs[param.id]?.value"
                          :placeholder="$t('qc_value')"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details
                          :readonly="!canModifyForm"
                          @update:model-value="setParamValue(param, $event)"
                        />
                      </div>

                      <!-- Optional Per-Parameter Note (for non-failed-boolean controls) -->
                      <v-expand-transition>
                        <div
                          v-if="(noteOpen[param.id] || paramInputs[param.id]?.notes) && !(param.input_type === 'boolean' && getParamEval(param).status === 'fail')"
                          class="mt-2"
                        >
                          <v-text-field
                            :model-value="paramInputs[param.id]?.notes"
                            :label="$t('qc_notes')"
                            variant="outlined"
                            density="compact"
                            rounded="lg"
                            color="#0E7490"
                            prepend-inner-icon="mdi-note-text-outline"
                            hide-details
                            :readonly="!canModifyForm"
                            @update:model-value="setParamNotes(param.id, $event)"
                          />
                        </div>
                      </v-expand-transition>
                    </div>
                  </div>
                </v-expand-transition>
              </div>
            </div>

            <!-- Conclusion, Corrective Action & Supervisor Approval Card -->
            <div class="qcd-conclusion-card pa-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="qcd-section-title">
                  <v-icon size="18" color="#0E7490">mdi-seal-variant</v-icon>
                  <span>{{ $t('qc_result') }}</span>
                </div>

                <v-switch
                  v-model="form.reinspection_required"
                  :label="$t('qc_reinspection_required')"
                  color="#0E7490"
                  density="compact"
                  hide-details
                  inset
                  :disabled="!canModifyForm"
                />
              </div>

              <!-- Critical CCP Alert Banner -->
              <v-alert
                v-if="liveEval.critical_failed"
                type="error"
                variant="tonal"
                density="compact"
                rounded="lg"
                icon="mdi-shield-alert"
                class="mb-3 text-caption font-weight-bold"
              >
                {{ $t('qc_critical_breach_alert') }}
              </v-alert>

              <v-row dense class="mb-3">
                <v-col cols="6" sm="4">
                  <div class="qcd-verdict-tile">
                    <div class="text-caption text-medium-emphasis font-weight-medium">
                      {{ $t('qc_overall_grade') }}
                    </div>
                    <v-chip
                      v-if="liveEval.overall_grade"
                      size="small"
                      :color="gradeColor(liveEval.overall_grade)"
                      variant="flat"
                      class="mt-1 font-weight-bold text-white"
                    >
                      <v-icon start size="14">{{ gradeIcon(liveEval.overall_grade) }}</v-icon>
                      {{ $t('qc_grade_' + liveEval.overall_grade) }}
                    </v-chip>
                    <div v-else class="text-subtitle-2 text-medium-emphasis mt-1">—</div>
                  </div>
                </v-col>

                <v-col cols="6" sm="4">
                  <div class="qcd-verdict-tile">
                    <div class="text-caption text-medium-emphasis font-weight-medium">
                      {{ $t('qc_conformity_score') }}
                    </div>
                    <div
                      class="text-h6 font-weight-bold mt-1"
                      :style="{ color: conformityColorHex(liveEval.conformity_status) }"
                    >
                      {{ liveEval.conformity_score !== null && liveEval.conformity_score !== undefined ? Math.round(liveEval.conformity_score) + '%' : '—' }}
                    </div>
                  </div>
                </v-col>

                <v-col cols="12" sm="4">
                  <div class="qcd-verdict-tile">
                    <div class="d-flex align-center justify-center ga-1 text-caption text-medium-emphasis font-weight-medium mb-1">
                      <span>{{ $t('qc_decision') }}</span>
                      <v-btn
                        v-if="manualDecisionOverride && canOverrideDecision"
                        size="x-small"
                        variant="text"
                        color="#0E7490"
                        density="compact"
                        class="pa-0 text-caption"
                        @click="manualDecisionOverride = null"
                      >
                        ({{ $t('reset') }})
                      </v-btn>
                    </div>
                    <v-select
                      v-if="canOverrideDecision && canModifyForm"
                      :model-value="effectiveDecision"
                      :items="decisionOptions"
                      item-title="title"
                      item-value="value"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details
                      @update:model-value="onManualDecisionChange"
                    />
                    <v-chip
                      v-else-if="effectiveDecision"
                      size="small"
                      :color="decisionColor(effectiveDecision)"
                      variant="flat"
                      class="font-weight-bold text-white"
                    >
                      {{ $t('qc_decision_' + effectiveDecision) }}
                    </v-chip>
                    <div v-else class="text-subtitle-2 text-medium-emphasis">—</div>
                  </div>
                </v-col>
              </v-row>

              <v-row dense>
                <v-col cols="12" sm="6">
                  <v-textarea
                    v-model="form.notes"
                    :label="$t('qc_notes')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    prepend-inner-icon="mdi-note-text-outline"
                    rows="2"
                    auto-grow
                    hide-details="auto"
                    :readonly="!canModifyForm"
                  />
                </v-col>
                <v-col cols="12" sm="6">
                  <v-textarea
                    v-model="form.corrective_action"
                    :label="$t('qc_corrective_action') + (requiresCorrectiveAction ? ' *' : '')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    :color="requiresCorrectiveAction ? 'error' : '#0E7490'"
                    :base-color="requiresCorrectiveAction && !form.corrective_action ? 'error' : undefined"
                    prepend-inner-icon="mdi-wrench-clock"
                    rows="2"
                    auto-grow
                    hide-details="auto"
                    :readonly="!canModifyForm"
                  />
                </v-col>
              </v-row>

              <!-- Supervisor Approval Bar (when editing an existing inspection) -->
              <div v-if="isEditing" class="qcd-approval-bar mt-4 pt-3">
                <div class="d-flex align-center justify-space-between flex-wrap ga-3">
                  <div class="d-flex align-center flex-wrap ga-2">
                    <span class="text-caption font-weight-bold text-medium-emphasis">
                      {{ $t('qc_approval_status') }}:
                    </span>
                    <v-chip
                      size="small"
                      :color="approvalColor(form.approval_status)"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ $t('qc_approval_' + (form.approval_status || 'pending')) }}
                    </v-chip>
                    <span v-if="currentRecordApprover" class="text-caption text-medium-emphasis">
                      ({{ $t('qc_approved_by') }}: <strong>{{ currentRecordApprover }}</strong>)
                    </span>
                  </div>

                  <div v-if="canApprove" class="d-flex align-center flex-wrap ga-2">
                    <v-btn
                      v-if="form.approval_status !== 'approved'"
                      size="small"
                      variant="flat"
                      color="success"
                      rounded="pill"
                      prepend-icon="mdi-check-decagram"
                      class="text-none font-weight-bold text-white"
                      :loading="approvingStatus === 'approved'"
                      :disabled="Boolean(approvingStatus) || saving"
                      @click="submitApproval('approved')"
                    >
                      {{ $t('qc_approve') }}
                    </v-btn>
                    <v-btn
                      v-if="form.approval_status !== 'needs_reinspection'"
                      size="small"
                      variant="tonal"
                      color="warning"
                      rounded="pill"
                      prepend-icon="mdi-refresh"
                      class="text-none font-weight-bold"
                      :loading="approvingStatus === 'needs_reinspection'"
                      :disabled="Boolean(approvingStatus) || saving"
                      @click="submitApproval('needs_reinspection')"
                    >
                      {{ $t('qc_request_reinspection') }}
                    </v-btn>
                    <v-btn
                      v-if="form.approval_status !== 'rejected'"
                      size="small"
                      variant="tonal"
                      color="error"
                      rounded="pill"
                      prepend-icon="mdi-close-circle-outline"
                      class="text-none font-weight-bold"
                      :loading="approvingStatus === 'rejected'"
                      :disabled="Boolean(approvingStatus) || saving"
                      @click="submitApproval('rejected')"
                    >
                      {{ $t('qc_reject') }}
                    </v-btn>
                  </div>
                </div>
              </div>
            </div>
          </v-col>
        </v-row>
      </v-card-text>

      <!-- Dialog Footer Actions -->
      <v-card-actions class="qcd-footer px-5 py-3">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            v-if="isEditing && canDelete"
            color="error"
            variant="tonal"
            rounded="pill"
            size="small"
            prepend-icon="mdi-delete-outline"
            class="text-none font-weight-medium"
            :disabled="saving || deleting"
            @click="confirmDeleteDialog = true"
          >
            {{ $t('delete') }}
          </v-btn>
        </div>

        <v-spacer />

        <div v-if="canModifyForm && validationHint" class="text-caption text-warning font-weight-medium mr-3 d-none d-sm-flex align-center ga-1">
          <v-icon size="15" color="warning">mdi-alert-outline</v-icon>
          <span>{{ validationHint }}</span>
        </div>

        <v-btn
          variant="text"
          color="red-lighten-1"
          rounded="pill"
          class="text-none font-weight-medium"
          @click="close"
        >
          {{ $t('cancel') }}
        </v-btn>

        <v-btn
          v-if="canModifyForm"
          color="#0E7490"
          variant="flat"
          rounded="pill"
          class="text-none font-weight-bold text-white px-5"
          prepend-icon="mdi-content-save-check-outline"
          :loading="saving"
          :disabled="!canSave"
          @click="save"
        >
          {{ isEditing ? $t('update') : $t('save') }}
        </v-btn>
      </v-card-actions>
    </v-card>

    <!-- Confirm Delete Sub-Dialog -->
    <v-dialog v-model="confirmDeleteDialog" max-width="420">
      <v-card class="rounded-xl pa-2">
        <v-card-title class="d-flex align-center ga-2 text-error font-weight-bold">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          <span>{{ $t('confirm_delete') }}</span>
        </v-card-title>
        <v-card-text class="text-body-2">
          {{ $t('qc_confirm_delete_message') }}
        </v-card-text>
        <v-card-actions class="justify-end ga-2 px-4 pb-3">
          <v-btn variant="text" :disabled="deleting" @click="confirmDeleteDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn color="error" variant="flat" rounded="pill" :loading="deleting" @click="executeDelete">
            {{ $t('delete') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-dialog>

  <!-- Printable Certificate Helper -->
  <QcCertificatePrint
    ref="certPrint"
    :source-type="activeSourceType"
    :source-record="effectiveSourceRecord"
    :source-label="heroSourceLabel"
  />

  <!-- Summary Snackbar -->
  <v-snackbar
    v-model="summarySnackbar.show"
    :timeout="6000"
    location="top right"
    color="surface"
    rounded="lg"
    elevation="12"
    min-width="340"
    max-width="430"
    @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
  >
    <v-progress-linear
      :model-value="snackbarProgress"
      color="#0E7490"
      height="3"
      class="mb-2"
      rounded
    />
    <div class="d-flex align-center mb-1">
      <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
        {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
      </v-icon>
      <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
    </div>
    <v-divider v-if="summarySnackbar.details.length" class="my-2" />
    <div v-if="summarySnackbar.details.length" class="d-flex flex-column ga-1 text-caption">
      <div v-for="(line, idx) in summarySnackbar.details" :key="idx" class="d-flex align-center ga-1">
        <v-icon v-if="line.icon" size="14" :color="line.color || '#0E7490'">{{ line.icon }}</v-icon>
        <span class="text-medium-emphasis">{{ line.label }}:</span>
        <strong>{{ line.value }}</strong>
      </div>
    </div>
    <template #actions>
      <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
    </template>
  </v-snackbar>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useQualityControl } from '@/stores/QualityControl';
import QcCertificatePrint from '@/components/quality_control/QcCertificatePrint.vue';
import {
  QC_ACCENT,
  QC_CATEGORIES,
  EU_GRADES,
  GRADE_COLORS,
  GRADE_ICONS,
  DECISION_COLORS,
  APPROVAL_COLORS,
  CONFORMITY_COLORS,
  CONFORMITY_ICONS,
  getLocalizedParamField,
  filterParametersForContext,
  evaluateParameterItem,
  evaluateInspection,
  getOptimalValueForParameter,
} from '@/utils/qcEvaluation';

const CATEGORY_ORDER = [
  'thermal',
  'organoleptic',
  'physicochemical',
  'hygiene_packaging',
  'logistics_traceability',
  'custom',
];

const FALLBACK_CATEGORY_META = {
  organoleptic: { icon: 'mdi-fish', color: '#0E7490' },
  thermal: { icon: 'mdi-thermometer-lines', color: '#0284C7' },
  physicochemical: { icon: 'mdi-flask-outline', color: '#7C3AED' },
  hygiene_packaging: { icon: 'mdi-package-variant-closed-check', color: '#059669' },
  logistics_traceability: { icon: 'mdi-truck-check-outline', color: '#4643a0' },
  custom: { icon: 'mdi-tune-variant', color: '#546E7A' },
};

export default {
  name: 'QualityControlDialog',
  components: { QcCertificatePrint },
  props: {
    modelValue: { type: Boolean, default: false },
    sourceType: {
      type: String,
      default: 'production',
      validator: v => ['production', 'charge', 'shipping', 'standalone'].includes(v),
    },
    sourceRecord: { type: Object, default: null },
    initialQcId: { type: [Number, String], default: null },
    allowSourcePicker: { type: Boolean, default: false },
  },
  emits: ['update:modelValue', 'saved', 'deleted'],
  data() {
    return {
      loadingInit: false,
      saving: false,
      deleting: false,
      approvingStatus: null,
      confirmDeleteDialog: false,

      activeSourceType: this.sourceType || 'production',
      selectedSourceId: null,
      pickedSourceOption: null,
      sourceOptions: [],
      loadingSourceOptions: false,

      qcList: [],
      existingQcId: null,
      currentRecord: null,
      historicalInactiveParamIds: [],

      form: this.createEmptyForm(),
      paramInputs: {},
      manualDecisionOverride: null,

      collapsedCategories: {},
      guideOpen: {},
      noteOpen: {},

      catchDateMenu: false,
      inspDateMenu: false,
      catchDatePicker: null,
      inspDatePicker: null,

      snackbarTimer: null,
      snackbarProgress: 100,
      summarySnackbar: {
        show: false,
        isError: false,
        title: '',
        details: [],
      },
    };
  },
  computed: {
    main() {
      return useMain();
    },
    auth() {
      return useAuth();
    },
    qcStore() {
      return useQualityControl();
    },
    lang() {
      return this.main.lang?.code || 'fr';
    },
    dialogModel: {
      get() {
        return this.modelValue;
      },
      set(v) {
        this.$emit('update:modelValue', v);
      },
    },
    euGrades() {
      return EU_GRADES || ['extra', 'a', 'b', 'non_admis'];
    },
    effectiveSettings() {
      return this.qcStore.effectiveSettings || this.qcStore.settings || {};
    },
    canCreate() {
      return this.auth.hasPermission('quality_control.create');
    },
    canEdit() {
      return this.auth.hasPermission('quality_control.edit');
    },
    canDelete() {
      return this.auth.hasPermission('quality_control.delete');
    },
    canApprove() {
      return this.auth.hasPermission('quality_control.edit') || this.auth.hasPermission('quality_control.manage');
    },
    isEditing() {
      return Boolean(this.existingQcId);
    },
    canModifyForm() {
      return this.isEditing ? this.canEdit : this.canCreate;
    },
    canOverrideDecision() {
      return this.effectiveSettings.allow_manual_decision_override !== false;
    },
    maxPickerDate() {
      const d = new Date();
      return new Date(d.getFullYear(), d.getMonth(), d.getDate());
    },
    effectiveSourceRecord() {
      if (this.sourceRecord) return this.sourceRecord;
      if (this.pickedSourceOption) return this.pickedSourceOption;
      if (this.currentRecord) {
        return this.currentRecord.production || this.currentRecord.charge || this.currentRecord.shipping || null;
      }
      return null;
    },
    effectiveSourceId() {
      if (this.activeSourceType === 'standalone') return null;
      if (this.sourceRecord?.id) return Number(this.sourceRecord.id);
      if (this.selectedSourceId) return Number(this.selectedSourceId);
      if (this.currentRecord) {
        const id = this.currentRecord.production_id || this.currentRecord.charge_id || this.currentRecord.shipping_id;
        return id ? Number(id) : null;
      }
      return null;
    },
    heroSourceLabel() {
      const label = this.$t('qc_source_' + this.activeSourceType);
      return this.effectiveSourceId ? `${label} #${this.effectiveSourceId}` : label;
    },
    heroSubtitle() {
      const rec = this.effectiveSourceRecord;
      if (!rec) return '';
      const cat = rec.production_category || rec.charge_category || rec.shipping_category;
      const catName = cat
        ? (cat[`name_${this.lang}`] || cat.name_fr || cat.name_en || cat.name || '')
        : (rec.category_name || '');
      const dateStr = rec.date ? this.main.formateDate(rec.date) : '';
      return [catName, dateStr].filter(Boolean).join(' · ');
    },
    currentRecordApprover() {
      return this.currentRecord?.approver?.name || '';
    },
    sourceModuleOptions() {
      const s = this.effectiveSettings;
      const all = [
        { value: 'production', label: this.$t('qc_source_production'), icon: 'mdi-factory', color: '#00897B', bg: 'rgba(0, 137, 123, 0.12)', enabled: s.enable_qc_on_productions !== false },
        { value: 'charge', label: this.$t('qc_source_charge'), icon: 'mdi-receipt-text-outline', color: '#42A5F5', bg: 'rgba(66, 165, 245, 0.12)', enabled: s.enable_qc_on_charges !== false },
        { value: 'shipping', label: this.$t('qc_source_shipping'), icon: 'mdi-truck-fast-outline', color: '#4643a0', bg: 'rgba(70, 67, 160, 0.12)', enabled: s.enable_qc_on_shippings !== false },
        { value: 'standalone', label: this.$t('qc_source_standalone'), icon: 'mdi-clipboard-check-outline', color: QC_ACCENT, bg: 'rgba(14, 116, 144, 0.12)', enabled: true },
      ];
      return all.filter(o => o.enabled);
    },
    storageTypeOptions() {
      return [
        { value: 'fresh', label: this.$t('qc_fresh'), icon: 'mdi-water-outline' },
        { value: 'chilled', label: this.$t('qc_chilled'), icon: 'mdi-thermometer-low' },
        { value: 'frozen', label: this.$t('qc_frozen'), icon: 'mdi-snowflake' },
      ];
    },
    inspectionTypeOptions() {
      return [
        { title: this.$t('qc_reception'), value: 'reception' },
        { title: this.$t('qc_pre_freezing'), value: 'pre_freezing' },
        { title: this.$t('qc_post_freezing'), value: 'post_freezing' },
        { title: this.$t('qc_recheck'), value: 'recheck' },
        { title: this.$t('qc_export_release'), value: 'export_release' },
      ];
    },
    decisionOptions() {
      return [
        { title: this.$t('qc_decision_accepted_premium'), value: 'accepted_premium' },
        { title: this.$t('qc_decision_accepted'), value: 'accepted' },
        { title: this.$t('qc_decision_accepted_restricted'), value: 'accepted_restricted' },
        { title: this.$t('qc_decision_rejected'), value: 'rejected' },
      ];
    },
    availableTemplates() {
      const list = this.qcStore.activeTemplates || (this.qcStore.templates || []).filter(t => t.is_active !== false);
      const mod = this.activeSourceType;
      const st = this.form.storage_type;
      return list.filter(t => {
        const modOk = !t.source_module || t.source_module === 'all' || mod === 'standalone' || t.source_module === mod;
        const stOk = !t.storage_type || t.storage_type === 'all' || !st || t.storage_type === st;
        return modOk && stOk;
      });
    },
    templateOptions() {
      const opts = [
        { title: this.$t('qc_no_template_custom'), value: null },
      ];
      this.availableTemplates.forEach(t => {
        const count = Array.isArray(t.parameter_ids) ? t.parameter_ids.length : 0;
        const name = this.getLocalized(t, 'name') || t.code;
        opts.push({
          title: count > 0 ? `${name} (${count})` : name,
          value: t.id,
        });
      });
      return opts;
    },
    selectedTemplateObj() {
      if (!this.form.quality_template_id) return null;
      return (this.qcStore.templates || []).find(t => Number(t.id) === Number(this.form.quality_template_id)) || null;
    },
    applicableParameters() {
      const allParams = this.qcStore.parameters || [];
      return filterParametersForContext(allParams, {
        moduleType: this.activeSourceType,
        storageType: this.form.storage_type || 'fresh',
        template: this.selectedTemplateObj,
        includeInactiveIds: this.historicalInactiveParamIds,
      });
    },
    speciesSuggestions() {
      const set = new Set();
      const rec = this.effectiveSourceRecord;
      if (rec) {
        if (Array.isArray(rec.species_list)) {
          rec.species_list.forEach(s => { if (s) set.add(String(s)); });
        }
        const detailLists = [rec.detail_productions, rec.detail_charges, rec.detail_shippings];
        detailLists.forEach(list => {
          if (!Array.isArray(list)) return;
          list.forEach(d => {
            if (d?.stockable) {
              const name = d.stockable[`name_${this.lang}`] || d.stockable.name_fr || d.stockable.name_en || d.stockable.name;
              if (name) set.add(name);
            } else if (d?.stockable_id && d?.stockable_type === 'FishType') {
              const resolved = this.main.getStockableName(d.stockable_id, 'FishType');
              if (resolved && resolved !== 'N/A') set.add(resolved);
            }
          });
        });
      }
      (this.main.getFishTypes || []).forEach(ft => {
        const name = ft[`name_${this.lang}`] || ft.name_fr || ft.name_en || ft.name;
        if (name) set.add(name);
      });
      return Array.from(set);
    },
    evaluatedItemsMap() {
      const map = {};
      this.applicableParameters.forEach(param => {
        const raw = this.paramInputs[param.id]?.value;
        map[param.id] = evaluateParameterItem(param, raw, this.effectiveSettings);
      });
      return map;
    },
    liveEval() {
      const evalPayload = this.applicableParameters.map(param => {
        const entry = this.paramInputs[param.id] || {};
        return {
          quality_parameter_id: param.id,
          parameter_code: param.code,
          value: entry.value,
          numeric_value: param.input_type === 'numeric_range' || param.input_type === 'score_scale'
            ? (entry.value === '' || entry.value === null || entry.value === undefined ? null : Number(entry.value))
            : null,
          boolean_value: param.input_type === 'boolean' && typeof entry.value === 'boolean' ? entry.value : null,
          notes: entry.notes || '',
        };
      });
      return evaluateInspection(evalPayload, this.applicableParameters, this.effectiveSettings);
    },
    effectiveDecision() {
      if (this.canOverrideDecision && this.manualDecisionOverride) {
        return this.manualDecisionOverride;
      }
      return this.liveEval.decision || null;
    },
    requiredProgressPercent() {
      const total = Number(this.liveEval.required_total || 0);
      if (total <= 0) {
        return this.liveEval.evaluated_params_count > 0 ? 100 : 0;
      }
      return Math.min(100, Math.round((Number(this.liveEval.required_completed || 0) / total) * 100));
    },
    requiresCorrectiveAction() {
      if (!this.effectiveSettings.require_corrective_action_on_fail) return false;
      const st = this.liveEval.conformity_status;
      const dec = this.effectiveDecision;
      return st === 'fail' || dec === 'rejected' || dec === 'accepted_restricted';
    },
    groupedParameters() {
      const buckets = {};
      this.applicableParameters.forEach(p => {
        const key = p.category || 'custom';
        if (!buckets[key]) buckets[key] = [];
        buckets[key].push(p);
      });

      const keys = Object.keys(buckets).sort((a, b) => {
        const ia = CATEGORY_ORDER.indexOf(a);
        const ib = CATEGORY_ORDER.indexOf(b);
        return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
      });

      return keys.map(key => {
        const params = buckets[key];
        const meta = this.getCategoryMeta(key);
        const stats = { pass: 0, warning: 0, fail: 0 };
        params.forEach(p => {
          const st = this.evaluatedItemsMap[p.id]?.status;
          if (st === 'pass') stats.pass += 1;
          else if (st === 'warning') stats.warning += 1;
          else if (st === 'fail') stats.fail += 1;
        });
        const i18nKey = 'qc_cat_' + key;
        return {
          key,
          label: this.$te(i18nKey) ? this.$t(i18nKey) : key,
          icon: meta.icon,
          color: meta.color,
          params,
          stats,
        };
      });
    },
    validationHint() {
      if (this.allowSourcePicker && !this.isEditing && this.activeSourceType !== 'standalone' && !this.effectiveSourceId) {
        return this.$t('qc_select_source_record');
      }
      if (!this.form.inspection_date) {
        return this.$t('qc_inspection_date');
      }
      if (this.liveEval.required_total > 0 && this.liveEval.required_completed < this.liveEval.required_total) {
        return `${this.$t('qc_required_progress')}: ${this.liveEval.required_completed}/${this.liveEval.required_total}`;
      }
      if (this.requiresCorrectiveAction && !String(this.form.corrective_action || '').trim()) {
        return `${this.$t('qc_corrective_action')} (${this.$t('required')})`;
      }
      return '';
    },
    canSave() {
      if (!this.canModifyForm || this.saving) return false;
      if (this.validationHint) return false;
      return true;
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.initializeDialog();
      }
    },
    initialQcId(val) {
      if (this.modelValue && val && Number(val) !== Number(this.existingQcId)) {
        this.initializeDialog();
      }
    },
    sourceType(val) {
      if (!this.modelValue) {
        this.activeSourceType = val || 'production';
      }
    },
    'liveEval.reinspection_required'(shouldFlag) {
      if (shouldFlag && !this.isEditing) {
        this.form.reinspection_required = true;
      }
    },
  },
  beforeUnmount() {
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    createEmptyForm() {
      return {
        reference_code: '',
        quality_template_id: null,
        lot_id: '',
        species: '',
        quantity_kg: null,
        catch_date: '',
        storage_type: 'fresh',
        inspection_type: 'reception',
        inspector_name: '',
        inspection_date: this.todayYmd(),
        temperature: null,
        notes: '',
        corrective_action: '',
        reinspection_required: false,
        approval_status: 'pending',
      };
    },
    todayYmd() {
      const d = new Date();
      const y = d.getFullYear();
      const m = String(d.getMonth() + 1).padStart(2, '0');
      const day = String(d.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    formatDateYmd(val) {
      if (!val) return '';
      if (typeof val === 'string' && /^\d{4}-\d{2}-\d{2}/.test(val)) {
        return val.substring(0, 10);
      }
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return '';
      const y = d.getFullYear();
      const m = String(d.getMonth() + 1).padStart(2, '0');
      const day = String(d.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    getLocalized(obj, field) {
      if (!obj) return '';
      return getLocalizedParamField(obj, field, this.lang) || '';
    },
    getCategoryMeta(key) {
      if (Array.isArray(QC_CATEGORIES)) {
        const found = QC_CATEGORIES.find(c => c.key === key || c.value === key);
        if (found) return { icon: found.icon || 'mdi-tune-variant', color: found.color || QC_ACCENT };
      } else if (QC_CATEGORIES && typeof QC_CATEGORIES === 'object' && QC_CATEGORIES[key]) {
        return {
          icon: QC_CATEGORIES[key].icon || 'mdi-tune-variant',
          color: QC_CATEGORIES[key].color || QC_ACCENT,
        };
      }
      return FALLBACK_CATEGORY_META[key] || FALLBACK_CATEGORY_META.custom;
    },
    sourceTypeIcon(st) {
      const map = {
        production: 'mdi-factory',
        charge: 'mdi-receipt-text-outline',
        shipping: 'mdi-truck-fast-outline',
        standalone: 'mdi-clipboard-check-outline',
      };
      return map[st] || 'mdi-clipboard-check-outline';
    },
    gradeColor(g) {
      return (g && GRADE_COLORS[g]) || '#64748B';
    },
    gradeIcon(g) {
      return (g && GRADE_ICONS[g]) || 'mdi-check-circle-outline';
    },
    decisionColor(d) {
      return (d && DECISION_COLORS[d]) || '#64748B';
    },
    approvalColor(a) {
      return APPROVAL_COLORS[a || 'pending'] || '#D97706';
    },
    conformityColorHex(st) {
      return CONFORMITY_COLORS[st || 'pending'] || '#64748B';
    },
    conformityIcon(st) {
      return CONFORMITY_ICONS[st || 'pending'] || 'mdi-clock-outline';
    },
    getParamEval(param) {
      return this.evaluatedItemsMap[param.id] || { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    },
    paramStatusColor(st) {
      if (st === 'pass') return 'success';
      if (st === 'warning') return 'warning';
      if (st === 'fail') return 'error';
      return '#64748B';
    },
    paramStatusIcon(st) {
      if (st === 'pass') return 'mdi-check-circle';
      if (st === 'warning') return 'mdi-alert-circle';
      if (st === 'fail') return 'mdi-close-circle';
      return 'mdi-minus-circle-outline';
    },
    paramStatusLabel(param, st) {
      if (param.input_type === 'numeric_range') {
        if (st === 'pass') return this.$t('qc_in_range');
        if (st === 'warning') return this.$t('qc_warning_range');
        if (st === 'fail') return this.$t('qc_out_of_range');
      }
      if (st === 'pass') return this.$t('qc_pass');
      if (st === 'warning') return this.$t('qc_conformity_warning');
      if (st === 'fail') return this.$t('qc_fail');
      return this.$t('qc_n_a');
    },
    toggleCategory(key) {
      this.collapsedCategories[key] = !this.collapsedCategories[key];
    },
    toggleGuide(paramId) {
      this.guideOpen[paramId] = !this.guideOpen[paramId];
    },
    toggleNote(paramId) {
      this.noteOpen[paramId] = !this.noteOpen[paramId];
    },
    ensureParamEntry(paramId) {
      if (!this.paramInputs[paramId]) {
        this.paramInputs[paramId] = { value: null, notes: '' };
      }
      return this.paramInputs[paramId];
    },
    setParamValue(param, val) {
      const entry = this.ensureParamEntry(param.id);
      entry.value = val;
    },
    toggleSelectableValue(param, val) {
      const entry = this.ensureParamEntry(param.id);
      entry.value = entry.value === val ? null : val;
    },
    setParamNotes(paramId, notes) {
      const entry = this.ensureParamEntry(paramId);
      entry.notes = notes || '';
    },
    numericPlaceholder(param) {
      if (param.target_value != null) return String(param.target_value);
      if (param.min_value != null && param.max_value != null) {
        return `${param.min_value} .. ${param.max_value}`;
      }
      return '0.0';
    },
    numericRangeMetrics(param) {
      const toNum = v => (v !== null && v !== undefined && v !== '' && Number.isFinite(Number(v)) ? Number(v) : null);
      const minV = toNum(param.min_value);
      const maxV = toNum(param.max_value);
      const wMin = toNum(param.warning_min);
      const wMax = toNum(param.warning_max);
      const targetV = toNum(param.target_value);

      const hasOuterLower = wMin !== null && minV !== null && wMin < minV;
      const hasOuterUpper = wMax !== null && maxV !== null && wMax > maxV;

      let low = hasOuterLower ? wMin : (minV ?? wMin ?? 0);
      let high = hasOuterUpper ? wMax : (maxV ?? wMax ?? (low + 10));
      if (high <= low) high = low + 10;
      const span = high - low;
      const domainLow = low - span * 0.25;
      const domainHigh = high + span * 0.25;
      const domainSpan = Math.max(0.0001, domainHigh - domainLow);
      const pct = v => Math.max(0, Math.min(100, ((v - domainLow) / domainSpan) * 100));

      let safeLow = minV ?? low;
      let safeHigh = maxV ?? high;
      let warnLow = hasOuterLower ? wMin : safeLow;
      let warnHigh = hasOuterUpper ? wMax : safeHigh;

      // Mirror inner caution bands from qcEvaluation.js (e.g. Fresh 2.5..4°C or Histamine 50..100)
      if (!hasOuterLower && !hasOuterUpper && wMin !== null && wMax !== null) {
        if (maxV !== null && wMax === maxV && (minV === null || wMin > minV)) {
          safeHigh = wMin;
        } else if (minV !== null && wMin === minV && (maxV === null || wMax < maxV)) {
          safeLow = wMax;
        } else if (wMin >= safeLow && wMax <= safeHigh) {
          safeLow = wMin;
          safeHigh = wMax;
        }
      }

      const safeStart = pct(safeLow);
      const safeEnd = pct(safeHigh);
      const warnStart = pct(warnLow);
      const warnEnd = pct(warnHigh);

      const rawVal = this.paramInputs[param.id]?.value;
      const numVal = toNum(rawVal);
      const dotPct = numVal !== null ? Math.max(2, Math.min(98, pct(numVal))) : null;
      const targetPct = targetV !== null ? pct(targetV) : null;

      return {
        safeStyle: { left: `${safeStart}%`, width: `${Math.max(2, safeEnd - safeStart)}%` },
        warnStyle: { left: `${warnStart}%`, width: `${Math.max(2, warnEnd - warnStart)}%` },
        targetPct,
        dotPct,
      };
    },
    getEuGradeDescription(param, grade) {
      const opts = param?.options;
      if (!opts) return '';
      if (Array.isArray(opts)) {
        const found = opts.find(o => String(o.value).toLowerCase() === String(grade).toLowerCase());
        if (found) {
          return this.getLocalized(found, 'description') || this.getLocalized(found, 'label') || '';
        }
      } else if (typeof opts === 'object') {
        const entry = opts[grade];
        if (typeof entry === 'string') return entry;
        if (entry && typeof entry === 'object') {
          return this.getLocalized(entry, 'description') || entry[this.lang] || entry.fr || entry.en || entry.es || '';
        }
      }
      return '';
    },
    euGradeActiveStyle(grade) {
      const c = this.gradeColor(grade);
      return {
        borderColor: c,
        background: `${c}1A`,
        color: c,
      };
    },
    getScaleRange(param) {
      const min = Number(param.scale_min ?? 1);
      const max = Number(param.scale_max ?? 5);
      const arr = [];
      for (let i = min; i <= max && arr.length < 15; i += 1) {
        arr.push(i);
      }
      return arr;
    },
    scaleActiveStyle(param, val) {
      const min = Number(param.scale_min ?? 1);
      const max = Number(param.scale_max ?? 5);
      const ratio = max > min ? (val - min) / (max - min) : 1;
      const color = ratio >= 0.7 ? '#059669' : ratio >= 0.4 ? '#D97706' : '#DC2626';
      return {
        borderColor: color,
        background: color,
        color: '#ffffff',
      };
    },
    getSelectOptions(param) {
      const opts = Array.isArray(param?.options) ? param.options : [];
      return opts.map(o => {
        if (typeof o === 'string') {
          return { value: o, label: o, status: 'pass', color: QC_ACCENT };
        }
        return {
          value: o.value,
          label: this.getLocalized(o, 'label') || o.label || String(o.value),
          status: o.status || 'pass',
          color: o.color || null,
          score: o.score,
        };
      });
    },
    optionColor(opt) {
      if (opt.color) return opt.color;
      if (opt.status === 'fail') return '#DC2626';
      if (opt.status === 'warning') return '#D97706';
      if (opt.status === 'pass') return '#059669';
      return QC_ACCENT;
    },
    optionActiveStyle(opt) {
      const c = this.optionColor(opt);
      return {
        borderColor: c,
        background: `${c}1A`,
        color: c,
      };
    },
    onCatchDatePick(val) {
      this.form.catch_date = this.formatDateYmd(val);
      this.catchDateMenu = false;
    },
    onInspDatePick(val) {
      this.form.inspection_date = this.formatDateYmd(val);
      this.inspDateMenu = false;
    },
    onManualDecisionChange(val) {
      this.manualDecisionOverride = val === this.liveEval.decision ? null : val;
    },
    onStorageTypeChange(storageType) {
      if (!this.canModifyForm) return;
      this.form.storage_type = storageType;
      if (!this.isEditing) {
        this.applyDefaultTemplateForContext();
      }
    },
    onTemplateChanged(tplId) {
      if (!tplId || this.isEditing) return;
      const tpl = (this.qcStore.templates || []).find(t => Number(t.id) === Number(tplId));
      if (tpl?.default_inspection_type) {
        this.form.inspection_type = tpl.default_inspection_type;
      }
    },
    applyDefaultTemplateForContext() {
      const matching = this.availableTemplates;
      const def = matching.find(t => t.is_default) || null;
      this.form.quality_template_id = def ? def.id : null;
      if (def?.default_inspection_type) {
        this.form.inspection_type = def.default_inspection_type;
      }
    },
    async initializeDialog() {
      this.loadingInit = true;
      this.activeSourceType = this.sourceType || 'production';
      this.selectedSourceId = this.sourceRecord?.id ? Number(this.sourceRecord.id) : null;
      this.pickedSourceOption = null;
      this.qcList = [];
      this.existingQcId = null;
      this.currentRecord = null;
      this.historicalInactiveParamIds = [];
      this.manualDecisionOverride = null;
      this.collapsedCategories = {};
      this.guideOpen = {};
      this.noteOpen = {};

      try {
        await Promise.all([
          this.qcStore.fetchParameters(),
          this.qcStore.fetchTemplates(),
          this.qcStore.fetchSettings(),
        ]);

        // Load existing QCs when bound to a source record
        if (this.sourceRecord?.id && this.activeSourceType !== 'standalone') {
          await this.loadBySource(this.activeSourceType, this.sourceRecord.id);
        }

        // Open directly into edit mode when initialQcId is passed (fixes broken openEditQc flow!)
        if (this.initialQcId) {
          let target = this.qcList.find(q => Number(q.id) === Number(this.initialQcId));
          if (!target || !Array.isArray(target.items)) {
            try {
              const res = await axios.get(`/api/quality-controls/${this.initialQcId}`);
              target = res.data?.quality_control || res.data?.data || target;
            } catch (e) {
              console.error('[QualityControlDialog] Failed to fetch QC by ID:', e);
            }
          }
          if (target) {
            if (!this.sourceRecord) {
              this.activeSourceType = target.source_type
                || (target.production_id ? 'production' : target.charge_id ? 'charge' : target.shipping_id ? 'shipping' : 'standalone');
              const srcId = target.production_id || target.charge_id || target.shipping_id || null;
              this.selectedSourceId = srcId ? Number(srcId) : null;
              if (srcId && this.activeSourceType !== 'standalone' && this.qcList.length === 0) {
                await this.loadBySource(this.activeSourceType, srcId);
              }
            }
            this.populateFormFromQc(target);
          } else {
            this.startNewLotInspection();
          }
        } else if (!this.canCreate && this.qcList.length > 0) {
          this.populateFormFromQc(this.qcList[0]);
        } else {
          this.startNewLotInspection();
          if (this.allowSourcePicker && this.activeSourceType !== 'standalone' && !this.sourceRecord) {
            await this.loadSourceOptions(this.activeSourceType);
          }
        }
      } catch (e) {
        console.error('[QualityControlDialog] Initialization error:', e);
        this.startNewLotInspection();
      } finally {
        this.loadingInit = false;
      }
    },
    async loadBySource(sourceType, sourceId) {
      if (!sourceType || sourceType === 'standalone' || !sourceId) {
        this.qcList = [];
        return;
      }
      try {
        const res = await this.qcStore.fetchBySource(sourceType, sourceId);
        const list = Array.isArray(res) ? res : (res?.quality_controls || res?.data || []);
        this.qcList = list;
      } catch (e) {
        console.error('[QualityControlDialog] fetchBySource failed:', e);
        this.qcList = [];
      }
    },
    async loadSourceOptions(sourceType) {
      if (!sourceType || sourceType === 'standalone') {
        this.sourceOptions = [];
        return;
      }
      this.loadingSourceOptions = true;
      try {
        const res = await this.qcStore.fetchSourceOptions(sourceType);
        const raw = Array.isArray(res) ? res : (res?.options || res?.data || []);
        this.sourceOptions = raw.map(opt => ({
          ...opt,
          displayLabel: opt.label || `#${opt.id}${opt.category_name ? ' · ' + opt.category_name : ''}`,
          subtitle: [
            opt.date ? this.main.formateDate(opt.date) : '',
            opt.tracking ? `Lot: ${opt.tracking}` : '',
            opt.total_weight ? `${this.main.formatDisplayNumber(opt.total_weight)} Kg` : '',
          ].filter(Boolean).join(' · '),
        }));
      } catch (e) {
        console.error('[QualityControlDialog] fetchSourceOptions failed:', e);
        this.sourceOptions = [];
      } finally {
        this.loadingSourceOptions = false;
      }
    },
    async onSelectSourceType(srcType) {
      this.activeSourceType = srcType;
      this.selectedSourceId = null;
      this.pickedSourceOption = null;
      this.qcList = [];
      this.applyDefaultTemplateForContext();
      if (srcType !== 'standalone') {
        await this.loadSourceOptions(srcType);
      } else {
        this.sourceOptions = [];
      }
    },
    async onSourceRecordPicked(id) {
      this.selectedSourceId = id ? Number(id) : null;
      const opt = this.sourceOptions.find(o => Number(o.id) === Number(id)) || null;
      this.pickedSourceOption = opt;
      if (opt) {
        if (!this.form.lot_id && opt.tracking) {
          this.form.lot_id = Array.isArray(opt.tracking) ? opt.tracking.join(', ') : String(opt.tracking);
        }
        if (!this.form.species && Array.isArray(opt.species_list) && opt.species_list.length > 0) {
          this.form.species = opt.species_list[0];
        }
        if ((this.form.quantity_kg === null || this.form.quantity_kg === '') && opt.total_weight != null) {
          this.form.quantity_kg = opt.total_weight;
        }
        await this.loadBySource(this.activeSourceType, opt.id);
      } else {
        this.qcList = [];
      }
    },
    autoFillDefaultsFromSource() {
      const rec = this.effectiveSourceRecord;
      this.form.inspector_name = this.auth?.user?.name || '';
      if (!rec) return;

      const tracking = rec.reception_tracking_number || rec.tracking_number || rec.tracking || '';
      this.form.lot_id = Array.isArray(tracking) ? tracking.filter(Boolean).join(', ') : String(tracking || '');

      if (rec.total_weight != null && rec.total_weight !== '') {
        this.form.quantity_kg = rec.total_weight;
      }

      // Detect storage type from first fish detail if available
      const detailLists = [rec.detail_productions, rec.detail_charges, rec.detail_shippings];
      let detectedStorage = null;
      let firstSpecies = null;
      for (const list of detailLists) {
        if (!Array.isArray(list)) continue;
        for (const d of list) {
          if (!firstSpecies && d?.stockable) {
            firstSpecies = d.stockable[`name_${this.lang}`] || d.stockable.name_fr || d.stockable.name_en || d.stockable.name || null;
          }
          if (!detectedStorage && d?.stockable?.type && ['fresh', 'chilled', 'frozen'].includes(d.stockable.type)) {
            detectedStorage = d.stockable.type;
          }
        }
      }
      if (!firstSpecies && Array.isArray(rec.species_list) && rec.species_list.length > 0) {
        firstSpecies = rec.species_list[0];
      }
      if (firstSpecies) this.form.species = firstSpecies;
      if (detectedStorage) this.form.storage_type = detectedStorage;

      // Default inspection type by module
      if (this.activeSourceType === 'charge') {
        this.form.inspection_type = 'reception';
      } else if (this.activeSourceType === 'shipping') {
        this.form.inspection_type = 'export_release';
      } else if (detectedStorage === 'frozen') {
        this.form.inspection_type = 'post_freezing';
      } else {
        this.form.inspection_type = 'reception';
      }
    },
    startNewLotInspection() {
      this.existingQcId = null;
      this.currentRecord = null;
      this.historicalInactiveParamIds = [];
      this.manualDecisionOverride = null;
      this.form = this.createEmptyForm();
      this.paramInputs = {};
      this.noteOpen = {};
      this.guideOpen = {};
      this.autoFillDefaultsFromSource();
      this.applyDefaultTemplateForContext();
    },
    async selectExistingQc(qc) {
      let full = qc;
      if (!Array.isArray(qc.items)) {
        try {
          const res = await axios.get(`/api/quality-controls/${qc.id}`);
          full = res.data?.quality_control || res.data?.data || qc;
        } catch (_) {
          full = qc;
        }
      }
      this.populateFormFromQc(full);
    },
    populateFormFromQc(qc) {
      this.existingQcId = qc.id;
      this.currentRecord = qc;
      this.form = {
        reference_code: qc.reference_code || '',
        quality_template_id: qc.quality_template_id ? Number(qc.quality_template_id) : null,
        lot_id: qc.lot_id || '',
        species: qc.species || '',
        quantity_kg: qc.quantity_kg,
        catch_date: qc.catch_date ? this.formatDateYmd(qc.catch_date) : '',
        storage_type: qc.storage_type || 'fresh',
        inspection_type: qc.inspection_type || 'reception',
        inspector_name: qc.inspector_name || qc.creator?.name || '',
        inspection_date: qc.inspection_date ? this.formatDateYmd(qc.inspection_date) : this.todayYmd(),
        temperature: qc.temperature,
        notes: qc.notes || '',
        corrective_action: qc.corrective_action || '',
        reinspection_required: Boolean(qc.reinspection_required),
        approval_status: qc.approval_status || 'pending',
      };

      const inputs = {};
      const inactiveIds = [];
      const paramsById = this.qcStore.parametersById || {};
      const paramsByCode = {};
      const paramsByLegacy = {};
      (this.qcStore.parameters || []).forEach(p => {
        if (p.code) paramsByCode[p.code] = p;
        if (p.legacy_column) paramsByLegacy[p.legacy_column] = p;
      });

      const items = Array.isArray(qc.items) ? qc.items : [];
      items.forEach(it => {
        const param = (it.quality_parameter_id && paramsById[it.quality_parameter_id])
          || (it.parameter_code && paramsByCode[it.parameter_code])
          || it.parameter
          || null;
        if (!param) return;
        if (param.is_active === false) inactiveIds.push(param.id);

        let val = null;
        if (param.input_type === 'numeric_range' || param.input_type === 'score_scale') {
          val = it.numeric_value !== null && it.numeric_value !== undefined
            ? Number(it.numeric_value)
            : (it.value !== null && it.value !== undefined && it.value !== '' ? Number(it.value) : null);
        } else if (param.input_type === 'boolean') {
          if (typeof it.boolean_value === 'boolean') val = it.boolean_value;
          else if (it.value === 'true' || it.value === 'pass' || it.value === '1') val = true;
          else if (it.value === 'false' || it.value === 'fail' || it.value === '0') val = false;
          else val = null;
        } else {
          val = it.value ?? null;
        }
        inputs[param.id] = { value: val, notes: it.notes || '' };
      });

      // Backfill from legacy columns (skin_grade..odor_grade, temperature) if not present in items[]
      Object.keys(paramsByLegacy).forEach(legacyCol => {
        const p = paramsByLegacy[legacyCol];
        if (!inputs[p.id] && qc[legacyCol] !== null && qc[legacyCol] !== undefined && qc[legacyCol] !== '') {
          inputs[p.id] = {
            value: p.input_type === 'numeric_range' ? Number(qc[legacyCol]) : qc[legacyCol],
            notes: '',
          };
          if (p.is_active === false) inactiveIds.push(p.id);
        }
      });

      this.historicalInactiveParamIds = inactiveIds;
      this.paramInputs = inputs;
      this.noteOpen = {};
      this.guideOpen = {};

      // Preserve manual decision override if stored decision differs from auto-evaluated decision
      this.$nextTick(() => {
        if (qc.decision && this.liveEval.decision && qc.decision !== this.liveEval.decision) {
          this.manualDecisionOverride = qc.decision;
        } else {
          this.manualDecisionOverride = null;
        }
      });
    },
    fillAllOptimal() {
      this.applicableParameters.forEach(param => {
        if (param.input_type === 'text') return;
        const entry = this.ensureParamEntry(param.id);
        const optimal = getOptimalValueForParameter(param);
        if (optimal !== null && optimal !== undefined && optimal !== '') {
          entry.value = optimal;
        }
      });

      this.showSummarySnackbar({
        title: this.$t('qc_set_all_optimal'),
        details: [
          { icon: 'mdi-check-all', color: 'success', label: this.$t('qc_evaluated_criteria'), value: `${this.applicableParameters.length}` },
        ],
      });
    },
    buildSavePayload() {
      const items = [];
      const legacyUpdates = {};
      let detectedTemp = this.form.temperature;

      this.applicableParameters.forEach((param, idx) => {
        const entry = this.paramInputs[param.id] || { value: null, notes: '' };
        const ev = this.getParamEval(param);
        const raw = entry.value;

        let numericValue = null;
        let booleanValue = null;
        let strValue = null;

        if (param.input_type === 'numeric_range' || param.input_type === 'score_scale') {
          if (raw !== null && raw !== undefined && raw !== '' && Number.isFinite(Number(raw))) {
            numericValue = Number(raw);
            strValue = String(numericValue);
          }
        } else if (param.input_type === 'boolean') {
          if (typeof raw === 'boolean') {
            booleanValue = raw;
            strValue = raw ? 'true' : 'false';
          }
        } else if (raw !== null && raw !== undefined && raw !== '') {
          strValue = String(raw);
        }

        if (param.legacy_column && strValue !== null) {
          legacyUpdates[param.legacy_column] = param.legacy_column === 'temperature' ? numericValue : strValue;
        }
        if (param.category === 'thermal' && numericValue !== null && (param.legacy_column === 'temperature' || param.code?.includes('core_temp') || detectedTemp === null || detectedTemp === '')) {
          detectedTemp = numericValue;
        }

        const legacyResult = ev.status === 'pass' ? 'pass' : ev.status === 'fail' ? 'fail' : 'n_a';

        items.push({
          quality_parameter_id: param.id,
          parameter_code: param.code,
          parameter_type: param.input_type,
          check_name: this.getLocalized(param, 'name') || param.code,
          value: strValue,
          numeric_value: numericValue,
          boolean_value: booleanValue,
          unit: param.unit || null,
          result: legacyResult,
          status: ev.status,
          is_critical_breach: Boolean(ev.is_critical_breach),
          notes: entry.notes || null,
          display_order: param.display_order ?? idx,
        });
      });

      const payload = {
        source_type: this.activeSourceType,
        production_id: this.activeSourceType === 'production' ? this.effectiveSourceId : null,
        charge_id: this.activeSourceType === 'charge' ? this.effectiveSourceId : null,
        shipping_id: this.activeSourceType === 'shipping' ? this.effectiveSourceId : null,
        quality_template_id: this.form.quality_template_id || null,
        lot_id: this.form.lot_id || null,
        species: this.form.species || null,
        quantity_kg: this.form.quantity_kg !== '' && this.form.quantity_kg !== null ? Number(this.form.quantity_kg) : null,
        catch_date: this.form.catch_date || null,
        storage_type: this.form.storage_type || 'fresh',
        inspection_type: this.form.inspection_type || 'reception',
        inspector_name: this.form.inspector_name || this.auth?.user?.name || '',
        inspection_date: this.form.inspection_date,
        temperature: detectedTemp !== null && detectedTemp !== '' ? Number(detectedTemp) : null,
        overall_grade: this.liveEval.overall_grade || null,
        decision: this.effectiveDecision || null,
        manual_decision_override: Boolean(this.canOverrideDecision && this.manualDecisionOverride),
        conformity_status: this.liveEval.conformity_status || 'pending',
        conformity_score: this.liveEval.conformity_score,
        reinspection_required: Boolean(this.form.reinspection_required),
        notes: this.form.notes || null,
        corrective_action: this.form.corrective_action || null,
        ...legacyUpdates,
        items,
      };

      return payload;
    },
    async save() {
      if (!this.canSave) return;
      this.saving = true;
      try {
        const payload = this.buildSavePayload();
        let res;
        const wasEditing = this.isEditing;
        if (wasEditing) {
          res = await this.qcStore.updateInspection(this.existingQcId, payload);
        } else {
          res = await this.qcStore.createInspection(payload);
        }

        const savedQc = res?.quality_control || res?.data || res;
        const savedId = Number(savedQc?.id || this.existingQcId || 0);

        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: wasEditing ? 'updated' : 'created',
          record_id: savedId,
          record_data: savedQc || { ...payload, id: savedId },
          _local: true,
        });

        this.showSummarySnackbar({
          title: wasEditing ? this.$t('qc_updated') : this.$t('qc_created'),
          details: [
            { icon: 'mdi-identifier', label: this.$t('qc_reference_code'), value: savedQc?.reference_code || `#${savedId}` },
            ...(savedQc?.species ? [{ icon: 'mdi-fish', label: this.$t('qc_species'), value: savedQc.species }] : []),
            ...(savedQc?.conformity_score != null ? [{ icon: 'mdi-gauge', color: this.conformityColorHex(savedQc.conformity_status), label: this.$t('qc_conformity_score'), value: `${Math.round(Number(savedQc.conformity_score))}%` }] : []),
            ...(savedQc?.decision ? [{ icon: 'mdi-seal-variant', color: this.decisionColor(savedQc.decision), label: this.$t('qc_decision'), value: this.$t('qc_decision_' + savedQc.decision) }] : []),
          ],
        });

        if (this.effectiveSourceId && this.activeSourceType !== 'standalone') {
          await this.loadBySource(this.activeSourceType, this.effectiveSourceId);
        }
        if (savedQc?.id) {
          this.populateFormFromQc(savedQc);
        }
        this.$emit('saved', savedQc);
      } catch (e) {
        console.error('[QualityControlDialog] Save error:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_save_error'),
        });
      } finally {
        this.saving = false;
      }
    },
    async submitApproval(status) {
      if (!this.existingQcId || !this.canApprove) return;
      this.approvingStatus = status;
      try {
        const res = await this.qcStore.approveInspection(this.existingQcId, {
          approval_status: status,
          corrective_action: this.form.corrective_action || undefined,
          notes: this.form.notes || undefined,
        });
        const updatedQc = res?.quality_control || res?.data || res;
        this.form.approval_status = updatedQc?.approval_status || status;
        if (updatedQc) {
          this.currentRecord = updatedQc;
        }

        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'updated',
          record_id: Number(this.existingQcId),
          record_data: updatedQc || { id: this.existingQcId, approval_status: status },
          _local: true,
        });

        this.showSummarySnackbar({
          title: this.$t('qc_approval_updated'),
          details: [
            { icon: 'mdi-identifier', label: this.$t('qc_reference_code'), value: this.form.reference_code || `#${this.existingQcId}` },
            { icon: 'mdi-shield-check', color: this.approvalColor(status), label: this.$t('qc_approval_status'), value: this.$t('qc_approval_' + status) },
          ],
        });

        if (this.effectiveSourceId && this.activeSourceType !== 'standalone') {
          await this.loadBySource(this.activeSourceType, this.effectiveSourceId);
        }
        this.$emit('saved', updatedQc);
      } catch (e) {
        console.error('[QualityControlDialog] Approval error:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_approval_error'),
        });
      } finally {
        this.approvingStatus = null;
      }
    },
    async executeDelete() {
      if (!this.existingQcId || !this.canDelete) return;
      this.deleting = true;
      const deletedId = Number(this.existingQcId);
      const deletedRef = this.form.reference_code || `#${deletedId}`;
      try {
        await this.qcStore.deleteInspection(deletedId);
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'deleted',
          record_id: deletedId,
          record_data: {
            id: deletedId,
            source_type: this.activeSourceType,
            production_id: this.activeSourceType === 'production' ? this.effectiveSourceId : null,
            charge_id: this.activeSourceType === 'charge' ? this.effectiveSourceId : null,
            shipping_id: this.activeSourceType === 'shipping' ? this.effectiveSourceId : null,
          },
          _local: true,
        });

        this.confirmDeleteDialog = false;
        this.showSummarySnackbar({
          title: this.$t('qc_deleted'),
          details: [{ icon: 'mdi-delete-outline', color: 'error', label: this.$t('qc_reference_code'), value: deletedRef }],
        });

        this.$emit('deleted', deletedId);
        if (this.effectiveSourceId && this.activeSourceType !== 'standalone') {
          await this.loadBySource(this.activeSourceType, this.effectiveSourceId);
        }
        if (this.qcList.length > 0) {
          this.populateFormFromQc(this.qcList[0]);
        } else if (this.canCreate) {
          this.startNewLotInspection();
        } else {
          this.close();
        }
      } catch (e) {
        console.error('[QualityControlDialog] Delete error:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_delete_error'),
        });
      } finally {
        this.deleting = false;
      }
    },
    printCurrent() {
      if (!this.currentRecord) return;
      this.$refs.certPrint?.print(this.currentRecord);
    },
    printAllLots() {
      if (!this.qcList.length) return;
      this.$refs.certPrint?.print(this.qcList);
    },
    goToQualityParameters() {
      this.close();
      this.$router.push({ name: 'quality_management' });
    },
    showSummarySnackbar({ isError = false, title = '', details = [] }) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, details };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.67);
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
        }
      }, 100);
    },
    close() {
      this.dialogModel = false;
    },
  },
};
</script>

<style scoped>
.qcd-card {
  font-family: 'Inter', sans-serif;
  background: rgb(var(--v-theme-surface));
  overflow: hidden;
  max-height: 92vh;
}
.qcd-hero {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, #164E63 0%, #0E7490 45%, #06B6D4 100%);
  color: #ffffff;
  flex-shrink: 0;
}
.qcd-hero-glow {
  position: absolute;
  top: -70px;
  right: -30px;
  width: 240px;
  height: 240px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.2) 0%, rgba(255, 255, 255, 0) 70%);
  pointer-events: none;
}
.qcd-hero-top {
  position: relative;
  z-index: 1;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 22px 14px;
}
.qcd-hero-icon {
  width: 46px;
  height: 46px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.2);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.qcd-hero-title {
  font-size: 18px;
  font-weight: 800;
  letter-spacing: -0.2px;
}
.qcd-mono {
  font-family: 'Consolas', 'Courier New', monospace;
}
.qcd-lot-strip {
  position: relative;
  z-index: 1;
  padding: 0 22px 12px;
}
.qcd-lot-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 12px;
  border-radius: 999px;
  border: 1px solid rgba(255, 255, 255, 0.28);
  background: rgba(255, 255, 255, 0.12);
  color: #ffffff;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition: background 0.16s ease, color 0.16s ease, transform 0.14s ease;
}
.qcd-lot-pill:hover {
  background: rgba(255, 255, 255, 0.24);
}
.qcd-lot-pill--active {
  background: #ffffff !important;
  color: #164E63 !important;
  border-color: #ffffff !important;
  font-weight: 700;
}
.qcd-lot-pill--add {
  border-style: dashed;
}
.qcd-lot-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}
.qcd-lot-pill-score {
  font-size: 11px;
  opacity: 0.82;
}
.qcd-sticky-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 10px 22px;
  background: rgb(var(--v-theme-surface));
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  flex-shrink: 0;
}
.qcd-conformity-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  border-radius: 999px;
  font-size: 13px;
  border: 1px solid rgba(var(--v-border-color), 0.16);
  background: rgba(var(--v-theme-on-surface), 0.04);
  transition: background 0.2s ease, border-color 0.2s ease;
}
.qcd-conformity-pill--pass {
  background: rgba(5, 150, 105, 0.12);
  border-color: rgba(5, 150, 105, 0.35);
}
.qcd-conformity-pill--warning {
  background: rgba(217, 119, 6, 0.12);
  border-color: rgba(217, 119, 6, 0.35);
}
.qcd-conformity-pill--fail {
  background: rgba(220, 38, 38, 0.12);
  border-color: rgba(220, 38, 38, 0.38);
}
.qcd-progress-wrap {
  min-width: 150px;
  max-width: 220px;
  flex: 1 1 150px;
}
.qcd-body {
  overflow-y: auto;
  flex: 1 1 auto;
  background: rgba(var(--v-theme-background), 0.55);
}
.qcd-rail-card {
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.12);
}
.qcd-section-title {
  display: flex;
  align-items: center;
  gap: 7px;
  font-size: 13px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.4px;
}
.qcd-source-grid {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 6px;
}
.qcd-source-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 7px 8px;
  border-radius: 10px;
  border: 1px solid rgba(var(--v-border-color), 0.16);
  background: rgba(var(--v-theme-on-surface), 0.025);
  color: rgba(var(--v-theme-on-surface), 0.78);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s ease;
}
.qcd-source-btn:hover {
  border-color: rgba(14, 116, 144, 0.45);
}
.qcd-source-btn--active {
  font-weight: 700;
}
.qcd-storage-pills {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 6px;
}
.qcd-storage-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  padding: 7px 6px;
  border-radius: 10px;
  border: 1px solid rgba(var(--v-border-color), 0.16);
  background: rgba(var(--v-theme-on-surface), 0.025);
  color: rgba(var(--v-theme-on-surface), 0.75);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s ease;
}
.qcd-storage-btn--active {
  border-color: #0E7490;
  background: rgba(14, 116, 144, 0.14);
  color: #0E7490;
  font-weight: 700;
}
.qcd-empty-params {
  text-align: center;
  padding: 36px 20px;
  border-radius: 16px;
  border: 1.5px dashed rgba(14, 116, 144, 0.35);
  background: rgb(var(--v-theme-surface));
}
.qcd-cat-group {
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.12);
  overflow: hidden;
}
.qcd-cat-header {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 11px 14px;
  background: rgba(var(--v-theme-on-surface), 0.025);
  border: none;
  color: inherit;
  cursor: pointer;
  transition: background 0.15s ease;
}
.qcd-cat-header:hover {
  background: rgba(14, 116, 144, 0.07);
}
.qcd-cat-icon {
  width: 30px;
  height: 30px;
  border-radius: 9px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.qcd-cat-body {
  border-top: 1px solid rgba(var(--v-border-color), 0.09);
}
.qcd-param-card {
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.14);
  border-left: 3px solid rgba(var(--v-border-color), 0.25);
  background: rgba(var(--v-theme-on-surface), 0.018);
  transition: border-color 0.18s ease, background 0.18s ease;
}
.qcd-param-card--pass {
  border-left-color: #059669;
  background: rgba(5, 150, 105, 0.05);
}
.qcd-param-card--warning {
  border-left-color: #D97706;
  background: rgba(217, 119, 6, 0.06);
}
.qcd-param-card--fail {
  border-left-color: #DC2626;
  background: rgba(220, 38, 38, 0.07);
}
/* Visual Target Range Bar */
.qcd-range-viz {
  padding: 4px 4px 0;
}
.qcd-range-track {
  position: relative;
  height: 8px;
  border-radius: 999px;
  background: rgba(220, 38, 38, 0.22);
  overflow: visible;
}
.qcd-range-warn {
  position: absolute;
  top: 0;
  bottom: 0;
  border-radius: 999px;
  background: rgba(217, 119, 6, 0.36);
}
.qcd-range-safe {
  position: absolute;
  top: 0;
  bottom: 0;
  border-radius: 999px;
  background: rgba(5, 150, 105, 0.62);
}
.qcd-range-target {
  position: absolute;
  top: -2px;
  bottom: -2px;
  width: 2px;
  background: #0E7490;
  transform: translateX(-50%);
}
.qcd-range-dot {
  position: absolute;
  top: 50%;
  width: 14px;
  height: 14px;
  border-radius: 50%;
  transform: translate(-50%, -50%);
  border: 2px solid rgb(var(--v-theme-surface));
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.28);
  transition: left 0.22s ease, background 0.22s ease;
}
.qcd-range-dot--pass { background: #059669; }
.qcd-range-dot--warning { background: #D97706; }
.qcd-range-dot--fail { background: #DC2626; }
.qcd-range-dot--n_a { background: #0E7490; }
.qcd-range-labels {
  margin-top: 5px;
  font-size: 11px;
  color: rgba(var(--v-theme-on-surface), 0.65);
}
/* EU Grade Buttons */
.qcd-eu-btn {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 8px 8px;
  border-radius: 10px;
  border: 1.5px solid rgba(var(--v-border-color), 0.16);
  background: rgb(var(--v-theme-surface));
  color: inherit;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}
.qcd-eu-btn:hover:not(:disabled) {
  border-color: rgba(14, 116, 144, 0.45);
}
.qcd-eu-btn--active {
  font-weight: 700;
}
.qcd-eu-label {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.qcd-eu-selected-hint {
  display: flex;
  align-items: center;
  font-size: 12px;
  color: rgba(var(--v-theme-on-surface), 0.72);
  padding: 4px 8px;
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), 0.03);
}
.qcd-eu-guide {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px;
  border-radius: 10px;
  background: rgba(var(--v-theme-on-surface), 0.03);
  border: 1px solid rgba(var(--v-border-color), 0.1);
}
.qcd-eu-guide-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 5px 8px;
  border-radius: 8px;
  cursor: pointer;
  transition: background 0.15s ease;
}
.qcd-eu-guide-row:hover {
  background: rgba(14, 116, 144, 0.08);
}
.qcd-eu-guide-row--active {
  background: rgba(14, 116, 144, 0.12);
}
/* Boolean 3-State Toggle */
.qcd-bool-group {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
}
.qcd-bool-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 8px 10px;
  border-radius: 10px;
  border: 1.5px solid rgba(var(--v-border-color), 0.16);
  background: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), 0.78);
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}
.qcd-bool-btn--pass {
  border-color: #059669;
  background: rgba(5, 150, 105, 0.14);
  color: #059669;
  font-weight: 700;
}
.qcd-bool-btn--fail {
  border-color: #DC2626;
  background: rgba(220, 38, 38, 0.14);
  color: #DC2626;
  font-weight: 700;
}
.qcd-bool-btn--na {
  border-color: #64748B;
  background: rgba(100, 116, 139, 0.14);
  font-weight: 700;
}
/* Score Scale */
.qcd-scale-btn {
  min-width: 38px;
  height: 36px;
  padding: 0 10px;
  border-radius: 10px;
  border: 1.5px solid rgba(var(--v-border-color), 0.18);
  background: rgb(var(--v-theme-surface));
  color: inherit;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}
.qcd-scale-btn:hover:not(:disabled) {
  border-color: #0E7490;
}
/* Select Option Pills */
.qcd-option-btn {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 7px 14px;
  border-radius: 999px;
  border: 1.5px solid rgba(var(--v-border-color), 0.18);
  background: rgb(var(--v-theme-surface));
  color: inherit;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}
.qcd-option-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
}
/* Conclusion Card */
.qcd-conclusion-card {
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(14, 116, 144, 0.24);
}
.qcd-verdict-tile {
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.12);
  background: rgba(var(--v-theme-on-surface), 0.025);
  text-align: center;
  height: 100%;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
}
.qcd-approval-bar {
  border-top: 1px solid rgba(var(--v-border-color), 0.12);
}
.qcd-footer {
  border-top: 1px solid rgba(var(--v-border-color), 0.12);
  background: rgb(var(--v-theme-surface));
  flex-shrink: 0;
}
</style>
