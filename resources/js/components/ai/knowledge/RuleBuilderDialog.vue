<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 920"
    :width="isCompactViewport ? '100%' : '95vw'"
    scrollable
    persistent
    :z-index="2650"
    @update:model-value="onDialogToggle"
  >
    <v-card
      class="ai-dialog-surface ai-bk-dialog d-flex flex-column overflow-hidden"
      :class="[
        isDark ? 'v-theme--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0' : 'rounded-xl',
      ]"
      elevation="12"
    >
      <!-- Hero Header -->
      <div class="ai-dialog-header ai-bk-dialog-hero d-flex align-center justify-space-between ga-3 flex-shrink-0">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="ai-bk-dialog-icon flex-shrink-0">
            <v-icon size="21" color="white">
              {{ mode === 'branch' ? 'mdi-source-branch-plus' : (mode === 'edit' ? 'mdi-book-edit-outline' : 'mdi-book-plus-outline') }}
            </v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ dialogTitle }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.86;">
              {{ form.code || $t('ai_bk_field_code_hint') }}
              <span v-if="targetVersionNumber"> · v{{ targetVersionNumber }}</span>
            </div>
          </div>
        </div>

        <v-btn
          icon="mdi-close"
          size="small"
          variant="text"
          color="white"
          :disabled="bkStore.saving"
          :aria-label="$t('close')"
          @click="closeDialog"
        />
      </div>

      <!-- Step Navigation Strip -->
      <div class="ai-bk-step-strip px-4 py-2 border-b d-flex align-center ga-2 overflow-x-auto flex-shrink-0">
        <v-chip
          v-for="s in steps"
          :key="s.num"
          size="small"
          :color="activeStep === s.num ? '#42A5F5' : undefined"
          :variant="activeStep === s.num ? 'flat' : 'tonal'"
          :class="activeStep === s.num ? 'text-white font-weight-bold' : 'font-weight-medium'"
          class="flex-shrink-0 cursor-pointer"
          @click="activeStep = s.num"
        >
          <span class="ai-bk-step-badge me-2">{{ s.num }}</span>
          <span>{{ s.label }}</span>
        </v-chip>
      </div>

      <!-- Scrollable Body -->
      <v-card-text class="ai-dialog-body ai-scroll-pane pa-4 pa-sm-5">
        <v-alert
          v-if="validationError"
          type="error"
          variant="tonal"
          density="compact"
          rounded="lg"
          closable
          class="mb-4 text-caption"
          @click:close="validationError = ''"
        >
          {{ validationError }}
        </v-alert>

        <!-- STEP 1: Identity & Multilingual Names -->
        <div v-show="activeStep === 1" class="ai-bk-step-card pa-4 rounded-xl">
          <div class="d-flex align-center ga-2 mb-3">
            <div class="ai-bk-step-num">1</div>
            <span class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
              {{ $t('ai_bk_step_identity') }}
            </span>
          </div>

          <v-row dense style="row-gap: 10px;">
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.code"
                :label="$t('ai_bk_field_code')"
                :hint="$t('ai_bk_field_code_hint')"
                persistent-hint
                :disabled="mode !== 'create'"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                prepend-inner-icon="mdi-identifier"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="form.category"
                :items="categoryOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_field_category')"
                :disabled="mode === 'branch'"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
                prepend-inner-icon="mdi-shape-outline"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="form.scope"
                :items="scopeOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_field_scope')"
                :disabled="mode === 'branch'"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
                prepend-inner-icon="mdi-domain"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="form.rule_type"
                :items="ruleTypeOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_field_rule_type')"
                :disabled="mode === 'branch'"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
                prepend-inner-icon="mdi-function-variant"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_fr"
                :label="`${$t('ai_bk_name_fr')} *`"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_en"
                :label="`${$t('ai_bk_name_en')} *`"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_es"
                :label="`${$t('ai_bk_name_es')} *`"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_ar"
                dir="rtl"
                :label="$t('ai_bk_name_ar')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-textarea
                v-model="form.description_fr"
                :label="$t('ai_bk_desc_fr')"
                rows="2"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-textarea
                v-model="form.description_en"
                :label="$t('ai_bk_desc_en')"
                rows="2"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-textarea
                v-model="form.description_es"
                :label="$t('ai_bk_desc_es')"
                rows="2"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12">
              <v-text-field
                v-model="form.change_reason"
                :label="$t('ai_bk_change_reason')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                class="ai-input-outlined"
                hide-details="auto"
                prepend-inner-icon="mdi-comment-text-outline"
              />
            </v-col>
          </v-row>
        </div>

        <!-- STEP 2: Multilingual Aliases & Search Keywords -->
        <div v-show="activeStep === 2" class="ai-bk-step-card pa-4 rounded-xl">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <div class="ai-bk-step-num">2</div>
              <div>
                <div class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
                  {{ $t('ai_bk_aliases_section') }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ $t('ai_bk_aliases_hint') }}
                </div>
              </div>
            </div>

            <v-btn
              size="small"
              variant="tonal"
              color="#42A5F5"
              rounded="pill"
              class="text-none font-weight-bold"
              prepend-icon="mdi-plus"
              @click="addAliasRow"
            >
              {{ $t('ai_bk_add_alias') }}
            </v-btn>
          </div>

          <div class="d-flex flex-column ga-2 mb-4">
            <div
              v-for="(row, idx) in form.aliases"
              :key="`alias-${idx}`"
              class="ai-bk-subrow pa-3 rounded-xl d-flex align-center flex-wrap ga-2"
            >
              <v-select
                v-model="row.locale"
                :items="aliasLocaleOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_alias_locale')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                style="flex: 0 0 155px; min-width: 135px;"
              />

              <v-text-field
                v-model="row.alias"
                dir="auto"
                :label="$t('ai_bk_alias_text')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                style="flex: 1 1 220px; min-width: 180px;"
              />

              <v-checkbox
                v-model="row.is_primary"
                :label="$t('ai_bk_alias_primary')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                class="flex-shrink-0"
              />

              <v-btn
                icon="mdi-delete-outline"
                size="small"
                variant="tonal"
                color="error"
                :aria-label="$t('remove')"
                @click="removeAliasRow(idx)"
              />
            </div>

            <div v-if="form.aliases.length === 0" class="text-caption text-medium-emphasis pa-3 text-center border rounded-xl">
              {{ $t('ai_bk_aliases_hint') }}
            </div>
          </div>

          <v-divider color="#42A5F5" class="my-3" />

          <v-combobox
            v-model="form.keywords"
            :label="$t('ai_bk_keywords')"
            :hint="$t('ai_bk_keywords_hint')"
            persistent-hint
            multiple
            chips
            closable-chips
            variant="outlined"
            density="compact"
            rounded
            color="#42A5F5"
            class="ai-input-outlined"
            prepend-inner-icon="mdi-tag-multiple-outline"
          >
            <template #chip="{ props: chipProps, item }">
              <v-chip v-bind="chipProps" color="#42A5F5" variant="tonal" size="small" class="font-weight-medium">
                {{ item.raw }}
              </v-chip>
            </template>
          </v-combobox>
        </div>

        <!-- STEP 3: Whitelisted Data Variables -->
        <div v-show="activeStep === 3" class="ai-bk-step-card pa-4 rounded-xl">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <div class="ai-bk-step-num">3</div>
              <span class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
                {{ $t('ai_bk_step_variables') }}
              </span>
            </div>

            <v-btn
              size="small"
              variant="flat"
              color="#42A5F5"
              rounded="pill"
              class="text-white text-none font-weight-bold"
              prepend-icon="mdi-plus"
              @click="addVariable"
            >
              {{ $t('ai_bk_add_variable') }}
            </v-btn>
          </div>

          <div class="d-flex flex-column ga-3">
            <div
              v-for="(v, vIdx) in form.variables"
              :key="`var-${vIdx}`"
              class="ai-bk-subrow pa-3 rounded-xl"
            >
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <div class="d-flex align-center ga-2 min-w-0">
                  <v-chip size="x-small" color="#42A5F5" variant="flat" class="text-white font-weight-bold">
                    #{{ vIdx + 1 }}
                  </v-chip>
                  <v-chip
                    v-if="sourceMeta(v.source_key)"
                    size="x-small"
                    :color="sourceMeta(v.source_key).has_permission ? 'success' : 'warning'"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    <v-icon start size="12">
                      {{ sourceMeta(v.source_key).has_permission ? 'mdi-shield-check-outline' : 'mdi-shield-alert-outline' }}
                    </v-icon>
                    {{ sourceMeta(v.source_key).has_permission ? $t('ai_bk_source_authorized') : $t('ai_bk_source_denied') }}
                  </v-chip>
                </div>

                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="error"
                  rounded="pill"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-delete-outline"
                  :disabled="form.variables.length <= 1"
                  @click="removeVariable(vIdx)"
                >
                  {{ $t('ai_bk_remove_variable') }}
                </v-btn>
              </div>

              <v-row dense style="row-gap: 8px;">
                <v-col cols="12" sm="6" md="3">
                  <v-text-field
                    v-model="v.name"
                    :label="`${$t('ai_bk_var_name')} *`"
                    placeholder="hgt_weight"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                  />
                </v-col>

                <v-col cols="12" sm="6" md="4">
                  <v-select
                    v-model="v.source_key"
                    :items="sourceOptions"
                    item-title="title"
                    item-value="value"
                    :label="`${$t('ai_bk_var_source')} *`"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                    @update:model-value="onVariableSourceChange(v)"
                  />
                </v-col>

                <v-col cols="5" sm="4" md="2">
                  <v-select
                    v-model="v.aggregate"
                    :items="aggregateOptionsForSource(v.source_key)"
                    item-title="title"
                    item-value="value"
                    :label="`${$t('ai_bk_var_aggregate')} *`"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                    @update:model-value="onVariableAggregateChange(v)"
                  />
                </v-col>

                <v-col cols="7" sm="8" md="3">
                  <v-select
                    v-model="v.field"
                    :items="fieldOptionsForVariable(v)"
                    :label="`${$t('ai_bk_var_field')} *`"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                  />
                </v-col>
              </v-row>

              <!-- Variable Structured Filters -->
              <div class="mt-3 pt-2 border-t">
                <div class="d-flex align-center justify-space-between mb-2">
                  <span class="text-caption font-weight-bold text-medium-emphasis">
                    {{ $t('ai_bk_var_filters') }}
                  </span>
                  <v-btn
                    size="x-small"
                    variant="tonal"
                    color="#42A5F5"
                    rounded="pill"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-filter-plus-outline"
                    @click="addVariableFilter(v)"
                  >
                    {{ $t('ai_bk_add_filter') }}
                  </v-btn>
                </div>

                <div v-if="v.filters && v.filters.length" class="d-flex flex-column ga-2">
                  <div
                    v-for="(flt, fIdx) in v.filters"
                    :key="`flt-${vIdx}-${fIdx}`"
                    class="d-flex align-center flex-wrap ga-2"
                  >
                    <v-select
                      v-model="flt.field"
                      :items="filterFieldOptionsForSource(v.source_key)"
                      :label="$t('ai_bk_var_field')"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#42A5F5"
                      hide-details
                      style="flex: 1 1 170px; min-width: 145px;"
                    />

                    <v-select
                      v-model="flt.op"
                      :items="filterOperatorOptions"
                      item-title="title"
                      item-value="value"
                      :label="$t('ai_bk_ast_operator')"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#42A5F5"
                      hide-details
                      style="flex: 0 1 190px; min-width: 150px;"
                    />

                    <v-text-field
                      v-if="!isNullFilterOp(flt.op)"
                      v-model="flt.valueText"
                      :label="isArrayFilterOp(flt.op) ? 'val1, val2' : $t('value')"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#42A5F5"
                      hide-details
                      style="flex: 1 1 160px; min-width: 130px;"
                    />

                    <v-btn
                      icon="mdi-close"
                      size="x-small"
                      variant="tonal"
                      color="error"
                      :aria-label="$t('remove')"
                      @click="v.filters.splice(fIdx, 1)"
                    />
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- STEP 4: Structured Formula AST Builder -->
        <div v-show="activeStep === 4" class="ai-bk-step-card pa-4 rounded-xl">
          <div class="d-flex align-center ga-2 mb-3">
            <div class="ai-bk-step-num">4</div>
            <span class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
              {{ $t('ai_bk_step_formula') }}
            </span>
          </div>

          <v-select
            v-model="astBuilder.pattern"
            :items="astPatternOptions"
            item-title="title"
            item-value="value"
            :label="$t('ai_bk_ast_pattern')"
            variant="outlined"
            density="compact"
            rounded
            color="#42A5F5"
            hide-details="auto"
            class="mb-3"
            @update:model-value="syncAstFromPattern"
          />

          <!-- Pattern: (A / B) * 100 -->
          <v-row v-if="astBuilder.pattern === 'ratio_pct'" dense style="row-gap: 8px;" class="mb-3">
            <v-col cols="12" sm="6">
              <v-select
                v-model="astBuilder.varA"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_numerator')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
            <v-col cols="12" sm="6">
              <v-select
                v-model="astBuilder.varB"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_denominator')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
          </v-row>

          <!-- Pattern: ((A + B) / C) * 100 or ((A - B) / C) * 100 -->
          <v-row
            v-else-if="astBuilder.pattern === 'sum_ratio_pct' || astBuilder.pattern === 'diff_ratio_pct'"
            dense
            style="row-gap: 8px;"
            class="mb-3"
          >
            <v-col cols="12" sm="4">
              <v-select
                v-model="astBuilder.varA"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_left')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-select
                v-model="astBuilder.varB"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_right')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-select
                v-model="astBuilder.varC"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_denominator')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
          </v-row>

          <!-- Pattern: Binary (A op B) -->
          <v-row v-else-if="astBuilder.pattern === 'binary'" dense style="row-gap: 8px;" class="mb-3">
            <v-col cols="12" sm="4">
              <v-select
                v-model="astBuilder.varA"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_left')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-select
                v-model="astBuilder.binaryOp"
                :items="binaryOpOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_ast_operator')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-select
                v-model="astBuilder.varB"
                :items="variableNameOptions"
                :label="$t('ai_bk_ast_right')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
          </v-row>

          <!-- Pattern: Single Variable -->
          <v-row v-else-if="astBuilder.pattern === 'single_var'" dense style="row-gap: 8px;" class="mb-3">
            <v-col cols="12" sm="6">
              <v-select
                v-model="astBuilder.varA"
                :items="variableNameOptions"
                :label="$t('ai_bk_var_name')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                @update:model-value="syncAstFromPattern"
              />
            </v-col>
          </v-row>

          <!-- Pattern: Custom Restricted AST (Visual Recursive Editor + JSON) -->
          <div v-else class="mb-3 d-flex flex-column ga-3">
            <div class="ai-bk-subrow pa-3 rounded-xl">
              <AstNodeEditor
                :node="form.formula_ast"
                :variables="variableNameOptions"
                :depth="1"
                @update:node="onVisualAstUpdate"
              />
            </div>

            <v-textarea
              v-model="astBuilder.customJson"
              :label="$t('ai_bk_ast_json_label')"
              rows="5"
              auto-grow
              variant="outlined"
              density="compact"
              rounded
              color="#42A5F5"
              class="ai-bk-mono"
              hide-details="auto"
              @update:model-value="onCustomJsonInput"
            />
            <div v-if="astBuilder.jsonError" class="text-caption text-error mt-1">
              {{ astBuilder.jsonError }}
            </div>
          </div>

          <!-- Live Human-Readable Formula Preview Box -->
          <div class="ai-bk-formula-preview pa-3 rounded-xl mb-4">
            <div class="d-flex align-center ga-2 mb-1">
              <v-icon size="16" color="#42A5F5">mdi-function-variant</v-icon>
              <span class="text-caption font-weight-bold" style="color: #42A5F5;">
                {{ $t('ai_bk_formula_preview') }}
              </span>
            </div>
            <code class="ai-bk-formula-code">{{ computedFormulaPreview }}</code>
          </div>

          <v-row dense style="row-gap: 8px;">
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="form.formula_human_fr"
                :label="$t('ai_bk_formula_human_fr')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="form.formula_human_en"
                :label="$t('ai_bk_formula_human_en')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="form.formula_human_es"
                :label="$t('ai_bk_formula_human_es')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>
          </v-row>
        </div>

        <!-- STEP 5: Units, Rounding, Policies & Effective Window -->
        <div v-show="activeStep === 5" class="ai-bk-step-card pa-4 rounded-xl">
          <div class="d-flex align-center ga-2 mb-3">
            <div class="ai-bk-step-num">5</div>
            <span class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
              {{ $t('ai_bk_step_policies') }}
            </span>
          </div>

          <v-row dense style="row-gap: 10px;">
            <v-col cols="12" sm="4">
              <v-select
                v-model="form.unit"
                :items="unitOptions"
                :label="$t('ai_bk_field_unit')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-select
                v-model.number="form.precision"
                :items="[0, 1, 2, 3, 4, 5, 6]"
                :label="$t('ai_bk_field_precision')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-select
                v-model="form.rounding_mode"
                :items="roundingOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_field_rounding_mode')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="form.zero_denominator_policy"
                :items="zeroDenomOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_field_zero_denom_policy')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="form.null_policy"
                :items="nullPolicyOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_field_null_policy')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12">
              <v-select
                v-model="form.allowed_filters"
                :items="runtimeFilterOptions"
                :label="$t('ai_bk_allowed_filters')"
                multiple
                chips
                closable-chips
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              >
                <template #chip="{ props: chipProps, item }">
                  <v-chip v-bind="chipProps" color="#42A5F5" variant="tonal" size="small" class="font-weight-medium">
                    {{ item.raw }}
                  </v-chip>
                </template>
              </v-select>
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.effective_from"
                type="date"
                :label="$t('ai_bk_effective_from')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.effective_to"
                type="date"
                :label="$t('ai_bk_effective_to')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>
          </v-row>
        </div>
      </v-card-text>

      <!-- Footer -->
      <v-divider color="#42A5F5" />
      <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex align-center justify-space-between flex-wrap ga-2 flex-shrink-0">
        <div class="d-flex align-center ga-2">
          <v-btn
            v-if="activeStep > 1"
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="text-none font-weight-bold"
            prepend-icon="mdi-arrow-left"
            @click="activeStep--"
          >
            {{ $t('previous') }}
          </v-btn>
          <v-btn
            v-if="activeStep < 5"
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="text-none font-weight-bold"
            append-icon="mdi-arrow-right"
            @click="activeStep++"
          >
            {{ $t('next') }}
          </v-btn>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            class="text-none font-weight-bold px-3"
            :disabled="bkStore.saving"
            @click="closeDialog"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            size="small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            class="text-white text-none font-weight-bold px-4"
            :loading="bkStore.saving"
            prepend-icon="mdi-content-save-outline"
            @click="submitForm"
          >
            {{ $t('ai_bk_save_draft') }}
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, reactive, computed, watch, defineComponent, h, resolveComponent } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge';

