<template>
  <div class="series-design-panel rounded-xl border mt-3 overflow-hidden">
    <!-- Collapsible Header -->
    <div
      class="sdp-header d-flex align-center justify-space-between px-4 py-3 cursor-pointer"
      role="button"
      tabindex="0"
      :aria-expanded="expanded"
      @click="expanded = !expanded"
      @keydown.enter.space.prevent="expanded = !expanded"
    >
      <div class="d-flex align-center ga-2 flex-wrap">
        <div class="sdp-icon-badge">
          <v-icon size="16" color="#0d9488">mdi-palette-advanced</v-icon>
        </div>
        <span class="text-caption font-weight-bold text-high-emphasis">
          {{ $t('series_visual_design') }}
        </span>
        <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold text-uppercase">
          {{ effectiveTypeLabel }}
        </v-chip>
        <v-chip
          v-for="(badge, bIdx) in summaryBadges"
          :key="`badge-${bIdx}`"
          size="x-small"
          variant="outlined"
          class="text-caption opacity-80"
        >
          {{ badge }}
        </v-chip>
      </div>

      <div class="d-flex align-center ga-1" @click.stop>
        <v-tooltip :text="$t('reset_series_design')" location="top">
          <template #activator="{ props }">
            <v-btn
              v-bind="props"
              icon="mdi-restore"
              size="x-small"
              variant="text"
              color="grey"
              @click="resetDesign"
            />
          </template>
        </v-tooltip>
        <v-btn
          :icon="expanded ? 'mdi-chevron-up' : 'mdi-chevron-down'"
          size="x-small"
          variant="text"
          color="#0d9488"
          @click="expanded = !expanded"
        />
      </div>
    </div>

    <!-- Expandable Controls Body (no .d-flex on v-show element) -->
    <v-expand-transition>
      <div v-show="expanded" class="sdp-body-wrap">
        <div class="sdp-body pa-4 border-t">
          <v-alert
            v-if="isCircular && seriesIndex > 0"
            variant="tonal"
            color="#0d9488"
            density="compact"
            rounded="lg"
            icon="mdi-information-outline"
            class="text-caption mb-3"
          >
            {{ $t('circular_uses_primary_series_hint') }}
          </v-alert>

          <!-- 1. LINE / AREA / RADAR STROKE & CURVE -->
          <div v-if="isLine || isArea || isRadar" class="sdp-section rounded-xl pa-3 mb-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-vector-polyline</v-icon>
              <span>{{ $t('stroke_and_curve_settings') }}</span>
            </div>

            <!-- Stroke Style (SVG Pattern Previews) -->
            <div class="mb-3">
              <div class="text-caption font-weight-medium text-medium-emphasis mb-2">
                {{ $t('stroke_pattern') }}
              </div>
              <div class="sdp-option-grid sdp-grid-4">
                <button
                  v-for="opt in strokeStyleOptions"
                  :key="opt.value"
                  type="button"
                  class="sdp-visual-btn"
                  :class="{ 'is-active': resolvedStrokeStyle === opt.value }"
                  @click="setSeriesOpt('stroke_style', opt.value)"
                >
                  <svg width="44" height="12" viewBox="0 0 44 12" aria-hidden="true">
                    <line
                      x1="2"
                      y1="6"
                      x2="42"
                      y2="6"
                      :stroke="previewColor"
                      stroke-width="2.6"
                      :stroke-dasharray="opt.dash || undefined"
                      :stroke-linecap="resolvedLineCap"
                    />
                  </svg>
                  <span class="sdp-visual-lbl">{{ opt.label }}</span>
                </button>
              </div>
            </div>

            <!-- Stroke Width Slider -->
            <v-row dense align="center" class="mb-2">
              <v-col cols="12" sm="6">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('stroke_width') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ resolvedStrokeWidth }}px
                  </v-chip>
                </div>
                <v-slider
                  :model-value="resolvedStrokeWidth"
                  :min="0"
                  :max="12"
                  :step="1"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setSeriesOpt('stroke_width', val)"
                />
              </v-col>

              <!-- Line Cap (Line / Area only) -->
              <v-col v-if="hasCurveAndCap" cols="12" sm="6">
                <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
                  {{ $t('stroke_line_cap') }}
                </div>
                <div class="sdp-option-grid sdp-grid-3">
                  <button
                    v-for="cap in lineCapOptions"
                    :key="cap.value"
                    type="button"
                    class="sdp-visual-btn sdp-visual-btn--compact"
                    :class="{ 'is-active': resolvedLineCap === cap.value }"
                    @click="setLineCap(cap.value)"
                  >
                    <svg width="28" height="12" viewBox="0 0 28 12" aria-hidden="true">
                      <line
                        x1="4"
                        y1="6"
                        x2="20"
                        y2="6"
                        :stroke="previewColor"
                        stroke-width="5"
                        :stroke-linecap="cap.value"
                      />
                    </svg>
                    <span class="sdp-visual-lbl">{{ cap.label }}</span>
                  </button>
                </div>
              </v-col>
            </v-row>

            <!-- Curve Type (Line / Area only) -->
            <div v-if="hasCurveAndCap" class="mt-2">
              <div class="text-caption font-weight-medium text-medium-emphasis mb-2">
                {{ $t('stroke_curve_style') }}
              </div>
              <div class="sdp-option-grid sdp-grid-4">
                <button
                  v-for="cv in curveOptions"
                  :key="cv.value"
                  type="button"
                  class="sdp-visual-btn"
                  :class="{ 'is-active': resolvedCurve === cv.value }"
                  @click="setSeriesOpt('stroke_curve', cv.value)"
                >
                  <svg width="42" height="18" viewBox="0 0 42 18" aria-hidden="true">
                    <path
                      :d="cv.path"
                      fill="none"
                      :stroke="previewColor"
                      stroke-width="2.2"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                    />
                  </svg>
                  <span class="sdp-visual-lbl">{{ cv.label }}</span>
                </button>
              </div>
            </div>
          </div>

          <!-- 2. BAR / COLUMN GEOMETRY & OUTLINE -->
          <div v-if="isBar" class="sdp-section rounded-xl pa-3 mb-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-chart-bar</v-icon>
              <span>{{ $t('bar_column_geometry') }}</span>
            </div>

            <v-row dense class="mb-2">
              <v-col cols="12" sm="6">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('bar_column_width') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ barColumnWidthNum }}%
                  </v-chip>
                </div>
                <v-slider
                  :model-value="barColumnWidthNum"
                  :min="20"
                  :max="95"
                  :step="5"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('bar_column_width', `${val}%`)"
                />
              </v-col>

              <v-col cols="12" sm="6">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('bar_corner_radius') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ resolvedBarRadius }}px
                  </v-chip>
                </div>
                <v-slider
                  :model-value="resolvedBarRadius"
                  :min="0"
                  :max="24"
                  :step="1"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('bar_border_radius', val)"
                />
              </v-col>
            </v-row>

            <v-row dense class="mb-2">
              <v-col cols="12" sm="6">
                <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
                  {{ $t('bar_radius_application') }}
                </div>
                <div class="sdp-option-grid sdp-grid-2">
                  <button
                    v-for="app in radiusApplicationOptions"
                    :key="app.value"
                    type="button"
                    class="sdp-visual-btn sdp-visual-btn--compact"
                    :class="{ 'is-active': resolvedBarRadiusApp === app.value }"
                    @click="setChartOpt('bar_border_radius_application', app.value)"
                  >
                    <svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true">
                      <rect
                        x="4"
                        y="3"
                        width="12"
                        height="14"
                        :rx="app.value === 'around' ? 4 : 0"
                        :fill="previewColor"
                        fill-opacity="0.75"
                        v-if="app.value === 'around'"
                      />
                      <path
                        v-else
                        d="M4 7 Q4 3 8 3 H12 Q16 3 16 7 V17 H4 Z"
                        :fill="previewColor"
                        fill-opacity="0.75"
                      />
                    </svg>
                    <span class="sdp-visual-lbl">{{ app.label }}</span>
                  </button>
                </div>
              </v-col>

              <v-col cols="12" sm="6">
                <v-select
                  :model-value="resolvedBarDataLabelPos"
                  :items="barDataLabelPositions"
                  :label="$t('bar_data_labels_position')"
                  prepend-inner-icon="mdi-label-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#0d9488"
                  hide-details
                  class="mt-3"
                  @update:model-value="val => setChartOpt('bar_data_labels_position', val)"
                />
              </v-col>
            </v-row>

            <v-row dense align="center" class="mb-2">
              <v-col v-if="chartOptions?.stacked" cols="12" sm="4">
                <v-select
                  :model-value="chartOptions?.bar_border_radius_when_stacked || 'last'"
                  :items="radiusStackedOptions"
                  :label="$t('bar_radius_when_stacked')"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#0d9488"
                  hide-details
                  @update:model-value="val => setChartOpt('bar_border_radius_when_stacked', val)"
                />
              </v-col>
              <v-col v-if="chartType === 'bar'" cols="6" sm="4">
                <v-switch
                  :model-value="Boolean(chartOptions?.bar_horizontal)"
                  :label="$t('bar_horizontal')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('bar_horizontal', Boolean(val))"
                />
              </v-col>
              <v-col v-if="chartType === 'bar' && seriesCount === 1" cols="6" sm="4">
                <v-switch
                  :model-value="Boolean(chartOptions?.bar_distributed)"
                  :label="$t('bar_distributed')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('bar_distributed', Boolean(val))"
                />
              </v-col>
            </v-row>

            <!-- Bar Border Outline -->
            <v-divider class="my-3" />
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
              {{ $t('bar_border_outline') }}
            </div>
            <v-row dense align="center">
              <v-col cols="12" sm="5">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('border_width') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ resolvedStrokeWidth }}px
                  </v-chip>
                </div>
                <v-slider
                  :model-value="resolvedStrokeWidth"
                  :min="0"
                  :max="8"
                  :step="1"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setSeriesOpt('stroke_width', val)"
                />
              </v-col>

              <v-col cols="12" sm="4">
                <div class="sdp-option-grid sdp-grid-4">
                  <button
                    v-for="opt in strokeStyleOptions"
                    :key="`bar-dash-${opt.value}`"
                    type="button"
                    class="sdp-visual-btn sdp-visual-btn--compact"
                    :class="{ 'is-active': resolvedStrokeStyle === opt.value }"
                    :title="opt.label"
                    @click="setSeriesOpt('stroke_style', opt.value)"
                  >
                    <svg width="28" height="10" viewBox="0 0 28 10" aria-hidden="true">
                      <line
                        x1="2"
                        y1="5"
                        x2="26"
                        y2="5"
                        :stroke="resolvedBorderColorPreview"
                        stroke-width="2.2"
                        :stroke-dasharray="opt.dash || undefined"
                      />
                    </svg>
                  </button>
                </div>
              </v-col>

              <v-col cols="12" sm="3" class="d-flex align-center justify-end ga-2">
                <span class="text-caption text-medium-emphasis">{{ $t('border_color') }}</span>
                <div class="sdp-color-picker-wrap">
                  <input
                    type="color"
                    :value="seriesOptions.stroke_color || previewColor"
                    class="sdp-color-input"
                    :title="$t('border_color')"
                    @input="e => setSeriesOpt('stroke_color', e.target.value)"
                  />
                </div>
                <v-btn
                  v-if="seriesOptions.stroke_color"
                  icon="mdi-close-circle-outline"
                  size="x-small"
                  variant="text"
                  color="grey"
                  :title="$t('reset_default')"
                  @click="setSeriesOpt('stroke_color', null)"
                />
              </v-col>
            </v-row>
          </div>

          <!-- 3. PIE / DONUT / POLAR AREA GEOMETRY -->
          <div v-if="isCircular" class="sdp-section rounded-xl pa-3 mb-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-chart-donut</v-icon>
              <span>{{ $t('pie_donut_geometry') }}</span>
            </div>

            <!-- Donut Hollow % -->
            <div v-if="isDonut" class="mb-3">
              <div class="d-flex align-center justify-space-between text-caption mb-1">
                <span class="font-weight-medium text-medium-emphasis">{{ $t('donut_hollow_size') }}</span>
                <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                  {{ donutSizeNum }}%
                </v-chip>
              </div>
              <v-slider
                :model-value="donutSizeNum"
                :min="30"
                :max="85"
                :step="5"
                color="#0d9488"
                density="compact"
                hide-details
                @update:model-value="val => setChartOpt('donut_size', `${val}%`)"
              />
            </div>

            <!-- Angle Presets + Custom Start/End Angles -->
            <div class="mb-3">
              <div class="text-caption font-weight-medium text-medium-emphasis mb-2">
                {{ $t('angle_preset') }}
              </div>
              <div class="sdp-option-grid sdp-grid-3 mb-3">
                <button
                  v-for="ap in anglePresets"
                  :key="ap.id"
                  type="button"
                  class="sdp-visual-btn sdp-visual-btn--compact"
                  :class="{ 'is-active': isAnglePresetActive(ap) }"
                  @click="applyAnglePreset(ap)"
                >
                  <svg width="24" height="16" viewBox="0 0 24 16" aria-hidden="true">
                    <path :d="ap.svgPath" fill="none" :stroke="previewColor" stroke-width="3" stroke-linecap="round" />
                  </svg>
                  <span class="sdp-visual-lbl">{{ ap.label }}</span>
                </button>
              </div>

              <v-row dense>
                <v-col cols="6" sm="3">
                  <v-text-field
                    :model-value="chartOptions?.pie_start_angle ?? 0"
                    :label="$t('pie_start_angle')"
                    type="number"
                    min="-180"
                    max="360"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#0d9488"
                    hide-details
                    @update:model-value="val => setChartOpt('pie_start_angle', parseNumeric(val, 0))"
                  />
                </v-col>
                <v-col cols="6" sm="3">
                  <v-text-field
                    :model-value="chartOptions?.pie_end_angle ?? 360"
                    :label="$t('pie_end_angle')"
                    type="number"
                    min="-180"
                    max="360"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#0d9488"
                    hide-details
                    @update:model-value="val => setChartOpt('pie_end_angle', parseNumeric(val, 360))"
                  />
                </v-col>
                <v-col cols="6" sm="3">
                  <div class="d-flex align-center justify-space-between text-caption mb-1">
                    <span class="text-medium-emphasis">{{ $t('slice_scale') }}</span>
                    <span class="font-weight-bold">{{ Number(chartOptions?.pie_custom_scale ?? 1).toFixed(2) }}x</span>
                  </div>
                  <v-slider
                    :model-value="Number(chartOptions?.pie_custom_scale ?? 1)"
                    :min="0.5"
                    :max="1.3"
                    :step="0.05"
                    color="#0d9488"
                    density="compact"
                    hide-details
                    @update:model-value="val => setChartOpt('pie_custom_scale', val)"
                  />
                </v-col>
                <v-col cols="6" sm="3">
                  <div class="d-flex align-center justify-space-between text-caption mb-1">
                    <span class="text-medium-emphasis">{{ $t('slice_border_width') }}</span>
                    <span class="font-weight-bold">{{ chartOptions?.pie_stroke_width ?? 2 }}px</span>
                  </div>
                  <v-slider
                    :model-value="chartOptions?.pie_stroke_width ?? 2"
                    :min="0"
                    :max="10"
                    :step="1"
                    color="#0d9488"
                    density="compact"
                    hide-details
                    @update:model-value="val => setChartOpt('pie_stroke_width', val)"
                  />
                </v-col>
                <v-col v-if="isPie || isDonut" cols="12" sm="6">
                  <div class="d-flex align-center justify-space-between text-caption mb-1">
                    <span class="text-medium-emphasis">{{ $t('data_labels_offset_y') }}</span>
                    <span class="font-weight-bold">{{ chartOptions?.pie_data_labels_offset ?? 0 }}px</span>
                  </div>
                  <v-slider
                    :model-value="chartOptions?.pie_data_labels_offset ?? 0"
                    :min="-30"
                    :max="30"
                    :step="2"
                    color="#0d9488"
                    density="compact"
                    hide-details
                    @update:model-value="val => setChartOpt('pie_data_labels_offset', val)"
                  />
                </v-col>
              </v-row>
            </div>

            <!-- Donut Center Total Label & Expand Options -->
            <v-row dense align="center" class="mb-2">
              <v-col v-if="isDonut" cols="12" sm="4">
                <v-switch
                  :model-value="chartOptions?.donut_labels_show !== false"
                  :label="$t('donut_labels_show')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('donut_labels_show', Boolean(val))"
                />
              </v-col>
              <v-col v-if="isDonut" cols="12" sm="4">
                <v-switch
                  :model-value="chartOptions?.donut_total_show !== false"
                  :label="$t('donut_total_show')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('donut_total_show', Boolean(val))"
                />
              </v-col>
              <v-col v-if="isPie || isDonut" cols="12" sm="4">
                <v-switch
                  :model-value="chartOptions?.pie_expand_on_click !== false"
                  :label="$t('pie_expand_on_click')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('pie_expand_on_click', Boolean(val))"
                />
              </v-col>
            </v-row>

            <v-row dense align="center">
              <v-col v-if="isDonut" cols="12" sm="5">
                <v-text-field
                  :model-value="chartOptions?.donut_total_label ?? 'Total'"
                  :label="$t('donut_total_label')"
                  prepend-inner-icon="mdi-format-text"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#0d9488"
                  hide-details
                  @update:model-value="val => setChartOpt('donut_total_label', val)"
                />
              </v-col>
              <v-col v-if="isDonut" cols="6" sm="4">
                <v-switch
                  :model-value="Boolean(chartOptions?.donut_total_always)"
                  :label="$t('donut_total_always')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('donut_total_always', Boolean(val))"
                />
              </v-col>
              <v-col cols="6" :sm="isDonut ? 3 : 6" class="d-flex align-center justify-end ga-2">
                <span class="text-caption text-medium-emphasis">{{ $t('slice_border_color') }}</span>
                <div class="sdp-color-picker-wrap">
                  <input
                    type="color"
                    :value="seriesOptions.stroke_color || '#ffffff'"
                    class="sdp-color-input"
                    @input="e => setSeriesOpt('stroke_color', e.target.value)"
                  />
                </div>
                <v-btn
                  v-if="seriesOptions.stroke_color"
                  icon="mdi-close-circle-outline"
                  size="x-small"
                  variant="text"
                  color="grey"
                  @click="setSeriesOpt('stroke_color', null)"
                />
              </v-col>
            </v-row>
          </div>

          <!-- 4. RADAR POLYGON GEOMETRY -->
          <div v-if="isRadar" class="sdp-section rounded-xl pa-3 mb-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-spider-web</v-icon>
              <span>{{ $t('radar_polygon_settings') }}</span>
            </div>

            <v-row dense align="center">
              <v-col cols="12" sm="6">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('radar_polygon_size') }}</span>
                  <div class="d-flex align-center ga-1">
                    <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                      {{ chartOptions?.radar_size ? `${chartOptions.radar_size}px` : $t('auto_label') }}
                    </v-chip>
                    <v-btn
                      v-if="chartOptions?.radar_size"
                      icon="mdi-close"
                      size="x-small"
                      variant="text"
                      color="grey"
                      @click="setChartOpt('radar_size', null)"
                    />
                  </div>
                </div>
                <v-slider
                  :model-value="chartOptions?.radar_size ?? 130"
                  :min="60"
                  :max="220"
                  :step="5"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('radar_size', val)"
                />
              </v-col>

              <v-col cols="6" sm="3" class="d-flex align-center ga-2">
                <span class="text-caption text-medium-emphasis">{{ $t('radar_web_color') }}</span>
                <div class="sdp-color-picker-wrap">
                  <input
                    type="color"
                    :value="chartOptions?.radar_polygon_stroke_color || '#94a3b8'"
                    class="sdp-color-input"
                    @input="e => setChartOpt('radar_polygon_stroke_color', e.target.value)"
                  />
                </div>
                <v-btn
                  v-if="chartOptions?.radar_polygon_stroke_color"
                  icon="mdi-close-circle-outline"
                  size="x-small"
                  variant="text"
                  color="grey"
                  @click="setChartOpt('radar_polygon_stroke_color', null)"
                />
              </v-col>

              <v-col cols="6" sm="3" class="d-flex align-center ga-2">
                <span class="text-caption text-medium-emphasis">{{ $t('radar_connector_color') }}</span>
                <div class="sdp-color-picker-wrap">
                  <input
                    type="color"
                    :value="chartOptions?.radar_connector_color || '#94a3b8'"
                    class="sdp-color-input"
                    @input="e => setChartOpt('radar_connector_color', e.target.value)"
                  />
                </div>
                <v-btn
                  v-if="chartOptions?.radar_connector_color"
                  icon="mdi-close-circle-outline"
                  size="x-small"
                  variant="text"
                  color="grey"
                  @click="setChartOpt('radar_connector_color', null)"
                />
              </v-col>
            </v-row>
          </div>

          <!-- 5. MARKERS / POINTS (Line, Area, Radar, Scatter) -->
          <div v-if="hasMarkers" class="sdp-section rounded-xl pa-3 mb-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-circle-multiple-outline</v-icon>
              <span>{{ isScatter ? $t('scatter_points_settings') : $t('markers_settings') }}</span>
            </div>

            <v-row dense align="center" class="mb-3">
              <v-col cols="12" sm="4">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('marker_size') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ resolvedMarkerSize === 0 ? $t('off_label') : `${resolvedMarkerSize}px` }}
                  </v-chip>
                </div>
                <v-slider
                  :model-value="resolvedMarkerSize"
                  :min="isScatter ? 4 : 0"
                  :max="isScatter ? 16 : 14"
                  :step="1"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setSeriesOpt('marker_size', val)"
                />
              </v-col>

              <v-col cols="6" sm="4">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('marker_stroke_width') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ seriesOptions.marker_stroke_width ?? 2 }}px
                  </v-chip>
                </div>
                <v-slider
                  :model-value="seriesOptions.marker_stroke_width ?? 2"
                  :min="0"
                  :max="6"
                  :step="1"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setSeriesOpt('marker_stroke_width', val)"
                />
              </v-col>

              <v-col cols="6" sm="4">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('marker_hover_offset') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    +{{ chartOptions?.marker_hover_offset ?? 3 }}px
                  </v-chip>
                </div>
                <v-slider
                  :model-value="chartOptions?.marker_hover_offset ?? 3"
                  :min="0"
                  :max="10"
                  :step="1"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setChartOpt('marker_hover_offset', val)"
                />
              </v-col>
            </v-row>

            <div>
              <div class="text-caption font-weight-medium text-medium-emphasis mb-2">
                {{ $t('marker_shape') }}
              </div>
              <div class="sdp-option-grid sdp-grid-4">
                <button
                  v-for="shape in markerShapeOptions"
                  :key="shape.value"
                  type="button"
                  class="sdp-visual-btn sdp-visual-btn--compact"
                  :class="{ 'is-active': resolvedMarkerShape === shape.value }"
                  @click="onSelectMarkerShape(shape.value)"
                >
                  <svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true">
                    <circle v-if="shape.value === 'circle'" cx="8" cy="8" r="5" :fill="previewColor" />
                    <rect v-else-if="shape.value === 'square'" x="3" y="3" width="10" height="10" rx="1.5" :fill="previewColor" />
                    <polygon v-else-if="shape.value === 'diamond'" points="8,2 14,8 8,14 2,8" :fill="previewColor" />
                    <polygon v-else-if="shape.value === 'triangle'" points="8,2 14,13 2,13" :fill="previewColor" />
                    <path v-else-if="shape.value === 'cross'" d="M3 3 L13 13 M13 3 L3 13" :stroke="previewColor" stroke-width="2.4" stroke-linecap="round" />
                    <path v-else-if="shape.value === 'plus'" d="M8 2.5 V13.5 M2.5 8 H13.5" :stroke="previewColor" stroke-width="2.4" stroke-linecap="round" />
                    <polygon v-else-if="shape.value === 'star'" points="8,1.5 9.9,5.7 14.5,6.2 11,9.3 12,13.8 8,11.5 4,13.8 5,9.3 1.5,6.2 6.1,5.7" :fill="previewColor" />
                    <path v-else d="M8 1.5 L9.4 6.6 L14.5 8 L9.4 9.4 L8 14.5 L6.6 9.4 L1.5 8 L6.6 6.6 Z" :fill="previewColor" />
                  </svg>
                  <span class="sdp-visual-lbl">{{ shape.label }}</span>
                </button>
              </div>
            </div>
          </div>

          <!-- 6. FILL, GRADIENT & PATTERN -->
          <div v-if="hasFillControls" class="sdp-section rounded-xl pa-3 mb-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-format-color-fill</v-icon>
              <span>{{ $t('fill_and_texture_settings') }}</span>
            </div>

            <!-- Scatter only uses opacity -->
            <template v-if="isScatter">
              <div class="d-flex align-center justify-space-between text-caption mb-1">
                <span class="font-weight-medium text-medium-emphasis">{{ $t('fill_opacity') }}</span>
                <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                  {{ Math.round(resolvedFillOpacity * 100) }}%
                </v-chip>
              </div>
              <v-slider
                :model-value="resolvedFillOpacity"
                :min="0.1"
                :max="1"
                :step="0.05"
                color="#0d9488"
                density="compact"
                hide-details
                @update:model-value="val => setSeriesOpt('fill_opacity', val)"
              />
            </template>

            <!-- Area / Bar / Circular / Radar Fill Modes -->
            <template v-else>
              <div class="sdp-option-grid sdp-grid-3 mb-3">
                <button
                  v-for="ft in fillTypeOptions"
                  :key="ft.value"
                  type="button"
                  class="sdp-visual-btn"
                  :class="{ 'is-active': resolvedFillType === ft.value }"
                  @click="setSeriesOpt('fill_type', ft.value)"
                >
                  <span
                    v-if="ft.value === 'solid'"
                    class="sdp-fill-swatch"
                    :style="{ backgroundColor: previewColor, opacity: 0.78 }"
                  ></span>
                  <span
                    v-else-if="ft.value === 'gradient'"
                    class="sdp-fill-swatch"
                    :style="{ background: gradientPreviewCss }"
                  ></span>
                  <svg v-else width="34" height="16" viewBox="0 0 34 16" class="rounded" aria-hidden="true">
                    <defs>
                      <pattern :id="`${uid}-btn-pat`" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                        <line x1="0" y1="0" x2="0" y2="6" :stroke="previewColor" stroke-width="2" />
                      </pattern>
                    </defs>
                    <rect width="34" height="16" rx="4" :fill="`url(#${uid}-btn-pat)`" :stroke="previewColor" stroke-opacity="0.35" />
                  </svg>
                  <span class="sdp-visual-lbl">{{ ft.label }}</span>
                </button>
              </div>

              <!-- Solid Opacity -->
              <div v-if="resolvedFillType === 'solid'">
                <div class="d-flex align-center justify-space-between text-caption mb-1">
                  <span class="font-weight-medium text-medium-emphasis">{{ $t('fill_opacity') }}</span>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                    {{ Math.round(resolvedFillOpacity * 100) }}%
                  </v-chip>
                </div>
                <v-slider
                  :model-value="resolvedFillOpacity"
                  :min="0"
                  :max="1"
                  :step="0.05"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setSeriesOpt('fill_opacity', val)"
                />
              </div>

              <!-- Gradient Options -->
              <div v-else-if="resolvedFillType === 'gradient'">
                <v-row dense class="mb-2">
                  <v-col cols="12" sm="8">
                    <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
                      {{ $t('gradient_direction') }}
                    </div>
                    <div class="sdp-option-grid sdp-grid-4">
                      <button
                        v-for="gd in gradientDirectionOptions"
                        :key="gd.value"
                        type="button"
                        class="sdp-visual-btn sdp-visual-btn--compact"
                        :class="{ 'is-active': resolvedGradientType === gd.value }"
                        @click="setChartOpt('gradient_type', gd.value)"
                      >
                        <span class="sdp-fill-swatch sdp-fill-swatch--sm" :style="{ background: gd.css(previewColor) }"></span>
                        <span class="sdp-visual-lbl">{{ gd.label }}</span>
                      </button>
                    </div>
                  </v-col>

                  <v-col cols="12" sm="4">
                    <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
                      {{ $t('gradient_shade') }}
                    </div>
                    <div class="sdp-option-grid sdp-grid-2">
                      <button
                        v-for="sh in gradientShadeOptions"
                        :key="sh.value"
                        type="button"
                        class="sdp-visual-btn sdp-visual-btn--compact"
                        :class="{ 'is-active': resolvedGradientShade === sh.value }"
                        @click="setChartOpt('gradient_shade', sh.value)"
                      >
                        <v-icon size="14" :color="sh.value === 'light' ? 'amber' : 'indigo'">
                          {{ sh.value === 'light' ? 'mdi-white-balance-sunny' : 'mdi-weather-night' }}
                        </v-icon>
                        <span class="sdp-visual-lbl">{{ sh.label }}</span>
                      </button>
                    </div>
                  </v-col>
                </v-row>

                <v-row dense>
                  <v-col cols="12" sm="6">
                    <div class="d-flex align-center justify-space-between text-caption mb-1">
                      <span class="font-weight-medium text-medium-emphasis">{{ $t('gradient_opacity_from') }}</span>
                      <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                        {{ Math.round(resolvedGradientFrom * 100) }}%
                      </v-chip>
                    </div>
                    <v-slider
                      :model-value="resolvedGradientFrom"
                      :min="0"
                      :max="1"
                      :step="0.05"
                      color="#0d9488"
                      density="compact"
                      hide-details
                      @update:model-value="val => setSeriesOpt('gradient_opacity_from', val)"
                    />
                  </v-col>

                  <v-col cols="12" sm="6">
                    <div class="d-flex align-center justify-space-between text-caption mb-1">
                      <span class="font-weight-medium text-medium-emphasis">{{ $t('gradient_opacity_to') }}</span>
                      <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                        {{ Math.round(resolvedGradientTo * 100) }}%
                      </v-chip>
                    </div>
                    <v-slider
                      :model-value="resolvedGradientTo"
                      :min="0"
                      :max="1"
                      :step="0.05"
                      color="#0d9488"
                      density="compact"
                      hide-details
                      @update:model-value="val => setSeriesOpt('gradient_opacity_to', val)"
                    />
                  </v-col>
                </v-row>
              </div>

              <!-- Pattern Options (ONLY the 5 verified ApexCharts 4.7 styles) -->
              <div v-else-if="resolvedFillType === 'pattern'">
                <div class="text-caption font-weight-medium text-medium-emphasis mb-2">
                  {{ $t('pattern_style') }}
                </div>
                <div class="sdp-option-grid sdp-grid-5 mb-3">
                  <button
                    v-for="pat in patternStyleOptions"
                    :key="pat.value"
                    type="button"
                    class="sdp-visual-btn sdp-visual-btn--compact"
                    :class="{ 'is-active': resolvedPatternStyle === pat.value }"
                    @click="setSeriesOpt('pattern_style', pat.value)"
                  >
                    <svg width="36" height="20" viewBox="0 0 36 20" class="rounded" aria-hidden="true">
                      <defs>
                        <pattern
                          v-if="pat.value === 'verticalLines'"
                          :id="`${uid}-p-vl`"
                          width="6"
                          height="6"
                          patternUnits="userSpaceOnUse"
                        >
                          <line x1="3" y1="0" x2="3" y2="6" :stroke="previewColor" stroke-width="1.8" />
                        </pattern>
                        <pattern
                          v-else-if="pat.value === 'horizontalLines'"
                          :id="`${uid}-p-hl`"
                          width="6"
                          height="6"
                          patternUnits="userSpaceOnUse"
                        >
                          <line x1="0" y1="3" x2="6" y2="3" :stroke="previewColor" stroke-width="1.8" />
                        </pattern>
                        <pattern
                          v-else-if="pat.value === 'slantedLines'"
                          :id="`${uid}-p-sl`"
                          width="6"
                          height="6"
                          patternUnits="userSpaceOnUse"
                          patternTransform="rotate(45)"
                        >
                          <line x1="0" y1="0" x2="0" y2="6" :stroke="previewColor" stroke-width="2" />
                        </pattern>
                        <pattern
                          v-else-if="pat.value === 'squares'"
                          :id="`${uid}-p-sq`"
                          width="8"
                          height="8"
                          patternUnits="userSpaceOnUse"
                        >
                          <rect x="1.5" y="1.5" width="4.5" height="4.5" fill="none" :stroke="previewColor" stroke-width="1.4" />
                        </pattern>
                        <pattern
                          v-else
                          :id="`${uid}-p-ci`"
                          width="8"
                          height="8"
                          patternUnits="userSpaceOnUse"
                        >
                          <circle cx="4" cy="4" r="2.2" fill="none" :stroke="previewColor" stroke-width="1.4" />
                        </pattern>
                      </defs>
                      <rect
                        width="36"
                        height="20"
                        rx="4"
                        :fill="`url(#${uid}-p-${pat.short})`"
                        :stroke="previewColor"
                        stroke-opacity="0.3"
                      />
                    </svg>
                    <span class="sdp-visual-lbl">{{ pat.label }}</span>
                  </button>
                </div>

                <v-row dense>
                  <v-col cols="12" sm="4">
                    <div class="d-flex align-center justify-space-between text-caption mb-1">
                      <span class="text-medium-emphasis">{{ $t('pattern_stroke_width') }}</span>
                      <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                        {{ seriesOptions.pattern_stroke_width ?? 2 }}px
                      </v-chip>
                    </div>
                    <v-slider
                      :model-value="seriesOptions.pattern_stroke_width ?? 2"
                      :min="1"
                      :max="8"
                      :step="1"
                      color="#0d9488"
                      density="compact"
                      hide-details
                      @update:model-value="val => setSeriesOpt('pattern_stroke_width', val)"
                    />
                  </v-col>

                  <v-col cols="12" sm="4">
                    <div class="d-flex align-center justify-space-between text-caption mb-1">
                      <span class="text-medium-emphasis">{{ $t('pattern_tile_size') }}</span>
                      <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                        {{ chartOptions?.pattern_width ?? 6 }}px
                      </v-chip>
                    </div>
                    <v-slider
                      :model-value="chartOptions?.pattern_width ?? 6"
                      :min="3"
                      :max="16"
                      :step="1"
                      color="#0d9488"
                      density="compact"
                      hide-details
                      @update:model-value="val => { setChartOpt('pattern_width', val); setChartOpt('pattern_height', val); }"
                    />
                  </v-col>

                  <v-col cols="12" sm="4">
                    <div class="d-flex align-center justify-space-between text-caption mb-1">
                      <span class="text-medium-emphasis">{{ $t('fill_opacity') }}</span>
                      <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                        {{ Math.round(resolvedFillOpacity * 100) }}%
                      </v-chip>
                    </div>
                    <v-slider
                      :model-value="resolvedFillOpacity"
                      :min="0.1"
                      :max="1"
                      :step="0.05"
                      color="#0d9488"
                      density="compact"
                      hide-details
                      @update:model-value="val => setSeriesOpt('fill_opacity', val)"
                    />
                  </v-col>
                </v-row>
              </div>
            </template>
          </div>

          <!-- 7. SERIES EFFECTS & Y-AXIS BINDING -->
          <div class="sdp-section rounded-xl pa-3 border">
            <div class="sdp-section-title mb-3">
              <v-icon size="15" color="#0d9488">mdi-tune-variant</v-icon>
              <span>{{ $t('effects_and_yaxis_settings') }}</span>
            </div>

            <v-row dense align="center" class="mb-2">
              <v-col cols="12" sm="6">
                <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
                  {{ $t('series_data_labels') }}
                </div>
                <div class="sdp-option-grid sdp-grid-3">
                  <button
                    v-for="dl in dataLabelModes"
                    :key="String(dl.value)"
                    type="button"
                    class="sdp-visual-btn sdp-visual-btn--compact"
                    :class="{ 'is-active': (seriesOptions.data_labels_enabled ?? null) === dl.value }"
                    @click="setSeriesOpt('data_labels_enabled', dl.value)"
                  >
                    <span class="sdp-visual-lbl">{{ dl.label }}</span>
                  </button>
                </div>
              </v-col>

              <v-col cols="12" sm="6" class="d-flex align-center">
                <v-switch
                  :model-value="Boolean(seriesOptions.drop_shadow_enabled)"
                  :label="$t('series_drop_shadow')"
                  color="#0d9488"
                  density="compact"
                  hide-details
                  @update:model-value="val => setSeriesOpt('drop_shadow_enabled', Boolean(val))"
                />
              </v-col>
            </v-row>

            <template v-if="hasYAxisControls">
              <v-divider class="my-3" />
              <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                {{ $t('yaxis_binding_and_scale') }}
              </div>
              <v-row dense align="center">
                <v-col cols="12" sm="4">
                  <div class="sdp-option-grid sdp-grid-2">
                    <button
                      type="button"
                      class="sdp-visual-btn sdp-visual-btn--compact"
                      :class="{ 'is-active': !seriesOptions.yaxis_opposite }"
                      @click="setSeriesOpt('yaxis_opposite', false)"
                    >
                      <v-icon size="14">mdi-format-horizontal-align-left</v-icon>
                      <span class="sdp-visual-lbl">{{ $t('yaxis_left') }}</span>
                    </button>
                    <button
                      type="button"
                      class="sdp-visual-btn sdp-visual-btn--compact"
                      :class="{ 'is-active': Boolean(seriesOptions.yaxis_opposite) }"
                      @click="setSeriesOpt('yaxis_opposite', true)"
                    >
                      <v-icon size="14">mdi-format-horizontal-align-right</v-icon>
                      <span class="sdp-visual-lbl">{{ $t('yaxis_right') }}</span>
                    </button>
                  </div>
                </v-col>

                <v-col cols="6" sm="3">
                  <v-text-field
                    :model-value="seriesOptions.yaxis_min"
                    :label="$t('yaxis_min')"
                    type="number"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#0d9488"
                    clearable
                    hide-details
                    @update:model-value="val => setSeriesOpt('yaxis_min', parseNullableFloat(val))"
                  />
                </v-col>

                <v-col cols="6" sm="3">
                  <v-text-field
                    :model-value="seriesOptions.yaxis_max"
                    :label="$t('yaxis_max')"
                    type="number"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#0d9488"
                    clearable
                    hide-details
                    @update:model-value="val => setSeriesOpt('yaxis_max', parseNullableFloat(val))"
                  />
                </v-col>

                <v-col cols="12" sm="2">
                  <v-switch
                    :model-value="Boolean(seriesOptions.yaxis_logarithmic)"
                    :label="$t('yaxis_log')"
                    color="#0d9488"
                    density="compact"
                    hide-details
                    @update:model-value="val => setSeriesOpt('yaxis_logarithmic', Boolean(val))"
                  />
                </v-col>
              </v-row>
            </template>
          </div>
        </div>
      </div>
    </v-expand-transition>
  </div>
