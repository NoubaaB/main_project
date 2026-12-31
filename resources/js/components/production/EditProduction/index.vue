<template>
  <v-form ref="form" @submit.prevent="updateProduction">
    <v-row>
      <!-- LEFT PANEL -->
      <v-col cols="12" md="5">
        <v-card class="edit-prod-card ma-auto" elevation="0">
          <!-- Hero Header -->
          <div class="ep-hero">
            <div class="ep-hero-inner">
              <div class="d-flex align-center ga-4">
                <div class="ep-hero-icon">
                  <v-icon size="28" color="white">mdi-pencil-circle-outline</v-icon>
                </div>
                <div>
                  <div class="ep-hero-title">{{ $t("production_edit_interface") }} #{{ $route.params.id }}</div>
                  <div class="text-white text-caption" style="opacity:.7">{{ $t('edit_production_desc') }}</div>
                </div>
              </div>
            </div>
          </div>

          <v-card-text v-if="loading">
            <!-- (1) Necessary Information Divider Skeleton -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
                <div class="px-2 d-flex flex-column align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  <div class="skel-bone" style="width: 128px; height: 12px;"></div>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
              </v-col>
            </v-row>

            <!-- Category Autocomplete + Note Button Skeleton -->
            <v-row class="align-center">
              <v-col>
                <div class="skel-bone skel-pill d-block" style="width: 100%; height: 40px;"></div>
              </v-col>
              <v-col cols="2" class="py-2 pl-0 d-flex justify-center">
                <div class="skel-bone skel-circle" style="width: 44px; height: 44px;"></div>
              </v-col>
            </v-row>

            <!-- Calendar (~280px) Skeleton -->
            <v-row>
              <v-col>
                <div class="ep-cal-skel">
                  <div class="d-flex align-center justify-space-between mb-3">
                    <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                    <div class="skel-bone" style="width: 118px; height: 14px;"></div>
                    <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  </div>
                  <div class="ep-cal-skel-grid mb-2">
                    <div v-for="d in 7" :key="'ep-wd-' + d" class="skel-bone" style="width: 22px; height: 10px;"></div>
                  </div>
                  <div class="ep-cal-skel-grid ep-cal-skel-days">
                    <div v-for="day in 35" :key="'ep-day-' + day" class="skel-bone skel-circle" style="width: 26px; height: 26px;"></div>
                  </div>
                </div>
              </v-col>
            </v-row>

            <!-- (2) Additional Information Divider + Expand Button Skeleton -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
                <div class="px-2 d-flex flex-column align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  <div class="skel-bone" style="width: 136px; height: 12px;"></div>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
              </v-col>
            </v-row>
            <v-row>
              <v-col>
                <div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div>
              </v-col>
            </v-row>

            <!-- (3) Summary Divider + Summary Bar Skeleton -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
                <div class="px-2 d-flex flex-column align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  <div class="skel-bone" style="width: 72px; height: 12px;"></div>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
              </v-col>
            </v-row>
            <div class="prod-summary-bar mt-2">
              <div class="summary-category">
                <div class="skel-bone skel-pill d-block mb-2" style="width: 96px; height: 22px;"></div>
                <div class="d-flex align-center flex-wrap ga-3">
                  <div class="skel-bone" style="width: 112px; height: 14px;"></div>
                  <div class="skel-bone" style="width: 124px; height: 14px;"></div>
                </div>
              </div>
              <v-divider class="my-1"></v-divider>
              <div class="summary-global">
                <div class="skel-bone skel-pill d-block mb-2" style="width: 92px; height: 22px;"></div>
                <div class="d-flex align-center flex-wrap ga-4">
                  <div class="skel-bone" style="width: 118px; height: 15px;"></div>
                  <div class="skel-bone" style="width: 126px; height: 15px;"></div>
                </div>
              </div>
            </div>

            <!-- Save / Back Action Buttons Skeleton -->
            <v-row class="mt-3">
              <v-col cols="6"><div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div></v-col>
              <v-col cols="6"><div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div></v-col>
            </v-row>
          </v-card-text>

          <v-card-text v-else-if="prodStore.production">
            <!-- (1) Necessary Information -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
                <div class="px-2 d-block text-center">
                  <v-row class="pa-0"><v-col class="pa-0"><v-icon class="text-prod">mdi-numeric-1-circle-outline</v-icon></v-col></v-row>
                  <v-row class="pa-0"><v-col class="pa-0"><span>{{ $t("necessary_information") }}</span></v-col></v-row>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
              </v-col>
            </v-row>

            <v-row class="text-center">
              <v-col>
                <v-autocomplete v-model="prodStore.production.production_category_id" :items="catOptions" :label="$t('production_category')" chips density="compact" variant="outlined" rounded color="#00897B" class="text-prod" hide-details>
                  <template #chip="{ item }"><v-chip color="#00897B" variant="tonal">{{ item.title }}</v-chip></template>
                </v-autocomplete>
              </v-col>
              <v-col cols="2" class="py-2 pl-0">
                <v-btn variant="tonal" color="#00897B" icon="mdi-notebook-plus-outline" @click="descriptionDialog = true"></v-btn>
              </v-col>
            </v-row>

            <v-row v-if="selectedCategory?.enable_production_type" class="text-center">
              <v-col>
                <v-autocomplete
                  v-model="prodStore.production.production_type"
                  :items="productionTypeOptions"
                  :label="$t('production_type')"
                  chips
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#00897B"
                  class="text-prod"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-domain"
                >
                  <template #chip="{ item }">
                    <v-chip color="#00897B" variant="tonal" class="font-weight-medium">{{ item.title }}</v-chip>
                  </template>
                </v-autocomplete>
              </v-col>
            </v-row>

            <v-row class="text-center"><v-col>
              <DatePicker :is-dark="main.is_dark" expanded :max-date="new Date()" v-model="dateModel" :locale="main.lang?.short || 'en'" mode="date" color="teal" />
            </v-col></v-row>

            <!-- (2) Additional Information -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
                <div class="px-2 d-block text-center">
                  <v-row class="pa-0"><v-col class="pa-0"><v-icon class="text-prod">mdi-numeric-2-circle-outline</v-icon></v-col></v-row>
                  <v-row class="pa-0"><v-col class="pa-0"><span>{{ $t("additional_information") }}</span></v-col></v-row>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
              </v-col>
            </v-row>

            <v-row><v-col>
              <v-btn block rounded variant="tonal" color="#00897B" @click="showAdditional = !showAdditional" :prepend-icon="showAdditional ? 'mdi-chevron-up' : 'mdi-chevron-down'">{{ $t('expand') }}</v-btn>
            </v-col></v-row>

            <v-expand-transition>
              <div v-show="showAdditional && selectedCategory">
                <Production ref="productionForm" />
              </div>
            </v-expand-transition>

            <!-- (3) Summary -->
            <v-row v-if="prodStore.production && (prodStore.production.details.length > 0 || (selectedCategory?.enable_detail_package && (prodStore.production.package_details?.length || 0) > 0))">
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
                <div class="px-2 d-block text-center">
                  <v-row class="pa-0"><v-col class="pa-0"><v-icon class="text-prod">mdi-numeric-3-circle-outline</v-icon></v-col></v-row>
                  <v-row class="pa-0"><v-col class="pa-0"><span>{{ $t("summary") }}</span></v-col></v-row>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#00897B"></v-divider></div>
              </v-col>
            </v-row>
            <div v-if="prodStore.production && (prodStore.production.details.length > 0 || (selectedCategory?.enable_detail_package && (prodStore.production.package_details?.length || 0) > 0))" class="prod-summary-bar">
              <div v-for="(cat, idx) in categorySummary" :key="cat.id" class="summary-category">
                <v-chip size="small" :color="categoryColors[idx % categoryColors.length]" variant="tonal" class="mb-1 font-weight-bold">{{ cat.name }}</v-chip>
                <div class="d-flex align-center ga-3">
                  <div class="summary-item"><v-icon size="16" :color="categoryColors[idx % categoryColors.length]" class="mr-1">mdi-weight-kilogram</v-icon><span class="summary-label">{{ $t('weight') }}:</span><span class="summary-value" :style="{ color: categoryColors[idx % categoryColors.length] }">{{ main.formatDisplayNumber(cat.totalWeight) }} Kg</span></div>
                  <div class="summary-item"><v-icon size="16" :color="categoryColors[idx % categoryColors.length]" class="mr-1">mdi-cash</v-icon><span class="summary-label">{{ $t('total_price') }}:</span><span class="summary-value" :style="{ color: categoryColors[idx % categoryColors.length] }">{{ main.formatDisplayNumber(cat.totalPrice) }} {{ main.currency }}</span></div>
                </div>
              </div>
              <v-divider v-if="categorySummary.length > 0" class="my-2"></v-divider>
              <div class="summary-global">
                <v-chip size="small" color="#00897B" variant="elevated" class="mb-1 font-weight-bold text-white">{{ $t('global_total') }}</v-chip>
                <div class="d-flex align-center flex-wrap ga-4">
                  <div class="summary-item"><v-icon size="18" color="#00897B" class="mr-1">mdi-weight-kilogram</v-icon><span class="summary-label">{{ $t('total_weight') }}:</span><span class="summary-value text-prod">{{ main.formatDisplayNumber(prodStore.production.total_weight) }} Kg</span></div>
                  <div class="summary-item"><v-icon size="18" color="success" class="mr-1">mdi-cash</v-icon><span class="summary-label">{{ $t('total_price') }}:</span><span class="summary-value text-success">{{ main.formatDisplayNumber(prodStore.production.total_price) }} {{ main.currency }}</span></div>
                </div>
                <div
                  v-if="selectedCategory?.enable_detail_package"
                  class="d-flex align-center justify-space-between flex-wrap ga-2 mt-2 pt-2 border-t"
                >
                  <div class="d-flex align-center flex-wrap ga-2">
                    <div class="summary-item">
                      <v-icon size="16" color="#00897B" class="mr-1">mdi-package-variant-closed</v-icon>
                      <span class="summary-label">{{ $t('packaging_consumption') }}:</span>
                    </div>
                  </div>
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
                      {{ main.formatDisplayNumber(totalPackagingBoxes) }} {{ $t('boxes') }}
                    </v-chip>
                    <v-chip size="x-small" color="#00897B" variant="flat" class="font-weight-bold text-white fnm-currency-num">
                      {{ main.formatDisplayNumber(totalPackagingConsumed) }} {{ $t('packaging_units_unit') }}
                    </v-chip>
                    <v-chip
                      v-if="hasManualPackages"
                      size="x-small"
                      color="#546E7A"
                      variant="tonal"
                      class="font-weight-bold fnm-currency-num"
                    >
                      <v-icon start size="11">mdi-cash</v-icon>
                      {{ $t('pkg_estimated_cost') }}: {{ main.formatDisplayNumber(estimatedPackagingCost) }} {{ main.currency }}
                    </v-chip>
                  </div>
                </div>
              </div>
            </div>

            <v-row class="mt-3">
              <v-col cols="6"><v-btn block rounded variant="flat" color="#00897B" :loading="submitting" @click="updateProduction" prepend-icon="mdi-check-circle">{{ $t('save') }}</v-btn></v-col>
              <v-col cols="6"><v-btn block rounded variant="outlined" color="grey" @click="$router.push({ name: 'production_list' })" prepend-icon="mdi-arrow-left">{{ $t('back') }}</v-btn></v-col>
            </v-row>
          </v-card-text>
        </v-card>
      </v-col>

      <v-divider vertical></v-divider>

      <!-- RIGHT PANEL -->
      <v-col cols="12" md="7">
        <!-- Detail Panel Skeleton (mirrors DetailProductions) -->
        <div v-if="loading" class="d-flex flex-column ga-4">
          <!-- Quick Category Switch Bar Skeleton -->
          <div class="ep-skel-quick-bar pa-3 rounded-xl d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center flex-wrap ga-2">
              <div class="skel-bone" style="width: 68px; height: 13px;"></div>
              <div class="skel-bone skel-pill" style="width: 108px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 124px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 96px; height: 26px;"></div>
            </div>
            <div class="skel-bone rounded-lg" style="width: 112px; height: 26px;"></div>
          </div>

          <!-- Detail Section Card Skeleton -->
          <v-card class="rounded-xl elevation-0" border>
            <!-- Section Header -->
            <div class="pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
              <div class="d-flex align-center flex-wrap ga-2">
                <div class="skel-bone" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                <div class="skel-bone" style="width: 148px; height: 15px;"></div>
                <div class="skel-bone" style="width: 24px; height: 12px;"></div>
                <div class="skel-bone skel-pill" style="width: 160px; height: 22px;"></div>
              </div>
              <div class="skel-bone skel-circle" style="width: 28px; height: 28px;"></div>
            </div>

            <v-card-text class="pa-4">
              <!-- Entry Form Container Skeleton -->
              <div class="ep-skel-entry-box pa-3 rounded-lg mb-4">
                <div class="d-flex align-center ga-2 mb-3">
                  <div class="skel-bone skel-circle" style="width: 14px; height: 14px;"></div>
                  <div class="skel-bone" style="width: 96px; height: 12px;"></div>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="6" v-for="f in 6" :key="'ep-det-f-' + f">
                    <div class="skel-bone skel-pill d-block" style="width: 100%; height: 40px;"></div>
                  </v-col>
                </v-row>
                <div class="mt-3">
                  <div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div>
                </div>
              </div>

              <!-- Detail Items Table Skeleton -->
              <div class="border rounded-lg overflow-hidden">
                <div class="ep-skel-tbl-head d-flex align-center justify-space-between ga-3 pa-3 border-b">
                  <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 4px; flex-shrink: 0;"></div>
                  <div class="skel-bone" style="width: 24%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 14%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 12%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 14%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 14%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 52px; height: 11px;"></div>
                </div>
                <div
                  v-for="r in 5"
                  :key="'ep-det-r-' + r"
                  class="d-flex align-center justify-space-between ga-3 pa-3"
                  :class="{ 'border-b': r < 5 }"
                >
                  <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 4px; flex-shrink: 0;"></div>
                  <div class="skel-bone" style="width: 24%; height: 13px;"></div>
                  <div class="skel-bone skel-pill" style="width: 14%; height: 22px;"></div>
                  <div class="skel-bone" style="width: 12%; height: 13px;"></div>
                  <div class="skel-bone" style="width: 14%; height: 13px;"></div>
                  <div class="skel-bone skel-pill" style="width: 14%; height: 22px;"></div>
                  <div class="d-flex align-center ga-1" style="width: 52px; justify-content: flex-end;">
                    <div class="skel-bone skel-circle" style="width: 22px; height: 22px;"></div>
                    <div class="skel-bone skel-circle" style="width: 22px; height: 22px;"></div>
                  </div>
                </div>
              </div>
            </v-card-text>
          </v-card>
        </div>
        <template v-else-if="prodStore.production?.production_category_id">
          <DetailProductions />
          <DetailProductionPackages
            v-if="selectedCategory?.enable_detail_package"
            class="mt-4"
          />
        </template>
      </v-col>
    </v-row>

    <!-- Summary Snackbar -->
    <v-snackbar v-model="summarySnackbar.show" :timeout="8000" location="top right" color="surface" rounded="lg" elevation="12" min-width="360" max-width="420" @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }">
      <v-progress-linear :model-value="snackbarProgress" color="#00897B" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-2">
        <v-icon color="success" class="mr-2">mdi-check-circle</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ $t('production_updated_successfully') }}</span>
      </div>
      <v-divider class="mb-2"></v-divider>
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.category"><v-icon size="14" color="#00897B" class="mr-1">mdi-tag</v-icon><span class="text-medium-emphasis">{{ $t('production_category') }}:</span> <strong>{{ summarySnackbar.category }}</strong></div>
        <div v-if="summarySnackbar.date"><v-icon size="14" color="#00897B" class="mr-1">mdi-calendar</v-icon><span class="text-medium-emphasis">{{ $t('date') }}:</span> <strong>{{ summarySnackbar.date }}</strong></div>
        <div v-if="summarySnackbar.trackingNumbers"><v-icon size="14" color="#00897B" class="mr-1">mdi-barcode</v-icon><span class="text-medium-emphasis">{{ $t('production_tracking_number') }}:</span> <strong>{{ summarySnackbar.trackingNumbers }}</strong></div>
        <div v-if="summarySnackbar.supplier"><v-icon size="14" color="#00897B" class="mr-1">mdi-account</v-icon><span class="text-medium-emphasis">{{ $t('supplier') }}:</span> <strong>{{ summarySnackbar.supplier }}</strong></div>
        <v-divider class="my-1"></v-divider>
        <div class="d-flex ga-4 flex-wrap">
          <div><v-icon size="14" color="#00897B" class="mr-1">mdi-weight-kilogram</v-icon><span class="text-medium-emphasis">{{ $t('total_weight') }}:</span> <strong class="text-prod">{{ summarySnackbar.totalWeight }} Kg</strong></div>
          <div><v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('total_price') }}:</span> <strong class="text-success">{{ summarySnackbar.totalPrice }} {{ main.currency }}</strong></div>
          <div v-if="summarySnackbar.totalPackagingConsumedNum > 0"><v-icon size="14" color="#00897B" class="mr-1">mdi-package-variant-closed</v-icon><span class="text-medium-emphasis">{{ $t('total_packaging_consumed') }}:</span> <strong class="text-prod">{{ summarySnackbar.totalPackagingConsumed }} {{ $t('packaging_units_unit') }}</strong></div>
          <div v-if="summarySnackbar.totalSecPkgCostNum > 0"><v-icon size="14" color="#546E7A" class="mr-1">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('packaging_consumption') }}:</span> <strong>{{ summarySnackbar.totalSecPkgCost }} {{ main.currency }}</strong></div>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
      </template>
    </v-snackbar>

    <!-- Description Dialog -->
    <v-dialog v-model="descriptionDialog" max-width="600" persistent>
      <v-card class="rounded-xl">
        <v-card-title class="d-flex align-center pa-4">
          <v-icon color="#00897B" class="mr-2">mdi-notebook-edit-outline</v-icon>
          <span>{{ $t('description') }}</span>
          <v-spacer></v-spacer>
          <v-chip size="small" :color="descriptionLength > 1000 ? 'error' : '#00897B'" variant="tonal">{{ descriptionLength }} / 1000</v-chip>
        </v-card-title>
        <v-divider></v-divider>
        <v-card-text class="pa-4">
          <v-textarea v-model="prodStore.production.description" :label="$t('description')" :counter="1000" :maxlength="1000" rows="6" variant="outlined" rounded color="#00897B" class="text-prod" auto-grow></v-textarea>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer></v-spacer>
          <v-btn variant="tonal" color="#00897B" rounded @click="descriptionDialog = false" prepend-icon="mdi-check">{{ $t('done') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-form>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt.js';
import { useProduction } from '@/stores/Production';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useDetailProductionCategory } from '@/stores/DetailProductionCategory';
import { useNotification } from '@/stores/Notification';
import { v4 as uuidv4 } from 'uuid';
import Production from '../AddProduction/Production.vue';
import DetailProductions from '../AddProduction/DetailProductions.vue';
import DetailProductionPackages from '../AddProduction/DetailProductionPackages.vue';

export default {
  name: 'EditProduction',
  components: { Production, DetailProductions, DetailProductionPackages },
  data() { return { loading: true, submitting: false, showAdditional: true, descriptionDialog: false, categoryColors: ['#00897B', '#26A69A', '#00ACC1', '#43A047', '#7CB342', '#3949AB', '#FB8C00', '#8E24AA'], summarySnackbar: { show: false, totalPackagingConsumed: '', totalPackagingConsumedNum: 0, totalSecPkgCost: '', totalSecPkgCostNum: 0 }, snackbarProgress: 100, snackbarTimer: null }; },
  computed: {
    prodStore() { return useProduction(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    lang() { return this.main.lang?.code || 'en'; },
    catOptions() { return useProductionCategory().list.map(c => ({ title: c[`name_${this.lang}`] || c.name || `#${c.id}`, value: c.id })); },
    productionTypeOptions() {
      return [
        { title: this.$t('intern') || 'Internal', value: 'intern' },
        { title: this.$t('extern') || 'External', value: 'extern' },
        { title: this.$t('standard') || 'Standard', value: 'standard' },
        { title: this.$t('sous_traitance') || 'Subcontracting', value: 'sous_traitance' },
        { title: this.$t('guano') || 'Guano', value: 'guano' },
      ];
    },
    selectedCategory() { return useProductionCategory().list.find(c => c.id === this.prodStore.production?.production_category_id); },
    descriptionLength() { return (this.prodStore.production?.description || '').length; },
    dateModel: {
      get() { if (!this.prodStore.production?.date) return null; return new Date(this.prodStore.production.date + 'T00:00:00'); },
      set(val) {
        if (!this.prodStore.production) return;
        if (val instanceof Date) { const y = val.getFullYear(); const m = String(val.getMonth() + 1).padStart(2, '0'); const d = String(val.getDate()).padStart(2, '0'); this.prodStore.production.date = `${y}-${m}-${d}`; }
        else { this.prodStore.production.date = val; }
      }
    },
    categorySummary() {
      const details = this.prodStore.production?.details || [];
      if (!details.length) return [];
      const detailCats = useDetailProductionCategory().list;
      const map = {};
      details.forEach(d => {
        const catId = d.detail_production_category_id;
        if (!map[catId]) {
          const cat = detailCats.find(c => c.id === catId);
          map[catId] = { id: catId, name: cat ? (cat[`name_${this.lang}`] || cat.name_fr || cat.name_en || `#${catId}`) : `#${catId}`, totalWeight: 0, totalPrice: 0 };
        }
        map[catId].totalWeight += parseFloat(d.weight) || 0;
        map[catId].totalPrice += parseFloat(d.total_price) || 0;
      });
      return Object.values(map);
    },
    totalPackagingBoxes() {
      const pkgs = this.prodStore.production?.package_details || [];
      return Math.round(pkgs.reduce((s, r) => s + (Number(r.nbr_box) || 0), 0) * 100) / 100;
    },
    totalPackagingConsumed() {
      const pkgs = this.prodStore.production?.package_details || [];
      if (pkgs.length > 0) {
        return Math.round(pkgs.reduce((s, r) => {
          const mult = Number(r.multiplier ?? 1);
          const validMult = Number.isFinite(mult) && mult > 0 ? mult : 1;
          return s + (Number(r.nbr_box) || 0) * validMult;
        }, 0) * 100) / 100;
      }
      return Number(this.prodStore.production?.total_packaging_consumed || 0);
    },
    hasManualPackages() {
      return Boolean(
        this.selectedCategory?.enable_detail_package
        && Array.isArray(this.prodStore.production?.package_details)
        && this.prodStore.production.package_details.length > 0
      );
    },
    estimatedPackagingCost() {
      return Number(this.prodStore.getEstimatedPackagingCost || 0);
    },
  },
  mounted() { this.fetchAndLoad(); },
  beforeUnmount() {
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    async fetchAndLoad() {
      this.loading = true;
      this.prodStore.set_estimated_packaging_cost?.(0);
      try {
        const res = await axios.get(`/api/productions/${this.$route.params.id}`);
        const prod = res.data.production;
        this.prodStore.production = {
          id: prod.id,
          date: prod.date?.substring(0, 10),
          production_category_id: prod.production_category_id,
          reception_tracking_number: prod.reception_tracking_number || [],
          production_tracking_number: prod.production_tracking_number || [],
          tracking_onp_numbers: prod.tracking_onp_numbers || [],
          production_type: prod.production_type,
          charge_id: prod.charge_id,
          supplier_id: prod.supplier_id || null,
          client_id: prod.client_id || null,
          fishery_id: prod.fishery_id || null,
          ship_id: prod.ship_id || null,
          origin_id: prod.origin_id || null,
          truck_ids: prod.truck_ids || [],
          description: prod.description || '',
          details: (prod.detail_productions || []).map(d => ({
            _uid: uuidv4(),
            detail_production_category_id: d.detail_production_category_id,
            article_description: d.article_description,
            stockable_type: d.stockable_type,
            stockable_id: d.stockable_id,
            weight: d.weight,
            unit_price: d.unit_price,
            total_price: d.total_price,
            weight_invoice: d.weight_invoice,
            package_type_id: d.package_type_id,
            nbr_box: d.nbr_box,
            warehouse_id: d.warehouse_id,
            warehouse_operation: d.warehouse_operation,
            truck_id: d.truck_id,
            selected_balance_id: d.selected_balance_id ?? null,
            entry_bon: d.entry_bon ?? null,
          })),
          package_details: (prod.detail_production_packages || []).map(pkg => {
            const nbrBox = Number(pkg.nbr_box || 0);
            const multiplier = Number(pkg.multiplier ?? 1) || 1;
            const consumed = pkg.consumed_quantity != null
              ? Number(pkg.consumed_quantity)
              : Math.round(nbrBox * multiplier * 100) / 100;
            return {
              _uid: uuidv4(),
              id: pkg.id,
              package_type_id: Number(pkg.package_type_id),
              nbr_box: nbrBox,
              multiplier,
              consumed_quantity: consumed,
              warehouse_id: pkg.warehouse_id ? Number(pkg.warehouse_id) : null,
              notes: pkg.notes || null,
            };
          }),
          total_packaging_consumed: prod.total_packaging_consumed != null
            ? Number(prod.total_packaging_consumed)
            : Math.round((prod.detail_production_packages || []).reduce((s, pkg) => {
                const c = pkg.consumed_quantity != null
                  ? Number(pkg.consumed_quantity)
                  : (Number(pkg.nbr_box || 0) * (Number(pkg.multiplier ?? 1) || 1));
                return s + (Number.isFinite(c) ? c : 0);
              }, 0) * 100) / 100,
          total_secondary_packaging_cost: (prod.detail_production_packages || []).length > 0
            ? Number(prod.total_secondary_packaging_cost || 0)
            : 0,
          secondary_packaging_mode: (prod.detail_production_packages || []).length > 0
            || prod.secondary_packaging_mode === 'manual'
            ? 'manual'
            : 'none',
          secondary_packaging_breakdown: typeof prod.secondary_packaging_breakdown === 'string'
            ? (() => { try { return JSON.parse(prod.secondary_packaging_breakdown); } catch (e) { return null; } })()
            : (prod.secondary_packaging_breakdown || null),
          total_price: prod.total_price,
          total_weight: prod.total_weight,
        };
        this.showAdditional = true;
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    buildSnapshot() {
      const p = this.prodStore.production;
      const cat = useProductionCategory().list.find(c => c.id === p?.production_category_id);
      const supplierName = p?.supplier_id ? (this.auth.supplier.list.find(s => s.id === p.supplier_id)?.name || '') : '';
      const pkgConsumed = this.selectedCategory?.enable_detail_package ? this.totalPackagingConsumed : 0;
      return {
        category: cat ? (cat[`name_${this.lang}`] || cat.name || `#${cat.id}`) : '',
        date: p?.date || '',
        trackingNumbers: (p?.production_tracking_number || []).join(', '),
        supplier: supplierName,
        totalWeight: this.main.formatDisplayNumber(p?.total_weight || 0),
        totalPrice: this.main.formatDisplayNumber(p?.total_price || 0),
        totalPackagingConsumed: this.main.formatDisplayNumber(pkgConsumed),
        totalPackagingConsumedNum: pkgConsumed,
        totalSecPkgCost: this.main.formatDisplayNumber(this.hasManualPackages ? (this.estimatedPackagingCost || p?.total_secondary_packaging_cost || 0) : 0),
        totalSecPkgCostNum: Number(this.hasManualPackages ? (this.estimatedPackagingCost || p?.total_secondary_packaging_cost || 0) : 0),
      };
    },
    showSnackbarFromSnapshot(snap) {
      clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, ...snap };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 1.25;
        if (this.snackbarProgress <= 0) { clearInterval(this.snackbarTimer); }
      }, 100);
    },
    async updateProduction() {
      this.submitting = true;
      try {
        const snapshot = this.buildSnapshot();
        const p = JSON.parse(JSON.stringify(this.prodStore.production));
        p.details = p.details.map(d => { const { _uid, ...rest } = d; return rest; });
        p.package_details = this.selectedCategory?.enable_detail_package
          ? (p.package_details || []).map(pkg => ({
              package_type_id: Number(pkg.package_type_id),
              nbr_box: Number(pkg.nbr_box),
              multiplier: Number(pkg.multiplier ?? 1) || 1,
              warehouse_id: pkg.warehouse_id ? Number(pkg.warehouse_id) : null,
              notes: pkg.notes || null,
            }))
          : [];
        const id = p.id;
        delete p.id;
        delete p.secondary_packaging_mode;
        delete p.secondary_packaging_breakdown;
        delete p.total_secondary_packaging_cost;
        const res = await axios.put(`/api/productions/${id}`, p);
        const updatedProd = res.data?.production || res.data?.data || null;
        if (updatedProd) {
          if (typeof updatedProd.secondary_packaging_breakdown === 'string') {
            try { updatedProd.secondary_packaging_breakdown = JSON.parse(updatedProd.secondary_packaging_breakdown); } catch (e) { /* keep */ }
          }
          this.prodStore.apply_server_secondary_packaging?.(updatedProd);
          const secCostNum = Number(updatedProd.total_secondary_packaging_cost || updatedProd.secondary_packaging_breakdown?.total_cost || 0);
          snapshot.totalSecPkgCostNum = secCostNum;
          snapshot.totalSecPkgCost = this.main.formatDisplayNumber(secCostNum);
          if (updatedProd.total_packaging_consumed != null) {
            snapshot.totalPackagingConsumedNum = Number(updatedProd.total_packaging_consumed);
            snapshot.totalPackagingConsumed = this.main.formatDisplayNumber(snapshot.totalPackagingConsumedNum);
          }
        }
        if (updatedProd?.id) {
          mitt.emit('model-changed', {
            model: 'Production',
            action: 'updated',
            record_id: Number(updatedProd.id),
            record_data: updatedProd,
            _local: true,
          });
        }
        this.prodStore.add_production(null);
        this.prodStore.clearDraft();
        sessionStorage.removeItem('detail_productions_draft');
        this.showSnackbarFromSnapshot(snapshot);
        try {
          const notifyFields = [
            { label: this.$t('production_category'), value: snapshot.category, icon: 'mdi-tag' },
            { label: this.$t('date'), value: snapshot.date, icon: 'mdi-calendar' },
            { label: this.$t('total_weight'), value: snapshot.totalWeight + ' Kg', icon: 'mdi-weight-kilogram' },
            { label: this.$t('total_price'), value: snapshot.totalPrice + ' ' + this.main.currency, icon: 'mdi-cash' },
          ];
          if (snapshot.totalPackagingConsumedNum > 0) {
            notifyFields.push({
              label: this.$t('total_packaging_consumed'),
              value: `${snapshot.totalPackagingConsumed} ${this.$t('packaging_units_unit')}`,
              icon: 'mdi-package-variant-closed',
            });
          }
          useNotification().notifyUpdate({
            type: 'production',
            icon: 'mdi-factory',
            color: '#00897B',
            fields: notifyFields,
          });
        } catch (e) { /* ignore */ }
        this.main.add_snackbar({ show: true, message: this.$t('production_updated_successfully'), color: 'success' });
        this.$router.push({ name: 'production_list' });
      } catch (err) {
        this.main.add_snackbar({
          show: true,
          message: err.response?.data?.message || this.$t('production_update_failed'),
          color: 'error'
        });
      }
      this.submitting = false;
    },
  },
};
</script>

<style scoped>
.prod-summary-bar { display: flex; flex-direction: column; gap: 12px; padding: 18px 22px; background: linear-gradient(135deg, rgba(0,137,123,.04) 0%, rgba(76,175,80,.04) 100%); border-radius: 16px; border: 1.5px dashed rgba(0,137,123,.2); }
.summary-category { padding: 8px 12px; border-radius: 10px; background: rgba(var(--v-theme-on-surface), .03); }
.summary-global { padding: 10px 12px; border-radius: 12px; background: rgba(0,137,123,.06); }
.summary-item { display: flex; align-items: center; gap: 4px; }
.summary-label { font-size: 13px; font-weight: 600; color: rgba(var(--v-theme-on-surface), .6); }
.summary-value { font-size: 15px; font-weight: 800; }
.edit-prod-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.ep-hero { background: linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 90px; }
.ep-hero-inner { position: relative; z-index: 1; padding: 20px 24px; color: #fff; }
.ep-hero-icon { width: 48px; height: 48px; border-radius: 12px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.ep-hero-title { font-size: 18px; font-weight: 800; letter-spacing: .3px; }
.text-prod { color: #00897B !important; }
.linked-charge-card { border-color: rgba(66,165,245,.25) !important; background: rgba(66,165,245,.02); }
.cursor-pointer { cursor: pointer; }
.lc-detail-table { width: 100%; border-collapse: collapse; font-size: 11px; }
.lc-detail-table th { padding: 5px 8px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; opacity: .6; text-align: center; border-bottom: 1px solid rgba(66,165,245,.15); }
.lc-detail-table td { padding: 5px 8px; text-align: center; border-bottom: 1px solid rgba(var(--v-border-color),.06); }
.ep-cal-skel {
  min-height: 280px;
  border-radius: 14px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.015);
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.ep-cal-skel-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 6px;
  justify-items: center;
  align-items: center;
}
.ep-cal-skel-days {
  row-gap: 9px;
}
.ep-skel-quick-bar {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-surface), 0.72);
}
.ep-skel-entry-box {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}
.ep-skel-tbl-head {
  background: rgba(var(--v-theme-on-surface), 0.03);
}
</style>
