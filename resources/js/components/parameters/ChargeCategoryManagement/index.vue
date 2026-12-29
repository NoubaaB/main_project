<template>
  <v-card class="ccm-card" :elevation="embedded ? 0 : 0" :class="{ 'ccm-embedded': embedded }">
    <!-- Hero Header -->
    <div v-if="!embedded" class="ccm-hero">
      <div class="ccm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="ccm-hero-icon">
            <v-icon size="28" color="white">mdi-shape-outline</v-icon>
          </div>
          <div>
            <div class="ccm-hero-title">{{ $t('charge_category_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_charge_categories_desc') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_charge_categories"
        :headers="headers"
        :items="categories"
        :loading="loading"
        color="#42A5F5"
        :title="$t('charge_category_management')"
        :subtitle="$t('manage_charge_categories_desc')"
        icon="mdi-shape-outline"
        export-filename="charge_categories"
        :actions-width="156"
        :max-height="embedded ? 'calc(100vh - 340px)' : 'calc(100vh - 300px)'"
        :get-column-value="getCellDisplayValue"
        :get-sort-value="getCellSortValue"
        :can-create="true"
        :create-label="$t('add_charge_category')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#42A5F5"
            variant="flat"
            rounded="pill"
            size="small"
            prepend-icon="mdi-plus"
            class="erp-dt-btn text-white font-weight-bold px-4"
            @click="openDialog(null)"
          >
            {{ $t('add_charge_category') }}
          </v-btn>
        </template>

        <!-- Boolean switch columns -->
        <template #[`item.enable_reception_tracking_number`]="{ item }">
          <v-icon :color="item.enable_reception_tracking_number ? 'success' : 'grey'" size="20">
            {{ item.enable_reception_tracking_number ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_tracking_onp_numbers`]="{ item }">
          <v-icon :color="item.enable_tracking_onp_numbers ? 'success' : 'grey'" size="20">
            {{ item.enable_tracking_onp_numbers ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
          </v-icon>
        </template>
        <template #[`item.enable_suppliers`]="{ item }">
          <v-icon :color="item.enable_suppliers ? 'success' : 'grey'" size="20">
            {{ item.enable_suppliers ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}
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
        <template #[`item.is_production`]="{ item }">
          <v-chip :color="item.is_production ? '#00897B' : 'grey'" size="small" variant="tonal">
            {{ item.is_production ? $t('yes') : $t('no') }}
          </v-chip>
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
        <template #[`item.charges_count`]="{ item }">
          <v-chip color="#42A5F5" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.charges_count || 0 }}</v-chip>
        </template>
        <template #[`item.actions`]="{ item }">
          <div class="param-actions-cell d-flex align-center justify-center ga-1">
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#42A5F5" class="param-action-btn" @click="openDialog(item)">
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
              btn-color="#42A5F5"
              btn-size="28"
              :icon-size="15"
            />
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- ============= CREATE/EDIT DIALOG ============= -->
    <v-dialog v-model="dialog" max-width="720" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(66, 165, 245, 0.12); color: #42A5F5;">
              <v-icon size="22">mdi-shape-outline</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editing ? $t('edit_charge_category') : $t('add_charge_category') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('charge_categories') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="dialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#42A5F5" class="mr-2" size="20">mdi-translate</v-icon>
            {{ $t('names') }}
          </div>
          <v-row dense>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name" :label="$t('name')" prepend-inner-icon="mdi-tag-outline" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="form.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea v-model="form.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#42A5F5" rows="2" hide-details="auto"></v-textarea>
            </v-col>
          </v-row>
          <v-divider class="my-4"></v-divider>
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#42A5F5" class="mr-2" size="20">mdi-toggle-switch-outline</v-icon>
            {{ $t('enabled_fields') }}
          </div>
          <v-row dense>
            <v-col cols="12" sm="6" v-for="toggle in toggleFields" :key="toggle.key">
              <div class="ccm-toggle-card rounded-lg" :class="{ 'ccm-toggle-active': form[toggle.key] }" :style="{ '--toggle-color': form[toggle.key] ? toggle.activeColor : 'transparent' }" @click="form[toggle.key] = !form[toggle.key]">
                <div class="ccm-toggle-left">
                  <div class="ccm-toggle-icon-wrap rounded-lg" :style="{ background: form[toggle.key] ? toggle.activeColor + '1A' : 'rgba(var(--v-border-color), .06)' }">
                    <v-icon :color="form[toggle.key] ? toggle.activeColor : 'grey'" size="20">{{ toggle.icon }}</v-icon>
                  </div>
                  <div class="ccm-toggle-info">
                    <div class="ccm-toggle-label">{{ $t(toggle.label) }}</div>
                  </div>
                </div>
                <v-switch v-model="form[toggle.key]" :color="toggle.activeColor" inset density="compact" hide-details @click.stop></v-switch>
              </div>
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="dialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#42A5F5" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="save" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= CONFIRM DELETE DIALOG ============= -->
    <v-dialog v-model="confirmDeleteDialog" max-width="440">
      <v-card class="param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(239, 68, 68, 0.12); color: #ef4444; width: 56px; height: 56px;">
            <v-icon size="28">mdi-trash-can-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            {{ $t('confirm_delete_category_message') }}
          </div>
          <div class="d-flex align-center ga-3 justify-center">
            <v-btn variant="tonal" rounded="lg" class="text-capitalize px-5" @click="confirmDeleteDialog = false">{{ $t('cancel') }}</v-btn>
            <v-btn color="error" variant="flat" rounded="lg" class="text-capitalize font-weight-bold px-6" elevation="2" @click="executeDelete" :loading="deleting">{{ $t('delete') }}</v-btn>
          </div>
        </div>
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
      <v-progress-linear :model-value="snackbarProgress" color="#42A5F5" height="3" class="mb-2" rounded></v-progress-linear>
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
import { useChargeCategory } from '@/stores/ChargeCategory';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'ChargeCategoryManagement',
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
        { key: 'enable_reception_tracking_number', label: 'enable_reception_tracking_number', icon: 'mdi-barcode-scan', activeColor: '#2196F3' },
        { key: 'enable_tracking_onp_numbers', label: 'enable_tracking_onp_numbers', icon: 'mdi-barcode', activeColor: '#00BCD4' },
        { key: 'enable_suppliers', label: 'allow_suppliers', icon: 'mdi-account-group', activeColor: '#E91E63' },
        { key: 'enable_fishery_id', label: 'enable_fishery', icon: 'mdi-fish', activeColor: '#4CAF50' },
        { key: 'enable_ship_id', label: 'enable_ship', icon: 'mdi-ferry', activeColor: '#3F51B5' },
        { key: 'enable_origin_id', label: 'enable_origin', icon: 'mdi-map-marker', activeColor: '#FF9800' },
        { key: 'enable_truck_id', label: 'enable_truck', icon: 'mdi-truck', activeColor: '#607D8B' },
        { key: 'is_production', label: 'is_production', icon: 'mdi-factory', activeColor: '#009688' },
        { key: 'enable_invoices', label: 'enable_invoices', icon: 'mdi-file-document-outline', activeColor: '#FF5722' },
        { key: 'enable_quality_control', label: 'qc_enable_quality_control', icon: 'mdi-clipboard-check-outline', activeColor: '#0E7490' },
      ],
      booleanKeys: ['enable_reception_tracking_number', 'enable_tracking_onp_numbers', 'enable_suppliers', 'enable_fishery_id', 'enable_ship_id', 'enable_origin_id', 'enable_truck_id', 'is_production', 'enable_invoices', 'enable_quality_control'],
      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    chargeCategoryStore() { return useChargeCategory(); },
    headers() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'start', width: '165px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('tracking_numbers'), key: 'enable_reception_tracking_number', align: 'center', width: '140px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('tracking_onp_numbers_short'), key: 'enable_tracking_onp_numbers', align: 'center', width: '140px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('allow_suppliers'), key: 'enable_suppliers', align: 'center', width: '135px', minWidth: '110px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('fishery'), key: 'enable_fishery_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('ship'), key: 'enable_ship_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('origin'), key: 'enable_origin_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('truck'), key: 'enable_truck_id', align: 'center', width: '120px', minWidth: '100px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('is_production'), key: 'is_production', align: 'center', width: '135px', minWidth: '110px', skeletonType: 'chip', skeletonWidth: 64 },
        { title: this.$t('enable_invoices'), key: 'enable_invoices', align: 'center', width: '135px', minWidth: '110px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('qc_enable_quality_control'), key: 'enable_quality_control', align: 'center', width: '145px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('charges_count'), key: 'charges_count', align: 'center', width: '130px', minWidth: '105px', skeletonType: 'chip', skeletonWidth: 56 },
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
      return { name: '', name_fr: '', name_en: '', name_es: '', description: '', enable_reception_tracking_number: false, enable_tracking_onp_numbers: false, enable_suppliers: false, enable_fishery_id: false, enable_ship_id: false, enable_origin_id: false, enable_truck_id: false, is_production: false, enable_invoices: false, enable_quality_control: false };
    },
    getCellDisplayValue(item, key) {
      if (this.booleanKeys.includes(key)) return item[key] ? this.$t('yes') : this.$t('no');
      if (key === 'charges_count') return String(item.charges_count ?? 0);
      return String(item[key] ?? '');
    },
    getCellSortValue(item, key) {
      if (this.booleanKeys.includes(key)) return item[key] ? 1 : 0;
      if (key === 'charges_count') return Number(item.charges_count || 0);
      return undefined;
    },
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(data);
      if (model !== 'ChargeCategory') return;
      if (isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData)) {
        this.fetchCategories(true);
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();
      const payload = { action, record_id: recordId, record_data: recordData };
      const res = patchUnscopedList(this.categories, payload);
      if (res.needsFullRefresh) {
        this.fetchCategories(true);
        return;
      }
      if (this.chargeCategoryStore.list !== this.categories && Array.isArray(this.chargeCategoryStore.list)) {
        patchUnscopedList(this.chargeCategoryStore.list, payload);
      }
      if (!isLocal && this._isActive && action) {
        const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
        this.triggerSummarySnackbar(
          `${this.$t('charge_category')}: ${actionText}`,
          recordData?.name || recordData?.name_fr || (recordId ? `#${recordId}` : ''),
          action === 'deleted' ? 'error' : '#42A5F5'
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
        const res = await axios.get('/api/charge-categories');
        this.categories = res.data.charge_categories || [];
        this.chargeCategoryStore.list = this.categories;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      if (item) {
        this.form = { name: item.name || '', name_fr: item.name_fr || '', name_en: item.name_en || '', name_es: item.name_es || '', description: item.description || '', enable_reception_tracking_number: !!item.enable_reception_tracking_number, enable_tracking_onp_numbers: !!item.enable_tracking_onp_numbers, enable_suppliers: !!item.enable_suppliers, enable_fishery_id: !!item.enable_fishery_id, enable_ship_id: !!item.enable_ship_id, enable_origin_id: !!item.enable_origin_id, enable_truck_id: !!item.enable_truck_id, is_production: !!item.is_production, enable_invoices: !!item.enable_invoices, enable_quality_control: !!item.enable_quality_control };
      } else { this.form = this.emptyForm(); }
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const displayName = this.form.name || this.form.name_fr || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/charge-categories/${this.editing.id}`, this.form)
          : await axios.post('/api/charge-categories', this.form);
        const saved = res.data?.charge_category || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.categories, payload);
          if (this.chargeCategoryStore.list !== this.categories && Array.isArray(this.chargeCategoryStore.list)) {
            patchUnscopedList(this.chargeCategoryStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'ChargeCategory', ...payload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'charge_category_updated' : 'charge_category_created'), displayName, 'success');
        this.dialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('charge_category_save_error'), 'error');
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
        await axios.delete(`/api/charge-categories/${targetId}`);
        const payload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.categories, payload);
        if (this.chargeCategoryStore.list !== this.categories && Array.isArray(this.chargeCategoryStore.list)) {
          patchUnscopedList(this.chargeCategoryStore.list, payload);
        }
        mitt.emit('model-changed', { model: 'ChargeCategory', ...payload, _local: true });
        this.triggerSummarySnackbar(this.$t('charge_category_deleted'), targetName, 'success');
        this.confirmDeleteDialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('charge_category_delete_error'), 'error');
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
          this.triggerSummarySnackbar(this.$t('copy_reference'), String(text), '#42A5F5');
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
          icon: 'mdi-pencil',
          color: '#42A5F5',
          action: () => this.openDialog(item)
        },
        {
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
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
            title: this.$t('detail_charge_categories'),
            icon: 'mdi-format-list-bulleted-type',
            color: '#42A5F5',
            action: () => this.$router.push({ name: 'detail_charge_categories', query: { category_id: item.id } })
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
            destructive: true,
            shortcut: 'DELETE',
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
.ccm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.ccm-embedded { z-index: auto !important; overflow: visible !important; }
.ccm-hero { background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.ccm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.ccm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.ccm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.ccm-toggle-card { display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; border-radius: 12px; border: 1.5px solid rgba(var(--v-border-color), .12); cursor: pointer; transition: all .2s ease; background: transparent; }
.ccm-toggle-card:hover { border-color: rgba(var(--v-border-color), .25); }
.ccm-toggle-active { border-color: var(--toggle-color) !important; background: color-mix(in srgb, var(--toggle-color) 4%, transparent); }
.ccm-toggle-left { display: flex; align-items: center; gap: 10px; }
.ccm-toggle-icon-wrap { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; transition: background .2s ease; }
.ccm-toggle-info { min-width: 0; }
.ccm-toggle-label { font-size: 13px; font-weight: 600; }
</style>