</template>

<script>
let instanceCounter = 0;

export default {
  name: 'SeriesDesignPanel',
  props: {
    series: { type: Object, required: true },
    chartType: { type: String, default: 'bar' },
    chartOptions: { type: Object, default: () => ({}) },
    seriesIndex: { type: Number, default: 0 },
    seriesCount: { type: Number, default: 1 },
  },
  emits: ['update:series-option', 'update:chart-option', 'reset-series-options', 'change'],
  data() {
    instanceCounter += 1;
    return {
      expanded: true,
      uid: `sdp-${instanceCounter}`,
    };
  },
  computed: {
    seriesOptions() {
      return this.series?.series_options || {};
    },
    previewColor() {
      return this.series?.color || '#0d9488';
    },
    resolvedBorderColorPreview() {
      return this.seriesOptions.stroke_color || this.previewColor;
    },
    effectiveType() {
      if (this.chartType === 'mixed') {
        return this.series?.series_type || 'column';
      }
      if (this.chartType === 'bar') return 'column';
      return this.chartType || this.series?.series_type || 'column';
    },
    isLine() { return this.effectiveType === 'line'; },
    isArea() { return this.effectiveType === 'area'; },
    isBar() { return ['column', 'bar'].includes(this.effectiveType); },
    isPie() { return this.effectiveType === 'pie'; },
    isDonut() { return this.effectiveType === 'donut'; },
    isPolar() { return this.effectiveType === 'polarArea'; },
    isCircular() { return this.isPie || this.isDonut || this.isPolar; },
    isRadar() { return this.effectiveType === 'radar'; },
    isScatter() { return this.effectiveType === 'scatter'; },
    hasCurveAndCap() { return this.isLine || this.isArea; },
    hasMarkers() { return this.isLine || this.isArea || this.isRadar || this.isScatter; },
    hasFillControls() { return this.isArea || this.isBar || this.isCircular || this.isRadar || this.isScatter; },
    hasYAxisControls() {
      return !this.isCircular && !this.isRadar && !(this.isBar && this.chartType === 'bar' && this.chartOptions?.bar_horizontal);
    },

    effectiveTypeLabel() {
      const map = {
        column: this.$t('visual_type_bar'),
        bar: this.$t('visual_type_bar'),
        line: this.$t('visual_type_line'),
        area: this.$t('visual_type_area'),
        donut: this.$t('visual_type_donut'),
        pie: this.$t('visual_type_pie'),
        radar: this.$t('visual_type_radar'),
        scatter: this.$t('visual_type_scatter'),
        polarArea: this.$t('visual_type_polar_area'),
      };
      return map[this.effectiveType] || this.effectiveType;
    },

    resolvedStrokeStyle() {
      return this.seriesOptions.stroke_style || 'solid';
    },
    resolvedStrokeWidth() {
      if (this.seriesOptions.stroke_width !== null && this.seriesOptions.stroke_width !== undefined) {
        return Number(this.seriesOptions.stroke_width);
      }
      if (this.isLine || this.isArea) return 3;
      if (this.isRadar) return 2;
      if (this.isCircular) return 2;
      return 0;
    },
    resolvedCurve() {
      return this.seriesOptions.stroke_curve || 'smooth';
    },
    resolvedLineCap() {
      return this.chartOptions?.stroke_line_cap || this.seriesOptions.stroke_line_cap || 'round';
    },
    resolvedMarkerSize() {
      if (this.seriesOptions.marker_size !== null && this.seriesOptions.marker_size !== undefined) {
        const val = Number(this.seriesOptions.marker_size);
        return this.isScatter ? Math.max(4, val) : val;
      }
      if (this.isScatter) return 6;
      if (this.isRadar) return 4;
      return 0;
    },
    resolvedMarkerShape() {
      return this.seriesOptions.marker_shape || 'circle';
    },
    resolvedFillType() {
      if (this.seriesOptions.fill_type) return this.seriesOptions.fill_type;
      return this.isArea ? 'gradient' : 'solid';
    },
    resolvedFillOpacity() {
      if (this.seriesOptions.fill_opacity !== null && this.seriesOptions.fill_opacity !== undefined) {
        return Number(this.seriesOptions.fill_opacity);
      }
      if (this.isArea) return 0.45;
      if (this.isBar) return 0.88;
      if (this.isRadar) return 0.25;
      if (this.isScatter) return 0.85;
      if (this.isPolar) return 0.78;
      if (this.isCircular) return 0.88;
      return 1;
    },
    resolvedGradientFrom() {
      if (this.seriesOptions.gradient_opacity_from !== null && this.seriesOptions.gradient_opacity_from !== undefined) {
        return Number(this.seriesOptions.gradient_opacity_from);
      }
      if (this.isBar || this.isCircular) return 0.95;
      return 0.55;
    },
    resolvedGradientTo() {
      if (this.seriesOptions.gradient_opacity_to !== null && this.seriesOptions.gradient_opacity_to !== undefined) {
        return Number(this.seriesOptions.gradient_opacity_to);
      }
      if (this.isCircular) return 0.6;
      if (this.isBar) return 0.55;
      return 0.08;
    },
    resolvedGradientType() {
      const gt = this.chartOptions?.gradient_type || 'vertical';
      return gt === 'diagonal1' ? 'diagonal' : gt;
    },
    resolvedGradientShade() {
      return this.chartOptions?.gradient_shade || 'light';
    },
    resolvedPatternStyle() {
      return this.seriesOptions.pattern_style || 'slantedLines';
    },
    barColumnWidthNum() {
      const raw = String(this.chartOptions?.bar_column_width || '55%');
      const n = parseInt(raw, 10);
      return Number.isFinite(n) ? n : 55;
    },
    resolvedBarRadius() {
      const v = this.chartOptions?.bar_border_radius;
      return v !== null && v !== undefined ? Number(v) : 6;
    },
    resolvedBarRadiusApp() {
      return this.chartOptions?.bar_border_radius_application || 'end';
    },
    resolvedBarDataLabelPos() {
      return this.chartOptions?.bar_data_labels_position || 'top';
    },
    donutSizeNum() {
      const raw = String(this.chartOptions?.donut_size || '60%');
      const n = parseInt(raw, 10);
      return Number.isFinite(n) ? n : 60;
    },

    gradientPreviewCss() {
      const c = this.previewColor;
      if (this.resolvedGradientType === 'horizontal') {
        return `linear-gradient(90deg, ${c} 0%, transparent 100%)`;
      }
      if (this.resolvedGradientType === 'diagonal') {
        return `linear-gradient(135deg, ${c} 0%, transparent 100%)`;
      }
      if (this.resolvedGradientType === 'diagonal2') {
        return `linear-gradient(45deg, ${c} 0%, transparent 100%)`;
      }
      return `linear-gradient(180deg, ${c} 0%, transparent 100%)`;
    },

    summaryBadges() {
      const list = [];
      if (this.isLine || this.isArea) {
        list.push(`${this.resolvedStrokeWidth}px`);
        if (this.resolvedStrokeStyle !== 'solid') list.push(this.resolvedStrokeStyle);
        list.push(this.resolvedCurve);
      } else if (this.isBar) {
        list.push(`${this.barColumnWidthNum}%`);
        list.push(`${this.resolvedBarRadius}px`);
      } else if (this.isDonut) {
        list.push(`${this.donutSizeNum}%`);
      } else if (this.isScatter) {
        list.push(`${this.resolvedMarkerSize}px`);
        list.push(this.resolvedMarkerShape);
      } else if (this.isRadar) {
        list.push(`${this.resolvedStrokeWidth}px`);
      }
      if (this.hasFillControls && !this.isScatter && this.resolvedFillType !== 'solid') {
        list.push(this.resolvedFillType);
      }
      if (this.seriesOptions.yaxis_opposite && this.hasYAxisControls) {
        list.push(this.$t('yaxis_right_short'));
      }
      return list.slice(0, 4);
    },

    strokeStyleOptions() {
      return [
        { value: 'solid', label: this.$t('stroke_solid'), dash: '' },
        { value: 'dashed', label: this.$t('stroke_dashed'), dash: '8 5' },
        { value: 'dotted', label: this.$t('stroke_dotted'), dash: '2 4' },
        { value: 'dashdot', label: this.$t('stroke_dashdot'), dash: '9 4 2 4' },
      ];
    },
    curveOptions() {
      return [
        { value: 'smooth', label: this.$t('curve_smooth'), path: 'M2 14 C10 2, 18 16, 26 4 S36 12, 40 5' },
        { value: 'straight', label: this.$t('curve_straight'), path: 'M2 14 L14 4 L27 12 L40 4' },
        { value: 'stepline', label: this.$t('curve_stepline'), path: 'M2 14 H14 V5 H27 V11 H40' },
        { value: 'monotoneCubic', label: this.$t('curve_monotone'), path: 'M2 15 C9 13, 14 7, 21 8 C28 9, 32 3, 40 3' },
      ];
    },
    lineCapOptions() {
      return [
        { value: 'butt', label: this.$t('cap_butt') },
        { value: 'round', label: this.$t('cap_round') },
        { value: 'square', label: this.$t('cap_square') },
      ];
    },
    markerShapeOptions() {
      return [
        { value: 'circle', label: this.$t('shape_circle') },
        { value: 'square', label: this.$t('shape_square') },
        { value: 'diamond', label: this.$t('shape_diamond') },
        { value: 'triangle', label: this.$t('shape_triangle') },
        { value: 'cross', label: this.$t('shape_cross') },
        { value: 'plus', label: this.$t('shape_plus') },
        { value: 'star', label: this.$t('shape_star') },
        { value: 'sparkle', label: this.$t('shape_sparkle') },
      ];
    },
    fillTypeOptions() {
      return [
        { value: 'solid', label: this.$t('fill_solid') },
        { value: 'gradient', label: this.$t('fill_gradient') },
        { value: 'pattern', label: this.$t('fill_pattern') },
      ];
    },
    gradientDirectionOptions() {
      return [
        { value: 'vertical', label: this.$t('dir_vertical'), css: c => `linear-gradient(180deg, ${c}, transparent)` },
        { value: 'horizontal', label: this.$t('dir_horizontal'), css: c => `linear-gradient(90deg, ${c}, transparent)` },
        { value: 'diagonal', label: this.$t('dir_diagonal'), css: c => `linear-gradient(135deg, ${c}, transparent)` },
        { value: 'diagonal2', label: this.$t('dir_diagonal_alt'), css: c => `linear-gradient(45deg, ${c}, transparent)` },
      ];
    },
    gradientShadeOptions() {
      return [
        { value: 'light', label: this.$t('shade_light') },
        { value: 'dark', label: this.$t('shade_dark') },
      ];
    },
    patternStyleOptions() {
      return [
        { value: 'verticalLines', short: 'vl', label: this.$t('pattern_vertical') },
        { value: 'horizontalLines', short: 'hl', label: this.$t('pattern_horizontal') },
        { value: 'slantedLines', short: 'sl', label: this.$t('pattern_slanted') },
        { value: 'squares', short: 'sq', label: this.$t('pattern_squares') },
        { value: 'circles', short: 'ci', label: this.$t('pattern_circles') },
      ];
    },
    radiusApplicationOptions() {
      return [
        { value: 'end', label: this.$t('radius_end') },
        { value: 'around', label: this.$t('radius_around') },
      ];
    },
    radiusStackedOptions() {
      return [
        { title: this.$t('radius_stacked_last'), value: 'last' },
        { title: this.$t('radius_stacked_all'), value: 'all' },
      ];
    },
    barDataLabelPositions() {
      return [
        { title: this.$t('pos_top'), value: 'top' },
        { title: this.$t('pos_center'), value: 'center' },
        { title: this.$t('pos_bottom'), value: 'bottom' },
      ];
    },
    anglePresets() {
      return [
        { id: 'full', start: 0, end: 360, label: this.$t('angle_full_circle'), svgPath: 'M12 2 A6 6 0 1 1 11.9 2' },
        { id: 'half', start: -90, end: 90, label: this.$t('angle_half_donut'), svgPath: 'M4 12 A8 8 0 0 1 20 12' },
        { id: 'arch', start: -135, end: 135, label: this.$t('angle_gauge_arch'), svgPath: 'M6 14 A8 8 0 1 1 18 14' },
      ];
    },
    dataLabelModes() {
      return [
        { value: null, label: this.$t('auto_label') },
        { value: true, label: this.$t('on_label') },
        { value: false, label: this.$t('off_label') },
      ];
    },
  },
  methods: {
    setSeriesOpt(key, value) {
      if (!this.series.series_options || typeof this.series.series_options !== 'object') {
        this.series.series_options = {};
      }
      this.series.series_options[key] = value;
      this.$emit('update:series-option', { key, value });
      this.$emit('change', { scope: 'series', key, value });
    },
    setChartOpt(key, value) {
      if (this.chartOptions && typeof this.chartOptions === 'object') {
        this.chartOptions[key] = value;
      }
      this.$emit('update:chart-option', { key, value });
      this.$emit('change', { scope: 'chart', key, value });
    },
    setLineCap(cap) {
      this.setSeriesOpt('stroke_line_cap', cap);
      this.setChartOpt('stroke_line_cap', cap);
    },
    onSelectMarkerShape(shape) {
      this.setSeriesOpt('marker_shape', shape);
      if (this.resolvedMarkerSize === 0 && !this.isScatter) {
        this.setSeriesOpt('marker_size', 5);
      }
    },
    isAnglePresetActive(ap) {
      const s = Number(this.chartOptions?.pie_start_angle ?? 0);
      const e = Number(this.chartOptions?.pie_end_angle ?? 360);
      return s === ap.start && e === ap.end;
    },
    applyAnglePreset(ap) {
      this.setChartOpt('pie_start_angle', ap.start);
      this.setChartOpt('pie_end_angle', ap.end);
    },
    parseNullableFloat(val) {
      if (val === null || val === undefined || String(val).trim() === '') return null;
      const n = Number(val);
      return Number.isFinite(n) ? n : null;
    },
    parseNumeric(val, fallback) {
      if (val === null || val === undefined || String(val).trim() === '') return fallback;
      const n = Number(val);
      return Number.isFinite(n) ? n : fallback;
    },
    resetDesign() {
      this.$emit('reset-series-options');
      this.$emit('change', { scope: 'reset', key: null, value: null });
    },
  },
};
</script>

