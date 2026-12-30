<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 1380"
    :width="isCompactViewport ? '100%' : '96vw'"
    scrollable
    persistent
    :z-index="2670"
    content-class="ai-img-extract-dialog-content"
    @update:model-value="handleDialogToggle"
  >
    <v-card
      class="ai-img-modal d-flex flex-column overflow-hidden elevation-12"
      :class="[
        isDark ? 'v-theme--dark ai-img-modal--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0 ai-img-modal--fullscreen' : 'rounded-xl',
      ]"
    >
      <!-- ═══════════ MODULE-THEMED HERO HEADER (CLAUDE.md exact gradients) ═══════════ -->
      <div
        class="ai-img-hero flex-shrink-0"
        :style="{ background: activeMeta.gradient }"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
            <div class="ai-img-hero-icon flex-shrink-0">
              <v-icon size="24" color="white">{{ activeMeta.icon }}</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center flex-wrap ga-2">
                <span class="ai-img-hero-title text-truncate">
                  {{ $t('ai_img_extract_dialog_title') }}
                </span>

                <v-chip
                  size="x-small"
                  color="white"
                  variant="flat"
                  class="font-weight-bold"
                  :style="{ color: moduleAccent }"
                >
                  <v-icon start size="12" :color="moduleAccent">{{ activeMeta.icon }}</v-icon>
                  {{ $t(activeMeta.labelKey) }}
                </v-chip>

                <v-chip
                  v-if="confidencePercent !== null"
                  size="x-small"
                  :color="confidenceChipColor"
                  variant="flat"
                  class="font-weight-bold text-white ai-tabular"
                >
                  <v-icon start size="12">mdi-target</v-icon>
                  {{ $t('ai_img_extract_confidence_badge', { pct: confidencePercent }) }}
                </v-chip>

                <v-chip
                  size="x-small"
                  :color="isSaved ? 'success' : 'white'"
                  :variant="isSaved ? 'flat' : 'tonal'"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="12">
                    {{ isSaved ? 'mdi-check-decagram-outline' : 'mdi-file-edit-outline' }}
                  </v-icon>
                  {{ isSaved ? $t('ai_img_extract_status_saved') : $t('ai_img_extract_status_draft') }}
                </v-chip>
              </div>
              <div class="text-caption text-white mt-1" style="opacity: 0.88;">
                {{ $t('ai_img_extract_dialog_subtitle') }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-shrink-0">
            <v-btn
              icon="mdi-close"
              size="small"
              variant="text"
              color="white"
              :disabled="isSavingInFlight"
              :title="$t('close')"
              :aria-label="$t('close')"
              @click="emit('update:modelValue', false)"
            />
          </div>
        </div>
      </div>

      <!-- ═══════════ SPLIT-VIEW BODY ═══════════ -->
      <v-card-text class="ai-img-body pa-0 flex-grow-1 min-h-0 overflow-hidden">
        <v-row no-gutters class="h-100 ai-img-split-row">
          <!-- LEFT PANE: Source Image(s), Zoom/Rotate, Module Switcher & AI OCR Context -->
          <v-col
            cols="12"
            lg="5"
            class="ai-img-left-pane ai-scroll-pane d-flex flex-column pa-4 border-e"
          >
            <!-- Image Stage Toolbar -->
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <div class="d-flex align-center ga-2 min-w-0">
                <v-icon size="16" :color="moduleAccent">mdi-image-search-outline</v-icon>
                <span class="text-caption font-weight-bold text-truncate">
                  {{ activeImage?.original_name || $t('ai_img_extract_source_image') }}
                </span>
                <v-chip
                  v-if="sourceImages.length > 1"
                  size="x-small"
                  :color="moduleAccent"
                  variant="tonal"
                  class="font-weight-bold ai-tabular"
                >
                  {{ activeImageIndex + 1 }} / {{ sourceImages.length }}
                </v-chip>
              </div>

              <div class="d-flex align-center ga-1 flex-shrink-0">
                <v-btn
                  icon
                  size="26"
                  variant="tonal"
                  :color="moduleAccent"
                  :disabled="imageZoom <= 50"
                  :title="$t('ai_img_extract_zoom_out')"
                  @click="adjustZoom(-25)"
                >
                  <v-icon size="15">mdi-magnify-minus-outline</v-icon>
                </v-btn>
                <span class="text-caption font-weight-bold ai-tabular px-1">{{ imageZoom }}%</span>
                <v-btn
                  icon
                  size="26"
                  variant="tonal"
                  :color="moduleAccent"
                  :disabled="imageZoom >= 250"
                  :title="$t('ai_img_extract_zoom_in')"
                  @click="adjustZoom(25)"
                >
                  <v-icon size="15">mdi-magnify-plus-outline</v-icon>
                </v-btn>
                <v-btn
                  icon
                  size="26"
                  variant="tonal"
                  :color="moduleAccent"
                  :title="$t('ai_img_extract_rotate')"
                  @click="imageRotation = (imageRotation + 90) % 360"
                >
                  <v-icon size="15">mdi-rotate-right</v-icon>
                </v-btn>
                <v-btn
                  icon
                  size="26"
                  variant="text"
                  :color="moduleAccent"
                  :title="$t('ai_img_extract_reset_view')"
                  @click="resetImageView"
                >
                  <v-icon size="15">mdi-fit-to-screen-outline</v-icon>
                </v-btn>
              </div>
            </div>

            <!-- Zoomable Image Viewport -->
            <div class="ai-img-stage rounded-xl border d-flex align-center justify-center overflow-auto mb-3">
              <div v-if="loadingImagePreview" class="d-flex flex-column align-center justify-center py-8 ga-2">
                <v-progress-circular indeterminate :color="moduleAccent" size="30" />
                <span class="text-caption text-medium-emphasis">{{ $t('loading') }}</span>
              </div>
              <img
                v-else-if="activeImageUrl"
                :src="activeImageUrl"
                :alt="activeImage?.original_name || $t('ai_img_extract_source_image')"
                class="ai-img-preview-el rounded-lg"
                :style="imageTransformStyle"
              />
              <div v-else class="text-center pa-6 text-caption text-medium-emphasis">
                <v-icon size="34" :color="moduleAccent" class="mb-2 opacity-60">mdi-image-off-outline</v-icon>
                <div>{{ $t('ai_img_extract_no_image_preview') }}</div>
              </div>
            </div>

            <!-- Multi-Image Thumbnail Strip -->
            <div v-if="sourceImages.length > 1" class="d-flex align-center ga-2 overflow-x-auto pb-2 mb-3">
              <button
                v-for="(img, idx) in sourceImages"
                :key="img.uuid || idx"
                type="button"
                class="ai-img-thumb-btn rounded-lg overflow-hidden flex-shrink-0"
                :class="{ 'ai-img-thumb-btn--active': idx === activeImageIndex }"
                :style="idx === activeImageIndex ? { borderColor: moduleAccent } : undefined"
                :title="img.original_name || `#${idx + 1}`"
                @click="selectImage(idx)"
              >
                <img
                  v-if="store.attachmentBlobCache[img.uuid]"
                  :src="store.attachmentBlobCache[img.uuid]"
                  :alt="img.original_name"
                  class="ai-img-thumb-img"
                />
                <v-icon v-else size="16" :color="moduleAccent">mdi-image-outline</v-icon>
              </button>
            </div>

            <!-- Module Switcher & Re-Extract Panel -->
            <div class="ai-img-panel-box rounded-xl border pa-3 mb-3">
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <span class="text-caption font-weight-bold d-flex align-center ga-1" :style="{ color: moduleAccent }">
                  <v-icon size="15" :color="moduleAccent">mdi-swap-horizontal</v-icon>
                  {{ $t('ai_img_extract_target_module') }}
                </span>
                <v-btn
                  size="x-small"
                  variant="tonal"
                  :color="moduleAccent"
                  rounded="pill"
                  prepend-icon="mdi-auto-fix"
                  class="text-none font-weight-bold"
                  :loading="analyzing"
                  :disabled="isSaved || saving || !attachmentUuidsList.length"
                  @click="handleReanalyze"
                >
                  {{ $t('ai_img_extract_reextract_btn') }}
                </v-btn>
              </div>

              <v-select
                v-model="selectedModule"
                :items="moduleSelectItems"
                item-title="title"
                item-value="value"
                :label="$t('ai_img_extract_select_module')"
                variant="outlined"
                density="compact"
                rounded
                :color="moduleAccent"
                prepend-inner-icon="mdi-view-grid-outline"
                hide-details="auto"
                :disabled="isSaved || analyzing || isSavingInFlight"
                class="mb-2"
                @update:model-value="onModuleChanged"
              >
                <template #item="{ props: itemProps, item }">
                  <v-list-item v-bind="itemProps">
                    <template #prepend>
                      <v-icon size="17" :color="item.raw.accent" class="mr-2">{{ item.raw.icon }}</v-icon>
                    </template>
                  </v-list-item>
                </template>
              </v-select>

              <v-text-field
                v-if="!isSaved"
                v-model="reanalyzeInstruction"
                :label="$t('ai_img_extract_reextract_hint_label')"
                :placeholder="$t('ai_img_extract_reextract_hint_placeholder')"
                variant="outlined"
                density="compact"
                rounded
                :color="moduleAccent"
                prepend-inner-icon="mdi-comment-edit-outline"
                hide-details="auto"
                clearable
                :disabled="analyzing || isSavingInFlight"
                @keydown.enter.prevent="handleReanalyze"
              />
            </div>

            <!-- AI Summary & Entity Matches -->
            <div v-if="draft?.summary || entityMatchChips.length > 0" class="ai-img-panel-box rounded-xl border pa-3 mb-3">
              <div class="d-flex align-center justify-space-between ga-2 mb-2">
                <span class="text-caption font-weight-bold d-flex align-center ga-1" :style="{ color: moduleAccent }">
                  <v-icon size="15" :color="moduleAccent">mdi-text-recognition</v-icon>
                  {{ $t('ai_img_extract_ocr_summary') }}
                </span>
                <span v-if="confidencePercent !== null" class="text-caption font-weight-bold ai-tabular" :style="{ color: moduleAccent }">
                  {{ confidencePercent }}%
                </span>
              </div>

              <v-progress-linear
                v-if="confidencePercent !== null"
                :model-value="confidencePercent"
                :color="moduleAccent"
                height="4"
                rounded
                class="mb-2"
              />

              <p v-if="draft?.summary" class="text-caption text-medium-emphasis mb-2" style="line-height: 1.45;">
                {{ draft.summary }}
              </p>

              <div v-if="entityMatchChips.length > 0" class="d-flex flex-wrap ga-1 mt-1">
                <v-chip
                  v-for="(em, eIdx) in entityMatchChips"
                  :key="'em-' + eIdx"
                  size="x-small"
                  :color="em.matched ? 'success' : 'warning'"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  <v-icon start size="11">{{ em.matched ? 'mdi-check-circle-outline' : 'mdi-help-circle-outline' }}</v-icon>
                  {{ em.label }}: {{ em.value }}
                </v-chip>
              </div>
            </div>

            <!-- Warnings & Missing Required Fields -->
            <v-alert
              v-if="warningItems.length > 0 || missingFieldsList.length > 0"
              color="warning"
              variant="tonal"
              density="compact"
              rounded="xl"
              icon="mdi-alert-outline"
              class="text-caption"
            >
              <div class="font-weight-bold mb-1">{{ $t('ai_img_extract_warnings_title') }}</div>
              <ul v-if="warningItems.length > 0" class="pl-4 ma-0 mb-1">
                <li v-for="(w, wIdx) in warningItems" :key="'w-' + wIdx">{{ w }}</li>
              </ul>
              <div v-if="missingFieldsList.length > 0" class="d-flex flex-wrap align-center ga-1 mt-1">
                <span class="font-weight-bold">{{ $t('ai_img_extract_missing_fields') }}:</span>
                <v-chip
                  v-for="mf in missingFieldsList"
                  :key="mf"
                  size="x-small"
                  color="warning"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  {{ mf }}
                </v-chip>
              </div>
            </v-alert>
          </v-col>

          <!-- RIGHT PANE: Editable Module Verification Form -->
          <v-col
            cols="12"
            lg="7"
            class="ai-img-right-pane ai-scroll-pane d-flex flex-column pa-4 pa-sm-5"
          >
            <!-- Loading Skeleton (when re-extracting or fetching module dropdown options) -->
            <div v-if="analyzing || loadingOptions" class="d-flex flex-column ga-4">
              <div class="d-flex align-center ga-2 mb-1">
                <v-progress-circular indeterminate :color="moduleAccent" size="18" width="2" />
                <span class="text-caption font-weight-bold" :style="{ color: moduleAccent }">
                  {{ analyzing ? $t('ai_img_extract_analyzing_image') : $t('ai_img_extract_loading_options') }}
                </span>
              </div>
              <div class="ai-img-section-card rounded-xl border pa-4">
                <div class="d-flex align-center ga-2 mb-3">
                  <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
                  <div class="skel-bone" style="width: 164px; height: 15px;"></div>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="6" v-for="n in 6" :key="'skel-h-' + n">
                    <div class="skel-bone rounded-pill w-100" style="height: 40px;"></div>
                  </v-col>
                </v-row>
              </div>
              <div class="ai-img-section-card rounded-xl border pa-4">
                <div class="d-flex align-center justify-space-between ga-2 mb-3">
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
                    <div class="skel-bone" style="width: 142px; height: 15px;"></div>
                  </div>
                  <div class="skel-bone skel-pill" style="width: 92px; height: 28px;"></div>
                </div>
                <v-table density="compact" class="bg-transparent">
                  <tbody>
                    <tr v-for="r in 3" :key="'skel-line-r-' + r" class="app-skeleton-table-row">
                      <td style="width: 48px;">
                        <div class="skel-bone skel-pill" style="width: 30px; height: 20px;"></div>
                      </td>
                      <td>
                        <div class="skel-bone" style="width: 82%; height: 13px;"></div>
                      </td>
                      <td>
                        <div class="skel-bone" style="width: 68%; height: 13px;"></div>
                      </td>
                      <td class="text-right">
                        <div class="skel-bone ml-auto" style="width: 64px; height: 13px;"></div>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </div>
            </div>

            <!-- Form Workspace -->
            <template v-else>
              <!-- Saved Result Banner -->
              <v-alert
                v-if="isSaved"
                color="success"
                variant="tonal"
                rounded="xl"
                density="comfortable"
                icon="mdi-check-decagram-outline"
                class="mb-4"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div>
                    <div class="text-body-2 font-weight-bold">
                      {{ $t('ai_img_extract_saved_banner_title') }}
                    </div>
                    <div class="text-caption mt-1">
                      <span v-if="draft?.saved_by">{{ $t('ai_snackbar_updated_by', { user: draft.saved_by }) }}</span>
                      <span v-if="draft?.saved_at"> · {{ formatDateTime(draft.saved_at) }}</span>
                    </div>
                  </div>
                  <v-btn
                    size="small"
                    variant="flat"
                    :color="moduleAccent"
                    rounded="pill"
                    prepend-icon="mdi-open-in-new"
                    class="text-none text-white font-weight-bold"
                    @click="openInModule"
                  >
                    {{ $t('ai_img_extract_open_in_module') }}
                  </v-btn>
                </div>

                <div v-if="savedRecordsList.length > 0" class="d-flex flex-wrap ga-2 mt-2">
                  <v-chip
                    v-for="(rec, rIdx) in savedRecordsList"
                    :key="'srec-' + rIdx"
                    size="small"
                    color="success"
                    variant="flat"
                    class="text-white font-weight-bold ai-tabular"
                  >
                    <v-icon start size="13">mdi-check</v-icon>
                    #{{ rec.id }} {{ rec.label ? `· ${rec.label}` : '' }}
                  </v-chip>
                </div>
              </v-alert>

              <!-- Permission Denied Notice (User can inspect extracted values but cannot save) -->
              <v-alert
                v-if="!activeModuleCanSave && !isSaved"
                color="warning"
                variant="tonal"
                rounded="xl"
                density="comfortable"
                icon="mdi-shield-lock-outline"
                class="mb-4"
              >
                <div class="text-body-2 font-weight-bold">{{ $t('ai_img_extract_no_permission_title') }}</div>
                <div class="text-caption mt-1">
                  {{
                    (selectedModule === draft?.module && draft?.missing_permission_message)
                      ? draft.missing_permission_message
                      : $t('ai_img_extract_no_permission_desc')
                  }}
                </div>
              </v-alert>

              <!-- Server / Validation Errors or Conflict Banner -->
              <v-alert
                v-if="errorMessage || flatFieldErrors.length > 0"
                :color="isConflictAlert ? 'warning' : 'error'"
                variant="tonal"
                rounded="xl"
                density="compact"
                :icon="isConflictAlert ? 'mdi-source-branch-sync' : 'mdi-alert-circle-outline'"
                class="mb-4 text-caption"
              >
                <div v-if="isConflictAlert" class="font-weight-bold mb-1">
                  {{ $t('ai_img_extract_conflict_title') }}
                </div>
                <div v-if="errorMessage" :class="isConflictAlert ? '' : 'font-weight-bold'">{{ errorMessage }}</div>
                <ul v-if="flatFieldErrors.length > 0" class="pl-4 ma-0 mt-1">
                  <li v-for="(fe, fIdx) in flatFieldErrors" :key="'fe-' + fIdx">{{ fe }}</li>
                </ul>
              </v-alert>

              <!-- ═══════════════════════════════════════════════════ -->
              <!-- 1. CHARGES MODULE FORM                              -->
              <!-- ═══════════════════════════════════════════════════ -->
              <template v-if="selectedModule === 'charges'">
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center ga-2 mb-3">
                    <v-icon size="18" :color="moduleAccent">mdi-truck-delivery-outline</v-icon>
                    <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                      {{ $t('necessary_information') }}
                    </span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="form.date"
                        type="date"
                        :label="$t('date') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.charge_category_id"
                        :items="chargeCategoryItems"
                        :label="$t('charge_category') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-shape-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.supplier_id"
                        :items="supplierItems"
                        :label="$t('supplier')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model.number="form.tva_rate"
                        type="number"
                        min="0"
                        max="100"
                        step="0.5"
                        suffix="%"
                        :label="$t('tva_rate')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-percent-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.reception_tracking_number"
                        :label="$t('reception_tracking_number')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-barcode"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.tracking_onp_numbers"
                        :label="$t('tracking_onp_numbers')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-tag-text-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.fishery_id"
                        :items="fisheryItems"
                        :label="$t('fishery')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-ferry"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.ship_id"
                        :items="shipItems"
                        :label="$t('ship')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-sail-boat"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.origin_id"
                        :items="originItems"
                        :label="$t('origin')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-map-marker"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.truck_ids"
                        :items="truckItems"
                        :label="$t('truck')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-truck"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-textarea
                        v-model="form.description"
                        :label="$t('description')"
                        rows="1"
                        auto-grow
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-notebook-edit-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                  </v-row>
                </div>

                <!-- Charge Detail Lines -->
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="18" :color="moduleAccent">mdi-format-list-bulleted</v-icon>
                      <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                        {{ $t('detail_lines') }} ({{ form.details.length }})
                      </span>
                    </div>
                    <v-btn
                      v-if="!isSaved"
                      size="small"
                      variant="tonal"
                      :color="moduleAccent"
                      rounded="pill"
                      prepend-icon="mdi-plus-circle-outline"
                      class="text-none font-weight-bold"
                      @click="addDetailLine('charges')"
                    >
                      {{ $t('ai_img_extract_add_line') }}
                    </v-btn>
                  </div>

                  <div
                    v-for="(line, idx) in form.details"
                    :key="line._uid || idx"
                    class="ai-img-line-card rounded-xl border pa-3 mb-3"
                  >
                    <div class="d-flex align-center justify-space-between mb-2">
                      <v-chip size="x-small" :color="moduleAccent" variant="tonal" class="font-weight-bold ai-tabular">
                        #{{ idx + 1 }}
                      </v-chip>
                      <v-btn
                        v-if="!isSaved"
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        :title="$t('delete')"
                        @click="removeDetailLine(idx)"
                      >
                        <v-icon size="16">mdi-delete-outline</v-icon>
                      </v-btn>
                    </div>
                    <v-row dense>
                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="line.detail_charge_category_id"
                          :items="filteredDetailChargeCategoryItems"
                          :label="$t('detail_charge_categories') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-layers-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="onDetailCategorySelected('charges', line)"
                        />
                      </v-col>
                      <v-col cols="12" sm="6">
                        <v-text-field
                          v-if="resolveLineArticleType('charges', line) === 'text'"
                          v-model="line.article_description"
                          :label="$t('type_article')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-text-box-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                        <v-autocomplete
                          v-else
                          v-model="line.stockable_id"
                          :items="getStockableItems(resolveLineArticleType('charges', line))"
                          :label="$t('type_article')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-fish"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                          @update:model-value="onLineStockableChanged('charges', line)"
                        />
                      </v-col>

                      <!-- Stage 7 LotBonSelector on Charges when stock_out & stockable selected -->
                      <v-col
                        v-if="isLineStockOut('charges', line) && line.stockable_id"
                        cols="12"
                      >
                        <LotBonSelector
                          v-model="line.selected_balance_id"
                          :stockable-type="resolveLineArticleType('charges', line)"
                          :stockable-id="line.stockable_id"
                          :warehouse-id="line.warehouse_id"
                          :allowed-stock-regimes="getLineAllowedStockRegimes('charges', line)"
                          :requested-qty="resolveLineArticleType('charges', line) === 'PackageType' ? line.nbr_box : line.weight"
                          :local-deductions="computeLocalLotDeductions(idx)"
                          :refresh-trigger="warehouseStore.lotVersion"
                          :color="moduleAccent"
                          :disabled="isSaved"
                          :label="$t('lot_step2_entry_bon')"
                          @lot-selected="(lot) => onLineLotSelected(line, lot)"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.weight"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('weight') + ' (Kg)'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-weight-kilogram"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.weight_invoice"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('total_weight_invoice')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-scale-balance"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.unit_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('unit_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-currency-usd"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.total_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('total_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-cash"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="12" sm="4">
                        <v-autocomplete
                          v-model="line.package_type_id"
                          :items="packageTypeItems"
                          :label="$t('package_type')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-package-variant-closed"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="2">
                        <v-text-field
                          v-model.number="line.nbr_box"
                          type="number"
                          min="0"
                          :label="$t('nbr_boxes')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-archive-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="6" sm="6">
                        <v-autocomplete
                          v-model="line.warehouse_id"
                          :items="getWarehouseItemsForLine('charges', line)"
                          :label="$t('warehouse')"
                          :hint="getLineRegimeHintText('charges', line)"
                          :persistent-hint="Boolean(getLineRegimeHintText('charges', line))"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-warehouse"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                    </v-row>
                  </div>

                  <!-- Charges Live Totals Strip -->
                  <div class="ai-img-kpi-grid mt-2">
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_weight') }}</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(detailsTotalWeight) }} Kg
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('subtotal_ht') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(detailsSubtotalHt) }} {{ currencyLabel }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('tva_amount') }} ({{ Number(form.tva_rate || 0) }}%)</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(detailsTvaAmount) }} {{ currencyLabel }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_ttc') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(detailsTotalTtc) }} {{ currencyLabel }}
                      </strong>
                    </div>
                  </div>
                </div>
              </template>

              <!-- ═══════════════════════════════════════════════════ -->
              <!-- 2. SHIPPINGS MODULE FORM (with Stage 7 LotBonSelector) -->
              <!-- ═══════════════════════════════════════════════════ -->
              <template v-else-if="selectedModule === 'shippings'">
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center ga-2 mb-3">
                    <v-icon size="18" :color="moduleAccent">mdi-truck-fast-outline</v-icon>
                    <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                      {{ $t('necessary_information') }}
                    </span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="form.date"
                        type="date"
                        :label="$t('date') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.shipping_category_id"
                        :items="shippingCategoryItems"
                        :label="$t('shipping_category') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-shape-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.client_id"
                        :items="clientItems"
                        :label="$t('client')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account-tie"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="3">
                      <v-select
                        v-model="form.direction"
                        :items="directionItems"
                        :label="$t('direction')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-swap-horizontal"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="3">
                      <v-text-field
                        v-model.number="form.tva_rate"
                        type="number"
                        min="0"
                        max="100"
                        step="0.5"
                        suffix="%"
                        :label="$t('tva_rate')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-percent-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.shipping_tracking_number"
                        :label="$t('shipping_tracking_number')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-barcode"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.tracking_onp_numbers"
                        :label="$t('tracking_onp_numbers')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-tag"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.fishery_id"
                        :items="fisheryItems"
                        :label="$t('fishery')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-fish"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.ship_id"
                        :items="shipItems"
                        :label="$t('ship')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-ferry"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.origin_id"
                        :items="originItems"
                        :label="$t('origin')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-map-marker"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.truck_ids"
                        :items="truckItems"
                        :label="$t('truck')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-truck"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-textarea
                        v-model="form.description"
                        :label="$t('description')"
                        rows="1"
                        auto-grow
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-notebook-edit-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                  </v-row>
                </div>

                <!-- Shipping Detail Lines -->
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="18" :color="moduleAccent">mdi-truck-cargo-container</v-icon>
                      <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                        {{ $t('detail_lines') }} ({{ form.details.length }})
                      </span>
                    </div>
                    <v-btn
                      v-if="!isSaved"
                      size="small"
                      variant="tonal"
                      :color="moduleAccent"
                      rounded="pill"
                      prepend-icon="mdi-plus-circle-outline"
                      class="text-none font-weight-bold"
                      @click="addDetailLine('shippings')"
                    >
                      {{ $t('ai_img_extract_add_line') }}
                    </v-btn>
                  </div>

                  <div
                    v-for="(line, idx) in form.details"
                    :key="line._uid || idx"
                    class="ai-img-line-card rounded-xl border pa-3 mb-3"
                  >
                    <div class="d-flex align-center justify-space-between mb-2">
                      <v-chip size="x-small" :color="moduleAccent" variant="tonal" class="font-weight-bold ai-tabular">
                        #{{ idx + 1 }}
                      </v-chip>
                      <v-btn
                        v-if="!isSaved"
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        :title="$t('delete')"
                        @click="removeDetailLine(idx)"
                      >
                        <v-icon size="16">mdi-delete-outline</v-icon>
                      </v-btn>
                    </div>
                    <v-row dense>
                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="line.detail_shipping_category_id"
                          :items="filteredDetailShippingCategoryItems"
                          :label="$t('detail_shipping_categories') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-layers-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="onDetailCategorySelected('shippings', line)"
                        />
                      </v-col>
                      <v-col cols="12" sm="6">
                        <v-text-field
                          v-if="resolveLineArticleType('shippings', line) === 'text'"
                          v-model="line.article_description"
                          :label="$t('type_article')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-text-box-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                        <v-autocomplete
                          v-else
                          v-model="line.stockable_id"
                          :items="getStockableItems(resolveLineArticleType('shippings', line))"
                          :label="$t('type_article')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-fish"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                          @update:model-value="onLineStockableChanged('shippings', line)"
                        />
                      </v-col>

                      <!-- Stage 7 LotBonSelector when stock_out & stockable selected -->
                      <v-col
                        v-if="isLineStockOut('shippings', line) && line.stockable_id"
                        cols="12"
                      >
                        <LotBonSelector
                          v-model="line.selected_balance_id"
                          :stockable-type="resolveLineArticleType('shippings', line)"
                          :stockable-id="line.stockable_id"
                          :warehouse-id="line.warehouse_id"
                          :allowed-stock-regimes="getLineAllowedStockRegimes('shippings', line)"
                          :requested-qty="resolveLineArticleType('shippings', line) === 'PackageType' ? line.nbr_box : line.weight"
                          :local-deductions="computeLocalLotDeductions(idx)"
                          :refresh-trigger="warehouseStore.lotVersion"
                          :color="moduleAccent"
                          :disabled="isSaved"
                          :label="$t('lot_step2_entry_bon')"
                          @lot-selected="(lot) => onLineLotSelected(line, lot)"
                        />
                      </v-col>

                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="line.warehouse_id"
                          :items="getWarehouseItemsForLine('shippings', line)"
                          :label="$t('warehouse')"
                          :hint="getLineRegimeHintText('shippings', line)"
                          :persistent-hint="Boolean(getLineRegimeHintText('shippings', line))"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-warehouse"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-autocomplete
                          v-model="line.package_type_id"
                          :items="packageTypeItems"
                          :label="$t('package_type')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-package-variant-closed"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.nbr_box"
                          type="number"
                          min="0"
                          :label="$t('nbr_boxes')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-archive-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="4">
                        <v-text-field
                          v-model.number="line.weight"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('weight') + ' (Kg)'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-weight-kilogram"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="4">
                        <v-text-field
                          v-model.number="line.unit_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('unit_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-currency-usd"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="4">
                        <v-text-field
                          v-model.number="line.total_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('total_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-cash"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                    </v-row>
                  </div>

                  <!-- Shippings Live Totals Strip -->
                  <div class="ai-img-kpi-grid mt-2">
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_weight') }}</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(detailsTotalWeight) }} Kg
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('subtotal_ht') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(detailsSubtotalHt) }} {{ currencyLabel }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('tva_amount') }} ({{ Number(form.tva_rate || 0) }}%)</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(detailsTvaAmount) }} {{ currencyLabel }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_ttc') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(detailsTotalTtc) }} {{ currencyLabel }}
                      </strong>
                    </div>
                  </div>
                </div>
              </template>

              <!-- ═══════════════════════════════════════════════════ -->
              <!-- 3. PRODUCTION MODULE FORM (with LotBonSelector)     -->
              <!-- ═══════════════════════════════════════════════════ -->
              <template v-else-if="selectedModule === 'production'">
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center ga-2 mb-3">
                    <v-icon size="18" :color="moduleAccent">mdi-factory</v-icon>
                    <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                      {{ $t('necessary_information') }}
                    </span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" sm="4">
                      <v-text-field
                        v-model="form.date"
                        type="date"
                        :label="$t('date') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.production_category_id"
                        :items="productionCategoryItems"
                        :label="$t('production_category') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-shape-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-select
                        v-model="form.production_type"
                        :items="productionTypeItems"
                        :label="$t('production_type')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-domain"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.supplier_id"
                        :items="supplierItems"
                        :label="$t('supplier')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.client_id"
                        :items="clientItems"
                        :label="$t('client')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account-tie"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-combobox
                        v-model="form.production_tracking_number"
                        :label="$t('production_tracking_numbers')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-pound"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-combobox
                        v-model="form.reception_tracking_number"
                        :label="$t('reception_tracking_number')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-barcode"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-combobox
                        v-model="form.tracking_onp_numbers"
                        :label="$t('tracking_onp_numbers')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-tag"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.fishery_id"
                        :items="fisheryItems"
                        :label="$t('fishery')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-fish"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.ship_id"
                        :items="shipItems"
                        :label="$t('ship')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-ferry"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-autocomplete
                        v-model="form.origin_id"
                        :items="originItems"
                        :label="$t('origin')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-map-marker"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                  </v-row>
                </div>

                <!-- Production Detail Lines -->
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="18" :color="moduleAccent">mdi-format-list-bulleted</v-icon>
                      <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                        {{ $t('detail_lines') }} ({{ form.details.length }})
                      </span>
                    </div>
                    <v-btn
                      v-if="!isSaved"
                      size="small"
                      variant="tonal"
                      :color="moduleAccent"
                      rounded="pill"
                      prepend-icon="mdi-plus-circle-outline"
                      class="text-none font-weight-bold"
                      @click="addDetailLine('production')"
                    >
                      {{ $t('ai_img_extract_add_line') }}
                    </v-btn>
                  </div>

                  <div
                    v-for="(line, idx) in form.details"
                    :key="line._uid || idx"
                    class="ai-img-line-card rounded-xl border pa-3 mb-3"
                  >
                    <div class="d-flex align-center justify-space-between mb-2">
                      <v-chip size="x-small" :color="moduleAccent" variant="tonal" class="font-weight-bold ai-tabular">
                        #{{ idx + 1 }}
                      </v-chip>
                      <v-btn
                        v-if="!isSaved"
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        :title="$t('delete')"
                        @click="removeDetailLine(idx)"
                      >
                        <v-icon size="16">mdi-delete-outline</v-icon>
                      </v-btn>
                    </div>
                    <v-row dense>
                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="line.detail_production_category_id"
                          :items="filteredDetailProductionCategoryItems"
                          :label="$t('detail_production_categories') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-layers-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="onDetailCategorySelected('production', line)"
                        />
                      </v-col>
                      <v-col cols="12" sm="6">
                        <v-text-field
                          v-if="resolveLineArticleType('production', line) === 'text'"
                          v-model="line.article_description"
                          :label="$t('type_article')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-text-box-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                        <v-autocomplete
                          v-else
                          v-model="line.stockable_id"
                          :items="getStockableItems(resolveLineArticleType('production', line))"
                          :label="$t('type_article')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-fish"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                          @update:model-value="onLineStockableChanged('production', line)"
                        />
                      </v-col>

                      <!-- Stage 7 LotBonSelector for stock_out consumption -->
                      <v-col
                        v-if="isLineStockOut('production', line) && line.stockable_id"
                        cols="12"
                      >
                        <LotBonSelector
                          v-model="line.selected_balance_id"
                          :stockable-type="resolveLineArticleType('production', line)"
                          :stockable-id="line.stockable_id"
                          :warehouse-id="line.warehouse_id"
                          :allowed-stock-regimes="getLineAllowedStockRegimes('production', line)"
                          :requested-qty="resolveLineArticleType('production', line) === 'PackageType' ? line.nbr_box : line.weight"
                          :local-deductions="computeLocalLotDeductions(idx)"
                          :refresh-trigger="warehouseStore.lotVersion"
                          :color="moduleAccent"
                          :disabled="isSaved"
                          :label="$t('lot_step2_entry_bon')"
                          @lot-selected="(lot) => onLineLotSelected(line, lot)"
                        />
                      </v-col>

                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="line.warehouse_id"
                          :items="getWarehouseItemsForLine('production', line)"
                          :label="$t('warehouse')"
                          :hint="getLineRegimeHintText('production', line)"
                          :persistent-hint="Boolean(getLineRegimeHintText('production', line))"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-warehouse"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-autocomplete
                          v-model="line.package_type_id"
                          :items="packageTypeItems"
                          :label="$t('package_type')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-package-variant-closed"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.nbr_box"
                          type="number"
                          min="0"
                          :label="$t('nbr_boxes')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-archive-outline"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.weight"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('weight') + ' (Kg)'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-weight-kilogram"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-autocomplete
                          v-model="line.truck_id"
                          :items="truckItems"
                          :label="$t('truck')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-truck"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.unit_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('unit_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-currency-usd"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="recalcLineTotal(line)"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="line.total_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('total_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-cash"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                    </v-row>
                  </div>

                  <!-- Production Live Totals Strip -->
                  <div class="ai-img-kpi-grid mt-2">
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('detail_lines') }}</span>
                      <strong class="text-body-2 ai-tabular">{{ form.details.length }}</strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_weight') }}</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(detailsTotalWeight) }} Kg
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_price') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(detailsSubtotalHt) }} {{ currencyLabel }}
                      </strong>
                    </div>
                  </div>
                </div>
              </template>

              <!-- ═══════════════════════════════════════════════════ -->
              <!-- 4. FORTNIGHT MANAGEMENT / WORKFORCE FORM            -->
              <!-- ═══════════════════════════════════════════════════ -->
              <template v-else-if="selectedModule === 'fortnight'">
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="18" :color="moduleAccent">mdi-account-hard-hat</v-icon>
                      <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                        {{ $t('ai_img_extract_fortnight_rows_title') }} ({{ form.rows.length }})
                      </span>
                    </div>
                    <v-btn
                      v-if="!isSaved"
                      size="small"
                      variant="tonal"
                      :color="moduleAccent"
                      rounded="pill"
                      prepend-icon="mdi-account-plus-outline"
                      class="text-none font-weight-bold"
                      @click="addFortnightRow"
                    >
                      {{ $t('ai_img_extract_add_worker_row') }}
                    </v-btn>
                  </div>

                  <div
                    v-for="(row, idx) in form.rows"
                    :key="row._uid || idx"
                    class="ai-img-line-card rounded-xl border pa-3 mb-3"
                  >
                    <div class="d-flex align-center justify-space-between mb-2">
                      <div class="d-flex align-center ga-2">
                        <v-chip size="x-small" :color="moduleAccent" variant="tonal" class="font-weight-bold ai-tabular">
                          #{{ idx + 1 }}
                        </v-chip>
                        <v-btn-toggle
                          v-model="row.assignment_type"
                          mandatory
                          density="compact"
                          rounded="pill"
                          :color="moduleAccent"
                          :disabled="isSaved"
                          @update:model-value="onFortnightAssignmentSwitch(row)"
                        >
                          <v-btn size="x-small" value="section" class="text-none font-weight-bold">
                            {{ $t('section') }}
                          </v-btn>
                          <v-btn size="x-small" value="corporal" class="text-none font-weight-bold">
                            {{ $t('corporal') }}
                          </v-btn>
                        </v-btn-toggle>
                      </div>

                      <v-btn
                        v-if="!isSaved && form.rows.length > 1"
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        :title="$t('delete')"
                        @click="removeFortnightRow(idx)"
                      >
                        <v-icon size="16">mdi-delete-outline</v-icon>
                      </v-btn>
                    </div>

                    <v-row dense align="center">
                      <v-col cols="12" sm="6">
                        <v-autocomplete
                          v-model="row.workforce_id"
                          :items="workforceItems"
                          :label="$t('workforce') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-account-hard-hat"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                          @update:model-value="onFortnightWorkerChanged(row)"
                        />
                      </v-col>
                      <v-col cols="12" sm="6">
                        <v-text-field
                          v-model="row.date"
                          type="date"
                          :label="$t('date') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-calendar"
                          hide-details="auto"
                          :disabled="isSaved"
                          @update:model-value="onFortnightDateChanged(row)"
                        />
                      </v-col>
                      <v-col cols="12" sm="5">
                        <v-autocomplete
                          v-if="row.assignment_type === 'section'"
                          v-model="row.section_id"
                          :items="sectionItems"
                          :label="$t('section')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-sitemap-outline"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                        <v-autocomplete
                          v-else
                          v-model="row.corporal_id"
                          :items="corporalItems"
                          :label="$t('corporal')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-account-tie"
                          hide-details="auto"
                          clearable
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model.number="row.price"
                          type="number"
                          min="0"
                          step="0.01"
                          :suffix="currencyLabel"
                          :label="$t('price') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-cash"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="6" sm="2">
                        <v-select
                          v-model="row.fortnight_period"
                          :items="fortnightPeriodItems"
                          :label="$t('period')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-calendar-range"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="12" sm="2">
                        <v-switch
                          v-model="row.is_fixed_price"
                          :label="$t('fixed')"
                          :color="moduleAccent"
                          density="compact"
                          hide-details
                          :disabled="isSaved"
                          @update:model-value="onFortnightFixedToggle(row)"
                        />
                      </v-col>
                    </v-row>
                  </div>

                  <!-- Fortnight Live Totals Strip -->
                  <div class="ai-img-kpi-grid mt-2">
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('workforces_count') }}</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ form.rows.length }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_price') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(fortnightTotalPay) }} {{ currencyLabel }}
                      </strong>
                    </div>
                  </div>
                </div>
              </template>

              <!-- ═══════════════════════════════════════════════════ -->
              <!-- 5 & 6. SUPPLIER INVOICES & CLIENT INVOICES FORMS    -->
              <!-- ═══════════════════════════════════════════════════ -->
              <template v-else-if="selectedModule === 'supplier_invoices' || selectedModule === 'client_invoices'">
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center ga-2 mb-3">
                    <v-icon size="18" :color="moduleAccent">{{ activeMeta.icon }}</v-icon>
                    <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                      {{ $t('necessary_information') }}
                    </span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" sm="4">
                      <v-text-field
                        v-model="form.date"
                        type="date"
                        :label="$t('date') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="5">
                      <v-autocomplete
                        v-if="selectedModule === 'supplier_invoices'"
                        v-model="form.supplier_id"
                        :items="supplierItems"
                        :label="$t('supplier') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                      <v-autocomplete
                        v-else
                        v-model="form.client_id"
                        :items="clientItems"
                        :label="$t('client') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account-tie"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="3">
                      <v-select
                        v-model="form.type_invoice"
                        :items="invoiceTypeItems"
                        :label="$t('type')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-file-cog-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.tracking_numbers"
                        :label="$t('ai_img_extract_invoice_numbers') + ' *'"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-pound"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="4" sm="2">
                      <v-text-field
                        v-model.number="form.tax_percentage"
                        type="number"
                        min="0"
                        max="100"
                        step="0.5"
                        suffix="%"
                        :label="$t('tva_rate')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-percent-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="4" sm="2">
                      <v-text-field
                        v-model.number="form.payment_delay_days"
                        type="number"
                        min="0"
                        :label="$t('ai_img_extract_delay_days')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-clock-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="4" sm="2">
                      <v-text-field
                        v-model="form.due_date"
                        type="date"
                        :label="$t('due_date')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar-clock"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                  </v-row>
                </div>

                <!-- Linked ERP Sources (Uninvoiced Charges / Shippings / Productions) -->
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center ga-2 mb-3">
                    <v-icon size="18" :color="moduleAccent">mdi-link-variant</v-icon>
                    <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                      {{ $t('ai_img_extract_linked_records') }}
                    </span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-if="selectedModule === 'supplier_invoices'"
                        v-model="form.charge_ids"
                        :items="uninvoicedChargeItems"
                        :label="$t('charges')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-truck-delivery-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                      <v-autocomplete
                        v-else
                        v-model="form.shipping_ids"
                        :items="uninvoicedShippingItems"
                        :label="$t('shippings')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-truck-fast-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.production_ids"
                        :items="uninvoicedProductionItems"
                        :label="$t('productions')"
                        multiple
                        chips
                        closable-chips
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-factory"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                  </v-row>
                </div>

                <!-- Standalone / Custom Invoice Line Items -->
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="18" :color="moduleAccent">mdi-format-list-numbered</v-icon>
                      <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                        {{ $t('ai_img_extract_invoice_lines') }} ({{ form.spare_part_items.length }})
                      </span>
                    </div>
                    <v-btn
                      v-if="!isSaved"
                      size="small"
                      variant="tonal"
                      :color="moduleAccent"
                      rounded="pill"
                      prepend-icon="mdi-plus-circle-outline"
                      class="text-none font-weight-bold"
                      @click="addInvoiceItem"
                    >
                      {{ $t('ai_img_extract_add_line') }}
                    </v-btn>
                  </div>

                  <div
                    v-for="(item, idx) in form.spare_part_items"
                    :key="item._uid || idx"
                    class="ai-img-line-card rounded-xl border pa-3 mb-3"
                  >
                    <div class="d-flex align-center justify-space-between mb-2">
                      <v-chip size="x-small" :color="moduleAccent" variant="tonal" class="font-weight-bold ai-tabular">
                        #{{ idx + 1 }} · {{ formatNum((Number(item.quantity || 0)) * (Number(item.unit_price || 0))) }} {{ currencyLabel }}
                      </v-chip>
                      <v-btn
                        v-if="!isSaved"
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        :title="$t('delete')"
                        @click="removeInvoiceItem(idx)"
                      >
                        <v-icon size="16">mdi-delete-outline</v-icon>
                      </v-btn>
                    </div>
                    <v-row dense>
                      <v-col cols="12" sm="5">
                        <v-text-field
                          v-model="item.designation"
                          :label="$t('ai_img_extract_designation') + ' *'"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-text-short"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="4" sm="2">
                        <v-text-field
                          v-model.number="item.quantity"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('quantity')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-numeric"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="4" sm="2">
                        <v-text-field
                          v-model="item.unit"
                          :label="$t('unit')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-ruler"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                      <v-col cols="4" sm="3">
                        <v-text-field
                          v-model.number="item.unit_price"
                          type="number"
                          min="0"
                          step="0.01"
                          :label="$t('unit_price')"
                          variant="outlined"
                          density="compact"
                          rounded
                          :color="moduleAccent"
                          prepend-inner-icon="mdi-currency-usd"
                          hide-details="auto"
                          :disabled="isSaved"
                        />
                      </v-col>
                    </v-row>
                  </div>

                  <!-- Live HT / TVA / TTC Preview -->
                  <div class="ai-img-kpi-grid mt-2">
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('subtotal_ht') }}</span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(invoicePreviewHt) }} {{ currencyLabel }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">
                        {{ $t('tva_amount') }} ({{ Number(form.tax_percentage || 0) }}%)
                      </span>
                      <strong class="text-body-2 ai-tabular" :style="{ color: moduleAccent }">
                        {{ formatNum(invoicePreviewTva) }} {{ currencyLabel }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('total_ttc') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(invoicePreviewTtc) }} {{ currencyLabel }}
                      </strong>
                    </div>
                  </div>
                </div>
              </template>

              <!-- ═══════════════════════════════════════════════════ -->
              <!-- 7 & 8. SUPPLIER PAYMENTS & CLIENT PAYMENTS FORMS    -->
              <!-- ═══════════════════════════════════════════════════ -->
              <template v-else-if="selectedModule === 'supplier_payments' || selectedModule === 'client_payments'">
                <div class="ai-img-section-card rounded-xl border pa-4 mb-4">
                  <div class="d-flex align-center ga-2 mb-3">
                    <v-icon size="18" :color="moduleAccent">{{ activeMeta.icon }}</v-icon>
                    <span class="text-subtitle-2 font-weight-bold" :style="{ color: moduleAccent }">
                      {{ $t('ai_img_extract_payment_details') }}
                    </span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="form.date"
                        type="date"
                        :label="$t('date') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-model="form.payment_type"
                        :items="paymentTypeItems"
                        :label="$t('payment_type') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-credit-card-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-autocomplete
                        v-if="selectedModule === 'supplier_payments'"
                        v-model="form.supplier_id"
                        :items="supplierItems"
                        :label="$t('supplier') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account-tie-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                      <v-autocomplete
                        v-else
                        v-model="form.client_id"
                        :items="clientItems"
                        :label="$t('client') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-account-tie-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model.number="form.amount"
                        type="number"
                        min="0.01"
                        step="0.01"
                        :suffix="currencyLabel"
                        :label="$t('payment_amount') + ' *'"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-currency-usd"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12">
                      <v-autocomplete
                        v-if="selectedModule === 'supplier_payments'"
                        v-model="form.supplier_invoice_id"
                        :items="unpaidInvoiceItems"
                        :label="$t('supplier_invoices')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-file-document-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                      <v-autocomplete
                        v-else
                        v-model="form.client_invoice_id"
                        :items="unpaidInvoiceItems"
                        :label="$t('client_invoices')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-receipt-text-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-combobox
                        v-model="form.bank_name"
                        :items="bankNameItems"
                        :label="$t('bank_name')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-bank-outline"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-text-field
                        v-model="form.reference"
                        :label="$t('payment_reference')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-pound"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-text-field
                        v-model="form.due_date"
                        type="date"
                        :label="$t('due_date')"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-calendar-clock"
                        hide-details="auto"
                        clearable
                        :disabled="isSaved"
                      />
                    </v-col>
                    <v-col cols="12">
                      <v-textarea
                        v-model="form.notes"
                        :label="$t('notes')"
                        rows="2"
                        auto-grow
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="moduleAccent"
                        prepend-inner-icon="mdi-note-text-outline"
                        hide-details="auto"
                        :disabled="isSaved"
                      />
                    </v-col>
                  </v-row>

                  <!-- Live Payment Summary -->
                  <div class="ai-img-kpi-grid mt-3">
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('payment_type') }}</span>
                      <strong class="text-body-2" :style="{ color: moduleAccent }">
                        {{ paymentTypeLabel(form.payment_type) }}
                      </strong>
                    </div>
                    <div class="ai-img-kpi-tile">
                      <span class="text-caption text-medium-emphasis">{{ $t('payment_amount') }}</span>
                      <strong class="text-body-2 text-success ai-tabular">
                        {{ formatNum(form.amount) }} {{ currencyLabel }}
                      </strong>
                    </div>
                  </div>
                </div>
              </template>
            </template>
          </v-col>
        </v-row>
      </v-card-text>

      <!-- ═══════════ STICKY FOOTER ═══════════ -->
      <v-divider :color="moduleAccent" />
      <v-card-actions class="ai-img-footer px-4 px-sm-5 py-3 d-flex align-center justify-space-between flex-wrap ga-2 flex-shrink-0">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-chip
            size="small"
            :color="isSaved ? 'success' : (canSubmitForm ? 'success' : 'warning')"
            variant="tonal"
            class="font-weight-bold"
          >
            <v-icon start size="14">
              {{ isSaved ? 'mdi-check-decagram-outline' : (canSubmitForm ? 'mdi-check-circle-outline' : 'mdi-alert-circle-outline') }}
            </v-icon>
            {{
              isSaved
                ? $t('ai_img_extract_status_saved')
                : (canSubmitForm ? $t('ai_img_extract_ready_to_save') : $t('ai_img_extract_incomplete_form'))
            }}
          </v-chip>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            size="small"
            class="text-none font-weight-bold px-4"
            :disabled="isSavingInFlight"
            @click="emit('update:modelValue', false)"
          >
            {{ isSaved ? $t('close') : $t('cancel') }}
          </v-btn>

          <v-btn
            v-if="isSaved"
            variant="flat"
            :color="moduleAccent"
            rounded="pill"
            size="small"
            prepend-icon="mdi-open-in-new"
            class="text-none text-white font-weight-bold px-5"
            @click="openInModule"
          >
            {{ $t('ai_img_extract_open_in_module') }}
          </v-btn>

          <v-btn
            v-else
            variant="flat"
            :color="moduleAccent"
            rounded="pill"
            size="small"
            prepend-icon="mdi-content-save-check-outline"
            class="text-none text-white font-weight-bold px-5"
            :loading="isSavingInFlight"
            :disabled="!canSubmitForm || analyzing || loadingOptions || isSavingInFlight"
            @click="submitSave"
          >
            {{ $t('ai_img_extract_confirm_save_btn') }}
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAiChat } from '@/stores/aiChat';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { useWarehouse } from '@/stores/Warehouse';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useDetailChargeCategory } from '@/stores/DetailChargeCategory';
import { useShippingCategory } from '@/stores/ShippingCategory';
import { useDetailShippingCategory } from '@/stores/DetailShippingCategory';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useDetailProductionCategory } from '@/stores/DetailProductionCategory';
import { useWorkforce } from '@/stores/Workforce';
import { useCorporal } from '@/stores/Corporal';
import { useSection } from '@/stores/Section';
import { useBankName } from '@/stores/BankName';
import { useCompanySettings } from '@/stores/CompanySettings';
import LotBonSelector from '@/components/warehouses/shared/LotBonSelector.vue';
import {
  filterWarehousesByAllowedStockRegimes,
  isWarehouseAllowedByStockRegimes,
  normalizeAllowedStockRegimes,
  getStockRegimeMeta,
} from '@/utils/warehouseSelectHelper';