const AstNodeEditor = defineComponent({
  name: 'AstNodeEditor',
  props: {
    node: { type: Object, required: true },
    variables: { type: Array, default: () => [] },
    depth: { type: Number, default: 1 },
  },
  emits: ['update:node'],
  setup(props, { emit }) {
    const { t } = useI18n();
    const VSelect = resolveComponent('v-select');
    const VTextField = resolveComponent('v-text-field');

    const nodeTypes = ['percentage', 'binary', 'if', 'round', 'variable', 'constant'];
    const binaryOps = ['ADD', 'SUB', 'MUL', 'DIV'];
    const comparators = ['EQ', 'NEQ', 'GT', 'GTE', 'LT', 'LTE'];
    const roundModes = ['half_up', 'half_down', 'ceil', 'floor', 'truncate'];

    function defaultNodeForType(type) {
      const firstVar = props.variables?.[0] || 'var_1';
      switch (type) {
        case 'constant':
          return { type: 'constant', value: 0 };
        case 'variable':
          return { type: 'variable', name: firstVar };
        case 'binary':
          return {
            type: 'binary',
            op: 'ADD',
            left: { type: 'variable', name: firstVar },
            right: { type: 'constant', value: 0 },
          };
        case 'percentage':
          return {
            type: 'percentage',
            numerator: { type: 'variable', name: firstVar },
            denominator: { type: 'variable', name: props.variables?.[1] || firstVar },
          };
        case 'if':
          return {
            type: 'if',
            condition: {
              left: { type: 'variable', name: firstVar },
              op: 'GT',
              right: { type: 'constant', value: 0 },
            },
            then: { type: 'variable', name: firstVar },
            else: { type: 'constant', value: 0 },
          };
        case 'round':
          return {
            type: 'round',
            value: { type: 'variable', name: firstVar },
            precision: 2,
            mode: 'half_up',
          };
        default:
          return { type: 'variable', name: firstVar };
      }
    }

    function updateField(patch) {
      emit('update:node', { ...(props.node || {}), ...patch });
    }

    function renderChild(label, childNode, onUpdate) {
      return h('div', { class: 'ps-3 mt-2 border-s', style: 'border-color: rgba(66, 165, 245, 0.35) !important;' }, [
        h('div', { class: 'text-caption font-weight-bold mb-1', style: 'color: #42A5F5;' }, label),
        h(AstNodeEditor, {
          node: childNode || defaultNodeForType('variable'),
          variables: props.variables,
          depth: props.depth + 1,
          'onUpdate:node': onUpdate,
        }),
      ]);
    }

    return () => {
      const n = props.node || defaultNodeForType('variable');
      const controls = [
        h(VSelect, {
          modelValue: n.type,
          items: nodeTypes,
          label: t('type'),
          variant: 'outlined',
          density: 'compact',
          rounded: true,
          color: '#42A5F5',
          hideDetails: true,
          style: 'min-width: 140px; max-width: 175px;',
          'onUpdate:modelValue': (nextType) => emit('update:node', defaultNodeForType(nextType)),
        }),
      ];

      if (n.type === 'variable') {
        controls.push(
          h(VSelect, {
            modelValue: n.name,
            items: props.variables,
            label: t('ai_bk_var_name'),
            variant: 'outlined',
            density: 'compact',
            rounded: true,
            color: '#42A5F5',
            hideDetails: true,
            style: 'min-width: 165px; flex: 1 1 165px;',
            'onUpdate:modelValue': (val) => updateField({ name: val }),
          })
        );
      } else if (n.type === 'constant') {
        controls.push(
          h(VTextField, {
            modelValue: n.value,
            type: 'number',
            step: 'any',
            label: t('value'),
            variant: 'outlined',
            density: 'compact',
            rounded: true,
            color: '#42A5F5',
            hideDetails: true,
            style: 'min-width: 140px; max-width: 180px;',
            'onUpdate:modelValue': (val) => updateField({ value: Number(val || 0) }),
          })
        );
      } else if (n.type === 'binary') {
        controls.push(
          h(VSelect, {
            modelValue: n.op,
            items: binaryOps,
            label: t('ai_bk_ast_operator'),
            variant: 'outlined',
            density: 'compact',
            rounded: true,
            color: '#42A5F5',
            hideDetails: true,
            style: 'min-width: 120px; max-width: 145px;',
            'onUpdate:modelValue': (val) => updateField({ op: val }),
          })
        );
      } else if (n.type === 'round') {
        controls.push(
          h(VSelect, {
            modelValue: n.precision ?? 2,
            items: [0, 1, 2, 3, 4, 5, 6],
            label: t('ai_bk_field_precision'),
            variant: 'outlined',
            density: 'compact',
            rounded: true,
            color: '#42A5F5',
            hideDetails: true,
            style: 'min-width: 110px; max-width: 130px;',
            'onUpdate:modelValue': (val) => updateField({ precision: Number(val) }),
          }),
          h(VSelect, {
            modelValue: n.mode || 'half_up',
            items: roundModes,
            label: t('ai_bk_field_rounding_mode'),
            variant: 'outlined',
            density: 'compact',
            rounded: true,
            color: '#42A5F5',
            hideDetails: true,
            style: 'min-width: 135px; max-width: 165px;',
            'onUpdate:modelValue': (val) => updateField({ mode: val }),
          })
        );
      } else if (n.type === 'if') {
        controls.push(
          h(VSelect, {
            modelValue: n.condition?.op || 'GT',
            items: comparators,
            label: t('ai_bk_ast_operator'),
            variant: 'outlined',
            density: 'compact',
            rounded: true,
            color: '#42A5F5',
            hideDetails: true,
            style: 'min-width: 120px; max-width: 145px;',
            'onUpdate:modelValue': (val) => updateField({ condition: { ...(n.condition || {}), op: val } }),
          })
        );
      }

      const children = [];
      if (props.depth < 6) {
        if (n.type === 'binary') {
          children.push(
            renderChild(t('ai_bk_ast_left'), n.left, (v) => updateField({ left: v })),
            renderChild(t('ai_bk_ast_right'), n.right, (v) => updateField({ right: v }))
          );
        } else if (n.type === 'percentage') {
          children.push(
            renderChild(t('ai_bk_ast_numerator'), n.numerator, (v) => updateField({ numerator: v })),
            renderChild(t('ai_bk_ast_denominator'), n.denominator, (v) => updateField({ denominator: v }))
          );
        } else if (n.type === 'round') {
          children.push(
            renderChild(t('value'), n.value, (v) => updateField({ value: v }))
          );
        } else if (n.type === 'if') {
          children.push(
            renderChild(`IF ${t('ai_bk_ast_left')}`, n.condition?.left, (v) => updateField({ condition: { ...(n.condition || {}), left: v } })),
            renderChild(`IF ${t('ai_bk_ast_right')}`, n.condition?.right, (v) => updateField({ condition: { ...(n.condition || {}), right: v } })),
            renderChild('THEN', n.then, (v) => updateField({ then: v })),
            renderChild('ELSE', n.else, (v) => updateField({ else: v }))
          );
        }
      }

      return h('div', { class: 'd-flex flex-column' }, [
        h('div', { class: 'd-flex align-center flex-wrap ga-2' }, controls),
        ...children,
      ]);
    };
  },
});

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  mode: { type: String, default: 'create' }, // 'create' | 'edit' | 'branch'
  rule: { type: Object, default: null },
  version: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'saved']);

