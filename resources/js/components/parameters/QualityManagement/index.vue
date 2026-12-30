<template>
  <v-card class="qm-card" elevation="0">
    <!-- Hero Header (Official QC Lab Petrol-Cyan Gradient) -->
    <div class="qm-hero" :style="{ background: heroGradient }">
      <div class="qm-hero-inner d-flex flex-wrap align-center justify-space-between ga-4">
        <div class="d-flex align-center ga-4">
          <div class="qm-hero-icon">
            <v-icon size="28" color="white">mdi-clipboard-check-multiple-outline</v-icon>
          </div>
          <div>
            <div class="qm-hero-title">{{ $t('quality_management') }}</div>
            <div class="text-white text-caption" style="opacity: 0.78;">
              {{ $t('quality_management_desc') }}
            </div>
          </div>
        </div>

        <!-- Hero Executive Summary Chips -->
        <div class="d-flex flex-wrap align-center ga-2">
          <div class="qm-hero-pill">
            <v-icon size="15" color="white" class="mr-1">mdi-check-decagram-outline</v-icon>
            <span class="fnm-currency-num font-weight-bold">{{ activeParametersCount }}/{{ parameters.length }}</span>
            <span class="ml-1" style="opacity: 0.85;">{{ $t('qm_tab_parameters') }}</span>
          </div>
          <div class="qm-hero-pill">
            <v-icon size="15" color="white" class="mr-1">mdi-clipboard-list-outline</v-icon>
            <span class="fnm-currency-num font-weight-bold">{{ activeTemplatesCount }}/{{ templates.length }}</span>
            <span class="ml-1" style="opacity: 0.85;">{{ $t('qm_tab_templates') }}</span>
          </div>
          <div class="qm-hero-pill d-none d-sm-inline-flex">
            <v-icon size="15" color="white" class="mr-1">mdi-scale-balance</v-icon>
            <span>
              {{ policyForm.evaluation_mode === 'weighted_score' ? $t('qc_eval_weighted_score') : $t('qc_eval_strict_worst') }}
            </span>
          </div>
        </div>
      </div>
    </div>

    <!-- Segmented Pill Tabs Bar -->
    <div class="qm-toolbar-card mx-4 mt-3 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
      <div class="d-flex flex-wrap align-center ga-3">
        <SegmentedPillToggle
          v-model="activeTab"
          :items="tabItems"
          color="#0E7490"
        />
      </div>

      <div class="d-flex align-center ga-2 flex-wrap">
        <div class="d-none d-md-flex align-center ga-1 text-caption text-medium-emphasis px-2">
          <v-icon size="10" color="success">mdi-circle</v-icon>
          <span>{{ $t('realtime_sync_active') }}</span>
        </div>
        <v-btn
          v-if="canViewQcHub"
          variant="tonal"
          color="#0E7490"
          rounded="pill"
          size="small"
          prepend-icon="mdi-clipboard-check-outline"
          class="text-capitalize font-weight-semibold"
          @click="$router.push({ name: 'quality_control' })"
        >
          {{ $t('quality_control_hub') }}
        </v-btn>
      </div>
    </div>

    <v-card-text class="pa-4 pt-2">
      <v-window v-model="activeTab">
        <!-- =================================================================== -->
        <!-- TAB 1: INSPECTION PARAMETERS CATALOG                                -->
        <!-- =================================================================== -->
        <v-window-item value="parameters">
          <ErpDataTable
            table-key="param_quality_parameters"
            :headers="parameterHeaders"
            :items="filteredParameters"
            :loading="qcStore.loadingParameters"
            color="#0E7490"
            :title="$t('qm_tab_parameters')"
            :subtitle="$t('quality_management_desc')"
            icon="mdi-tune-variant"
            export-filename="quality_parameters"
            :actions-width="148"
            :total-records-count="parameters.length"
            :external-filter-count="paramExternalFilterCount"
            :max-height="'calc(100vh - 335px)'"
            :get-column-value="getParamColumnValue"
            :get-sort-value="getParamSortValue"
            :can-create="true"
            :create-label="$t('qc_add_parameter')"
            empty-icon="mdi-clipboard-check-multiple-outline"
            :empty-title="$t('qc_no_parameters_configured')"
            @clear-filters="clearParamFilters"
            @create="openParamDialog(null)"
          >
            <!-- Left Extra Filters: Category & Module -->
            <template #toolbar-left-extra>
              <div class="d-flex flex-wrap align-center ga-2">
                <v-select
                  v-model="selectedCategoryFilter"
                  :items="categoryFilterItems"
                  item-title="title"
                  item-value="value"
                  :placeholder="$t('qc_parameter_category')"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#0E7490"
                  clearable
                  hide-details
                  prepend-inner-icon="mdi-shape-outline"
                  class="qm-toolbar-select"
                  style="min-width: 185px; max-width: 220px;"
                >
                  <template #item="{ item, props: itemProps }">
                    <v-list-item v-bind="itemProps">
                      <template #prepend>
                        <v-icon size="16" :color="item.raw.color">{{ item.raw.icon }}</v-icon>
                      </template>
                    </v-list-item>
                  </template>
                </v-select>

                <v-select
                  v-model="selectedModuleFilter"
                  :items="moduleFilterItems"
                  item-title="title"
                  item-value="value"
                  :placeholder="$t('qc_applicable_modules')"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#0E7490"
                  clearable
                  hide-details
                  prepend-inner-icon="mdi-layers-outline"
                  class="qm-toolbar-select"
                  style="min-width: 165px; max-width: 195px;"
                >
                  <template #item="{ item, props: itemProps }">
                    <v-list-item v-bind="itemProps">
                      <template #prepend>
                        <v-icon size="16" :color="item.raw.color">{{ item.raw.icon }}</v-icon>
                      </template>
                    </v-list-item>
                  </template>
                </v-select>
              </div>
            </template>

            <!-- Right Extra CTA -->
            <template #toolbar-right-extra>
              <v-btn
                color="#0E7490"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="param-add-btn text-white text-capitalize font-weight-bold px-4"
                @click="openParamDialog(null)"
              >
                {{ $t('qc_add_parameter') }}
              </v-btn>
            </template>

            <!-- Display Order Column -->
            <template #[`item.display_order`]="{ item, index }">
              <div class="d-flex align-center justify-center ga-1 qm-order-cell">
                <v-btn
                  v-if="canInlineReorder"
                  icon
                  variant="text"
                  size="18"
                  color="#0E7490"
                  class="qm-reorder-btn"
                  :disabled="index === 0 || reordering"
                  @click.stop="moveParameterOrder(item, -1)"
                >
                  <v-icon size="13">mdi-chevron-up</v-icon>
                </v-btn>
                <span class="qm-order-badge fnm-currency-num">{{ item.display_order ?? index + 1 }}</span>
                <v-btn
                  v-if="canInlineReorder"
                  icon
                  variant="text"
                  size="18"
                  color="#0E7490"
                  class="qm-reorder-btn"
                  :disabled="index === filteredParameters.length - 1 || reordering"
                  @click.stop="moveParameterOrder(item, 1)"
                >
                  <v-icon size="13">mdi-chevron-down</v-icon>
                </v-btn>
              </div>
            </template>

            <!-- Name + Code + System Shield Column -->
            <template #[`item.name`]="{ item }">
              <div class="d-flex align-center ga-2 py-1">
                <div
                  class="qm-param-icon-box flex-shrink-0"
                  :style="{
                    background: getCategoryMeta(item.category).color + '1A',
                    color: getCategoryMeta(item.category).color,
                  }"
                >
                  <v-icon size="16">{{ item.icon || getCategoryMeta(item.category).icon }}</v-icon>
                </div>
                <div class="min-w-0">
                  <div class="d-flex align-center ga-1 flex-wrap">
                    <span class="text-body-2 font-weight-semibold text-truncate" style="max-width: 175px;">
                      {{ getLocalizedName(item) }}
                    </span>
                    <v-tooltip v-if="item.is_system" :text="$t('qc_system_parameter')" location="top">
                      <template #activator="{ props: tipProps }">
                        <v-icon v-bind="tipProps" size="14" color="#0E7490">mdi-shield-check</v-icon>
                      </template>
                    </v-tooltip>
                  </div>
                  <div class="d-flex align-center ga-1 mt-0.5">
                    <span class="qm-code-chip fnm-currency-num">{{ item.code }}</span>
                  </div>
                </div>
              </div>
            </template>

            <!-- Category Chip -->
            <template #[`item.category`]="{ item }">
              <v-chip
                size="small"
                variant="tonal"
                :color="getCategoryMeta(item.category).color"
                class="font-weight-medium"
              >
                <v-icon start size="14">{{ getCategoryMeta(item.category).icon }}</v-icon>
                {{ $t(getCategoryMeta(item.category).labelKey) }}
              </v-chip>
            </template>

            <!-- Input Type Chip -->
            <template #[`item.input_type`]="{ item }">
              <v-chip
                size="small"
                variant="outlined"
                color="#0E7490"
                class="font-weight-medium"
              >
                <v-icon start size="14">{{ getInputTypeMeta(item.input_type).icon }}</v-icon>
                {{ $t(getInputTypeMeta(item.input_type).labelKey) }}
              </v-chip>
            </template>

            <!-- Thresholds Human-Readable Display -->
            <template #[`item.thresholds`]="{ item }">
              <div class="qm-threshold-cell">
                <div class="text-caption font-weight-semibold fnm-currency-num">
                  {{ formatParameterThresholds(item) }}
                </div>
                <div
                  v-if="item.input_type === 'numeric_range' && (item.warning_min != null || item.warning_max != null)"
                  class="text-caption text-medium-emphasis fnm-currency-num"
                  style="font-size: 11px !important;"
                >
                  {{ $t('warning') }}: {{ formatWarningRange(item) }}
                </div>
              </div>
            </template>

            <!-- Applies To Modules Multi-Tag Chips -->
            <template #[`item.applies_to_modules`]="{ item }">
              <div class="d-flex flex-wrap ga-1">
                <v-chip
                  v-for="mod in normalizeStringArray(item.applies_to_modules)"
                  :key="mod"
                  size="x-small"
                  variant="tonal"
                  :color="getModuleMeta(mod).color"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">{{ getModuleMeta(mod).icon }}</v-icon>
                  {{ $t(getModuleMeta(mod).labelKey) }}
                </v-chip>
                <span v-if="!normalizeStringArray(item.applies_to_modules).length" class="text-caption text-medium-emphasis">—</span>
              </div>
            </template>

            <!-- Applies To Storage States Multi-Tag Chips -->
            <template #[`item.applies_to_states`]="{ item }">
              <div class="d-flex flex-wrap ga-1">
                <v-chip
                  v-for="st in normalizeStringArray(item.applies_to_states)"
                  :key="st"
                  size="x-small"
                  variant="tonal"
                  :color="getStateMeta(st).color"
                  class="font-weight-medium"
                >
                  <v-icon start size="11">{{ getStateMeta(st).icon }}</v-icon>
                  {{ $t(getStateMeta(st).labelKey) }}
                </v-chip>
                <span v-if="!normalizeStringArray(item.applies_to_states).length" class="text-caption text-medium-emphasis">—</span>
              </div>
            </template>

            <!-- Flags Column (Required / Critical CCP / Certificate) -->
            <template #[`item.flags`]="{ item }">
              <div class="d-flex flex-wrap align-center justify-center ga-1">
                <v-chip
                  v-if="item.is_critical"
                  size="x-small"
                  color="error"
                  variant="flat"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">mdi-shield-alert-outline</v-icon>
                  {{ $t('qc_critical_ccp') }}
                </v-chip>
                <v-chip
                  v-if="item.is_required"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('qc_is_required') }}
                </v-chip>
                <v-tooltip v-if="item.show_on_certificate" :text="$t('qc_show_on_certificate')" location="top">
                  <template #activator="{ props: certProps }">
                    <v-icon v-bind="certProps" size="15" color="#0E7490">mdi-certificate-outline</v-icon>
                  </template>
                </v-tooltip>
                <span
                  v-if="!item.is_critical && !item.is_required && !item.show_on_certificate"
                  class="text-caption text-medium-emphasis"
                >—</span>
              </div>
            </template>

            <!-- Inline 1-Click Active Switch -->
            <template #[`item.is_active`]="{ item }">
              <div class="d-flex align-center justify-center" @click.stop>
                <v-tooltip :text="$t('qc_toggle_active_hint')" location="top">
                  <template #activator="{ props: swProps }">
                    <div v-bind="swProps">
                      <v-switch
                        :model-value="Boolean(item.is_active)"
                        color="#0E7490"
                        inset
                        density="compact"
                        hide-details
                        :loading="togglingParamId === item.id"
                        :disabled="togglingParamId === item.id"
                        @update:model-value="onToggleActive(item)"
                        @click.stop
                      ></v-switch>
                    </div>
                  </template>
                </v-tooltip>
              </div>
            </template>

            <!-- Actions Column (Edit, Duplicate, Delete — protect is_system delete) -->
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell d-flex align-center justify-center ga-1">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props: editProps }">
                    <v-btn
                      v-bind="editProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="openParamDialog(item)"
                    >
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('qc_duplicate_parameter')" location="top">
                  <template #activator="{ props: dupProps }">
                    <v-btn
                      v-bind="dupProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="duplicateParameter(item)"
                    >
                      <v-icon size="15">mdi-content-copy</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="item.is_system ? $t('qc_system_parameter') : $t('delete')" location="top">
                  <template #activator="{ props: delProps }">
                    <span v-bind="delProps">
                      <v-btn
                        icon
                        size="28"
                        variant="tonal"
                        color="error"
                        class="param-action-btn param-action-delete"
                        :disabled="Boolean(item.is_system)"
                        @click="confirmDeleteParam(item)"
                      >
                        <v-icon size="15">mdi-delete-outline</v-icon>
                      </v-btn>
                    </span>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- =================================================================== -->
        <!-- TAB 2: INSPECTION CHECKLISTS / TEMPLATES                            -->
        <!-- =================================================================== -->
        <v-window-item value="templates">
          <ErpDataTable
            table-key="param_quality_templates"
            :headers="templateHeaders"
            :items="templates"
            :loading="qcStore.loadingTemplates"
            color="#0E7490"
            :title="$t('qm_tab_templates')"
            :subtitle="$t('quality_management_desc')"
            icon="mdi-clipboard-list-outline"
            export-filename="quality_templates"
            :actions-width="120"
            :max-height="'calc(100vh - 335px)'"
            :get-column-value="getTemplateColumnValue"
            :get-sort-value="getTemplateSortValue"
            :can-create="true"
            :create-label="$t('qc_add_template')"
            empty-icon="mdi-clipboard-list-outline"
            :empty-title="$t('no_data_available')"
            @create="openTemplateDialog(null)"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#0E7490"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="param-add-btn text-white text-capitalize font-weight-bold px-4"
                @click="openTemplateDialog(null)"
              >
                {{ $t('qc_add_template') }}
              </v-btn>
            </template>

            <template #[`item.display_order`]="{ item, index }">
              <span class="qm-order-badge fnm-currency-num">{{ item.display_order ?? index + 1 }}</span>
            </template>

            <template #[`item.name`]="{ item }">
              <div class="py-1">
                <div class="d-flex align-center ga-1 flex-wrap">
                  <span class="text-body-2 font-weight-semibold">{{ getLocalizedName(item) }}</span>
                  <v-tooltip v-if="item.is_system" :text="$t('qc_system_parameter')" location="top">
                    <template #activator="{ props: sysProps }">
                      <v-icon v-bind="sysProps" size="14" color="#0E7490">mdi-shield-check</v-icon>
                    </template>
                  </v-tooltip>
                </div>
                <span class="qm-code-chip fnm-currency-num">{{ item.code }}</span>
              </div>
            </template>

            <template #[`item.source_module`]="{ item }">
              <v-chip
                size="small"
                variant="tonal"
                :color="getModuleMeta(item.source_module || 'all').color"
                class="font-weight-semibold"
              >
                <v-icon start size="13">{{ getModuleMeta(item.source_module || 'all').icon }}</v-icon>
                {{ $t(getModuleMeta(item.source_module || 'all').labelKey) }}
              </v-chip>
            </template>

            <template #[`item.storage_type`]="{ item }">
              <v-chip
                size="small"
                variant="tonal"
                :color="getStateMeta(item.storage_type || 'all').color"
                class="font-weight-medium"
              >
                <v-icon start size="13">{{ getStateMeta(item.storage_type || 'all').icon }}</v-icon>
                {{ $t(getStateMeta(item.storage_type || 'all').labelKey) }}
              </v-chip>
            </template>

            <template #[`item.default_inspection_type`]="{ item }">
              <v-chip
                v-if="item.default_inspection_type"
                size="small"
                variant="outlined"
                color="#0E7490"
              >
                {{ getInspectionTypeLabel(item.default_inspection_type) }}
              </v-chip>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #[`item.parameters_count`]="{ item }">
              <v-chip
                size="small"
                variant="tonal"
                color="#0E7490"
                class="fnm-currency-num font-weight-bold"
              >
                <v-icon start size="13">mdi-tune-variant</v-icon>
                {{ getTemplateParamIds(item).length }} {{ $t('parameters') }}
              </v-chip>
            </template>

            <template #[`item.is_default`]="{ item }">
              <v-chip
                v-if="item.is_default"
                size="small"
                color="success"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="13">mdi-star</v-icon>
                {{ $t('qc_default_template') }}
              </v-chip>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #[`item.is_active`]="{ item }">
              <div class="d-flex align-center justify-center" @click.stop>
                <v-switch
                  :model-value="Boolean(item.is_active)"
                  color="#0E7490"
                  inset
                  density="compact"
                  hide-details
                  :loading="togglingTemplateId === item.id"
                  :disabled="togglingTemplateId === item.id"
                  @update:model-value="onToggleTemplateActive(item)"
                  @click.stop
                ></v-switch>
              </div>
            </template>

            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell d-flex align-center justify-center ga-1">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props: editProps }">
                    <v-btn
                      v-bind="editProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="openTemplateDialog(item)"
                    >
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="item.is_system ? $t('qc_system_parameter') : $t('delete')" location="top">
                  <template #activator="{ props: delProps }">
                    <span v-bind="delProps">
                      <v-btn
                        icon
                        size="28"
                        variant="tonal"
                        color="error"
                        class="param-action-btn param-action-delete"
                        :disabled="Boolean(item.is_system)"
                        @click="confirmDeleteTemplate(item)"
                      >
                        <v-icon size="15">mdi-delete-outline</v-icon>
                      </v-btn>
                    </span>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- =================================================================== -->
        <!-- TAB 3: GLOBAL QC POLICY & CERTIFICATE SETTINGS                      -->
        <!-- =================================================================== -->
        <v-window-item value="policy">
          <!-- Loading Skeleton (Mirrors 4 .qm-policy-card cards + footer bar, zero CLS) -->
          <div v-if="qcStore.loadingSettings && !policyHydrated" aria-busy="true" aria-live="polite">
            <v-row>
              <!-- Card 1 Skeleton: Module Enablement & Thermal Envelopes -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="skel-bone flex-shrink-0" style="width: 40px; height: 40px; border-radius: 12px;"></div>
                      <div class="flex-grow-1">
                        <div class="skel-bone d-block mb-2" style="width: 58%; height: 15px;"></div>
                        <div class="skel-bone d-block" style="width: 38%; height: 11px;"></div>
                      </div>
                    </div>
                  </div>
                  <v-card-text class="pa-5 flex-grow-1">
                    <div class="mb-4">
                      <div
                        v-for="t in 3"
                        :key="'qm-sk-c1-t-' + t"
                        class="qm-skel-toggle-row rounded-lg"
                        :class="{ 'mb-2': t < 3 }"
                      >
                        <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
                          <div class="skel-bone flex-shrink-0" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                          <div class="skel-bone" :style="{ width: (52 + t * 6) + '%', height: '13px' }"></div>
                        </div>
                        <div class="skel-bone skel-pill flex-shrink-0" style="width: 38px; height: 20px;"></div>
                      </div>
                    </div>
                    <v-divider class="my-4" color="#0E7490" opacity="0.2"></v-divider>
                    <div class="skel-bone d-block mb-2" style="width: 42%; height: 12px;"></div>
                    <v-row dense class="mb-3">
                      <v-col cols="6"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                      <v-col cols="6"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                    </v-row>
                    <div class="skel-bone d-block mb-2" style="width: 44%; height: 12px;"></div>
                    <v-row dense>
                      <v-col cols="6"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                      <v-col cols="6"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>

              <!-- Card 2 Skeleton: Evaluation & Conformity Rules -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="skel-bone flex-shrink-0" style="width: 40px; height: 40px; border-radius: 12px;"></div>
                      <div class="flex-grow-1">
                        <div class="skel-bone d-block mb-2" style="width: 54%; height: 15px;"></div>
                        <div class="skel-bone d-block" style="width: 34%; height: 11px;"></div>
                      </div>
                    </div>
                  </div>
                  <v-card-text class="pa-5 flex-grow-1">
                    <div class="qm-skel-toggle-row rounded-lg mb-3">
                      <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
                        <div class="skel-bone flex-shrink-0" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                        <div class="skel-bone" style="width: 56%; height: 13px;"></div>
                      </div>
                      <div class="skel-bone skel-pill flex-shrink-0" style="width: 38px; height: 20px;"></div>
                    </div>
                    <v-row dense class="mb-3">
                      <v-col cols="12"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                      <v-col cols="6"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                      <v-col cols="6"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                    </v-row>
                    <v-row dense>
                      <v-col v-for="r in 4" :key="'qm-sk-c2-t-' + r" cols="12" sm="6">
                        <div class="qm-skel-toggle-row rounded-lg h-100">
                          <div class="d-flex align-center ga-2 flex-grow-1 min-w-0">
                            <div class="skel-bone flex-shrink-0" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                            <div class="skel-bone" style="width: 64%; height: 12px;"></div>
                          </div>
                          <div class="skel-bone skel-pill flex-shrink-0" style="width: 38px; height: 20px;"></div>
                        </div>
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>

              <!-- Card 3 Skeleton: Approval & Governance -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="skel-bone flex-shrink-0" style="width: 40px; height: 40px; border-radius: 12px;"></div>
                      <div class="flex-grow-1">
                        <div class="skel-bone d-block mb-2" style="width: 50%; height: 15px;"></div>
                        <div class="skel-bone d-block" style="width: 32%; height: 11px;"></div>
                      </div>
                    </div>
                  </div>
                  <v-card-text class="pa-5 flex-grow-1">
                    <div
                      v-for="w in 4"
                      :key="'qm-sk-c3-t-' + w"
                      class="qm-skel-toggle-row rounded-lg"
                      :class="{ 'mb-2': w < 4 }"
                    >
                      <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
                        <div class="skel-bone flex-shrink-0" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                        <div class="skel-bone" :style="{ width: (50 + w * 5) + '%', height: '13px' }"></div>
                      </div>
                      <div class="skel-bone skel-pill flex-shrink-0" style="width: 38px; height: 20px;"></div>
                    </div>
                  </v-card-text>
                </v-card>
              </v-col>

              <!-- Card 4 Skeleton: Certificate & Compliance Header -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="skel-bone flex-shrink-0" style="width: 40px; height: 40px; border-radius: 12px;"></div>
                      <div class="flex-grow-1">
                        <div class="skel-bone d-block mb-2" style="width: 56%; height: 15px;"></div>
                        <div class="skel-bone d-block" style="width: 36%; height: 11px;"></div>
                      </div>
                    </div>
                  </div>
                  <v-card-text class="pa-5 flex-grow-1">
                    <v-row dense class="mb-3">
                      <v-col cols="12" sm="4"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                      <v-col cols="12" sm="8"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                      <v-col cols="12"><div class="skel-bone rounded-lg d-block w-100" style="height: 40px;"></div></v-col>
                    </v-row>
                    <div class="qm-skel-toggle-row rounded-lg mb-4">
                      <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
                        <div class="skel-bone flex-shrink-0" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                        <div class="skel-bone" style="width: 52%; height: 13px;"></div>
                      </div>
                      <div class="skel-bone skel-pill flex-shrink-0" style="width: 38px; height: 20px;"></div>
                    </div>
                    <div class="d-flex align-center justify-space-between ga-2 mb-2">
                      <div class="skel-bone" style="width: 46%; height: 12px;"></div>
                      <div class="d-flex align-center ga-1">
                        <div v-for="l in 3" :key="'qm-sk-lang-' + l" class="skel-bone skel-pill" style="width: 30px; height: 18px;"></div>
                      </div>
                    </div>
                    <v-row dense>
                      <v-col cols="12"><div class="skel-bone rounded-lg d-block w-100" style="height: 62px;"></div></v-col>
                      <v-col cols="12"><div class="skel-bone rounded-lg d-block w-100" style="height: 62px;"></div></v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>
            </v-row>

            <!-- Policy Footer Action Bar Skeleton -->
            <v-card class="qm-policy-footer mt-4 rounded-xl pa-4 d-flex flex-wrap align-center justify-space-between ga-3" variant="outlined">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-circle" style="width: 16px; height: 16px;"></div>
                <div class="skel-bone" style="width: 148px; height: 12px;"></div>
              </div>
              <div class="d-flex align-center ga-3">
                <div class="skel-bone rounded-lg" style="width: 168px; height: 36px;"></div>
                <div class="skel-bone rounded-lg" style="width: 140px; height: 36px;"></div>
              </div>
            </v-card>
          </div>

          <div v-else>
            <v-row>
              <!-- Card 1: Module Enablement & Default Thermal Envelopes -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="qm-policy-icon" style="background: rgba(14, 116, 144, 0.14); color: #0E7490;">
                        <v-icon size="22">mdi-thermometer-lines</v-icon>
                      </div>
                      <div>
                        <div class="text-subtitle-1 font-weight-bold">{{ $t('qc_policy_modules_title') }}</div>
                        <div class="text-caption text-medium-emphasis">{{ $t('qc_applicable_modules') }}</div>
                      </div>
                    </div>
                  </div>

                  <v-card-text class="pa-5 flex-grow-1">
                    <v-row dense class="mb-4">
                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg mb-2"
                          :class="{ 'ccm-toggle-active': policyForm.enable_qc_on_productions }"
                          :style="{ '--toggle-color': policyForm.enable_qc_on_productions ? '#00897B' : 'transparent' }"
                          @click="policyForm.enable_qc_on_productions = !policyForm.enable_qc_on_productions"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.enable_qc_on_productions ? 'rgba(0, 137, 123, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.enable_qc_on_productions ? '#00897B' : 'grey'" size="20">mdi-factory</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_enable_on_productions') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.enable_qc_on_productions"
                            color="#00897B"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg mb-2"
                          :class="{ 'ccm-toggle-active': policyForm.enable_qc_on_charges }"
                          :style="{ '--toggle-color': policyForm.enable_qc_on_charges ? '#42A5F5' : 'transparent' }"
                          @click="policyForm.enable_qc_on_charges = !policyForm.enable_qc_on_charges"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.enable_qc_on_charges ? 'rgba(66, 165, 245, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.enable_qc_on_charges ? '#42A5F5' : 'grey'" size="20">mdi-truck-delivery-outline</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_enable_on_charges') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.enable_qc_on_charges"
                            color="#42A5F5"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg"
                          :class="{ 'ccm-toggle-active': policyForm.enable_qc_on_shippings }"
                          :style="{ '--toggle-color': policyForm.enable_qc_on_shippings ? '#4643a0' : 'transparent' }"
                          @click="policyForm.enable_qc_on_shippings = !policyForm.enable_qc_on_shippings"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.enable_qc_on_shippings ? 'rgba(70, 67, 160, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.enable_qc_on_shippings ? '#4643a0' : 'grey'" size="20">mdi-ferry</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_enable_on_shippings') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.enable_qc_on_shippings"
                            color="#4643a0"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>
                    </v-row>

                    <v-divider class="my-4" color="#0E7490" opacity="0.2"></v-divider>

                    <!-- Default Fresh Temp Range -->
                    <div class="text-caption font-weight-bold text-uppercase mb-2 d-flex align-center ga-1" style="color: #0E7490; letter-spacing: 0.4px;">
                      <v-icon size="15" color="#0E7490">mdi-water-outline</v-icon>
                      {{ $t('qc_fresh_temp_range') }}
                    </div>
                    <v-row dense class="mb-3">
                      <v-col cols="6">
                        <v-text-field
                          v-model.number="policyForm.fresh_temp_min"
                          type="number"
                          min="-60"
                          max="40"
                          step="0.5"
                          :label="$t('qc_min_value')"
                          suffix="°C"
                          prepend-inner-icon="mdi-thermometer-low"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="6">
                        <v-text-field
                          v-model.number="policyForm.fresh_temp_max"
                          type="number"
                          min="-60"
                          max="40"
                          step="0.5"
                          :label="$t('qc_max_value')"
                          suffix="°C"
                          prepend-inner-icon="mdi-thermometer-high"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                    </v-row>

                    <!-- Default Frozen Temp Range -->
                    <div class="text-caption font-weight-bold text-uppercase mb-2 d-flex align-center ga-1" style="color: #0E7490; letter-spacing: 0.4px;">
                      <v-icon size="15" color="#0E7490">mdi-snowflake</v-icon>
                      {{ $t('qc_frozen_temp_range') }}
                    </div>
                    <v-row dense>
                      <v-col cols="6">
                        <v-text-field
                          v-model.number="policyForm.frozen_temp_min"
                          type="number"
                          min="-80"
                          max="10"
                          step="0.5"
                          :label="$t('qc_min_value')"
                          suffix="°C"
                          prepend-inner-icon="mdi-snowflake-thermometer"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="6">
                        <v-text-field
                          v-model.number="policyForm.frozen_temp_max"
                          type="number"
                          min="-80"
                          max="10"
                          step="0.5"
                          :label="$t('qc_max_value')"
                          suffix="°C"
                          prepend-inner-icon="mdi-thermometer"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>

              <!-- Card 2: Evaluation & Conformity Rules -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="qm-policy-icon" style="background: rgba(14, 116, 144, 0.14); color: #0E7490;">
                        <v-icon size="22">mdi-scale-balance</v-icon>
                      </div>
                      <div>
                        <div class="text-subtitle-1 font-weight-bold">{{ $t('qc_policy_evaluation_title') }}</div>
                        <div class="text-caption text-medium-emphasis">{{ $t('qc_evaluation_mode') }}</div>
                      </div>
                    </div>
                  </div>

                  <v-card-text class="pa-5 flex-grow-1">
                    <!-- Auto Evaluate Decision Toggle -->
                    <div
                      class="ccm-toggle-card rounded-lg mb-3"
                      :class="{ 'ccm-toggle-active': policyForm.auto_evaluate_decision }"
                      :style="{ '--toggle-color': policyForm.auto_evaluate_decision ? '#0E7490' : 'transparent' }"
                      @click="policyForm.auto_evaluate_decision = !policyForm.auto_evaluate_decision"
                    >
                      <div class="ccm-toggle-left">
                        <div
                          class="ccm-toggle-icon-wrap"
                          :style="{ background: policyForm.auto_evaluate_decision ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                        >
                          <v-icon :color="policyForm.auto_evaluate_decision ? '#0E7490' : 'grey'" size="20">mdi-auto-fix</v-icon>
                        </div>
                        <div class="ccm-toggle-label">{{ $t('qc_auto_evaluate_decision') }}</div>
                      </div>
                      <v-switch
                        v-model="policyForm.auto_evaluate_decision"
                        color="#0E7490"
                        inset
                        density="compact"
                        hide-details
                        @click.stop
                      ></v-switch>
                    </div>

                    <!-- Evaluation Mode Select + Score Thresholds -->
                    <v-row dense class="mb-3">
                      <v-col cols="12">
                        <v-select
                          v-model="policyForm.evaluation_mode"
                          :items="evaluationModeItems"
                          item-title="title"
                          item-value="value"
                          :label="$t('qc_evaluation_mode')"
                          prepend-inner-icon="mdi-calculator-variant-outline"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-select>
                      </v-col>
                      <v-col cols="6">
                        <v-text-field
                          v-model.number="policyForm.min_pass_score_percent"
                          type="number"
                          min="0"
                          max="100"
                          step="1"
                          :label="$t('qc_min_pass_score')"
                          suffix="%"
                          prepend-inner-icon="mdi-check-circle-outline"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="6">
                        <v-text-field
                          v-model.number="policyForm.min_warning_score_percent"
                          type="number"
                          min="0"
                          max="100"
                          step="1"
                          :label="$t('qc_min_warning_score')"
                          suffix="%"
                          prepend-inner-icon="mdi-alert-outline"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                    </v-row>

                    <!-- Conformity Rule Toggles -->
                    <v-row dense>
                      <v-col cols="12" sm="6">
                        <div
                          class="ccm-toggle-card rounded-lg h-100"
                          :class="{ 'ccm-toggle-active': policyForm.auto_reject_on_critical_fail }"
                          :style="{ '--toggle-color': policyForm.auto_reject_on_critical_fail ? '#DC2626' : 'transparent' }"
                          @click="policyForm.auto_reject_on_critical_fail = !policyForm.auto_reject_on_critical_fail"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.auto_reject_on_critical_fail ? 'rgba(220, 38, 38, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.auto_reject_on_critical_fail ? '#DC2626' : 'grey'" size="18">mdi-shield-alert-outline</v-icon>
                            </div>
                            <div class="text-caption font-weight-semibold">{{ $t('qc_auto_reject_critical') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.auto_reject_on_critical_fail"
                            color="#DC2626"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12" sm="6">
                        <div
                          class="ccm-toggle-card rounded-lg h-100"
                          :class="{ 'ccm-toggle-active': policyForm.auto_reject_on_non_admis }"
                          :style="{ '--toggle-color': policyForm.auto_reject_on_non_admis ? '#DC2626' : 'transparent' }"
                          @click="policyForm.auto_reject_on_non_admis = !policyForm.auto_reject_on_non_admis"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.auto_reject_on_non_admis ? 'rgba(220, 38, 38, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.auto_reject_on_non_admis ? '#DC2626' : 'grey'" size="18">mdi-close-octagon-outline</v-icon>
                            </div>
                            <div class="text-caption font-weight-semibold">{{ $t('qc_auto_reject_non_admis') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.auto_reject_on_non_admis"
                            color="#DC2626"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12" sm="6">
                        <div
                          class="ccm-toggle-card rounded-lg h-100"
                          :class="{ 'ccm-toggle-active': policyForm.auto_reinspection_on_warning }"
                          :style="{ '--toggle-color': policyForm.auto_reinspection_on_warning ? '#D97706' : 'transparent' }"
                          @click="policyForm.auto_reinspection_on_warning = !policyForm.auto_reinspection_on_warning"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.auto_reinspection_on_warning ? 'rgba(217, 119, 6, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.auto_reinspection_on_warning ? '#D97706' : 'grey'" size="18">mdi-refresh-auto</v-icon>
                            </div>
                            <div class="text-caption font-weight-semibold">{{ $t('qc_auto_reinspection_warning') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.auto_reinspection_on_warning"
                            color="#D97706"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12" sm="6">
                        <div
                          class="ccm-toggle-card rounded-lg h-100"
                          :class="{ 'ccm-toggle-active': policyForm.allow_manual_decision_override }"
                          :style="{ '--toggle-color': policyForm.allow_manual_decision_override ? '#0E7490' : 'transparent' }"
                          @click="policyForm.allow_manual_decision_override = !policyForm.allow_manual_decision_override"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.allow_manual_decision_override ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.allow_manual_decision_override ? '#0E7490' : 'grey'" size="18">mdi-hand-pointing-right</v-icon>
                            </div>
                            <div class="text-caption font-weight-semibold">{{ $t('qc_allow_manual_override') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.allow_manual_decision_override"
                            color="#0E7490"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>

              <!-- Card 3: Approval & Governance -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="qm-policy-icon" style="background: rgba(14, 116, 144, 0.14); color: #0E7490;">
                        <v-icon size="22">mdi-shield-account-outline</v-icon>
                      </div>
                      <div>
                        <div class="text-subtitle-1 font-weight-bold">{{ $t('qc_policy_workflow_title') }}</div>
                        <div class="text-caption text-medium-emphasis">{{ $t('qc_approval_status') }}</div>
                      </div>
                    </div>
                  </div>

                  <v-card-text class="pa-5 flex-grow-1">
                    <v-row dense>
                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg mb-2"
                          :class="{ 'ccm-toggle-active': policyForm.require_inspector_signoff }"
                          :style="{ '--toggle-color': policyForm.require_inspector_signoff ? '#0E7490' : 'transparent' }"
                          @click="policyForm.require_inspector_signoff = !policyForm.require_inspector_signoff"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.require_inspector_signoff ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.require_inspector_signoff ? '#0E7490' : 'grey'" size="20">mdi-draw-pen</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_require_inspector_signoff') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.require_inspector_signoff"
                            color="#0E7490"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg mb-2"
                          :class="{ 'ccm-toggle-active': policyForm.require_supervisor_approval }"
                          :style="{ '--toggle-color': policyForm.require_supervisor_approval ? '#0E7490' : 'transparent' }"
                          @click="policyForm.require_supervisor_approval = !policyForm.require_supervisor_approval"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.require_supervisor_approval ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.require_supervisor_approval ? '#0E7490' : 'grey'" size="20">mdi-account-check-outline</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_require_supervisor_approval') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.require_supervisor_approval"
                            color="#0E7490"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg mb-2"
                          :class="{ 'ccm-toggle-active': policyForm.require_corrective_action_on_fail }"
                          :style="{ '--toggle-color': policyForm.require_corrective_action_on_fail ? '#D97706' : 'transparent' }"
                          @click="policyForm.require_corrective_action_on_fail = !policyForm.require_corrective_action_on_fail"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.require_corrective_action_on_fail ? 'rgba(217, 119, 6, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.require_corrective_action_on_fail ? '#D97706' : 'grey'" size="20">mdi-wrench-clock</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_require_corrective_action') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.require_corrective_action_on_fail"
                            color="#D97706"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>

                      <v-col cols="12">
                        <div
                          class="ccm-toggle-card rounded-lg"
                          :class="{ 'ccm-toggle-active': policyForm.lock_production_on_approved_qc }"
                          :style="{ '--toggle-color': policyForm.lock_production_on_approved_qc ? '#00897B' : 'transparent' }"
                          @click="policyForm.lock_production_on_approved_qc = !policyForm.lock_production_on_approved_qc"
                        >
                          <div class="ccm-toggle-left">
                            <div
                              class="ccm-toggle-icon-wrap"
                              :style="{ background: policyForm.lock_production_on_approved_qc ? 'rgba(0, 137, 123, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                            >
                              <v-icon :color="policyForm.lock_production_on_approved_qc ? '#00897B' : 'grey'" size="20">mdi-lock-check-outline</v-icon>
                            </div>
                            <div class="ccm-toggle-label">{{ $t('qc_lock_production_approved') }}</div>
                          </div>
                          <v-switch
                            v-model="policyForm.lock_production_on_approved_qc"
                            color="#00897B"
                            inset
                            density="compact"
                            hide-details
                            @click.stop
                          ></v-switch>
                        </div>
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>

              <!-- Card 4: Certificate & Compliance Header -->
              <v-col cols="12" lg="6">
                <v-card class="qm-policy-card rounded-xl h-100 d-flex flex-column" variant="outlined">
                  <div class="qm-policy-card-header">
                    <div class="d-flex align-center ga-3">
                      <div class="qm-policy-icon" style="background: rgba(14, 116, 144, 0.14); color: #0E7490;">
                        <v-icon size="22">mdi-certificate-outline</v-icon>
                      </div>
                      <div>
                        <div class="text-subtitle-1 font-weight-bold">{{ $t('qc_policy_certificate_title') }}</div>
                        <div class="text-caption text-medium-emphasis">{{ $t('qc_regulatory_standard') }}</div>
                      </div>
                    </div>
                  </div>

                  <v-card-text class="pa-5 flex-grow-1">
                    <v-row dense class="mb-3">
                      <v-col cols="12" sm="4">
                        <v-text-field
                          v-model="policyForm.reference_prefix"
                          :label="$t('qc_reference_prefix')"
                          prepend-inner-icon="mdi-pound"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          maxlength="20"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="12" sm="8">
                        <v-text-field
                          v-model="policyForm.sanitary_approval_number"
                          :label="$t('qc_sanitary_approval_no')"
                          prepend-inner-icon="mdi-shield-star-outline"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          maxlength="80"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="12">
                        <v-text-field
                          v-model="policyForm.regulatory_standard_label"
                          :label="$t('qc_regulatory_standard')"
                          prepend-inner-icon="mdi-book-check-outline"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          maxlength="160"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                    </v-row>

                    <div
                      class="ccm-toggle-card rounded-lg mb-4"
                      :class="{ 'ccm-toggle-active': policyForm.show_signature_blocks }"
                      :style="{ '--toggle-color': policyForm.show_signature_blocks ? '#0E7490' : 'transparent' }"
                      @click="policyForm.show_signature_blocks = !policyForm.show_signature_blocks"
                    >
                      <div class="ccm-toggle-left">
                        <div
                          class="ccm-toggle-icon-wrap"
                          :style="{ background: policyForm.show_signature_blocks ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                        >
                          <v-icon :color="policyForm.show_signature_blocks ? '#0E7490' : 'grey'" size="20">mdi-signature-freehand</v-icon>
                        </div>
                        <div class="ccm-toggle-label">{{ $t('qc_show_signatures') }}</div>
                      </div>
                      <v-switch
                        v-model="policyForm.show_signature_blocks"
                        color="#0E7490"
                        inset
                        density="compact"
                        hide-details
                        @click.stop
                      ></v-switch>
                    </div>

                    <!-- Language Switcher for Header/Footer Notes -->
                    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                      <div class="text-caption font-weight-bold text-uppercase d-flex align-center ga-1" style="color: #0E7490;">
                        <v-icon size="15" color="#0E7490">mdi-translate</v-icon>
                        {{ $t('qc_cert_header_note') }} / {{ $t('qc_cert_footer_note') }}
                      </div>
                      <div class="d-flex align-center ga-1">
                        <v-chip
                          v-for="lang in ['fr', 'en', 'es']"
                          :key="lang"
                          size="x-small"
                          :variant="certNoteLang === lang ? 'flat' : 'tonal'"
                          color="#0E7490"
                          class="font-weight-bold cursor-pointer text-uppercase"
                          @click="certNoteLang = lang"
                        >
                          {{ lang }}
                          <v-icon
                            v-if="policyForm[`certificate_header_note_${lang}`] || policyForm[`certificate_footer_note_${lang}`]"
                            end
                            size="8"
                          >
                            mdi-circle
                          </v-icon>
                        </v-chip>
                      </div>
                    </div>

                    <v-row dense>
                      <v-col cols="12">
                        <v-textarea
                          v-model="policyForm[`certificate_header_note_${certNoteLang}`]"
                          :label="`${$t('qc_cert_header_note')} (${certNoteLang.toUpperCase()})`"
                          prepend-inner-icon="mdi-page-layout-header"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          rows="2"
                          auto-grow
                          hide-details="auto"
                        ></v-textarea>
                      </v-col>
                      <v-col cols="12">
                        <v-textarea
                          v-model="policyForm[`certificate_footer_note_${certNoteLang}`]"
                          :label="`${$t('qc_cert_footer_note')} (${certNoteLang.toUpperCase()})`"
                          prepend-inner-icon="mdi-page-layout-footer"
                          variant="outlined"
                          density="compact"
                          rounded="lg"
                          color="#0E7490"
                          rows="2"
                          auto-grow
                          hide-details="auto"
                        ></v-textarea>
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </v-col>
            </v-row>

            <!-- Policy Footer Action Bar -->
            <v-card class="qm-policy-footer mt-4 rounded-xl pa-4 d-flex flex-wrap align-center justify-space-between ga-3" variant="outlined">
              <div class="d-flex align-center ga-2 text-caption text-medium-emphasis">
                <v-icon size="16" color="success">mdi-check-circle-outline</v-icon>
                <span>{{ $t('realtime_sync_active') }}</span>
              </div>

              <div class="d-flex align-center ga-3 flex-wrap">
                <v-btn
                  color="warning"
                  variant="tonal"
                  rounded="lg"
                  prepend-icon="mdi-restore"
                  class="text-capitalize font-weight-semibold px-4"
                  :loading="resettingPolicy"
                  @click="confirmResetDialog = true"
                >
                  {{ $t('qc_reset_policy_defaults') }}
                </v-btn>

                <v-btn
                  color="#0E7490"
                  variant="flat"
                  rounded="lg"
                  prepend-icon="mdi-content-save"
                  class="text-white text-capitalize font-weight-bold px-6"
                  :loading="savingPolicy"
                  @click="savePolicy"
                >
                  {{ $t('qc_save_policy') }}
                </v-btn>
              </div>
            </v-card>
          </div>
        </v-window-item>
      </v-window>
    </v-card-text>

    <!-- ===================================================================== -->
    <!-- ADD / EDIT PARAMETER DIALOG                                           -->
    <!-- ===================================================================== -->
    <v-dialog v-model="paramDialog" max-width="880" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(14, 116, 144, 0.14); color: #0E7490;">
                <v-icon size="24">{{ editingParam ? 'mdi-pencil-box-outline' : 'mdi-plus-circle-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">
                  {{ editingParam ? $t('qc_edit_parameter') : $t('qc_add_parameter') }}
                </div>
                <div class="param-dialog-subtitle">
                  {{ $t('quality_management') }} • {{ $t('qm_tab_parameters') }}
                </div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="paramDialog = false" />
          </div>
        </div>

        <v-card-text class="param-dialog-body" style="max-height: 76vh;">
          <v-form ref="paramFormRef" @submit.prevent="saveParameter">
            <!-- Section 1: Localized Names & Identity -->
            <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
              <v-icon color="#0E7490" class="mr-2" size="20">mdi-translate</v-icon>
              {{ $t('names') }} & {{ $t('general') }}
            </div>

            <v-row dense>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="paramForm.name_fr"
                  :label="$t('name_fr') + ' *'"
                  prepend-inner-icon="mdi-translate"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  :rules="[rules.required]"
                  hide-details="auto"
                  @update:model-value="onParamNameInput"
                ></v-text-field>
              </v-col>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="paramForm.name_en"
                  :label="$t('name_en')"
                  prepend-inner-icon="mdi-translate"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                  @update:model-value="onParamNameInput"
                ></v-text-field>
              </v-col>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="paramForm.name_es"
                  :label="$t('name_es')"
                  prepend-inner-icon="mdi-translate"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="paramForm.code"
                  :label="$t('qc_parameter_code') + ' *'"
                  prepend-inner-icon="mdi-code-tags"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  :readonly="Boolean(editingParam && editingParam.is_system)"
                  :rules="[rules.required, rules.codeFormat]"
                  hide-details="auto"
                  @update:model-value="paramCodeTouched = true"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-select
                  v-model="paramForm.category"
                  :items="categoryFilterItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_parameter_category') + ' *'"
                  prepend-inner-icon="mdi-shape-outline"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  :rules="[rules.required]"
                  hide-details="auto"
                >
                  <template #item="{ item, props: itemProps }">
                    <v-list-item v-bind="itemProps">
                      <template #prepend>
                        <v-icon size="16" :color="item.raw.color">{{ item.raw.icon }}</v-icon>
                      </template>
                    </v-list-item>
                  </template>
                </v-select>
              </v-col>

              <v-col cols="12" sm="4">
                <v-select
                  v-model="paramForm.input_type"
                  :items="inputTypeItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_parameter_type') + ' *'"
                  prepend-inner-icon="mdi-form-textbox"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  :disabled="Boolean(editingParam && editingParam.is_system && editingParam.legacy_column)"
                  :rules="[rules.required]"
                  hide-details="auto"
                  @update:model-value="onParamInputTypeChanged"
                >
                  <template #item="{ item, props: itemProps }">
                    <v-list-item v-bind="itemProps">
                      <template #prepend>
                        <v-icon size="16" color="#0E7490">{{ item.raw.icon }}</v-icon>
                      </template>
                    </v-list-item>
                  </template>
                </v-select>
              </v-col>

              <v-col cols="12" sm="4">
                <v-combobox
                  v-model="paramForm.icon"
                  :items="presetIcons"
                  :label="$t('type') + ' / MDI'"
                  :prepend-inner-icon="paramForm.icon || 'mdi-clipboard-check-outline'"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  clearable
                  hide-details="auto"
                >
                  <template #item="{ item, props: iconProps }">
                    <v-list-item v-bind="iconProps">
                      <template #prepend>
                        <v-icon size="18" color="#0E7490">{{ item.raw }}</v-icon>
                      </template>
                    </v-list-item>
                  </template>
                </v-combobox>
              </v-col>

              <v-col cols="6" sm="4">
                <v-text-field
                  v-model.number="paramForm.weight_score"
                  type="number"
                  min="0.01"
                  max="100"
                  step="0.25"
                  :label="$t('qc_weight_score')"
                  prepend-inner-icon="mdi-weight"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-text-field>
              </v-col>

              <v-col cols="6" sm="4">
                <v-text-field
                  v-model.number="paramForm.display_order"
                  type="number"
                  min="0"
                  step="1"
                  :label="$t('qc_display_order')"
                  prepend-inner-icon="mdi-sort-numeric-ascending"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-text-field>
              </v-col>

              <!-- Localized Descriptions -->
              <v-col cols="12" sm="4">
                <v-textarea
                  v-model="paramForm.description_fr"
                  :label="`${$t('description')} (FR)`"
                  prepend-inner-icon="mdi-text-short"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  rows="2"
                  auto-grow
                  hide-details="auto"
                ></v-textarea>
              </v-col>
              <v-col cols="12" sm="4">
                <v-textarea
                  v-model="paramForm.description_en"
                  :label="`${$t('description')} (EN)`"
                  prepend-inner-icon="mdi-text-short"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  rows="2"
                  auto-grow
                  hide-details="auto"
                ></v-textarea>
              </v-col>
              <v-col cols="12" sm="4">
                <v-textarea
                  v-model="paramForm.description_es"
                  :label="`${$t('description')} (ES)`"
                  prepend-inner-icon="mdi-text-short"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  rows="2"
                  auto-grow
                  hide-details="auto"
                ></v-textarea>
              </v-col>
            </v-row>

            <!-- Section 2: Dynamic Type-Specific Threshold Configuration -->
            <v-divider class="my-4" color="#0E7490" opacity="0.2"></v-divider>
            <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center justify-space-between">
              <div class="d-flex align-center">
                <v-icon color="#0E7490" class="mr-2" size="20">mdi-tune</v-icon>
                {{ $t('qc_thresholds') }} — {{ $t(getInputTypeMeta(paramForm.input_type).labelKey) }}
              </div>
              <v-btn
                v-if="paramForm.input_type === 'eu_grade' || paramForm.input_type === 'select'"
                color="#0E7490"
                variant="tonal"
                size="small"
                rounded="pill"
                prepend-icon="mdi-plus"
                @click="addParamOption"
              >
                {{ $t('qc_add_option') }}
              </v-btn>
            </div>

            <!-- 2A: numeric_range -->
            <div v-if="paramForm.input_type === 'numeric_range'" class="qm-subpanel rounded-xl pa-4">
              <v-row dense>
                <v-col cols="12" sm="4">
                  <v-combobox
                    v-model="paramForm.unit"
                    :items="presetUnits"
                    :label="$t('qc_parameter_unit')"
                    prepend-inner-icon="mdi-ruler"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    clearable
                    hide-details="auto"
                  ></v-combobox>
                </v-col>
                <v-col cols="6" sm="4">
                  <v-text-field
                    v-model.number="paramForm.min_value"
                    type="number"
                    step="any"
                    :label="$t('qc_min_value')"
                    prepend-inner-icon="mdi-arrow-collapse-down"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="6" sm="4">
                  <v-text-field
                    v-model.number="paramForm.max_value"
                    type="number"
                    step="any"
                    :label="$t('qc_max_value')"
                    prepend-inner-icon="mdi-arrow-collapse-up"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="6" sm="4">
                  <v-text-field
                    v-model.number="paramForm.warning_min"
                    type="number"
                    step="any"
                    :label="$t('qc_warning_min')"
                    prepend-inner-icon="mdi-alert-outline"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="6" sm="4">
                  <v-text-field
                    v-model.number="paramForm.warning_max"
                    type="number"
                    step="any"
                    :label="$t('qc_warning_max')"
                    prepend-inner-icon="mdi-alert-outline"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="12" sm="4">
                  <v-text-field
                    v-model.number="paramForm.target_value"
                    type="number"
                    step="any"
                    :label="$t('qc_target_value')"
                    prepend-inner-icon="mdi-bullseye-arrow"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
              </v-row>
            </div>

            <!-- 2B: score_scale -->
            <div v-else-if="paramForm.input_type === 'score_scale'" class="qm-subpanel rounded-xl pa-4">
              <v-row dense>
                <v-col cols="6">
                  <v-text-field
                    v-model.number="paramForm.scale_min"
                    type="number"
                    step="1"
                    :label="`${$t('scale')} (${$t('min')})`"
                    prepend-inner-icon="mdi-numeric-1-box-outline"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
                <v-col cols="6">
                  <v-text-field
                    v-model.number="paramForm.scale_max"
                    type="number"
                    step="1"
                    :label="`${$t('scale')} (${$t('max')})`"
                    prepend-inner-icon="mdi-numeric-5-box-outline"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#0E7490"
                    hide-details="auto"
                  ></v-text-field>
                </v-col>
              </v-row>
            </div>

            <!-- 2C: boolean -->
            <div v-else-if="paramForm.input_type === 'boolean'" class="qm-subpanel rounded-xl pa-4">
              <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                <div>
                  <div class="text-body-2 font-weight-semibold">{{ $t('qc_expected_boolean') }}</div>
                  <div class="text-caption text-medium-emphasis">{{ $t('qc_thresholds') }}</div>
                </div>
                <v-btn-toggle
                  v-model="paramForm.expected_boolean"
                  mandatory
                  rounded="pill"
                  density="compact"
                  color="#0E7490"
                >
                  <v-btn :value="true" prepend-icon="mdi-check-circle-outline" class="px-4">
                    {{ $t('qc_pass') }} ({{ $t('yes') }})
                  </v-btn>
                  <v-btn :value="false" prepend-icon="mdi-close-circle-outline" class="px-4">
                    {{ $t('qc_fail') }} ({{ $t('no') }})
                  </v-btn>
                </v-btn-toggle>
              </div>
            </div>

            <!-- 2D: eu_grade / select editable options -->
            <div v-else-if="paramForm.input_type === 'eu_grade' || paramForm.input_type === 'select'" class="qm-subpanel rounded-xl pa-3">
              <div v-if="!paramForm.options.length" class="text-center py-4 text-caption text-medium-emphasis">
                {{ $t('qc_parameter_options') }} — {{ $t('qc_add_option') }}
              </div>
              <div
                v-for="(opt, idx) in paramForm.options"
                :key="'opt-' + idx"
                class="qm-option-row rounded-lg pa-3 mb-2 border"
              >
                <div class="d-flex align-center justify-space-between mb-2">
                  <div class="d-flex align-center ga-2">
                    <v-chip size="x-small" :color="opt.color || '#0E7490'" variant="flat" class="font-weight-bold text-white">
                      #{{ idx + 1 }}
                    </v-chip>
                    <span class="text-caption font-weight-bold fnm-currency-num">{{ opt.value || '—' }}</span>
                  </div>
                  <v-btn
                    icon
                    size="24"
                    variant="tonal"
                    color="error"
                    @click="removeParamOption(idx)"
                  >
                    <v-icon size="14">mdi-close</v-icon>
                  </v-btn>
                </div>

                <v-row dense>
                  <v-col cols="6" sm="3">
                    <v-text-field
                      v-model="opt.value"
                      :label="$t('qc_option_value')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <v-text-field
                      v-model.number="opt.score"
                      type="number"
                      min="0"
                      max="100"
                      :label="$t('qc_option_score')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <v-select
                      v-model="opt.status"
                      :items="optionStatusItems"
                      item-title="title"
                      item-value="value"
                      :label="$t('qc_option_status')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-select>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <v-select
                      v-model="opt.color"
                      :items="optionColorItems"
                      item-title="title"
                      item-value="value"
                      :label="$t('color')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    >
                      <template #prepend-inner>
                        <span class="qm-color-dot" :style="{ background: opt.color || '#0E7490' }"></span>
                      </template>
                      <template #item="{ item, props: colProps }">
                        <v-list-item v-bind="colProps">
                          <template #prepend>
                            <span class="qm-color-dot mr-2" :style="{ background: item.raw.value }"></span>
                          </template>
                        </v-list-item>
                      </template>
                    </v-select>
                  </v-col>

                  <v-col cols="12" sm="4">
                    <v-text-field
                      v-model="opt.label_fr"
                      :label="$t('name_fr')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="12" sm="4">
                    <v-text-field
                      v-model="opt.label_en"
                      :label="$t('name_en')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="12" sm="4">
                    <v-text-field
                      v-model="opt.label_es"
                      :label="$t('name_es')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>

                  <v-col cols="12" sm="4">
                    <v-text-field
                      v-model="opt.description_fr"
                      :label="`${$t('description')} (FR)`"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="12" sm="4">
                    <v-text-field
                      v-model="opt.description_en"
                      :label="`${$t('description')} (EN)`"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="12" sm="4">
                    <v-text-field
                      v-model="opt.description_es"
                      :label="`${$t('description')} (ES)`"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#0E7490"
                      hide-details="auto"
                    ></v-text-field>
                  </v-col>
                </v-row>
              </div>
            </div>

            <!-- 2E: text -->
            <div v-else class="qm-subpanel rounded-xl pa-4 text-caption text-medium-emphasis d-flex align-center ga-2">
              <v-icon size="18" color="#0E7490">mdi-text-box-outline</v-icon>
              <span>{{ $t('qc_type_text') }}</span>
            </div>

            <!-- Section 3: Applicability & Governance Toggle Cards -->
            <v-divider class="my-4" color="#0E7490" opacity="0.2"></v-divider>

            <!-- Applicable Modules -->
            <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center">
              <v-icon color="#0E7490" class="mr-2" size="20">mdi-layers-outline</v-icon>
              {{ $t('qc_applicable_modules') }}
            </div>
            <v-row dense class="mb-4">
              <v-col v-for="mod in moduleToggleOptions" :key="mod.value" cols="12" sm="4">
                <div
                  class="ccm-toggle-card rounded-lg"
                  :class="{ 'ccm-toggle-active': paramForm.applies_to_modules.includes(mod.value) }"
                  :style="{ '--toggle-color': paramForm.applies_to_modules.includes(mod.value) ? mod.color : 'transparent' }"
                  @click="toggleArrayItem(paramForm.applies_to_modules, mod.value)"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: paramForm.applies_to_modules.includes(mod.value) ? mod.color + '1A' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="paramForm.applies_to_modules.includes(mod.value) ? mod.color : 'grey'" size="20">{{ mod.icon }}</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t(mod.labelKey) }}</div>
                  </div>
                  <v-switch
                    :model-value="paramForm.applies_to_modules.includes(mod.value)"
                    :color="mod.color"
                    inset
                    density="compact"
                    hide-details
                    @update:model-value="toggleArrayItem(paramForm.applies_to_modules, mod.value)"
                    @click.stop
                  ></v-switch>
                </div>
              </v-col>
            </v-row>

            <!-- Applicable Storage States -->
            <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center">
              <v-icon color="#0E7490" class="mr-2" size="20">mdi-snowflake-variant</v-icon>
              {{ $t('qc_applicable_states') }}
            </div>
            <v-row dense class="mb-4">
              <v-col v-for="st in stateToggleOptions" :key="st.value" cols="12" sm="4">
                <div
                  class="ccm-toggle-card rounded-lg"
                  :class="{ 'ccm-toggle-active': paramForm.applies_to_states.includes(st.value) }"
                  :style="{ '--toggle-color': paramForm.applies_to_states.includes(st.value) ? st.color : 'transparent' }"
                  @click="toggleArrayItem(paramForm.applies_to_states, st.value)"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: paramForm.applies_to_states.includes(st.value) ? st.color + '1A' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="paramForm.applies_to_states.includes(st.value) ? st.color : 'grey'" size="20">{{ st.icon }}</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t(st.labelKey) }}</div>
                  </div>
                  <v-switch
                    :model-value="paramForm.applies_to_states.includes(st.value)"
                    :color="st.color"
                    inset
                    density="compact"
                    hide-details
                    @update:model-value="toggleArrayItem(paramForm.applies_to_states, st.value)"
                    @click.stop
                  ></v-switch>
                </div>
              </v-col>
            </v-row>

            <!-- Governance Flags -->
            <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center">
              <v-icon color="#0E7490" class="mr-2" size="20">mdi-toggle-switch-outline</v-icon>
              {{ $t('configuration') }}
            </div>
            <v-row dense>
              <v-col cols="12" sm="6">
                <div
                  class="ccm-toggle-card rounded-lg h-100"
                  :class="{ 'ccm-toggle-active': paramForm.is_active }"
                  :style="{ '--toggle-color': paramForm.is_active ? '#0E7490' : 'transparent' }"
                  @click="paramForm.is_active = !paramForm.is_active"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: paramForm.is_active ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="paramForm.is_active ? '#0E7490' : 'grey'" size="20">mdi-check-circle-outline</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t('active') }}</div>
                  </div>
                  <v-switch v-model="paramForm.is_active" color="#0E7490" inset density="compact" hide-details @click.stop></v-switch>
                </div>
              </v-col>

              <v-col cols="12" sm="6">
                <div
                  class="ccm-toggle-card rounded-lg h-100"
                  :class="{ 'ccm-toggle-active': paramForm.is_required }"
                  :style="{ '--toggle-color': paramForm.is_required ? '#D97706' : 'transparent' }"
                  @click="paramForm.is_required = !paramForm.is_required"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: paramForm.is_required ? 'rgba(217, 119, 6, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="paramForm.is_required ? '#D97706' : 'grey'" size="20">mdi-asterisk</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t('qc_is_required') }}</div>
                  </div>
                  <v-switch v-model="paramForm.is_required" color="#D97706" inset density="compact" hide-details @click.stop></v-switch>
                </div>
              </v-col>

              <v-col cols="12" sm="6">
                <div
                  class="ccm-toggle-card rounded-lg h-100"
                  :class="{ 'ccm-toggle-active': paramForm.is_critical }"
                  :style="{ '--toggle-color': paramForm.is_critical ? '#DC2626' : 'transparent' }"
                  @click="paramForm.is_critical = !paramForm.is_critical"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: paramForm.is_critical ? 'rgba(220, 38, 38, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="paramForm.is_critical ? '#DC2626' : 'grey'" size="20">mdi-shield-alert-outline</v-icon>
                    </div>
                    <div>
                      <div class="ccm-toggle-label">{{ $t('qc_critical_ccp') }}</div>
                      <div class="text-caption text-medium-emphasis" style="font-size: 11px !important;">
                        {{ $t('qc_critical_ccp_hint') }}
                      </div>
                    </div>
                  </div>
                  <v-switch v-model="paramForm.is_critical" color="#DC2626" inset density="compact" hide-details @click.stop></v-switch>
                </div>
              </v-col>

              <v-col cols="12" sm="6">
                <div
                  class="ccm-toggle-card rounded-lg h-100"
                  :class="{ 'ccm-toggle-active': paramForm.show_on_certificate }"
                  :style="{ '--toggle-color': paramForm.show_on_certificate ? '#0E7490' : 'transparent' }"
                  @click="paramForm.show_on_certificate = !paramForm.show_on_certificate"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: paramForm.show_on_certificate ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="paramForm.show_on_certificate ? '#0E7490' : 'grey'" size="20">mdi-certificate-outline</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t('qc_show_on_certificate') }}</div>
                  </div>
                  <v-switch v-model="paramForm.show_on_certificate" color="#0E7490" inset density="compact" hide-details @click.stop></v-switch>
                </div>
              </v-col>
            </v-row>
          </v-form>
        </v-card-text>

        <v-card-actions class="param-dialog-actions">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4 text-capitalize" @click="paramDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn
            color="#0E7490"
            variant="flat"
            rounded="lg"
            class="px-5 text-white text-capitalize font-weight-bold"
            prepend-icon="mdi-content-save"
            :loading="savingParam"
            @click="saveParameter"
          >
            {{ editingParam ? $t('update') : $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ===================================================================== -->
    <!-- ADD / EDIT TEMPLATE DIALOG (With Grouped Parameter Picker)            -->
    <!-- ===================================================================== -->
    <v-dialog v-model="templateDialog" max-width="880" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(14, 116, 144, 0.14); color: #0E7490;">
                <v-icon size="24">mdi-clipboard-list-outline</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">
                  {{ editingTemplate ? $t('qc_edit_template') : $t('qc_add_template') }}
                </div>
                <div class="param-dialog-subtitle">
                  {{ $t('quality_management') }} • {{ $t('qm_tab_templates') }}
                </div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="templateDialog = false" />
          </div>
        </div>

        <v-card-text class="param-dialog-body" style="max-height: 76vh;">
          <v-form ref="templateFormRef" @submit.prevent="saveTemplate">
            <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
              <v-icon color="#0E7490" class="mr-2" size="20">mdi-translate</v-icon>
              {{ $t('names') }} & {{ $t('configuration') }}
            </div>

            <v-row dense>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="templateForm.name_fr"
                  :label="$t('name_fr') + ' *'"
                  prepend-inner-icon="mdi-translate"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  :rules="[rules.required]"
                  hide-details="auto"
                  @update:model-value="onTemplateNameInput"
                ></v-text-field>
              </v-col>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="templateForm.name_en"
                  :label="$t('name_en')"
                  prepend-inner-icon="mdi-translate"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                  @update:model-value="onTemplateNameInput"
                ></v-text-field>
              </v-col>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="templateForm.name_es"
                  :label="$t('name_es')"
                  prepend-inner-icon="mdi-translate"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="templateForm.code"
                  :label="$t('qc_parameter_code') + ' *'"
                  prepend-inner-icon="mdi-code-tags"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  :readonly="Boolean(editingTemplate && editingTemplate.is_system)"
                  :rules="[rules.required, rules.codeFormat]"
                  hide-details="auto"
                  @update:model-value="templateCodeTouched = true"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-select
                  v-model="templateForm.source_module"
                  :items="templateModuleItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_source_module')"
                  prepend-inner-icon="mdi-layers-outline"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-select>
              </v-col>

              <v-col cols="12" sm="4">
                <v-select
                  v-model="templateForm.storage_type"
                  :items="templateStateItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_storage_type')"
                  prepend-inner-icon="mdi-snowflake-variant"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-select>
              </v-col>

              <v-col cols="12" sm="6">
                <v-select
                  v-model="templateForm.default_inspection_type"
                  :items="inspectionTypeItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_inspection_type')"
                  prepend-inner-icon="mdi-clipboard-text-clock-outline"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  clearable
                  hide-details="auto"
                ></v-select>
              </v-col>

              <v-col cols="12" sm="6">
                <v-text-field
                  v-model.number="templateForm.display_order"
                  type="number"
                  min="0"
                  step="1"
                  :label="$t('qc_display_order')"
                  prepend-inner-icon="mdi-sort-numeric-ascending"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details="auto"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-textarea
                  v-model="templateForm.description_fr"
                  :label="`${$t('description')} (FR)`"
                  prepend-inner-icon="mdi-text-short"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  rows="2"
                  auto-grow
                  hide-details="auto"
                ></v-textarea>
              </v-col>
              <v-col cols="12" sm="4">
                <v-textarea
                  v-model="templateForm.description_en"
                  :label="`${$t('description')} (EN)`"
                  prepend-inner-icon="mdi-text-short"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  rows="2"
                  auto-grow
                  hide-details="auto"
                ></v-textarea>
              </v-col>
              <v-col cols="12" sm="4">
                <v-textarea
                  v-model="templateForm.description_es"
                  :label="`${$t('description')} (ES)`"
                  prepend-inner-icon="mdi-text-short"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  rows="2"
                  auto-grow
                  hide-details="auto"
                ></v-textarea>
              </v-col>

              <v-col cols="12" sm="6">
                <div
                  class="ccm-toggle-card rounded-lg"
                  :class="{ 'ccm-toggle-active': templateForm.is_default }"
                  :style="{ '--toggle-color': templateForm.is_default ? '#16A34A' : 'transparent' }"
                  @click="templateForm.is_default = !templateForm.is_default"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: templateForm.is_default ? 'rgba(22, 163, 74, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="templateForm.is_default ? '#16A34A' : 'grey'" size="20">mdi-star-outline</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t('qc_default_template') }}</div>
                  </div>
                  <v-switch v-model="templateForm.is_default" color="#16A34A" inset density="compact" hide-details @click.stop></v-switch>
                </div>
              </v-col>

              <v-col cols="12" sm="6">
                <div
                  class="ccm-toggle-card rounded-lg"
                  :class="{ 'ccm-toggle-active': templateForm.is_active }"
                  :style="{ '--toggle-color': templateForm.is_active ? '#0E7490' : 'transparent' }"
                  @click="templateForm.is_active = !templateForm.is_active"
                >
                  <div class="ccm-toggle-left">
                    <div
                      class="ccm-toggle-icon-wrap"
                      :style="{ background: templateForm.is_active ? 'rgba(14, 116, 144, 0.14)' : 'rgba(var(--v-border-color), .06)' }"
                    >
                      <v-icon :color="templateForm.is_active ? '#0E7490' : 'grey'" size="20">mdi-check-circle-outline</v-icon>
                    </div>
                    <div class="ccm-toggle-label">{{ $t('active') }}</div>
                  </div>
                  <v-switch v-model="templateForm.is_active" color="#0E7490" inset density="compact" hide-details @click.stop></v-switch>
                </div>
              </v-col>
            </v-row>

            <!-- Grouped Parameter Picker -->
            <v-divider class="my-4" color="#0E7490" opacity="0.2"></v-divider>
            <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon color="#0E7490" size="20">mdi-checkbox-multiple-marked-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_template_parameters') }}</span>
                <v-chip size="x-small" color="#0E7490" variant="flat" class="text-white fnm-currency-num font-weight-bold">
                  {{ templateForm.parameter_ids.length }} / {{ parameters.length }}
                </v-chip>
              </div>
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-text-field
                  v-model="templateParamSearch"
                  :placeholder="$t('search')"
                  prepend-inner-icon="mdi-magnify"
                  variant="outlined"
                  density="compact"
                  rounded="pill"
                  color="#0E7490"
                  clearable
                  hide-details
                  style="width: 190px;"
                ></v-text-field>
                <v-btn size="x-small" variant="tonal" color="#0E7490" rounded="pill" @click="selectAllTemplateParams">
                  {{ $t('select_all') }}
                </v-btn>
                <v-btn size="x-small" variant="tonal" color="warning" rounded="pill" @click="clearAllTemplateParams">
                  {{ $t('clear_all') }}
                </v-btn>
              </div>
            </div>

            <div class="qm-picker-groups">
              <div
                v-for="group in groupedParametersForPicker"
                :key="group.key"
                class="qm-picker-group rounded-xl border mb-3 overflow-hidden"
              >
                <div class="qm-picker-group-header px-3 py-2 d-flex align-center justify-space-between flex-wrap ga-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="16" :color="group.color">{{ group.icon }}</v-icon>
                    <span class="text-caption font-weight-bold">{{ $t(group.labelKey) }}</span>
                    <v-chip size="x-small" :color="group.color" variant="tonal" class="fnm-currency-num font-weight-bold">
                      {{ countSelectedInGroup(group.items) }}/{{ group.items.length }}
                    </v-chip>
                  </div>
                  <div class="d-flex align-center ga-1">
                    <v-btn
                      size="x-small"
                      variant="text"
                      color="#0E7490"
                      class="text-capitalize"
                      @click="selectCategoryParams(group.items)"
                    >
                      {{ $t('select_all') }}
                    </v-btn>
                    <v-btn
                      size="x-small"
                      variant="text"
                      color="warning"
                      class="text-capitalize"
                      @click="clearCategoryParams(group.items)"
                    >
                      {{ $t('clear') }}
                    </v-btn>
                  </div>
                </div>

                <v-row dense class="pa-2">
                  <v-col v-for="param in group.items" :key="param.id" cols="12" sm="6">
                    <div
                      class="qm-picker-item rounded-lg pa-2 d-flex align-center justify-space-between ga-2 cursor-pointer"
                      :class="{ 'qm-picker-item-selected': templateForm.parameter_ids.includes(Number(param.id)) }"
                      @click="toggleTemplateParam(param.id)"
                    >
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-checkbox-btn
                          :model-value="templateForm.parameter_ids.includes(Number(param.id))"
                          color="#0E7490"
                          density="compact"
                          hide-details
                          @update:model-value="toggleTemplateParam(param.id)"
                          @click.stop
                        ></v-checkbox-btn>
                        <div class="min-w-0">
                          <div class="text-caption font-weight-semibold text-truncate">
                            {{ getLocalizedName(param) }}
                          </div>
                          <div class="d-flex align-center ga-1 flex-wrap">
                            <span class="text-caption text-medium-emphasis" style="font-size: 11px !important;">
                              {{ formatParameterThresholds(param) }}
                            </span>
                            <v-chip v-if="param.is_critical" size="x-small" color="error" variant="tonal" class="px-1" style="height: 16px; font-size: 10px;">
                              CCP
                            </v-chip>
                            <v-chip v-if="!param.is_active" size="x-small" color="grey" variant="tonal" class="px-1" style="height: 16px; font-size: 10px;">
                              {{ $t('inactive') }}
                            </v-chip>
                          </div>
                        </div>
                      </div>
                    </div>
                  </v-col>
                </v-row>
              </div>
            </div>
          </v-form>
        </v-card-text>

        <v-card-actions class="param-dialog-actions">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4 text-capitalize" @click="templateDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn
            color="#0E7490"
            variant="flat"
            rounded="lg"
            class="px-5 text-white text-capitalize font-weight-bold"
            prepend-icon="mdi-content-save"
            :loading="savingTemplate"
            @click="saveTemplate"
          >
            {{ editingTemplate ? $t('update') : $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ===================================================================== -->
    <!-- CONFIRM DELETE DIALOG (Parameter or Template)                         -->
    <!-- ===================================================================== -->
    <v-dialog v-model="deleteDialog.show" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(239, 68, 68, 0.12); color: #ef4444; width: 56px; height: 56px;">
            <v-icon size="30">mdi-alert-circle-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">
            {{ deleteDialog.type === 'template' ? $t('qc_delete_template') : $t('qc_delete_parameter') }}
          </div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('cannot_undo_action') }}
          </div>
          <div
            v-if="deleteDialog.item"
            class="pa-3 rounded-lg text-left"
            style="background: rgba(239, 68, 68, 0.06); border: 1px solid rgba(239, 68, 68, 0.18);"
          >
            <div class="font-weight-bold">{{ getLocalizedName(deleteDialog.item) }}</div>
            <div class="text-caption text-medium-emphasis fnm-currency-num">{{ deleteDialog.item.code }}</div>
          </div>
        </div>
        <v-card-actions class="param-dialog-actions">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4 text-capitalize" @click="deleteDialog.show = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn
            color="error"
            variant="flat"
            rounded="lg"
            class="px-5 font-weight-bold text-capitalize"
            prepend-icon="mdi-delete"
            :loading="deleteDialog.loading"
            @click="executeDelete"
          >
            {{ $t('delete') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ===================================================================== -->
    <!-- CONFIRM RESET POLICY DIALOG                                           -->
    <!-- ===================================================================== -->
    <v-dialog v-model="confirmResetDialog" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(245, 158, 11, 0.14); color: #D97706; width: 56px; height: 56px;">
            <v-icon size="30">mdi-restore</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('qc_reset_policy_defaults') }}</div>
          <div class="text-body-2 text-medium-emphasis">
            {{ $t('cannot_undo_action') }}
          </div>
        </div>
        <v-card-actions class="param-dialog-actions">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4 text-capitalize" @click="confirmResetDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn
            color="warning"
            variant="flat"
            rounded="lg"
            class="px-5 font-weight-bold text-capitalize"
            prepend-icon="mdi-restore"
            :loading="resettingPolicy"
            @click="executeResetPolicy"
          >
            {{ $t('reset') }}
          </v-btn>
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
      @update:modelValue="val => { if (!val) clearSnackbarTimer(); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#0E7490" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.color || 'success'" class="mr-2">
          {{ summarySnackbar.color === 'error' ? 'mdi-alert-circle' : summarySnackbar.color === 'warning' ? 'mdi-alert' : 'mdi-check-circle' }}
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
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useQualityControl } from '@/stores/QualityControl';
import {
  QC_ACCENT,
  QC_HERO_GRADIENT,
  QC_CATEGORIES,
  QC_INPUT_TYPES,
  getLocalizedParamField,
} from '@/utils/qcEvaluation';
import {
  extractWsPayload,
  patchUnscopedList,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';

const qualityManagementTabMixin = createSegmentedTabMixin({
  routeNames: 'quality_management',
  prop: 'activeTab',
  defaultTab: 'parameters',
  toQuery: (v) => (v === 'parameters' ? null : v),
  fromQuery: (q) => (['templates', 'policy'].includes(q) ? q : 'parameters'),
});

const DEFAULT_CATEGORY_META = {
  organoleptic: { key: 'organoleptic', labelKey: 'qc_cat_organoleptic', icon: 'mdi-eye-check-outline', color: '#0E7490' },
  thermal: { key: 'thermal', labelKey: 'qc_cat_thermal', icon: 'mdi-thermometer', color: '#0284C7' },
  physicochemical: { key: 'physicochemical', labelKey: 'qc_cat_physicochemical', icon: 'mdi-flask-outline', color: '#7C3AED' },
  hygiene_packaging: { key: 'hygiene_packaging', labelKey: 'qc_cat_hygiene_packaging', icon: 'mdi-package-variant-closed-check', color: '#059669' },
  logistics_traceability: { key: 'logistics_traceability', labelKey: 'qc_cat_logistics_traceability', icon: 'mdi-truck-check-outline', color: '#D97706' },
  custom: { key: 'custom', labelKey: 'qc_cat_custom', icon: 'mdi-tune-variant', color: '#64748B' },
};

const DEFAULT_INPUT_TYPE_META = {
  numeric_range: { key: 'numeric_range', labelKey: 'qc_type_numeric_range', icon: 'mdi-ruler' },
  eu_grade: { key: 'eu_grade', labelKey: 'qc_type_eu_grade', icon: 'mdi-star-four-points-outline' },
  score_scale: { key: 'score_scale', labelKey: 'qc_type_score_scale', icon: 'mdi-numeric-5-box-multiple-outline' },
  boolean: { key: 'boolean', labelKey: 'qc_type_boolean', icon: 'mdi-check-decagram-outline' },
  select: { key: 'select', labelKey: 'qc_type_select', icon: 'mdi-format-list-bulleted-square' },
  text: { key: 'text', labelKey: 'qc_type_text', icon: 'mdi-text-short' },
};

const MODULE_META = {
  charge: { value: 'charge', labelKey: 'qc_source_charge', icon: 'mdi-truck-delivery-outline', color: '#42A5F5' },
  production: { value: 'production', labelKey: 'qc_source_production', icon: 'mdi-factory', color: '#00897B' },
  shipping: { value: 'shipping', labelKey: 'qc_source_shipping', icon: 'mdi-ferry', color: '#4643a0' },
  all: { value: 'all', labelKey: 'qc_all_modules', icon: 'mdi-layers-triple-outline', color: '#0E7490' },
};

const STATE_META = {
  fresh: { value: 'fresh', labelKey: 'qc_fresh', icon: 'mdi-water-outline', color: '#0284C7' },
  chilled: { value: 'chilled', labelKey: 'qc_chilled', icon: 'mdi-thermometer-low', color: '#0D9488' },
  frozen: { value: 'frozen', labelKey: 'qc_frozen', icon: 'mdi-snowflake', color: '#4F46E5' },
  all: { value: 'all', labelKey: 'qc_all_states', icon: 'mdi-all-inclusive', color: '#0E7490' },
};

const DEFAULT_EU_OPTIONS = () => [
  { value: 'extra', label_fr: 'Extra', label_en: 'Extra', label_es: 'Extra', description_fr: '', description_en: '', description_es: '', score: 100, status: 'pass', color: '#16A34A' },
  { value: 'a', label_fr: 'Catégorie A', label_en: 'Grade A', label_es: 'Categoría A', description_fr: '', description_en: '', description_es: '', score: 85, status: 'pass', color: '#0E7490' },
  { value: 'b', label_fr: 'Catégorie B', label_en: 'Grade B', label_es: 'Categoría B', description_fr: '', description_en: '', description_es: '', score: 65, status: 'warning', color: '#D97706' },
  { value: 'non_admis', label_fr: 'Non Admis', label_en: 'Not Admitted', label_es: 'No Admitido', description_fr: '', description_en: '', description_es: '', score: 0, status: 'fail', color: '#DC2626' },
];

function defaultPolicyState() {
  return {
    enable_qc_on_productions: true,
    enable_qc_on_charges: true,
    enable_qc_on_shippings: true,
    auto_evaluate_decision: true,
    evaluation_mode: 'strict_worst',
    auto_reject_on_critical_fail: true,
    auto_reject_on_non_admis: true,
    auto_reinspection_on_warning: false,
    allow_manual_decision_override: true,
    min_pass_score_percent: 80,
    min_warning_score_percent: 60,
    fresh_temp_min: -1,
    fresh_temp_max: 4,
    frozen_temp_min: -30,
    frozen_temp_max: -18,
    require_inspector_signoff: true,
    require_supervisor_approval: false,
    require_corrective_action_on_fail: true,
    lock_production_on_approved_qc: true,
    reference_prefix: 'QC',
    sanitary_approval_number: '',
    regulatory_standard_label: 'EU Reg. 103/76 & HACCP Cold-Chain',
    certificate_header_note_fr: '',
    certificate_header_note_en: '',
    certificate_header_note_es: '',
    certificate_footer_note_fr: '',
    certificate_footer_note_en: '',
    certificate_footer_note_es: '',
    show_signature_blocks: true,
  };
}

function slugifyCode(raw) {
  return String(raw || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 72);
}

export default {
  name: 'QualityManagement',
  mixins: [qualityManagementTabMixin],
  components: {
    ErpDataTable,
    SegmentedPillToggle,
  },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      activeTab: 'parameters',

      // Parameter Tab filters
      selectedCategoryFilter: null,
      selectedModuleFilter: null,
      togglingParamId: null,
      reordering: false,

      // Parameter Dialog
      paramDialog: false,
      editingParam: null,
      paramCodeTouched: false,
      savingParam: false,
      paramForm: this.emptyParamForm(),

      // Template Tab & Dialog
      togglingTemplateId: null,
      templateDialog: false,
      editingTemplate: null,
      templateCodeTouched: false,
      savingTemplate: false,
      templateParamSearch: '',
      templateForm: this.emptyTemplateForm(),

      // Policy Tab
      policyForm: defaultPolicyState(),
      policyHydrated: false,
      savingPolicy: false,
      resettingPolicy: false,
      confirmResetDialog: false,
      certNoteLang: 'fr',

      // Delete Dialog
      deleteDialog: {
        show: false,
        type: 'parameter',
        item: null,
        loading: false,
      },

      // Summary Snackbar (Rule 5)
      summarySnackbar: {
        show: false,
        title: '',
        detail: '',
        color: 'success',
      },
      snackbarProgress: 100,
      snackbarTimer: null,

      // Presets
      presetUnits: ['°C', '%', 'ppm', 'mg/kg', 'kg', 'g', 'mm', 'pH', 'CFU/g'],
      presetIcons: [
        'mdi-thermometer',
        'mdi-snowflake',
        'mdi-eye-outline',
        'mdi-fish',
        'mdi-flask-outline',
        'mdi-water-percent',
        'mdi-package-variant-closed',
        'mdi-barcode-scan',
        'mdi-shield-check-outline',
        'mdi-shield-alert-outline',
        'mdi-truck-snowflake',
        'mdi-scale-balance',
        'mdi-clipboard-check-outline',
        'mdi-check-decagram-outline',
        'mdi-tune-variant',
      ],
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
    accentColor() {
      return QC_ACCENT || '#0E7490';
    },
    heroGradient() {
      return QC_HERO_GRADIENT || 'linear-gradient(135deg, #164E63 0%, #0E7490 45%, #06B6D4 100%)';
    },
    currentLang() {
      return this.main?.lang?.short || this.$i18n?.locale || 'fr';
    },
    canViewQcHub() {
      return Boolean(this.auth?.hasPermission?.('quality_control.view'));
    },
    parameters() {
      const list = Array.isArray(this.qcStore.parameters) ? this.qcStore.parameters : [];
      return [...list].sort((a, b) => {
        const oa = Number(a?.display_order ?? 9999);
        const ob = Number(b?.display_order ?? 9999);
        if (oa !== ob) return oa - ob;
        return Number(a?.id ?? 0) - Number(b?.id ?? 0);
      });
    },
    templates() {
      const list = Array.isArray(this.qcStore.templates) ? this.qcStore.templates : [];
      return [...list].sort((a, b) => {
        const oa = Number(a?.display_order ?? 9999);
        const ob = Number(b?.display_order ?? 9999);
        if (oa !== ob) return oa - ob;
        return Number(a?.id ?? 0) - Number(b?.id ?? 0);
      });
    },
    activeParametersCount() {
      return this.parameters.filter((p) => Boolean(p?.is_active)).length;
    },
    activeTemplatesCount() {
      return this.templates.filter((t) => Boolean(t?.is_active)).length;
    },
    tabItems() {
      return [
        {
          value: 'parameters',
          label: this.$t('qm_tab_parameters'),
          icon: 'mdi-tune-variant',
          badge: this.parameters.length,
        },
        {
          value: 'templates',
          label: this.$t('qm_tab_templates'),
          icon: 'mdi-clipboard-list-outline',
          badge: this.templates.length,
        },
        {
          value: 'policy',
          label: this.$t('qm_tab_policy'),
          icon: 'mdi-shield-check-outline',
        },
      ];
    },
    normalizedCategoriesMap() {
      const merged = { ...DEFAULT_CATEGORY_META };
      if (Array.isArray(QC_CATEGORIES)) {
        QC_CATEGORIES.forEach((c) => {
          const key = c?.value || c?.key;
          if (!key) return;
          merged[key] = {
            key,
            labelKey: c.labelKey || c.label || merged[key]?.labelKey || `qc_cat_${key}`,
            icon: c.icon || merged[key]?.icon || 'mdi-tune-variant',
            color: c.color || merged[key]?.color || '#0E7490',
          };
        });
      } else if (QC_CATEGORIES && typeof QC_CATEGORIES === 'object') {
        Object.entries(QC_CATEGORIES).forEach(([key, c]) => {
          if (!c || typeof c !== 'object') return;
          merged[key] = {
            key,
            labelKey: c.labelKey || c.label || merged[key]?.labelKey || `qc_cat_${key}`,
            icon: c.icon || merged[key]?.icon || 'mdi-tune-variant',
            color: c.color || merged[key]?.color || '#0E7490',
          };
        });
      }
      return merged;
    },
    normalizedInputTypesMap() {
      const merged = { ...DEFAULT_INPUT_TYPE_META };
      if (Array.isArray(QC_INPUT_TYPES)) {
        QC_INPUT_TYPES.forEach((t) => {
          const key = typeof t === 'string' ? t : (t?.value || t?.key);
          if (!key) return;
          merged[key] = {
            key,
            labelKey: (typeof t === 'object' && (t.labelKey || t.label)) || merged[key]?.labelKey || `qc_type_${key}`,
            icon: (typeof t === 'object' && t.icon) || merged[key]?.icon || 'mdi-form-textbox',
          };
        });
      } else if (QC_INPUT_TYPES && typeof QC_INPUT_TYPES === 'object') {
        Object.entries(QC_INPUT_TYPES).forEach(([key, t]) => {
          merged[key] = {
            key,
            labelKey: (typeof t === 'object' && (t?.labelKey || t?.label)) || merged[key]?.labelKey || `qc_type_${key}`,
            icon: (typeof t === 'object' && t?.icon) || merged[key]?.icon || 'mdi-form-textbox',
          };
        });
      }
      return merged;
    },
    categoryFilterItems() {
      return Object.values(this.normalizedCategoriesMap).map((c) => ({
        value: c.key,
        title: this.$t(c.labelKey),
        icon: c.icon,
        color: c.color,
      }));
    },
    inputTypeItems() {
      return Object.values(this.normalizedInputTypesMap).map((t) => ({
        value: t.key,
        title: this.$t(t.labelKey),
        icon: t.icon,
      }));
    },
    moduleToggleOptions() {
      return [MODULE_META.charge, MODULE_META.production, MODULE_META.shipping];
    },
    moduleFilterItems() {
      return this.moduleToggleOptions.map((m) => ({
        value: m.value,
        title: this.$t(m.labelKey),
        icon: m.icon,
        color: m.color,
      }));
    },
    stateToggleOptions() {
      return [STATE_META.fresh, STATE_META.chilled, STATE_META.frozen];
    },
    templateModuleItems() {
      return [MODULE_META.all, MODULE_META.production, MODULE_META.charge, MODULE_META.shipping].map((m) => ({
        value: m.value,
        title: this.$t(m.labelKey),
      }));
    },
    templateStateItems() {
      return [STATE_META.all, STATE_META.fresh, STATE_META.chilled, STATE_META.frozen].map((s) => ({
        value: s.value,
        title: this.$t(s.labelKey),
      }));
    },
    inspectionTypeItems() {
      return [
        { value: 'reception', title: this.$t('qc_reception') },
        { value: 'pre_freezing', title: this.$t('qc_pre_freezing') },
        { value: 'post_freezing', title: this.$t('qc_post_freezing') },
        { value: 'export_release', title: this.$t('qc_export_release') },
        { value: 'recheck', title: this.$t('qc_recheck') },
      ];
    },
    evaluationModeItems() {
      return [
        { value: 'strict_worst', title: this.$t('qc_eval_strict_worst') },
        { value: 'weighted_score', title: this.$t('qc_eval_weighted_score') },
      ];
    },
    optionStatusItems() {
      return [
        { value: 'pass', title: this.$t('qc_conformity_pass') },
        { value: 'warning', title: this.$t('qc_conformity_warning') },
        { value: 'fail', title: this.$t('qc_conformity_fail') },
      ];
    },
    optionColorItems() {
      return [
        { value: '#16A34A', title: this.$t('qc_conformity_pass') },
        { value: '#0E7490', title: this.$t('qc_grade_a') },
        { value: '#D97706', title: this.$t('qc_conformity_warning') },
        { value: '#DC2626', title: this.$t('qc_conformity_fail') },
        { value: '#64748B', title: this.$t('custom') },
      ];
    },
    paramExternalFilterCount() {
      let count = 0;
      if (this.selectedCategoryFilter) count++;
      if (this.selectedModuleFilter) count++;
      return count;
    },
    canInlineReorder() {
      return this.paramExternalFilterCount === 0 && this.filteredParameters.length > 1;
    },
    filteredParameters() {
      return this.parameters.filter((item) => {
        if (this.selectedCategoryFilter && item.category !== this.selectedCategoryFilter) {
          return false;
        }
        if (this.selectedModuleFilter) {
          const mods = this.normalizeStringArray(item.applies_to_modules);
          if (!mods.includes(this.selectedModuleFilter)) return false;
        }
        return true;
      });
    },
    parameterHeaders() {
      return [
        { title: '#', key: 'display_order', align: 'center', width: '72px', minWidth: '72px', skeletonType: 'chip', skeletonWidth: 36 },
        { title: this.$t('name'), key: 'name', align: 'start', width: '240px', minWidth: '210px', skeletonType: 'text', skeletonWidth: 165 },
        { title: this.$t('qc_parameter_category'), key: 'category', align: 'start', width: '165px', minWidth: '145px', skeletonType: 'chip', skeletonWidth: 112 },
        { title: this.$t('qc_parameter_type'), key: 'input_type', align: 'start', width: '145px', minWidth: '130px', skeletonType: 'chip', skeletonWidth: 100 },
        { title: this.$t('qc_thresholds'), key: 'thresholds', align: 'start', width: '185px', minWidth: '160px', skeletonType: 'text', skeletonWidth: 130 },
        { title: this.$t('qc_applicable_modules'), key: 'applies_to_modules', align: 'start', width: '195px', minWidth: '170px', skeletonType: 'chips', skeletonCount: 2, skeletonWidth: 68 },
        { title: this.$t('qc_applicable_states'), key: 'applies_to_states', align: 'start', width: '155px', minWidth: '135px', skeletonType: 'chips', skeletonCount: 2, skeletonWidth: 56 },
        { title: this.$t('status'), key: 'flags', align: 'center', width: '150px', minWidth: '135px', skeletonType: 'chips', skeletonCount: 2, skeletonWidth: 58 },
        { title: this.$t('active'), key: 'is_active', align: 'center', width: '100px', minWidth: '90px', skeletonType: 'switch', skeletonWidth: 40 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: '148px', minWidth: '148px', skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
    templateHeaders() {
      return [
        { title: '#', key: 'display_order', align: 'center', width: '72px', minWidth: '72px', skeletonType: 'chip', skeletonWidth: 36 },
        { title: this.$t('name'), key: 'name', align: 'start', width: '250px', minWidth: '210px', skeletonType: 'text', skeletonWidth: 170 },
        { title: this.$t('qc_source_module'), key: 'source_module', align: 'center', width: '150px', minWidth: '130px', skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('qc_storage_type'), key: 'storage_type', align: 'center', width: '140px', minWidth: '120px', skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('qc_inspection_type'), key: 'default_inspection_type', align: 'center', width: '155px', minWidth: '135px', skeletonType: 'chip', skeletonWidth: 100 },
        { title: this.$t('qc_template_parameters'), key: 'parameters_count', align: 'center', width: '155px', minWidth: '135px', skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('qc_default_template'), key: 'is_default', align: 'center', width: '135px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 76 },
        { title: this.$t('active'), key: 'is_active', align: 'center', width: '100px', minWidth: '90px', skeletonType: 'switch', skeletonWidth: 40 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: '120px', minWidth: '120px', skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    groupedParametersForPicker() {
      const q = (this.templateParamSearch || '').trim().toLowerCase();
      const map = new Map();
      Object.values(this.normalizedCategoriesMap).forEach((cat) => {
        map.set(cat.key, { ...cat, items: [] });
      });

      this.parameters.forEach((p) => {
        const hay = `${p.name_fr || ''} ${p.name_en || ''} ${p.name_es || ''} ${p.code || ''}`.toLowerCase();
        if (q && !hay.includes(q)) return;
        const catKey = map.has(p.category) ? p.category : 'custom';
        map.get(catKey).items.push(p);
      });

      return [...map.values()].filter((g) => g.items.length > 0);
    },
    rules() {
      return {
        required: (v) => (v !== null && v !== undefined && String(v).trim() !== '') || this.$t('required'),
        codeFormat: (v) => /^[a-zA-Z0-9_-]+$/.test(String(v || '').trim()) || this.$t('qc_parameter_code'),
      };
    },
  },
  watch: {
    'qcStore.settings': {
      deep: true,
      handler(val) {
        if (val && !this.savingPolicy && !this.resettingPolicy) {
          this.syncPolicyFormFromStore();
        }
      },
    },
  },
  async mounted() {
    this._isActive = true;
    this.certNoteLang = ['fr', 'en', 'es'].includes(this.currentLang) ? this.currentLang : 'fr';
    await this.loadAllData();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.loadAllData(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onModelChanged);
    this.clearSnackbarTimer();
  },
  methods: {
    // -------------------------------------------------------------------------
    // Helpers & Normalizers
    // -------------------------------------------------------------------------
    getLocalizedName(item) {
      if (!item) return '';
      if (typeof getLocalizedParamField === 'function') {
        return getLocalizedParamField(item, 'name', this.currentLang) || item.code || '';
      }
      return item[`name_${this.currentLang}`] || item.name_fr || item.name_en || item.name_es || item.code || '';
    },
    getCategoryMeta(key) {
      return this.normalizedCategoriesMap[key] || DEFAULT_CATEGORY_META.custom;
    },
    getInputTypeMeta(key) {
      return this.normalizedInputTypesMap[key] || DEFAULT_INPUT_TYPE_META.text;
    },
    getModuleMeta(key) {
      return MODULE_META[key] || MODULE_META.all;
    },
    getStateMeta(key) {
      return STATE_META[key] || STATE_META.all;
    },
    getInspectionTypeLabel(type) {
      const map = {
        reception: 'qc_reception',
        pre_freezing: 'qc_pre_freezing',
        post_freezing: 'qc_post_freezing',
        export_release: 'qc_export_release',
        recheck: 'qc_recheck',
      };
      return map[type] ? this.$t(map[type]) : type;
    },
    normalizeStringArray(val) {
      if (Array.isArray(val)) return val.map(String).filter(Boolean);
      if (typeof val === 'string' && val.trim().startsWith('[')) {
        try {
          const parsed = JSON.parse(val);
          if (Array.isArray(parsed)) return parsed.map(String).filter(Boolean);
        } catch (_) {
          return [];
        }
      }
      return [];
    },
    getTemplateParamIds(template) {
      const raw = template?.parameter_ids;
      if (Array.isArray(raw)) return raw.map(Number).filter((n) => Number.isFinite(n) && n > 0);
      if (typeof raw === 'string' && raw.trim().startsWith('[')) {
        try {
          const parsed = JSON.parse(raw);
          if (Array.isArray(parsed)) return parsed.map(Number).filter((n) => Number.isFinite(n) && n > 0);
        } catch (_) {
          return [];
        }
      }
      return [];
    },
    formatNum(val) {
      if (val === null || val === undefined || val === '') return '';
      const num = Number(val);
      if (!Number.isFinite(num)) return String(val);
      return Number.isInteger(num) ? String(num) : String(parseFloat(num.toFixed(2)));
    },
    formatParameterThresholds(item) {
      if (!item) return '—';
      const unit = item.unit ? ` ${item.unit}` : '';
      switch (item.input_type) {
        case 'numeric_range': {
          const hasMin = item.min_value !== null && item.min_value !== undefined && item.min_value !== '';
          const hasMax = item.max_value !== null && item.max_value !== undefined && item.max_value !== '';
          if (hasMin && hasMax) return `${this.formatNum(item.min_value)} – ${this.formatNum(item.max_value)}${unit}`;
          if (hasMin) return `≥ ${this.formatNum(item.min_value)}${unit}`;
          if (hasMax) return `≤ ${this.formatNum(item.max_value)}${unit}`;
          return unit.trim() || '—';
        }
        case 'eu_grade':
          return `EU ${this.$t('qc_grade_extra')} / A / B / ${this.$t('qc_grade_non_admis')}`;
        case 'score_scale':
          return `${item.scale_min ?? 1} – ${item.scale_max ?? 5}`;
        case 'boolean':
          return item.expected_boolean === false
            ? `${this.$t('qc_fail')} (${this.$t('no')})`
            : `${this.$t('qc_pass')} (${this.$t('yes')})`;
        case 'select': {
          const opts = Array.isArray(item.options) ? item.options : [];
          if (!opts.length) return '—';
          const preview = opts
            .slice(0, 3)
            .map((o) => getLocalizedParamField?.(o, 'label', this.currentLang) || o.label_en || o.value)
            .join(' / ');
          return opts.length > 3 ? `${preview} (+${opts.length - 3})` : preview;
        }
        default:
          return this.$t('qc_type_text');
      }
    },
    formatWarningRange(item) {
      const unit = item.unit ? ` ${item.unit}` : '';
      const hasMin = item.warning_min !== null && item.warning_min !== undefined && item.warning_min !== '';
      const hasMax = item.warning_max !== null && item.warning_max !== undefined && item.warning_max !== '';
      if (hasMin && hasMax) return `${this.formatNum(item.warning_min)} – ${this.formatNum(item.warning_max)}${unit}`;
      if (hasMin) return `≥ ${this.formatNum(item.warning_min)}${unit}`;
      if (hasMax) return `≤ ${this.formatNum(item.warning_max)}${unit}`;
      return '';
    },
    toggleArrayItem(arr, val) {
      if (!Array.isArray(arr)) return;
      const idx = arr.indexOf(val);
      if (idx === -1) arr.push(val);
      else arr.splice(idx, 1);
    },

    // -------------------------------------------------------------------------
    // ErpDataTable Cell Value & Sort Accessors
    // -------------------------------------------------------------------------
    getParamColumnValue(item, key) {
      if (key === 'display_order') return String(item.display_order ?? 0);
      if (key === 'name') return `${this.getLocalizedName(item)} (${item.code || ''})`;
      if (key === 'category') return this.$t(this.getCategoryMeta(item.category).labelKey);
      if (key === 'input_type') return this.$t(this.getInputTypeMeta(item.input_type).labelKey);
      if (key === 'thresholds') return this.formatParameterThresholds(item);
      if (key === 'applies_to_modules') {
        return this.normalizeStringArray(item.applies_to_modules).map((m) => this.$t(this.getModuleMeta(m).labelKey));
      }
      if (key === 'applies_to_states') {
        return this.normalizeStringArray(item.applies_to_states).map((s) => this.$t(this.getStateMeta(s).labelKey));
      }
      if (key === 'flags') {
        const flags = [];
        if (item.is_critical) flags.push(this.$t('qc_critical_ccp'));
        if (item.is_required) flags.push(this.$t('qc_is_required'));
        if (item.show_on_certificate) flags.push(this.$t('qc_show_on_certificate'));
        return flags.length ? flags : ['—'];
      }
      if (key === 'is_active') return item.is_active ? this.$t('active') : this.$t('inactive');
      return String(item[key] ?? '');
    },
    getParamSortValue(item, key) {
      if (key === 'display_order') return Number(item.display_order ?? 0);
      if (key === 'name') return this.getLocalizedName(item).toLowerCase();
      if (key === 'is_active') return item.is_active ? 1 : 0;
      if (key === 'flags') return (item.is_critical ? 4 : 0) + (item.is_required ? 2 : 0);
      return undefined;
    },
    getTemplateColumnValue(item, key) {
      if (key === 'display_order') return String(item.display_order ?? 0);
      if (key === 'name') return `${this.getLocalizedName(item)} (${item.code || ''})`;
      if (key === 'source_module') return this.$t(this.getModuleMeta(item.source_module || 'all').labelKey);
      if (key === 'storage_type') return this.$t(this.getStateMeta(item.storage_type || 'all').labelKey);
      if (key === 'default_inspection_type') {
        return item.default_inspection_type ? this.getInspectionTypeLabel(item.default_inspection_type) : '—';
      }
      if (key === 'parameters_count') return String(this.getTemplateParamIds(item).length);
      if (key === 'is_default') return item.is_default ? this.$t('yes') : this.$t('no');
      if (key === 'is_active') return item.is_active ? this.$t('active') : this.$t('inactive');
      return String(item[key] ?? '');
    },
    getTemplateSortValue(item, key) {
      if (key === 'display_order') return Number(item.display_order ?? 0);
      if (key === 'name') return this.getLocalizedName(item).toLowerCase();
      if (key === 'parameters_count') return this.getTemplateParamIds(item).length;
      if (key === 'is_default') return item.is_default ? 1 : 0;
      if (key === 'is_active') return item.is_active ? 1 : 0;
      return undefined;
    },
    clearParamFilters() {
      this.selectedCategoryFilter = null;
      this.selectedModuleFilter = null;
    },

    // -------------------------------------------------------------------------
    // Data Loading & Live WebSocket Sync
    // -------------------------------------------------------------------------
    async loadAllData(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      try {
        await Promise.all([
          this.qcStore.fetchParameters(force),
          this.qcStore.fetchTemplates(force),
          this.qcStore.fetchSettings(force),
        ]);
        this.syncPolicyFormFromStore();
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) {
        console.error('Failed to load Quality Management data:', e);
      }
    },
    syncPolicyFormFromStore() {
      const src = this.qcStore.effectiveSettings || this.qcStore.settings;
      const base = defaultPolicyState();
      if (src && typeof src === 'object') {
        Object.keys(base).forEach((k) => {
          if (src[k] !== undefined && src[k] !== null) {
            base[k] = src[k];
          } else if (typeof base[k] === 'string') {
            base[k] = '';
          }
        });
      }
      this.policyForm = base;
      this.policyHydrated = true;
    },
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(data);
      if (!['QualityParameter', 'QualityTemplate', 'QualitySetting'].includes(model)) return;

      this._lastWsSeq = getWsReconnectSeq();
      const needsRefresh = isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData);

      if (model === 'QualityParameter') {
        if (needsRefresh) {
          this.qcStore.fetchParameters(true);
        } else if (typeof this.qcStore.patchParameterFromWs === 'function') {
          this.qcStore.patchParameterFromWs(action, recordId, recordData);
        } else if (Array.isArray(this.qcStore.parameters)) {
          patchUnscopedList(this.qcStore.parameters, { action, record_id: recordId, record_data: recordData });
        }
      } else if (model === 'QualityTemplate') {
        if (needsRefresh) {
          this.qcStore.fetchTemplates(true);
        } else if (typeof this.qcStore.patchTemplateFromWs === 'function') {
          this.qcStore.patchTemplateFromWs(action, recordId, recordData);
        } else if (Array.isArray(this.qcStore.templates)) {
          patchUnscopedList(this.qcStore.templates, { action, record_id: recordId, record_data: recordData });
        }
      } else if (model === 'QualitySetting') {
        if (needsRefresh) {
          this.qcStore.fetchSettings(true).then(() => this.syncPolicyFormFromStore());
        } else {
          if (typeof this.qcStore.patchSettingFromWs === 'function') {
            this.qcStore.patchSettingFromWs(recordData);
          } else if (recordData) {
            this.qcStore.settings = { ...(this.qcStore.settings || {}), ...recordData };
          }
          this.syncPolicyFormFromStore();
        }
      }

      if (!isLocal && this._isActive && action) {
        const modelLabel = model === 'QualityParameter'
          ? this.$t('qm_tab_parameters')
          : model === 'QualityTemplate'
            ? this.$t('qm_tab_templates')
            : this.$t('qm_tab_policy');
        const actionText = action === 'created'
          ? this.$t('created')
          : action === 'deleted'
            ? this.$t('deleted')
            : this.$t('updated');
        const detail = recordData ? this.getLocalizedName(recordData) : (recordId ? `#${recordId}` : '');
        this.triggerSummarySnackbar(`${modelLabel}: ${actionText}`, detail, action === 'deleted' ? 'error' : '#0E7490');
      }
    },

    // -------------------------------------------------------------------------
    // Parameter CRUD + Inline Toggle + Reorder + Duplicate
    // -------------------------------------------------------------------------
    emptyParamForm() {
      const nextOrder = this.parameters?.length
        ? Math.max(...this.parameters.map((p) => Number(p.display_order || 0))) + 1
        : 1;
      return {
        code: '',
        category: 'custom',
        name_fr: '',
        name_en: '',
        name_es: '',
        description_fr: '',
        description_en: '',
        description_es: '',
        input_type: 'numeric_range',
        unit: '',
        min_value: null,
        max_value: null,
        warning_min: null,
        warning_max: null,
        target_value: null,
        scale_min: 1,
        scale_max: 5,
        expected_boolean: true,
        options: [],
        applies_to_modules: ['production', 'charge'],
        applies_to_states: ['fresh', 'chilled', 'frozen'],
        is_active: true,
        is_required: false,
        is_critical: false,
        show_on_certificate: true,
        icon: 'mdi-clipboard-check-outline',
        weight_score: 1,
        display_order: nextOrder,
      };
    },
    openParamDialog(item) {
      this.editingParam = item || null;
      this.paramCodeTouched = Boolean(item);
      if (item) {
        const opts = Array.isArray(item.options)
          ? item.options.map((o) => ({
              value: o.value ?? '',
              label_fr: o.label_fr ?? '',
              label_en: o.label_en ?? '',
              label_es: o.label_es ?? '',
              description_fr: o.description_fr ?? '',
              description_en: o.description_en ?? '',
              description_es: o.description_es ?? '',
              score: o.score ?? 100,
              status: o.status || 'pass',
              color: o.color || '#0E7490',
            }))
          : [];
        this.paramForm = {
          code: item.code || '',
          category: item.category || 'custom',
          name_fr: item.name_fr || '',
          name_en: item.name_en || '',
          name_es: item.name_es || '',
          description_fr: item.description_fr || '',
          description_en: item.description_en || '',
          description_es: item.description_es || '',
          input_type: item.input_type || 'numeric_range',
          unit: item.unit || '',
          min_value: item.min_value !== null && item.min_value !== undefined ? Number(item.min_value) : null,
          max_value: item.max_value !== null && item.max_value !== undefined ? Number(item.max_value) : null,
          warning_min: item.warning_min !== null && item.warning_min !== undefined ? Number(item.warning_min) : null,
          warning_max: item.warning_max !== null && item.warning_max !== undefined ? Number(item.warning_max) : null,
          target_value: item.target_value !== null && item.target_value !== undefined ? Number(item.target_value) : null,
          scale_min: item.scale_min ?? 1,
          scale_max: item.scale_max ?? 5,
          expected_boolean: item.expected_boolean !== false,
          options: opts,
          applies_to_modules: this.normalizeStringArray(item.applies_to_modules),
          applies_to_states: this.normalizeStringArray(item.applies_to_states),
          is_active: Boolean(item.is_active),
          is_required: Boolean(item.is_required),
          is_critical: Boolean(item.is_critical),
          show_on_certificate: item.show_on_certificate !== false,
          icon: item.icon || this.getCategoryMeta(item.category).icon,
          weight_score: item.weight_score !== null && item.weight_score !== undefined ? Number(item.weight_score) : 1,
          display_order: Number(item.display_order ?? 0),
        };
      } else {
        this.paramForm = this.emptyParamForm();
      }
      this.paramDialog = true;
    },
    duplicateParameter(item) {
      this.openParamDialog(item);
      this.editingParam = null;
      this.paramCodeTouched = true;
      const nextOrder = this.parameters.length
        ? Math.max(...this.parameters.map((p) => Number(p.display_order || 0))) + 1
        : 1;
      this.paramForm.code = `${item.code || 'param'}_copy_${Date.now().toString().slice(-3)}`;
      this.paramForm.name_fr = `${item.name_fr || ''} (${this.$t('duplicate')})`.trim();
      this.paramForm.name_en = `${item.name_en || ''} (${this.$t('duplicate')})`.trim();
      this.paramForm.name_es = `${item.name_es || ''} (${this.$t('duplicate')})`.trim();
      this.paramForm.display_order = nextOrder;
    },
    onParamNameInput() {
      if (!this.editingParam && !this.paramCodeTouched) {
        const base = this.paramForm.name_en || this.paramForm.name_fr || '';
        this.paramForm.code = slugifyCode(base);
      }
    },
    onParamInputTypeChanged(newType) {
      if (newType === 'eu_grade' && (!this.paramForm.options || this.paramForm.options.length === 0)) {
        this.paramForm.options = DEFAULT_EU_OPTIONS();
      } else if (newType === 'select' && (!this.paramForm.options || this.paramForm.options.length === 0)) {
        this.addParamOption();
      }
    },
    addParamOption() {
      this.paramForm.options.push({
        value: '',
        label_fr: '',
        label_en: '',
        label_es: '',
        description_fr: '',
        description_en: '',
        description_es: '',
        score: 100,
        status: 'pass',
        color: '#0E7490',
      });
    },
    removeParamOption(idx) {
      this.paramForm.options.splice(idx, 1);
    },
    buildParameterPayload() {
      const f = this.paramForm;
      const nullableNum = (v) => (v === '' || v === null || v === undefined || Number.isNaN(Number(v)) ? null : Number(v));
      const payload = {
        code: String(f.code || '').trim(),
        category: f.category,
        name_fr: String(f.name_fr || '').trim(),
        name_en: String(f.name_en || '').trim(),
        name_es: String(f.name_es || '').trim(),
        description_fr: f.description_fr || null,
        description_en: f.description_en || null,
        description_es: f.description_es || null,
        input_type: f.input_type,
        unit: f.input_type === 'numeric_range' ? (f.unit || null) : null,
        min_value: f.input_type === 'numeric_range' ? nullableNum(f.min_value) : null,
        max_value: f.input_type === 'numeric_range' ? nullableNum(f.max_value) : null,
        warning_min: f.input_type === 'numeric_range' ? nullableNum(f.warning_min) : null,
        warning_max: f.input_type === 'numeric_range' ? nullableNum(f.warning_max) : null,
        target_value: f.input_type === 'numeric_range' ? nullableNum(f.target_value) : null,
        scale_min: f.input_type === 'score_scale' ? nullableNum(f.scale_min ?? 1) : null,
        scale_max: f.input_type === 'score_scale' ? nullableNum(f.scale_max ?? 5) : null,
        expected_boolean: f.input_type === 'boolean' ? Boolean(f.expected_boolean) : true,
        options: (f.input_type === 'eu_grade' || f.input_type === 'select')
          ? (f.options || []).filter((o) => String(o.value || '').trim() !== '')
          : null,
        applies_to_modules: [...(f.applies_to_modules || [])],
        applies_to_states: [...(f.applies_to_states || [])],
        is_active: Boolean(f.is_active),
        is_required: Boolean(f.is_required),
        is_critical: Boolean(f.is_critical),
        show_on_certificate: Boolean(f.show_on_certificate),
        icon: f.icon || null,
        weight_score: Math.max(0.01, nullableNum(f.weight_score) ?? 1),
        display_order: Math.max(0, Math.round(Number(f.display_order || 0))),
      };
      return payload;
    },
    async saveParameter() {
      if (this.$refs.paramFormRef) {
        const res = await this.$refs.paramFormRef.validate();
        if (!res?.valid) return;
      }
      this.savingParam = true;
      const wasEdit = Boolean(this.editingParam);
      try {
        const payload = this.buildParameterPayload();
        const saved = wasEdit
          ? await this.qcStore.updateParameter(this.editingParam.id, payload)
          : await this.qcStore.createParameter(payload);
        const record = saved?.quality_parameter || saved?.parameter || saved?.data || saved;
        if (record && record.id) {
          mitt.emit('model-changed', {
            model: 'QualityParameter',
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(record.id),
            record_data: record,
            _local: true,
          });
        }
        this.triggerSummarySnackbar(
          `${this.$t('qm_tab_parameters')}: ${this.$t(wasEdit ? 'updated' : 'created')}`,
          this.getLocalizedName(payload),
          'success'
        );
        this.paramDialog = false;
      } catch (e) {
        console.error(e);
        const msg = e?.response?.data?.message || this.$t('error_occurred');
        this.triggerSummarySnackbar(this.$t('error_occurred'), msg, 'error');
      } finally {
        this.savingParam = false;
      }
    },
    async onToggleActive(item) {
      if (!item || this.togglingParamId === item.id) return;
      this.togglingParamId = item.id;
      const nextState = !item.is_active;
      try {
        const saved = await this.qcStore.toggleParameterActive(item.id, nextState);
        const record = saved?.quality_parameter || saved?.parameter || saved?.data || { ...item, is_active: nextState };
        mitt.emit('model-changed', {
          model: 'QualityParameter',
          action: 'updated',
          record_id: Number(item.id),
          record_data: record,
          _local: true,
        });
        this.triggerSummarySnackbar(
          `${this.getLocalizedName(item)}`,
          nextState ? this.$t('active') : this.$t('inactive'),
          'success'
        );
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.togglingParamId = null;
      }
    },
    async moveParameterOrder(item, delta) {
      const list = [...this.filteredParameters];
      const idx = list.findIndex((p) => Number(p.id) === Number(item.id));
      const targetIdx = idx + delta;
      if (idx === -1 || targetIdx < 0 || targetIdx >= list.length) return;
      [list[idx], list[targetIdx]] = [list[targetIdx], list[idx]];
      const ordered = list.map((p, i) => ({ id: Number(p.id), display_order: i + 1 }));
      this.reordering = true;
      try {
        await this.qcStore.reorderParameters(ordered);
        this.triggerSummarySnackbar(
          `${this.$t('qm_tab_parameters')}: ${this.$t('updated')}`,
          this.getLocalizedName(item),
          'success'
        );
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.reordering = false;
      }
    },

    // -------------------------------------------------------------------------
    // Template CRUD + Grouped Parameter Picker
    // -------------------------------------------------------------------------
    emptyTemplateForm() {
      const nextOrder = this.templates?.length
        ? Math.max(...this.templates.map((t) => Number(t.display_order || 0))) + 1
        : 1;
      return {
        code: '',
        name_fr: '',
        name_en: '',
        name_es: '',
        description_fr: '',
        description_en: '',
        description_es: '',
        source_module: 'all',
        storage_type: 'all',
        default_inspection_type: 'reception',
        parameter_ids: [],
        is_default: false,
        is_active: true,
        display_order: nextOrder,
      };
    },
    openTemplateDialog(item) {
      this.editingTemplate = item || null;
      this.templateCodeTouched = Boolean(item);
      this.templateParamSearch = '';
      if (item) {
        this.templateForm = {
          code: item.code || '',
          name_fr: item.name_fr || '',
          name_en: item.name_en || '',
          name_es: item.name_es || '',
          description_fr: item.description_fr || '',
          description_en: item.description_en || '',
          description_es: item.description_es || '',
          source_module: item.source_module || 'all',
          storage_type: item.storage_type || 'all',
          default_inspection_type: item.default_inspection_type || null,
          parameter_ids: this.getTemplateParamIds(item),
          is_default: Boolean(item.is_default),
          is_active: Boolean(item.is_active),
          display_order: Number(item.display_order ?? 0),
        };
      } else {
        this.templateForm = this.emptyTemplateForm();
      }
      this.templateDialog = true;
    },
    onTemplateNameInput() {
      if (!this.editingTemplate && !this.templateCodeTouched) {
        const base = this.templateForm.name_en || this.templateForm.name_fr || '';
        this.templateForm.code = slugifyCode(base);
      }
    },
    toggleTemplateParam(paramId) {
      const id = Number(paramId);
      const idx = this.templateForm.parameter_ids.indexOf(id);
      if (idx === -1) this.templateForm.parameter_ids.push(id);
      else this.templateForm.parameter_ids.splice(idx, 1);
    },
    countSelectedInGroup(items) {
      const set = new Set(this.templateForm.parameter_ids.map(Number));
      return items.filter((p) => set.has(Number(p.id))).length;
    },
    selectCategoryParams(items) {
      const set = new Set(this.templateForm.parameter_ids.map(Number));
      items.forEach((p) => set.add(Number(p.id)));
      this.templateForm.parameter_ids = [...set];
    },
    clearCategoryParams(items) {
      const removeSet = new Set(items.map((p) => Number(p.id)));
      this.templateForm.parameter_ids = this.templateForm.parameter_ids.filter((id) => !removeSet.has(Number(id)));
    },
    selectAllTemplateParams() {
      this.templateForm.parameter_ids = this.parameters.map((p) => Number(p.id));
    },
    clearAllTemplateParams() {
      this.templateForm.parameter_ids = [];
    },
    async saveTemplate() {
      if (this.$refs.templateFormRef) {
        const res = await this.$refs.templateFormRef.validate();
        if (!res?.valid) return;
      }
      this.savingTemplate = true;
      const wasEdit = Boolean(this.editingTemplate);
      try {
        const payload = {
          code: String(this.templateForm.code || '').trim(),
          name_fr: String(this.templateForm.name_fr || '').trim(),
          name_en: String(this.templateForm.name_en || '').trim(),
          name_es: String(this.templateForm.name_es || '').trim(),
          description_fr: this.templateForm.description_fr || null,
          description_en: this.templateForm.description_en || null,
          description_es: this.templateForm.description_es || null,
          source_module: this.templateForm.source_module || 'all',
          storage_type: this.templateForm.storage_type || 'all',
          default_inspection_type: this.templateForm.default_inspection_type || null,
          parameter_ids: this.templateForm.parameter_ids.map(Number),
          is_default: Boolean(this.templateForm.is_default),
          is_active: Boolean(this.templateForm.is_active),
          display_order: Math.max(0, Math.round(Number(this.templateForm.display_order || 0))),
        };
        const saved = wasEdit
          ? await this.qcStore.updateTemplate(this.editingTemplate.id, payload)
          : await this.qcStore.createTemplate(payload);
        const record = saved?.quality_template || saved?.template || saved?.data || saved;
        if (record && record.id) {
          mitt.emit('model-changed', {
            model: 'QualityTemplate',
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(record.id),
            record_data: record,
            _local: true,
          });
        }
        this.triggerSummarySnackbar(
          `${this.$t('qm_tab_templates')}: ${this.$t(wasEdit ? 'updated' : 'created')}`,
          this.getLocalizedName(payload),
          'success'
        );
        this.templateDialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.savingTemplate = false;
      }
    },
    async onToggleTemplateActive(item) {
      if (!item || this.togglingTemplateId === item.id) return;
      this.togglingTemplateId = item.id;
      const nextState = !item.is_active;
      try {
        const payload = {
          code: item.code,
          name_fr: item.name_fr,
          name_en: item.name_en,
          name_es: item.name_es,
          description_fr: item.description_fr || null,
          description_en: item.description_en || null,
          description_es: item.description_es || null,
          source_module: item.source_module || 'all',
          storage_type: item.storage_type || 'all',
          default_inspection_type: item.default_inspection_type || null,
          parameter_ids: this.getTemplateParamIds(item),
          is_default: Boolean(item.is_default),
          is_active: nextState,
          display_order: Number(item.display_order ?? 0),
        };
        const saved = await this.qcStore.updateTemplate(item.id, payload);
        const record = saved?.quality_template || saved?.template || saved?.data || { ...item, is_active: nextState };
        mitt.emit('model-changed', {
          model: 'QualityTemplate',
          action: 'updated',
          record_id: Number(item.id),
          record_data: record,
          _local: true,
        });
        this.triggerSummarySnackbar(
          `${this.getLocalizedName(item)}`,
          nextState ? this.$t('active') : this.$t('inactive'),
          'success'
        );
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.togglingTemplateId = null;
      }
    },

    // -------------------------------------------------------------------------
    // Shared Delete Confirmation (Parameter or Template)
    // -------------------------------------------------------------------------
    confirmDeleteParam(item) {
      if (item?.is_system) return;
      this.deleteDialog = { show: true, type: 'parameter', item, loading: false };
    },
    confirmDeleteTemplate(item) {
      if (item?.is_system) return;
      this.deleteDialog = { show: true, type: 'template', item, loading: false };
    },
    async executeDelete() {
      const target = this.deleteDialog.item;
      if (!target) return;
      this.deleteDialog.loading = true;
      const isTemplate = this.deleteDialog.type === 'template';
      try {
        if (isTemplate) {
          await this.qcStore.deleteTemplate(target.id);
          mitt.emit('model-changed', {
            model: 'QualityTemplate',
            action: 'deleted',
            record_id: Number(target.id),
            record_data: null,
            _local: true,
          });
        } else {
          await this.qcStore.deleteParameter(target.id);
          mitt.emit('model-changed', {
            model: 'QualityParameter',
            action: 'deleted',
            record_id: Number(target.id),
            record_data: null,
            _local: true,
          });
        }
        this.triggerSummarySnackbar(
          `${this.$t(isTemplate ? 'qm_tab_templates' : 'qm_tab_parameters')}: ${this.$t('deleted')}`,
          this.getLocalizedName(target),
          'success'
        );
        this.deleteDialog.show = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.deleteDialog.loading = false;
      }
    },

    // -------------------------------------------------------------------------
    // Global Policy Settings Save & Reset
    // -------------------------------------------------------------------------
    async savePolicy() {
      this.savingPolicy = true;
      try {
        const saved = await this.qcStore.saveSettings({ ...this.policyForm });
        const record = saved?.quality_settings || saved?.quality_setting || saved?.settings || saved?.data || saved;
        this.syncPolicyFormFromStore();
        mitt.emit('model-changed', {
          model: 'QualitySetting',
          action: 'updated',
          record_id: Number(record?.id || 1),
          record_data: record || { ...this.policyForm },
          _local: true,
        });
        this.triggerSummarySnackbar(this.$t('qc_policy_saved'), this.$t('qm_tab_policy'), 'success');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.savingPolicy = false;
      }
    },
    async executeResetPolicy() {
      this.resettingPolicy = true;
      try {
        const saved = await this.qcStore.resetSettings();
        const record = saved?.quality_settings || saved?.quality_setting || saved?.settings || saved?.data || saved;
        this.syncPolicyFormFromStore();
        mitt.emit('model-changed', {
          model: 'QualitySetting',
          action: 'updated',
          record_id: Number(record?.id || 1),
          record_data: record || { ...this.policyForm },
          _local: true,
        });
        this.confirmResetDialog = false;
        this.triggerSummarySnackbar(this.$t('qc_reset_policy_defaults'), this.$t('qc_policy_saved'), 'warning');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e?.response?.data?.message || '', 'error');
      } finally {
        this.resettingPolicy = false;
      }
    },

    // -------------------------------------------------------------------------
    // Summary Snackbar (Rule 5)
    // -------------------------------------------------------------------------
    clearSnackbarTimer() {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },
    triggerSummarySnackbar(title, detail = '', color = 'success') {
      this.clearSnackbarTimer();
      this.summarySnackbar = { show: true, title, detail, color };
      this.snackbarProgress = 100;
      const duration = 6000;
      const interval = 50;
      const step = (interval / duration) * 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= step;
        if (this.snackbarProgress <= 0) {
          this.clearSnackbarTimer();
          this.summarySnackbar.show = false;
        }
      }, interval);
    },
  },
};
</script>

<style scoped>
.qm-card {
  border-radius: 20px !important;
  overflow: visible;
  position: relative;
  font-family: 'Inter', sans-serif;
}

.qm-hero {
  border-radius: inherit;
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
  min-height: 100px;
}

.qm-hero-inner {
  position: relative;
  z-index: 1;
  padding: 22px 26px;
  color: #fff;
}

.qm-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 0.16);
  flex-shrink: 0;
}

.qm-hero-title {
  font-size: 19px;
  font-weight: 800;
  letter-spacing: 0.3px;
}

.qm-hero-pill {
  display: inline-flex;
  align-items: center;
  padding: 6px 12px;
  border-radius: 9999px;
  background: rgba(255, 255, 255, 0.16);
  border: 1px solid rgba(255, 255, 255, 0.22);
  backdrop-filter: blur(6px);
  color: #fff;
  font-size: 12px;
  line-height: 1.2;
}

.qm-toolbar-card {
  background: rgba(var(--v-theme-surface), 0.72);
  backdrop-filter: blur(8px);
}

.qm-param-icon-box {
  width: 30px;
  height: 30px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.qm-code-chip {
  display: inline-block;
  font-size: 11px;
  padding: 1px 6px;
  border-radius: 6px;
  background: rgba(14, 116, 144, 0.1);
  color: #0E7490;
  font-weight: 600;
}

.v-theme--dark .qm-code-chip {
  background: rgba(6, 182, 212, 0.16);
  color: #22D3EE;
}

.qm-order-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 24px;
  height: 22px;
  padding: 0 5px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(14, 116, 144, 0.1);
  color: #0E7490;
}

.v-theme--dark .qm-order-badge {
  background: rgba(6, 182, 212, 0.16);
  color: #22D3EE;
}

.qm-reorder-btn {
  opacity: 0.35;
  transition: opacity 0.15s ease;
}

.qm-order-cell:hover .qm-reorder-btn {
  opacity: 1;
}

.qm-subpanel {
  background: rgba(14, 116, 144, 0.04);
  border: 1px solid rgba(14, 116, 144, 0.18);
}

.v-theme--dark .qm-subpanel {
  background: rgba(6, 182, 212, 0.06);
  border-color: rgba(6, 182, 212, 0.22);
}

.qm-option-row {
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), 0.14) !important;
}

.qm-color-dot {
  width: 12px;
  height: 12px;
  border-radius: 9999px;
  display: inline-block;
  flex-shrink: 0;
}

/* Toggle cards (exact ProductionCategoryManagement UX) */
.ccm-toggle-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 10px 14px;
  border-radius: 12px;
  border: 1.5px solid rgba(var(--v-border-color), 0.12);
  cursor: pointer;
  transition: all 0.2s ease;
  background: transparent;
}