defineOptions({ name: 'AiImageExtractionFormDialog' });

const MODULE_META = Object.freeze({
  charges: {
    key: 'charges',
    labelKey: 'ai_img_extract_mod_charges',
    accent: '#42A5F5',
    gradient: 'linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%)',
    icon: 'mdi-truck-delivery-outline',
    routeName: 'list_charge',
  },
  shippings: {
    key: 'shippings',
    labelKey: 'ai_img_extract_mod_shippings',
    accent: '#4643a0',
    gradient: 'linear-gradient(135deg, #372e7d 0%, #4643a0 40%, #6c66bb 100%)',
    icon: 'mdi-truck-fast-outline',
    routeName: 'list_shipping',
  },
  production: {
    key: 'production',
    labelKey: 'ai_img_extract_mod_production',
    accent: '#00897B',
    gradient: 'linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%)',
    icon: 'mdi-factory',
    routeName: 'production_list',
  },
  fortnight: {
    key: 'fortnight',
    labelKey: 'ai_img_extract_mod_fortnight',
    accent: '#42A5F5',
    gradient: 'linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%)',
    icon: 'mdi-account-hard-hat',
    routeName: 'fortnight_management',
  },
  supplier_invoices: {
    key: 'supplier_invoices',
    labelKey: 'ai_img_extract_mod_supplier_invoices',
    accent: '#E65100',
    gradient: 'linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%)',
    icon: 'mdi-file-document-outline',
    routeName: 'list_supplier_invoice',
  },
  client_invoices: {
    key: 'client_invoices',
    labelKey: 'ai_img_extract_mod_client_invoices',
    accent: '#00838F',
    gradient: 'linear-gradient(135deg, #006064 0%, #00838F 40%, #26C6DA 100%)',
    icon: 'mdi-receipt-text-outline',
    routeName: 'list_client_invoice',
  },
  supplier_payments: {
    key: 'supplier_payments',
    labelKey: 'ai_img_extract_mod_supplier_payments',
    accent: '#E65100',
    gradient: 'linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%)',
    icon: 'mdi-cash-minus',
    routeName: 'supplier_settlement',
  },
  client_payments: {
    key: 'client_payments',
    labelKey: 'ai_img_extract_mod_client_payments',
    accent: '#00838F',
    gradient: 'linear-gradient(135deg, #006064 0%, #00838F 40%, #26C6DA 100%)',
    icon: 'mdi-cash-plus',
    routeName: 'client_settlement',
  },
});

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  draft: { type: Object, default: null },
  aiMessageId: { type: [Number, String], default: null },
  modulesMeta: { type: Array, default: () => [] },
  options: { type: Object, default: () => ({}) },
  loadingOptions: { type: Boolean, default: false },
  analyzing: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  errorMessage: { type: String, default: '' },
  fieldErrors: { type: Object, default: () => ({}) },
});

