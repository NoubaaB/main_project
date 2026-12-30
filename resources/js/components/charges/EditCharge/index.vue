<template>
  <v-form ref="form" @submit.prevent="updateCharge">
    <v-row>
      <!-- LEFT PANEL -->
      <v-col cols="12" md="5">
        <v-card class="edit-charge-card ma-auto" elevation="0">
          <!-- Hero Header -->
          <div class="ec-hero">
            <div class="ec-hero-inner">
              <div class="d-flex align-center ga-4">
                <div class="ec-hero-icon">
                  <v-icon size="28" color="white">mdi-pencil-circle-outline</v-icon>
                </div>
                <div>
                  <div class="ec-hero-title">{{ $t("charge_edit_interface") }} #{{ $route.params.id }}</div>
                  <div class="text-white text-caption" style="opacity:.7">{{ $t('edit_charge_desc') }}</div>
                </div>
              </div>
            </div>
          </div>

          <v-card-text v-if="loading">
            <!-- (1) Necessary Information Divider Skeleton -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
                <div class="px-2 d-flex flex-column align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  <div class="skel-bone" style="width: 128px; height: 12px;"></div>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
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
                <div class="ec-cal-skel">
                  <div class="d-flex align-center justify-space-between mb-3">
                    <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                    <div class="skel-bone" style="width: 118px; height: 14px;"></div>
                    <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  </div>
                  <div class="ec-cal-skel-grid mb-2">
                    <div v-for="d in 7" :key="'ec-wd-' + d" class="skel-bone" style="width: 22px; height: 10px;"></div>
                  </div>
                  <div class="ec-cal-skel-grid ec-cal-skel-days">
                    <div v-for="day in 35" :key="'ec-day-' + day" class="skel-bone skel-circle" style="width: 26px; height: 26px;"></div>
                  </div>
                </div>
              </v-col>
            </v-row>

            <!-- (2) Additional Information Divider + Expand Button Skeleton -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
                <div class="px-2 d-flex flex-column align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  <div class="skel-bone" style="width: 136px; height: 12px;"></div>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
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
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
                <div class="px-2 d-flex flex-column align-center ga-1">
                  <div class="skel-bone skel-circle" style="width: 24px; height: 24px;"></div>
                  <div class="skel-bone" style="width: 72px; height: 12px;"></div>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
              </v-col>
            </v-row>
            <div class="charge-summary-bar mt-2">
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
                  <div class="skel-bone" style="width: 116px; height: 15px;"></div>
                  <div class="skel-bone" style="width: 118px; height: 15px;"></div>
                  <div class="skel-bone" style="width: 124px; height: 15px;"></div>
                </div>
              </div>
            </div>

            <!-- Save / Back Action Buttons Skeleton -->
            <v-row class="mt-3">
              <v-col cols="6"><div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div></v-col>
              <v-col cols="6"><div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div></v-col>
            </v-row>
          </v-card-text>

          <v-card-text v-else-if="chargeStore.charge">
            <!-- (1) Necessary Information -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
                <div class="px-2 d-block text-center">
                  <v-row class="pa-0"><v-col class="pa-0"><v-icon class="text-charge">mdi-numeric-1-circle-outline</v-icon></v-col></v-row>
                  <v-row class="pa-0"><v-col class="pa-0"><span>{{ $t("necessary_information") }}</span></v-col></v-row>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
              </v-col>
            </v-row>

            <v-row class="text-center">
              <v-col>
                <v-autocomplete v-model="chargeStore.charge.charge_category_id" :items="chargeCategoryOptions" :label="$t('charge_category')" chips density="compact" variant="outlined" rounded color="#42A5F5" class="text-charge" hide-details>
                  <template #chip="{ item }"><v-chip  color="#42A5F5" variant="tonal">{{ item.title }}</v-chip></template>
                </v-autocomplete>
              </v-col>
              <v-col cols="2" class="py-2 pl-0">
                <v-btn variant="tonal" color="#42A5F5" icon="mdi-notebook-plus-outline"></v-btn>
              </v-col>
            </v-row>

            <v-row class="text-center"><v-col>
              <DatePicker :is-dark="main.is_dark" expanded :max-date="new Date()" v-model="dateModel" :locale="main.lang?.short || 'en'" mode="date" color="blue" />
            </v-col></v-row>

            <!-- (2) Additional Information -->
            <v-row>
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
                <div class="px-2 d-block text-center">
                  <v-row class="pa-0"><v-col class="pa-0"><v-icon class="text-charge">mdi-numeric-2-circle-outline</v-icon></v-col></v-row>
                  <v-row class="pa-0"><v-col class="pa-0"><span>{{ $t("additional_information") }}</span></v-col></v-row>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
              </v-col>
            </v-row>

            <v-row><v-col>
              <v-btn block rounded variant="tonal" color="#42A5F5" @click="chargeStore.showAdditionalInfo = !chargeStore.showAdditionalInfo" :prepend-icon="chargeStore.showAdditionalInfo ? 'mdi-chevron-up' : 'mdi-chevron-down'">{{ $t('expand') }}</v-btn>
            </v-col></v-row>

            <v-expand-transition>
              <div v-show="chargeStore.showAdditionalInfo && selectedCategory">
                <Charge ref="chargeForm" />
              </div>
            </v-expand-transition>

            <!-- (3) Summary -->
            <v-row v-if="chargeStore.charge && chargeStore.charge.details.length > 0">
              <v-col class="d-flex align-center">
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
                <div class="px-2 d-block text-center">
                  <v-row class="pa-0"><v-col class="pa-0"><v-icon class="text-charge">mdi-numeric-3-circle-outline</v-icon></v-col></v-row>
                  <v-row class="pa-0"><v-col class="pa-0"><span>{{ $t("summary") }}</span></v-col></v-row>
                </div>
                <div class="flex-grow-1"><v-divider class="border-opacity-25" color="#42A5F5"></v-divider></div>
              </v-col>
            </v-row>
            <div v-if="chargeStore.charge && chargeStore.charge.details.length > 0" class="charge-summary-bar">
              <div v-for="(cat, idx) in categorySummary" :key="cat.id" class="summary-category">
                <v-chip size="small" :color="categoryColors[idx % categoryColors.length]" variant="tonal" class="mb-1 font-weight-bold">{{ cat.name }}</v-chip>
                <div class="d-flex align-center ga-3">
                  <div class="summary-item">
                    <v-icon size="16" :color="categoryColors[idx % categoryColors.length]" class="mr-1">mdi-weight-kilogram</v-icon>
                    <span class="summary-label">{{ $t('weight') }}:</span>
                    <span class="summary-value" :style="{ color: categoryColors[idx % categoryColors.length] }">{{ main.formatDisplayNumber(cat.totalWeight) }} Kg</span>
                  </div>
                  <div class="summary-item">
                    <v-icon size="16" :color="categoryColors[idx % categoryColors.length]" class="mr-1">mdi-cash</v-icon>
                    <span class="summary-label">{{ $t('total_price') }}:</span>
                    <span class="summary-value" :style="{ color: categoryColors[idx % categoryColors.length] }">{{ main.formatDisplayNumber(cat.totalPrice) }} {{ main.currency }}</span>
                  </div>
                </div>
              </div>
              <v-divider class="my-2"></v-divider>
              <div class="summary-global">
                <v-chip size="small" color="#42A5F5" variant="elevated" class="mb-1 font-weight-bold text-white">{{ $t('global_total') }}</v-chip>
                <div class="d-flex align-center ga-4 flex-wrap">
                  <div class="summary-item">
                    <v-icon size="18" color="#42A5F5" class="mr-1">mdi-weight-kilogram</v-icon>
                    <span class="summary-label">{{ $t('total_weight') }}:</span>
                    <span class="summary-value text-charge">{{ main.formatDisplayNumber(computedTotalWeight) }} Kg</span>
                  </div>
                  <div class="summary-item">
                    <v-icon size="18" color="teal" class="mr-1">mdi-scale-balance</v-icon>
                    <span class="summary-label">{{ $t('total_weight_invoice') }}:</span>
                    <span class="summary-value text-teal">{{ main.formatDisplayNumber(computedTotalWeightInvoice) }} Kg</span>
                  </div>
                  <div class="summary-item">
                    <v-icon size="18" color="success" class="mr-1">mdi-cash</v-icon>
                    <span class="summary-label">{{ $t('total_price') }}:</span>
                    <span class="summary-value text-success">{{ main.formatDisplayNumber(computedTotalPrice) }} {{ main.currency }}</span>
                  </div>
                </div>
              </div>
            </div>

            <v-row class="mt-3">
              <v-col cols="6"><v-btn block rounded variant="flat" color="#42A5F5" :loading="submitting" @click="updateCharge" prepend-icon="mdi-check-circle">{{ $t('save') }}</v-btn></v-col>
              <v-col cols="6"><v-btn block rounded variant="outlined" color="grey" @click="$router.push({ name: 'list_charge' })" prepend-icon="mdi-arrow-left">{{ $t('back') }}</v-btn></v-col>
            </v-row>
          </v-card-text>
        </v-card>
      </v-col>

      <v-divider vertical></v-divider>

      <!-- RIGHT PANEL -->
      <v-col cols="12" md="7">
        <!-- Detail Panel Skeleton (mirrors DetailCharges) -->
        <div v-if="loading" class="d-flex flex-column ga-4">
          <!-- Quick Category Switch Bar Skeleton -->
          <div class="ec-skel-quick-bar pa-3 rounded-xl d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center flex-wrap ga-2">
              <div class="skel-bone" style="width: 68px; height: 13px;"></div>
              <div class="skel-bone rounded-lg" style="width: 108px; height: 28px;"></div>
              <div class="skel-bone rounded-lg" style="width: 120px; height: 28px;"></div>
              <div class="skel-bone rounded-lg" style="width: 96px; height: 28px;"></div>
            </div>
            <div class="skel-bone rounded-lg" style="width: 112px; height: 26px;"></div>
          </div>

          <!-- Detail Section Card Skeleton -->
          <v-card class="rounded-xl elevation-0" border>
            <!-- Section Header -->
            <div class="pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
              <div class="d-flex align-center flex-wrap ga-2">
                <div class="skel-bone" style="width: 34px; height: 34px; border-radius: 10px;"></div>
                <div class="skel-bone" style="width: 142px; height: 15px;"></div>
                <div class="skel-bone" style="width: 24px; height: 12px;"></div>
                <div class="skel-bone skel-pill" style="width: 156px; height: 22px;"></div>
              </div>
              <div class="skel-bone skel-circle" style="width: 28px; height: 28px;"></div>
            </div>

            <v-card-text class="pa-4">
              <!-- Entry Form Container Skeleton -->
              <div class="ec-skel-entry-box pa-3 rounded-lg mb-4">
                <div class="d-flex align-center ga-2 mb-3">
                  <div class="skel-bone skel-circle" style="width: 14px; height: 14px;"></div>
                  <div class="skel-bone" style="width: 96px; height: 12px;"></div>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="6" v-for="f in 6" :key="'ec-det-f-' + f">
                    <div class="skel-bone skel-pill d-block" style="width: 100%; height: 40px;"></div>
                  </v-col>
                </v-row>
                <div class="mt-3">
                  <div class="skel-bone skel-pill d-block" style="width: 100%; height: 36px;"></div>
                </div>
              </div>

              <!-- Detail Items Table Skeleton -->
              <div class="border rounded-lg overflow-hidden">
                <div class="ec-skel-tbl-head d-flex align-center justify-space-between ga-3 pa-3 border-b">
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
                  :key="'ec-det-r-' + r"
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
        <DetailCharges v-else-if="chargeStore.charge && chargeStore.charge.charge_category_id" />
      </v-col>
    </v-row>

    <!-- Summary Snackbar -->
    <v-snackbar v-model="summarySnackbar.show" :timeout="8000" location="top right" color="surface" rounded="lg" elevation="12" min-width="360" max-width="420" @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }">
      <v-progress-linear :model-value="snackbarProgress" color="#42A5F5" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-2">
        <v-icon color="success" class="mr-2">mdi-check-circle</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ $t('charge_updated_successfully') }}</span>
      </div>
      <v-divider class="mb-2"></v-divider>
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.category"><v-icon size="14" color="#42A5F5" class="mr-1">mdi-tag</v-icon><span class="text-medium-emphasis">{{ $t('charge_category') }}:</span> <strong>{{ summarySnackbar.category }}</strong></div>
        <div v-if="summarySnackbar.date"><v-icon size="14" color="#42A5F5" class="mr-1">mdi-calendar</v-icon><span class="text-medium-emphasis">{{ $t('date') }}:</span> <strong>{{ summarySnackbar.date }}</strong></div>
        <div v-if="summarySnackbar.trackingNumbers"><v-icon size="14" color="#42A5F5" class="mr-1">mdi-barcode</v-icon><span class="text-medium-emphasis">{{ $t('reception_tracking_number') }}:</span> <strong>{{ summarySnackbar.trackingNumbers }}</strong></div>
        <div v-if="summarySnackbar.supplier"><v-icon size="14" color="#42A5F5" class="mr-1">mdi-account</v-icon><span class="text-medium-emphasis">{{ $t('supplier') }}:</span> <strong>{{ summarySnackbar.supplier }}</strong></div>
        <v-divider class="my-1"></v-divider>
        <div class="d-flex ga-4 flex-wrap">
          <div><v-icon size="14" color="#42A5F5" class="mr-1">mdi-weight-kilogram</v-icon><span class="text-medium-emphasis">{{ $t('total_weight') }}:</span> <strong class="text-charge">{{ summarySnackbar.totalWeight }} Kg</strong></div>
          <div v-if="summarySnackbar.totalWeightInvoice"><v-icon size="14" color="teal" class="mr-1">mdi-scale-balance</v-icon><span class="text-medium-emphasis">{{ $t('total_weight_invoice') }}:</span> <strong class="text-teal">{{ summarySnackbar.totalWeightInvoice }} Kg</strong></div>
          <div><v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('total_price') }}:</span> <strong class="text-success">{{ summarySnackbar.totalPrice }} {{ main.currency }}</strong></div>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
      </template>
    </v-snackbar>
  </v-form>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt.js';
