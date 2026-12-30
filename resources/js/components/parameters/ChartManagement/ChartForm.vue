<template>
  <div class="chart-studio-wrap">
    <!-- Studio Sub-Header (Clean, calm, single-tier, NO double hero banner!) -->
    <div class="studio-header d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
      <div class="d-flex align-center ga-3">
        <v-btn
          variant="tonal"
          color="#0d9488"
          size="small"
          rounded="pill"
          prepend-icon="mdi-arrow-left"
          @click="$emit('cancel')"
        >
          {{ $t('charts_list') || 'Liste des graphiques' }}
        </v-btn>
        <div>
          <div class="d-flex align-center ga-2">
            <span class="text-h6 font-weight-bold text-high-emphasis">
              {{ editing ? ($t('editing_chart') || 'Modifier le graphique') : ($t('create_new_chart') || 'Nouveau graphique') }}
            </span>
            <v-chip size="x-small" :color="editing ? '#0284c7' : '#0d9488'" variant="tonal" class="font-weight-bold">
              {{ editing ? `#${editChart?.id}` : ($t('chart_studio') || 'Studio') }}
            </v-chip>
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ form.title || ($t('chart_builder_desc') || 'Configurez votre visualisation personnalisée') }}
          </div>
        </div>
      </div>

      <!-- Header actions & Split Preview Toggle -->
      <div class="d-flex align-center ga-2 flex-wrap">
        <v-btn
          v-if="$vuetify.display.lgAndUp"
          size="small"
          rounded="pill"
          :variant="showSplitPreview ? 'flat' : 'outlined'"
          :color="showSplitPreview ? '#0d9488' : 'grey'"
          class="font-weight-medium text-capitalize"
          prepend-icon="mdi-view-split-vertical"
          @click="showSplitPreview = !showSplitPreview"
        >
          {{ $t('side_by_side_preview') || 'Aperçu Simultané' }}
        </v-btn>

        <v-btn
          variant="outlined"
          color="grey"
          size="small"
          rounded="pill"
          @click="resetForm"
        >
          {{ $t('clear') || 'Réinitialiser' }}
        </v-btn>

        <v-btn
          color="#0d9488"
          variant="flat"
          size="small"
          rounded="pill"
          :loading="saving"
          prepend-icon="mdi-content-save-outline"
          class="font-weight-bold px-4"
          @click="save"
        >
          {{ editing ? ($t('update') || 'Mettre à jour') : ($t('save') || 'Enregistrer') }}
        </v-btn>
      </div>
    </div>

    <!-- Stepper Navigation Pills -->
    <div class="stepper-nav-bar mb-5">
      <div class="stepper-track d-flex align-center justify-space-between ga-2">
        <button
          v-for="s in steps"
          :key="s.step"
          type="button"
          class="step-pill-btn"
          :class="{
            'is-active': step === s.step,
            'is-completed': step > s.step,
          }"
          @click="goToStep(s.step)"
        >
          <div class="step-pill-num">
            <v-icon v-if="step > s.step" size="14">mdi-check</v-icon>
            <span v-else>{{ s.step }}</span>
          </div>
          <div class="step-pill-text text-start">
            <div class="step-pill-title">{{ s.title }}</div>
            <div class="step-pill-sub d-none d-sm-block">{{ s.sub }}</div>
          </div>
        </button>
      </div>
    </div>

    <!-- Main Workspace (Grid for Optional Split Preview) -->
    <v-row>
      <!-- LEFT: Form Configuration -->
      <v-col cols="12" :lg="showSplitPreview && $vuetify.display.lgAndUp ? 7 : 12">
        <v-card class="form-canvas-card rounded-xl pa-5" elevation="0">
          <!-- STEP 1: Canvas & Identity -->
          <div v-show="step === 1" class="step-content">
            <div class="section-title-wrap mb-4">
              <div class="d-flex align-center ga-2">
                <v-icon color="#0d9488" size="20">mdi-palette-swatch-outline</v-icon>
                <span class="text-subtitle-1 font-weight-bold">{{ $t('step_identity') || 'Identité & Canevas' }}</span>
              </div>
              <div class="text-caption text-medium-emphasis">{{ $t('step_identity_desc') || 'Nom du graphique, type visuel et disposition dans le tableau de bord' }}</div>
            </div>

            <!-- Title & Display Type -->
            <v-row dense class="mb-3" align="center">
              <v-col cols="12" md="7">
                <v-text-field
                  v-model="form.title"
                  :label="$t('chart_title') || 'Titre du graphique'"
                  :placeholder="$t('chart_title_placeholder') || 'Ex: Production vs Expéditions Mensuelles'"
                  prepend-inner-icon="mdi-format-title"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#0d9488"
                  :error-messages="getFieldError('title')"
                  hide-details="auto"
                ></v-text-field>
              </v-col>

              <v-col cols="12" md="5" class="d-flex align-center">
                <SegmentedPillToggle
                  v-model="form.display_type"
                  :items="displayTypeOptions"
                  color="#0d9488"
                  size="medium"
                  block
                />
              </v-col>
            </v-row>

            <!-- Visual Chart Type Cards (if display_type === 'chart') -->
            <div v-if="form.display_type === 'chart'" class="mb-4">
              <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                {{ $t('chart_type') || 'Type de graphique' }}
              </div>
              <v-row dense>
                <v-col
                  v-for="t in chartTypeCards"
                  :key="t.value"
                  cols="6"
                  sm="6"
                  md="4"
                  lg="3"
                >
                  <div
                    class="visual-type-card cursor-pointer"
                    :class="{ 'is-selected': form.chart_type === t.value }"
                    @click="selectChartType(t.value)"
                  >
                    <div class="d-flex align-center justify-space-between mb-1">
                      <v-icon :color="form.chart_type === t.value ? '#0d9488' : 'grey'" size="22">{{ t.icon }}</v-icon>
                      <v-icon v-if="form.chart_type === t.value" color="#0d9488" size="16">mdi-check-circle</v-icon>
                    </div>
                    <div class="type-name font-weight-bold">{{ t.title }}</div>
                    <div class="type-desc text-caption text-medium-emphasis">{{ t.desc }}</div>
                  </div>
                </v-col>
              </v-row>
            </div>

            <!-- Grid Layout & Toggles Card -->
            <div class="layout-controls-card rounded-xl pa-4 mt-3 border">
              <v-row dense align="center">
                <v-col cols="12" md="6">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <span class="text-caption font-weight-bold">{{ $t('grid_columns') || 'Largeur de grille' }}</span>
                    <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold">
                      {{ form.grid_cols }}/12 ({{ Math.round((form.grid_cols / 12) * 100) }}%)
                    </v-chip>
                  </div>
                  <div class="d-flex align-center ga-1 pt-1">
                    <v-btn
                      v-for="g in [3, 4, 6, 8, 12]"
                      :key="g"
                      size="x-small"
                      rounded="lg"
                      :variant="form.grid_cols === g ? 'flat' : 'outlined'"
                      :color="form.grid_cols === g ? '#0d9488' : 'grey'"
                      class="flex-grow-1"
                      @click="form.grid_cols = g"
                    >
                      {{ g === 12 ? '100%' : `${g}/12` }}
                    </v-btn>
                  </div>
                </v-col>

                <v-col cols="6" md="3">
                  <v-switch
                    v-if="['bar', 'area', 'line', 'mixed'].includes(form.chart_type)"
                    v-model="chartOptions.stacked"
                    :label="$t('stacked') || 'Empilé'"
                    color="#0d9488"
                    density="compact"
                    hide-details
                  ></v-switch>
                </v-col>

                <v-col cols="6" md="3">
                  <v-switch
                    v-model="form.is_active"
                    :label="$t('is_active') || 'Actif'"
                    color="#0d9488"
                    density="compact"
                    hide-details
                  ></v-switch>
                </v-col>
              </v-row>
            </div>
          </div>

          <!-- STEP 2: Time Horizon -->
          <div v-show="step === 2" class="step-content">
            <div class="section-title-wrap mb-4">
              <div class="d-flex align-center ga-2">
                <v-icon color="#0d9488" size="20">mdi-calendar-range</v-icon>
                <span class="text-subtitle-1 font-weight-bold">{{ $t('step_dates') || 'Horizon Temporel' }}</span>
              </div>
              <div class="text-caption text-medium-emphasis">{{ $t('step_dates_desc') || 'Définissez si les données suivent le filtre dynamique du tableau ou une période fixe' }}</div>
            </div>

            <!-- Date Range Selector Cards -->
            <v-row dense class="mb-4">
              <v-col
                v-for="dr in dateRangeCards"
                :key="dr.value"
                cols="12"
                sm="6"
              >
                <div
                  class="date-mode-card cursor-pointer"
                  :class="{ 'is-selected': form.date_range_type === dr.value }"
                  @click="form.date_range_type = dr.value"
                >
                  <div class="d-flex align-center justify-space-between mb-2">
                    <div class="d-flex align-center ga-2">
                      <v-avatar size="28" :color="form.date_range_type === dr.value ? 'rgba(13, 148, 136, 0.15)' : 'rgba(var(--v-theme-on-surface), 0.05)'">
                        <v-icon :color="form.date_range_type === dr.value ? '#0d9488' : 'grey'" size="16">{{ dr.icon }}</v-icon>
                      </v-avatar>
                      <span class="font-weight-bold text-subtitle-2">{{ dr.title }}</span>
                    </div>
                    <v-icon v-if="form.date_range_type === dr.value" color="#0d9488" size="18">mdi-radiobox-marked</v-icon>
                    <v-icon v-else color="grey" size="18">mdi-radiobox-blank</v-icon>
                  </div>
                  <div class="text-caption text-medium-emphasis">{{ dr.desc }}</div>
                </div>
              </v-col>
            </v-row>

            <!-- Specific Month / Year Controls -->
            <div v-if="form.date_range_type === 'fixed_month' || form.date_range_type === 'fixed_year'" class="period-picker-box rounded-xl pa-4 mt-2 border">
              <v-row dense>
                <v-col v-if="form.date_range_type === 'fixed_month'" cols="12" sm="6">
                  <v-select
                    v-model="form.fixed_month"
                    :items="months"
                    :label="$t('month') || 'Mois'"
                    prepend-inner-icon="mdi-calendar-month"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#0d9488"
                    hide-details
                  ></v-select>
                </v-col>
                <v-col cols="12" :sm="form.date_range_type === 'fixed_month' ? 6 : 12">
                  <v-select
                    v-model="form.fixed_year"
                    :items="years"
                    :label="$t('year') || 'Année'"
                    prepend-inner-icon="mdi-calendar-blank"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#0d9488"
                    hide-details
                  ></v-select>
                </v-col>
              </v-row>
            </div>

            <!-- Dynamic Range Calm Alert -->
            <v-alert
              v-if="form.date_range_type === 'dynamic'"
              variant="tonal"
              color="#0d9488"
              density="compact"
              rounded="lg"
              icon="mdi-sync"
              class="text-body-2 mt-2"
            >
              {{ $t('dynamic_range_dashboard_hint') || 'Le graphique s\'actualisera automatiquement selon la période sélectionnée dans le sélecteur du tableau de bord.' }}
            </v-alert>
          </div>

          <!-- STEP 3: Series & Data Pipelines -->
          <div v-show="step === 3" class="step-content">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
              <div>
                <div class="d-flex align-center ga-2">
                  <v-icon color="#0d9488" size="20">mdi-database-cog-outline</v-icon>
                  <span class="text-subtitle-1 font-weight-bold">{{ $t('step_series') || 'Séries & Flux de Données' }} ({{ form.series.length }})</span>
                </div>
                <div class="text-caption text-medium-emphasis">{{ $t('step_series_desc') || 'Connectez vos sources, sélectionnez vos métriques ou créez des formules calculées' }}</div>
              </div>
              <v-btn
                variant="tonal"
                color="#0d9488"
                size="small"
                rounded="pill"
                prepend-icon="mdi-plus"
                class="font-weight-medium"
                @click="addSeries"
              >
                {{ $t('add_series') || 'Ajouter une série' }}
              </v-btn>
            </div>

            <!-- Expansion Panels for Series -->
            <v-expansion-panels v-model="openSeriesPanel" variant="accordion" class="series-panels-group">
              <v-expansion-panel
                v-for="(s, idx) in form.series"
                :key="idx"
                class="series-panel-card mb-2"
              >
                <v-expansion-panel-title class="py-2 px-3">
                  <div class="d-flex align-center ga-2 flex-grow-1 overflow-hidden pr-2">
                    <span
                      class="series-color-dot"
                      :style="{ backgroundColor: s.color || '#0d9488' }"
                    ></span>
                    <span class="font-weight-bold text-truncate">{{ s.name || buildDefaultSeriesName(s, idx) }}</span>
                    <v-chip size="x-small" variant="tonal" :color="s.is_formula ? 'purple' : '#0d9488'" class="font-weight-bold">
                      {{ s.is_formula ? ($t('formula') || 'Formule') : (getSourceLabel(s.data_source)) }}
                    </v-chip>
                    <v-chip v-if="!s.is_formula && s.aggregate_field" size="x-small" variant="outlined" class="text-caption opacity-80">
                      {{ s.aggregate_function?.toUpperCase() }} • {{ s.aggregate_field }}
                    </v-chip>
                    <v-chip
                      v-if="s.series_options?.stroke_style && s.series_options.stroke_style !== 'solid'"
                      size="x-small"
                      variant="tonal"
                      color="#0284c7"
                      class="text-caption font-weight-medium"
                    >
                      {{ s.series_options.stroke_style }}
                    </v-chip>
                    <v-chip
                      v-if="s.series_options?.yaxis_opposite"
                      size="x-small"
                      variant="tonal"
                      color="amber-darken-2"
                      class="text-caption font-weight-bold"
                    >
                      {{ $t('yaxis_right_short') }}
                    </v-chip>
                  </div>
                  <template #actions>
                    <div class="d-flex align-center ga-1" @click.stop>
                      <v-btn
                        :icon="s.is_visible === false ? 'mdi-eye-off' : 'mdi-eye'"
                        size="x-small"
                        variant="text"
                        :color="s.is_visible === false ? 'grey' : '#0d9488'"
                        @click.stop="s.is_visible = !s.is_visible"
                      />
                      <v-btn
                        v-if="form.series.length > 1"
                        icon="mdi-delete-outline"
                        size="x-small"
                        variant="text"
                        color="error"
                        @click.stop="removeSeries(idx)"
                      />
                    </div>
                  </template>
                </v-expansion-panel-title>

                <v-expansion-panel-text class="pt-3 px-3 pb-3">
                  <!-- Row 1: Identity & Mode -->
                  <v-row dense class="mb-2">
                    <v-col cols="12" sm="5">
                      <v-text-field
                        v-model="s.name"
                        :label="$t('name') || 'Nom de la série'"
                        :placeholder="buildDefaultSeriesName(s, idx)"
                        prepend-inner-icon="mdi-tag-outline"
                        variant="outlined"
                        rounded
                        density="compact"
                        color="#0d9488"
                        :error-messages="getFieldError(`series.${idx}.name`)"
                        hide-details="auto"
                      ></v-text-field>
                    </v-col>

                    <v-col cols="6" sm="3">
                      <v-select
                        :model-value="s.series_type"
                        :items="seriesTypes"
                        :label="$t('type') || 'Type'"
                        prepend-inner-icon="mdi-chart-line"
                        variant="outlined"
                        rounded
                        density="compact"
                        color="#0d9488"
                        hide-details
                        @update:model-value="val => onSeriesTypeChange(s, idx, val)"
                      ></v-select>
                    </v-col>

                    <v-col cols="6" sm="2">
                      <v-select
                        v-model="s.measure_unit"
                        :items="measureUnits"
                        :label="$t('measure_unit') || 'Unité'"
                        prepend-inner-icon="mdi-ruler"
                        variant="outlined"
                        rounded
                        density="compact"
                        color="#0d9488"
                        hide-details
                      ></v-select>
                    </v-col>

                    <v-col cols="12" sm="2" class="d-flex align-center">
                      <v-switch
                        :model-value="s.is_formula"
                        :label="$t('formula_mode') || 'Formule'"
                        color="purple"
                        density="compact"
                        hide-details
                        @update:model-value="(val) => onToggleFormula(s, idx, val)"
                      ></v-switch>
                    </v-col>
                  </v-row>

                  <!-- Harmonious Color Swatches -->
                  <div class="color-swatches-strip mb-3 d-flex align-center ga-2 flex-wrap">
                    <span class="text-caption font-weight-medium text-medium-emphasis mr-1">{{ $t('color') || 'Couleur' }}:</span>
                    <button
                      v-for="c in designerColors"
                      :key="c"
                      type="button"
                      class="color-dot-btn"
                      :style="{ backgroundColor: c }"
                      :class="{ 'is-selected': s.color === c }"
                      @click="s.color = c"
                    >
                      <v-icon v-if="s.color === c" size="12" color="white">mdi-check</v-icon>
                    </button>
                    <!-- Native Custom Picker fallback -->
                    <div class="custom-color-picker-wrap ml-2">
                      <input
                        type="color"
                        v-model="s.color"
                        class="custom-color-input"
                        :title="$t('custom_color') || 'Couleur personnalisée'"
                      />
                    </div>
                  </div>

                  <!-- Standard Database Query Mode -->
                  <template v-if="!s.is_formula">
                    <div class="source-pipeline-card rounded-xl pa-4 mb-3 border">
                      <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                        {{ $t('data_source') || 'Source de données' }}
                      </div>
                      <div class="d-flex align-center ga-2 flex-wrap mb-3">
                        <v-btn
                          v-for="src in dataSources"
                          :key="src.value"
                          size="small"
                          rounded="lg"
                          :variant="s.data_source === src.value ? 'flat' : 'outlined'"
                          :color="s.data_source === src.value ? '#0d9488' : 'grey'"
                          :prepend-icon="src.icon"
                          @click="onSelectSeriesSource(s, idx, src.value)"
                        >
                          {{ src.title }}
                        </v-btn>
                      </div>

                      <v-row dense>
                        <v-col cols="12" sm="4">
                          <v-select
                            v-model="s.aggregate_field"
                            :items="getAggFields(s.data_source)"
                            :label="$t('aggregate_field') || 'Champ métrique'"
                            prepend-inner-icon="mdi-database-search"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            hide-details
                          ></v-select>
                        </v-col>
                        <v-col cols="6" sm="4">
                          <v-select
                            v-model="s.aggregate_function"
                            :items="aggFunctions"
                            :label="$t('aggregate_function') || 'Fonction'"
                            prepend-inner-icon="mdi-calculator"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            hide-details
                          ></v-select>
                        </v-col>
                        <v-col cols="6" sm="4">
                          <v-select
                            v-model="s.group_by"
                            :items="groupByOptions"
                            :label="$t('group_by_period') || 'Regroupement'"
                            prepend-inner-icon="mdi-calendar-clock"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            hide-details
                          ></v-select>
                        </v-col>
                      </v-row>
                    </div>

                    <!-- Contextual Filters Section -->
                    <div class="filters-card rounded-xl pa-4 border mb-2">
                      <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                        {{ $t('filters') || 'Filtres contextuels' }}
                      </div>
                      <v-row dense>
                        <v-col v-if="showFilter(s.data_source, 'category')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.category_id"
                            :items="getCategoryOptions(s.data_source)"
                            :label="$t('category') || 'Catégorie'"
                            prepend-inner-icon="mdi-tag-outline"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'fish_process_type')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.fish_process_type_id"
                            :items="fishProcessTypeOptions"
                            :label="$t('process_types') || 'Type de traitement'"
                            prepend-inner-icon="mdi-cogs"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'supplier')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.supplier_id"
                            :items="supplierOptions"
                            :label="$t('supplier') || 'Fournisseur'"
                            prepend-inner-icon="mdi-account-group"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'client')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.client_id"
                            :items="clientOptions"
                            :label="$t('client') || 'Client'"
                            prepend-inner-icon="mdi-account-tie"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'fishery')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.fishery_id"
                            :items="fisheryOptions"
                            :label="$t('fishery') || 'Zone de pêche'"
                            prepend-inner-icon="mdi-fish"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'origin')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.origin_id"
                            :items="originOptions"
                            :label="$t('origin') || 'Origine'"
                            prepend-inner-icon="mdi-map-marker"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'ship')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.ship_id"
                            :items="shipOptions"
                            :label="$t('ship') || 'Bateau'"
                            prepend-inner-icon="mdi-ferry"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'stockable')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.stockable_id"
                            :items="stockableOptions"
                            :label="$t('product') || 'Espèce / Article'"
                            prepend-inner-icon="mdi-package-variant"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'warehouse')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.warehouse_id"
                            :items="warehouseOptions"
                            :label="$t('warehouse_name') || 'Chambre / Entrepôt'"
                            prepend-inner-icon="mdi-warehouse"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'warehouse_category')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.warehouse_category_id"
                            :items="warehouseCategoryOptions"
                            :label="$t('warehouse_category') || 'Catégorie Entrepôt'"
                            prepend-inner-icon="mdi-shape"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'production_type')" cols="12" sm="4">
                          <v-select
                            v-model="s.filters.production_type"
                            :items="productionTypeOptions"
                            :label="$t('production_type') || 'Type de production'"
                            prepend-inner-icon="mdi-factory"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-select>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'direction')" cols="12" sm="4">
                          <v-select
                            v-model="s.filters.direction"
                            :items="directionOptions"
                            :label="$t('direction') || 'Destination'"
                            prepend-inner-icon="mdi-compass-outline"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-select>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'section')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.section_id"
                            :items="sectionOptions"
                            :label="$t('section') || 'Section'"
                            prepend-inner-icon="mdi-layers-outline"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                        <v-col v-if="showFilter(s.data_source, 'corporal')" cols="12" sm="4">
                          <v-autocomplete
                            v-model="s.filters.corporal_id"
                            :items="corporalOptions"
                            :label="$t('corporal') || 'Caporal'"
                            prepend-inner-icon="mdi-account-star"
                            variant="outlined"
                            rounded
                            density="compact"
                            color="#0d9488"
                            clearable
                            hide-details
                          ></v-autocomplete>
                        </v-col>
                      </v-row>
                    </div>
                  </template>

                  <!-- Formula Calculation Mode -->
                  <template v-else>
                    <div class="formula-builder-card rounded-xl pa-4 border">
                      <div class="d-flex align-center justify-space-between mb-2">
                        <span class="text-caption font-weight-bold text-medium-emphasis">
                          {{ $t('formula_expression') || 'Expression mathématique' }}
                        </span>
                        <span class="text-caption text-purple font-weight-medium">Ex: (S0 / S1) * 100</span>
                      </div>

                      <v-text-field
                        v-model="s.formula_expression"
                        placeholder="(S0 / S1) * 100"
                        prepend-inner-icon="mdi-function-variant"
                        variant="outlined"
                        rounded
                        density="compact"
                        color="purple"
                        class="mb-3"
                        :error-messages="getFieldError(`series.${idx}.formula_expression`)"
                        hide-details="auto"
                      ></v-text-field>

                      <!-- Interactive Tokens Bar -->
                      <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                        {{ $t('click_token_to_insert') || 'Cliquez pour insérer dans la formule' }}:
                      </div>
                      <div class="d-flex align-center ga-1 flex-wrap mb-3">
                        <v-chip
                          v-for="(refSeries, rIdx) in form.series"
                          :key="`ref-${rIdx}`"
                          v-show="rIdx !== idx && !refSeries.is_formula"
                          size="small"
                          color="purple"
                          variant="tonal"
                          class="cursor-pointer font-weight-bold"
                          @click="appendFormulaToken(s, `S${rIdx}`)"
                        >
                          S{{ rIdx }} ({{ refSeries.name || `S${rIdx}` }})
                        </v-chip>

                        <v-chip
                          v-for="op in ['+', '-', '*', '/', '(', ')', '* 100']"
                          :key="op"
                          size="small"
                          variant="outlined"
                          class="cursor-pointer font-weight-bold"
                          @click="appendFormulaToken(s, ` ${op} `)"
                        >
                          {{ op }}
                        </v-chip>
                      </div>

                      <v-select
                        v-model="s.group_by"
                        :items="groupByOptions"
                        :label="$t('group_by_period') || 'Période'"
                        prepend-inner-icon="mdi-calendar-clock"
                        variant="outlined"
                        rounded
                        density="compact"
                        color="purple"
                        hide-details
                      ></v-select>
                    </div>
                  </template>

                  <!-- Per-Series ApexCharts Visual Design Controls -->
                  <SeriesDesignPanel
                    :series="s"
                    :chart-type="form.chart_type"
                    :chart-options="form.chart_options"
                    :series-index="idx"
                    :series-count="form.series.length"
                    @update:series-option="({ key, value }) => onSeriesOptionChange(idx, key, value)"
                    @update:chart-option="({ key, value }) => onChartOptionChange(key, value)"
                    @reset-series-options="resetSeriesDesign(idx)"
                  />
                </v-expansion-panel-text>
              </v-expansion-panel>
            </v-expansion-panels>

            <!-- Chart-Wide Design & Target Annotations (chart_options) -->
            <v-expansion-panels v-model="openChartDesignPanel" class="chart-design-panels mt-4">
              <v-expansion-panel class="chart-design-panel-card">
                <v-expansion-panel-title class="py-2 px-4">
                  <div class="d-flex align-center ga-2 flex-wrap flex-grow-1 pr-2">
                    <div class="chart-design-badge">
                      <v-icon size="18" color="#0d9488">mdi-tune-vertical-variant</v-icon>
                    </div>
                    <div>
                      <div class="text-subtitle-2 font-weight-bold">{{ $t('chart_wide_design') }}</div>
                      <div class="text-caption text-medium-emphasis">{{ $t('chart_wide_design_desc') }}</div>
                    </div>
                    <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold ml-1">
                      {{ form.chart_options.theme_palette === 'custom' ? $t('palette_custom_series') : form.chart_options.theme_palette }}
                    </v-chip>
                    <v-chip
                      v-if="(form.chart_options.annotations_yaxis || []).length > 0"
                      size="x-small"
                      color="#e11d48"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ $t('chart_badge_targets', { count: form.chart_options.annotations_yaxis.length }) }}
                    </v-chip>
                  </div>
                  <template #actions>
                    <div class="d-flex align-center ga-1" @click.stop>
                      <v-tooltip :text="$t('reset_chart_design')" location="top">
                        <template #activator="{ props }">
                          <v-btn
                            v-bind="props"
                            icon="mdi-restore"
                            size="x-small"
                            variant="text"
                            color="grey"
                            @click.stop="resetChartWideDesign"
                          />
                        </template>
                      </v-tooltip>
                    </div>
                  </template>
                </v-expansion-panel-title>

                <v-expansion-panel-text class="pt-3 px-4 pb-4">
                  <!-- Theme Palette & Drop Shadow -->
                  <div class="chart-wide-subcard rounded-xl pa-4 mb-3 border">
                    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                      <div class="d-flex align-center ga-2 text-caption font-weight-bold">
                        <v-icon size="16" color="#0d9488">mdi-palette-swatch</v-icon>
                        <span>{{ $t('theme_palette') }}</span>
                      </div>
                      <span
                        v-if="form.chart_options.theme_palette && form.chart_options.theme_palette !== 'custom'"
                        class="text-caption text-medium-emphasis"
                      >
                        {{ $t('palette_overrides_series_colors_hint') }}
                      </span>
                    </div>

                    <div class="palette-grid mb-3">
                      <button
                        type="button"
                        class="palette-chip-btn"
                        :class="{ 'is-active': (form.chart_options.theme_palette || 'custom') === 'custom' }"
                        @click="onChartOptionChange('theme_palette', 'custom')"
                      >
                        <div class="d-flex align-center ga-1">
                          <span
                            v-for="(sc, scIdx) in customSeriesPaletteDots"
                            :key="`cust-dot-${scIdx}`"
                            class="palette-dot"
                            :style="{ backgroundColor: sc }"
                          ></span>
                        </div>
                        <span class="palette-lbl">{{ $t('palette_custom_series') }}</span>
                      </button>

                      <button
                        v-for="(colors, pKey) in apexPalettes"
                        :key="pKey"
                        type="button"
                        class="palette-chip-btn"
                        :class="{ 'is-active': form.chart_options.theme_palette === pKey }"
                        @click="onChartOptionChange('theme_palette', pKey)"
                      >
                        <div class="d-flex align-center ga-1">
                          <span
                            v-for="(hex, hIdx) in colors"
                            :key="`${pKey}-${hIdx}`"
                            class="palette-dot"
                            :style="{ backgroundColor: hex }"
                          ></span>
                        </div>
                        <span class="palette-lbl">{{ pKey }}</span>
                      </button>
                    </div>

                    <v-divider class="my-3" />
                    <div class="d-flex align-center ga-2 text-caption font-weight-bold mb-2">
                      <v-icon size="16" color="#0d9488">mdi-box-shadow</v-icon>
                      <span>{{ $t('chart_drop_shadow') }}</span>
                    </div>
                    <v-row dense align="center">
                      <v-col cols="12" sm="4">
                        <v-switch
                          v-model="form.chart_options.drop_shadow_enabled"
                          :label="$t('chart_drop_shadow')"
                          color="#0d9488"
                          density="compact"
                          hide-details
                        />
                      </v-col>
                      <v-col cols="6" sm="4">
                        <div class="d-flex align-center justify-space-between text-caption mb-1">
                          <span class="text-medium-emphasis">{{ $t('shadow_blur') }}</span>
                          <span class="font-weight-bold">{{ form.chart_options.drop_shadow_blur ?? 4 }}px</span>
                        </div>
                        <v-slider
                          v-model="form.chart_options.drop_shadow_blur"
                          :disabled="!form.chart_options.drop_shadow_enabled"
                          :min="1"
                          :max="12"
                          :step="1"
                          color="#0d9488"
                          density="compact"
                          hide-details
                        />
                      </v-col>
                      <v-col cols="6" sm="4">
                        <div class="d-flex align-center justify-space-between text-caption mb-1">
                          <span class="text-medium-emphasis">{{ $t('shadow_opacity') }}</span>
                          <span class="font-weight-bold">{{ Math.round((form.chart_options.drop_shadow_opacity ?? 0.25) * 100) }}%</span>
                        </div>
                        <v-slider
                          v-model="form.chart_options.drop_shadow_opacity"
                          :disabled="!form.chart_options.drop_shadow_enabled"
                          :min="0.05"
                          :max="0.8"
                          :step="0.05"
                          color="#0d9488"
                          density="compact"
                          hide-details
                        />
                      </v-col>
                    </v-row>
                  </div>

                  <!-- Grid & Lines + Legend & Tooltip -->
                  <v-row dense class="mb-3">
                    <v-col v-if="!['pie', 'donut', 'polarArea'].includes(form.chart_type)" cols="12" md="6">
                      <div class="chart-wide-subcard rounded-xl pa-4 h-100 border">
                        <div class="d-flex align-center ga-2 text-caption font-weight-bold mb-3">
                          <v-icon size="16" color="#0d9488">mdi-grid</v-icon>
                          <span>{{ $t('grid_and_lines') }}</span>
                        </div>

                        <v-row dense align="center" class="mb-2">
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.grid_show"
                              :label="$t('grid_show')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <div class="d-flex align-center justify-space-between text-caption mb-1">
                              <span class="text-medium-emphasis">{{ $t('grid_dash_array') }}</span>
                              <span class="font-weight-bold">{{ form.chart_options.grid_stroke_dash_array || 0 }}px</span>
                            </div>
                            <v-slider
                              v-model="form.chart_options.grid_stroke_dash_array"
                              :disabled="!form.chart_options.grid_show"
                              :min="0"
                              :max="12"
                              :step="1"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                        </v-row>

                        <v-row dense>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.grid_yaxis_lines"
                              :disabled="!form.chart_options.grid_show"
                              :label="$t('grid_yaxis_lines')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.grid_xaxis_lines"
                              :disabled="!form.chart_options.grid_show"
                              :label="$t('grid_xaxis_lines')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                        </v-row>
                      </div>
                    </v-col>

                    <v-col cols="12" :md="['pie', 'donut', 'polarArea'].includes(form.chart_type) ? 12 : 6">
                      <div class="chart-wide-subcard rounded-xl pa-4 h-100 border">
                        <div class="d-flex align-center ga-2 text-caption font-weight-bold mb-3">
                          <v-icon size="16" color="#0d9488">mdi-format-list-bulleted</v-icon>
                          <span>{{ $t('legend_and_tooltip') }}</span>
                        </div>

                        <v-row dense align="center" class="mb-2">
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.legend_show"
                              :label="$t('legend_show')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.legend_floating"
                              :disabled="!form.chart_options.legend_show"
                              :label="$t('legend_floating')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                        </v-row>

                        <v-row dense class="mb-2">
                          <v-col cols="6">
                            <v-select
                              v-model="form.chart_options.legend_position"
                              :disabled="!form.chart_options.legend_show"
                              :items="legendPositionOptions"
                              :label="$t('legend_position')"
                              variant="outlined"
                              rounded
                              density="compact"
                              color="#0d9488"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-select
                              v-model="form.chart_options.legend_horizontal_align"
                              :disabled="!form.chart_options.legend_show"
                              :items="legendAlignOptions"
                              :label="$t('legend_align')"
                              variant="outlined"
                              rounded
                              density="compact"
                              color="#0d9488"
                              hide-details
                            />
                          </v-col>
                        </v-row>

                        <v-switch
                          v-if="!['pie', 'donut', 'polarArea'].includes(form.chart_type)"
                          :model-value="Boolean(form.chart_options.tooltip_shared)"
                          :label="$t('tooltip_shared')"
                          color="#0d9488"
                          density="compact"
                          hide-details
                          @update:model-value="onTooltipSharedToggle"
                        />
                      </div>
                    </v-col>
                  </v-row>

                  <!-- Data Labels & Stacking + Animations & Toolbar -->
                  <v-row dense class="mb-3">
                    <v-col cols="12" md="6">
                      <div class="chart-wide-subcard rounded-xl pa-4 h-100 border">
                        <div class="d-flex align-center ga-2 text-caption font-weight-bold mb-3">
                          <v-icon size="16" color="#0d9488">mdi-label-multiple-outline</v-icon>
                          <span>{{ $t('data_labels_and_stacking') }}</span>
                        </div>

                        <v-row dense align="center" class="mb-2">
                          <v-col cols="6">
                            <v-switch
                              :model-value="Boolean(form.chart_options.data_labels_enabled)"
                              :label="$t('global_data_labels')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                              @update:model-value="onDataLabelsToggle"
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.data_labels_pill"
                              :label="$t('data_labels_pill')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                        </v-row>

                        <div class="mb-2">
                          <div class="d-flex align-center justify-space-between text-caption mb-1">
                            <span class="text-medium-emphasis">{{ $t('data_labels_offset_y') }}</span>
                            <span class="font-weight-bold">{{ form.chart_options.data_labels_offset_y ?? 0 }}px</span>
                          </div>
                          <v-slider
                            v-model="form.chart_options.data_labels_offset_y"
                            :min="-30"
                            :max="30"
                            :step="2"
                            color="#0d9488"
                            density="compact"
                            hide-details
                          />
                        </div>

                        <v-row v-if="['bar', 'area', 'line', 'mixed'].includes(form.chart_type)" dense align="center" class="mt-2">
                          <v-col cols="6">
                            <v-switch
                              v-model="chartOptions.stacked"
                              :label="$t('stacked')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col v-if="form.chart_type === 'bar' && chartOptions.stacked" cols="6">
                            <v-select
                              v-model="form.chart_options.stack_type"
                              :items="stackTypeOptions"
                              :label="$t('stack_type')"
                              variant="outlined"
                              rounded
                              density="compact"
                              color="#0d9488"
                              hide-details
                            />
                          </v-col>
                        </v-row>
                      </div>
                    </v-col>

                    <v-col cols="12" md="6">
                      <div class="chart-wide-subcard rounded-xl pa-4 h-100 border">
                        <div class="d-flex align-center ga-2 text-caption font-weight-bold mb-3">
                          <v-icon size="16" color="#0d9488">mdi-animation-play-outline</v-icon>
                          <span>{{ $t('animations_and_toolbar') }}</span>
                        </div>

                        <v-row dense align="center" class="mb-2">
                          <v-col cols="5">
                            <v-switch
                              v-model="form.chart_options.animations_enabled"
                              :label="$t('animations_enabled')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="7">
                            <div class="d-flex align-center justify-space-between text-caption mb-1">
                              <span class="text-medium-emphasis">{{ $t('animations_speed_ms') }}</span>
                              <span class="font-weight-bold">{{ form.chart_options.animations_speed ?? 800 }}ms</span>
                            </div>
                            <v-slider
                              v-model="form.chart_options.animations_speed"
                              :disabled="!form.chart_options.animations_enabled"
                              :min="150"
                              :max="2000"
                              :step="50"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                        </v-row>

                        <v-divider class="my-2" />
                        <v-row dense>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.toolbar_show"
                              :label="$t('toolbar_show')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.toolbar_download"
                              :disabled="!form.chart_options.toolbar_show"
                              :label="$t('toolbar_download')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.toolbar_zoom"
                              :disabled="!form.chart_options.toolbar_show"
                              :label="$t('toolbar_zoom')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6">
                            <v-switch
                              v-model="form.chart_options.toolbar_pan"
                              :disabled="!form.chart_options.toolbar_show"
                              :label="$t('toolbar_pan')"
                              color="#0d9488"
                              density="compact"
                              hide-details
                            />
                          </v-col>
                        </v-row>
                      </div>
                    </v-col>
                  </v-row>

                  <!-- Horizontal Y-Axis Target Threshold Annotations -->
                  <div class="chart-wide-subcard rounded-xl pa-4 border">
                    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                      <div class="d-flex align-center ga-2 text-caption font-weight-bold">
                        <v-icon size="16" color="#e11d48">mdi-target</v-icon>
                        <span>{{ $t('target_annotations_title') }}</span>
                      </div>
                      <v-btn
                        v-if="!['pie', 'donut', 'polarArea', 'radar'].includes(form.chart_type)"
                        size="x-small"
                        variant="tonal"
                        color="#0d9488"
                        rounded="pill"
                        prepend-icon="mdi-plus"
                        @click="addTargetAnnotation"
                      >
                        {{ $t('add_target_line') }}
                      </v-btn>
                    </div>

                    <v-alert
                      v-if="['pie', 'donut', 'polarArea', 'radar'].includes(form.chart_type)"
                      variant="tonal"
                      color="#0d9488"
                      density="compact"
                      rounded="lg"
                      icon="mdi-information-outline"
                      class="text-caption"
                    >
                      {{ $t('annotations_cartesian_only_hint') }}
                    </v-alert>

                    <div v-else-if="!(form.chart_options.annotations_yaxis || []).length" class="text-caption text-medium-emphasis py-2">
                      {{ $t('no_target_annotations_hint') }}
                    </div>

                    <div v-else class="d-flex flex-column ga-2">
                      <div
                        v-for="(ann, aIdx) in form.chart_options.annotations_yaxis"
                        :key="`ann-${aIdx}`"
                        class="annotation-row rounded-lg pa-3 border"
                      >
                        <v-row dense align="center">
                          <v-col cols="6" sm="3">
                            <v-text-field
                              v-model.number="ann.y"
                              :label="$t('target_value')"
                              type="number"
                              prepend-inner-icon="mdi-crosshairs-gps"
                              variant="outlined"
                              rounded
                              density="compact"
                              color="#0d9488"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="6" sm="4">
                            <v-text-field
                              v-model="ann.labelText"
                              :label="$t('target_label')"
                              prepend-inner-icon="mdi-tag-text-outline"
                              variant="outlined"
                              rounded
                              density="compact"
                              color="#0d9488"
                              hide-details
                            />
                          </v-col>
                          <v-col cols="12" sm="4">
                            <div class="d-flex align-center ga-2 flex-wrap">
                              <button
                                v-for="tc in ['#e11d48', '#0d9488', '#d97706', '#0284c7']"
                                :key="tc"
                                type="button"
                                class="ann-color-dot"
                                :class="{ 'is-selected': ann.borderColor === tc }"
                                :style="{ backgroundColor: tc }"
                                :title="$t('target_line_color')"
                                @click="updateAnnotationColor(ann, tc)"
                              ></button>
                              <div class="custom-color-picker-wrap">
                                <input
                                  type="color"
                                  :value="ann.borderColor || '#e11d48'"
                                  class="custom-color-input"
                                  :title="$t('target_line_color')"
                                  @input="e => updateAnnotationColor(ann, e.target.value)"
                                />
                              </div>
                              <v-btn
                                size="x-small"
                                rounded="lg"
                                :variant="(ann.strokeDashArray ?? 5) > 0 ? 'flat' : 'outlined'"
                                :color="(ann.strokeDashArray ?? 5) > 0 ? '#0d9488' : 'grey'"
                                @click="ann.strokeDashArray = (ann.strokeDashArray ?? 5) > 0 ? 0 : 5"
                              >
                                {{ (ann.strokeDashArray ?? 5) > 0 ? $t('stroke_dashed') : $t('stroke_solid') }}
                              </v-btn>
                              <v-select
                                v-model.number="ann.borderWidth"
                                :items="[1, 2, 3, 4]"
                                :label="$t('target_line_width')"
                                variant="outlined"
                                rounded
                                density="compact"
                                color="#0d9488"
                                hide-details
                                style="max-width: 84px;"
                              />
                            </div>
                          </v-col>
                          <v-col cols="12" sm="1" class="d-flex justify-end">
                            <v-btn
                              icon="mdi-delete-outline"
                              size="x-small"
                              variant="text"
                              color="error"
                              @click="removeTargetAnnotation(aIdx)"
                            />
                          </v-col>
                        </v-row>
                      </div>
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>
            </v-expansion-panels>
          </div>

          <!-- STEP 4: Preview & Deploy -->
          <div v-show="step === 4" class="step-content">
            <div class="section-title-wrap mb-4">
              <div class="d-flex align-center ga-2">
                <v-icon color="#0d9488" size="20">mdi-eye-check-outline</v-icon>
                <span class="text-subtitle-1 font-weight-bold">{{ $t('step_preview') || 'Aperçu & Déploiement' }}</span>
              </div>
              <div class="text-caption text-medium-emphasis">{{ $t('step_preview_desc') || 'Vérifiez la visualisation finale et déployez-la sur votre tableau de bord' }}</div>
            </div>

            <template v-if="previewLoading">
              <div v-if="form.display_type === 'statistic'" class="kpi-executive-card rounded-xl pa-8 text-center mb-4">
                <v-skeleton-loader type="text" width="140" class="app-skel-cell mx-auto mb-3" />
                <v-skeleton-loader type="heading" width="180" height="44" class="app-skel-cell app-skel-kpi-num mx-auto mb-3" />
                <v-skeleton-loader type="text" width="130" class="app-skel-cell mx-auto" />
              </div>
              <div v-else class="chart-box-card rounded-xl pa-4 mb-4">
                <div class="d-flex align-center justify-space-between mb-3 px-2">
                  <div class="d-flex align-center ga-2 flex-grow-1">
                    <v-skeleton-loader type="avatar" width="22" height="22" class="app-skel-cell flex-shrink-0" />
                    <v-skeleton-loader type="heading" width="40%" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader type="chip" width="76" class="app-skel-cell" />
                </div>
                <v-skeleton-loader type="image" height="360" class="rounded-xl app-skel-transparent" />
              </div>
              <div class="spec-summary-strip rounded-lg pa-3 d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center ga-3 flex-wrap">
                  <v-skeleton-loader type="text" width="74" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="110" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="66" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="84" class="app-skel-cell" />
                </div>
                <v-skeleton-loader type="chip" width="62" class="app-skel-cell" />
              </div>
            </template>

            <template v-else>
              <!-- KPI Single Stat Mode Preview -->
              <div v-if="form.display_type === 'statistic'" class="kpi-executive-card rounded-xl pa-8 text-center mb-4">
                <div class="text-caption font-weight-bold text-uppercase text-medium-emphasis mb-2">
                  {{ form.title || ($t('visual_type_stat') || 'Indicateur KPI') }}
                </div>
                <div class="kpi-executive-number">
                  {{ previewStatValue }}
                </div>
                <div class="text-caption text-medium-emphasis mt-2">
                  {{ form.series[0]?.name }} • {{ form.series[0]?.measure_unit || 'Kg' }}
                </div>
              </div>

              <!-- ApexCharts Chart Preview -->
              <div v-else class="chart-box-card rounded-xl pa-4 mb-4">
                <div class="d-flex align-center justify-space-between mb-3 px-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon color="#0d9488" size="20">mdi-chart-box-outline</v-icon>
                    <span class="font-weight-bold text-subtitle-2">{{ form.title || $t('untitled_chart') }}</span>
                  </div>
                  <v-chip size="x-small" color="#0d9488" variant="tonal" class="font-weight-bold text-uppercase">
                    {{ form.chart_type }}
                  </v-chip>
                </div>
                <ChartPreview
                  :chart-config="form"
                  :categories="previewCategories"
                  :series="previewSeries"
                  :height="360"
                />
              </div>

              <!-- Specifications Summary Strip -->
              <div class="spec-summary-strip rounded-lg pa-3 d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center ga-3 flex-wrap text-caption text-medium-emphasis">
                  <span><strong>{{ $t('type') || 'Type' }}:</strong> {{ form.chart_type }}</span>
                  <span>•</span>
                  <span><strong>{{ $t('date_range') || 'Période' }}:</strong> {{ form.date_range_type }}</span>
                  <span>•</span>
                  <span><strong>{{ $t('series') || 'Séries' }}:</strong> {{ form.series.length }}</span>
                  <span>•</span>
                  <span><strong>{{ $t('grid_columns') || 'Largeur' }}:</strong> {{ form.grid_cols }}/12</span>
                </div>
                <v-chip size="x-small" :color="form.is_active ? 'success' : 'grey'" variant="tonal" class="font-weight-bold">
                  {{ form.is_active ? ($t('active') || 'Actif') : ($t('inactive') || 'Inactif') }}
                </v-chip>
              </div>
            </template>
          </div>

          <!-- Bottom Step Navigation Buttons -->
          <div class="d-flex align-center justify-space-between mt-6 pt-4 border-t">
            <v-btn
              v-if="step > 1"
              variant="outlined"
              color="#0d9488"
              rounded="lg"
              size="small"
              prepend-icon="mdi-arrow-left"
              @click="step--"
            >
              {{ $t('back') || 'Précédent' }}
            </v-btn>
            <div v-else></div>

            <div class="d-flex align-center ga-2">
              <v-btn
                v-if="step < 4"
                variant="flat"
                color="#0d9488"
                rounded="lg"
                size="small"
                append-icon="mdi-arrow-right"
                class="font-weight-bold px-4"
                @click="goNext"
              >
                {{ step === 3 ? ($t('step_preview') || 'Aperçu Direct') : ($t('next') || 'Suivant') }}
              </v-btn>
              <v-btn
                v-else
                variant="flat"
                color="#0d9488"
                rounded="lg"
                size="small"
                :loading="saving"
                prepend-icon="mdi-check-circle-outline"
                class="font-weight-bold px-5"
                @click="save"
              >
                {{ editing ? ($t('update') || 'Mettre à jour') : ($t('submit') || 'Déployer') }}
              </v-btn>
            </div>
          </div>
        </v-card>
      </v-col>

      <!-- RIGHT: Live Split Preview Panel (Optional side-by-side mode on desktop) -->
      <v-col
        v-if="showSplitPreview && $vuetify.display.lgAndUp"
        cols="12"
        lg="5"
      >
        <v-card class="split-preview-sticky-card rounded-xl pa-4" elevation="0">
          <div class="d-flex align-center justify-space-between mb-3">
            <div class="d-flex align-center ga-2">
              <v-icon color="#0d9488" size="18">mdi-television-guide</v-icon>
              <span class="text-subtitle-2 font-weight-bold">{{ $t('live_preview') || 'Aperçu en Direct' }}</span>
            </div>
            <v-btn
              size="x-small"
              icon="mdi-refresh"
              variant="text"
              color="#0d9488"
              @click="loadPreview"
            ></v-btn>
          </div>

          <template v-if="previewLoading">
            <div v-if="form.display_type === 'statistic'" class="kpi-executive-card rounded-xl pa-6 text-center">
              <v-skeleton-loader type="text" width="120" class="app-skel-cell mx-auto mb-2" />
              <v-skeleton-loader type="heading" width="150" height="38" class="app-skel-cell app-skel-kpi-num-sm mx-auto" />
            </div>
            <v-skeleton-loader v-else type="image" height="280" class="rounded-xl app-skel-transparent" />
          </template>
          <template v-else>
            <div v-if="form.display_type === 'statistic'" class="kpi-executive-card rounded-xl pa-6 text-center">
              <div class="text-caption font-weight-bold text-uppercase text-medium-emphasis mb-1">
                {{ form.title || ($t('visual_type_stat') || 'Indicateur KPI') }}
              </div>
              <div class="kpi-executive-number text-h4">
                {{ previewStatValue }}
              </div>
            </div>
            <div v-else>
              <ChartPreview
                :chart-config="form"
                :categories="previewCategories"
                :series="previewSeries"
                :height="280"
              />
            </div>
          </template>

          <!-- Live Series Chips -->
          <div class="mt-3 pt-3 border-t">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
              {{ $t('series') || 'Séries actives' }} ({{ form.series.length }})
            </div>
            <div class="d-flex align-center ga-1 flex-wrap">
              <v-chip
                v-for="(s, sIdx) in form.series"
                :key="sIdx"
                size="x-small"
                variant="tonal"
                :style="{ borderColor: s.color || '#0d9488' }"
                class="font-weight-medium"
              >
                <span class="series-color-dot mr-1" :style="{ backgroundColor: s.color || '#0d9488' }"></span>
                {{ s.name || `S${sIdx}` }} ({{ s.measure_unit || 'Kg' }})
              </v-chip>
            </div>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="snackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="440"
      @update:modelValue="onSnackbarVisibility"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        :color="snackbar.color === 'error' ? 'error' : '#0d9488'"
        height="3"
        class="mb-2"
        rounded
      ></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="snackbar.color" class="mr-2">
          {{ snackbar.color === 'success' ? 'mdi-check-circle' : 'mdi-alert-circle' }}
        </v-icon>
        <span class="font-weight-bold text-subtitle-2">{{ snackbar.text }}</span>
      </div>
      <div v-if="snackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ snackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="snackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useCustomChart } from '@/stores/CustomChart';