const emit = defineEmits([
  'update:modelValue',
  'switch-module',
  'reanalyze',
  'save',
  'navigate',
]);

const { t, locale } = useI18n();
const theme = useTheme();
const display = useDisplay();
const store = useAiChat();
const auth = useAuth();
const main = useMain();
const warehouseStore = useWarehouse();
const chargeCatStore = useChargeCategory();
const detailChargeCatStore = useDetailChargeCategory();
const shippingCatStore = useShippingCategory();
const detailShippingCatStore = useDetailShippingCategory();
const prodCatStore = useProductionCategory();
const detailProdCatStore = useDetailProductionCategory();
const workforceStore = useWorkforce();
const corporalStore = useCorporal();
const sectionStore = useSection();
const bankNameStore = useBankName();
const companySettingsStore = useCompanySettings();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 960);
const lang = computed(() => main.lang?.code || String(locale.value || 'en').slice(0, 2));
const currencyLabel = computed(() => main.currency || 'MAD');

const selectedModule = ref('charges');
const reanalyzeInstruction = ref('');
const activeImageIndex = ref(0);
const imageZoom = ref(100);
const imageRotation = ref(0);
const loadingImagePreview = ref(false);
let lineUidCounter = 1;

function nextUid() {
  lineUidCounter += 1;
  return `ext_${Date.now()}_${lineUidCounter}`;
}

