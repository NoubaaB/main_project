<template>
  <v-card class="scm-card" :elevation="embedded ? 0 : 0" :class="{ 'scm-embedded': embedded }">
    <!-- Hero Header -->
    <div v-if="!embedded" class="scm-hero">
      <div class="scm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="scm-hero-icon">
            <v-icon size="28" color="white">mdi-tag-multiple-outline</v-icon>
          </div>
          <div>
            <div class="scm-hero-title">{{ $t('shipping_category_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_sell_categories_desc') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_shipping_categories"
        :headers="headers"
        :items="categories"
        :loading="loading"
        color="#4643a0"
        :title="$t('shipping_category_management')"
        :subtitle="$t('manage_sell_categories_desc')"
        icon="mdi-tag-multiple-outline"
        export-filename="shipping_categories"
        :actions-width="156"
        :max-height="embedded ? 'calc(100vh - 340px)' : 'calc(100vh - 300px)'"
        :get-column-value="getCellDisplayValue"
        :get-sort-value="getCellSortValue"
        :can-create="true"
        :create-label="$t('add_shipping_category')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#4643a0"
            variant="flat"
            rounded="pill"
            size="small"
            class="erp-dt-btn text-white font-weight-bold px-4"
            prepend-icon="mdi-plus"
            @click="openDialog(null)"
          >
            {{ $t('add_shipping_category') }}
          </v-btn>
        </template>

        <!-- Boolean switch columns -->
        <template #[`item.enable_shipping_tracking_number`]="{ item }">
          <v-icon :color="item.enable_shipping_tracking_number ? 'success' : 'grey'" size="20">
            {{ item.enable_shipping_tracking_number ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_tracking_onp_numbers`]="{ item }">
          <v-icon :color="item.enable_tracking_onp_numbers ? 'success' : 'grey'" size="20">
            {{ item.enable_tracking_onp_numbers ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_fishery_id`]="{ item }">
          <v-icon :color="item.enable_fishery_id ? 'success' : 'grey'" size="20">
            {{ item.enable_fishery_id ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_ship_id`]="{ item }">
          <v-icon :color="item.enable_ship_id ? 'success' : 'grey'" size="20">
            {{ item.enable_ship_id ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_origin_id`]="{ item }">
          <v-icon :color="item.enable_origin_id ? 'success' : 'grey'" size="20">
            {{ item.enable_origin_id ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_truck_id`]="{ item }">
          <v-icon :color="item.enable_truck_id ? 'success' : 'grey'" size="20">
            {{ item.enable_truck_id ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_clients`]="{ item }">
          <v-icon :color="item.enable_clients ? 'success' : 'grey'" size="20">
            {{ item.enable_clients ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_direction`]="{ item }">
          <v-icon :color="item.enable_direction ? 'success' : 'grey'" size="20">
            {{ item.enable_direction ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_invoices`]="{ item }">
          <v-icon :color="item.enable_invoices ? 'success' : 'grey'" size="20">
            {{ item.enable_invoices ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_quality_control`]="{ item }">
          <v-icon :color="item.enable_quality_control ? 'success' : 'grey'" size="20">
            {{ item.enable_quality_control ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.shippings_count`]="{ item }">
          <v-chip color="#4643a0" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.shippings_count ?? item.sells_count ?? 0 }}</v-chip>
        </template>
        <template #[`item.sells_count`]="{ item }">
          <v-chip color="#4643a0" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.shippings_count ?? item.sells_count ?? 0 }}</v-chip>
        </template>
        <template #[`item.actions`]="{ item }">
          <div class="param-actions-cell d-flex align-center justify-center ga-1">
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#4643a0" class="param-action-btn" @click="openDialog(item)">
                  <v-icon size="15">mdi-pencil</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
            <v-tooltip :text="$t('delete')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="confirmDelete(item)">
                  <v-icon size="15">mdi-delete-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
            <FileContextMenu
              :sections="getCategoryMenuSections(item)"
              btn-color="#4643a0"
              btn-size="28"
              :icon-size="15"
            />
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- ============= CREATE/EDIT DIALOG ============= -->
    <v-dialog v-model="dialog" max-width="700" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(70, 67, 160, 0.15); color: #4643a0;">
                <v-icon size="24">{{ editing ? 'mdi-pencil-box-outline' : 'mdi-plus-circle-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">{{ editing ? $t('edit_shipping_category') : $t('add_shipping_category') }}</div>
                <div class="param-dialog-subtitle">{{ $t('manage_sell_categories_desc') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="dialog = false" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#4643a0" class="mr-2" size="20">mdi-translate</v-icon>
            {{ $t('names') }}
          </div>
          <v-row dense>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name" :label="$t('name')" prepend-inner-icon="mdi-tag-outline" variant="outlined" density="compact" rounded="lg" color="#4643a0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#4643a0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#4643a0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#4643a0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea v-model="form.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#4643a0" rows="2" auto-grow hide-details="auto"></v-textarea>
            </v-col>
          </v-row>
          <v-divider class="my-4"></v-divider>
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#4643a0" class="mr-2" size="20">mdi-toggle-switch-outline</v-icon>
            {{ $t('enabled_fields') }}
          </div>
          <v-row dense>
            <v-col cols="12" sm="6" v-for="toggle in toggleFields" :key="toggle.key">
              <div class="scm-toggle-card rounded-lg pa-2 border d-flex align-center justify-space-between cursor-pointer" :class="{ 'scm-toggle-active': form[toggle.key] }" :style="{ '--toggle-color': form[toggle.key] ? toggle.activeColor : 'transparent' }" @click="form[toggle.key] = !form[toggle.key]">
                <div class="d-flex align-center ga-2">
                  <div class="scm-toggle-icon-wrap" :style="{ background: form[toggle.key] ? toggle.activeColor + '1A' : 'rgba(var(--v-border-color), .06)' }">
                    <v-icon :color="form[toggle.key] ? toggle.activeColor : 'grey'" size="20">{{ toggle.icon }}</v-icon>
                  </div>
                  <div class="text-caption font-weight-medium">{{ $t(toggle.label) }}</div>
                </div>
                <v-switch v-model="form[toggle.key]" :color="toggle.activeColor" inset density="compact" hide-details @click.stop></v-switch>
              </div>
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4" @click="dialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="#4643a0" variant="flat" rounded="lg" class="px-5 text-white font-weight-bold" @click="save" :loading="saving" prepend-icon="mdi-content-save">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= CONFIRM DELETE DIALOG ============= -->
    <v-dialog v-model="confirmDeleteDialog" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(244, 67, 54, 0.12); color: #f44336; width: 56px; height: 56px;">
            <v-icon size="32">mdi-alert-circle-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('confirm_delete_shipping_category_message') }}
          </div>
          <div v-if="deleteTarget" class="pa-3 rounded-lg text-left" style="background: rgba(244,67,54,.06); border: 1px solid rgba(244, 67, 54, 0.15);">
            <div class="font-weight-bold">{{ deleteTarget.name_fr || deleteTarget.name || deleteTarget.name_en }}</div>
            <div class="text-caption text-medium-emphasis" v-if="deleteTarget.description">{{ deleteTarget.description }}</div>
          </div>
        </div>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" rounded="lg" color="grey" class="px-4" @click="confirmDeleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="error" variant="flat" rounded="lg" class="px-5 font-weight-bold" @click="executeDelete" :loading="deleting" prepend-icon="mdi-delete">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar with Countdown Progress Bar (Rule 5 & AddCharge style) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="400"
      @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#4643a0" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.color || 'success'" class="mr-2">
          {{ summarySnackbar.color === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle' }}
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
import axios from 'axios';
import mitt from '@/plugins/mitt';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { useMain } from '@/stores/Main';
import { useShippingCategory } from '@/stores/ShippingCategory';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'ShippingCategoryManagement',
  components: { ErpDataTable },
  props: { embedded: { type: Boolean, default: false } },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      categories: [],
      loading: false,
      dialog: false,
      editing: null,
      form: this.emptyForm(),
      saving: false,
      confirmDeleteDialog: false,
      deleteTarget: null,
      deleting: false,
      toggleFields: [
        { key: 'enable_shipping_tracking_number', label: 'enable_shipping_tracking_number', icon: 'mdi-barcode-scan', activeColor: '#2196F3' },
        { key: 'enable_tracking_onp_numbers', label: 'enable_tracking_onp_numbers', icon: 'mdi-barcode', activeColor: '#00BCD4' },
        { key: 'enable_fishery_id', label: 'enable_fishery', icon: 'mdi-fish', activeColor: '#4CAF50' },
        { key: 'enable_ship_id', label: 'enable_ship', icon: 'mdi-ferry', activeColor: '#3F51B5' },
        { key: 'enable_origin_id', label: 'enable_origin', icon: 'mdi-map-marker', activeColor: '#FF9800' },
        { key: 'enable_truck_id', label: 'enable_truck', icon: 'mdi-truck', activeColor: '#607D8B' },
        { key: 'enable_clients', label: 'enable_clients', icon: 'mdi-account-group', activeColor: '#E91E63' },
        { key: 'enable_direction', label: 'enable_direction', icon: 'mdi-compass-outline', activeColor: '#00897B' },
        { key: 'enable_invoices', label: 'enable_invoices', icon: 'mdi-file-document-outline', activeColor: '#FF5722' },
        { key: 'enable_quality_control', label: 'qc_enable_quality_control', icon: 'mdi-clipboard-check-outline', activeColor: '#0E7490' },
      ],
      booleanKeys: ['enable_shipping_tracking_number', 'enable_tracking_onp_numbers', 'enable_fishery_id', 'enable_ship_id', 'enable_origin_id', 'enable_truck_id', 'enable_clients', 'enable_direction', 'enable_invoices', 'enable_quality_control'],
      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    shippingCategoryStore() { return useShippingCategory(); },
    headers() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('shipping_tracking_number'), key: 'enable_shipping_tracking_number', align: 'center', width: '145px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('tracking_onp_numbers_short'), key: 'enable_tracking_onp_numbers', align: 'center', width: '140px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('fishery'), key: 'enable_fishery_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('ship'), key: 'enable_ship_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('origin'), key: 'enable_origin_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('truck'), key: 'enable_truck_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('clients'), key: 'enable_clients', align: 'center', width: '125px', minWidth: '105px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('direction'), key: 'enable_direction', align: 'center', width: '125px', minWidth: '105px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('enable_invoices'), key: 'enable_invoices', align: 'center', width: '135px', minWidth: '110px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('qc_enable_quality_control'), key: 'enable_quality_control', align: 'center', width: '145px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('shippings_count'), key: 'shippings_count', align: 'center', width: '135px', minWidth: '105px', skeletonType: 'chip', skeletonWidth: 56 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: '156px', minWidth: '156px', skeletonType: 'actions', skeletonCount: 3 },
      ];
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchCategories();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchCategories(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onModelChanged);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    emptyForm() {
      return { name: '', name_fr: '', name_en: '', name_es: '', description: '', enable_shipping_tracking_number: false, enable_tracking_onp_numbers: false, enable_fishery_id: false, enable_ship_id: false, enable_origin_id: false, enable_truck_id: false, enable_clients: false, enable_direction: false, enable_invoices: false, enable_quality_control: false };
    },
    getCellDisplayValue(item, key) {
      if (this.booleanKeys.includes(key)) return item[key] ? this.$t('yes') : this.$t('no');
      if (key === 'shippings_count' || key === 'sells_count') return String(item.shippings_count ?? item.sells_count ?? 0);
      return String(item[key] ?? '');
    },
    getCellSortValue(item, key) {
      if (this.booleanKeys.includes(key)) return item[key] ? 1 : 0;
      if (key === 'shippings_count' || key === 'sells_count') return Number(item.shippings_count ?? item.sells_count ?? 0);
      return undefined;
    },
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(data);
      if (!['ShippingCategory', 'shippingCategory', 'sellCategory'].includes(model)) return;
      if (isBulk || (action !== 'deleted' && !recordData)) {
        this.fetchCategories(true);
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();
      const payload = { action, record_id: recordId, record_data: recordData };
      patchUnscopedList(this.categories, payload);
      if (this.shippingCategoryStore.list !== this.categories && Array.isArray(this.shippingCategoryStore.list)) {
        patchUnscopedList(this.shippingCategoryStore.list, payload);
      }
      if (!isLocal && this._isActive && action) {
        const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
        this.triggerSummarySnackbar(
          `${this.$t('shipping_category')}: ${actionText}`,
          recordData?.name || recordData?.name_fr || (recordId ? `#${recordId}` : ''),
          action === 'deleted' ? 'error' : '#4643a0'
        );
      }
    },
    triggerSummarySnackbar(title, detail = '', color = 'success') {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, title, detail, color };
      this.snackbarProgress = 100;
      const duration = 6000;
      const interval = 50;
      const step = (interval / duration) * 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= step;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.summarySnackbar.show = false;
        }
      }, interval);
    },
    async fetchCategories(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const res = await axios.get('/api/shipping-categories');
        this.categories = res.data.shipping_categories || res.data.sell_categories || [];
        this.shippingCategoryStore.list = this.categories;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      if (item) {
        this.form = { name: item.name || '', name_fr: item.name_fr || '', name_en: item.name_en || '', name_es: item.name_es || '', description: item.description || '', enable_shipping_tracking_number: !!item.enable_shipping_tracking_number, enable_tracking_onp_numbers: !!item.enable_tracking_onp_numbers, enable_fishery_id: !!item.enable_fishery_id, enable_ship_id: !!item.enable_ship_id, enable_origin_id: !!item.enable_origin_id, enable_truck_id: !!item.enable_truck_id, enable_clients: !!item.enable_clients, enable_direction: !!item.enable_direction, enable_invoices: !!item.enable_invoices, enable_quality_control: !!item.enable_quality_control };
      } else { this.form = this.emptyForm(); }
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const displayName = this.form.name || this.form.name_fr || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/shipping-categories/${this.editing.id}`, this.form)
          : await axios.post('/api/shipping-categories', this.form);
        const saved = res.data?.shipping_category || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.categories, payload);
          if (this.shippingCategoryStore.list !== this.categories && Array.isArray(this.shippingCategoryStore.list)) {
            patchUnscopedList(this.shippingCategoryStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'ShippingCategory', ...payload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'shipping_category_updated' : 'shipping_category_created'), displayName, 'success');
        this.dialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('shipping_category_save_error'), 'error');
      }
      this.saving = false;
    },
    confirmDelete(item) { this.deleteTarget = item; this.confirmDeleteDialog = true; },
    async executeDelete() {
      if (!this.deleteTarget) return;
      this.deleting = true;
      const targetId = Number(this.deleteTarget.id);
      const targetName = this.deleteTarget.name || this.deleteTarget.name_fr || '';
      try {
        await axios.delete(`/api/shipping-categories/${targetId}`);
        const payload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.categories, payload);
        if (this.shippingCategoryStore.list !== this.categories && Array.isArray(this.shippingCategoryStore.list)) {
          patchUnscopedList(this.shippingCategoryStore.list, payload);
        }
        mitt.emit('model-changed', { model: 'ShippingCategory', ...payload, _local: true });
        this.triggerSummarySnackbar(this.$t('shipping_category_deleted'), targetName, 'success');
        this.confirmDeleteDialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('shipping_category_delete_error'), 'error');
      }
      this.deleting = false;
      this.deleteTarget = null;
    },
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.triggerSummarySnackbar(this.$t('copy_reference'), this.$t('copy_success'), 'success');
        }).catch(() => {
          this.triggerSummarySnackbar(this.$t('copy_reference'), String(text), '#4643a0');
        });
      }
    },
    getCategoryMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions
      const name = item.name_fr || item.name || item.name_en || '';
      const commonItems = [
        {
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: '#4643a0',
          action: () => this.openDialog(item)
        },
        {
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: '#4643a0',
          action: () => this.copyToClipboard(name)
        }
      ];

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Workflows & Sub-categories
      sections.push({
        key: 'workflows',
        subheader: this.$t('workflows_quality'),
        items: [
          {
            title: this.$t('detail_shipping_categories'),
            icon: 'mdi-format-list-bulleted-type',
            color: '#4643a0',
            shortcut: 'Alt + S',
            action: () => this.$router.push({ name: 'detail_shipping_categories', query: { category_id: item.id } })
          }
        ]
      });

      // 3. Danger Zone
      sections.push({
        key: 'danger',
        subheader: this.$t('danger_zone'),
        items: [
          {
            title: this.$t('delete'),
            icon: 'mdi-delete-outline',
            color: 'error',
            shortcut: 'DELETE',
            destructive: true,
            action: () => this.confirmDelete(item)
          }
        ]
      });

      return sections;
    },
  },
};
</script>

<style scoped>
.scm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.scm-embedded { z-index: auto !important; overflow: visible !important; }
.scm-hero { background: linear-gradient(135deg, #372e7d 0%, #4643a0 40%, #6c66bb 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.scm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.scm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.scm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.scm-toggle-card { display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; border-radius: 12px; border: 1.5px solid rgba(var(--v-border-color), .12); cursor: pointer; transition: all .2s ease; background: transparent; }
.scm-toggle-card:hover { border-color: rgba(var(--v-border-color), .25); }
.scm-toggle-active { border-color: var(--toggle-color) !important; background: color-mix(in srgb, var(--toggle-color) 4%, transparent); }
.scm-toggle-left { display: flex; align-items: center; gap: 10px; }
.scm-toggle-icon-wrap { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; transition: background .2s ease; }
.scm-toggle-info { min-width: 0; }
.scm-toggle-label { font-size: 13px; font-weight: 600; }
</style>