import ChartPreview from './ChartPreview.vue';
import SeriesDesignPanel from './SeriesDesignPanel.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { filterWarehousesByScope } from '@/utils/warehouseSelectHelper';

const DESIGNER_COLORS = [
  '#0d9488', // Ocean Teal
  '#0284c7', // Sky Blue
  '#2563eb', // Sapphire Blue
  '#059669', // Emerald Green
  '#d97706', // Warm Amber
  '#e11d48', // Crimson Coral
  '#7c3aed', // Purple Violet
  '#4f46e5', // Deep Indigo
  '#ea580c', // Bright Orange
  '#475569', // Slate Steel
];

const APEX_PALETTES = {
  palette1: ['#008FFB', '#00E396', '#FEB019', '#FF4560', '#775DD0'],
  palette2: ['#3f51b5', '#03a9f4', '#4caf50', '#f9ce1d', '#FF9800'],
  palette3: ['#33b2df', '#546E7A', '#d4526e', '#13d8aa', '#A5978B'],
  palette4: ['#4ecdc4', '#c7f464', '#81D4FA', '#fd6a6a', '#546E7A'],
  palette5: ['#2b908f', '#f9a3a4', '#90ee7e', '#fa4443', '#69d2e7'],
  palette6: ['#449DD1', '#F86624', '#EA3546', '#662E9B', '#C5D86D'],
  palette7: ['#D7263D', '#1B998B', '#2E294E', '#F46036', '#E2C044'],
  palette8: ['#662E9B', '#F86624', '#F9C80E', '#EA3546', '#43BCCD'],
  palette9: ['#5C4742', '#A5978B', '#8D5B4C', '#5A2A27', '#C4BBAF'],
  palette10: ['#A300D6', '#7D02EB', '#5653FE', '#2983FF', '#00B1F2'],
};