function todayYmd() {
  return new Date().toISOString().slice(0, 10);
}

function inferFortnightPeriod(ymd) {
  const day = Number(String(ymd || '').slice(8, 10));
  if (!Number.isFinite(day) || day <= 0) return 'Q1';
  return day <= 15 ? 'Q1' : 'Q2';
}

function createEmptyDetailLine(moduleKey) {
  const base = {
    _uid: nextUid(),
    article_description: '',
    stockable_type: 'FishType',
    stockable_id: null,
    package_type_id: null,
    nbr_box: null,
    weight: null,
    weight_invoice: null,
    unit_price: null,
    total_price: null,
    warehouse_id: null,
    warehouse_operation: moduleKey === 'shippings' ? 'stock_out' : 'stock_in',
    selected_balance_id: null,
    entry_bon: null,
  };
  if (moduleKey === 'charges') {
    return { ...base, detail_charge_category_id: null };
  }
  if (moduleKey === 'shippings') {
    return { ...base, detail_shipping_category_id: null };
  }
  return { ...base, detail_production_category_id: null, truck_id: null };
}

function createEmptyFortnightRow(defaultDate = null) {
  const d = defaultDate || todayYmd();
  return {
    _uid: nextUid(),
    workforce_id: null,
    date: d,
    price: 0,
    assignment_type: 'section',
    section_id: null,
    corporal_id: null,
    is_fixed_price: false,
    fortnight_period: inferFortnightPeriod(d),
  };
}