import { useCharge } from '@/stores/Charge';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useDetailChargeCategory } from '@/stores/DetailChargeCategory';
import { v4 as uuidv4 } from 'uuid';
import Charge from '../AddCharge/Charge.vue';
import DetailCharges from '../AddCharge/DetailCharges.vue';

export default {
  name: 'EditCharge',
  components: { Charge, DetailCharges },
  data() { return { loading: true, submitting: false, categoryColors: ['#42A5F5', '#26A69A', '#7E57C2', '#FB8C00', '#EC407A', '#00ACC1', '#FFB300', '#3949AB'], summarySnackbar: { show: false }, snackbarProgress: 100, snackbarTimer: null }; },
  computed: {
    chargeStore() { return useCharge(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    chargeCategoryOptions() {
      const lang = this.main.lang?.code || 'en';
      return useChargeCategory().list.map(c => ({ title: c[`name_${lang}`] || c.name || `#${c.id}`, value: c.id }));
    },
    selectedCategory() { return useChargeCategory().list.find(c => c.id === this.chargeStore.charge?.charge_category_id); },
    dateModel: {
      get() { if (!this.chargeStore.charge?.date) return null; return new Date(this.chargeStore.charge.date + 'T00:00:00'); },
      set(val) {
        if (!this.chargeStore.charge) return;
        if (val instanceof Date) { const y = val.getFullYear(); const m = String(val.getMonth() + 1).padStart(2, '0'); const d = String(val.getDate()).padStart(2, '0'); this.chargeStore.charge.date = `${y}-${m}-${d}`; }
        else { this.chargeStore.charge.date = val; }
      }
    },
    computedTotalWeight() {
      return (this.chargeStore.charge?.details || []).reduce((sum, d) => sum + (parseFloat(d.weight) || 0), 0);
    },
    computedTotalWeightInvoice() {
      return (this.chargeStore.charge?.details || []).reduce((sum, d) => {
        const wi = d.weight_invoice !== null && d.weight_invoice !== undefined && d.weight_invoice !== '' ? parseFloat(d.weight_invoice) : parseFloat(d.weight);
        return sum + (isNaN(wi) ? 0 : wi);
      }, 0);
    },
    computedTotalPrice() {
      return (this.chargeStore.charge?.details || []).reduce((sum, d) => sum + (parseFloat(d.total_price) || 0), 0);
    },
    categorySummary() {
      const details = this.chargeStore.charge?.details || [];
      if (!details.length) return [];
      const lang = this.main.lang?.code || 'en';
      const detailCats = useDetailChargeCategory().list;
      const map = {};
      details.forEach(d => {
        const catId = d.detail_charge_category_id;
        if (!map[catId]) {
          const cat = detailCats.find(c => c.id === catId);
          map[catId] = {
            id: catId,
            name: cat ? (cat[`name_${lang}`] || cat.name_fr || cat.name_en || `#${catId}`) : `#${catId}`,
            totalWeight: 0,
            totalWeightInvoice: 0,
            totalPrice: 0,
          };
        }
        map[catId].totalWeight += parseFloat(d.weight) || 0;
        const wi = d.weight_invoice !== null && d.weight_invoice !== undefined && d.weight_invoice !== '' ? parseFloat(d.weight_invoice) : parseFloat(d.weight);
        map[catId].totalWeightInvoice += isNaN(wi) ? 0 : wi;
        map[catId].totalPrice += parseFloat(d.total_price) || 0;
      });
      return Object.values(map);
    },
  },
  watch: {
    'chargeStore.charge.details': {
      handler() {
        this.chargeStore.recalc_totals();
      },
      deep: true,
    },
  },
  mounted() { this.fetchAndLoad(); },
  methods: {
    async fetchAndLoad() {
      this.loading = true;
      try {
        const res = await axios.get(`/api/charge/${this.$route.params.id}`);
        const charge = res.data.charge;
        this.chargeStore.charge = {
          id: charge.id,
          date: charge.date?.substring(0, 10),
          charge_category_id: charge.charge_category_id,
          reception_tracking_number: charge.reception_tracking_number || [],
          tracking_onp_numbers: charge.tracking_onp_numbers || [],
          supplier_id: charge.supplier_id || null,
          truck_ids: charge.trucks?.map(t => t.id) || [],
          fishery_id: charge.fishery_id,
          ship_id: charge.ship_id,
          origin_id: charge.origin_id,
          description: charge.description || '',
          details: (charge.detail_charges || []).map(d => ({
            _uid: uuidv4(),
            detail_charge_category_id: d.detail_charge_category_id,
            article_description: d.article_description,
            stockable_type: d.stockable_type,
            stockable_id: d.stockable_id,
            weight: d.weight,
            unit_price: d.unit_price,
            total_price: d.total_price,
            weight_invoice: d.weight_invoice != null ? d.weight_invoice : d.weight,
            package_type_id: d.package_type_id,
            nbr_box: d.nbr_box,
            warehouse_id: d.warehouse_id,
            warehouse_operation: d.warehouse_operation,
            truck_id: d.truck_id,
          })),
          total_price: charge.total_price,
          total_weight: charge.total_weight,
          total_weight_invoice: charge.total_weight_invoice ?? charge.total_weight ?? 0,
        };
        this.chargeStore.showAdditionalInfo = true;
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    buildSnapshot() {
      const c = this.chargeStore.charge;
      const lang = this.main.lang?.code || 'en';
      const cat = useChargeCategory().list.find(cc => cc.id === c?.charge_category_id);
      const supplierName = c?.supplier_id ? (this.auth?.supplier?.list?.find(s => s.id === c.supplier_id)?.name || '') : '';
      return {
        category: cat ? (cat[`name_${lang}`] || cat.name || `#${cat.id}`) : '',
        date: c?.date || '',
        trackingNumbers: (c?.reception_tracking_number || []).join(', '),
        supplier: supplierName,
        totalWeight: this.main.formatDisplayNumber(this.computedTotalWeight),
        totalWeightInvoice: this.main.formatDisplayNumber(this.computedTotalWeightInvoice),
        totalPrice: this.main.formatDisplayNumber(this.computedTotalPrice),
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
    async updateCharge() {
      this.submitting = true;
      try {
        this.chargeStore.recalc_totals();
        const snapshot = this.buildSnapshot();
        const c = JSON.parse(JSON.stringify(this.chargeStore.charge));
        c.total_weight = this.computedTotalWeight;
        c.total_weight_invoice = this.computedTotalWeightInvoice;
        c.total_price = this.computedTotalPrice;
        c.details = c.details.map(d => {
          const { _uid, ...rest } = d;
          if (rest.weight_invoice === null || rest.weight_invoice === undefined || rest.weight_invoice === '') {
            rest.weight_invoice = rest.weight != null ? rest.weight : null;
          }
          return rest;
        });
        const id = c.id; delete c.id;
        const res = await axios.put(`/api/charge/${id}`, c);
        const updatedCharge = res.data?.charge || res.data?.data || null;
        if (updatedCharge?.id) {
          mitt.emit('model-changed', {
            model: 'Charge',
            action: 'updated',
            record_id: Number(updatedCharge.id),
            record_data: updatedCharge,
            _local: true,
          });
        }
        this.chargeStore.add_charge(null);
        this.chargeStore.clearDraft();
        sessionStorage.removeItem('detail_charges_draft');
        this.showSnackbarFromSnapshot(snapshot);
        this.$router.push({ name: 'list_charge' });
      } catch (err) { this.main.add_snackbar({ show: true, message: this.$t('charge_update_failed'), color: 'error' }); }
      this.submitting = false;
    },
  },
};
</script>

<style scoped>
.charge-summary-bar { display: flex; flex-direction: column; gap: 12px; padding: 18px 22px; background: linear-gradient(135deg, rgba(33,150,243,.04) 0%, rgba(76,175,80,.04) 100%); border-radius: 16px; border: 1.5px dashed rgba(33,150,243,.2); }
.summary-category { padding: 8px 12px; border-radius: 10px; background: rgba(var(--v-theme-on-surface), .03); }
.summary-global { padding: 10px 12px; border-radius: 12px; background: rgba(33,150,243,.06); }
.summary-item { display: flex; align-items: center; gap: 4px; }
.summary-label { font-size: 13px; font-weight: 600; color: rgba(var(--v-theme-on-surface), .6); }
.summary-value { font-size: 15px; font-weight: 800; }
.edit-charge-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.ec-hero { background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 90px; }
.ec-hero-inner { position: relative; z-index: 1; padding: 20px 24px; color: #fff; }
.ec-hero-icon { width: 48px; height: 48px; border-radius: 12px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.ec-hero-title { font-size: 18px; font-weight: 800; letter-spacing: .3px; }
.text-charge { color: #42A5F5 !important; }
.ec-cal-skel {
  min-height: 280px;
  border-radius: 14px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.015);
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}
.ec-cal-skel-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 6px;
  justify-items: center;
  align-items: center;
}
.ec-cal-skel-days {
  row-gap: 9px;
}
.ec-skel-quick-bar {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-surface), 0.72);
}
.ec-skel-entry-box {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}
.ec-skel-tbl-head {
  background: rgba(var(--v-theme-on-surface), 0.03);
}
</style>
