<template>
<v-card class="lp-card" elevation="0">
  <div class="lp-hero">
    <div class="lp-hero-inner">
      <div class="d-flex align-center ga-4">
        <div class="lp-hero-icon"><v-icon size="28" color="white">mdi-factory</v-icon></div>
        <div>
          <div class="lp-hero-title">{{ $t('productions') }}</div>
          <div class="text-white text-caption" style="opacity:.8">{{ $t('production_list_desc') }}</div>
        </div>
      </div>

      <!-- Quick KPI Badges in Hero -->
      <div class="d-flex align-center ga-3 flex-wrap">
        <div class="lp-hero-kpi">
          <span class="lp-kpi-val">{{ colFilteredItems.length }}</span>
          <span class="lp-kpi-lbl">{{ $t('records') }}</span>
        </div>
        <div class="lp-hero-kpi">
          <span class="lp-kpi-val">{{ main.formatDisplayNumber(totalWeight) }} <small>Kg</small></span>
          <span class="lp-kpi-lbl">{{ $t('total_weight') }}</span>
        </div>
        <div class="lp-hero-kpi">
          <span class="lp-kpi-val">{{ main.formatDisplayNumber(totalPrice) }} <small>{{ main.currency }}</small></span>
          <span class="lp-kpi-lbl">{{ $t('total_price') }}</span>
        </div>
        <div class="lp-hero-kpi">
          <span class="lp-kpi-val">{{ totalInvoiced }} / {{ colFilteredItems.length }}</span>
          <span class="lp-kpi-lbl">{{ $t('invoiced') }}</span>
        </div>
      </div>

      <div class="lp-hero-actions">
        <v-btn variant="tonal" color="white" rounded size="small" class="text-none flex-shrink-0" style="white-space: nowrap;" prepend-icon="mdi-refresh" @click="fetchProductions(true); fetchAnalytics()" :loading="loading">{{ $t('refresh') }}</v-btn>
        <v-btn v-if="selected.length && auth.hasPermission('production.edit')" variant="tonal" color="white" rounded size="small" class="text-none flex-shrink-0" style="white-space: nowrap;" prepend-icon="mdi-pencil-box-multiple-outline" :disabled="loading" @click="showBulkEdit = true">{{ $t('bulk_edit') }} ({{ selected.length }})</v-btn>
        <v-btn v-if="selected.length && auth.hasPermission('production.delete')" variant="tonal" color="error" rounded size="small" class="text-none flex-shrink-0" style="white-space: nowrap;" prepend-icon="mdi-delete" :disabled="loading" @click="confirmBulkDelete">{{ $t('delete_selected') }} ({{ selected.length }})</v-btn>
      </div>
    </div>
  </div>
  <!-- Tab Slider (Matching Activity Breakdown Entity Toggle) -->
  <div class="d-flex align-center justify-space-between mx-4 mt-3">
    <SegmentedPillToggle
      v-model="activeTab"
      :items="productionTabs"
      color="#00897B"
    />
  </div>
  <!-- TAB: List Production -->
  <v-card-text v-show="activeTab === 0" class="pa-4">
    <!-- Analytics Row: Calendar | Chart | Statistics -->
    <v-row dense class="mb-3">
      <v-col cols="12" md="3" lg="3">
        <div class="lp-panel-card">
          <div class="lp-panel-header mb-2 pa-1 d-flex align-center justify-space-between">
            <div class="d-flex align-center">
              <v-icon size="16" color="#00897B" class="mr-1">mdi-calendar-range</v-icon>
              <span>{{ $t('date_range') }}</span>
            </div>
            <v-chip v-if="datePreset" size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
              {{ $t(datePreset) }}
            </v-chip>
          </div>
          <!-- Auto-select Date Range Segmented Pill Toggle -->
          <div class="mb-2 d-flex justify-center lp-date-presets-wrapper">
            <SegmentedPillToggle
              v-model="datePreset"
              :items="datePresetOptions"
              color="#00897B"
              size="x-small"
              block
              @update:model-value="onDatePresetChange"
            />
          </div>
          <DatePicker v-model.range="dateRangeVC" :is-dark="main.is_dark" :locale="main.lang?.short||'en'" mode="date" color="teal" :max-date="new Date()" expanded @update:model-value="onDateRangeChange" />

          <!-- Selected Date Range Display Below VCalendar -->
          <div class="lp-selected-range mt-2 pt-2 border-t d-flex align-center justify-center ga-2 flex-nowrap">
            <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold" :title="$t('start_date')">
              <v-icon start size="12">mdi-calendar-start</v-icon>
              {{ main.formateDate(dateRange[0]) }}
            </v-chip>
            <v-icon size="12" color="grey">mdi-arrow-right</v-icon>
            <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold" :title="$t('end_date')">
              <v-icon start size="12">mdi-calendar-end</v-icon>
              {{ main.formateDate(dateRange[1] || dateRange[0]) }}
            </v-chip>
          </div>
        </div>
      </v-col>
      <v-col cols="12" md="6" lg="6">
        <div class="lp-panel-card" style="height:100%">
          <div class="lp-panel-header mb-2 pa-1 d-flex align-center justify-space-between">
            <div class="d-flex align-center"><v-icon size="16" color="#00897B" class="mr-1">mdi-chart-areaspline</v-icon><span>{{ $t('analytics') }}</span></div>
            <v-btn-toggle v-model="chartMode" mandatory density="compact" color="#00897B" variant="outlined" rounded="lg" divided>
              <v-btn value="daily" size="x-small">{{ $t('daily') }}</v-btn>
              <v-btn value="monthly" size="x-small">{{ $t('monthly') }}</v-btn>
              <v-btn value="yearly" size="x-small">{{ $t('yearly') }}</v-btn>
            </v-btn-toggle>
          </div>
          <div v-if="loading" class="d-flex flex-column justify-space-between" style="height: 300px; padding: 16px;">
            <div class="d-flex align-end justify-space-between ga-2" style="height: 240px; width: 100%;">
              <div v-for="b in 12" :key="'lp-chart-skel-' + b" class="skel-bone" :style="{ width: '5%', height: (25 + (b * 19) % 65) + '%', borderRadius: '4px 4px 0 0' }"></div>
            </div>
            <div class="d-flex justify-space-between mt-2">
              <div v-for="t in 6" :key="'lp-chart-lbl-' + t" class="skel-bone" style="width: 36px; height: 10px; border-radius: 4px;"></div>
            </div>
          </div>
          <apexchart v-else-if="chartSeries.length>1 || (chartSeries[0] && chartSeries[0].data.length)" type="line" :height="300" :options="chartOptions" :series="chartSeries"></apexchart>
          <div v-else class="d-flex align-center justify-center" style="height:220px;opacity:.4"><v-icon size="48" color="grey">mdi-chart-line-variant</v-icon></div>
        </div>
      </v-col>
      <v-col cols="12" md="3" lg="3">
        <div class="lp-panel-card lp-stats-panel" style="height:100%;overflow-y:auto">
          <!-- Top Header: Title & Dynamic Summary Chip -->
          <div class="d-flex align-center justify-space-between mb-2">
            <div class="lp-panel-header mb-0">
              <v-icon size="16" color="#00897B" class="mr-1">mdi-chart-box-outline</v-icon>
              <span>{{ $t('statistics') }}</span>
            </div>
            <div v-if="loading" class="skel-bone skel-pill" style="width: 58px; height: 19px;"></div>
            <v-chip
              v-else
              size="x-small"
              color="#00897B"
              variant="tonal"
              class="font-weight-bold px-2"
              style="font-size: 10px; height: 19px;"
            >
              {{ statsSummaryChipText }}
            </v-chip>
          </div>

          <div v-if="loading" class="d-flex flex-column py-1">
            <!-- Segmented Pill Toggle Skeleton -->
            <div class="d-flex align-center ga-1 pa-1 rounded-pill mb-2" style="border: 1px solid rgba(0, 137, 123, 0.14);">
              <div v-for="t in 4" :key="'lp-skel-tab-' + t" class="skel-bone skel-pill" style="flex: 1; height: 20px;"></div>
            </div>

            <!-- Category Items Skeleton (4 metric rows each) -->
            <div v-for="s in 2" :key="'lp-skel-stat-' + s" class="lp-stat-item mb-2">
              <div class="d-flex align-center justify-space-between mb-1">
                <div class="skel-bone skel-pill" style="width: 96px; height: 18px;"></div>
                <div class="skel-bone skel-pill" style="width: 40px; height: 18px;"></div>
              </div>
              <div class="skel-bone skel-pill mb-1" style="width: 100%; height: 5px;"></div>
              <div class="d-flex flex-column ga-1">
                <div class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 12px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 46px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 64px; height: 11px;"></div>
                </div>
                <div class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 12px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 72px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 64px; height: 11px;"></div>
                </div>
                <div class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 12px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 58px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 72px; height: 11px;"></div>
                </div>
                <div class="d-flex align-center ga-1">
                  <div class="skel-bone skel-circle flex-shrink-0" style="width: 12px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 68px; height: 11px;"></div>
                  <div class="skel-bone ml-auto" style="width: 72px; height: 11px;"></div>
                </div>
              </div>
            </div>

            <v-divider class="my-2"></v-divider>

            <!-- Invoicing Stats Skeleton -->
            <div class="d-flex flex-column ga-1 mb-2">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 54px; height: 11px;"></div>
                <div class="skel-bone skel-pill" style="width: 34px; height: 18px;"></div>
              </div>
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 72px; height: 11px;"></div>
                <div class="skel-bone skel-pill" style="width: 34px; height: 18px;"></div>
              </div>
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 76px; height: 11px;"></div>
                <div class="skel-bone ml-auto" style="width: 68px; height: 11px;"></div>
              </div>
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 72px; height: 11px;"></div>
                <div class="skel-bone ml-auto" style="width: 74px; height: 11px;"></div>
              </div>
            </div>

            <v-divider class="my-2"></v-divider>

            <!-- Production / Reception / Equilibrium Totals Skeleton -->
            <div class="d-flex flex-column ga-1">
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 82px; height: 11px;"></div>
                <div class="skel-bone ml-auto" style="width: 66px; height: 11px;"></div>
              </div>
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 92px; height: 11px;"></div>
                <div class="skel-bone ml-auto" style="width: 70px; height: 11px;"></div>
              </div>
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 84px; height: 11px;"></div>
                <div class="skel-bone ml-auto" style="width: 62px; height: 11px;"></div>
              </div>
              <div class="d-flex align-center ga-1">
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone" style="width: 66px; height: 11px;"></div>
                <div class="skel-bone ml-auto" style="width: 88px; height: 11px;"></div>
              </div>
            </div>
          </div>

          <template v-else>
          <!-- Section Switcher Toggle with segmented-pill-indicator -->
          <div class="mb-2-5">
            <SegmentedPillToggle
              :model-value="statsActiveTab"
              @update:model-value="setStatsSectionTab"
              :items="statsSectionItems"
              color="#00897B"
              size="x-small"
              block
            />
          </div>

          <!-- SECTION: CATEGORIES -->
          <div v-if="statsActiveTab === 'all' || statsActiveTab === 'categories'" class="lp-stats-section-categories">
            <div v-for="(stat,si) in categoryStats" :key="si" class="lp-stat-item mb-2">
              <div class="d-flex align-center justify-space-between mb-1">
                <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">{{ stat.name }} ({{ stat.count }})</v-chip>
                <v-chip size="x-small" color="#00897B" variant="elevated" class="font-weight-bold">{{ totalWeight>0?Math.round(stat.weight/totalWeight*1000)/10:0 }}%</v-chip>
              </div>
              <v-progress-linear :model-value="totalWeight>0?(stat.weight/totalWeight*100):0" color="#00897B" bg-color="#B2DFDB" height="5" rounded class="mb-1"></v-progress-linear>
              <div class="d-flex flex-column ga-1 text-caption">
                <div class="d-flex align-center ga-1"><v-icon size="12" color="#00897B">mdi-weight-kilogram</v-icon><span class="text-medium-emphasis">{{ $t('weight') }}:</span><b style="color: #00897B">{{ main.formatDisplayNumber(stat.weight) }} Kg</b></div>
                <div class="d-flex align-center ga-1"><v-icon size="12" color="teal-lighten-1">mdi-scale-balance</v-icon><span class="text-medium-emphasis">{{ $t('invoice_weight') }}:</span><b class="text-teal-lighten-1">{{ main.formatDisplayNumber(stat.invoiceWeight) }} Kg</b></div>
                <div class="d-flex align-center ga-1"><v-icon size="12" color="deep-orange">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('total_price') }}:</span><b class="text-deep-orange">{{ main.formatDisplayNumber(stat.price) }} {{ main.currency }}</b></div>
                <div class="d-flex align-center ga-1"><v-icon size="12" color="amber-darken-2">mdi-cash-check</v-icon><span class="text-medium-emphasis">{{ $t('invoice_price') }}:</span><b class="text-amber-darken-2">{{ main.formatDisplayNumber(stat.invoicePrice) }} {{ main.currency }}</b></div>
              </div>
            </div>
            <div v-if="!categoryStats.length" class="text-center py-4 text-caption text-medium-emphasis">
              <v-icon size="24" color="grey" class="mb-1" style="opacity: 0.5">mdi-shape-outline</v-icon>
              <div>{{ $t('no_categories_found') }}</div>
            </div>
          </div>

          <v-divider v-if="statsActiveTab === 'all'" class="my-2"></v-divider>

          <!-- SECTION: INVOICING & FLOW -->
          <div v-if="statsActiveTab === 'all' || statsActiveTab === 'flow'" class="lp-stats-section-flow">
            <!-- Invoice stats -->
            <div class="d-flex flex-column ga-1 mb-2">
              <div class="d-flex align-center ga-2"><v-icon size="14" color="success">mdi-check-decagram</v-icon><span class="text-caption text-medium-emphasis">{{ $t('invoiced') }}:</span><v-chip size="x-small" color="success" variant="tonal"><b>{{ totalInvoiced }}</b></v-chip></div>
              <div class="d-flex align-center ga-2"><v-icon size="14" color="grey">mdi-close-circle-outline</v-icon><span class="text-caption text-medium-emphasis">{{ $t('not_invoiced') }}:</span><v-chip size="x-small" color="grey" variant="tonal"><b>{{ totalNotInvoiced }}</b></v-chip></div>
              <div class="d-flex align-center ga-1"><v-icon size="14" color="teal-lighten-1">mdi-scale-balance</v-icon><span class="text-caption font-weight-bold">{{ $t('invoice_weight') }}:</span><b class="text-teal-lighten-1 text-caption">{{ main.formatDisplayNumber(totalInvoiceWeight) }} Kg</b></div>
              <div class="d-flex align-center ga-1"><v-icon size="14" color="amber-darken-2">mdi-cash-check</v-icon><span class="text-caption font-weight-bold">{{ $t('invoice_price') }}:</span><b class="text-amber-darken-2 text-caption">{{ main.formatDisplayNumber(totalInvoicePrice) }} {{ main.currency }}</b></div>
            </div>

            <v-divider class="my-2"></v-divider>

            <!-- Production / Reception / Equilibrium -->
            <div class="d-flex flex-column ga-1">
              <div class="d-flex align-center ga-1"><v-icon size="14" color="#42A5F5">mdi-fishbowl-outline</v-icon><span class="text-caption font-weight-bold">{{ $t('fresh_reception') }}:</span><b style="color:#42A5F5" class="text-caption">{{ main.formatDisplayNumber(totalFreshReception) }} Kg</b></div>
              <div class="d-flex align-center ga-1"><v-icon size="14" color="#AB47BC">mdi-snowflake</v-icon><span class="text-caption font-weight-bold">{{ $t('frozen_production') }}:</span><b style="color:#AB47BC" class="text-caption">{{ main.formatDisplayNumber(totalFrozenProduction) }} Kg</b></div>
              <div class="d-flex align-center ga-1"><v-icon size="14" color="#8D6E63">mdi-leaf</v-icon><span class="text-caption font-weight-bold">{{ $t('guano_production') }}:</span><b style="color:#8D6E63" class="text-caption">{{ main.formatDisplayNumber(totalGuanoProduction) }} Kg</b></div>
              <div class="d-flex align-center ga-1">
                <v-icon size="14" :color="totalEquilibrium >= 0 ? '#4CAF50' : '#EF5350'">{{ totalEquilibrium >= 0 ? 'mdi-arrow-up-bold' : 'mdi-arrow-down-bold' }}</v-icon>
                <span class="text-caption font-weight-bold">{{ $t('equilibrium') }}:</span>
                <b :style="{ color: totalEquilibrium >= 0 ? '#4CAF50' : '#EF5350' }" class="text-caption">{{ main.formatDisplayNumber(Math.abs(totalEquilibrium)) }} Kg ({{ $t(totalEquilibrium >= 0 ? 'surplus' : 'shortage') }})</b>
              </div>
            </div>
          </div>

          <v-divider v-if="statsActiveTab === 'all'" class="my-2"></v-divider>

          <!-- SECTION: PACKAGING CONSUMPTION -->
          <div v-if="statsActiveTab === 'all' || statsActiveTab === 'packaging'" class="lp-stats-section-packaging">
            <div class="lp-stat-item pa-2 rounded-lg" style="background: rgba(84, 110, 122, 0.05); border: 1px solid rgba(84, 110, 122, 0.15)">
              <div class="d-flex align-center justify-space-between mb-1 ga-2">
                <div class="d-flex align-center ga-1 min-width-0 mr-1">
                  <v-icon size="14" color="#546E7A" class="flex-shrink-0">mdi-package-variant-closed</v-icon>
                  <span class="text-caption font-weight-bold text-truncate" :style="{ color: main?.is_dark ? '#B0BEC5' : '#37474F' }">{{ $t('packaging_consumption') }}</span>
                </div>
                <v-chip
                  size="x-small"
                  color="#546E7A"
                  variant="elevated"
                  class="font-weight-bold px-2 flex-shrink-0 text-center text-white"
                  style="min-width: 96px; height: 22px; justify-content: center; font-size: 10.5px;"
                >
                  {{ main.formatDisplayNumber(secondaryPackagingStats?.total_cost || 0) }} {{ main.currency }}
                </v-chip>
              </div>

              <template v-if="packagingConsumptionItems.length > 0">
                <!-- Segmented Pill Toggle: Price | Measure | Both -->
                <div class="my-1-5">
                  <SegmentedPillToggle
                    :model-value="secPackDisplayMode"
                    @update:model-value="setSecPackMode"
                    :items="secPackModeItems"
                    color="#546E7A"
                    size="x-small"
                    block
                  />
                </div>

                <div class="d-flex flex-column ga-1 mt-1">
                  <div
                    v-for="comp in packagingConsumptionItems"
                    :key="comp.key"
                    class="d-flex align-center justify-space-between px-2 py-1 rounded"
                    style="background: rgba(84, 110, 122, 0.08);"
                  >
                    <div class="d-flex align-center ga-1-5 min-width-0 mr-1">
                      <v-icon size="14" color="#546E7A" class="flex-shrink-0">
                        {{ getPackagingIcon(comp.key) }}
                      </v-icon>
                      <span class="text-caption font-weight-medium text-truncate" :title="comp.label">
                        {{ comp.label }}
                        <span v-if="comp.unit && secPackDisplayMode === 'price'" class="text-grey text-caption font-weight-bold" style="opacity: 0.8">({{ comp.unit }})</span>
                      </span>
                    </div>

                    <!-- Mode: Price only -->
                    <div v-if="secPackDisplayMode === 'price'" class="d-flex align-center text-caption">
                      <b class="lp-secpkg-val font-weight-bold">
                        {{ main.formatDisplayNumber(comp.total_cost) }} {{ main.currency }}
                      </b>
                    </div>

                    <!-- Mode: Measure only -->
                    <div v-else-if="secPackDisplayMode === 'measure' || secPackDisplayMode === 'mesure'" class="d-flex align-center text-caption">
                      <b v-if="comp.qte > 0" class="lp-secpkg-val font-weight-bold">
                        {{ main.formatDisplayNumber(comp.qte) }} {{ comp.unit || '' }}
                      </b>
                      <span v-else class="text-grey">-</span>
                    </div>

                    <!-- Mode: Both (Price & Measure) -->
                    <div v-else class="d-flex align-center ga-2 text-caption">
                      <span v-if="comp.qte > 0" class="text-medium-emphasis">
                        <b>{{ main.formatDisplayNumber(comp.qte) }}</b> {{ comp.unit || '' }}
                      </span>
                      <span v-else class="text-grey">-</span>
                      <b class="lp-secpkg-val font-weight-bold">
                        {{ main.formatDisplayNumber(comp.total_cost) }} {{ main.currency }}
                      </b>
                    </div>
                  </div>
                </div>
              </template>

              <div v-else class="text-center py-3 px-2 text-caption text-medium-emphasis">
                <v-icon size="20" color="#546E7A" class="mb-1" style="opacity: 0.45;">mdi-package-variant-closed</v-icon>
                <div>{{ $t('pkg_no_packaging_consumed') }}</div>
              </div>
            </div>
          </div>
          </template>
        </div>
      </v-col>
    </v-row>
    <!-- Table Container (Supports Normal Mode and Expanded Fullscreen Mode) -->
    <div
      class="lp-table-container"
      :class="{
        'lp-fullscreen-mode': isExpandedView,
        ['density-' + tableDensity]: true,
      }"
    >
      <!-- Unified Command & Filter Toolbar -->
      <div class="lp-toolbar erp-dt-toolbar pa-3 mb-3 rounded-xl">
        <!-- Expanded View Context Header Strip -->
        <div v-if="isExpandedView" class="erp-dt-fs-strip">
          <div class="d-flex align-center ga-2 flex-wrap">
            <div class="d-flex align-center ga-2 mr-1">
              <v-avatar size="32" color="#00897B" variant="flat" rounded="lg">
                <v-icon size="18" color="white">mdi-factory</v-icon>
              </v-avatar>
              <div>
                <div class="text-caption font-weight-bold" style="color: #00897B; line-height: 1.2;">{{ $t('productions') }}</div>
                <div class="text-caption text-medium-emphasis" style="font-size: 10px !important;">{{ $t('expand_view') }}</div>
              </div>
            </div>

            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-counter</v-icon>
              {{ colFilteredItems.length }} / {{ productions.length }} {{ $t('records') }}
            </v-chip>
            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-weight-kilogram</v-icon>
              {{ main.formatDisplayNumber(totalWeight) }} Kg
            </v-chip>
            <v-chip size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-cash</v-icon>
              {{ main.formatDisplayNumber(totalPrice) }} {{ main.currency }}
            </v-chip>
            <v-chip v-if="totalInvoiced > 0" size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-check-decagram</v-icon>
              {{ totalInvoiced }} {{ $t('invoiced') }}
            </v-chip>
            <v-chip
              v-if="priceMismatchCount > 0 || priceMismatchOnly"
              size="small"
              rounded="pill"
              :variant="priceMismatchOnly ? 'flat' : 'tonal'"
              color="#F59E0B"
              class="font-weight-bold cursor-pointer fnm-currency-num"
              :class="{ 'text-white': priceMismatchOnly }"
              @click="priceMismatchOnly = !priceMismatchOnly"
            >
              <v-icon start size="14">mdi-tag-alert-outline</v-icon>
              {{ $t('pkg_price_mismatches_filter') }} ({{ priceMismatchCount }})
            </v-chip>
          </div>

          <v-btn
            variant="flat"
            color="error"
            rounded="pill"
            size="small"
            prepend-icon="mdi-fullscreen-exit"
            @click="exitExpandedView"
            class="erp-dt-btn font-weight-bold text-white"
          >
            {{ $t('exit_expand_view') }}
            <v-chip size="x-small" color="white" variant="outlined" class="ml-1 font-weight-bold px-1" style="height: 18px; font-size: 10px;">ESC</v-chip>
          </v-btn>
        </div>

        <div class="erp-dt-row-main">
          <!-- Left Side: Quick Search, Invoice Spotlight, Primary Filter & Bulk Controls -->
          <div class="erp-dt-left">
            <v-text-field
              v-model="searchQuery"
              prepend-inner-icon="mdi-magnify"
              :placeholder="$t('search_records_placeholder')"
              density="compact"
              variant="outlined"
              rounded="pill"
              hide-details
              clearable
              color="#00897B"
              class="erp-dt-search text-prod"
            ></v-text-field>

            <!-- Invoice Spotlight Filter -->
            <div class="erp-invoice-spotlight" role="group" :aria-label="$t('invoice_state')">
              <button
                type="button"
                class="erp-invoice-spotlight-btn"
                :class="{ 'erp-invoice-spotlight-btn--active': invoiceStatusFilter === 'all' }"
                :aria-pressed="invoiceStatusFilter === 'all'"
                @click="invoiceStatusFilter = 'all'"
              >
                <span>{{ $t('all') }}</span>
                <span class="opacity-75 fnm-currency-num">{{ spotlightCounts.total }}</span>
              </button>
              <button
                type="button"
                class="erp-invoice-spotlight-btn erp-invoice-spotlight-btn--invoiced"
                :class="{ 'erp-invoice-spotlight-btn--active': invoiceStatusFilter === 'invoiced' }"
                :aria-pressed="invoiceStatusFilter === 'invoiced'"
                @click="invoiceStatusFilter = invoiceStatusFilter === 'invoiced' ? 'all' : 'invoiced'"
              >
                <v-icon size="13" :color="invoiceStatusFilter === 'invoiced' ? '#059669' : '#00897B'">mdi-check-decagram</v-icon>
                <span>{{ $t('invoiced') }}</span>
                <span class="opacity-75 fnm-currency-num">{{ spotlightCounts.invoiced }}</span>
              </button>
              <button
                type="button"
                class="erp-invoice-spotlight-btn"
                :class="{ 'erp-invoice-spotlight-btn--active': invoiceStatusFilter === 'not_invoiced' }"
                :aria-pressed="invoiceStatusFilter === 'not_invoiced'"
                @click="invoiceStatusFilter = invoiceStatusFilter === 'not_invoiced' ? 'all' : 'not_invoiced'"
              >
                <v-icon size="13">mdi-clock-outline</v-icon>
                <span>{{ $t('not_invoiced') }}</span>
                <span class="opacity-75 fnm-currency-num">{{ spotlightCounts.notInvoiced }}</span>
              </button>
            </div>

            <!-- Unit Price Mismatch Quick-Filter Pill -->
            <v-btn
              v-if="priceMismatchCount > 0 || priceMismatchOnly"
              :variant="priceMismatchOnly ? 'flat' : 'tonal'"
              color="#F59E0B"
              rounded="pill"
              size="small"
              class="erp-dt-btn font-weight-bold"
              :class="{ 'text-white': priceMismatchOnly }"
              prepend-icon="mdi-tag-alert-outline"
              @click="priceMismatchOnly = !priceMismatchOnly"
            >
              {{ $t('pkg_price_mismatches_filter') }}
              <v-badge
                :content="priceMismatchCount"
                :color="priceMismatchOnly ? '#B45309' : '#F59E0B'"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <v-btn
              :variant="showAdvanced ? 'flat' : 'tonal'"
              :color="showAdvanced ? '#00897B' : undefined"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              :class="{ 'text-white': showAdvanced }"
              @click="showAdvanced = !showAdvanced"
              :prepend-icon="showAdvanced ? 'mdi-filter-check' : 'mdi-filter-variant'"
            >
              {{ $t('advanced_filters') }}
              <v-badge
                v-if="activeFilterCount > 0"
                :content="activeFilterCount"
                :color="showAdvanced ? '#00695C' : '#00897B'"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <v-tooltip :disabled="canSetupInvoice" :text="$t('select_uninvoiced_to_invoice')" location="top">
              <template #activator="{ props: invTipProps }">
                <span v-bind="invTipProps" class="d-inline-flex">
                  <v-btn
                    :variant="showInvoice ? 'flat' : 'tonal'"
                    :color="showInvoice ? (invForm.invoiceKind === 'client' ? '#00838F' : '#E65100') : (canSetupInvoice ? '#00897B' : undefined)"
                    rounded="pill"
                    size="small"
                    class="erp-dt-btn"
                    :class="{ 'text-white': showInvoice }"
                    :disabled="!canSetupInvoice"
                    @click="showInvoice = !showInvoice"
                    prepend-icon="mdi-receipt-text-outline"
                  >
                    {{ $t('invoices') }}
                    <v-badge
                      v-if="uninvoicedSelectedProductions.length"
                      :content="uninvoicedSelectedProductions.length"
                      :color="showInvoice ? 'white' : '#00897B'"
                      inline
                      class="ml-1"
                    ></v-badge>
                  </v-btn>
                </span>
              </template>
            </v-tooltip>

            <v-btn
              v-if="selected.length && auth.hasPermission('production.edit')"
              variant="flat"
              color="#00897B"
              rounded="pill"
              size="small"
              class="erp-dt-btn text-white"
              prepend-icon="mdi-pencil-box-multiple-outline"
              :disabled="loading"
              @click="showBulkEdit = true"
            >
              {{ $t('bulk_edit') }} ({{ selected.length }})
            </v-btn>

            <v-btn
              v-if="selected.length && auth.hasPermission('production.delete')"
              variant="tonal"
              color="error"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              prepend-icon="mdi-delete"
              :disabled="loading"
              @click="confirmBulkDelete"
            >
              {{ $t('delete_selected') }} ({{ selected.length }})
            </v-btn>

            <v-btn
              v-if="activeFilterCount > 0"
              variant="tonal"
              color="warning"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              prepend-icon="mdi-filter-off"
              @click="clearAllFilters"
            >
              {{ $t('clear_filters') }}
            </v-btn>
          </div>

          <!-- Right Side: Records Counter, Density, Row Expander, Columns Manager, Export & Expand View -->
          <div class="erp-dt-right">
            <v-chip v-if="!isExpandedView" size="small" variant="tonal" color="#00897B" rounded="pill" class="font-weight-medium fnm-currency-num">
              {{ colFilteredItems.length }} / {{ productions.length }} {{ $t('records') }}
            </v-chip>

            <div v-if="!isExpandedView" class="erp-dt-divider"></div>

            <!-- 3-Step Table Density Selector -->
            <div class="erp-dt-density-group">
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
                :color="tableDensity === 'comfortable' ? '#00897B' : 'grey'"
                :class="{ 'text-white': tableDensity === 'comfortable' }"
                :title="$t('density_comfortable')"
                @click="setTableDensity('comfortable')"
              >
                <v-icon size="15">mdi-view-headline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'compact' ? 'flat' : 'text'"
                :color="tableDensity === 'compact' ? '#00897B' : 'grey'"
                :class="{ 'text-white': tableDensity === 'compact' }"
                :title="$t('density_compact')"
                @click="setTableDensity('compact')"
              >
                <v-icon size="15">mdi-view-agenda-outline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'dense' ? 'flat' : 'text'"
                :color="tableDensity === 'dense' ? '#00897B' : 'grey'"
                :class="{ 'text-white': tableDensity === 'dense' }"
                :title="$t('density_dense')"
                @click="setTableDensity('dense')"
              >
                <v-icon size="15">mdi-view-sequential-outline</v-icon>
              </v-btn>
            </div>

            <!-- Expand / Collapse All Details Button -->
            <v-btn
              :variant="isAllExpanded ? 'flat' : 'tonal'"
              :color="isAllExpanded ? 'warning' : '#00897B'"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
              @click="toggleExpandAll"
            >
              <v-icon size="16" class="mr-1">{{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}</v-icon>
              {{ isAllExpanded ? $t('collapse_all') : $t('expand_all') }}
              <v-badge
                v-if="expandedCount > 0"
                :content="expandedCount"
                :color="isAllExpanded ? 'warning' : '#00897B'"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <!-- Columns Manager -->
            <TableColumnManager
              :columns="configColumns"
              :color="moduleColor"
              :hidden-columns="hiddenColumns"
              :pin-state="pinState"
              @toggle-visibility="toggleColumnVisibility"
              @show-all="showAllColumns"
              @hide-all="hideAllColumns"
              @move-up="moveColumnUp"
              @move-down="moveColumnDown"
              @set-pin="setPin($event.key, $event.side)"
              @reset="resetTableConfig"
              @reorder="onColumnManagerReorder"
            />

            <!-- Export Menu (Excel & CSV) -->
            <v-menu location="bottom end" :close-on-content-click="true">
              <template #activator="{ props: expProps }">
                <v-btn
                  v-bind="expProps"
                  variant="tonal"
                  color="#4CAF50"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-file-export-outline"
                  class="erp-dt-btn"
                >
                  {{ $t('export') || 'Export' }}
                  <v-icon end size="14">mdi-chevron-down</v-icon>
                </v-btn>
              </template>
              <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                <v-list-item prepend-icon="mdi-file-excel-outline" @click="exportTableToExcel()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: colFilteredItems.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item prepend-icon="mdi-file-delimited-outline" @click="exportTableToCsv()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: colFilteredItems.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
                <v-divider v-if="selected.length" class="my-1"></v-divider>
                <v-list-item v-if="selected.length" prepend-icon="mdi-file-excel-outline" @click="exportSelectedToExcel">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item v-if="selected.length" prepend-icon="mdi-file-delimited-outline" @click="exportSelectedToCsv">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>

            <!-- Expand View Button -->
            <v-btn
              v-if="!isExpandedView"
              variant="elevated"
              color="#00897B"
              rounded="pill"
              size="small"
              class="erp-dt-btn font-weight-bold text-white"
              prepend-icon="mdi-arrow-expand-all"
              :title="$t('expand_view')"
              @click="toggleExpandedView"
            >
              {{ $t('expand_view') }}
            </v-btn>
          </div>
        </div>

      <v-alert v-if="uninvoicedSelectedProductions.length && !canSetupInvoice" type="warning" density="compact" variant="tonal" class="mt-2 text-caption" closable>
        {{ $t('selected_records_different_owners') }}
      </v-alert>

      <!-- Advanced Filters Expandable Panel -->
      <v-expand-transition>
        <div v-if="showAdvanced" class="adv-panel erp-dt-adv-drawer pa-4 mt-2 rounded-xl">
          <!-- Advanced Filter Header -->
          <div class="d-flex align-center justify-space-between mb-3 pb-2 border-b">
            <div class="d-flex align-center ga-2">
              <v-avatar size="28" color="#00897B" variant="tonal" rounded="lg">
                <v-icon size="16" color="#00897B">mdi-filter-cog-outline</v-icon>
              </v-avatar>
              <div>
                <span class="text-subtitle-2 font-weight-bold text-prod">{{ $t('advanced_filters') }}</span>
                <span class="text-caption text-medium-emphasis ml-2">{{ $t('active_advanced_filters') }}: <b>{{ activeAdvFilterCount }}</b></span>
              </div>
            </div>

            <div class="d-flex align-center ga-1">
              <v-btn
                v-if="activeAdvFilterCount > 0"
                variant="tonal"
                color="warning"
                size="small"
                rounded="lg"
                prepend-icon="mdi-filter-off"
                @click="clearAdvFilters"
              >
                {{ $t('clear_advanced_filters') }}
              </v-btn>
              <v-btn
                icon="mdi-close"
                size="small"
                variant="text"
                @click="showAdvanced = false"
              ></v-btn>
            </div>
          </div>

          <!-- Primary Multi-Filter Controls (Row 1) -->
          <v-row dense class="mb-2">
            <!-- Designation / Article Types (Multi-Filter) -->
            <v-col cols="12" md="6">
              <v-autocomplete
                v-model="advFilter.articleTypes"
                :items="articleTypeOptions"
                item-title="title"
                item-value="value"
                :label="$t('article_types')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#00897B"
                class="text-prod"
                hide-details
                clearable
                multiple
                chips
                closable-chips
                prepend-inner-icon="mdi-shape-outline"
                :placeholder="$t('all_types')"
              >
                <template #chip="{ item, props }">
                  <v-chip
                    v-bind="props"
                    color="#00897B"
                    variant="tonal"
                    size="small"
                    class="font-weight-medium"
                    rounded="lg"
                  >
                    <v-icon start size="14">{{ item.raw.icon }}</v-icon>
                    {{ item.title }}
                  </v-chip>
                </template>
                <template #item="{ props, item }">
                  <v-list-item v-bind="props" :title="item.title">
                    <template #prepend>
                      <v-icon size="18" color="#00897B" class="mr-2">{{ item.raw.icon }}</v-icon>
                    </template>
                  </v-list-item>
                </template>
              </v-autocomplete>
            </v-col>

            <!-- Warehouses (Multi-Filter) -->
            <v-col cols="12" md="6">
              <v-autocomplete
                v-model="advFilter.warehouses"
                :items="warehouseOptions"
                item-title="title"
                item-value="value"
                :label="$t('warehouse')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#00897B"
                class="text-prod"
                hide-details
                clearable
                multiple
                chips
                closable-chips
                prepend-inner-icon="mdi-warehouse"
              >
                <template #chip="{ item, props }">
                  <v-chip
                    v-bind="props"
                    color="#00897B"
                    variant="tonal"
                    size="small"
                    class="font-weight-medium"
                    rounded="lg"
                  >
                    <v-icon start size="14">mdi-warehouse</v-icon>
                    {{ item.title }}
                  </v-chip>
                </template>
              </v-autocomplete>
            </v-col>
          </v-row>

          <!-- Contextual Sub-Filters: Fish Specifications -->
          <v-expand-transition>
            <div
              v-if="!advFilter.articleTypes?.length || advFilter.articleTypes.includes('FishType')"
              class="subfilter-card pa-3 rounded-lg mb-2"
              style="background: rgba(0, 137, 123, 0.04); border: 1px solid rgba(0, 137, 123, 0.18);"
            >
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center ga-1 text-caption font-weight-bold text-prod">
                  <v-icon size="15" color="#00897B">mdi-fish</v-icon>
                  <span>{{ $t('fish_filters') }}</span>
                  <v-chip size="x-small" color="#00897B" variant="tonal" class="ml-1 font-weight-medium">
                    {{ fishTypeOptions.length }} {{ $t('in_table') }}
                  </v-chip>
                </div>
                <span class="text-caption text-medium-emphasis" style="font-size: 11px;">
                  {{ $t('cascading_hint') }}
                </span>
              </div>
              <v-row dense>
                <!-- Cascading Step 1: Fish Family -->
                <v-col cols="12" md="4" sm="6">
                  <v-autocomplete
                    v-model="advFilter.fishFamilies"
                    :items="fishFamilyOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_family')"
                    :placeholder="$t('select_fish_family')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#00897B"
                    class="text-prod"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-family-tree"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#00897B" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">mdi-family-tree</v-icon>
                        {{ item.raw.rawTitle || item.title }}
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title">
                        <template #prepend>
                          <v-icon size="16" color="#00897B" class="mr-2">mdi-family-tree</v-icon>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>

                <!-- Cascading Step 2: Fresh / Frozen State -->
                <v-col cols="12" md="4" sm="6">
                  <v-autocomplete
                    v-model="advFilter.fishFreshFrozen"
                    :items="fishFreshFrozenOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_type_fresh_frozen')"
                    :placeholder="$t('fish_type_fresh_frozen')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#00897B"
                    class="text-prod"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-snowflake"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#00897B" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">{{ item.raw.icon || 'mdi-snowflake' }}</v-icon>
                        {{ item.raw.rawTitle || item.title }}
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title">
                        <template #prepend>
                          <v-icon size="16" color="#00897B" class="mr-2">{{ item.raw.icon || 'mdi-snowflake' }}</v-icon>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>

                <!-- Cascading Step 3: Process Type -->
                <v-col cols="12" md="4" sm="12">
                  <v-autocomplete
                    v-model="advFilter.fishProcessTypes"
                    :items="fishProcessTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_process_type')"
                    :placeholder="$t('select_fish_process_type')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#00897B"
                    class="text-prod"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-cog-outline"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#00897B" variant="tonal" size="small" rounded="lg">
                        <v-icon start size="13">mdi-cog-outline</v-icon>
                        {{ item.raw?.rawTitle || resolveFishProcessTypeName(item.value) }}
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw?.rawTitle || item.title">
                        <template #prepend>
                          <v-icon size="16" color="#00897B" class="mr-2">mdi-cog-outline</v-icon>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                            {{ item.raw?.count ?? 0 }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>

                <!-- Cascading Step 4: Specific Fish Types Autocomplete (Crosses all active filters!) -->
                <v-col cols="12" class="mt-1">
                  <v-autocomplete
                    v-model="advFilter.fishTypes"
                    :items="fishTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('fish_types')"
                    :placeholder="$t('select_fish_types')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#00897B"
                    class="text-prod"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-fish"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="#00897B" variant="tonal" size="small" rounded="lg" class="font-weight-medium">
                        <v-icon start size="13">mdi-fish</v-icon>
                        <span>{{ item.raw.rawTitle || item.title }}</span>
                        <v-badge
                          :content="item.raw.count"
                          inline
                          color="#00897B"
                          class="ml-1"
                        ></v-badge>
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title" :subtitle="item.raw.subtitle">
                        <template #prepend>
                          <v-avatar size="24" color="#00897B" variant="tonal" rounded="md" class="mr-2">
                            <v-icon size="14" color="#00897B">mdi-fish</v-icon>
                          </v-avatar>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <!-- Contextual Sub-Filters: Guano Specifications -->
          <v-expand-transition>
            <div
              v-if="!advFilter.articleTypes?.length || advFilter.articleTypes.includes('GuanoType')"
              class="subfilter-card pa-3 rounded-lg mb-2"
              style="background: rgba(76, 175, 80, 0.04); border: 1px solid rgba(76, 175, 80, 0.18);"
            >
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center ga-1 text-caption font-weight-bold text-success">
                  <v-icon size="15" color="success">mdi-leaf</v-icon>
                  <span>{{ $t('guano_filters') }}</span>
                  <v-chip size="x-small" color="success" variant="tonal" class="ml-1 font-weight-medium">
                    {{ guanoTypeOptions.length }} {{ $t('in_table') }}
                  </v-chip>
                </div>
              </div>
              <v-row dense>
                <v-col cols="12">
                  <v-autocomplete
                    v-model="advFilter.guanoTypes"
                    :items="guanoTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('guano_type')"
                    :placeholder="$t('select_guano_types')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#00897B"
                    class="text-prod"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-leaf"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="success" variant="tonal" size="small" rounded="lg" class="font-weight-medium">
                        <v-icon start size="13">mdi-leaf</v-icon>
                        <span>{{ item.raw.rawTitle || item.title }}</span>
                        <v-badge :content="item.raw.count" inline color="success" class="ml-1"></v-badge>
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title" :subtitle="item.raw.subtitle">
                        <template #prepend>
                          <v-avatar size="24" color="success" variant="tonal" rounded="md" class="mr-2">
                            <v-icon size="14" color="success">mdi-leaf</v-icon>
                          </v-avatar>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <!-- Contextual Sub-Filters: Packaging Specifications -->
          <v-expand-transition>
            <div
              v-if="!advFilter.articleTypes?.length || advFilter.articleTypes.includes('PackageType')"
              class="subfilter-card pa-3 rounded-lg mb-2"
              style="background: rgba(120, 144, 156, 0.06); border: 1px solid rgba(120, 144, 156, 0.2);"
            >
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="d-flex align-center ga-1 text-caption font-weight-bold text-blue-grey">
                  <v-icon size="15" color="blue-grey">mdi-package-variant-closed</v-icon>
                  <span>{{ $t('package_filters') }}</span>
                  <v-chip size="x-small" color="blue-grey" variant="tonal" class="ml-1 font-weight-medium">
                    {{ packageTypeOptions.length }} {{ $t('in_table') }}
                  </v-chip>
                </div>
              </div>
              <v-row dense>
                <v-col cols="12">
                  <v-autocomplete
                    v-model="advFilter.packageTypes"
                    :items="packageTypeOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('package_type')"
                    :placeholder="$t('select_package_types')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#00897B"
                    class="text-prod"
                    hide-details
                    clearable
                    multiple
                    chips
                    closable-chips
                    prepend-inner-icon="mdi-package-variant"
                  >
                    <template #chip="{ item, props }">
                      <v-chip v-bind="props" color="blue-grey" variant="tonal" size="small" rounded="lg" class="font-weight-medium">
                        <v-icon start size="13">mdi-package-variant</v-icon>
                        <span>{{ item.raw.rawTitle || item.title }}</span>
                        <v-badge :content="item.raw.count" inline color="blue-grey" class="ml-1"></v-badge>
                      </v-chip>
                    </template>
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.rawTitle || item.title" :subtitle="item.raw.subtitle">
                        <template #prepend>
                          <v-avatar size="24" color="blue-grey" variant="tonal" rounded="md" class="mr-2">
                            <v-icon size="14" color="blue-grey">mdi-package-variant</v-icon>
                          </v-avatar>
                        </template>
                        <template #append>
                          <v-chip size="x-small" color="blue-grey" variant="tonal" class="font-weight-bold">
                            {{ item.raw.count }} {{ $t('in_table') }}
                          </v-chip>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>

          <!-- Active Filter Chips Strip -->
          <div v-if="activeAdvFilterCount > 0" class="active-chips-strip d-flex align-center flex-wrap ga-1 pt-2 border-t mt-2">
            <span class="text-caption font-weight-medium text-medium-emphasis mr-1 d-flex align-center ga-1">
              <v-icon size="12">mdi-tag-multiple-outline</v-icon>
              {{ $t('active_advanced_filters') }}:
            </span>
            <v-chip
              v-for="at in (advFilter.articleTypes || [])"
              :key="'at_' + at"
              size="x-small"
              rounded="lg"
              color="#00897B"
              variant="flat"
              closable
              @click:close="removeAdvFilterItem('articleTypes', at)"
            >
              {{ at }}
            </v-chip>
            <v-chip
              v-for="wid in (advFilter.warehouses || [])"
              :key="'w_' + wid"
              size="x-small"
              rounded="lg"
              color="#00897B"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('warehouses', wid)"
            >
              {{ warehouseOptions.find(w => w.value === wid)?.rawTitle || wid }}
            </v-chip>
            <v-chip
              v-for="fid in (advFilter.fishFamilies || [])"
              :key="'ff_' + fid"
              size="x-small"
              rounded="lg"
              color="#00897B"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('fishFamilies', fid)"
            >
              {{ fishFamilyOptions.find(f => f.value === fid)?.rawTitle || fid }}
            </v-chip>
            <v-chip
              v-for="ff in (advFilter.fishFreshFrozen || [])"
              :key="'fff_' + ff"
              size="x-small"
              rounded="lg"
              color="#00897B"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('fishFreshFrozen', ff)"
            >
              {{ ff === 'frozen' ? $t('frozen') : $t('fresh') }}
            </v-chip>
            <v-chip
              v-for="pid in (advFilter.fishProcessTypes || [])"
              :key="'fpt_' + pid"
              size="x-small"
              rounded="lg"
              color="#00897B"
              variant="tonal"
              prepend-icon="mdi-cog-outline"
              closable
              @click:close="removeAdvFilterItem('fishProcessTypes', pid)"
            >
              {{ resolveFishProcessTypeName(pid) }}
            </v-chip>
            <v-chip
              v-for="ftid in (advFilter.fishTypes || [])"
              :key="'ft_' + ftid"
              size="x-small"
              rounded="lg"
              color="#00897B"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('fishTypes', ftid)"
            >
              <v-icon start size="11">mdi-fish</v-icon>
              {{ fishTypeOptions.find(ft => ft.value === ftid)?.rawTitle || ftid }}
            </v-chip>
            <v-chip
              v-for="gid in (advFilter.guanoTypes || [])"
              :key="'gt_' + gid"
              size="x-small"
              rounded="lg"
              color="success"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('guanoTypes', gid)"
            >
              {{ guanoTypeOptions.find(g => g.value === gid)?.rawTitle || gid }}
            </v-chip>
            <v-chip
              v-for="ptid in (advFilter.packageTypes || [])"
              :key="'pt_' + ptid"
              size="x-small"
              rounded="lg"
              color="blue-grey"
              variant="tonal"
              closable
              @click:close="removeAdvFilterItem('packageTypes', ptid)"
            >
              {{ packageTypeOptions.find(p => p.value === ptid)?.rawTitle || ptid }}
            </v-chip>
          </div>
        </div>
      </v-expand-transition>

      <!-- Invoice Setup Expandable Panel -->
      <v-expand-transition>
        <div
          v-if="showInvoice && uninvoicedSelectedProductions.length"
          class="inv-panel erp-inv-panel"
          :class="invForm.invoiceKind === 'supplier' ? 'erp-inv-panel--supplier' : 'erp-inv-panel--client'"
        >
          <div class="erp-inv-panel__header">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-avatar
                size="34"
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                variant="flat"
                rounded="lg"
              >
                <v-icon size="18" color="white">mdi-receipt-text-plus-outline</v-icon>
              </v-avatar>
              <div>
                <div
                  class="text-subtitle-2 font-weight-bold"
                  :style="{ color: invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F', lineHeight: 1.2 }"
                >
                  {{ invForm.invoiceKind === 'supplier' ? $t('create_supplier_invoice') : $t('create_client_invoice') }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ invoiceSuppliers.join(', ') }}
                </div>
              </div>
              <v-chip
                size="small"
                variant="tonal"
                rounded="pill"
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                class="font-weight-bold fnm-currency-num"
              >
                {{ uninvoicedSelectedProductions.length }} {{ $t('records_selected') }}
              </v-chip>
            </div>

            <v-btn-toggle
              v-model="invForm.invoiceKind"
              mandatory
              density="compact"
              rounded="pill"
              :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
              variant="outlined"
            >
              <v-btn
                value="supplier"
                size="small"
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : undefined"
              >
                <v-icon size="14" class="mr-1">mdi-truck-delivery</v-icon>
                {{ $t('supplier_invoices') }}
              </v-btn>
              <v-btn
                value="client"
                size="small"
                :color="invForm.invoiceKind === 'client' ? '#00838F' : undefined"
              >
                <v-icon size="14" class="mr-1">mdi-account-group</v-icon>
                {{ $t('client_invoices') }}
              </v-btn>
            </v-btn-toggle>

            <v-btn
              icon="mdi-close"
              size="small"
              variant="text"
              :title="$t('close')"
              @click="cancelInvoice"
            ></v-btn>
          </div>

          <v-row dense align="center">
            <v-col cols="12" sm="6" md="3">
              <DatePicker
                v-model="invForm.date"
                :is-dark="main.is_dark"
                :locale="main.lang?.short || 'en'"
                mode="date"
                :color="invForm.invoiceKind === 'supplier' ? 'orange' : 'teal'"
                :disabled-dates="invDisabledDates"
                :min-date="invMinDate"
                :max-date="invMaxDate"
              >
                <template #default="{ togglePopover, inputValue }">
                  <v-text-field
                    :model-value="inputValue"
                    :label="$t('invoice_date')"
                    variant="outlined"
                    density="compact"
                    rounded="pill"
                    :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                    hide-details
                    readonly
                    prepend-inner-icon="mdi-calendar"
                    @click="togglePopover"
                  ></v-text-field>
                </template>
              </DatePicker>
            </v-col>
            <v-col cols="12" sm="6" md="3">
              <v-text-field
                :model-value="invoiceSuppliers.join(', ')"
                :label="invForm.invoiceKind === 'supplier' ? $t('supplier') : $t('client')"
                variant="outlined"
                density="compact"
                rounded="pill"
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                prepend-inner-icon="mdi-account-tie-outline"
                hide-details
                readonly
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6" md="3">
              <v-autocomplete
                v-model="invForm.type_invoice"
                :items="[{ title: $t('local'), value: 'local' }, { title: $t('export_type'), value: 'export' }]"
                :label="$t('invoice_type')"
                variant="outlined"
                density="compact"
                rounded="pill"
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                prepend-inner-icon="mdi-tag-outline"
                hide-details
                @update:model-value="onTypeInvoiceChange"
              ></v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6" md="3">
              <v-combobox
                v-model="invForm.trackingNumbers"
                :label="$t('invoice_tracking_number')"
                variant="outlined"
                density="compact"
                rounded="pill"
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                hide-details
                multiple
                chips
                closable-chips
                :loading="invChecking"
                prepend-inner-icon="mdi-barcode"
                @update:model-value="onTrackingUpdate"
              ></v-combobox>
            </v-col>
          </v-row>

          <div class="erp-inv-panel__footer">
            <div class="d-flex align-center ga-2 flex-wrap">
              <div class="erp-inv-metric">
                <v-icon size="14" :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'">mdi-weight-kilogram</v-icon>
                <span class="text-medium-emphasis">{{ $t('invoice_weight') }}:</span>
                <strong>{{ main.formatDisplayNumber(uninvoicedSelectedProductions.reduce((s,c)=>s+Number(c.total_weight||0),0)) }} Kg</strong>
              </div>
              <div class="erp-inv-metric">
                <v-icon size="14" color="success">mdi-cash</v-icon>
                <span class="text-medium-emphasis">{{ $t('total_price') }}:</span>
                <strong class="text-success">{{ main.formatDisplayNumber(uninvoicedSelectedProductions.reduce((s,c)=>s+Number(c.total_price||0),0)) }} {{ main.currency }}</strong>
              </div>
              <div v-if="invPartnerDelayDays !== null" class="erp-inv-metric">
                <v-icon size="14" :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'">mdi-calendar-clock</v-icon>
                <span class="text-medium-emphasis">{{ $t('payment_terms') }}:</span>
                <strong>{{ invPartnerDelayDays }} {{ $t('days_short') }} &bull; {{ $t('due_date') }}: {{ main.formateDate(invComputedDueDate) }}</strong>
              </div>
              <div v-else class="erp-inv-metric">
                <v-icon size="14" color="grey">mdi-calendar-blank-outline</v-icon>
                <span class="text-medium-emphasis">{{ $t('payment_terms') }}:</span>
                <span>{{ $t('no_delay') }}</span>
              </div>
            </div>

            <div class="d-flex align-center ga-2 flex-wrap">
              <div v-if="invForm.invoiceKind === 'supplier' && canCreatePaymentOrder" class="erp-inv-po-toggle">
                <v-checkbox
                  v-model="invForm.openPaymentOrderAfterSave"
                  :label="$t('create_payment_order_after_save')"
                  color="#E65100"
                  density="compact"
                  hide-details
                />
              </div>
              <v-btn
                color="error"
                variant="outlined"
                rounded="pill"
                size="small"
                class="erp-dt-btn"
                @click="cancelInvoice"
                prepend-icon="mdi-close-circle-outline"
              >
                {{ $t('cancel') }}
              </v-btn>
              <v-btn
                :color="invForm.invoiceKind === 'supplier' ? '#E65100' : '#00838F'"
                variant="flat"
                rounded="pill"
                size="small"
                class="erp-dt-btn text-white"
                :disabled="!invForm.trackingNumbers.length"
                @click="submitInvoice"
                prepend-icon="mdi-content-save"
              >
                {{ $t('save_invoice') }}
              </v-btn>
            </div>
          </div>
        </div>
      </v-expand-transition>
      </div>

      <!-- Active Multi-Sorts Strip -->
      <div v-if="colSorts && colSorts.length > 0" class="lp-active-sorts-strip d-flex align-center flex-wrap ga-1 px-3 py-1 mb-2 rounded-lg" style="background: rgba(0, 137, 123, 0.06); border: 1px dashed rgba(0, 137, 123, 0.3);">
        <span class="text-caption font-weight-bold d-flex align-center ga-1 text-prod mr-1">
          <v-icon size="14" color="#00897B">mdi-sort</v-icon>
          {{ $t('sorted_by') }}:
        </span>
        <v-chip
          v-for="(s, sIdx) in colSorts"
          :key="'sort_' + s.key"
          size="x-small"
          rounded="lg"
          color="#00897B"
          variant="flat"
          closable
          @click:close="removeColSort(s.key)"
          @click="toggleMultiSort(s.key)"
        >
          <span class="font-weight-bold mr-1">{{ sIdx + 1 }}.</span>
          <span>{{ getHeaderTitle(s.key) }}</span>
          <v-icon end size="12">{{ s.dir === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down' }}</v-icon>
        </v-chip>
        <v-btn
          size="x-small"
          variant="text"
          color="error"
          class="ml-1 text-caption font-weight-medium"
          @click="clearColSorts"
        >
          {{ $t('clear_sorts') }}
        </v-btn>
      </div>

      <!-- Table -->
      <div class="lp-table-wrap" ref="tableWrap" @scroll.passive="onTableScroll">
      <v-progress-linear v-if="isWorkerFiltering" indeterminate color="#00897B" height="2" class="lp-table-loader"></v-progress-linear>
      <table class="lp-table">
        <thead class="lp-thead"><tr>
          <th class="lp-th lp-th-pin lp-th-checkbox" :style="thPinStyles['__checkbox']"><div class="erp-check-seal-wrap"><v-checkbox-btn v-model="selectAll" color="#00897B" density="compact" hide-details></v-checkbox-btn></div></th>
          <th
            v-for="h in headers"
            :key="h.key"
            class="lp-th"
            :class="{'lp-th-pin': isPinned(h.key) || h.fixed, 'lp-th-dragover': dragOverCol === h.key, 'lp-th-actions': h.key === 'actions'}"
            :style="thPinStyles[h.key]"
            :draggable="!h.fixed"
            @dragstart="onDragStart(h.key)"
            @dragover="onDragOver(h.key, $event)"
            @dragend="onDragEnd"
            @drop="onDragEnd"
          >
            <!-- Column Resizer Handle -->
            <div
              v-if="!h.fixed"
              class="lp-col-resizer"
              :class="{ 'lp-col-resizer-active': activeResizeCol === h.key }"
              @mousedown.stop.prevent="startColResize(h.key, $event)"
              :title="$t('resize_column')"
            ></div>

            <div class="lp-th-inner">
              <v-icon v-if="!h.fixed" size="12" class="drag-handle mr-1" color="grey-lighten-1">mdi-drag-vertical</v-icon>
              <span
                class="lp-th-title text-truncate"
                @click="h.sortable !== false && toggleSort(h.key, $event)"
                :title="$t('multi_sort_hint')"
              >
                {{ h.title }}
              </span>

              <template v-if="h.key !== 'actions' && h.key !== 'expand'">
                <!-- Sort Arrow Button -->
                <v-btn
                  v-if="sortDir(h.key)"
                  icon
                  variant="text"
                  size="14"
                  @click.stop="toggleMultiSort(h.key)"
                  :title="sortDir(h.key) === 'asc' ? 'ASC (Click to toggle)' : 'DESC (Click to clear)'"
                >
                  <v-icon size="12" color="#00897B">mdi-arrow-{{ sortDir(h.key) === 'asc' ? 'up' : 'down' }}</v-icon>
                </v-btn>

                <!-- Priority Badge for Multi-Sort -->
                <span v-if="sortIdx(h.key) && colSorts && colSorts.length > 1" class="sort-badge-p">
                  {{ sortIdx(h.key) }}
                </span>

                <!-- Column Values Filter Menu -->
                <TableColumnFilter
                  v-model="colFilters[h.key]"
                  :options="filterOpts(h.key)"
                  :counts="filterCounts(h.key)"
                  :title="h.title"
                  color="#00897B"
                  @change="onColFilterChange"
                />

                <!-- Modern Pin / Unpin Menu -->
                <v-menu v-if="!h.fixed" location="bottom end" :close-on-content-click="true">
                  <template #activator="{ props: pinMenuProps }">
                    <v-btn
                      v-bind="pinMenuProps"
                      icon
                      variant="text"
                      size="14"
                      class="lp-th-pin-btn"
                      :title="$t('pin_column')"
                      @click.stop
                    >
                      <v-icon
                        size="11"
                        :color="pinSide(h.key) === 'left' ? '#00897B' : pinSide(h.key) === 'right' ? '#FF7043' : 'grey-lighten-1'"
                      >
                        {{ pinSide(h.key) === 'left' ? 'mdi-dock-left' : pinSide(h.key) === 'right' ? 'mdi-dock-right' : 'mdi-pin-outline' }}
                      </v-icon>
                    </v-btn>
                  </template>
                  <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                    <v-list-item density="compact" :active="pinSide(h.key) === 'left'" @click="setPin(h.key, 'left')">
                      <template #prepend><v-icon size="15" color="#00897B">mdi-dock-left</v-icon></template>
                      <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_left') }}</v-list-item-title>
                    </v-list-item>
                    <v-list-item density="compact" :active="pinSide(h.key) === 'right'" @click="setPin(h.key, 'right')">
                      <template #prepend><v-icon size="15" color="#FF7043">mdi-dock-right</v-icon></template>
                      <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_right') }}</v-list-item-title>
                    </v-list-item>
                    <v-divider v-if="pinSide(h.key)" class="my-1"></v-divider>
                    <v-list-item v-if="pinSide(h.key)" density="compact" @click="setPin(h.key, 'none')">
                      <template #prepend><v-icon size="15" color="grey">mdi-pin-off-outline</v-icon></template>
                      <v-list-item-title class="text-caption text-error">{{ $t('unpin') }}</v-list-item-title>
                    </v-list-item>
                  </v-list>
                </v-menu>
              </template>
            </div>
          </th>
        </tr></thead>
        <tbody>
          <template v-if="loading">
            <tr v-for="r in 8" :key="'lp-skel-' + r" class="lp-row app-skeleton-table-row">
              <td class="lp-td lp-col-pin lp-td-checkbox text-center" :style="headerPinStyles['__checkbox']">
                <div class="d-flex align-center justify-center py-1">
                  <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 4px;"></div>
                </div>
              </td>
              <td v-for="h in headers" :key="'lp-skel-' + h.key + '-' + r" class="lp-td" :class="{'lp-col-pin': isPinned(h.key) || h.fixed, 'lp-td-actions': h.key === 'actions', 'lp-td-expand': h.key === 'expand'}" :style="headerPinStyles[h.key]">
                <div v-if="h.key === 'expand'" class="skel-bone skel-circle mx-auto" style="width: 22px; height: 22px;"></div>
                <div v-else-if="h.key === 'actions'" class="d-flex align-center justify-center ga-1">
                  <div v-for="a in 3" :key="a" class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                </div>
                <div v-else-if="['production_category_id', 'production_type', '_tracking', '_production_tracking', '_onp_tracking', '_charge', '_invoice_state', '_qc_status', '_price_status'].includes(h.key)" class="skel-bone skel-pill mx-auto" style="width: 85px; height: 20px;"></div>
                <div v-else class="skel-bone mx-auto" style="width: 75%; height: 13px;"></div>
              </td>
            </tr>
          </template>
          <template v-else-if="colFilteredItems.length === 0">
            <tr>
              <td :colspan="headers.length + 1" class="pa-0 text-center">
                <TableEmptyState
                  icon="mdi-factory"
                  color="#00897B"
                  :title="$t('productions_no_records')"
                  :description="$t('productions_no_records_desc')"
                  :has-filters="activeFilterCount > 0"
                  :can-create="canCreateProduction"
                  :create-label="$t('add_production')"
                  @clear-filters="clearAllFilters"
                  @create="$router.push({ name: 'add_production' })"
                />
              </td>
            </tr>
          </template>
          <template v-else>
            <tr v-if="virtualTopHeight > 0" class="virtual-spacer-row" :style="{ height: virtualTopHeight + 'px' }">
              <td :colspan="headers.length + 1" :style="{ height: virtualTopHeight + 'px', padding: 0, border: 'none' }"></td>
            </tr>
            <template v-for="item in visibleItems" :key="item.id">
            <tr
              class="lp-row"
              :class="{
                'lp-row-expanded': expanded[item.id],
                'erp-row-invoiced': item._is_invoiced,
                'erp-row-invoiced--supplier': item._invoice_type === 'supplier',
                'erp-row-invoiced--client': item._invoice_type === 'client',
                'erp-row-invoiced--both': item._invoice_type === 'both',
                'erp-row-invoiced--just-invoiced': !!recentlyInvoicedIds[item.id],
              }"
            >
              <td class="lp-td lp-col-pin lp-td-checkbox" :style="headerPinStyles['__checkbox']">
                <div class="erp-check-seal-wrap">
                  <v-checkbox-btn :model-value="selectedSet.has(item.id)" @update:model-value="toggleItemSelect(item.id)" color="#00897B" density="compact" hide-details></v-checkbox-btn>
                  <v-tooltip
                    v-if="item._is_invoiced"
                    :text="$t('inv_distinction_sealed_tooltip', { ref: item._invoice_state || $t('invoiced') })"
                    location="top"
                  >
                    <template #activator="{ props: sealProps }">
                      <span
                        v-bind="sealProps"
                        class="erp-invoiced-lock-badge"
                        :class="{
                          'erp-invoiced-lock-badge--supplier': item._invoice_type === 'supplier',
                          'erp-invoiced-lock-badge--client': item._invoice_type === 'client',
                          'erp-invoiced-lock-badge--both': item._invoice_type === 'both',
                        }"
                      >
                        <v-icon
                          size="13"
                          :color="item._invoice_type === 'both' ? '#059669' : (item._invoice_type === 'client' ? '#00838F' : '#E65100')"
                        >mdi-check-decagram</v-icon>
                      </span>
                    </template>
                  </v-tooltip>
                </div>
              </td>
              <td v-for="h in headers" :key="h.key" class="lp-td" :class="{'lp-col-pin': isPinned(h.key) || h.fixed, 'lp-td-actions': h.key === 'actions', 'lp-td-expand': h.key === 'expand'}" :style="headerPinStyles[h.key]">
                <template v-if="h.key==='expand'">
                  <template v-for="meta in [getDetailFilterMeta(item)]" :key="'exp-' + item.id">
                    <v-tooltip
                      v-if="meta.isFiltered && meta.matchedCount < meta.totalCount"
                      location="right"
                    >
                      <template #activator="{ props: expTipProps }">
                        <span v-bind="expTipProps" class="lp-expand-btn-wrap">
                          <v-btn
                            icon
                            variant="text"
                            size="24"
                            :color="expanded[item.id] ? '#00897B' : undefined"
                            @click="toggleExpand(item.id)"
                          >
                            <v-icon size="16">{{ expanded[item.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                          </v-btn>
                          <span class="lp-expand-filter-dot" :aria-label="$t('filtered_details_badge')"></span>
                        </span>
                      </template>
                      <span>{{ $t('details_filtered_count', { shown: meta.matchedCount, total: meta.totalCount }) }}</span>
                    </v-tooltip>
                    <v-btn v-else icon variant="text" size="24" @click="toggleExpand(item.id)">
                      <v-icon size="16">{{ expanded[item.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                    </v-btn>
                  </template>
                </template>
                <template v-else-if="h.key==='date'">{{ main.formateDate(item.date) }}</template>
                <template v-else-if="h.key==='production_category_id'">
                  <div class="d-inline-flex align-center justify-center ga-1 lp-cat-cell-wrap">
                    <v-chip size="small" color="#00897B" variant="tonal" class="lp-cat-chip">{{ catName(item.production_category_id) }}</v-chip>
                    <v-tooltip v-if="item.detail_production_packages && item.detail_production_packages.length > 0" location="top">
                      <template #activator="{ props: pkgTipProps }">
                        <span
                          v-bind="pkgTipProps"
                          class="lp-row-pkg-badge fnm-currency-num"
                          @click.stop="toggleExpand(item.id)"
                        >
                          <v-icon size="11">mdi-package-variant-closed</v-icon>
                          <span>{{ item.detail_production_packages.length }}</span>
                        </span>
                      </template>
                      <div class="text-caption">
                        <div class="font-weight-bold mb-1">{{ $t('detail_package_section_title') }} ({{ item.detail_production_packages.length }})</div>
                        <div>{{ $t('total_packaging_boxes') }}: {{ main.formatDisplayNumber(getItemTotalPackagingBoxes(item)) }}</div>
                        <div>{{ $t('total_packaging_consumed') }}: {{ main.formatDisplayNumber(getItemTotalPackagingConsumed(item)) }} {{ $t('packaging_units_unit') }}</div>
                        <div v-if="getItemTotalPackagingCost(item) > 0">{{ $t('pkg_stats_total_cost') }}: {{ main.formatDisplayNumber(getItemTotalPackagingCost(item)) }} {{ currentCurrency }}</div>
                      </div>
                    </v-tooltip>
                  </div>
                </template>
                <template v-else-if="h.key==='production_type'"><v-chip v-if="item.production_type" size="x-small" :color="productionTypeColor(item.production_type)" variant="tonal">{{ $t(item.production_type) }}</v-chip><span v-else class="text-grey">-</span></template>
                <template v-else-if="h.key==='_tracking'"><div class="d-flex flex-wrap ga-1 justify-center"><v-chip v-for="tn in (item.production_tracking_number||[])" :key="tn" size="x-small" color="deep-purple" variant="tonal">{{ tn }}</v-chip><span v-if="!(item.production_tracking_number||[]).length" class="text-grey">-</span></div></template>
                <template v-else-if="h.key==='_charge'"><v-chip v-if="item.charge" size="x-small" color="#00897B" variant="tonal" @click="$router.push({name:'view_charge',params:{id:item.charge.id}})"><v-icon size="12" class="mr-1">mdi-link</v-icon>{{ item._charge }}</v-chip><span v-else class="text-grey">-</span></template>
                <template v-else-if="h.key==='total_weight'">{{ main.formatDisplayNumber(item.total_weight) }} Kg</template>
                <template v-else-if="h.key==='total_price'">
                  <div class="d-inline-flex align-center justify-center ga-1">
                    <span>{{ main.formatDisplayNumber(item.total_price) }} {{ main.currency }}</span>
                    <v-tooltip
                      v-if="item._has_price_mismatch && !isColumnVisible('_price_status')"
                      location="top"
                      max-width="360"
                    >
                      <template #activator="{ props: tpTip }">
                        <span
                          v-bind="tpTip"
                          class="lp-price-mismatch-dot cursor-pointer"
                          @click.stop="toggleExpand(item.id)"
                        >
                          <v-icon size="13" color="#F59E0B">mdi-tag-alert-outline</v-icon>
                        </span>
                      </template>
                      <div class="text-caption">
                        <div class="font-weight-bold mb-1">{{ $t('unit_price_mismatch_banner_title') }}</div>
                        <div v-for="(m, mi) in (item._price_mismatch_items || [])" :key="'tp-pm-' + mi">
                          <strong>{{ m.name }}</strong>: {{ $t('pkg_price_entered_label') }} {{ main.formatDisplayNumber(m.entered) }} vs {{ $t('pkg_price_configured_label') }} {{ main.formatDisplayNumber(m.expected) }} · Δ {{ formatSignedPriceDiff(m.diff) }} {{ main.currency }}
                        </div>
                      </div>
                    </v-tooltip>
                  </div>
                </template>
                <template v-else-if="h.key==='actions'">
                  <div class="lp-actions-wrapper">
                    <v-btn
                      icon
                      size="x-small"
                      variant="tonal"
                      color="#00897B"
                      class="lp-act-btn"
                      :title="$t('view')"
                      @click="$router.push({ name: 'view_production', params: { id: item.id } })"
                    >
                      <v-icon size="14">mdi-eye</v-icon>
                    </v-btn>

                    <v-btn
                      v-if="auth.hasPermission('production.edit')"
                      icon
                      size="x-small"
                      variant="tonal"
                      color="warning"
                      class="lp-act-btn"
                      :title="$t('edit')"
                      @click="$router.push({ name: 'edit_production', params: { id: item.id } })"
                    >
                      <v-icon size="14">mdi-pencil</v-icon>
                    </v-btn>

                    <v-btn
                      v-if="auth.hasPermission('supplier_invoices.view') && getProductionInvoiceIds(item, 'supplier').length > 0"
                      icon
                      size="x-small"
                      variant="tonal"
                      color="#E65100"
                      class="lp-act-btn"
                      :title="$t('view_supplier_invoice')"
                      @click.stop="openProductionInvoice('supplier', getProductionInvoiceIds(item, 'supplier'))"
                    >
                      <v-icon size="14">mdi-file-document-check-outline</v-icon>
                    </v-btn>

                    <v-btn
                      v-if="auth.hasPermission('client_invoices.view') && getProductionInvoiceIds(item, 'client').length > 0"
                      icon
                      size="x-small"
                      variant="tonal"
                      color="#00838F"
                      class="lp-act-btn"
                      :title="$t('view_client_invoice')"
                      @click.stop="openProductionInvoice('client', getProductionInvoiceIds(item, 'client'))"
                    >
                      <v-icon size="14">mdi-receipt-text-check-outline</v-icon>
                    </v-btn>

                    <FileContextMenu
                      :sections="getProductionMenuSections(item)"
                      :badge-count="item._open_issues || 0"
                      btn-color="blue-grey"
                    />
                  </div>
                </template>
                <template v-else-if="h.key==='_invoice_state'">
                  <div v-if="item._is_invoiced" class="d-flex flex-wrap align-center justify-center ga-1">
                    <v-tooltip
                      v-if="item.supplier_invoice_id || item.supplier_invoice"
                      :text="$t('sp_invoice_click_to_view')"
                      location="top"
                    >
                      <template #activator="{ props: invTipProps }">
                        <v-chip
                          v-bind="invTipProps"
                          size="x-small"
                          color="#E65100"
                          variant="tonal"
                          class="erp-invoiced-chip erp-invoiced-chip--supplier font-weight-bold fnm-currency-num"
                          @click.stop="openProductionInvoice('supplier', item.supplier_invoice_id || item.supplier_invoice?.id)"
                        >
                          <template #prepend>
                            <span class="erp-invoiced-dot mr-1"></span>
                            <v-icon size="12" class="mr-1">mdi-truck-delivery</v-icon>
                          </template>
                          {{ item._supplier_invoice_state || item._invoice_state }}
                        </v-chip>
                      </template>
                    </v-tooltip>
                    <v-tooltip
                      v-if="item.client_invoice_id || item.client_invoice"
                      :text="$t('sp_invoice_click_to_view')"
                      location="top"
                    >
                      <template #activator="{ props: invTipProps }">
                        <v-chip
                          v-bind="invTipProps"
                          size="x-small"
                          color="#00838F"
                          variant="tonal"
                          class="erp-invoiced-chip erp-invoiced-chip--client font-weight-bold fnm-currency-num"
                          @click.stop="openProductionInvoice('client', item.client_invoice_id || item.client_invoice?.id)"
                        >
                          <template #prepend>
                            <span class="erp-invoiced-dot mr-1"></span>
                            <v-icon size="12" class="mr-1">mdi-account-group</v-icon>
                          </template>
                          {{ item._client_invoice_state || item._invoice_state }}
                        </v-chip>
                      </template>
                    </v-tooltip>
                  </div>
                  <v-chip v-else size="x-small" color="grey" variant="tonal" prepend-icon="mdi-close-circle-outline">{{ $t('not_invoiced') }}</v-chip>
                </template>
                <template v-else-if="h.key==='_qc_status'">
                  <template v-if="catHasQualityControl(item)">
                    <v-tooltip v-if="item._qc_summary && item._qc_summary.count > 0" location="top">
                      <template #activator="{ props: qcTip }">
                        <v-chip
                          v-bind="qcTip"
                          size="x-small"
                          :color="item._qc_summary.badgeColor || '#0E7490'"
                          variant="tonal"
                          :prepend-icon="item._qc_summary.badgeIcon || 'mdi-clipboard-check-outline'"
                          class="font-weight-bold"
                          :class="{ 'cursor-pointer': canViewQc }"
                          @click.stop="canViewQc && openQcDialog(item)"
                        >
                          <span>{{ item._qc_summary.labelKey ? $t(item._qc_summary.labelKey) : item._qc_status }}</span>
                          <span v-if="item._qc_summary.conformity_score != null" class="ml-1 opacity-80">
                            · {{ Math.round(Number(item._qc_summary.conformity_score)) }}%
                          </span>
                          <span v-if="item._qc_summary.count > 1" class="ml-1 font-weight-black">
                            ({{ item._qc_summary.count }})
                          </span>
                        </v-chip>
                      </template>
                      <div class="text-caption">
                        <div class="font-weight-bold">
                          {{ item._qc_summary.latest?.reference_code || $t('quality_control') }}
                          <span v-if="item._qc_summary.count > 1"> · {{ item._qc_summary.count }}</span>
                        </div>
                        <div v-if="item._qc_summary.overall_grade">{{ $t('qc_overall_grade') }}: {{ $t('qc_grade_' + item._qc_summary.overall_grade) }}</div>
                        <div v-if="item._qc_summary.decision">{{ $t('qc_decision') }}: {{ $t('qc_decision_' + item._qc_summary.decision) }}</div>
                        <div v-if="item._qc_summary.approval_status">{{ $t('qc_approval_status') }}: {{ $t('qc_approval_' + item._qc_summary.approval_status) }}</div>
                      </div>
                    </v-tooltip>
                    <v-tooltip v-else-if="canCreateQc" location="top">
                      <template #activator="{ props: qcAddTip }">
                        <v-btn
                          v-bind="qcAddTip"
                          icon
                          size="x-small"
                          variant="tonal"
                          color="#0E7490"
                          @click.stop="openQcDialog(item)"
                        >
                          <v-icon size="14">mdi-clipboard-plus-outline</v-icon>
                        </v-btn>
                      </template>
                      <span>{{ $t('qc_new_inspection') }}</span>
                    </v-tooltip>
                    <span v-else class="text-grey">-</span>
                  </template>
                  <span v-else class="text-grey">-</span>
                </template>
                <template v-else-if="h.key==='_price_status'">
                  <v-tooltip v-if="item._has_price_mismatch" location="top" max-width="380">
                    <template #activator="{ props: pmTip }">
                      <v-chip
                        v-bind="pmTip"
                        size="x-small"
                        color="#F59E0B"
                        variant="tonal"
                        prepend-icon="mdi-tag-alert-outline"
                        class="font-weight-bold cursor-pointer"
                        @click.stop="toggleExpand(item.id)"
                      >
                        <span>{{ $t('pkg_price_mismatch') }}</span>
                        <span v-if="item._price_mismatch_count > 0" class="ml-1 font-weight-black">({{ item._price_mismatch_count }})</span>
                      </v-chip>
                    </template>
                    <div class="text-caption">
                      <div class="font-weight-bold mb-1">{{ $t('unit_price_mismatch_banner_title') }}</div>
                      <div v-for="(m, mi) in (item._price_mismatch_items || [])" :key="'pm-' + mi" class="mb-1">
                        <strong>{{ m.name }}</strong>: {{ $t('pkg_price_entered_label') }} {{ main.formatDisplayNumber(m.entered) }} vs {{ $t('pkg_price_configured_label') }} {{ main.formatDisplayNumber(m.expected) }} · Δ {{ formatSignedPriceDiff(m.diff) }} {{ main.currency }}
                      </div>
                    </div>
                  </v-tooltip>
                  <v-chip
                    v-else-if="item._has_configured_price"
                    size="x-small"
                    color="#10B981"
                    variant="tonal"
                    prepend-icon="mdi-tag-check-outline"
                    class="font-weight-medium"
                  >
                    {{ $t('pkg_price_matches') }}
                  </v-chip>
                  <span v-else class="text-grey">-</span>
                </template>
                <template v-else>{{ item[h.key] || '-' }}</template>
              </td>
            </tr>
            <tr v-if="expanded[item.id]"><td :colspan="headers.length+1" class="pa-0">
              <div class="lp-expand-content">
                <template v-for="meta in [getDetailFilterMeta(item)]" :key="'df-banner-' + item.id">
                  <div
                    v-if="(meta.isFiltered && meta.matchedCount < meta.totalCount) || meta.isFilteredByProcessType"
                    class="lp-detail-filter-banner mb-2"
                  >
                    <div class="lp-detail-filter-banner__left">
                      <v-icon size="16" color="#00897B">mdi-filter-check-outline</v-icon>
                      <span class="lp-detail-filter-banner__count">
                        {{ $t('details_filtered_count', { shown: meta.matchedCount, total: meta.totalCount }) }}
                      </span>
                      <v-chip
                        v-if="meta.isFilteredByProcessType"
                        size="x-small"
                        color="#00897B"
                        variant="outlined"
                        rounded="pill"
                        class="font-weight-medium"
                      >
                        {{ $t('filtered_by_fish_process_type') }}
                      </v-chip>
                      <template v-if="advFilter.fishProcessTypes && advFilter.fishProcessTypes.length">
                        <v-chip
                          v-for="pid in advFilter.fishProcessTypes"
                          :key="'exp-fpt-' + pid"
                          size="x-small"
                          color="#00897B"
                          variant="tonal"
                          rounded="pill"
                          prepend-icon="mdi-cog-outline"
                          class="font-weight-bold"
                        >
                          {{ resolveFishProcessTypeName(pid) }}
                        </v-chip>
                      </template>
                    </div>
                    <div v-if="meta.stats" class="lp-detail-filter-banner__right">
                      <span class="lp-detail-filter-banner__sub-lbl">{{ $t('filtered_subtotal') }}:</span>
                      <v-chip size="x-small" color="#00897B" variant="tonal" rounded="pill" class="font-weight-bold">
                        <v-icon start size="12">mdi-weight-kilogram</v-icon>
                        {{ main.formatDisplayNumber(meta.stats.weight) }} Kg
                      </v-chip>
                      <v-chip size="x-small" color="success" variant="tonal" rounded="pill" class="font-weight-bold">
                        <v-icon start size="12">mdi-cash</v-icon>
                        {{ main.formatDisplayNumber(meta.stats.price) }} {{ main.currency }}
                      </v-chip>
                      <v-chip
                        v-if="meta.stats.secondaryPackagingCost > 0"
                        size="x-small"
                        color="#546E7A"
                        variant="tonal"
                        rounded="pill"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-package-variant-closed</v-icon>
                        {{ main.formatDisplayNumber(meta.stats.secondaryPackagingCost) }} {{ currentCurrency }}
                      </v-chip>
                    </div>
                  </div>
                </template>
                <div v-for="(grp,gi) in groupDetails(item)" :key="gi" class="lp-detail-group mb-2">
                  <div class="lp-detail-group-header"><v-icon size="16" color="#00897B" class="mr-1">mdi-tag</v-icon><b>{{ grp.category?grp.category[`name_${currentLang}`]||grp.category.name:'-' }}</b></div>
                  <table class="lp-detail-table"><thead><tr><th>{{ $t('classification') }}</th><th>{{ $t('product') }}</th><th>{{ $t('product_family') }}</th><th>{{ $t('fish_process_type') }}</th><th>{{ $t('warehouse') }}</th><th>{{ $t('total_weight') }}</th><th>{{ $t('unit_price') }}</th><th>{{ $t('total_price') }}</th><th>{{ $t('package_type') }}</th><th>{{ $t('total_package_count') }}</th></tr></thead>
                  <tbody><tr v-for="(dc, dcIdx) in grp.items" :key="dc.id ?? dcIdx" :class="{ 'lp-detail-row--price-mismatch': dc.price_mismatch }">
                    <td><v-chip size="x-small" color="#00897B" variant="tonal">{{ dc.stockable_type||$t('text') }}</v-chip></td>
                    <td class="font-weight-bold">{{ articleName(dc) }}</td><td>{{ articleFamily(dc) }}</td>
                    <td>
                      <v-chip
                        v-if="articleProcessType(dc)"
                        size="x-small"
                        :color="articleProcessType(dc).color"
                        variant="tonal"
                        prepend-icon="mdi-cog-outline"
                        class="font-weight-medium"
                      >
                        {{ articleProcessType(dc).name }}
                      </v-chip>
                      <span v-else class="text-grey">-</span>
                    </td>
                    <td><span v-if="dc.warehouse">{{ dc.warehouse[`name_${currentLang}`]||dc.warehouse.name }}</span><span v-else>{{ $t('non_stockable') }}</span></td>
                    <td>{{ main.formatDisplayNumber(dc.weight) }}</td>
                    <td>
                      <div class="d-inline-flex align-center justify-center ga-1 flex-wrap">
                        <span class="fnm-currency-num">{{ main.formatDisplayNumber(dc.unit_price) }}</span>
                        <v-tooltip v-if="dc.price_mismatch && dc.expected_unit_price != null" location="top">
                          <template #activator="{ props: dpmTip }">
                            <v-chip
                              v-bind="dpmTip"
                              size="x-small"
                              color="#F59E0B"
                              variant="tonal"
                              prepend-icon="mdi-tag-alert-outline"
                              class="font-weight-bold fnm-currency-num"
                            >
                              vs {{ main.formatDisplayNumber(dc.expected_unit_price) }}
                            </v-chip>
                          </template>
                          <div class="text-caption">
                            <div class="font-weight-bold">{{ $t('pkg_price_mismatch') }}</div>
                            <div>{{ $t('pkg_price_entered_label') }}: {{ main.formatDisplayNumber(dc.unit_price) }} {{ main.currency }}</div>
                            <div>{{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(dc.expected_unit_price) }} {{ main.currency }}</div>
                            <div>{{ $t('pkg_price_diff_label') }}: Δ {{ formatSignedPriceDiff(dc.price_difference) }} {{ main.currency }}</div>
                            <div v-if="dc._price_rule_start" class="opacity-80 mt-1">
                              {{ main.formateDate(dc._price_rule_start) }} → {{ dc._price_rule_end ? main.formateDate(dc._price_rule_end) : $t('ongoing') }}
                            </div>
                          </div>
                        </v-tooltip>
                        <v-tooltip v-else-if="dc.price_rule_is_readonly && dc.expected_unit_price != null" location="top">
                          <template #activator="{ props: lockTip }">
                            <v-icon v-bind="lockTip" size="12" color="#00897B">mdi-lock-outline</v-icon>
                          </template>
                          <span>{{ (dc.price_rule_source === 'guano' || String(dc.stockable_type || '').includes('GuanoType')) ? $t('guano_price_readonly_locked_hint') : $t('fish_price_readonly_locked_hint') }}</span>
                        </v-tooltip>
                      </div>
                    </td>
                    <td>{{ main.formatDisplayNumber(dc.total_price) }}</td>
                    <td>{{ dc.package_type?dc.package_type.name:'N/A' }}</td><td>{{ dc.nbr_box||'-' }}</td>
                  </tr></tbody>
                  <tfoot><tr class="lp-detail-foot"><td colspan="5" class="text-right font-weight-bold">{{ $t('total') }}:</td><td class="font-weight-bold">{{ main.formatDisplayNumber(grp.totalW) }}</td><td></td><td class="font-weight-bold">{{ main.formatDisplayNumber(grp.totalP) }}</td><td colspan="2"></td></tr></tfoot>
                  </table>
                </div>

                <!-- Feature A: Packaging Consumption Summary Block (always visible when detail_production_packages exist) -->
                <div v-if="item.detail_production_packages && item.detail_production_packages.length > 0" class="lp-detail-group lp-pkg-group mt-2">
                  <div class="lp-detail-group-header lp-pkg-group-header d-flex align-center justify-space-between flex-wrap ga-2">
                    <div class="d-flex align-center ga-1 flex-wrap">
                      <v-icon size="16" color="#00897B" class="mr-1">mdi-package-variant-closed</v-icon>
                      <b>{{ $t('detail_package_section_title') }}</b>
                      <v-chip size="x-small" color="#00897B" variant="tonal" class="ml-1 font-weight-bold fnm-currency-num">
                        {{ item.detail_production_packages.length }}
                      </v-chip>
                    </div>
                    <div class="d-flex align-center ga-2 flex-wrap">
                      <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
                        <v-icon start size="12">mdi-cube-outline</v-icon>
                        {{ $t('total_packaging_boxes') }}: {{ main.formatDisplayNumber(getItemTotalPackagingBoxes(item)) }}
                      </v-chip>
                      <v-chip size="x-small" color="#00897B" variant="flat" class="text-white font-weight-bold fnm-currency-num">
                        <v-icon start size="12">mdi-package-variant</v-icon>
                        {{ $t('total_packaging_consumed') }}: {{ main.formatDisplayNumber(getItemTotalPackagingConsumed(item)) }} {{ $t('packaging_units_unit') }}
                      </v-chip>
                      <v-chip
                        v-if="getItemTotalPackagingCost(item) > 0"
                        size="x-small"
                        color="#546E7A"
                        variant="tonal"
                        class="font-weight-bold fnm-currency-num"
                      >
                        <v-icon start size="12">mdi-cash</v-icon>
                        {{ $t('pkg_stats_total_cost') }}: {{ main.formatDisplayNumber(getItemTotalPackagingCost(item)) }} {{ currentCurrency }}
                      </v-chip>
                    </div>
                  </div>
                  <table class="lp-detail-table lp-pkg-detail-table">
                    <thead>
                      <tr>
                        <th class="text-left">{{ $t('packaging_article') }}</th>
                        <th>{{ $t('nbr_box') }}</th>
                        <th>{{ $t('units_per_box') }}</th>
                        <th>{{ $t('packaging_consumed') }}</th>
                        <th>{{ $t('pkg_unit_price') }}</th>
                        <th>{{ $t('total_cost') }}</th>
                        <th>{{ $t('warehouse') }}</th>
                        <th class="text-left">{{ $t('notes') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(pkg, pkgIdx) in item.detail_production_packages" :key="pkg.id ?? ('pkg-' + pkgIdx)">
                        <td class="text-left font-weight-bold">
                          <div class="d-inline-flex align-center flex-wrap ga-1">
                            <span>{{ resolvePackageRowName(pkg) }}</span>
                            <v-chip
                              v-if="resolvePackageRowMeta(pkg)?.type_emballage"
                              size="x-small"
                              color="#00897B"
                              variant="tonal"
                              class="font-weight-medium"
                            >
                              {{ resolvePackageRowMeta(pkg).type_emballage }}
                            </v-chip>
                            <span
                              v-if="Number(resolvePackageRowMeta(pkg)?.size || 0) > 0"
                              class="text-caption text-medium-emphasis"
                            >
                              ({{ resolvePackageRowMeta(pkg).size }} Kg)
                            </span>
                          </div>
                        </td>
                        <td class="fnm-currency-num">{{ main.formatDisplayNumber(pkg.nbr_box || 0) }}</td>
                        <td class="fnm-currency-num">&times; {{ formatMultiplier(pkg.multiplier != null ? pkg.multiplier : 1) }}</td>
                        <td class="font-weight-bold fnm-currency-num lp-pkg-accent">
                          {{ main.formatDisplayNumber(getPkgConsumedQty(pkg)) }} {{ $t('packaging_units_unit') }}
                        </td>
                        <td class="fnm-currency-num">
                          <span v-if="getPkgRowUnitPrice(item, pkg) > 0" class="font-weight-medium">
                            {{ main.formatDisplayNumber(getPkgRowUnitPrice(item, pkg)) }} {{ currentCurrency }}
                          </span>
                          <span v-else class="text-medium-emphasis">-</span>
                        </td>
                        <td class="fnm-currency-num">
                          <v-chip
                            v-if="getPkgRowTotalCost(item, pkg) > 0"
                            size="x-small"
                            color="#546E7A"
                            variant="tonal"
                            class="font-weight-bold fnm-currency-num"
                          >
                            {{ main.formatDisplayNumber(getPkgRowTotalCost(item, pkg)) }} {{ currentCurrency }}
                          </v-chip>
                          <span v-else class="text-medium-emphasis">-</span>
                        </td>
                        <td>
                          <v-chip
                            v-if="resolvePackageWarehouseName(pkg)"
                            size="x-small"
                            color="#a21ee5"
                            variant="tonal"
                            class="font-weight-medium"
                          >
                            <v-icon start size="11">mdi-warehouse</v-icon>
                            {{ resolvePackageWarehouseName(pkg) }}
                          </v-chip>
                          <span v-else class="text-medium-emphasis">-</span>
                        </td>
                        <td class="text-left">
                          <span v-if="pkg.notes" class="text-caption text-medium-emphasis">{{ pkg.notes }}</span>
                          <span v-else class="text-medium-emphasis">-</span>
                        </td>
                      </tr>
                    </tbody>
                    <tfoot>
                      <tr class="lp-detail-foot">
                        <td class="text-right font-weight-bold">{{ $t('total') }}:</td>
                        <td class="font-weight-bold fnm-currency-num">{{ main.formatDisplayNumber(getItemTotalPackagingBoxes(item)) }}</td>
                        <td></td>
                        <td class="font-weight-bold fnm-currency-num lp-pkg-accent">
                          {{ main.formatDisplayNumber(getItemTotalPackagingConsumed(item)) }} {{ $t('packaging_units_unit') }}
                        </td>
                        <td></td>
                        <td class="font-weight-bold fnm-currency-num lp-secpkg-val">
                          <template v-if="getItemTotalPackagingCost(item) > 0">
                            {{ main.formatDisplayNumber(getItemTotalPackagingCost(item)) }} {{ currentCurrency }}
                          </template>
                          <span v-else class="text-medium-emphasis">-</span>
                        </td>
                        <td colspan="2"></td>
                      </tr>
                    </tfoot>
                  </table>
                </div>
              </div>
            </td></tr>
            </template>
            <tr v-if="virtualBottomHeight > 0" class="virtual-spacer-row" :style="{ height: virtualBottomHeight + 'px' }">
              <td :colspan="headers.length + 1" :style="{ height: virtualBottomHeight + 'px', padding: 0, border: 'none' }"></td>
            </tr>
          </template>
        </tbody>
        <tfoot v-if="!loading && colFilteredItems.length > 0" class="lp-tfoot erp-tfoot erp-tfoot--production">
          <tr>
            <td class="lp-td lp-col-pin erp-tfoot-pin erp-tfoot-pin--checkbox text-center" :style="tfootPinStyles['__checkbox']">
              <span class="erp-tfoot-sigma-badge" :title="$t('table_totals_summary')">Σ</span>
            </td>
            <td
              v-for="h in headers"
              :key="'foot-' + h.key"
              :style="tfootPinStyles[h.key]"
              class="lp-td text-center font-weight-bold"
              :class="{'lp-col-pin erp-tfoot-pin': isPinned(h.key) || h.fixed, 'lp-td-actions': h.key === 'actions'}"
            >
              <v-tooltip
                v-if="h.key === 'total_weight'"
                :disabled="!tfootSummary.isDetailFiltered"
                location="top"
              >
                <template #activator="{ props: tipProps }">
                  <div
                    v-bind="tipProps"
                    class="erp-tfoot-metric erp-tfoot-metric--primary"
                    :class="{ 'lp-tfoot-metric--filtered': tfootSummary.isDetailFiltered }"
                  >
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ tfootTotalWeight }}</span>
                    <span class="erp-tfoot-metric__unit">Kg</span>
                  </div>
                </template>
                <span>{{ $t('tfoot_filtered_details_tooltip', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
              </v-tooltip>
              <v-tooltip
                v-else-if="h.key === 'total_price'"
                :disabled="!tfootSummary.isDetailFiltered"
                location="top"
              >
                <template #activator="{ props: tipProps }">
                  <div
                    v-bind="tipProps"
                    class="erp-tfoot-metric erp-tfoot-metric--money"
                    :class="{ 'lp-tfoot-metric--filtered': tfootSummary.isDetailFiltered }"
                  >
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ tfootTotalPrice }}</span>
                    <span class="erp-tfoot-metric__unit">{{ main.currency }}</span>
                  </div>
                </template>
                <span>{{ $t('tfoot_filtered_details_tooltip', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
              </v-tooltip>
              <div
                v-else-if="h.key === tfootSummaryColKey"
                class="lp-tfoot-summary-wrap"
                :class="{ 'lp-tfoot-summary-wrap--filtered': tfootSummary.isDetailFiltered }"
              >
                <div class="erp-tfoot-summary-tag">
                  <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                  <span class="erp-tfoot-summary-tag__count">{{ colFilteredItems.length }}</span>
                </div>
                <v-tooltip v-if="tfootSummary.isDetailFiltered" location="top">
                  <template #activator="{ props: ratioTipProps }">
                    <span v-bind="ratioTipProps" class="lp-tfoot-detail-pill">
                      <v-icon size="10" class="lp-tfoot-detail-pill__ico">mdi-filter-check-outline</v-icon>
                      <span class="lp-tfoot-detail-pill__txt">{{ $t('tfoot_filtered_articles_ratio', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
                    </span>
                  </template>
                  <span>{{ $t('tfoot_filtered_details_tooltip', { shown: tfootSummary.matchedDetailCount, total: tfootSummary.totalDetailCount }) }}</span>
                </v-tooltip>
              </div>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
    </div>
  </v-card-text>
  <!-- TAB: Add Production -->
  <v-card-text v-if="activeTab === 1" class="pa-0">
    <AddProduction />
  </v-card-text>
  <!-- TAB: Packaging Statistics -->
  <v-card-text v-if="hasMountedPkgStats" v-show="activeTab === 2" class="pa-4">
    <ProductionPackagingStatistics />
  </v-card-text>
  <v-dialog v-model="deleteDialog" max-width="450"><v-card class="rounded-xl"><v-card-title class="pa-5 pb-2 d-flex align-center"><v-icon color="error" class="mr-2">mdi-alert-circle-outline</v-icon>{{ $t('confirm_delete') }}</v-card-title><v-card-text class="pa-5 pt-2">{{ deleteBulk?$t('confirm_bulk_delete_message',{count:selected.length}):$t('confirm_delete_production_message') }}</v-card-text><v-card-actions class="pa-5 pt-0"><v-spacer></v-spacer><v-btn color="red-lighten-1" @click="deleteDialog=false" variant="text" rounded>{{ $t('cancel') }}</v-btn><v-btn color="error" variant="flat" rounded @click="execDelete" :loading="deleting">{{ $t('delete') }}</v-btn></v-card-actions></v-card></v-dialog>
</v-card>
<BulkUpdateDialog v-model="showBulkEdit" module="production" :selected-records="selectedProductionRecords" module-color="#00897B" @updated="onBulkUpdated" />
<QualityControlDialog v-model="qcDialogOpen" source-type="production" :source-record="qcTargetProduction" @saved="onQcSaved" @deleted="onQcDeleted" />
<AuditLogDialog v-model="auditLogDialogOpen" auditable-type="Production" :auditable-id="auditLogRecordId" module-color="#00897B" />
<RecordIssueDialog v-model="issueDialogOpen" record-type="Production" :record-id="issueDialogRecordId" module-color="#00897B" @issue-changed="_fetchIssueCounts('Production')" />
<PaymentOrderDialog v-model="paymentOrderDialogOpen" :initial-invoices="paymentOrderInitialInvoices" />

<!-- Summary Snackbar with Countdown Progress Bar (Rule 5 & AddCharge style) -->
<v-snackbar
  v-model="summarySnackbar.show"
  :timeout="8000"
  location="top right"
  color="surface"
  rounded="lg"
  elevation="12"
  min-width="360"
  max-width="430"
  @update:model-value="onSnackbarModelUpdate"
>
  <v-progress-linear :model-value="snackbarProgress" color="#00897B" height="3" class="mb-2" rounded></v-progress-linear>
  <div class="d-flex align-center mb-2">
    <v-icon :color="summarySnackbar.isError ? 'error' : (summarySnackbar.color || 'success')" class="mr-2">
      {{ summarySnackbar.isError || summarySnackbar.color === 'error' ? 'mdi-alert-circle' : (summarySnackbar.color === '#00897B' ? 'mdi-information' : 'mdi-check-circle') }}
    </v-icon>
    <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
  </div>
  <div v-if="summarySnackbar.detail" class="text-caption text-medium-emphasis ms-7 mb-1">
    {{ summarySnackbar.detail }}
  </div>
  <template v-if="summarySnackbar.tracking || summarySnackbar.subtotalHt">
    <v-divider class="mb-2" />
    <div class="d-flex flex-column ga-1 text-body-2">
      <div v-if="summarySnackbar.tracking">
        <v-icon size="14" color="#00897B" class="mr-1">mdi-barcode</v-icon>
        <span class="text-medium-emphasis">{{ $t('invoice_tracking_number') }}:</span>
        <strong>{{ summarySnackbar.tracking }}</strong>
      </div>
      <div v-if="summarySnackbar.partner">
        <v-icon size="14" color="#00897B" class="mr-1">mdi-account</v-icon>
        <span class="text-medium-emphasis">{{ summarySnackbar.partnerLabel || $t('supplier') }}:</span>
        <strong>{{ summarySnackbar.partner }}</strong>
      </div>
      <div v-if="summarySnackbar.weight">
        <v-icon size="14" color="#00897B" class="mr-1">mdi-weight-kilogram</v-icon>
        <span class="text-medium-emphasis">{{ $t('invoice_weight') }}:</span>
        <strong>{{ summarySnackbar.weight }} Kg</strong>
      </div>
      <template v-if="summarySnackbar.tvaRate > 0">
        <div>
          <v-icon size="14" color="#00897B" class="mr-1">mdi-cash</v-icon>
          <span class="text-medium-emphasis">{{ $t('subtotal_ht') }}:</span>
          <strong>{{ summarySnackbar.subtotalHt }} {{ main.currency }}</strong>
        </div>
        <div>
          <v-icon size="14" color="#00897B" class="mr-1">mdi-percent-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('tva_amount') }} ({{ summarySnackbar.tvaRate }}%):</span>
          <strong style="color: #00897B">{{ summarySnackbar.tvaAmount }} {{ main.currency }}</strong>
        </div>
        <div>
          <v-icon size="14" color="success" class="mr-1">mdi-cash-check</v-icon>
          <span class="text-medium-emphasis">{{ $t('total_ttc') }}:</span>
          <strong class="text-success">{{ summarySnackbar.totalTtc }} {{ main.currency }}</strong>
        </div>
      </template>
      <div v-else-if="summarySnackbar.subtotalHt" class="d-flex align-center justify-space-between ga-2">
        <div>
          <v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon>
          <span class="text-medium-emphasis">{{ $t('total_price') }}:</span>
          <strong class="text-success">{{ summarySnackbar.subtotalHt }} {{ main.currency }}</strong>
        </div>
        <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold">{{ $t('ht_equals_net') }}</v-chip>
      </div>
      <div v-if="summarySnackbar.dueDate">
        <v-icon size="14" color="#E65100" class="mr-1">mdi-calendar-clock</v-icon>
        <span class="text-medium-emphasis">{{ $t('due_date') }}:</span>
        <strong style="color: #E65100;">{{ summarySnackbar.dueDate }}</strong>
      </div>
      <div v-if="summarySnackbar.createdSupplierInvoice && canCreatePaymentOrder" class="mt-2">
        <v-btn
          size="x-small"
          color="#E65100"
          variant="flat"
          rounded
          class="text-white font-weight-bold"
          prepend-icon="mdi-bank-transfer-out"
          @click="openPaymentOrderForCreatedInvoice(summarySnackbar.createdSupplierInvoice)"
        >
          {{ $t('create_payment_order') }}
        </v-btn>
      </div>
    </div>
  </template>
  <template #actions>
    <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
  </template>
</v-snackbar>
</template>
<script>
import { defineAsyncComponent } from 'vue';
import script from './script.js';
import virtualTableMixin from '@/utils/virtualTableMixin.js';
import tableConfigMixin from '@/utils/tableConfigMixin.js';
import AddProduction from '../AddProduction/index.vue';
import QualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';
import AuditLogDialog from '@/components/shared/AuditLogDialog.vue';
import RecordIssueDialog from '@/components/shared/RecordIssueDialog.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import PaymentOrderDialog from '@/components/SupplierInvoice/PaymentOrder/PaymentOrderDialog.vue';
import BulkUpdateDialog from '@/components/common/BulkUpdateDialog.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import { useAuth } from '@/stores/Auth';
import { QC_ACCENT } from '@/utils/qcEvaluation';

const ProductionPackagingStatistics = defineAsyncComponent(
  () => import('../ProductionPackagingStatistics/index.vue')
);

const PRODUCTION_ROUTES = ['production_list', 'production_packaging_statistics'];

const productionTabMixin = createSegmentedTabMixin({
  routeNames: PRODUCTION_ROUTES,
  prop: 'activeTab',
  defaultTab: 0,
  toQuery: (val) => (val === 1 ? 'add' : (val === 2 ? 'packaging_statistics' : null)),
  fromQuery: (q, vm) => {
    if (q === 'packaging_statistics') return 2;
    if (q === 'add') return 1;
    if (q === 'list') return 0;
    if (vm?.$route?.name === 'production_packaging_statistics') return 2;
    return 0;
  },
  isAllowed: (val) => {
    const auth = useAuth();
    if (val === 1) return auth.hasPermission('production.create');
    if (val === 2) return auth.hasPermission('production.view');
    return true;
  },
  targetRouteName: (val, vm, currentRoute) => {
    if (val === 2) return 'production_packaging_statistics';
    if (currentRoute?.name === 'production_packaging_statistics') return 'production_list';
    return currentRoute?.name || 'production_list';
  },
  onTabSynced: (val, vm) => {
    if (val === 2) {
      vm.hasMountedPkgStats = true;
    }
    if (val === 0 || val === 2) {
      vm.$nextTick(() => window.dispatchEvent(new Event('resize')));
    }
  },
});

export default {
  ...script,
  mixins: [virtualTableMixin, tableConfigMixin, productionTabMixin],
  components:{...script.components,AddProduction,ProductionPackagingStatistics,QualityControlDialog,AuditLogDialog,RecordIssueDialog,SegmentedPillToggle,TableColumnFilter,TableColumnManager,PaymentOrderDialog,BulkUpdateDialog},
  data(){
    return {
      ...script.data.call(this),
      activeTab: 0,
      hasMountedPkgStats: Boolean(
        this.$route?.name === 'production_packaging_statistics' ||
        this.$route?.query?.tab === 'packaging_statistics'
      ),
      statsActiveTab: (typeof localStorage !== 'undefined' && localStorage.getItem('jupiter_stats_section_tab')) || 'all',
      secPackDisplayMode: (typeof localStorage !== 'undefined' && localStorage.getItem('jupiter_sec_pack_display_mode')) || 'both',
      qcDialogOpen: false,
      qcTargetProduction: null,
      auditLogDialogOpen: false,
      auditLogRecordId: 0,
      issueDialogOpen: false,
      issueDialogRecordId: 0,
    };
  },
  computed:{
    ...script.computed,
    auth(){return useAuth()},
    productionTabs() {
      const tabs = [
        { value: 0, label: this.$t('list_production'), icon: 'mdi-view-list-outline' },
      ];
      if (this.auth.hasPermission('production.create')) {
        tabs.push({ value: 1, label: this.$t('add_production'), icon: 'mdi-sticker-plus-outline' });
      }
      if (this.auth.hasPermission('production.view')) {
        tabs.push({ value: 2, label: this.$t('production_packaging_statistics'), icon: 'mdi-chart-box-outline' });
      }
      return tabs;
    },
    defaultColWidths() {
      return {
        ...tableConfigMixin.computed.defaultColWidths.call(this),
        _qc_status: 130,
        _price_status: 132,
      };
    },
    statsSectionItems() {
      return [
        { value: 'all', label: this.$t('all'), icon: 'mdi-view-grid-outline' },
        { value: 'categories', label: this.$t('categories'), icon: 'mdi-shape-outline' },
        { value: 'flow', label: this.$t('flow'), icon: 'mdi-swap-horizontal' },
        { value: 'packaging', label: this.$t('packaging'), icon: 'mdi-package-variant-closed' }
      ];
    },
    statsSummaryChipText() {
      if (this.statsActiveTab === 'categories') {
        return `${this.categoryStats?.length || 0} ${this.$t('categories')}`;
      }
      if (this.statsActiveTab === 'packaging') {
        return `${this.main.formatDisplayNumber(this.secondaryPackagingStats?.total_cost || 0)} ${this.main.currency}`;
      }
      if (this.statsActiveTab === 'flow') {
        return `${this.main.formatDisplayNumber(this.totalFreshReception || 0)} Kg`;
      }
      return `${this.main.formatDisplayNumber(this.totalWeight || 0)} Kg`;
    },
    secPackModeItems() {
      return [
        { value: 'price', label: this.$t('price'), icon: 'mdi-cash' },
        { value: 'measure', label: this.$t('measure'), icon: 'mdi-ruler' },
        { value: 'both', label: this.$t('both'), icon: 'mdi-view-parallel-outline' }
      ];
    },
    packagingConsumptionItems() {
      const stats = this.secondaryPackagingStats;
      if (!stats) return [];
      const raw = Array.isArray(stats.items)
        ? stats.items
        : (Array.isArray(stats.components) ? stats.components : []);
      return raw.filter(c => c && (Number(c.qte || 0) > 0 || Number(c.total_cost || 0) > 0));
    }
  },
  methods:{
    ...script.methods,
    resolvePackageRowMeta(pkg) {
      if (!pkg) return null;
      if (pkg.package_type && typeof pkg.package_type === 'object') return pkg.package_type;
      if (pkg.package_type_id != null) {
        return (this.packageTypes || []).find(p => Number(p.id) === Number(pkg.package_type_id)) || null;
      }
      return null;
    },
    resolvePackageRowName(pkg) {
      const pt = this.resolvePackageRowMeta(pkg);
      if (pt) {
        return pt[`name_${this.currentLang}`] || pt.name || pt.name_fr || pt.name_en || pt.name_es || `#${pt.id}`;
      }
      return pkg?.package_type_id ? `#${pkg.package_type_id}` : '-';
    },
    resolvePackageWarehouseName(pkg) {
      if (!pkg) return '';
      const wh = pkg.warehouse && typeof pkg.warehouse === 'object'
        ? pkg.warehouse
        : (pkg.warehouse_id != null
          ? (this.allWarehouses || []).find(w => Number(w.id) === Number(pkg.warehouse_id)) || null
          : null);
      if (!wh) return '';
      return wh[`name_${this.currentLang}`] || wh.name || '';
    },
    formatMultiplier(val) {
      const num = Number(val);
      if (!Number.isFinite(num)) return '1,00';
      return new Intl.NumberFormat('fr-FR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 4,
      }).format(num);
    },
    getPkgConsumedQty(pkg) {
      if (!pkg) return 0;
      if (pkg.consumed_quantity !== undefined && pkg.consumed_quantity !== null) {
        return Number(pkg.consumed_quantity) || 0;
      }
      const boxes = Number(pkg.nbr_box || 0);
      const mult = pkg.multiplier !== undefined && pkg.multiplier !== null ? Number(pkg.multiplier) : 1;
      return Math.round(boxes * mult * 100) / 100;
    },
    getItemTotalPackagingBoxes(item) {
      const rows = Array.isArray(item?.detail_production_packages) ? item.detail_production_packages : [];
      return Math.round(rows.reduce((sum, pkg) => sum + (Number(pkg?.nbr_box) || 0), 0) * 100) / 100;
    },
    getItemTotalPackagingConsumed(item) {
      const rows = Array.isArray(item?.detail_production_packages) ? item.detail_production_packages : [];
      if (item?.total_packaging_consumed !== undefined && item?.total_packaging_consumed !== null && Number(item.total_packaging_consumed) > 0) {
        return Number(item.total_packaging_consumed);
      }
      return Math.round(rows.reduce((sum, pkg) => sum + this.getPkgConsumedQty(pkg), 0) * 100) / 100;
    },
    getPackagingIcon() {
      return 'mdi-package-variant-closed';
    },
    setStatsSectionTab(tab) {
      this.statsActiveTab = tab;
      if (typeof localStorage !== 'undefined') {
        localStorage.setItem('jupiter_stats_section_tab', tab);
      }
    },
    setSecPackMode(mode) {
      this.secPackDisplayMode = mode;
      if (typeof localStorage !== 'undefined') {
        localStorage.setItem('jupiter_sec_pack_display_mode', mode);
      }
    },
    openQcDialog(item) {
      if (!item || !this.catHasQualityControl(item)) return;
      if (!this.auth.hasPermission('quality_control.view') && !this.auth.hasPermission('quality_control.create')) return;
      this.qcTargetProduction = item;
      this.qcDialogOpen = true;
    },
    onQcSaved(qc) {
      const targetId = Number(qc?.production_id || this.qcTargetProduction?.id || 0);
      if (!targetId) return;
      if (qc && typeof qc === 'object') {
        const res = this._applyQcUpdateToList(targetId, 'updated', qc);
        if (res?.patched) this._syncWorkerAfterPatch();
      }
      this._fetchAndPatchSingleProduction(targetId, 'updated', true);
    },
    onQcDeleted(qcId) {
      const targetId = Number(this.qcTargetProduction?.id || 0);
      if (!targetId && !qcId) return;
      const res = this._applyQcUpdateToList(targetId, 'deleted', null, qcId);
      if (res?.patched) this._syncWorkerAfterPatch();
      if (targetId) this._fetchAndPatchSingleProduction(targetId, 'updated', true);
    },
    openAuditLog(id){this.auditLogRecordId=id;this.auditLogDialogOpen=true},
    openIssueDialog(id){this.issueDialogRecordId=id;this.issueDialogOpen=true},
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.main.add_snackbar({ show: true, message: this.$t('copy_success'), color: 'success' });
        }).catch(() => {
          this.main.add_snackbar({ show: true, message: String(text), color: '#00897B' });
        });
      } else {
        this.main.add_snackbar({ show: true, message: String(text), color: '#00897B' });
      }
    },
    getProductionMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions (Top horizontal card in FileContextMenu)
      const commonItems = [
        {
          title: this.$t('view'),
          icon: 'mdi-eye-outline',
          color: '#00897B',
          action: () => this.$router.push({ name: 'view_production', params: { id: item.id } })
        }
      ];

      if (typeof this.exportTableToExcel === 'function') {
        commonItems.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`production_${item.id}`, [item])
        });
      }

      const refText = item.reference || (item.production_tracking_number && item.production_tracking_number.length ? item.production_tracking_number.join(', ') : null) || item.id;
      if (refText) {
        commonItems.push({
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(refText)
        });
      }

      if (this.auth.hasPermission('production.edit')) {
        commonItems.push({
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: 'warning',
          action: () => this.$router.push({ name: 'edit_production', params: { id: item.id } })
        });
      }

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Workflows & Quality
      const workflowItems = [];
      if (item.charge_id) {
        workflowItems.push({
          title: this.$t('view_charge'),
          icon: 'mdi-truck-outline',
          color: '#42A5F5',
          action: () => this.$router.push({ name: 'view_charge', params: { id: item.charge_id } })
        });
      }
      if (this.catHasQualityControl(item) && this.auth.hasPermission('quality_control.view')) {
        workflowItems.push({
          title: this.$t('qc_inspection'),
          icon: 'mdi-clipboard-check-outline',
          color: QC_ACCENT,
          shortcut: 'Alt + Q',
          action: () => this.openQcDialog(item)
        });
      }
      if (workflowItems.length > 0) {
        sections.push({
          key: 'workflows',
          subheader: this.$t('workflows_quality'),
          items: workflowItems
        });
      }

      // 3. Tracking & Audit
      const trackingItems = [
        {
          title: this.$t('audit_log'),
          icon: 'mdi-history',
          color: 'blue-grey',
          shortcut: 'Alt + A',
          action: () => this.openAuditLog(item.id)
        },
        {
          title: this.$t('record_issues'),
          icon: 'mdi-flag-outline',
          color: (item._open_issues || 0) > 0 ? 'error' : 'blue-grey',
          badge: (item._open_issues || 0) > 0 ? item._open_issues : null,
          badgeColor: 'error',
          action: () => this.openIssueDialog(item.id)
        }
      ];

      sections.push({
        key: 'tracking',
        subheader: this.$t('tracking_auditing'),
        items: trackingItems
      });

      // 4. Danger Zone
      if (this.auth.hasPermission('production.delete')) {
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
              action: () => this.confirmDelete(item.id)
            }
          ]
        });
      }

      return sections;
    }
  },
  watch:{
    ...script.watch,
    statsActiveTab(v) {
      if (typeof localStorage !== 'undefined') {
        localStorage.setItem('jupiter_stats_section_tab', v);
      }
    },
    secPackDisplayMode(v) {
      if (typeof localStorage !== 'undefined') {
        localStorage.setItem('jupiter_sec_pack_display_mode', v);
      }
    },
    activeTab(v) {
      if (v === 2) {
        this.hasMountedPkgStats = true;
      }
      if (v === 0 || v === 2) {
        this.$nextTick(() => window.dispatchEvent(new Event('resize')));
      }
    },
    showInvoice(v){if(v&&this.uninvoicedSelectedProductions.length){this.fetchNextTracking(this.invForm.type_invoice||'local')}}
  },
  mounted(){script.mounted.call(this);if(this.loadTableConfig)this.loadTableConfig()},
  beforeUnmount(){if(script.beforeUnmount)script.beforeUnmount.call(this)},
};
</script>
<style scoped>
.virtual-spacer-row, .virtual-spacer-row td {
  padding: 0 !important;
  margin: 0 !important;
  border: none !important;
  line-height: 0 !important;
  font-size: 0 !important;
  background: transparent !important;
  pointer-events: none;
}
.lp-table-loader {
  position: sticky;
  top: 0;
  z-index: 6;
}
.lp-card{border-radius:20px!important;font-family:'Inter',sans-serif}
.lp-tab-toolbar{background:rgba(var(--v-theme-surface),.95);border:1px solid rgba(0,137,123,.2)!important;box-shadow:0 2px 8px rgba(0,105,92,.04)}
.lp-segmented-toggle{background:rgba(var(--v-theme-on-surface),.02)}
.lp-hero{background:linear-gradient(135deg,rgb(0, 105, 92) 0%,rgb(0, 137, 123) 40%,rgb(38, 166, 154) 100%);border-radius:inherit;border-bottom-left-radius:0;border-bottom-right-radius:0;min-height:100px}
.lp-hero-inner{position:relative;z-index:1;padding:22px 26px;color:#fff;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
.lp-hero-title{font-size:19px;font-weight:800}
.lp-hero-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.lp-hero-kpi{display:flex;flex-direction:column;align-items:flex-start;padding:6px 14px;background:rgba(255,255,255,.14);backdrop-filter:blur(8px);border-radius:12px;border:1px solid rgba(255,255,255,.2);min-width:90px}
.lp-kpi-val{font-size:14px;font-weight:800;line-height:1.2;color:#ffffff}
.lp-kpi-lbl{font-size:10px;text-transform:uppercase;letter-spacing:.5px;opacity:.85;color:#e0f2f1}
.lp-filter-btn{font-weight:600;letter-spacing:.3px}
.adv-panel{border:1.5px solid rgba(0,137,123,.15);background:rgba(0,137,123,.03)}
.lp-table-wrap{
  overflow:auto;
  max-height:calc(100vh - 300px);
  border-radius:12px;
  border:1px solid rgba(var(--v-border-color),.12);
  scrollbar-width:thin!important;
  scrollbar-color:rgba(0,0,0,.12) transparent!important;
}
.lp-table-wrap:hover{scrollbar-color:rgba(0,0,0,.32) transparent!important}
.lp-table-wrap::-webkit-scrollbar{width:4px!important;height:4px!important}
.lp-table-wrap::-webkit-scrollbar-button{display:none!important;width:0!important;height:0!important}
.lp-table-wrap::-webkit-scrollbar-track{background:transparent!important;margin:2px 0!important}
.lp-table-wrap::-webkit-scrollbar-corner{background:transparent!important}
.lp-table-wrap::-webkit-scrollbar-thumb{background:rgba(0,0,0,.12)!important;border-radius:999px!important;transition:background .2s ease!important}
.lp-table-wrap:hover::-webkit-scrollbar-thumb,.lp-table-wrap::-webkit-scrollbar-thumb:hover{background:rgba(0,0,0,.32)!important}
.lp-table-wrap::-webkit-scrollbar-thumb:active{background:rgba(0,0,0,.55)!important}

:deep(.v-theme--dark) .lp-table-wrap,
.v-theme--dark .lp-table-wrap{scrollbar-color:rgba(255,255,255,.12) transparent!important}
:deep(.v-theme--dark) .lp-table-wrap:hover,
.v-theme--dark .lp-table-wrap:hover{scrollbar-color:rgba(255,255,255,.32) transparent!important}
:deep(.v-theme--dark) .lp-table-wrap::-webkit-scrollbar-thumb,
.v-theme--dark .lp-table-wrap::-webkit-scrollbar-thumb{background:rgba(255,255,255,.12)!important}
:deep(.v-theme--dark) .lp-table-wrap:hover::-webkit-scrollbar-thumb,
:deep(.v-theme--dark) .lp-table-wrap::-webkit-scrollbar-thumb:hover,
.v-theme--dark .lp-table-wrap:hover::-webkit-scrollbar-thumb,
.v-theme--dark .lp-table-wrap::-webkit-scrollbar-thumb:hover{background:rgba(255,255,255,.32)!important}
:deep(.v-theme--dark) .lp-table-wrap::-webkit-scrollbar-thumb:active,
.v-theme--dark .lp-table-wrap::-webkit-scrollbar-thumb:active{background:rgba(255,255,255,.55)!important}
.lp-table{width:100%;border-collapse:separate;border-spacing:0;font-size:13px;table-layout:fixed}
.lp-thead{position:sticky;top:0;z-index:4;background:rgb(var(--v-theme-surface))}
.lp-thead th{position:sticky;top:0}
.lp-th{position:sticky;top:0;padding:8px 8px;text-align:center;white-space:nowrap;border-bottom:2px solid rgba(var(--v-border-color),.12);background:rgb(var(--v-theme-surface));transition:background .15s;overflow:hidden;box-sizing:border-box}
.lp-th-actions{text-align:center!important;overflow:visible!important;width:184px!important;min-width:184px!important;max-width:184px!important}
.lp-td{padding:8px 10px;text-align:center;border-bottom:1px solid rgba(var(--v-border-color),.06);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;box-sizing:border-box}
.lp-td-actions{overflow:visible!important;text-overflow:clip!important;padding:4px 6px!important;white-space:nowrap!important;width:184px!important;min-width:184px!important;max-width:184px!important}
.lp-actions-wrapper{display:inline-flex;align-items:center;justify-content:center;gap:4px;white-space:nowrap;flex-wrap:nowrap}
.lp-actions-wrapper .v-btn{flex-shrink:0!important;width:28px!important;height:28px!important;min-width:28px!important;min-height:28px!important}
.lp-col-resizer{position:absolute;top:0;right:0;width:6px;height:100%;cursor:col-resize;user-select:none;z-index:6;background:transparent;transition:background .15s}
.lp-col-resizer:hover,.lp-col-resizer-active{background:#00897B!important;width:3px!important}
.lp-th-pin-btn{opacity:.65;transition:opacity .15s}.lp-th-pin-btn:hover{opacity:1}
.lp-active-sorts-strip{font-family:'Inter',sans-serif}
.lp-col-pin:not(.erp-tfoot-pin){position:sticky!important;z-index:2!important;background-color:#ffffff!important}
.lp-th-pin{position:sticky!important;top:0!important;z-index:6!important;background-color:#f8fafc!important}
:deep(.v-theme--dark) .lp-col-pin:not(.erp-tfoot-pin),
:deep(.v-theme--dark) .lp-th-pin,
.v-theme--dark .lp-col-pin:not(.erp-tfoot-pin),
.v-theme--dark .lp-th-pin {
  background-color: #1e293b !important;
  color: #f1f5f9 !important;
}
.lp-row:hover{background:rgba(0,137,123,.04)}.lp-row-expanded{background:rgba(0,137,123,.06)}
.lp-expand-content{padding:12px 24px;background:rgba(var(--v-border-color),.03)}
.lp-td-expand{padding:4px 2px!important;overflow:visible!important}
.lp-expand-btn-wrap{position:relative;display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px}
.lp-expand-filter-dot{position:absolute;top:1px;right:1px;width:7px;height:7px;border-radius:50%;background:#00897B;border:1.5px solid rgb(var(--v-theme-surface));box-shadow:0 0 0 1.5px rgba(0,137,123,.28);pointer-events:none}
.lp-detail-filter-banner{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px 12px;padding:7px 12px;border-radius:10px;background:rgba(0,137,123,.08);border:1px solid rgba(0,137,123,.24);font-size:12px}
.lp-detail-filter-banner__left,.lp-detail-filter-banner__right{display:flex;align-items:center;flex-wrap:wrap;gap:6px}
.lp-detail-filter-banner__count{font-weight:700;color:#00695C}
.lp-detail-filter-banner__sub-lbl{font-size:11px;font-weight:600;opacity:.78}
:deep(.v-theme--dark) .lp-detail-filter-banner,.v-theme--dark .lp-detail-filter-banner{background:rgba(0,137,123,.14);border-color:rgba(0,137,123,.34)}
:deep(.v-theme--dark) .lp-detail-filter-banner__count,.v-theme--dark .lp-detail-filter-banner__count{color:#80CBC4}
.lp-tfoot-summary-wrap{display:inline-flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;max-width:100%}
.lp-tfoot-summary-wrap--filtered .erp-tfoot-summary-tag{padding:1px 7px}
.lp-tfoot-detail-pill{display:inline-flex;align-items:center;gap:3px;max-width:100%;padding:1px 6px;border-radius:9999px;font-size:9.5px;font-weight:700;line-height:1.15;letter-spacing:.15px;font-variant-numeric:tabular-nums;background:rgba(0,137,123,.14);border:1px solid rgba(0,137,123,.36);color:#00695C;cursor:help;overflow:hidden}
.lp-tfoot-detail-pill__ico{flex-shrink:0}
.lp-tfoot-detail-pill__txt{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.lp-tfoot-metric--filtered{cursor:help}
:deep(.v-theme--dark) .lp-tfoot-detail-pill,.v-theme--dark .lp-tfoot-detail-pill{background:rgba(0,137,123,.24);border-color:rgba(38,166,154,.45);color:#80CBC4}
.lp-detail-group{border:1px solid rgba(var(--v-border-color),.12);border-radius:10px;overflow-x:auto}
.lp-detail-group-header{padding:8px 14px;background:rgba(0,137,123,.06);font-size:13px}
.lp-pkg-group{border-color:rgba(0,137,123,.28)}
.lp-pkg-group-header{background:rgba(0,137,123,.09)}
.lp-pkg-accent{color:#00897B}
:deep(.v-theme--dark) .lp-pkg-group,.v-theme--dark .lp-pkg-group{border-color:rgba(38,166,154,.36)}
:deep(.v-theme--dark) .lp-pkg-group-header,.v-theme--dark .lp-pkg-group-header{background:rgba(0,137,123,.18)}
:deep(.v-theme--dark) .lp-pkg-accent,.v-theme--dark .lp-pkg-accent{color:#4DB6AC}
.lp-cat-cell-wrap{max-width:100%;overflow:hidden}
.lp-cat-chip{min-width:0;max-width:100%}
.lp-row-pkg-badge{display:inline-flex;align-items:center;gap:3px;flex-shrink:0;height:18px;padding:0 5px;border-radius:999px;font-size:10.5px;font-weight:700;line-height:1;background:rgba(0,137,123,.14);border:1px solid rgba(0,137,123,.32);color:#00695C;cursor:pointer;transition:background .15s ease,transform .15s ease}
.lp-row-pkg-badge:hover{background:rgba(0,137,123,.24);transform:translateY(-1px)}
:deep(.v-theme--dark) .lp-row-pkg-badge,.v-theme--dark .lp-row-pkg-badge{background:rgba(0,137,123,.24);border-color:rgba(38,166,154,.44);color:#80CBC4}
.density-dense .lp-row-pkg-badge{height:16px;padding:0 4px;font-size:9.5px}
.lp-detail-table{width:100%;border-collapse:collapse;font-size:12px}
.lp-detail-table th{padding:6px 10px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;opacity:.6;text-align:center;border-bottom:1px solid rgba(var(--v-border-color),.1)}
.lp-detail-table td{padding:6px 10px;text-align:center;border-bottom:1px solid rgba(var(--v-border-color),.05)}
.lp-detail-row--price-mismatch{background:rgba(245,158,11,.08)!important;box-shadow:inset 3px 0 0 #F59E0B}
:deep(.v-theme--dark) .lp-detail-row--price-mismatch,.v-theme--dark .lp-detail-row--price-mismatch{background:rgba(245,158,11,.15)!important}
.lp-price-mismatch-dot{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:9999px;background:rgba(245,158,11,.14);border:1px solid rgba(245,158,11,.36)}
.lp-detail-foot td{padding:8px 10px;background:rgba(0,137,123,.04);border-top:1px solid rgba(0,137,123,.15)}
.lp-panel-card{border:1.5px solid rgba(0,137,123,.12);border-radius:14px;padding:12px;background:rgba(var(--v-theme-surface),1)}
.lp-panel-header{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;opacity:.7;margin-bottom:8px;display:flex;align-items:center}
/* Tiny Y-Scrollbar matching NavigationDrawer */
.lp-stats-panel {
  max-height: 400px;
  overflow-y: auto;
  scrollbar-width: thin !important;
  scrollbar-color: rgba(0, 0, 0, 0.12) transparent !important;

  &:hover {
    scrollbar-color: rgba(0, 0, 0, 0.32) transparent !important;
  }
}

.lp-stats-panel::-webkit-scrollbar {
  width: 4px !important;
  height: 4px !important;
}

.lp-stats-panel::-webkit-scrollbar-button {
  display: none !important;
  width: 0 !important;
  height: 0 !important;
}

.lp-stats-panel::-webkit-scrollbar-track {
  background: transparent !important;
  margin: 2px 0 !important;
}

.lp-stats-panel::-webkit-scrollbar-corner {
  background: transparent !important;
}

.lp-stats-panel::-webkit-scrollbar-thumb {
  background: rgba(0, 0, 0, 0.12) !important;
  border-radius: 999px !important;
  transition: background 0.2s ease !important;
}

.lp-stats-panel:hover::-webkit-scrollbar-thumb,
.lp-stats-panel::-webkit-scrollbar-thumb:hover {
  background: rgba(0, 0, 0, 0.32) !important;
}

.lp-stats-panel::-webkit-scrollbar-thumb:active {
  background: rgba(0, 0, 0, 0.55) !important;
}

:deep(.v-theme--dark) .lp-stats-panel,
.v-theme--dark .lp-stats-panel {
  scrollbar-color: rgba(255, 255, 255, 0.12) transparent !important;

  &:hover {
    scrollbar-color: rgba(255, 255, 255, 0.32) transparent !important;
  }

  &::-webkit-scrollbar-thumb {
    background: rgba(255, 255, 255, 0.12) !important;
  }

  &:hover::-webkit-scrollbar-thumb,
  &::-webkit-scrollbar-thumb:hover {
    background: rgba(255, 255, 255, 0.32) !important;
  }

  &::-webkit-scrollbar-thumb:active {
    background: rgba(255, 255, 255, 0.55) !important;
  }
}
.lp-stat-item{padding:8px 10px;border-radius:10px;background:rgba(0,137,123,.03);border:1px solid rgba(0,137,123,.06)}
.lp-date-presets-wrapper{width:100%;overflow-x:auto;scrollbar-width:none}
:deep(.mdi-pallet:before),.mdi-pallet:before{content:"\F184E"}
:deep(.v-theme--dark) .text-blue-grey-darken-3,
.v-theme--dark .text-blue-grey-darken-3 {
  color: #B0BEC5 !important;
}
.lp-secpkg-val {
  color: #37474F;
}
:deep(.v-theme--dark) .lp-secpkg-val,
.v-theme--dark .lp-secpkg-val {
  color: #CFD8DC;
}

/* Fullscreen Expanded Workspace Mode */
.lp-fullscreen-mode {
  position: fixed !important;
  top: var(--v-layout-top, 64px) !important;
  left: var(--v-layout-left, 64px) !important;
  right: 0 !important;
  bottom: 0 !important;
  width: auto !important;
  height: auto !important;
  z-index: 1000 !important;
  background: rgb(var(--v-theme-surface)) !important;
  display: flex !important;
  flex-direction: column !important;
  padding: 12px 16px !important;
  box-sizing: border-box !important;
  overflow: hidden !important;
  border-radius: 0 !important;
  box-shadow: none !important;
  transition: left var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1));
}
.app-drawer-rail .lp-fullscreen-mode {
  transition-duration: var(--nav-drawer-close-ms, 300ms);
}
@media (prefers-reduced-motion: reduce) {
  .lp-fullscreen-mode,
  .app-drawer-rail .lp-fullscreen-mode {
    transition: left 240ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
}
.app-drawer-mobile .lp-fullscreen-mode,
.app-drawer-mobile.app-drawer-rail .lp-fullscreen-mode {
  left: 0 !important;
  transition: none !important;
}
@media (max-width: 959.98px) {
  .lp-fullscreen-mode,
  .app-drawer-rail .lp-fullscreen-mode {
    left: 0 !important;
    transition: none !important;
  }
}
.lp-fullscreen-mode .lp-toolbar,
.lp-fullscreen-mode .lp-active-sorts-strip {
  flex-shrink: 0;
}
.lp-fullscreen-mode .lp-table-wrap {
  flex: 1 1 0% !important;
  min-height: 0 !important;
  height: 100% !important;
  max-height: none !important;
  overflow: auto !important;
}

/* Density Controls */
.density-comfortable tbody .lp-td {
  padding: 12px 10px !important;
  font-size: 13px !important;
}
.density-comfortable .lp-th {
  padding: 10px 8px !important;
}
.density-compact tbody .lp-td {
  padding: 6px 8px !important;
  font-size: 12px !important;
}
.density-compact .lp-th {
  padding: 8px 8px !important;
}
.density-dense tbody .lp-td {
  padding: 3px 5px !important;
  font-size: 11px !important;
}
.density-dense .lp-th {
  padding: 5px 4px !important;
}
.density-dense .v-chip {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 5px !important;
}
.density-dense .lp-actions-wrapper .v-btn {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}
.lp-th-checkbox,
.lp-td-checkbox,
.density-comfortable .lp-th-checkbox,
.density-comfortable .lp-td-checkbox,
.density-compact .lp-th-checkbox,
.density-compact .lp-td-checkbox,
.density-dense .lp-th-checkbox,
.density-dense .lp-td-checkbox {
  padding: 0 !important;
  text-align: left !important;
  overflow: visible !important;
}
</style>