function createEmptyInvoiceItem() {
  return {
    _uid: nextUid(),
    designation: '',
    quantity: 1,
    unit: 'Kg',
    unit_price: 0,
    notes: '',
  };
}

function defaultFormForModule(mod) {
  const defaultTva = Number(props.options?.default_tva_rate ?? companySettingsStore.defaultTvaRate ?? 0);
  switch (mod) {
    case 'charges':
      return {
        date: todayYmd(),
        charge_category_id: null,
        supplier_id: null,
        fishery_id: null,
        ship_id: null,
        origin_id: null,
        truck_ids: [],
        reception_tracking_number: [],
        tracking_onp_numbers: [],
        description: '',
        tva_rate: defaultTva,
        details: [createEmptyDetailLine('charges')],
      };
    case 'shippings':
      return {
        date: todayYmd(),
        shipping_category_id: null,
        client_id: null,
        direction: 'local',
        fishery_id: null,
        ship_id: null,
        origin_id: null,
        truck_ids: [],
        shipping_tracking_number: [],
        tracking_onp_numbers: [],
        description: '',
        tva_rate: defaultTva,
        details: [createEmptyDetailLine('shippings')],
      };
    case 'production':
      return {
        date: todayYmd(),
        production_category_id: null,
        production_type: 'standard',
        charge_id: null,
        supplier_id: null,
        client_id: null,
        fishery_id: null,
        ship_id: null,
        origin_id: null,
        reception_tracking_number: [],
        production_tracking_number: [],
        tracking_onp_numbers: [],
        details: [createEmptyDetailLine('production')],
      };
    case 'fortnight':
      return {
        rows: [createEmptyFortnightRow()],
      };
    case 'supplier_invoices':
      return {
        date: todayYmd(),
        supplier_id: null,
        type_invoice: 'local',
        tracking_numbers: [],
        tax_percentage: defaultTva,
        due_date: null,
        payment_delay_days: null,
        charge_ids: [],
        production_ids: [],
        spare_part_items: [],
        record_stock_movement: false,
      };
    case 'client_invoices':
      return {
        date: todayYmd(),
        client_id: null,
        type_invoice: 'local',
        tracking_numbers: [],
        tax_percentage: defaultTva,
        due_date: null,
        payment_delay_days: null,
        shipping_ids: [],
        production_ids: [],
        spare_part_items: [],
        record_stock_movement: false,
      };
    case 'supplier_payments':
      return {
        date: todayYmd(),
        supplier_id: null,
        supplier_invoice_id: null,
        payment_type: 'cash',
        amount: null,
        bank_name: '',
        reference: '',
        due_date: null,
        notes: '',
      };
    case 'client_payments':
      return {
        date: todayYmd(),
        client_id: null,
        client_invoice_id: null,
        payment_type: 'cash',
        amount: null,
        bank_name: '',
        reference: '',
        due_date: null,
        notes: '',
      };
    default:
      return defaultFormForModule('charges');
  }
}

const form = reactive(defaultFormForModule('charges'));

function hydrateFormFromDraft(mod, rawData) {
  const base = defaultFormForModule(mod);
  const src = rawData && typeof rawData === 'object' ? rawData : {};

  for (const key of Object.keys(form)) {
    delete form[key];
  }
  Object.assign(form, base);

  for (const [k, v] of Object.entries(src)) {
    if (v === undefined) continue;
    if (k === 'details' && Array.isArray(v)) {
      form.details = v.length > 0
        ? v.map((d) => ({ ...createEmptyDetailLine(mod), ...d, _uid: nextUid() }))
        : [createEmptyDetailLine(mod)];
    } else if (k === 'rows' && Array.isArray(v)) {
      form.rows = v.length > 0
        ? v.map((r) => {
            const empty = createEmptyFortnightRow(r?.date);
            const assignType = r?.assignment_type || (r?.corporal_id && !r?.section_id ? 'corporal' : 'section');
            return {
              ...empty,
              ...r,
              assignment_type: assignType,
              fortnight_period: r?.fortnight_period || inferFortnightPeriod(r?.date || empty.date),
              _uid: nextUid(),
            };
          })
        : [createEmptyFortnightRow()];
    } else if (k === 'spare_part_items' && Array.isArray(v)) {
      form.spare_part_items = v.map((it) => ({ ...createEmptyInvoiceItem(), ...it, _uid: nextUid() }));
    } else if (Array.isArray(base[k])) {
      form[k] = Array.isArray(v) ? [...v] : (v ? [v] : []);
    } else {
      form[k] = v;
    }
  }
}