.ccm-toggle-card:hover {
  border-color: rgba(var(--v-border-color), 0.28);
}

.ccm-toggle-active {
  border-color: var(--toggle-color) !important;
  background: color-mix(in srgb, var(--toggle-color) 6%, transparent);
}

.ccm-toggle-left {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.ccm-toggle-icon-wrap {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: background 0.2s ease;
}

.ccm-toggle-label {
  font-size: 13px;
  font-weight: 600;
  line-height: 1.3;
}

/* Template Grouped Parameter Picker */
.qm-picker-group {
  border-color: rgba(var(--v-border-color), 0.14) !important;
  background: rgb(var(--v-theme-surface));
}

.qm-picker-group-header {
  background: rgba(14, 116, 144, 0.06);
  border-bottom: 1px solid rgba(var(--v-border-color), 0.1);
}

.v-theme--dark .qm-picker-group-header {
  background: rgba(6, 182, 212, 0.09);
}

.qm-picker-item {
  border: 1px solid rgba(var(--v-border-color), 0.1);
  transition: all 0.16s ease;
}

.qm-picker-item:hover {
  border-color: rgba(14, 116, 144, 0.35);
  background: rgba(14, 116, 144, 0.04);
}

.qm-picker-item-selected {
  border-color: #0E7490 !important;
  background: rgba(14, 116, 144, 0.08) !important;
}

.v-theme--dark .qm-picker-item-selected {
  border-color: #22D3EE !important;
  background: rgba(6, 182, 212, 0.14) !important;
}

/* Policy Section Cards */
.qm-policy-card {
  border-color: rgba(14, 116, 144, 0.22) !important;
  background: rgb(var(--v-theme-surface));
  overflow: hidden;
}

.qm-policy-card-header {
  padding: 16px 20px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.1);
  background: rgba(14, 116, 144, 0.04);
}

.v-theme--dark .qm-policy-card-header {
  background: rgba(6, 182, 212, 0.06);
}

.qm-policy-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.qm-skel-toggle-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 10px 14px;
  border-radius: 12px;
  border: 1.5px solid rgba(var(--v-border-color), 0.12);
  background: transparent;
  min-height: 56px;
  pointer-events: none;
}

.qm-policy-footer {
  border-color: rgba(14, 116, 144, 0.24) !important;
  background: rgba(14, 116, 144, 0.04);
}

.v-theme--dark .qm-policy-footer {
  background: rgba(6, 182, 212, 0.07);
}

.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