const { t, locale } = useI18n();
const theme = useTheme();
const display = useDisplay();
const bkStore = useAiBusinessKnowledge();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);

const activeStep = ref(1);
const validationError = ref('');

const steps = computed(() => [
  { num: 1, label: t('ai_bk_step_identity') },
  { num: 2, label: t('ai_bk_step_aliases') },
  { num: 3, label: t('ai_bk_step_variables') },
  { num: 4, label: t('ai_bk_step_formula') },
  { num: 5, label: t('ai_bk_step_policies') },
]);

const dialogTitle = computed(() => {
  if (props.mode === 'edit') return t('ai_bk_builder_edit_title');
  if (props.mode === 'branch') return t('ai_bk_builder_branch_title');
  return t('ai_bk_builder_create_title');
});

const targetVersionNumber = computed(() => {
  if (props.mode === 'edit') return props.version?.version_number || null;
  if (props.mode === 'branch') return Number(props.rule?.latest_version_number || 1) + 1;
  return 1;
});

const categoryOptions = computed(() => [
  { title: t('ai_bk_cat_production_yield'), value: 'production_yield' },
  { title: t('ai_bk_cat_costing'), value: 'costing' },
  { title: t('ai_bk_cat_stock'), value: 'stock' },
  { title: t('ai_bk_cat_invoicing'), value: 'invoicing' },
  { title: t('ai_bk_cat_quality'), value: 'quality' },
  { title: t('ai_bk_cat_general'), value: 'general' },
]);