/* ── Active Module Meta & Colors (CLAUDE.md exact hex) ── */
const activeMeta = computed(() => {
  const meta = MODULE_META[selectedModule.value] || MODULE_META.charges;
  if (props.draft?.module === selectedModule.value && props.draft?.accent_color && props.draft?.hero_gradient) {
    return {
      ...meta,
      accent: props.draft.accent_color,
      gradient: props.draft.hero_gradient,
      icon: props.draft.icon || meta.icon,
      routeName: props.draft.route_name || meta.routeName,
    };
  }
  return meta;
});

const moduleAccent = computed(() => activeMeta.value.accent);
const isSaved = computed(() => String(props.draft?.status || '').toLowerCase() === 'saved');
const savedRecordsList = computed(() => (Array.isArray(props.draft?.saved_records) ? props.draft.saved_records : []));

const activeModuleCanSave = computed(() => {
  if (selectedModule.value === props.draft?.module) {
    if (props.draft?.can_save === false) return false;
  }
  const modMeta = (Array.isArray(props.modulesMeta) ? props.modulesMeta : []).find(
    (m) => m && m.module_key === selectedModule.value
  );
  if (modMeta && modMeta.can_save !== undefined) {
    return Boolean(modMeta.can_save);
  }
  return props.draft?.module === selectedModule.value ? props.draft?.can_save !== false : true;
});

const moduleSelectItems = computed(() =>
  Object.values(MODULE_META).map((m) => ({
    title: t(m.labelKey),
    value: m.key,
    accent: m.accent,
    icon: m.icon,
  }))
);

/* ── Source Image Preview State ── */
const sourceImages = computed(() => {
  const fromDraft = Array.isArray(props.draft?.attachments) ? props.draft.attachments.filter((a) => a?.uuid) : [];
  if (fromDraft.length > 0) return fromDraft;
  const uuids = Array.isArray(props.draft?.attachment_uuids) ? props.draft.attachment_uuids.filter(Boolean) : [];
  return uuids.map((uuid, idx) => ({
    uuid,
    original_name: `${t('ai_img_extract_source_image')} #${idx + 1}`,
    preview_url: `/api/ai/attachments/${encodeURIComponent(uuid)}/preview`,
    kind: 'image',
  }));
});

const attachmentUuidsList = computed(() => sourceImages.value.map((img) => img.uuid).filter(Boolean));
const activeImage = computed(() => sourceImages.value[activeImageIndex.value] || sourceImages.value[0] || null);
const activeImageUrl = computed(() => {
  const uuid = activeImage.value?.uuid;
  return uuid ? (store.attachmentBlobCache[uuid] || null) : null;
});

const imageTransformStyle = computed(() => ({
  width: `${imageZoom.value}%`,
  maxWidth: imageZoom.value <= 100 ? '100%' : 'none',
  transform: `rotate(${imageRotation.value}deg)`,
}));

function adjustZoom(delta) {
  imageZoom.value = Math.max(50, Math.min(250, imageZoom.value + delta));
}

function resetImageView() {
  imageZoom.value = 100;
  imageRotation.value = 0;
}

function selectImage(idx) {
  activeImageIndex.value = idx;
  resetImageView();
}

async function ensureImagesLoaded() {
  if (!sourceImages.value.length) return;
  const active = activeImage.value;
  if (active?.uuid && !store.attachmentBlobCache[active.uuid]) {
    loadingImagePreview.value = true;
    try {
      await store.loadAttachmentPreviewUrl({ ...active, kind: 'image' });
    } finally {
      loadingImagePreview.value = false;
    }
  }
  for (const img of sourceImages.value) {
    if (img?.uuid && !store.attachmentBlobCache[img.uuid]) {
      store.loadAttachmentPreviewUrl({ ...img, kind: 'image' });
    }
  }
}

/* ── Confidence, Warnings, Entity Matches, Field Errors ── */
const confidencePercent = computed(() => {
  const c = props.draft?.confidence;
  if (c === null || c === undefined || Number.isNaN(Number(c))) return null;
  const val = Number(c);
  return Math.round(val <= 1 ? val * 100 : val);
});

const confidenceChipColor = computed(() => {
  if (confidencePercent.value === null) return '#42A5F5';
  if (confidencePercent.value >= 80) return 'success';
  if (confidencePercent.value >= 50) return 'warning';
  return 'error';
});

const warningItems = computed(() =>
  Array.isArray(props.draft?.warnings) ? props.draft.warnings.filter(Boolean) : []
);

const missingFieldsList = computed(() =>
  Array.isArray(props.draft?.missing_required_fields) ? props.draft.missing_required_fields.filter(Boolean) : []
);

const entityMatchChips = computed(() => {
  const em = props.draft?.entity_matches;
  if (!em || typeof em !== 'object') return [];
  const chips = [];

  const pushMatchChip = (label, info) => {
    if (!info || typeof info !== 'object' || Array.isArray(info)) return;
    const rawText = String(info.raw_text ?? info.raw ?? '').trim();
    const matched = Boolean(info.matched_id);
    if (!matched && !rawText) return;
    const val = info.matched_label || rawText || `#${info.matched_id}`;
    chips.push({ label, value: val, matched });
  };

  for (const [field, info] of Object.entries(em)) {
    if (!info) continue;
    if (field === 'truck_ids' && Array.isArray(info)) {
      info.forEach((tm, idx) => pushMatchChip(`truck #${idx + 1}`, tm));
      continue;
    }
    if ((field === 'details' || field === 'rows') && Array.isArray(info)) {
      info.forEach((nested, idx) => {
        if (!nested || typeof nested !== 'object' || Array.isArray(nested)) return;
        for (const [subKey, subInfo] of Object.entries(nested)) {
          pushMatchChip(`#${idx + 1} ${subKey}`, subInfo);
        }
      });
      continue;
    }
    pushMatchChip(field, info);
  }
  return chips.slice(0, 12);
});

const isSavingInFlight = computed(() => Boolean(props.saving || store.imageExtractionSaving));
const isConflictAlert = computed(() => Number(store.imageExtractionLastStatus) === 409 || (isSaved.value && Boolean(props.errorMessage)));

const flatFieldErrors = computed(() => {
  const errs = props.fieldErrors;
  if (!errs || typeof errs !== 'object') return [];
  const list = [];
  for (const [k, v] of Object.entries(errs)) {
    const label = k === 'draft_uuid' ? t('ai_img_extract_draft_id_label') : k;
    if (Array.isArray(v)) {
      v.forEach((msg) => list.push(`${label}: ${msg}`));
    } else if (v) {
      list.push(`${label}: ${String(v)}`);
    }
  }
  return list;
});

/* ── Reference Option Catalogs (Merged API Options + Pinia Reference Stores) ── */
function localizedName(item) {
  if (!item) return '';
  return item[`name_${lang.value}`] || item.name_fr || item.name_en || item.name || item.full_name || item.registration_plate || `#${item.id}`;
}

function mergeCatalog(optList, storeList, mapFn = (x) => ({ title: localizedName(x), value: x.id, raw: x })) {
  const src = Array.isArray(optList) && optList.length > 0 ? optList : (Array.isArray(storeList) ? storeList : []);
  return src.map(mapFn);
}

const chargeCategoryItems = computed(() => mergeCatalog(props.options?.charge_categories, chargeCatStore.list));
const shippingCategoryItems = computed(() => mergeCatalog(props.options?.shipping_categories, shippingCatStore.list));
const productionCategoryItems = computed(() => mergeCatalog(props.options?.production_categories, prodCatStore.list));

function mergeDetailCategoriesWithStore(optList, storeList) {
  const storeById = new Map();
  (Array.isArray(storeList) ? storeList : []).forEach((item) => {
    if (item && item.id != null) storeById.set(Number(item.id), item);
  });
  if (Array.isArray(optList) && optList.length > 0) {
    return optList.map((item) => {
      const storeRec = storeById.get(Number(item.id));
      if (!storeRec) return item;
      return {
        ...storeRec,
        ...item,
        allowed_stock_regimes: item.allowed_stock_regimes !== undefined
          ? item.allowed_stock_regimes
          : storeRec.allowed_stock_regimes,
      };
    });
  }
  return Array.isArray(storeList) ? storeList : [];
}

const rawDetailChargeCats = computed(() =>
  mergeDetailCategoriesWithStore(props.options?.detail_charge_categories, detailChargeCatStore.list)
);
const filteredDetailChargeCategoryItems = computed(() => {
  const catId = form.charge_category_id ? Number(form.charge_category_id) : null;
  const list = catId
    ? rawDetailChargeCats.value.filter((d) => Number(d.charge_category_id) === catId)
    : rawDetailChargeCats.value;
  return list.map((d) => ({ title: localizedName(d), value: d.id, raw: d }));
});

const rawDetailShippingCats = computed(() =>
  mergeDetailCategoriesWithStore(props.options?.detail_shipping_categories, detailShippingCatStore.list)
);
const filteredDetailShippingCategoryItems = computed(() => {
  const catId = form.shipping_category_id ? Number(form.shipping_category_id) : null;
  const list = catId
    ? rawDetailShippingCats.value.filter((d) => Number(d.shipping_category_id) === catId)
    : rawDetailShippingCats.value;
  return list.map((d) => ({ title: localizedName(d), value: d.id, raw: d }));
});

const rawDetailProdCats = computed(() =>
  mergeDetailCategoriesWithStore(props.options?.detail_production_categories, detailProdCatStore.list)
);
const filteredDetailProductionCategoryItems = computed(() => {
  const catId = form.production_category_id ? Number(form.production_category_id) : null;
  const list = catId
    ? rawDetailProdCats.value.filter((d) => Number(d.production_category_id) === catId)
    : rawDetailProdCats.value;
  return list.map((d) => ({ title: localizedName(d), value: d.id, raw: d }));
});

const supplierItems = computed(() => mergeCatalog(props.options?.suppliers, auth.supplier?.list, (s) => ({ title: s.name || `#${s.id}`, value: s.id })));
const clientItems = computed(() => mergeCatalog(props.options?.clients, auth.client?.list, (c) => ({ title: c.name || `#${c.id}`, value: c.id })));
const fisheryItems = computed(() => mergeCatalog(props.options?.fisheries, auth.fishery?.list, (f) => ({ title: f.name || `#${f.id}`, value: f.id })));
const shipItems = computed(() => mergeCatalog(props.options?.ships, auth.ship?.list, (s) => ({ title: s.name || `#${s.id}`, value: s.id })));
const originItems = computed(() => mergeCatalog(props.options?.origins, auth.origin?.list, (o) => ({ title: o.name || `#${o.id}`, value: o.id })));
const truckItems = computed(() => mergeCatalog(props.options?.trucks, auth.truck?.list, (tr) => ({ title: tr.registration_plate || tr.name || `#${tr.id}`, value: tr.id })));
const packageTypeItems = computed(() => mergeCatalog(props.options?.package_types, auth.package_type?.list));

const rawMerchandiseWarehouses = computed(() => {
  const storeList = (warehouseStore.list?.length ? warehouseStore.list : (auth.warehouse?.list || []))
    .filter((w) => w && String(w.stock_type || '').toLowerCase() !== 'spare_parts');
  const storeById = new Map();
  storeList.forEach((w) => {
    if (w && w.id != null) storeById.set(Number(w.id), w);
  });

  if (Array.isArray(props.options?.warehouses) && props.options.warehouses.length > 0) {
    return props.options.warehouses
      .filter((w) => w && String(w.stock_type || '').toLowerCase() !== 'spare_parts')
      .map((w) => {
        const storeRec = storeById.get(Number(w.id));
        if (!storeRec) return w;
        return {
          ...storeRec,
          ...w,
          stock_type: w.stock_type !== undefined ? w.stock_type : storeRec.stock_type,
          warehouse_type: w.warehouse_type !== undefined ? w.warehouse_type : storeRec.warehouse_type,
          is_carton_source: w.is_carton_source !== undefined ? w.is_carton_source : storeRec.is_carton_source,
        };
      });
  }
  return storeList;
});

