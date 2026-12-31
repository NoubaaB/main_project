<template>
  <v-card class="pm-card" elevation="0">
    <!-- Hero Header -->
    <div class="pm-hero">
      <div class="pm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="pm-hero-icon">
            <v-icon size="28" color="white">mdi-package-variant-closed</v-icon>
          </div>
          <div>
            <div class="pm-hero-title">{{ $t('package_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_package_types') }}</div>
          </div>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_package_types"
        :headers="headers"
        :items="items"
        :loading="loading"
        color="#546E7A"
        :title="$t('package_management')"
        :subtitle="$t('manage_package_types')"
        icon="mdi-package-variant-closed"
        export-filename="package_types"
        :actions-width="108"
        :get-column-value="getPackageColumnValue"
        :get-sort-value="getPackageSortValue"
        :search-fields="['name_fr', 'name_en', 'name_es', 'name_in_invoice', 'description', 'size', 'type_emballage']"
        :can-create="true"
        :create-label="$t('add_package_type')"
        @create="openDialog(null)"
      >
        <template #toolbar-right-extra>
          <v-btn
            color="#546E7A"
            variant="flat"
            rounded="pill"
            size="small"
            class="param-add-btn text-white text-capitalize font-weight-bold px-4"
            prepend-icon="mdi-plus"
            @click="openDialog(null)"
          >
            {{ $t('add_package_type') }}
          </v-btn>
        </template>

        <template v-slot:[`item.actions`]="{ item }">
          <div class="param-actions-cell">
            <v-tooltip :text="$t('edit')" location="top">
              <template #activator="{ props }">
                <v-btn
                  v-bind="props"
                  icon
                  size="28"
                  variant="tonal"
                  color="#546E7A"
                  class="param-action-btn"
                  @click="openDialog(item)"
                >
                  <v-icon size="15">mdi-pencil</v-icon>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip :text="$t('delete')" location="top">
              <template #activator="{ props }">
                <v-btn
                  v-bind="props"
                  icon
                  size="28"
                  variant="tonal"
                  color="error"
                  class="param-action-btn param-action-delete"
                  @click="confirmDelete(item)"
                >
                  <v-icon size="15">mdi-delete-outline</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- Edit/Add Package Dialog -->
    <v-dialog v-model="dialog" max-width="680" persistent scrollable>
      <v-card class="rounded-2xl param-dialog-card">
        <!-- Header -->
        <div class="param-dialog-header d-flex align-center justify-space-between pa-5 pb-3">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon" style="background: rgba(84, 110, 122, 0.14); color: #546E7A;">
              <v-icon size="22">mdi-package-variant-closed</v-icon>
            </div>
            <div>
              <div class="param-dialog-title-text">{{ editing ? $t('edit_package_type') : $t('add_package_type') }}</div>
              <div class="param-dialog-subtitle-text">{{ $t('manage_package_types') }}</div>
            </div>
          </div>
          <v-btn icon="mdi-close" variant="text" size="small" rounded="lg" @click="dialog = false"></v-btn>
        </div>
        <v-divider></v-divider>

        <v-card-text class="param-dialog-body pa-6">
          <v-row dense>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_fr"
                :label="$t('name_fr')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_en"
                :label="$t('name_en')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_es"
                :label="$t('name_es')"
                prepend-inner-icon="mdi-translate"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.name_in_invoice"
                :label="$t('name_in_invoice')"
                prepend-inner-icon="mdi-receipt-text-outline"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.size"
                :label="$t('size')"
                prepend-inner-icon="mdi-ruler-square"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.type_emballage"
                :label="$t('packaging_type')"
                prepend-inner-icon="mdi-package-variant"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                class="mb-2"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea
                v-model="form.description"
                :label="$t('description')"
                prepend-inner-icon="mdi-text"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#546E7A"
                rows="2"
                hide-details="auto"
                class="mb-2"
              ></v-textarea>
            </v-col>
          </v-row>
        </v-card-text>

        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="dialog = false" variant="tonal" color="grey-darken-1" rounded="lg">{{ $t('cancel') }}</v-btn>
          <v-btn color="#546E7A" variant="flat" rounded="lg" prepend-icon="mdi-content-save" @click="save" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-2xl param-dialog-card">
        <div class="pa-5 pb-3 d-flex align-center ga-3">
          <div class="param-dialog-icon" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
            <v-icon size="24">mdi-alert-circle-outline</v-icon>
          </div>
          <div>
            <div class="text-h6 font-weight-bold" style="line-height: 1.2;">{{ $t('confirm_delete') }}</div>
            <div class="text-caption text-medium-emphasis">{{ $t('cannot_be_undone') || 'This action cannot be undone' }}</div>
          </div>
        </div>
        <v-divider></v-divider>
        <v-card-text class="pa-5 text-body-2">
          {{ $t('confirm_delete_message') }}
          <div v-if="deleteTarget" class="mt-2 font-weight-bold pa-2 rounded-lg" style="background: rgba(var(--v-border-color), 0.05); color: #546E7A;">
            "{{ deleteTarget['name_' + main.lang.short] || deleteTarget.name_fr || deleteTarget.name_en }}"
          </div>
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions class="param-dialog-actions pa-4 px-6 d-flex align-center justify-end ga-2">
          <v-btn @click="deleteDialog = false" variant="tonal" color="grey-darken-1" rounded="lg">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="lg" prepend-icon="mdi-delete" @click="executeDelete">{{ $t('delete') }}</v-btn>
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
      <v-progress-linear :model-value="snackbarProgress" color="#546E7A" height="3" class="mb-2" rounded></v-progress-linear>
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
import { useAuth } from '@/stores/Auth';
import { usePackageType } from '@/stores/PackageType';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'PackageManagement',
  components: { ErpDataTable },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      _wsDirty: false,
      items: [], loading: false,
      dialog: false, editing: null, saving: false,
      form: { name_fr: '', name_en: '', name_es: '', name_in_invoice: '', size: '', description: '', type_emballage: '' },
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
        { title: this.$t('name_fr'), key: 'name_fr', align: 'center', width: 160, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'center', width: 160, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_es'), key: 'name_es', align: 'center', width: 160, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'center', width: 170, minWidth: 160, skeletonType: 'text' },
        { title: this.$t('size'), key: 'size', align: 'center', width: 100, minWidth: 90, skeletonType: 'text', skeletonWidth: 48 },
        { title: this.$t('packaging_type'), key: 'type_emballage', align: 'center', width: 150, minWidth: 140, skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 108, minWidth: 108, skeletonType: 'actions', skeletonCount: 2 },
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
    if (!this._hasLoaded || this._wsDirty || hasMissedWsSince(this._lastWsSeq)) {
      this._wsDirty = false;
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
    _onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      const isOtherActor = Number(d.actor_id || 0) !== Number(useAuth().user?.id || 0);
      if (model === 'PackageType') {
        if (isBulk || isBulkSummary || (requiresRefresh && !recordId) || (action !== 'deleted' && !recordData)) {
          if (this._isActive) {
            this.fetchItems(true);
          } else {
            this._wsDirty = true;
          }
          if (!isLocal && this._isActive && isOtherActor) {
            const actor = d.user_name || this.$t('system');
            this.triggerSummarySnackbar(
              `${this.$t('realtime_sync')}: ${this.$t('package_type')}`,
              this.$t('ai_snackbar_updated_by', { user: actor }),
              '#546E7A'
            );
          }
          return;
        }
        this._lastWsSeq = getWsReconnectSeq();
        const payload = { action, record_id: recordId, record_data: recordData };
        const res = patchUnscopedList(this.items, payload);
        if (res.needsFullRefresh) {
          if (this._isActive) this.fetchItems(true);
          else this._wsDirty = true;
          return;
        }
        const pkgStore = usePackageType();
        if (pkgStore.list !== this.items && Array.isArray(pkgStore.list)) {
          patchUnscopedList(pkgStore.list, payload);
        }
        if (!isLocal && this._isActive && action && isOtherActor) {
          const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
          this.triggerSummarySnackbar(
            `${this.$t('package_type')}: ${actionText}`,
            recordData?.name_fr || recordData?.name_en || (recordId ? `#${recordId}` : ''),
            action === 'deleted' ? 'error' : '#546E7A'
          );
        }
      }
    },
    getPackageColumnValue(item, key) {
      const val = item[key];
      return val === null || val === undefined ? '' : val;
    },
    getPackageSortValue(item, key) {
      if (key === 'size') {
        const s = item.size !== null && item.size !== undefined ? String(item.size).trim() : '';
        if (s !== '' && /^-?\d+(\.\d+)?$/.test(s)) return Number(s);
        return s;
      }
      return undefined;
    },
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const r = await axios.get('/api/package-types');
        this.items = r.data.package_types || [];
        usePackageType().list = this.items;
        this._hasLoaded = true;
        this._wsDirty = false;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      this.form = item
        ? {
            name_fr: item.name_fr,
            name_en: item.name_en || '',
            name_es: item.name_es || '',
            name_in_invoice: item.name_in_invoice || '',
            size: item.size || '',
            description: item.description || '',
            type_emballage: item.type_emballage || '',
          }
        : {
            name_fr: '',
            name_en: '',
            name_es: '',
            name_in_invoice: '',
            size: '',
            description: '',
            type_emballage: '',
          };
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const payload = {
          ...this.form,
          size: this.form.size !== null && this.form.size !== undefined ? String(this.form.size) : '',
        };
        const displayName = this.form.name_fr || this.form.name_en || '';
        const wasEdit = Boolean(this.editing);
        const res = wasEdit
          ? await axios.put(`/api/package-types/${this.editing.id}`, payload)
          : await axios.post('/api/package-types', payload);
        const saved = res.data?.package_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const wsPayload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.items, wsPayload);
          const pkgStore = usePackageType();
          if (pkgStore.list !== this.items && Array.isArray(pkgStore.list)) {
            patchUnscopedList(pkgStore.list, wsPayload);
          }
          mitt.emit('model-changed', { model: 'PackageType', ...wsPayload, _local: true });
        }
        this.triggerSummarySnackbar(this.$t(wasEdit ? 'package_type_updated' : 'package_type_created'), displayName, 'success');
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
        await axios.delete(`/api/package-types/${targetId}`);
        const wsPayload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.items, wsPayload);
        const pkgStore = usePackageType();
        if (pkgStore.list !== this.items && Array.isArray(pkgStore.list)) {
          patchUnscopedList(pkgStore.list, wsPayload);
        }
        mitt.emit('model-changed', { model: 'PackageType', ...wsPayload, _local: true });
        this.triggerSummarySnackbar(this.$t('package_type_deleted'), targetName, 'success');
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
.pm-card { border-radius: 20px !important; overflow: visible; font-family: 'Inter', sans-serif; }
.pm-hero { background: linear-gradient(135deg, #37474F 0%, #546E7A 40%, #78909C 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.pm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.pm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.pm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