const scopeOptions = computed(() => [
  { title: t('ai_bk_scope_company'), value: 'company' },
  { title: t('ai_bk_scope_production'), value: 'production' },
  { title: t('ai_bk_scope_charges'), value: 'charges' },
  { title: t('ai_bk_scope_warehouse'), value: 'warehouse' },
  { title: t('ai_bk_scope_shipping'), value: 'shipping' },
]);

const ruleTypeOptions = computed(() => [
  { title: t('ai_bk_type_formula'), value: 'formula' },
  { title: t('ai_bk_type_threshold'), value: 'threshold' },
  { title: t('ai_bk_type_classification'), value: 'classification' },
]);

const aliasLocaleOptions = computed(() => [
  { title: t('ai_bk_locale_fr'), value: 'fr' },
  { title: t('ai_bk_locale_en'), value: 'en' },
  { title: t('ai_bk_locale_es'), value: 'es' },
  { title: t('ai_bk_locale_ar'), value: 'ar' },
  { title: t('ai_bk_locale_darija'), value: 'darija' },
  { title: t('ai_bk_locale_any'), value: 'any' },
]);

const unitOptions = ['%', 'kg', 'MAD', 'count', 'ratio', 'days', 'boxes'];

const roundingOptions = computed(() => [
  { title: t('ai_bk_round_half_up'), value: 'half_up' },
  { title: t('ai_bk_round_half_down'), value: 'half_down' },
  { title: t('ai_bk_round_ceil'), value: 'ceil' },
  { title: t('ai_bk_round_floor'), value: 'floor' },
  { title: t('ai_bk_round_truncate'), value: 'truncate' },
]);