<style scoped>
.series-design-panel {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(13, 148, 136, 0.22) !important;
}

.sdp-header {
  background: rgba(13, 148, 136, 0.04);
  transition: background-color 0.2s cubic-bezier(0.23, 1, 0.32, 1);
}

.sdp-header:hover {
  background: rgba(13, 148, 136, 0.08);
}

.sdp-icon-badge {
  width: 28px;
  height: 28px;
  border-radius: 8px;
  background: rgba(13, 148, 136, 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
}

.sdp-section {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(var(--v-theme-on-surface), 0.07) !important;
}

.sdp-section-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  font-weight: 700;
  color: rgba(var(--v-theme-on-surface), 0.85);
}

.sdp-option-grid {
  display: grid;
  gap: 8px;
}

.sdp-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.sdp-grid-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.sdp-grid-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.sdp-grid-5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }

@media (max-width: 600px) {
  .sdp-grid-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .sdp-grid-5 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.sdp-visual-btn {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 8px 6px;
  border-radius: 10px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  background: rgba(var(--v-theme-surface), 1);
  color: rgba(var(--v-theme-on-surface), 0.78);
  cursor: pointer;
  transition: all 0.18s cubic-bezier(0.23, 1, 0.32, 1);
  min-width: 0;
}

.sdp-visual-btn--compact {
  flex-direction: row;
  padding: 6px 8px;
  gap: 5px;
}

.sdp-visual-btn:hover {
  border-color: rgba(13, 148, 136, 0.45);
  background: rgba(13, 148, 136, 0.05);
}

.sdp-visual-btn:active {
  transform: scale(0.97);
}

.sdp-visual-btn.is-active {
  border-color: #0d9488;
  background: rgba(13, 148, 136, 0.1);
  color: #0d9488;
  box-shadow: 0 0 0 1px #0d9488;
}

.sdp-visual-lbl {
  font-size: 11px;
  font-weight: 600;
  line-height: 1.15;
  text-align: center;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 100%;
}

.sdp-fill-swatch {
  width: 34px;
  height: 16px;
  border-radius: 4px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.15);
  display: inline-block;
}

.sdp-fill-swatch--sm {
  width: 16px;
  height: 14px;
}

.sdp-color-picker-wrap {
  position: relative;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  overflow: hidden;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.2);
  flex-shrink: 0;
}

.sdp-color-input {
  width: 34px;
  height: 34px;
  border: none;
  cursor: pointer;
  position: absolute;
  top: -5px;
  left: -5px;
  background: transparent;
}
</style>