const warehouseItems = computed(() =>
  rawMerchandiseWarehouses.value.map((w) => ({ title: w.name || `#${w.id}`, value: w.id, raw: w }))
);

function getLineAllowedStockRegimes(mod, line) {
  const cat = findDetailCategoryObj(mod, line);
  return normalizeAllowedStockRegimes(cat?.allowed_stock_regimes);
}

function getLineRegimeHintText(mod, line) {
  const regimes = getLineAllowedStockRegimes(mod, line);
  if (!regimes.length) return '';
  const labels = regimes.map((r) => getStockRegimeMeta(r, t).title);
  return `${t('warehouse_filtered_by_regime_hint')}: ${labels.join(', ')}`;
}

function getWarehouseItemsForLine(mod, line) {
  const allowedRegimes = getLineAllowedStockRegimes(mod, line);
  const filtered = filterWarehousesByAllowedStockRegimes(
    rawMerchandiseWarehouses.value,
    allowedRegimes,
    { preserveWarehouseId: line?.warehouse_id ?? null }
  );
  return filtered.map((w) => ({
    title: w._preservedOutsideRegime
      ? `${w.name || '#' + w.id} (${t('historical_warehouse_outside_regime')})`
      : (w.name || `#${w.id}`),
    value: w.id,
    raw: w,
  }));
}

function getStockableItems(articleType) {
  if (articleType === 'GuanoType') {
    return mergeCatalog(props.options?.guano_types, auth.guano_type?.list);
  }
  if (articleType === 'PackageType') {
    return packageTypeItems.value;
  }
  return mergeCatalog(props.options?.fish_types, auth.fish_type?.list);
}

const rawWorkforces = computed(() =>
  Array.isArray(props.options?.workforces) && props.options.workforces.length > 0
    ? props.options.workforces
    : (workforceStore.list || [])
);
const workforceItems = computed(() =>
  rawWorkforces.value.map((w) => ({
    title: w.matricule ? `${w.full_name} (${w.matricule})` : (w.full_name || `#${w.id}`),
    value: w.id,
    raw: w,
  }))
);
const sectionItems = computed(() => mergeCatalog(props.options?.sections, sectionStore.list, (s) => ({ title: s.name || `#${s.id}`, value: s.id })));
const corporalItems = computed(() => mergeCatalog(props.options?.corporals, corporalStore.list, (c) => ({ title: c.full_name || c.name || `#${c.id}`, value: c.id })));
const bankNameItems = computed(() => {
  const src = Array.isArray(props.options?.bank_names) && props.options.bank_names.length > 0
    ? props.options.bank_names
    : (bankNameStore.list || []);
  return src.map((b) => (typeof b === 'string' ? b : (b.name || ''))).filter(Boolean);
});

const directionItems = computed(() => [
  { title: t('local'), value: 'local' },
  { title: t('export'), value: 'export' },
]);

const productionTypeItems = computed(() => [
  { title: t('intern'), value: 'intern' },
  { title: t('extern'), value: 'extern' },
  { title: t('standard'), value: 'standard' },
  { title: t('sous_traitance'), value: 'sous_traitance' },
  { title: t('guano'), value: 'guano' },
]);

const fortnightPeriodItems = computed(() => [
  { title: 'Q1', value: 'Q1' },
  { title: 'Q2', value: 'Q2' },
]);

const invoiceTypeItems = computed(() => [
  { title: t('local'), value: 'local' },
  { title: t('export'), value: 'export' },
]);

const paymentTypeItems = computed(() => [
  { title: t('cash'), value: 'cash' },
  { title: t('check'), value: 'check' },
  { title: t('bank_transfer'), value: 'bank_transfer' },
  { title: t('bill_of_exchange'), value: 'bill_of_exchange' },
  { title: t('offset'), value: 'offset' },
]);

function paymentTypeLabel(val) {
  const found = paymentTypeItems.value.find((p) => p.value === val);
  return found ? found.title : (val || '—');
}

const uninvoicedChargeItems = computed(() => {
  const list = Array.isArray(props.options?.uninvoiced_charges) ? props.options.uninvoiced_charges : [];
  const supId = form.supplier_id ? Number(form.supplier_id) : null;
  const filtered = supId ? list.filter((c) => !c.supplier_id || Number(c.supplier_id) === supId) : list;
  return filtered.map((c) => ({
    title: c.label || `#${c.id} · ${c.date || ''} · ${formatNum(c.total_price)} ${currencyLabel.value}`,
    value: c.id,
    raw: c,
  }));
});

const uninvoicedShippingItems = computed(() => {
  const list = Array.isArray(props.options?.uninvoiced_shippings) ? props.options.uninvoiced_shippings : [];
  const cliId = form.client_id ? Number(form.client_id) : null;
  const filtered = cliId ? list.filter((s) => !s.client_id || Number(s.client_id) === cliId) : list;
  return filtered.map((s) => ({
    title: s.label || `#${s.id} · ${s.date || ''} · ${formatNum(s.total_price)} ${currencyLabel.value}`,
    value: s.id,
    raw: s,
  }));
});

const uninvoicedProductionItems = computed(() => {
  const list = Array.isArray(props.options?.uninvoiced_productions) ? props.options.uninvoiced_productions : [];
  return list.map((p) => ({
    title: p.label || `#${p.id} · ${p.date || ''} · ${formatNum(p.total_price)} ${currencyLabel.value}`,
    value: p.id,
    raw: p,
  }));
});

const unpaidInvoiceItems = computed(() => {
  const list = Array.isArray(props.options?.invoices)
    ? props.options.invoices
    : (Array.isArray(props.options?.unpaid_invoices) ? props.options.unpaid_invoices : []);
  const partnerId = selectedModule.value === 'supplier_payments'
    ? (form.supplier_id ? Number(form.supplier_id) : null)
    : (form.client_id ? Number(form.client_id) : null);
  const filtered = partnerId
    ? list.filter((inv) => {
        const invPartnerId = Number(inv.supplier_id ?? inv.client_id ?? 0);
        return !invPartnerId || invPartnerId === partnerId;
      })
    : list;
  return filtered.map((inv) => ({
    title: inv.label || `#${inv.id} · ${(inv.tracking_numbers || []).join(', ')} · ${formatNum(inv.remaining_amount ?? inv.total_ttc ?? inv.total_price)} ${currencyLabel.value}`,
    value: inv.id,
    raw: inv,
  }));
});

/* ── Detail Line & Stage 7 Lot Helpers ── */
function findDetailCategoryObj(mod, line) {
  if (mod === 'charges' && line.detail_charge_category_id) {
    return rawDetailChargeCats.value.find((c) => Number(c.id) === Number(line.detail_charge_category_id)) || null;
  }
  if (mod === 'shippings' && line.detail_shipping_category_id) {
    return rawDetailShippingCats.value.find((c) => Number(c.id) === Number(line.detail_shipping_category_id)) || null;
  }
  if (mod === 'production' && line.detail_production_category_id) {
    return rawDetailProdCats.value.find((c) => Number(c.id) === Number(line.detail_production_category_id)) || null;
  }
  return null;
}

function resolveLineArticleType(mod, line) {
  const cat = findDetailCategoryObj(mod, line);
  if (cat?.article_type) return cat.article_type;
  return line.stockable_type || (line.article_description && !line.stockable_id ? 'text' : 'FishType');
}

function isLineStockOut(mod, line) {
  const cat = findDetailCategoryObj(mod, line);
  if (cat) {
    return Boolean(cat.allow_warehouse) && String(cat.warehouse_operation || '').toLowerCase() === 'stock_out';
  }
  return String(line.warehouse_operation || '').toLowerCase() === 'stock_out';
}

function onDetailCategorySelected(mod, line) {
  const cat = findDetailCategoryObj(mod, line);
  if (!cat) return;
  line.stockable_type = cat.article_type === 'text' ? null : (cat.article_type || 'FishType');
  line.warehouse_operation = cat.allow_warehouse ? (cat.warehouse_operation || null) : null;
  if (cat.article_type === 'text') {
    line.stockable_id = null;
    line.selected_balance_id = null;
    line.entry_bon = null;
  }
  const allowedRegimes = normalizeAllowedStockRegimes(cat.allowed_stock_regimes);
  if (line.warehouse_id != null && allowedRegimes.length > 0) {
    const whObj = rawMerchandiseWarehouses.value.find((w) => Number(w.id) === Number(line.warehouse_id));
    if (!isWarehouseAllowedByStockRegimes(whObj, allowedRegimes)) {
      line.warehouse_id = null;
      if (isLineStockOut(mod, line)) {
        line.selected_balance_id = null;
        line.entry_bon = null;
      }
    }
  }
}

function onLineStockableChanged(mod, line) {
  const resolvedType = resolveLineArticleType(mod, line);
  line.stockable_type = line.stockable_id && resolvedType && resolvedType !== 'text' ? resolvedType : null;
  line.selected_balance_id = null;
  line.entry_bon = null;
}

function onLineLotSelected(line, lot) {
  if (!lot) {
    line.entry_bon = null;
    return;
  }
  line.selected_balance_id = Number(lot.id);
  line.entry_bon = lot.bonDisplay || lot.entry_bon || null;
  if (lot.warehouse_id) {
    line.warehouse_id = Number(lot.warehouse_id);
  }
}

function computeLocalLotDeductions(currentIdx) {
  const map = {};
  const lines = Array.isArray(form.details) ? form.details : [];
  lines.forEach((ln, i) => {
    if (i === currentIdx) return;
    const balId = Number(ln?.selected_balance_id || 0);
    if (!balId) return;
    const qty = ln.stockable_type === 'PackageType' ? Number(ln.nbr_box || 0) : Number(ln.weight || 0);
    if (qty > 0) {
      map[balId] = (map[balId] || 0) + qty;
    }
  });
  return map;
}

function recalcLineTotal(line) {
  const up = Number(line.unit_price || 0);
  if (!Number.isFinite(up) || up <= 0) return;
  const qty = Number(line.weight || 0) > 0 ? Number(line.weight) : Number(line.nbr_box || 0);
  if (qty > 0) {
    line.total_price = Math.round(qty * up * 100) / 100;
  }
}

function addDetailLine(mod) {
  if (!Array.isArray(form.details)) form.details = [];
  form.details.push(createEmptyDetailLine(mod));
}

function removeDetailLine(idx) {
  if (!Array.isArray(form.details)) return;
  form.details.splice(idx, 1);
  if (form.details.length === 0) {
    form.details.push(createEmptyDetailLine(selectedModule.value));
  }
}

/* ── Fortnight Row Helpers ── */
function addFortnightRow() {
  if (!Array.isArray(form.rows)) form.rows = [];
  const lastDate = form.rows[form.rows.length - 1]?.date || todayYmd();
  form.rows.push(createEmptyFortnightRow(lastDate));
}

function removeFortnightRow(idx) {
  if (!Array.isArray(form.rows) || form.rows.length <= 1) return;
  form.rows.splice(idx, 1);
}

function onFortnightAssignmentSwitch(row) {
  if (row.assignment_type === 'section') {
    row.corporal_id = null;
  } else {
    row.section_id = null;
  }
}

function onFortnightWorkerChanged(row) {
  if (!row.is_fixed_price) return;
  const wf = rawWorkforces.value.find((w) => Number(w.id) === Number(row.workforce_id));
  if (wf && wf.fixed_daily_pay && wf.daily_price != null) {
    row.price = Number(wf.daily_price);
  }
}

function onFortnightFixedToggle(row) {
  if (row.is_fixed_price && row.workforce_id) {
    const wf = rawWorkforces.value.find((w) => Number(w.id) === Number(row.workforce_id));
    if (wf && wf.daily_price != null) {
      row.price = Number(wf.daily_price);
    }
  }
}

function onFortnightDateChanged(row) {
  if (row.date) {
    row.fortnight_period = inferFortnightPeriod(row.date);
  }
}

/* ── Invoice Item Helpers ── */
function addInvoiceItem() {
  if (!Array.isArray(form.spare_part_items)) form.spare_part_items = [];
  form.spare_part_items.push(createEmptyInvoiceItem());
}

function removeInvoiceItem(idx) {
  if (!Array.isArray(form.spare_part_items)) return;
  form.spare_part_items.splice(idx, 1);
}