const zeroDenomOptions = computed(() => [
  { title: t('ai_bk_zero_cannot_calculate'), value: 'cannot_calculate' },
  { title: t('ai_bk_zero_return_zero'), value: 'return_zero' },
  { title: t('ai_bk_zero_return_null'), value: 'return_null' },
]);

const nullPolicyOptions = computed(() => [
  { title: t('ai_bk_null_explicit_warning'), value: 'explicit_warning' },
  { title: t('ai_bk_null_treat_as_zero'), value: 'treat_as_zero' },
  { title: t('ai_bk_null_missing_refuses'), value: 'missing_refuses' },
  { title: t('ai_bk_null_exclude'), value: 'exclude' },
]);

const astPatternOptions = computed(() => [
  { title: t('ai_bk_ast_pattern_ratio_pct'), value: 'ratio_pct' },
  { title: t('ai_bk_ast_pattern_sum_ratio_pct'), value: 'sum_ratio_pct' },
  { title: t('ai_bk_ast_pattern_diff_ratio_pct'), value: 'diff_ratio_pct' },
  { title: t('ai_bk_ast_pattern_binary'), value: 'binary' },
  { title: t('ai_bk_ast_pattern_single_var'), value: 'single_var' },
  { title: t('ai_bk_ast_pattern_custom_json'), value: 'custom_json' },
]);

const binaryOpOptions = computed(() => [
  { title: t('ai_bk_ast_op_ADD'), value: 'ADD' },
  { title: t('ai_bk_ast_op_SUB'), value: 'SUB' },
  { title: t('ai_bk_ast_op_MUL'), value: 'MUL' },
  { title: t('ai_bk_ast_op_DIV'), value: 'DIV' },
]);

const filterOperatorOptions = computed(() => [
  { title: t('ai_bk_op_eq'), value: '=' },
  { title: t('ai_bk_op_neq'), value: '!=' },
  { title: t('ai_bk_op_eq_ci'), value: 'eq_ci' },
  { title: t('ai_bk_op_contains_ci'), value: 'contains_ci' },
  { title: t('ai_bk_op_in'), value: 'in' },
  { title: t('ai_bk_op_not_in'), value: 'not_in' },
  { title: t('ai_bk_op_is_null'), value: 'is_null' },
  { title: t('ai_bk_op_is_not_null'), value: 'is_not_null' },
]);