export default {
  name: 'ChartForm',
  components: { ChartPreview, SeriesDesignPanel, SegmentedPillToggle },
  props: {
    editChart: { type: Object, default: null }
  },
  emits: ['saved', 'cancel'],
  data() {
    return {
      step: 1,
      saving: false,
      openSeriesPanel: 0,
      openChartDesignPanel: null,
      showSplitPreview: true,
      previewLoading: false,
      previewCategories: [],
      previewSeries: [],
      chartOptions: { stacked: false },
      _tooltipTouched: false,
      _dataLabelsTouched: false,
      _legendPosTouched: false,
      _lastFetchedQuerySig: '',
      serverErrors: {},
      snackbar: { show: false, text: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
      designerColors: DESIGNER_COLORS,
      apexPalettes: APEX_PALETTES,
      form: this.getDefaultForm(),
    };
  },
  beforeUnmount() {
    clearTimeout(this._previewTimer);
    clearInterval(this.snackbarTimer);
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    store() { return useCustomChart(); },
    editing() { return !!this.editChart?.id && typeof this.editChart.id === 'number'; },
    lang() { return this.main.lang?.code || 'en'; },

    displayTypeOptions() {
      return [
        {
          value: 'chart',
          label: this.$t('chart') || 'Chart',
          icon: 'mdi-chart-areaspline',
        },
        {
          value: 'statistic',
          label: this.$t('visual_type_stat') || 'Single Executive KPI',
          icon: 'mdi-numeric-1-box-outline',
        },
      ];
    },

    steps() {
      return [
        { step: 1, title: this.$t('step_identity') || 'Identité', sub: this.$t('chart_type') || 'Type & Grille' },
        { step: 2, title: this.$t('step_dates') || 'Horizon', sub: this.$t('date_range') || 'Période' },
        { step: 3, title: this.$t('step_series') || 'Séries', sub: this.$t('configured_series') || 'Données & Filtres' },
        { step: 4, title: this.$t('step_preview') || 'Aperçu', sub: this.$t('deploy') || 'Finalisation' },
      ];
    },

    chartTypeCards() {
      return [
        { value: 'bar', title: this.$t('visual_type_bar') || 'Barres', icon: 'mdi-chart-bar', desc: this.$t('visual_type_bar_desc') || 'Comparaison de volumes' },
        { value: 'line', title: this.$t('visual_type_line') || 'Courbe', icon: 'mdi-chart-line', desc: this.$t('visual_type_line_desc') || 'Tendances et progression' },
        { value: 'area', title: this.$t('visual_type_area') || 'Aires', icon: 'mdi-chart-areaspline', desc: this.$t('visual_type_area_desc') || 'Volumes cumulatifs' },
        { value: 'donut', title: this.$t('visual_type_donut') || 'Donut', icon: 'mdi-chart-donut', desc: this.$t('visual_type_donut_desc') || 'Proportions & parts' },
        { value: 'pie', title: this.$t('visual_type_pie') || 'Camembert', icon: 'mdi-chart-pie', desc: this.$t('visual_type_pie_desc') || 'Répartition d\'un ensemble' },
        { value: 'mixed', title: this.$t('visual_type_mixed') || 'Mixte', icon: 'mdi-chart-multiline', desc: this.$t('visual_type_mixed_desc') || 'Barres + Lignes combinées' },
        { value: 'radar', title: this.$t('visual_type_radar') || 'Radar', icon: 'mdi-spider-web', desc: this.$t('visual_type_radar_desc') || 'Performance multi-critères' },
        { value: 'scatter', title: this.$t('visual_type_scatter'), icon: 'mdi-chart-scatter-plot', desc: this.$t('visual_type_scatter_desc') },
        { value: 'polarArea', title: this.$t('visual_type_polar_area'), icon: 'mdi-chart-arc', desc: this.$t('visual_type_polar_area_desc') },
      ];
    },

    dateRangeCards() {
      return [
        { value: 'dynamic', title: this.$t('dynamic_range') || 'Dynamique', icon: 'mdi-sync', desc: this.$t('dynamic_range_desc') || 'Synchronisé en direct avec le sélecteur du tableau de bord' },
        { value: 'fixed_month', title: this.$t('fixed_month') || 'Mois Spécifique', icon: 'mdi-calendar-month', desc: this.$t('fixed_month_desc') || 'Données verrouillées sur un mois précis' },
        { value: 'fixed_year', title: this.$t('fixed_year') || 'Année Fiscale', icon: 'mdi-calendar-range', desc: this.$t('fixed_year_desc') || 'Bilan annuel consolidé' },
        { value: 'all', title: this.$t('all_dates') || 'Tout l\'historique', icon: 'mdi-all-inclusive', desc: this.$t('all_dates_desc') || 'Toutes les archives sans borne' },
      ];
    },

    months() {
      return Array.from({ length: 12 }, (_, i) => ({
        title: String(i + 1).padStart(2, '0'),
        value: i + 1,
      }));
    },
    years() {
      const y = new Date().getFullYear();
      return Array.from({ length: 10 }, (_, i) => y - 5 + i);
    },
    seriesTypes() {
      const cartesian = [
        { title: this.$t('visual_type_bar') || 'Barre / Colonne', value: 'column' },
        { title: this.$t('visual_type_line') || 'Ligne', value: 'line' },
        { title: this.$t('visual_type_area') || 'Aire', value: 'area' },
        { title: this.$t('visual_type_scatter'), value: 'scatter' },
      ];
      if (this.form.chart_type === 'mixed') {
        return cartesian;
      }
      return [
        ...cartesian,
        { title: this.$t('visual_type_donut') || 'Donut', value: 'donut' },
        { title: this.$t('visual_type_pie') || 'Camembert', value: 'pie' },
        { title: this.$t('visual_type_radar'), value: 'radar' },
        { title: this.$t('visual_type_polar_area'), value: 'polarArea' },
      ];
    },
    customSeriesPaletteDots() {
      const dots = (this.form.series || []).map(s => s.color).filter(Boolean).slice(0, 5);
      return dots.length ? dots : this.designerColors.slice(0, 5);
    },
    legendPositionOptions() {
      return [
        { title: this.$t('pos_top'), value: 'top' },
        { title: this.$t('pos_bottom_label'), value: 'bottom' },
        { title: this.$t('pos_left'), value: 'left' },
        { title: this.$t('pos_right'), value: 'right' },
      ];
    },
    legendAlignOptions() {
      return [
        { title: this.$t('align_left'), value: 'left' },
        { title: this.$t('align_center'), value: 'center' },
        { title: this.$t('align_right'), value: 'right' },
      ];
    },
    stackTypeOptions() {
      return [
        { title: this.$t('stack_normal'), value: 'normal' },
        { title: this.$t('stack_percent'), value: '100%' },
      ];
    },
    dataQuerySignature() {
      return JSON.stringify({
        display_type: this.form.display_type,
        date_range_type: this.form.date_range_type,
        fixed_month: this.form.fixed_month,
        fixed_year: this.form.fixed_year,
        dynamic_start: this.form.dynamic_start,
        dynamic_end: this.form.dynamic_end,
        series: (this.form.series || []).map(s => ({
          is_visible: s.is_visible !== false,
          data_source: s.data_source,
          aggregate_field: s.aggregate_field,
          aggregate_function: s.aggregate_function,
          group_by: s.group_by,
          filters: s.filters,
          is_formula: Boolean(s.is_formula),
          formula_expression: s.formula_expression,
        })),
      });
    },
    measureUnits() {
      return [
        { title: 'Kg (Poids)', value: 'Kg' },
        { title: 'DH (Montant)', value: 'DH' },
        { title: 'DH/KG (Prix Moyen)', value: 'DH/KG' },
        { title: '% (Pourcentage)', value: '%' },
      ];
    },
    dataSources() {
      return [
        { title: this.$t('source_charges') || 'Charges / Achats', value: 'charges', icon: 'mdi-cart-outline' },
        { title: this.$t('source_productions') || 'Productions', value: 'productions', icon: 'mdi-factory' },
        { title: this.$t('source_shippings') || 'Expéditions / Ventes', value: 'shippings', icon: 'mdi-truck-cargo-container' },
        { title: this.$t('source_warehouses') || 'Entrepôts / Stocks', value: 'warehouses', icon: 'mdi-snowflake' },
        { title: this.$t('source_fortnight') || 'Main-d\'œuvre (Quinzaine)', value: 'fortnight_activities', icon: 'mdi-account-group' },
        { title: this.$t('source_static_charges') || 'Charges Fixes', value: 'static_charges', icon: 'mdi-cash-multiple' },
      ];
    },
    aggFunctions() {
      return [
        { title: 'SUM (Somme)', value: 'sum' },
        { title: 'AVG (Moyenne)', value: 'avg' },
        { title: 'COUNT (Nombre)', value: 'count' },
        { title: 'MIN (Minimum)', value: 'min' },
        { title: 'MAX (Maximum)', value: 'max' },
      ];
    },
    groupByOptions() {
      return [
        { title: this.$t('day') || 'Par Jour', value: 'day' },
        { title: this.$t('month') || 'Par Mois', value: 'month' },
        { title: this.$t('year') || 'Par Année', value: 'year' },
      ];
    },

    fishProcessTypeOptions() {
      return (this.auth.fish_process_type?.list || []).map(f => ({ title: f.name, value: f.id }));
    },
    supplierOptions() {
      return (this.auth.supplier?.list || []).map(s => ({ title: s.name, value: s.id }));
    },
    clientOptions() {
      return (this.auth.client?.list || []).map(c => ({ title: c.name, value: c.id }));
    },
    fisheryOptions() {
      return (this.auth.fishery?.list || []).map(f => ({ title: f.name, value: f.id }));
    },
    stockableOptions() {
      const items = [];
      (this.auth.fish_type?.list || []).forEach(f => {
        items.push({ title: f[`name_${this.lang}`] || f.name_fr || f.name_en, value: f.id });
      });
      return items;
    },
    originOptions() {
      return (this.auth.origin?.list || []).map(o => ({ title: o.name, value: o.id }));
    },
    shipOptions() {
      return (this.auth.ship?.list || []).map(s => ({ title: s.name, value: s.id }));
    },
    sectionOptions() {
      return (this.auth.section?.list || []).map(s => ({
        title: s[`name_${this.lang}`] || s.name_fr || s.name_en || s.name,
        value: s.id,
      }));
    },
    corporalOptions() {
      return (this.auth.corporal?.list || []).map(c => ({ title: c.name, value: c.id }));
    },
    productionTypeOptions() {
      return [
        { title: this.$t('intern') || 'Interne', value: 'intern' },
        { title: this.$t('extern') || 'Externe', value: 'extern' },
        { title: this.$t('standard') || 'Standard', value: 'standard' },
        { title: this.$t('sous_traitance') || 'Sous-traitance', value: 'sous_traitance' },
        { title: this.$t('guano') || 'Guano', value: 'guano' },
      ];
    },
    directionOptions() {
      return [
        { title: this.$t('local') || 'Local', value: 'local' },
        { title: this.$t('export') || 'Export', value: 'export' },
      ];
    },
    warehouseOptions() {
      return filterWarehousesByScope(this.auth.warehouse?.list || [], 'merchandise').map(w => ({ title: w.name, value: w.id }));
    },
    warehouseCategoryOptions() {
      const cats = {};
      filterWarehousesByScope(this.auth.warehouse?.list || [], 'merchandise').forEach(w => {
        if (w.category?.id) {
          cats[w.category.id] = { title: w.category.name, value: w.category.id };
        } else if (w.warehouse_category_id) {
          cats[w.warehouse_category_id] = { title: `Catégorie #${w.warehouse_category_id}`, value: w.warehouse_category_id };
        }
      });
      return Object.values(cats);
    },

    previewStatValue() {
      if (!this.previewSeries?.length || !this.previewSeries[0]?.data?.length) return '0.00';
      const unit = this.previewSeries[0].measure_unit || '';
      const total = this.previewSeries[0].data.reduce((sum, v) => sum + (parseFloat(v) || 0), 0);
      const suffix = unit ? ` ${unit}` : '';
      const formatted = total.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).replace(/\u202F/g, ' ').replace(',', '.');
      if (unit === '%') return formatted + '%';
      return formatted + suffix;
    },
  },
  watch: {
    editChart: {
      handler(v) {
        if (v) {
          this.loadEdit(v);
        } else {
          this.resetForm();
        }
      },
      immediate: true,
    },
    'form.chart_type'(newType) {
      this.updateSeriesTypesForMainType(newType);
      this.syncPreviewSeriesVisuals();
      this.loadPreview();
    },
    'form.display_type'() {
      this.loadPreview();
    },
    dataQuerySignature() {
      this.loadPreviewDebounced();
    },
    'chartOptions.stacked'(val) {
      if (this.form?.chart_options) {
        this.form.chart_options.stacked = Boolean(val);
      }
    },
    'form.chart_options': {
      deep: true,
      handler(val) {
        const stacked = Boolean(val?.stacked);
        if (this.chartOptions.stacked !== stacked) {
          this.chartOptions.stacked = stacked;
        }
        this.loadPreviewDebounced();
      },
    },
    'form.series': {
      deep: true,
      handler() {
        this.loadPreviewDebounced();
      },
    },
  },
  methods: {
    plainObject(val) {
      return val && typeof val === 'object' && !Array.isArray(val) ? val : {};
    },
    getDefaultChartOptions(overrides = {}) {
      return {
        stacked: false,
        stack_type: 'normal',

        bar_horizontal: false,
        bar_column_width: '55%',
        bar_border_radius: 6,
        bar_border_radius_application: 'end',
        bar_border_radius_when_stacked: 'last',
        bar_distributed: false,
        bar_data_labels_position: 'top',

        pie_custom_scale: 1,
        pie_offset_x: 0,
        pie_offset_y: 0,
        pie_expand_on_click: true,
        pie_start_angle: 0,
        pie_end_angle: 360,
        pie_stroke_width: 2,
        pie_data_labels_offset: 0,
        donut_size: '60%',
        donut_labels_show: true,
        donut_total_show: true,
        donut_total_always: false,
        donut_total_label: 'Total',

        radar_size: null,
        radar_polygon_stroke_color: null,
        radar_connector_color: null,
        radar_polygon_fill_colors: null,

        stroke_line_cap: 'round',
        marker_hover_offset: 3,
        gradient_shade: 'light',
        gradient_type: 'vertical',
        pattern_width: 6,
        pattern_height: 6,

        animations_enabled: true,
        animations_speed: 800,

        legend_show: true,
        legend_position: 'top',
        legend_horizontal_align: 'center',
        legend_floating: false,

        grid_show: true,
        grid_stroke_dash_array: 4,
        grid_xaxis_lines: false,
        grid_yaxis_lines: true,

        data_labels_enabled: false,
        data_labels_pill: false,
        data_labels_offset_y: 0,

        tooltip_shared: false,
        tooltip_intersect: true,

        toolbar_show: true,
        toolbar_download: true,
        toolbar_zoom: false,
        toolbar_pan: false,

        drop_shadow_enabled: false,
        drop_shadow_blur: 4,
        drop_shadow_opacity: 0.25,

        theme_palette: 'custom',

        annotations_yaxis: [],
        ...this.plainObject(overrides),
      };
    },
    getDefaultSeriesOptions(overrides = {}) {
      return {
        stroke_style: 'solid',
        stroke_width: null,
        stroke_curve: 'smooth',
        stroke_line_cap: 'round',
        stroke_color: null,

        marker_size: null,
        marker_shape: 'circle',
        marker_stroke_width: 2,

        fill_type: null,
        fill_opacity: null,
        gradient_opacity_from: null,
        gradient_opacity_to: null,
        pattern_style: 'slantedLines',
        pattern_stroke_width: 2,

        data_labels_enabled: null,
        drop_shadow_enabled: false,

        yaxis_opposite: false,
        yaxis_min: null,
        yaxis_max: null,
        yaxis_logarithmic: false,
        ...this.plainObject(overrides),
      };
    },
    getDefaultForm() {
      return {
        title: '',
        chart_type: 'bar',
        display_type: 'chart',
        date_range_type: 'dynamic',
        fixed_month: null,
        fixed_year: new Date().getFullYear(),
        dynamic_start: new Date(new Date().getFullYear(), 0, 1).toISOString().slice(0, 10),
        dynamic_end: new Date().toISOString().slice(0, 10),
        grid_cols: 6,
        is_active: true,
        chart_options: this.getDefaultChartOptions(),
        series: [this.getDefaultSeries(0)],
      };
    },
    getDefaultSeries(idx, overrides = {}) {
      const series = {
        name: '',
        series_type: 'column',
        measure_unit: 'Kg',
        is_visible: true,
        color: DESIGNER_COLORS[idx % DESIGNER_COLORS.length],
        data_source: 'productions',
        aggregate_field: 'total_weight',
        aggregate_function: 'sum',
        group_by: 'month',
        filters: {},
        series_options: this.getDefaultSeriesOptions(overrides.series_options),
        is_formula: false,
        formula_expression: '',
        formula_series_refs: [],
        sort_order: idx,
        ...overrides,
      };
      series.filters = this.plainObject(series.filters);
      series.series_options = this.getDefaultSeriesOptions(series.series_options);
      if (!series.name) {
        series.name = this.buildDefaultSeriesName(series, idx);
      }
      return series;
    },
    buildDefaultSeriesName(series, idx) {
      if (series?.is_formula) {
        return `${this.$t('formula') || 'Formule'} (S${idx})`;
      }
      const source = series?.data_source || 'productions';
      const sourceTitles = {
        charges: this.$t('source_charges') || 'Charges / Achats',
        productions: this.$t('source_productions') || 'Productions',
        shippings: this.$t('source_shippings') || 'Expéditions / Ventes',
        warehouses: this.$t('source_warehouses') || 'Entrepôts / Stocks',
        fortnight_activities: this.$t('source_fortnight') || 'Main-d\'œuvre',
        static_charges: this.$t('source_static_charges') || 'Charges Fixes',
      };
      return `${sourceTitles[source] || source} (S${idx})`;
    },
    onSelectSeriesSource(series, idx, nextSource) {
      const prevAutoName = this.buildDefaultSeriesName(series, idx);
      const isUsingAutoName = !series.name?.trim() || series.name.trim() === prevAutoName;
      series.data_source = nextSource;
      const validFields = this.getAggFields(nextSource).map(f => f.value);
      if (!validFields.includes(series.aggregate_field)) {
        series.aggregate_field = validFields[0] || 'total_weight';
      }
      if (isUsingAutoName) {
        series.name = this.buildDefaultSeriesName(series, idx);
      }
    },
    onToggleFormula(series, idx, isFormula) {
      const prevAutoName = this.buildDefaultSeriesName(series, idx);
      const isUsingAutoName = !series.name?.trim() || series.name.trim() === prevAutoName;
      series.is_formula = Boolean(isFormula);
      if (isUsingAutoName) {
        series.name = this.buildDefaultSeriesName(series, idx);
      }
    },
    getFieldError(field) {
      const errs = this.serverErrors?.[field];
      return Array.isArray(errs) ? errs : (errs ? [errs] : []);
    },
    onSnackbarVisibility(val) {
      if (!val) {
        window.clearInterval(this.snackbarTimer);
      }
    },
    showLocalSnackbar(text, color = 'success', detail = '') {
      window.clearInterval(this.snackbarTimer);
      this.snackbar = { show: true, text, detail, color };
      this.snackbarProgress = 100;
      this.snackbarTimer = window.setInterval(() => {
        this.snackbarProgress -= 1.25;
        if (this.snackbarProgress <= 0) {
          window.clearInterval(this.snackbarTimer);
        }
      }, 100);
    },
    buildNormalizedPayload() {
      const cleanFilters = (filters = {}) => {
        const cleaned = {};
        Object.entries(this.plainObject(filters)).forEach(([k, v]) => {
          if (v !== null && v !== undefined && v !== '') {
            cleaned[k] = v;
          }
        });
        return cleaned;
      };

      const cleanSeriesOptions = (opts = {}, seriesType = 'column') => {
        const cleaned = { ...this.getDefaultSeriesOptions(opts) };
        const numericKeys = [
          'stroke_width',
          'marker_size',
          'marker_stroke_width',
          'fill_opacity',
          'gradient_opacity_from',
          'gradient_opacity_to',
          'pattern_stroke_width',
          'yaxis_min',
          'yaxis_max',
        ];
        numericKeys.forEach(k => {
          const val = cleaned[k];
          if (val === '' || val === null || val === undefined || Number.isNaN(Number(val))) {
            cleaned[k] = null;
          } else {
            cleaned[k] = Number(val);
          }
        });
        if ((this.form.chart_type === 'scatter' || seriesType === 'scatter') && cleaned.marker_size !== null && cleaned.marker_size < 4) {
          cleaned.marker_size = 4;
        }
        return cleaned;
      };

      const series = (this.form.series || []).map((s, idx) => {
        const trimmedName = (s.name || '').trim();
        return {
          ...s,
          name: trimmedName || this.buildDefaultSeriesName(s, idx),
          filters: cleanFilters(s.filters),
          series_options: cleanSeriesOptions(s.series_options, s.series_type),
          sort_order: idx,
        };
      });

      const rawChartOpts = this.getDefaultChartOptions(this.form.chart_options);
      const tooltipShared = Boolean(rawChartOpts.tooltip_shared);
      const cleanAnnotations = (Array.isArray(rawChartOpts.annotations_yaxis) ? rawChartOpts.annotations_yaxis : [])
        .filter(a => a && a.y !== null && a.y !== undefined && a.y !== '' && Number.isFinite(Number(a.y)))
        .map(a => ({
          y: Number(a.y),
          y2: a.y2 !== null && a.y2 !== undefined && a.y2 !== '' && Number.isFinite(Number(a.y2)) ? Number(a.y2) : null,
          borderColor: a.borderColor || '#e11d48',
          borderWidth: Number(a.borderWidth || 2),
          strokeDashArray: Number(a.strokeDashArray ?? 5),
          fillColor: a.fillColor || 'rgba(225,29,72,0.12)',
          opacity: Number(a.opacity ?? 0.2),
          yAxisIndex: Number(a.yAxisIndex || 0),
          labelText: (a.labelText || '').trim(),
          labelBgColor: a.labelBgColor || a.borderColor || '#e11d48',
          labelTextColor: a.labelTextColor || '#ffffff',
        }));

      return {
        ...this.form,
        title: (this.form.title || '').trim(),
        chart_options: {
          ...rawChartOpts,
          stacked: Boolean(this.chartOptions.stacked || rawChartOpts.stacked),
          tooltip_shared: tooltipShared,
          tooltip_intersect: !tooltipShared,
          gradient_type: rawChartOpts.gradient_type === 'diagonal1' ? 'diagonal' : (rawChartOpts.gradient_type || 'vertical'),
          annotations_yaxis: cleanAnnotations,
        },
        series,
      };
    },
    loadEdit(chart) {
      this.serverErrors = {};
      const rawChartOpts = this.plainObject(chart.chart_options);
      const ct = chart.chart_type || 'bar';
      const typeDefaults = {
        ...(['pie', 'donut', 'polarArea'].includes(ct) ? { data_labels_enabled: true, legend_position: 'bottom' } : {}),
        ...(['line', 'area', 'mixed'].includes(ct) ? { tooltip_shared: true, tooltip_intersect: false } : {}),
      };
      this._tooltipTouched = Object.prototype.hasOwnProperty.call(rawChartOpts, 'tooltip_shared');
      this._dataLabelsTouched = Object.prototype.hasOwnProperty.call(rawChartOpts, 'data_labels_enabled');
      this._legendPosTouched = Object.prototype.hasOwnProperty.call(rawChartOpts, 'legend_position');

      this.form = {
        ...chart,
        dynamic_start: chart.dynamic_start ? chart.dynamic_start.slice(0, 10) : null,
        dynamic_end: chart.dynamic_end ? chart.dynamic_end.slice(0, 10) : null,
        chart_options: this.getDefaultChartOptions({ ...typeDefaults, ...rawChartOpts }),
        series: (chart.series || []).map((s, idx) => this.getDefaultSeries(idx, {
          ...s,
          filters: this.plainObject(s.filters),
          series_options: this.plainObject(s.series_options),
        })),
      };
      this.chartOptions.stacked = Boolean(this.form.chart_options?.stacked);
      this.step = 1;
      this.loadPreview();
    },
    resetForm() {
      this.serverErrors = {};
      this._tooltipTouched = false;
      this._dataLabelsTouched = false;
      this._legendPosTouched = false;
      this.form = this.getDefaultForm();
      this.chartOptions.stacked = false;
      this.step = 1;
      this.loadPreview();
    },
    addSeries() {
      const newIdx = this.form.series.length;
      const ct = this.form.chart_type || 'bar';
      const defaultSeriesType = ct === 'bar' ? 'column' : (ct === 'mixed' ? 'line' : ct);
      this.form.series.push(this.getDefaultSeries(newIdx, { series_type: defaultSeriesType }));
      this.openSeriesPanel = newIdx;
    },
    removeSeries(idx) {
      if (this.form.series.length > 1) {
        this.form.series.splice(idx, 1);
      }
    },
    onSeriesTypeChange(series, idx, nextType) {
      series.series_type = nextType;
      const cartesian = ['column', 'line', 'area', 'scatter'];
      if (this.form.chart_type !== 'mixed') {
        if (cartesian.includes(nextType)) {
          if (this.form.series.length > 1) {
            const types = new Set(this.form.series.map(s => s.series_type || 'column'));
            if (types.size > 1) {
              this.form.chart_type = 'mixed';
            }
          } else {
            this.form.chart_type = nextType === 'column' ? 'bar' : nextType;
          }
        } else if (['donut', 'pie', 'radar', 'polarArea'].includes(nextType)) {
          this.form.chart_type = nextType;
        }
      }
      this.syncPreviewSeriesVisuals();
    },
    onSeriesOptionChange(idx, key, value) {
      const target = this.form.series[idx];
      if (!target) return;
      if (!target.series_options || Array.isArray(target.series_options)) {
        target.series_options = this.getDefaultSeriesOptions();
      }
      target.series_options[key] = value;
      this.syncPreviewSeriesVisuals();
    },
    onChartOptionChange(key, value) {
      if (!this.form.chart_options || Array.isArray(this.form.chart_options)) {
        this.form.chart_options = this.getDefaultChartOptions();
      }
      this.form.chart_options[key] = value;
      if (key === 'stacked') {
        this.chartOptions.stacked = Boolean(value);
      }
      this.syncPreviewSeriesVisuals();
    },
    onTooltipSharedToggle(val) {
      this._tooltipTouched = true;
      const shared = Boolean(val);
      this.form.chart_options.tooltip_shared = shared;
      this.form.chart_options.tooltip_intersect = !shared;
    },
    onDataLabelsToggle(val) {
      this._dataLabelsTouched = true;
      this.form.chart_options.data_labels_enabled = Boolean(val);
    },
    resetSeriesDesign(idx) {
      const target = this.form.series[idx];
      if (!target) return;
      target.series_options = this.getDefaultSeriesOptions();
      this.syncPreviewSeriesVisuals();
    },
    resetChartWideDesign() {
      const ct = this.form.chart_type || 'bar';
      this._tooltipTouched = false;
      this._dataLabelsTouched = false;
      this._legendPosTouched = false;
      this.form.chart_options = this.getDefaultChartOptions({
        data_labels_enabled: ['pie', 'donut', 'polarArea'].includes(ct),
        legend_position: ['pie', 'donut', 'polarArea'].includes(ct) ? 'bottom' : 'top',
        tooltip_shared: ['line', 'area', 'mixed'].includes(ct),
        tooltip_intersect: !['line', 'area', 'mixed'].includes(ct),
      });
      this.chartOptions.stacked = false;
      this.syncPreviewSeriesVisuals();
    },
    addTargetAnnotation() {
      if (!Array.isArray(this.form.chart_options.annotations_yaxis)) {
        this.form.chart_options.annotations_yaxis = [];
      }
      const firstData = (this.previewSeries?.[0]?.data || [])
        .map(v => Number(v))
        .filter(n => Number.isFinite(n));
      const suggestedY = firstData.length
        ? Math.round(firstData.reduce((acc, n) => acc + n, 0) / firstData.length)
        : 1000;
      this.form.chart_options.annotations_yaxis.push({
        y: suggestedY,
        y2: null,
        borderColor: '#e11d48',
        borderWidth: 2,
        strokeDashArray: 5,
        fillColor: 'rgba(225,29,72,0.12)',
        opacity: 0.2,
        yAxisIndex: 0,
        labelText: this.$t('target_default_label'),
        labelBgColor: '#e11d48',
        labelTextColor: '#ffffff',
      });
    },
    removeTargetAnnotation(aIdx) {
      if (Array.isArray(this.form.chart_options.annotations_yaxis)) {
        this.form.chart_options.annotations_yaxis.splice(aIdx, 1);
      }
    },
    updateAnnotationColor(ann, color) {
      ann.borderColor = color;
      ann.labelBgColor = color;
      ann.labelTextColor = '#ffffff';
    },
    selectChartType(type) {
      this.form.chart_type = type;
      if (!this._dataLabelsTouched) {
        this.form.chart_options.data_labels_enabled = ['pie', 'donut', 'polarArea'].includes(type);
      }
      if (!this._legendPosTouched) {
        this.form.chart_options.legend_position = ['pie', 'donut', 'polarArea'].includes(type) ? 'bottom' : 'top';
      }
      if (!this._tooltipTouched) {
        const shared = ['line', 'area', 'mixed'].includes(type);
        this.form.chart_options.tooltip_shared = shared;
        this.form.chart_options.tooltip_intersect = !shared;
      }
      if (type === 'mixed') {
        this.form.chart_options.bar_horizontal = false;
      }
      this.updateSeriesTypesForMainType(type);
      this.syncPreviewSeriesVisuals();
      this.loadPreview();
    },
    updateSeriesTypesForMainType(ct = this.form.chart_type) {
      if (!ct) return;
      if (['donut', 'pie', 'polarArea', 'line', 'area', 'radar', 'scatter'].includes(ct)) {
        this.form.series.forEach(s => { s.series_type = ct; });
      } else if (ct === 'bar') {
        this.form.series.forEach(s => { s.series_type = 'column'; });
      } else if (ct === 'mixed') {
        this.form.series.forEach(s => {
          if (!['column', 'line', 'area', 'scatter'].includes(s.series_type)) {
            s.series_type = 'column';
          }
        });
      }
    },
    getSourceLabel(source) {
      const found = this.dataSources.find(s => s.value === source);
      return found ? found.title : source;
    },
    getAggFields(source) {
      const map = {
        charges: ['total_weight', 'total_price', 'count'],
        productions: ['total_weight', 'total_price', 'fresh_reception_weight', 'frozen_production_weight', 'guano_production_weight', 'count'],
        shippings: ['total_weight', 'total_price', 'count'],
        warehouses: ['total_weight', 'remaining_weight', 'total_price', 'count'],
        fortnight_activities: ['price', 'count'],
        static_charges: ['amount', 'count'],
      };
      return (map[source] || ['total_weight']).map(v => ({
        title: this.$t(`field_${v}`) || v,
        value: v,
      }));
    },
    showFilter(source, filter) {
      const map = {
        charges: ['category', 'fish_process_type', 'supplier', 'fishery', 'origin', 'ship', 'stockable'],
        productions: ['category', 'fish_process_type', 'supplier', 'client', 'fishery', 'origin', 'ship', 'stockable', 'production_type'],
        shippings: ['category', 'client', 'fishery', 'origin', 'ship', 'stockable', 'direction'],
        warehouses: ['stockable', 'warehouse', 'warehouse_category'],
        fortnight_activities: ['section', 'corporal'],
        static_charges: [],
      };
      return (map[source] || []).includes(filter);
    },
    getCategoryOptions(source) {
      const map = {
        charges: this.auth.charge_category?.list || [],
        productions: this.auth.production_category?.list || [],
        shippings: this.auth.sell_category?.list || [],
      };
      return (map[source] || []).map(c => ({
        title: c[`name_${this.lang}`] || c.name_fr || c.name_en || `#${c.id}`,
        value: c.id,
      }));
    },
    appendFormulaToken(series, token) {
      series.formula_expression = (series.formula_expression || '') + token;
    },
    async goToStep(target) {
      this.step = target;
      if (target === 4) {
        await this.loadPreview();
      }
    },
    async goNext() {
      if (this.step < 4) {
        this.step++;
        if (this.step === 4) {
          await this.loadPreview();
        }
      }
    },
    syncPreviewSeriesVisuals() {
      if (!this.previewSeries?.length) return;
      const ct = this.form.chart_type || 'bar';
      const defaultType = ct === 'bar' ? 'column' : ct;
      const visibleSeries = (this.form.series || []).filter(s => s.is_visible !== false);
      if (visibleSeries.length !== this.previewSeries.length) return;
      this.previewSeries = this.previewSeries.map((ps, i) => {
        const s = visibleSeries[i] || {};
        return {
          ...ps,
          name: (s.name || '').trim() || this.buildDefaultSeriesName(s, i),
          type: ct === 'mixed' ? (s.series_type || 'column') : defaultType,
          color: s.color || this.designerColors[i % this.designerColors.length],
          measure_unit: s.measure_unit || 'Kg',
          series_options: { ...this.plainObject(s.series_options) },
        };
      });
    },
    loadPreviewDebounced() {
      this.syncPreviewSeriesVisuals();
      clearTimeout(this._previewTimer);
      this._previewTimer = setTimeout(() => {
        if (!this.previewCategories.length || this.dataQuerySignature !== this._lastFetchedQuerySig) {
          this.loadPreview();
        }
      }, 300);
    },
    async loadPreview() {
      this.previewLoading = true;
      this._lastFetchedQuerySig = this.dataQuerySignature;
      const ct = this.form.chart_type || 'bar';
      const defaultType = ct === 'bar' ? 'column' : ct;
      const normalized = this.buildNormalizedPayload();
      try {
        if (normalized.series.length) {
          const result = await this.store.preview({
            ...normalized,
            title: normalized.title || 'Preview',
          });
          if (result?.categories?.length && result?.series?.length) {
            this.previewCategories = result.categories;
            const visibleSeries = normalized.series.filter(s => s.is_visible !== false);
            this.previewSeries = result.series.map((srvSeries, i) => {
              const s = visibleSeries[i] || {};
              const srvOpts = this.plainObject(srvSeries.series_options);
              const localOpts = this.plainObject(s.series_options);
              return {
                name: srvSeries.name || s.name || this.buildDefaultSeriesName(s, i),
                type: ct === 'mixed' ? (srvSeries.type || s.series_type || 'column') : defaultType,
                color: srvSeries.color || s.color || this.designerColors[i % this.designerColors.length],
                measure_unit: srvSeries.measure_unit || s.measure_unit || 'Kg',
                series_options: Object.keys(srvOpts).length ? { ...srvOpts } : { ...localOpts },
                data: srvSeries.data || [],
              };
            });
            this.previewLoading = false;
            return;
          }
        }
      } catch {
        /* fallback to sample preview when DB has no matching period rows */
      }

      // Elegant realistic sample preview fallback
      const sampleMonths = ['Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août'];
      this.previewCategories = sampleMonths;
      this.previewSeries = normalized.series
        .filter(s => s.is_visible !== false)
        .map((s, i) => ({
          name: s.name || this.buildDefaultSeriesName(s, i),
          type: ct === 'mixed' ? (s.series_type || 'column') : defaultType,
          color: s.color || this.designerColors[i % this.designerColors.length],
          measure_unit: s.measure_unit || 'Kg',
          series_options: { ...this.plainObject(s.series_options) },
          data: [850, 1120, 940, 1400, 1250, 1680, 1520, 1890].map(v => Math.round(v * (1 + i * 0.25))),
        }));
      this.previewLoading = false;
    },
    async save() {
      this.serverErrors = {};
      if (!this.form.title || !this.form.title.trim()) {
        this.serverErrors = { title: [this.$t('chart_title_required') || 'Veuillez saisir un titre pour le graphique'] };
        this.showLocalSnackbar(
          this.$t('chart_title_required') || 'Veuillez saisir un titre pour le graphique',
          'error'
        );
        this.step = 1;
        return;
      }

      const emptyFormulaIdx = (this.form.series || []).findIndex(
        s => s.is_formula && !(s.formula_expression || '').trim()
      );
      if (emptyFormulaIdx !== -1) {
        const msg = this.$t('chart_formula_required') || 'Veuillez saisir une expression de formule pour la série';
        this.serverErrors = { [`series.${emptyFormulaIdx}.formula_expression`]: [msg] };
        this.showLocalSnackbar(msg, 'error', this.buildDefaultSeriesName(this.form.series[emptyFormulaIdx], emptyFormulaIdx));
        this.step = 3;
        this.openSeriesPanel = emptyFormulaIdx;
        return;
      }

      this.saving = true;
      try {
        const payload = this.buildNormalizedPayload();
        // Sync auto-filled names back into reactive form state too
        this.form.title = payload.title;
        payload.series.forEach((ps, idx) => {
          if (this.form.series[idx]) {
            this.form.series[idx].name = ps.name;
            this.form.series[idx].sort_order = idx;
          }
        });

        let saved;
        const wasEditing = this.editing;
        if (wasEditing) {
          saved = await this.store.update(this.editChart.id, payload);
        } else {
          saved = await this.store.create(payload);
        }
        this.$emit('saved', { chart: saved, mode: wasEditing ? 'updated' : 'created' });
      } catch (e) {
        const errors = e.response?.data?.errors || {};
        this.serverErrors = errors;
        const firstSeriesKey = Object.keys(errors).find(k => /^series\.\d+\./.test(k));
        if (firstSeriesKey) {
          const match = firstSeriesKey.match(/^series\.(\d+)\./);
          this.step = 3;
          this.openSeriesPanel = Number(match[1]);
        } else if (errors.title || errors.chart_type) {
          this.step = 1;
        } else if (errors.date_range_type || errors.fixed_month || errors.fixed_year) {
          this.step = 2;
        }
        const detailLines = Object.values(errors).flat().slice(0, 3).join(' • ');
        this.showLocalSnackbar(
          e.response?.data?.message || this.$t('save_failed') || 'Erreur lors de l\'enregistrement',
          'error',
          detailLines
        );
      }
      this.saving = false;
    },
  },
};
</script>

