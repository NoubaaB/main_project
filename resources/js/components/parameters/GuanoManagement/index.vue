<template>
  <v-card class="gm-card" elevation="0">
    <!-- Hero Header -->
    <div class="gm-hero">
      <div class="gm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="gm-hero-icon">
            <v-icon size="28" color="white">mdi-leaf</v-icon>
          </div>
          <div>
            <div class="gm-hero-title">{{ $t('guano_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_guano_types') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_guano_types"
        :items="items"
        :headers="headers"
        :loading="loading"
        color="#388E3C"
        :title="$t('guano_management')"
        :subtitle="$t('manage_guano_types')"
        icon="mdi-leaf"
        export-filename="guano_types"
        :actions-width="120"
        :get-column-value="getColumnValue"
        :get-sort-value="getSortValue"
        :can-create="true"
        :create-label="$t('add_guano_type')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#388E3C"
            variant="flat"
            rounded="pill"
            size="small"
            class="erp-dt-btn text-white text-capitalize font-weight-bold px-4"
            prepend-icon="mdi-plus"
            @click="openDialog(null)"
          >
            {{ $t('add_guano_type') }}
          </v-btn>
        </template>

        <template #[`item.image`]="{ item }">
          <v-avatar v-if="item.image" size="32" rounded="lg"><v-img :src="item.image" cover></v-img></v-avatar>
          <span v-else class="text-grey">-</span>
        </template>
        <template #[`item.actions`]="{ item }">
          <div class="param-actions-cell">
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn v-bind="props" icon size="28" variant="tonal" color="#388E3C" class="param-action-btn" @click="openDialog(item)">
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

    <!-- Edit/Add Dialog -->
    <v-dialog v-model="dialog" max-width="600" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(56, 142, 60, 0.15); color: #388E3C;">
                <v-icon size="24">{{ editing ? 'mdi-pencil-box-outline' : 'mdi-plus-circle-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">{{ editing ? $t('edit_guano_type') : $t('add_guano_type') }}</div>
                <div class="param-dialog-subtitle">{{ $t('manage_guano_types') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="dialog = false" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <v-row dense>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.name_in_invoice" :label="$t('name_in_invoice')" prepend-inner-icon="mdi-receipt-text-outline" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.scientific_name" :label="$t('scientific_name')" prepend-inner-icon="mdi-leaf" variant="outlined" density="compact" rounded="lg" color="#388E3C" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6"><v-text-field v-model="form.image" :label="$t('image_url')" variant="outlined" density="compact" rounded="lg" color="#388E3C" prepend-inner-icon="mdi-image-outline" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12"><v-textarea v-model="form.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#388E3C" rows="2" auto-grow hide-details="auto"></v-textarea></v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4" @click="dialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="#388E3C" variant="flat" rounded="lg" class="px-5 text-white font-weight-bold" @click="save" :loading="saving" prepend-icon="mdi-content-save">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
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
            <div class="text-caption text-medium-emphasis" v-if="deleteTarget.scientific_name">{{ deleteTarget.scientific_name }}</div>
          </div>
        </div>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" rounded="lg" color="grey" class="px-4" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn color="error" variant="flat" rounded="lg" class="px-5 font-weight-bold" @click="executeDelete" prepend-icon="mdi-delete">{{ $t('delete') }}</v-btn>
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
      <v-progress-linear :model-value="snackbarProgress" color="#388E3C" height="3" class="mb-2" rounded></v-progress-linear>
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
import { useGuanoType } from '@/stores/GuanoType';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'GuanoManagement',
  components: { ErpDataTable },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      items: [], loading: false,
      dialog: false, editing: null, saving: false,
      form: { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', scientific_name: '', image: '', description: '' },
      deleteDialog: false, deleteTarget: null,
      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    headers() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'start', width: 190, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'start', width: 200, minWidth: 155, skeletonType: 'text' },
        { title: this.$t('image'), key: 'image', align: 'center', width: 95, minWidth: 85, sortable: false, filterable: false, skeletonType: 'avatar' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 120, minWidth: 120, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchItems();
    mitt.on('model-changed', this._onMC);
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
    mitt.off('model-changed', this._onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    _onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      if (model !== 'GuanoType') return;
      if (isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData)) {
        this.fetchItems(true);
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();
      const payload = { action, record_id: recordId, record_data: recordData };
      const res = patchUnscopedList(this.items, payload);
      if (res.needsFullRefresh) {
        this.fetchItems(true);
        return;
      }
      const guanoStore = useGuanoType();
      if (guanoStore.list !== this.items && Array.isArray(guanoStore.list)) {
        patchUnscopedList(guanoStore.list, payload);
      }
      if (!isLocal && this._isActive && action) {
        const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
        this.triggerSummarySnackbar(
          `${this.$t('guano_type')}: ${actionText}`,
          recordData?.name_fr || recordData?.name_en || (recordId ? `#${recordId}` : ''),
          action === 'deleted' ? 'error' : '#388E3C'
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
    getColumnValue(item, key) {
      if (key === 'image') return item.image || '—';
      return item[key] ?? '';
    },
    getSortValue(item, key) {
      if (key === 'image') return item.image ? 1 : 0;
      return undefined;
    },
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const r = await axios.get('/api/guano-types');
        this.items = r.data.guano_types || [];
        useGuanoType().list = this.items;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      this.form = item
        ? { name_fr: item.name_fr, name_en: item.name_en || '', name_es: item.name_es || '', name_in_invoice: item.name_in_invoice || '', scientific_name: item.scientific_name || '', image: item.image || '', description: item.description || '' }
        : { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', scientific_name: '', image: '', description: '' };
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const displayName = this.form.name_fr || this.form.name_en || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/guano-types/${this.editing.id}`, this.form)
          : await axios.post('/api/guano-types', this.form);
        const saved = res.data?.guano_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.items, payload);
          const guanoStore = useGuanoType();
          if (guanoStore.list !== this.items && Array.isArray(guanoStore.list)) {
            patchUnscopedList(guanoStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'GuanoType', ...payload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'guano_type_updated' : 'guano_type_created'), displayName, 'success');
        this.dialog = false;
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), e.response?.data?.message || 'Error', 'error');
      }
      this.saving = false;
    },
    confirmDelete(item) { this.deleteTarget = item; this.deleteDialog = true; },
    async executeDelete() {
      this.deleteDialog = false;
      if (!this.deleteTarget) return;
      const targetId = Number(this.deleteTarget.id);
      const targetName = this.deleteTarget.name_fr || this.deleteTarget.name_en || '';
      try {
        await axios.delete(`/api/guano-types/${targetId}`);
        const payload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.items, payload);
        const guanoStore = useGuanoType();
        if (guanoStore.list !== this.items && Array.isArray(guanoStore.list)) {
          patchUnscopedList(guanoStore.list, payload);
        }
        mitt.emit('model-changed', { model: 'GuanoType', ...payload, _local: true });
        this.triggerSummarySnackbar(this.$t('guano_type_deleted'), targetName, 'success');
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error_occurred'), 'Delete failed', 'error');
      }
      this.deleteTarget = null;
    },
  },
};
</script>

<style scoped>
.gm-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.gm-hero { background: linear-gradient(135deg, #2E7D32 0%, #388E3C 40%, #66BB6A 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.gm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.gm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.gm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
</style>