const sourcesList = computed(() => bkStore.sourceCatalog?.sources || []);
const runtimeFilterOptions = computed(() =>
  bkStore.sourceCatalog?.runtime_filters?.length
    ? bkStore.sourceCatalog.runtime_filters
    : ['date_from', 'date_to', 'fish_type_id', 'guano_type_id', 'fish_process_type_id', 'supplier_id', 'client_id', 'warehouse_id']
);

const sourceOptions = computed(() => {
  const lang = String(locale.value || 'en').slice(0, 2);
  return sourcesList.value.map((s) => ({
    title: s[`label_${lang}`] || s.label_en || s.source_key,
    value: s.source_key,
  }));
});

const form = reactive({
  code: '',
  category: 'production_yield',
  scope: 'production',
  rule_type: 'formula',
  name_fr: '',
  name_en: '',
  name_es: '',
  name_ar: '',
  description_fr: '',
  description_en: '',
  description_es: '',
  change_reason: '',
  aliases: [],
  keywords: [],
  variables: [],
  formula_ast: null,
  formula_human_fr: '',
  formula_human_en: '',
  formula_human_es: '',
  allowed_filters: ['date_from', 'date_to'],
  unit: '%',
  precision: 2,
  rounding_mode: 'half_up',
  zero_denominator_policy: 'cannot_calculate',
  null_policy: 'explicit_warning',
  effective_from: '',
  effective_to: '',
});

const astBuilder = reactive({
  pattern: 'ratio_pct',
  varA: '',
  varB: '',
  varC: '',
  binaryOp: 'ADD',
  customJson: '',
  jsonError: '',
});

const variableNameOptions = computed(() =>
  form.variables.map((v) => String(v.name || '').trim()).filter(Boolean)
);

function sourceMeta(sourceKey) {
  return sourcesList.value.find((s) => s.source_key === sourceKey) || null;
}

function aggregateOptionsForSource(sourceKey) {
  const meta = sourceMeta(sourceKey);
  const aggs = meta?.allowed_aggregates?.length ? meta.allowed_aggregates : ['SUM', 'AVG', 'COUNT'];
  return aggs.map((a) => ({ title: t(`ai_bk_agg_${a}`), value: a }));
}

function fieldOptionsForVariable(variable) {
  const meta = sourceMeta(variable?.source_key);
  if (!meta) return ['weight', 'total_price', 'nbr_box', 'id'];
  if (String(variable?.aggregate || 'SUM').toUpperCase() === 'COUNT') {
    return meta.all_aggregate_fields || [...(meta.numeric_fields || []), ...(meta.count_only_fields || [])];
  }
  return meta.numeric_fields || [];
}

function filterFieldOptionsForSource(sourceKey) {
  return sourceMeta(sourceKey)?.allowed_filter_fields || [];
}

function onVariableSourceChange(v) {
  const aggs = aggregateOptionsForSource(v.source_key).map((o) => o.value);
  if (!aggs.includes(v.aggregate)) {
    v.aggregate = aggs[0] || 'SUM';
  }
  const fields = fieldOptionsForVariable(v);
  if (!fields.includes(v.field)) {
    v.field = fields[0] || '';
  }
  const allowedFilterFields = filterFieldOptionsForSource(v.source_key);
  v.filters = (v.filters || []).filter((f) => allowedFilterFields.includes(f.field));
}

function onVariableAggregateChange(v) {
  const fields = fieldOptionsForVariable(v);
  if (!fields.includes(v.field)) {
    v.field = fields[0] || '';
  }
}

function isNullFilterOp(op) {
  return op === 'is_null' || op === 'is_not_null';
}

function isArrayFilterOp(op) {
  return op === 'in' || op === 'not_in';
}

function addAliasRow() {
  form.aliases.push({ locale: 'fr', alias: '', is_primary: false });
}

function removeAliasRow(idx) {
  form.aliases.splice(idx, 1);
}

function makeDefaultVariable(idx = 1) {
  const firstSource = sourcesList.value[0]?.source_key || 'production_details';
  const firstField = sourcesList.value[0]?.numeric_fields?.[0] || 'weight';
  return {
    name: `var_${idx}`,
    source_key: firstSource,
    aggregate: 'SUM',
    field: firstField,
    filters: [],
  };
}

function addVariable() {
  form.variables.push(makeDefaultVariable(form.variables.length + 1));
  ensureAstVarDefaults();
}

function removeVariable(idx) {
  if (form.variables.length <= 1) return;
  form.variables.splice(idx, 1);
  ensureAstVarDefaults();
  syncAstFromPattern();
}

function addVariableFilter(v) {
  const fields = filterFieldOptionsForSource(v.source_key);
  v.filters.push({
    field: fields[0] || '',
    op: '=',
    valueText: '',
  });
}

function ensureAstVarDefaults() {
  const names = variableNameOptions.value;
  if (!names.length) return;
  if (!names.includes(astBuilder.varA)) astBuilder.varA = names[0];
  if (!names.includes(astBuilder.varB)) astBuilder.varB = names[1] || names[0];
  if (!names.includes(astBuilder.varC)) astBuilder.varC = names[2] || names[1] || names[0];
}

function buildAstFromPattern() {
  const a = astBuilder.varA || variableNameOptions.value[0] || 'var_1';
  const b = astBuilder.varB || variableNameOptions.value[1] || a;
  const c = astBuilder.varC || variableNameOptions.value[2] || b;

  if (astBuilder.pattern === 'ratio_pct') {
    return {
      type: 'percentage',
      numerator: { type: 'variable', name: a },
      denominator: { type: 'variable', name: b },
    };
  }
  if (astBuilder.pattern === 'sum_ratio_pct') {
    return {
      type: 'percentage',
      numerator: {
        type: 'binary',
        op: 'ADD',
        left: { type: 'variable', name: a },
        right: { type: 'variable', name: b },
      },
      denominator: { type: 'variable', name: c },
    };
  }
  if (astBuilder.pattern === 'diff_ratio_pct') {
    return {
      type: 'percentage',
      numerator: {
        type: 'binary',
        op: 'SUB',
        left: { type: 'variable', name: a },
        right: { type: 'variable', name: b },
      },
      denominator: { type: 'variable', name: c },
    };
  }
  if (astBuilder.pattern === 'binary') {
    return {
      type: 'binary',
      op: astBuilder.binaryOp || 'ADD',
      left: { type: 'variable', name: a },
      right: { type: 'variable', name: b },
    };
  }
  if (astBuilder.pattern === 'single_var') {
    return { type: 'variable', name: a };
  }
  return form.formula_ast || { type: 'variable', name: a };
}