<style scoped>
.chart-studio-wrap {
  font-family: 'Inter', sans-serif;
}

/* Stepper Track */
.stepper-nav-bar {
  background: rgba(var(--v-theme-surface), 1);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  border-radius: 16px;
  padding: 8px 12px;
  overflow-x: auto;
  scrollbar-width: thin;
  scrollbar-color: rgba(0, 0, 0, 0.12) transparent;
  -webkit-overflow-scrolling: touch;

  &:hover {
    scrollbar-color: rgba(0, 0, 0, 0.32) transparent;
  }

  &::-webkit-scrollbar {
    height: 4px;
    width: 4px;
  }
  &::-webkit-scrollbar-track {
    background: transparent !important;
  }
  &::-webkit-scrollbar-thumb {
    background: rgba(0, 0, 0, 0.12);
    border-radius: 999px;
    transition: background 0.2s ease;
  }
  &:hover::-webkit-scrollbar-thumb,
  &::-webkit-scrollbar-thumb:hover {
    background: rgba(0, 0, 0, 0.32);
  }
  &::-webkit-scrollbar-thumb:active {
    background: rgba(0, 0, 0, 0.55);
  }
}
.stepper-track {
  min-width: 560px;
}
.step-pill-btn {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 16px;
  border-radius: 12px;
  border: 1px solid transparent;
  background: transparent;
  cursor: pointer;
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
  flex: 1;
  min-width: 135px;
}
.step-pill-btn:hover {
  background: rgba(13, 148, 136, 0.05);
  border-color: rgba(13, 148, 136, 0.15);
}
.step-pill-btn.is-active {
  background: rgba(13, 148, 136, 0.09);
  border-color: rgba(13, 148, 136, 0.35);
  box-shadow: 0 2px 8px -2px rgba(13, 148, 136, 0.15);
}
.step-pill-num {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  font-weight: 700;
  background: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), 0.6);
  transition: all 0.2s ease;
  flex-shrink: 0;
}
.step-pill-btn.is-active .step-pill-num {
  background: #0d9488;
  color: white;
  box-shadow: 0 2px 6px rgba(13, 148, 136, 0.35);
}
.step-pill-btn.is-completed .step-pill-num {
  background: rgba(13, 148, 136, 0.18);
  color: #0d9488;
}
.step-pill-title {
  font-size: 13px;
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), 0.85);
  line-height: 1.2;
}
.step-pill-btn.is-active .step-pill-title {
  color: #0d9488;
  font-weight: 700;
}
.step-pill-sub {
  font-size: 11px;
  color: rgba(var(--v-theme-on-surface), 0.5);
  line-height: 1.2;
  margin-top: 2px;
}

