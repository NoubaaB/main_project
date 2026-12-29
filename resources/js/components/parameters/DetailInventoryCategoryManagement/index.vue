<template>
  <v-card class="dicm-card" elevation="0">
    <div class="dicm-hero">
      <div class="dicm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="dicm-hero-icon">
            <v-icon size="28" color="white">mdi-clipboard-text-clock-outline</v-icon>
          </div>
          <div>
            <div class="dicm-hero-title">{{ $t('detail_inventory_category_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_detail_inventory_categories_desc') }}</div>
          </div>
        </div>
      </div>
    </div>
    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_detail_inventory_categories"
        :items="items"
        :headers="headers"
        :loading="loading"
        color="#6D4C41"
        :title="$t('detail_inventory_category_management')"
        :subtitle="$t('manage_detail_inventory_categories_desc')"
        icon="mdi-clipboard-text-clock-outline"
        export-filename="detail_inventory_categories"
        :actions-width="120"
        :get-column-value="getCellDisplayValue"
        :get-sort-value="getSortValue"
        :can-create="true"
        :create-label="$t('add_detail_category')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#6D4C41"
            variant="flat"
            rounded="pill"
            size="small"
            class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
            prepend-icon="mdi-plus"
            @click="openDialog(null)"
          >
            {{ $t('add_detail_category') }}
          </v-btn>
        </template>

        <template #[`item.article_type`]="{ item }">
          <v-chip :color="articleTypeColor(item.article_type)" size="small" variant="tonal" class="font-weight-bold">{{ item.article_type }}</v-chip>
        </template>
        <template #[`item.fish_type_filter`]="{ item }">
          <v-chip v-if="item.article_type === 'FishType'" :color="fishFilterColor(item.fish_type_filter)" size="small" variant="tonal">{{ $t(item.fish_type_filter || 'all') }}</v-chip>
          <span v-else class="text-grey">-</span>
        </template>
        <template v-for="bk in booleanKeys" :key="bk" #[`item.${bk}`]="{ item }">
          <v-icon :color="item[bk] ? 'success' : 'grey'" size="20">{{ item[bk] ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}</v-icon>
        </template>
        <template #[`item.warehouse_operation`]="{ item }">
          <v-chip v-if="item.warehouse_operation" :color="item.warehouse_operation === 'stock_in' ? 'success' : 'warning'" size="small" variant="tonal" class="font-weight-bold">{{ item.warehouse_operation }}</v-chip>
          <span v-else class="text-grey">-</span>
        </template>
        <template #[`item.actions`]="{ item }">
          <div class="param-actions-cell">
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#6D4C41" class="param-action-btn" @click="openDialog(item)">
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
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <v-dialog v-model="dialog" max-width="700" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(109, 76, 65, 0.15); color: #6D4C41;">
                <v-icon size="24">{{ editing ? 'mdi-pencil-box-outline' : 'mdi-plus-circle-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">{{ editing ? $t('edit_detail_category') : $t('add_detail_category') }}</div>
                <div class="param-dialog-subtitle">{{ $t('manage_detail_inventory_categories_desc') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="dialog = false" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <v-row dense>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#6D4C41" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#6D4C41" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#6D4C41" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6">
              <v-select v-model="form.article_type" :items="articleTypes" :label="$t('type_article')" prepend-inner-icon="mdi-shape" variant="outlined" density="compact" rounded="lg" color="#6D4C41" hide-details="auto"></v-select>
            </v-col>
            <v-col cols="12" sm="6" v-if="form.article_type === 'FishType'">
              <v-select v-model="form.fish_type_filter" :items="[{title:$t('all'),value:'all'},{title:$t('fresh'),value:'fresh'},{title:$t('frozen'),value:'frozen'}]" :label="$t('fish_type_filter')" variant="outlined" density="compact" rounded="lg" color="#6D4C41" prepend-inner-icon="mdi-filter-variant" hide-details="auto"></v-select>
            </v-col>
            <v-col cols="12" sm="6" v-if="form.allow_warehouse">
              <v-select v-model="form.warehouse_operation" :items="warehouseOps" :label="$t('warehouse_operation')" prepend-inner-icon="mdi-warehouse" variant="outlined" density="compact" rounded="lg" color="#6D4C41" style="color:#6D4C41" clearable hide-details="auto"></v-select>
            </v-col>
            <v-col cols="12"><v-textarea v-model="form.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#6D4C41" rows="2" auto-grow hide-details="auto"></v-textarea></v-col>
          </v-row>
          <v-divider class="my-4"></v-divider>
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#6D4C41" class="mr-2" size="20">mdi-toggle-switch-outline</v-icon>
            {{ $t('enabled_fields') }}
          </div>
          <v-row dense>
            <v-col cols="12" sm="6" v-for="toggle in toggleFields" :key="toggle.key">
              <div class="ccm-toggle-card rounded-lg pa-2 border d-flex align-center justify-space-between cursor-pointer" :class="{ 'ccm-toggle-active': form[toggle.key] }" :style="{ '--toggle-color': form[toggle.key] ? toggle.activeColor : 'transparent' }" @click="form[toggle.key] = !form[toggle.key]">
                <div class="d-flex align-center ga-2">
                  <div class="ccm-toggle-icon-wrap" :style="{ background: form[toggle.key] ? toggle.activeColor + '1A' : 'rgba(var(--v-border-color), .06)' }">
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
          <v-btn color="#6D4C41" variant="flat" rounded="lg" class="px-5 text-white font-weight-bold" @click="save" :loading="saving" prepend-icon="mdi-content-save">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="confirmDeleteDialog" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(244, 67, 54, 0.12); color: #f44336; width: 56px; height: 56px;">
            <v-icon size="32">mdi-alert-circle-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('confirm_delete_message') }}
          </div>
          <div v-if="deleteTarget" class="pa-3 rounded-lg text-left" style="background: rgba(244,67,54,.06); border: 1px solid rgba(244, 67, 54, 0.15);">
            <div class="font-weight-bold">{{ deleteTarget.name_fr || deleteTarget.name_en || deleteTarget.name_es }}</div>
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
      <v-progress-linear :model-value="snackbarProgress" color="#6D4C41" height="3" class="mb-2" rounded></v-progress-linear>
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
import { useMain } from '@/stores/Main';
import { useDetailInventoryCategory } from '@/stores/DetailInventoryCategory';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'DetailInventoryCategoryManagement',
  components: { ErpDataTable },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      items: [], loading: false,
      dialog: false, editing: null, form: this.emptyForm(), saving: false,
      confirmDeleteDialog: false, deleteTarget: null, deleting: false,
      articleTypes: ['text', 'FishType', 'GuanoType', 'PackageType'],
      warehouseOps: [{ title: 'Stock In', value: 'stock_in' }, { title: 'Stock Out', value: 'stock_out' }],
      booleanKeys: ['allow_weight', 'allow_unit_price', 'allow_price', 'allow_package_type', 'allow_nbr_box', 'allow_warehouse'],
      toggleFields: [
        { key: 'allow_weight', label: 'allow_weight', icon: 'mdi-weight-kilogram', activeColor: '#2196F3' },
        { key: 'allow_unit_price', label: 'allow_unit_price', icon: 'mdi-cash', activeColor: '#4CAF50' },
        { key: 'allow_price', label: 'allow_price', icon: 'mdi-currency-usd', activeColor: '#FF9800' },
        { key: 'allow_package_type', label: 'allow_package_type', icon: 'mdi-package-variant', activeColor: '#9C27B0' },
        { key: 'allow_nbr_box', label: 'allow_nbr_box', icon: 'mdi-archive-outline', activeColor: '#607D8B' },
        { key: 'allow_warehouse', label: 'allow_warehouse', icon: 'mdi-warehouse', activeColor: '#009688' },
      ],
      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    headers() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: 185, minWidth: 145, skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: 185, minWidth: 145, skeletonType: 'text' },
        { title: this.$t('type_article'), key: 'article_type', align: 'center', width: 140, minWidth: 115, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('fish_type_filter'), key: 'fish_type_filter', align: 'center', width: 145, minWidth: 120, skeletonType: 'chip', skeletonWidth: 78 },
        { title: this.$t('allow_weight'), key: 'allow_weight', align: 'center', width: 125, minWidth: 105, skeletonType: 'chip', skeletonWidth: 52 },
        { title: this.$t('allow_unit_price'), key: 'allow_unit_price', align: 'center', width: 135, minWidth: 115, skeletonType: 'chip', skeletonWidth: 52 },
        { title: this.$t('allow_price'), key: 'allow_price', align: 'center', width: 125, minWidth: 105, skeletonType: 'chip', skeletonWidth: 52 },
        { title: this.$t('allow_warehouse'), key: 'allow_warehouse', align: 'center', width: 140, minWidth: 115, skeletonType: 'chip', skeletonWidth: 52 },
        { title: this.$t('warehouse_operation'), key: 'warehouse_operation', align: 'center', width: 155, minWidth: 125, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 120, minWidth: 120, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchItems();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchItems(true);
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
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(data);
      if (model !== 'DetailInventoryCategory') return;
      if (isBulk || (action !== 'deleted' && !recordData)) {
        this.fetchItems(true);
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();
      const payload = { action, record_id: recordId, record_data: recordData };
      patchUnscopedList(this.items, payload);
      const dicStore = useDetailInventoryCategory();
      if (dicStore.list !== this.items && Array.isArray(dicStore.list)) {
        patchUnscopedList(dicStore.list, payload);
      }
      if (!isLocal && this._isActive && action) {
        const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
        this.triggerSummarySnackbar(
          `${this.$t('detail_inventory_category')}: ${actionText}`,
          recordData?.name_fr || recordData?.name_en || (recordId ? `#${recordId}` : ''),
          action === 'deleted' ? 'error' : '#6D4C41'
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
    emptyForm() {
      return { name_fr: '', name_en: '', name_es: '', description: '', article_type: 'text', fish_type_filter: 'all', allow_weight: false, allow_unit_price: false, allow_price: false, allow_package_type: false, allow_nbr_box: false, allow_warehouse: false, warehouse_operation: null };
    },
    getCellDisplayValue(item, key) {
      if (this.booleanKeys.includes(key)) return item[key] ? this.$t('yes') : this.$t('no');
      if (key === 'article_type') return item.article_type || '—';
      if (key === 'fish_type_filter') return item.article_type === 'FishType' ? this.$t(item.fish_type_filter || 'all') : '—';
      if (key === 'warehouse_operation') return item.warehouse_operation || '—';
      return item[key] ?? '';
    },
    getSortValue(item, key) {
      if (this.booleanKeys.includes(key)) return Boolean(item[key]);
      if (key === 'fish_type_filter') return item.article_type === 'FishType' ? this.$t(item.fish_type_filter || 'all') : null;
      if (key === 'warehouse_operation') return item.warehouse_operation || null;
      return undefined;
    },
    articleTypeColor(t) { return { text: 'grey', FishType: '#1565C0', GuanoType: '#6D4C41', PackageType: '#388E3C' }[t] || 'grey'; },
    fishFilterColor(f) { return { all: '#6D4C41', fresh: '#00838F', frozen: '#1565C0' }[f] || 'grey'; },
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const res = await axios.get('/api/detail-inventory-categories');
        this.items = res.data.detail_inventory_categories || [];
        useDetailInventoryCategory().list = this.items;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      if (item) { this.form = { ...item }; }
      else { this.form = this.emptyForm(); }
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const displayName = this.form.name_fr || this.form.name_en || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/detail-inventory-categories/${this.editing.id}`, this.form)
          : await axios.post('/api/detail-inventory-categories', this.form);
        const saved = res.data?.detail_inventory_category || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.items, payload);
          const dicStore = useDetailInventoryCategory();
          if (dicStore.list !== this.items && Array.isArray(dicStore.list)) {
            patchUnscopedList(dicStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'DetailInventoryCategory', ...payload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'detail_category_updated' : 'detail_category_created'), displayName, 'success');
        this.dialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), this.$t('detail_category_save_error'), 'error');
      }
      this.saving = false;
    },
    confirmDelete(item) { this.deleteTarget = item; this.confirmDeleteDialog = true; },
    async executeDelete() {
      if (!this.deleteTarget) return;
      this.deleting = true;
      const targetId = Number(this.deleteTarget.id);
      const targetName = this.deleteTarget.name_fr || this.deleteTarget.name_en || '';
      try {
        await axios.delete(`/api/detail-inventory-categories/${targetId}`);
        const payload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.items, payload);
        const dicStore = useDetailInventoryCategory();
        if (dicStore.list !== this.items && Array.isArray(dicStore.list)) {
          patchUnscopedList(dicStore.list, payload);
        }
        mitt.emit('model-changed', { model: 'DetailInventoryCategory', ...payload, _local: true });
        this.triggerSummarySnackbar(this.$t('detail_category_deleted'), targetName, 'success');
        this.confirmDeleteDialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), 'Delete failed', 'error');
      }
      this.deleting = false;
      this.deleteTarget = null;
    },
  },
};
</script>

<style scoped>
.dicm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.dicm-hero { background: linear-gradient(135deg, #4E342E 0%, #6D4C41 40%, #8D6E63 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.dicm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.dicm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.dicm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.ccm-toggle-card { display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; border-radius: 12px; border: 1.5px solid rgba(var(--v-border-color), .12); cursor: pointer; transition: all .2s ease; }
.ccm-toggle-card:hover { border-color: rgba(var(--v-border-color), .25); }
.ccm-toggle-active { border-color: var(--toggle-color) !important; background: color-mix(in srgb, var(--toggle-color) 4%, transparent); }
.ccm-toggle-left { display: flex; align-items: center; gap: 10px; }
.ccm-toggle-icon-wrap { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; }
.ccm-toggle-label { font-size: 13px; font-weight: 600; }
</style>