function syncAstFromPattern() {
  ensureAstVarDefaults();
  if (astBuilder.pattern === 'custom_json') {
    if (!astBuilder.customJson && form.formula_ast) {
      astBuilder.customJson = JSON.stringify(form.formula_ast, null, 2);
    }
    return;
  }
  const ast = buildAstFromPattern();
  form.formula_ast = ast;
  astBuilder.customJson = JSON.stringify(ast, null, 2);
  astBuilder.jsonError = '';
}

function onVisualAstUpdate(nextAst) {
  form.formula_ast = nextAst;
  astBuilder.customJson = JSON.stringify(nextAst, null, 2);
  astBuilder.jsonError = '';
}

function onCustomJsonInput(raw) {
  try {
    const parsed = JSON.parse(String(raw || '{}'));
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
      astBuilder.jsonError = 'AST must be a JSON object.';
      return;
    }
    form.formula_ast = parsed;
    astBuilder.jsonError = '';
  } catch (e) {
    astBuilder.jsonError = e.message || 'Invalid JSON';
  }
}

function detectAstPattern(ast) {
  if (!ast || typeof ast !== 'object') return;
  if (ast.type === 'variable' && ast.name) {
    astBuilder.pattern = 'single_var';
    astBuilder.varA = ast.name;
    return;
  }
  if (
    ast.type === 'percentage'
    && ast.numerator?.type === 'variable'
    && ast.denominator?.type === 'variable'
  ) {
    astBuilder.pattern = 'ratio_pct';
    astBuilder.varA = ast.numerator.name;
    astBuilder.varB = ast.denominator.name;
    return;
  }
  if (
    ast.type === 'percentage'
    && ast.numerator?.type === 'binary'
    && (ast.numerator.op === 'ADD' || ast.numerator.op === 'SUB')
    && ast.numerator.left?.type === 'variable'
    && ast.numerator.right?.type === 'variable'
    && ast.denominator?.type === 'variable'
  ) {
    astBuilder.pattern = ast.numerator.op === 'ADD' ? 'sum_ratio_pct' : 'diff_ratio_pct';
    astBuilder.varA = ast.numerator.left.name;
    astBuilder.varB = ast.numerator.right.name;
    astBuilder.varC = ast.denominator.name;
    return;
  }
  if (ast.type === 'binary' && ast.left?.type === 'variable' && ast.right?.type === 'variable') {
    astBuilder.pattern = 'binary';
    astBuilder.binaryOp = ast.op || 'ADD';
    astBuilder.varA = ast.left.name;
    astBuilder.varB = ast.right.name;
    return;
  }
  astBuilder.pattern = 'custom_json';
}

function renderAstReadable(node) {
  if (!node || typeof node !== 'object') return '?';
  switch (node.type) {
    case 'constant':
      return String(node.value ?? 0);
    case 'variable':
      return node.name || '?';
    case 'binary': {
      const sym = { ADD: '+', SUB: '-', MUL: '*', DIV: '/' }[node.op] || node.op;
      return `(${renderAstReadable(node.left)} ${sym} ${renderAstReadable(node.right)})`;
    }
    case 'percentage':
      return `(${renderAstReadable(node.numerator)} / ${renderAstReadable(node.denominator)}) * 100`;
    case 'round':
      return `ROUND(${renderAstReadable(node.value)}, ${node.precision ?? form.precision})`;
    case 'if': {
      const c = node.condition || {};
      return `IF(${renderAstReadable(c.left)} ${c.op || ''} ${renderAstReadable(c.right)}, ${renderAstReadable(node.then)}, ${renderAstReadable(node.else)})`;
    }
    default:
      return JSON.stringify(node);
  }
}

const computedFormulaPreview = computed(() => renderAstReadable(form.formula_ast));

function initFromProps() {
  activeStep.value = 1;
  validationError.value = '';
  astBuilder.jsonError = '';

  const r = props.rule;
  const v = props.version;

  if (props.mode !== 'create' && r && v) {
    form.code = r.code || '';
    form.category = r.category || 'general';
    form.scope = r.scope || 'company';
    form.rule_type = r.rule_type || 'formula';
    form.name_fr = v.name_fr || '';
    form.name_en = v.name_en || '';
    form.name_es = v.name_es || '';
    form.name_ar = v.name_ar || '';
    form.description_fr = v.description_fr || '';
    form.description_en = v.description_en || '';
    form.description_es = v.description_es || '';
    form.change_reason = props.mode === 'branch' ? '' : (v.change_reason || '');
    form.keywords = Array.isArray(v.keywords) ? [...v.keywords] : [];
    form.aliases = Array.isArray(v.aliases)
      ? v.aliases.map((a) => ({ locale: a.locale || 'fr', alias: a.alias || '', is_primary: Boolean(a.is_primary) }))
      : [];
    form.variables = Array.isArray(v.variables) && v.variables.length
      ? v.variables.map((vr) => ({
          name: vr.name || '',
          source_key: vr.source_key || 'production_details',
          aggregate: vr.aggregate || 'SUM',
          field: vr.field || 'weight',
          filters: Array.isArray(vr.filters)
            ? vr.filters.map((f) => ({
                field: f.field || '',
                op: f.op || '=',
                valueText: Array.isArray(f.value) ? f.value.join(', ') : (f.value ?? '').toString(),
              }))
            : [],
        }))
      : [makeDefaultVariable(1)];
    form.formula_ast = v.formula_ast ? JSON.parse(JSON.stringify(v.formula_ast)) : buildAstFromPattern();
    form.formula_human_fr = v.formula_human_fr || '';
    form.formula_human_en = v.formula_human_en || '';
    form.formula_human_es = v.formula_human_es || '';
    form.allowed_filters = Array.isArray(v.allowed_filters) ? [...v.allowed_filters] : ['date_from', 'date_to'];
    form.unit = v.unit || '%';
    form.precision = Number.isFinite(Number(v.precision)) ? Number(v.precision) : 2;
    form.rounding_mode = v.rounding_mode || 'half_up';
    form.zero_denominator_policy = v.zero_denominator_policy || 'cannot_calculate';
    form.null_policy = v.null_policy || 'explicit_warning';
    form.effective_from = props.mode === 'branch' ? '' : (v.effective_from ? String(v.effective_from).slice(0, 10) : '');
    form.effective_to = props.mode === 'branch' ? '' : (v.effective_to ? String(v.effective_to).slice(0, 10) : '');

    astBuilder.customJson = JSON.stringify(form.formula_ast, null, 2);
    detectAstPattern(form.formula_ast);
    ensureAstVarDefaults();
  } else {
    form.code = '';
    form.category = 'production_yield';
    form.scope = 'production';
    form.rule_type = 'formula';
    form.name_fr = '';
    form.name_en = '';
    form.name_es = '';
    form.name_ar = '';
    form.description_fr = '';
    form.description_en = '';
    form.description_es = '';
    form.change_reason = '';
    form.keywords = [];
    form.aliases = [{ locale: 'fr', alias: '', is_primary: true }];
    form.variables = [
      { ...makeDefaultVariable(1), name: 'numerator_weight' },
      { ...makeDefaultVariable(2), name: 'denominator_weight' },
    ];
    form.formula_human_fr = '';
    form.formula_human_en = '';
    form.formula_human_es = '';
    form.allowed_filters = ['date_from', 'date_to'];
    form.unit = '%';
    form.precision = 2;
    form.rounding_mode = 'half_up';
    form.zero_denominator_policy = 'cannot_calculate';
    form.null_policy = 'explicit_warning';
    form.effective_from = '';
    form.effective_to = '';

    astBuilder.pattern = 'ratio_pct';
    astBuilder.varA = 'numerator_weight';
    astBuilder.varB = 'denominator_weight';
    astBuilder.varC = '';
    syncAstFromPattern();
  }
}