/* Form Canvas Card */
.form-canvas-card {
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-surface), 1);
  box-shadow: 0 4px 20px -2px rgba(15, 118, 110, 0.04) !important;
}

/* Visual Type Card */
.visual-type-card {
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-on-surface), 0.015);
  transition: all 0.2s ease;
}
.visual-type-card:hover {
  background: rgba(13, 148, 136, 0.04);
  border-color: rgba(13, 148, 136, 0.2);
}
.visual-type-card.is-selected {
  background: rgba(13, 148, 136, 0.08);
  border-color: #0d9488;
  box-shadow: 0 0 0 1px #0d9488;
}
.visual-type-card .type-name {
  font-size: 12px;
  color: rgba(var(--v-theme-on-surface), 0.9);
}
.visual-type-card.is-selected .type-name {
  color: #0d9488;
}
.visual-type-card .type-desc {
  font-size: 10px;
  line-height: 1.2;
}

/* Layout Controls Card */
.layout-controls-card,
.period-picker-box,
.source-pipeline-card,
.filters-card,
.formula-builder-card {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}

/* Date Mode Card */
.date-mode-card {
  padding: 14px 16px;
  border-radius: 14px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-on-surface), 0.01);
  transition: all 0.2s ease;
}
.date-mode-card:hover {
  background: rgba(13, 148, 136, 0.03);
}
.date-mode-card.is-selected {
  border-color: #0d9488;
  background: rgba(13, 148, 136, 0.06);
}