/* ── Live Totals Computations ── */
const detailsTotalWeight = computed(() =>
  (Array.isArray(form.details) ? form.details : []).reduce((s, d) => s + (Number(d.weight) || 0), 0)
);
const detailsSubtotalHt = computed(() =>
  (Array.isArray(form.details) ? form.details : []).reduce((s, d) => s + (Number(d.total_price) || 0), 0)
);
const detailsTvaAmount = computed(() => {
  const rate = Number(form.tva_rate || 0);
  return Math.round(((detailsSubtotalHt.value * rate) / 100) * 100) / 100;
});
const detailsTotalTtc = computed(() => Math.round((detailsSubtotalHt.value + detailsTvaAmount.value) * 100) / 100);

const fortnightTotalPay = computed(() =>
  (Array.isArray(form.rows) ? form.rows : []).reduce((s, r) => s + (Number(r.price) || 0), 0)
);

const invoicePreviewHt = computed(() => {
  let sum = 0;
  if (selectedModule.value === 'supplier_invoices') {
    const selectedCharges = new Set((form.charge_ids || []).map(Number));
    for (const c of (props.options?.uninvoiced_charges || [])) {
      if (selectedCharges.has(Number(c.id))) sum += Number(c.total_price || 0);
    }
  } else if (selectedModule.value === 'client_invoices') {
    const selectedShippings = new Set((form.shipping_ids || []).map(Number));
    for (const s of (props.options?.uninvoiced_shippings || [])) {
      if (selectedShippings.has(Number(s.id))) sum += Number(s.total_price || 0);
    }
  }
  const selectedProds = new Set((form.production_ids || []).map(Number));
  for (const p of (props.options?.uninvoiced_productions || [])) {
    if (selectedProds.has(Number(p.id))) sum += Number(p.total_price || 0);
  }
  for (const it of (form.spare_part_items || [])) {
    sum += (Number(it.quantity) || 0) * (Number(it.unit_price) || 0);
  }
  return Math.round(sum * 100) / 100;
});

const invoicePreviewTva = computed(() => {
  const rate = Number(form.tax_percentage || 0);
  return Math.round(((invoicePreviewHt.value * rate) / 100) * 100) / 100;
});

const invoicePreviewTtc = computed(() => Math.round((invoicePreviewHt.value + invoicePreviewTva.value) * 100) / 100);

/* ── Submit Readiness Check ── */
const canSubmitForm = computed(() => {
  if (isSaved.value) return false;
  if (!activeModuleCanSave.value) return false;
  switch (selectedModule.value) {
    case 'charges':
      return Boolean(
        form.date
        && form.charge_category_id
        && Array.isArray(form.details)
        && form.details.length > 0
        && form.details.every((d) => Boolean(d?.detail_charge_category_id))
      );
    case 'shippings':
      return Boolean(
        form.date
        && form.shipping_category_id
        && Array.isArray(form.details)
        && form.details.length > 0
        && form.details.every((d) => Boolean(d?.detail_shipping_category_id))
      );
    case 'production':
      return Boolean(
        form.date
        && form.production_category_id
        && Array.isArray(form.details)
        && form.details.length > 0
        && form.details.every((d) => Boolean(d?.detail_production_category_id))
      );
    case 'fortnight':
      return Boolean(
        Array.isArray(form.rows)
        && form.rows.length > 0
        && form.rows.every((r) => {
          const hasWorkforce = Boolean(r?.workforce_id);
          const hasDate = Boolean(r?.date);
          const priceValid =
            r?.price !== '' &&
            r?.price !== null &&
            r?.price !== undefined &&
            Number.isFinite(Number(r.price)) &&
            Number(r.price) >= 0;
          const hasSection = Boolean(r?.section_id);
          const hasCorporal = Boolean(r?.corporal_id);
          const validAssignment = r?.assignment_type === 'corporal'
            ? (hasCorporal && !hasSection)
            : (hasSection && !hasCorporal);
          return hasWorkforce && hasDate && priceValid && validAssignment;
        })
      );
    case 'supplier_invoices':
      return Boolean(
        form.date
        && form.supplier_id
        && Array.isArray(form.tracking_numbers) && form.tracking_numbers.length > 0
        && (
          (form.charge_ids?.length > 0)
          || (form.production_ids?.length > 0)
          || (form.spare_part_items?.some((it) => String(it.designation || '').trim() !== ''))
        )
      );
    case 'client_invoices':
      return Boolean(
        form.date
        && form.client_id
        && Array.isArray(form.tracking_numbers) && form.tracking_numbers.length > 0
        && (
          (form.shipping_ids?.length > 0)
          || (form.production_ids?.length > 0)
          || (form.spare_part_items?.some((it) => String(it.designation || '').trim() !== ''))
        )
      );
    case 'supplier_payments':
      return Boolean(form.date && form.supplier_id && form.payment_type && Number(form.amount) > 0);
    case 'client_payments':
      return Boolean(form.date && form.client_id && form.payment_type && Number(form.amount) > 0);
    default:
      return false;
  }
});

/* ── Build Clean Payload & Emit Events ── */
function buildCleanPayload() {
  const raw = JSON.parse(JSON.stringify(form));
  const mod = selectedModule.value;
  if (Array.isArray(raw.details)) {
    raw.details = raw.details.map((line) => {
      const { _uid, ...rest } = line;
      const resolvedType = resolveLineArticleType(mod, line);
      if (rest.stockable_id && resolvedType && resolvedType !== 'text') {
        rest.stockable_type = resolvedType;
      } else {
        rest.stockable_type = null;
        rest.stockable_id = null;
      }
      if (rest.warehouse_id && !rest.warehouse_operation) {
        const cat = findDetailCategoryObj(mod, line);
        rest.warehouse_operation = cat?.warehouse_operation || (mod === 'shippings' ? 'stock_out' : 'stock_in');
      }
      if (mod === 'production') {
        delete rest.weight_invoice;
      }
      return rest;
    });
  }
  if (mod === 'production') {
    delete raw.truck_ids;
    delete raw.description;
  }
  if (Array.isArray(raw.rows)) {
    raw.rows = raw.rows.map(({ _uid, ...rest }) => ({
      ...rest,
      section_id: rest.assignment_type === 'section' ? (rest.section_id || null) : null,
      corporal_id: rest.assignment_type === 'corporal' ? (rest.corporal_id || null) : null,
    }));
  }
  if (Array.isArray(raw.spare_part_items)) {
    raw.spare_part_items = raw.spare_part_items
      .filter((it) => String(it.designation || '').trim() !== '')
      .map(({ _uid, ...rest }) => rest);
  }
  return raw;
}

function submitSave() {
  if (!canSubmitForm.value || isSavingInFlight.value) return;
  emit('save', {
    draftUuid: props.draft?.draft_uuid ?? '',
    aiMessageId: props.aiMessageId ?? null,
    module: selectedModule.value,
    attachmentUuids: attachmentUuidsList.value,
    formData: buildCleanPayload(),
  });
}

function handleReanalyze() {
  if (props.analyzing || isSaved.value || isSavingInFlight.value || !attachmentUuidsList.value.length) return;
  emit('reanalyze', {
    attachmentUuids: attachmentUuidsList.value,
    targetModule: selectedModule.value,
    prompt: reanalyzeInstruction.value.trim(),
    aiMessageId: props.aiMessageId ?? null,
  });
}

function onModuleChanged(newMod) {
  if (!newMod) return;
  if ('imageExtractionError' in store) store.imageExtractionError = '';
  if ('imageExtractionFieldErrors' in store) store.imageExtractionFieldErrors = {};
  if ('imageExtractionLastStatus' in store) store.imageExtractionLastStatus = null;
  if (props.draft?.module === newMod && props.draft?.form_data) {
    hydrateFormFromDraft(newMod, props.draft.form_data);
  } else {
    hydrateFormFromDraft(newMod, {});
  }
  ensureLazyReferenceStores(newMod);
  emit('switch-module', newMod);
}

function openInModule() {
  emit('navigate', { name: activeMeta.value.routeName });
}

function handleDialogToggle(val) {
  if (!val && !isSavingInFlight.value) {
    emit('update:modelValue', false);
  }
}

function ensureLazyReferenceStores(mod) {
  if (mod === 'fortnight') {
    if (!workforceStore.list?.length && typeof workforceStore.fetch === 'function') workforceStore.fetch();
    if (!corporalStore.list?.length && typeof corporalStore.fetch === 'function') corporalStore.fetch();
    if (!sectionStore.list?.length && typeof sectionStore.fetch === 'function') sectionStore.fetch();
  }
  if (mod === 'supplier_payments' || mod === 'client_payments') {
    if (!bankNameStore.list?.length && typeof bankNameStore.fetchAll === 'function') bankNameStore.fetchAll();
  }
}

/* ── Formatters ── */
function formatNum(val) {
  const n = Number(val || 0);
  if (!Number.isFinite(n)) return '0';
  return main.formatDisplayNumber
    ? main.formatDisplayNumber(n)
    : n.toLocaleString(locale.value || undefined, { maximumFractionDigits: 2 });
}

function formatDateTime(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  return d.toLocaleString(locale.value || undefined, {
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

/* ── Sync Props -> Local State ── */
watch(
  () => [props.modelValue, props.draft],
  ([open, draft]) => {
    if (!open || !draft) return;
    const mod = MODULE_META[draft.module] ? draft.module : 'charges';
    selectedModule.value = mod;
    hydrateFormFromDraft(mod, draft.form_data || {});
    activeImageIndex.value = 0;
    resetImageView();
    ensureImagesLoaded();
    ensureLazyReferenceStores(mod);
  },
  { immediate: true }
);

watch(activeImageIndex, () => {
  ensureImagesLoaded();
});
</script>

<style scoped>
.ai-img-modal {
  height: min(92vh, 920px);
  max-height: 92vh;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.ai-img-modal--fullscreen {
  height: 100dvh;
  max-height: 100dvh;
  border: none;
}

.ai-img-modal--dark {
  background: #0F172A;
  border-color: rgba(148, 163, 184, 0.22);
}

.ai-img-hero {
  padding: 14px 20px;
  color: #ffffff;
}

.ai-img-hero-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.28);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-img-hero-title {
  font-size: 1rem;
  font-weight: 800;
  color: #ffffff;
  letter-spacing: -0.01em;
}

.ai-img-split-row {
  min-height: 0;
}

.ai-img-left-pane,
.ai-img-right-pane {
  height: 100%;
  max-height: 100%;
  overflow-y: auto;
  overflow-x: hidden;
}

.ai-img-left-pane {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.ai-img-modal--dark .ai-img-left-pane {
  background: #0B1221;
}

.ai-img-stage {
  min-height: 240px;
  max-height: 360px;
  background: rgb(var(--v-theme-surface));
  padding: 10px;
}

.ai-img-modal--dark .ai-img-stage {
  background: #131B2E;
}

.ai-img-preview-el {
  display: block;
  object-fit: contain;
  transition: transform 0.18s ease, width 0.18s ease;
}

.ai-img-thumb-btn {
  width: 52px;
  height: 52px;
  border: 2px solid transparent;
  background: rgba(var(--v-theme-on-surface), 0.05);
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  padding: 0;
}

.ai-img-thumb-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.ai-img-panel-box,
.ai-img-section-card {
  background: rgb(var(--v-theme-surface));
}

.ai-img-modal--dark .ai-img-panel-box,
.ai-img-modal--dark .ai-img-section-card {
  background: #131B2E;
  border-color: rgba(148, 163, 184, 0.18) !important;
}

.ai-img-line-card {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.ai-img-modal--dark .ai-img-line-card {
  background: rgba(255, 255, 255, 0.025);
  border-color: rgba(148, 163, 184, 0.16) !important;
}

.ai-img-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: 8px;
}

.ai-img-kpi-tile {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 8px 12px;
  border-radius: 10px;
  background: rgba(var(--v-theme-on-surface), 0.03);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.ai-img-modal--dark .ai-img-kpi-tile {
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(148, 163, 184, 0.18);
}

.ai-img-footer {
  background: rgb(var(--v-theme-surface));
}

.ai-img-modal--dark .ai-img-footer {
  background: #0F172A;
}

.ai-tabular {
  font-variant-numeric: tabular-nums;
}

@media (max-width: 1279px) {
  .ai-img-left-pane,
  .ai-img-right-pane {
    height: auto;
    max-height: none;
  }
  .ai-img-body {
    overflow-y: auto !important;
  }
}
</style>