watch(
  () => props.modelValue,
  async (open) => {
    if (!open) return;
    if (!bkStore.sourcesLoaded) {
      await bkStore.fetchSources().catch(() => {});
    }
    initFromProps();
  },
  { immediate: true }
);

function serializeVariables() {
  return form.variables.map((v) => ({
    name: String(v.name || '').trim(),
    source_key: v.source_key,
    aggregate: v.aggregate,
    field: v.field,
    filters: (v.filters || [])
      .filter((f) => f.field && f.op)
      .map((f) => {
        if (isNullFilterOp(f.op)) {
          return { field: f.field, op: f.op, value: null };
        }
        if (isArrayFilterOp(f.op)) {
          const items = String(f.valueText || '')
            .split(',')
            .map((s) => s.trim())
            .filter(Boolean);
          return { field: f.field, op: f.op, value: items };
        }
        return { field: f.field, op: f.op, value: String(f.valueText ?? '').trim() };
      }),
  }));
}

async function submitForm() {
  validationError.value = '';
  if (astBuilder.pattern === 'custom_json' && astBuilder.jsonError) {
    validationError.value = astBuilder.jsonError;
    activeStep.value = 4;
    return;
  }

  const cleanAliases = form.aliases
    .map((a) => ({
      locale: a.locale || 'any',
      alias: String(a.alias || '').trim(),
      is_primary: Boolean(a.is_primary),
    }))
    .filter((a) => a.alias.length > 0);

  const payload = {
    code: String(form.code || '').trim(),
    category: form.category,
    scope: form.scope,
    rule_type: form.rule_type,
    name_fr: String(form.name_fr || '').trim(),
    name_en: String(form.name_en || '').trim(),
    name_es: String(form.name_es || '').trim(),
    name_ar: String(form.name_ar || '').trim() || null,
    description_fr: String(form.description_fr || '').trim() || null,
    description_en: String(form.description_en || '').trim() || null,
    description_es: String(form.description_es || '').trim() || null,
    change_reason: String(form.change_reason || '').trim() || null,
    keywords: (form.keywords || []).map((k) => String(k || '').trim()).filter(Boolean),
    aliases: cleanAliases,
    variables: serializeVariables(),
    formula_ast: form.formula_ast,
    formula_human_fr: String(form.formula_human_fr || '').trim() || null,
    formula_human_en: String(form.formula_human_en || '').trim() || null,
    formula_human_es: String(form.formula_human_es || '').trim() || null,
    allowed_filters: form.allowed_filters || [],
    unit: form.unit,
    precision: Number(form.precision),
    rounding_mode: form.rounding_mode,
    zero_denominator_policy: form.zero_denominator_policy,
    null_policy: form.null_policy,
    effective_from: form.effective_from || null,
    effective_to: form.effective_to || null,
  };

  try {
    let res;
    if (props.mode === 'edit' && props.version?.id) {
      res = await bkStore.updateDraftVersion(props.version.id, payload);
    } else if (props.mode === 'branch' && props.rule?.id) {
      res = await bkStore.branchVersion(props.rule.id, {
        ...payload,
        base_version_id: props.version?.id || null,
      });
    } else {
      res = await bkStore.createRule(payload);
    }
    emit('saved', res?.rule || res);
    emit('update:modelValue', false);
  } catch (err) {
    validationError.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

function closeDialog() {
  if (bkStore.saving) return;
  emit('update:modelValue', false);
}

function onDialogToggle(val) {
  if (!val) closeDialog();
}
</script>

<style scoped>
.ai-bk-dialog {
  max-height: 92dvh;
}

.ai-bk-dialog-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 14px 18px;
}

.ai-bk-dialog-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.18);
  border: 1px solid rgba(255, 255, 255, 0.28);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-bk-step-strip {
  background: var(--ai-surface, #FFFFFF);
  border-bottom-color: var(--ai-border, rgba(21, 101, 192, 0.14)) !important;
}

.v-theme--dark .ai-bk-step-strip {
  background: var(--ai-surface, #131B2E);
}

.ai-bk-step-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 17px;
  height: 17px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 800;
  background: rgba(255, 255, 255, 0.22);
}

.ai-bk-step-card {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.v-theme--dark .ai-bk-step-card {
  background: var(--ai-surface, #131B2E);
}

.ai-bk-step-num {
  width: 24px;
  height: 24px;
  border-radius: 8px;
  background: rgba(66, 165, 245, 0.14);
  color: #42A5F5;
  font-size: 12px;
  font-weight: 800;
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-bk-subrow {
  background: var(--ai-surface-subtle, #F8FAFC);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.v-theme--dark .ai-bk-subrow {
  background: var(--ai-surface-subtle, #1A243B);
}

.ai-bk-formula-preview {
  background: rgba(66, 165, 245, 0.08);
  border: 1px solid rgba(66, 165, 245, 0.25);
}

.ai-bk-formula-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.84rem;
  font-weight: 700;
  color: #1565C0;
  word-break: break-word;
}

.v-theme--dark .ai-bk-formula-code {
  color: #90CAF9;
}

.ai-bk-mono :deep(textarea) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.8rem;
}
</style>