/* Series Panels */
.series-panels-group :deep(.v-expansion-panel) {
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  border-radius: 14px !important;
  overflow: hidden;
  margin-bottom: 8px;
}
.series-color-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  display: inline-block;
}

/* Color Swatches */
.color-dot-btn {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  border: 2px solid white;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 1px 3px rgba(0,0,0,0.2);
  transition: transform 0.15s ease;
}
.color-dot-btn:hover {
  transform: scale(1.18);
}
.color-dot-btn.is-selected {
  transform: scale(1.22);
  box-shadow: 0 0 0 2px #0d9488;
}
.custom-color-picker-wrap {
  position: relative;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  overflow: hidden;
  border: 1px solid rgba(0,0,0,0.15);
}
.custom-color-input {
  width: 32px;
  height: 32px;
  border: none;
  cursor: pointer;
  position: absolute;
  top: -4px;
  left: -4px;
}

/* Split Preview Sticky Card */
.split-preview-sticky-card {
  position: sticky;
  top: 80px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-surface), 1);
  box-shadow: 0 4px 20px -2px rgba(15, 118, 110, 0.06) !important;
}

/* Executive KPI Card */
.kpi-executive-card {
  background: linear-gradient(135deg, rgba(13, 148, 136, 0.08) 0%, rgba(2, 132, 199, 0.08) 100%);
  border: 1px solid rgba(13, 148, 136, 0.2);
}
.kpi-executive-number {
  font-size: 40px;
  font-weight: 800;
  color: #0d9488;
  letter-spacing: -1px;
}

/* Chart Box Card */
.chart-box-card {
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-on-surface), 0.01);
}
.spec-summary-strip {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.05);
}

/* Chart-Wide Design Panel */
.chart-design-panels :deep(.v-expansion-panel) {
  border: 1px solid rgba(13, 148, 136, 0.22);
  border-radius: 16px !important;
  overflow: hidden;
  background: rgba(var(--v-theme-surface), 1);
}
.chart-design-badge {
  width: 32px;
  height: 32px;
  border-radius: 10px;
  background: rgba(13, 148, 136, 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
}
.chart-wide-subcard {
  background: rgba(var(--v-theme-on-surface), 0.018);
  border-color: rgba(var(--v-theme-on-surface), 0.07) !important;
}
.palette-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
  gap: 8px;
}
.palette-chip-btn {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
  padding: 8px 10px;
  border-radius: 10px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  background: rgba(var(--v-theme-surface), 1);
  color: rgba(var(--v-theme-on-surface), 0.8);
  cursor: pointer;
  transition: all 0.18s cubic-bezier(0.23, 1, 0.32, 1);
}
.palette-chip-btn:hover {
  border-color: rgba(13, 148, 136, 0.45);
  background: rgba(13, 148, 136, 0.05);
}
.palette-chip-btn:active {
  transform: scale(0.97);
}
.palette-chip-btn.is-active {
  border-color: #0d9488;
  background: rgba(13, 148, 136, 0.1);
  color: #0d9488;
  box-shadow: 0 0 0 1px #0d9488;
}
.palette-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  display: inline-block;
  border: 1px solid rgba(255, 255, 255, 0.4);
}
.palette-lbl {
  font-size: 11px;
  font-weight: 600;
  text-transform: capitalize;
}
.annotation-row {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}
.ann-color-dot {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  border: 2px solid white;
  cursor: pointer;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
  transition: transform 0.15s ease;
}
.ann-color-dot.is-selected {
  transform: scale(1.2);
  box-shadow: 0 0 0 2px #0d9488;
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
.app-skel-cell :deep(.v-skeleton-loader__heading) {
  height: 20px !important;
  border-radius: 8px !important;
}
.app-skel-kpi-num :deep(.v-skeleton-loader__heading) {
  height: 44px !important;
  border-radius: 10px !important;
}
.app-skel-kpi-num-sm :deep(.v-skeleton-loader__heading) {
  height: 38px !important;
  border-radius: 10px !important;
}
.app-skel-transparent :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
}
</style>
