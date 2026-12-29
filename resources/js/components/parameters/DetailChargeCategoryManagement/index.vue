<template>
  <v-card class="dccm-card" :elevation="embedded ? 0 : 0" :class="{ 'dccm-embedded': embedded }">
    <div v-if="!embedded" class="dccm-hero">
      <div class="dccm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="dccm-hero-icon">
            <v-icon size="28" color="white">mdi-format-list-checks</v-icon>
          </div>
          <div>
            <div class="dccm-hero-title">{{ $t('detail_charge_category_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_detail_charge_categories_desc') }}</div>
          </div>
        </div>
      </div>
    </div>
    <v-card-text class="pa-4">
      <ErpDataTable
        table-key="param_detail_charge_categories"
        :headers="headers"
        :items="scopedItems"
        :total-records-count="items.length"
        :loading="loading"
        color="#42A5F5"
        :title="$t('detail_charge_category_management')"
        :subtitle="$t('manage_detail_charge_categories_desc')"
        icon="mdi-format-list-checks"
        export-filename="detail_charge_categories"
        :actions-width="120"
        :max-height="embedded ? 'calc(100vh - 340px)' : 'calc(100vh - 300px)'"
        :external-filter-count="selectedChargeCategoryId ? 1 : 0"
        :get-column-value="getCellDisplayValue"
        :get-sort-value="getCellSortValue"
        :can-create="Boolean(selectedChargeCategoryId)"
        :create-label="$t('add_detail_category')"
        @clear-filters="clearExternalFilters"
        @create="openDialog(null)"
      >
        <template #toolbar-left-extra>
          <v-autocomplete
            v-model="selectedChargeCategoryId"
            :items="chargeCategoryOptions"
            :label="$t('charge_category')"
            prepend-inner-icon="mdi-shape-outline"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#42A5F5"
            class="param-parent-filter"
            style="min-width: 220px; max-width: 280px;"
            hide-details
            clearable
          ></v-autocomplete>
        </template>

        <template #toolbar-right-extra>
          <v-btn
            color="#42A5F5"
            variant="flat"
            rounded="pill"
            size="small"
            prepend-icon="mdi-plus"
            class="erp-dt-btn text-white font-weight-bold px-4"
            :disabled="!selectedChargeCategoryId"
            @click="openDialog(null)"
          >
            {{ $t('add_detail_category') }}
          </v-btn>
        </template>

        <template #[`item.charge_category_name`]="{ item }">
          <v-chip color="#42A5F5" size="small" variant="tonal">{{ getCategoryName(item.charge_category_id) }}</v-chip>
        </template>
        <template #[`item.article_type`]="{ item }">
          <v-chip :color="articleTypeColor(item.article_type)" size="small" variant="tonal">{{ item.article_type }}</v-chip>
        </template>
        <template #[`item.fish_type_filter`]="{ item }">
          <v-chip v-if="item.article_type === 'FishType'" :color="fishFilterColor(item.fish_type_filter)" size="small" variant="tonal">{{ $t(item.fish_type_filter || 'all') }}</v-chip>
          <span v-else class="text-grey">-</span>
        </template>
        <template v-for="bk in booleanKeys" :key="bk" #[`item.${bk}`]="{ item }">
          <v-icon :color="item[bk] ? 'success' : 'grey'" size="20">{{ item[bk] ? 'mdi-check-circle' : 'mdi-close-circle-outline' }}</v-icon>
        </template>
        <template #[`item.warehouse_operation`]="{ item }">
          <v-chip v-if="item.warehouse_operation" :color="item.warehouse_operation === 'stock_in' ? 'success' : 'warning'" size="small" variant="tonal">{{ item.warehouse_operation }}</v-chip>
          <span v-else class="text-grey">-</span>
        </template>
        <template #[`item.allowed_stock_regimes`]="{ item }">
          <span v-if="!item.allow_warehouse" class="text-grey">—</span>
          <div v-else-if="getAllowedStockRegimeChips(item).length > 0" class="d-flex align-center justify-center flex-wrap ga-1 py-1">
            <v-chip
              v-for="regime in getAllowedStockRegimeChips(item)"
              :key="'asr-' + item.id + '-' + regime.value"
              :color="regime.color"
              size="x-small"
              variant="tonal"
              class="font-weight-medium"
            >
              <v-icon start size="12">{{ regime.icon }}</v-icon>
              {{ regime.title }}
            </v-chip>
          </div>
          <v-chip v-else color="#42A5F5" size="x-small" variant="tonal" class="font-weight-medium">
            <v-icon start size="12">mdi-warehouse</v-icon>
            {{ $t('all_stock_regimes') }}
          </v-chip>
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
          </div>
        </template>
      </ErpDataTable>
    </v-card-text>

    <!-- CREATE/EDIT DIALOG -->
    <v-dialog v-model="dialog" max-width="720" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(66, 165, 245, 0.12); color: #42A5F5;">
              <v-icon size="22">mdi-format-list-checks</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editing ? $t('edit_detail_category') : $t('add_detail_category') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('detail_charge_categories') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="dialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-row dense>
            <v-col cols="12" sm="4"><v-text-field v-model="form.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="4"><v-text-field v-model="form.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="4"><v-text-field v-model="form.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12" sm="6">
              <v-select v-model="form.article_type" :items="articleTypes" :label="$t('type_article')" prepend-inner-icon="mdi-shape" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto"></v-select>
            </v-col>
            <v-col cols="12" sm="6" v-if="form.article_type === 'FishType'">
              <v-select v-model="form.fish_type_filter" :items="[{title:$t('all'),value:'all'},{title:$t('fresh'),value:'fresh'},{title:$t('frozen'),value:'frozen'}]" :label="$t('fish_type_filter')" variant="outlined" density="compact" rounded="lg" color="#42A5F5" hide-details="auto">
                <template #prepend-inner><v-icon size="18" color="#42A5F5" class="mr-1">mdi-filter-variant</v-icon></template>
              </v-select>
            </v-col>
            <v-col cols="12" sm="6" v-if="form.allow_warehouse">
              <v-select v-model="form.warehouse_operation" :items="warehouseOps" :label="$t('warehouse_operation')" prepend-inner-icon="mdi-warehouse" variant="outlined" density="compact" rounded="lg" color="#42A5F5" clearable hide-details="auto"></v-select>
            </v-col>
            <v-col cols="12" sm="6" v-if="form.allow_warehouse">
              <v-select
                v-model="form.allowed_stock_regimes"
                :items="stockRegimeOptions"
                item-title="title"
                item-value="value"
                :label="$t('allowed_stock_regimes')"
                :hint="$t('allowed_stock_regimes_hint')"
                persistent-hint
                prepend-inner-icon="mdi-warehouse"
                variant="outlined"
                density="compact"
                rounded
                multiple
                chips
                closable-chips
                clearable
                color="#42A5F5"
              >
                <template #chip="{ item, props }">
                  <v-chip
                    v-bind="props"
                    size="small"
                    :color="item.raw?.color || '#42A5F5'"
                    variant="tonal"
                    closable
                    class="font-weight-medium"
                  >
                    <v-icon v-if="item.raw?.icon" start size="14">{{ item.raw.icon }}</v-icon>
                    {{ item.title }}
                  </v-chip>
                </template>
                <template #item="{ item, props }">
                  <v-list-item v-bind="props">
                    <template #prepend>
                      <v-checkbox-btn
                        :model-value="Array.isArray(form.allowed_stock_regimes) && form.allowed_stock_regimes.includes(item.value)"
                        :color="item.raw?.color || '#42A5F5'"
                        density="compact"
                        readonly
                        tabindex="-1"
                        style="pointer-events: none;"
                        class="mr-1"
                      ></v-checkbox-btn>
                      <v-icon :color="item.raw?.color || '#42A5F5'" size="18" class="mr-2">{{ item.raw?.icon || 'mdi-warehouse' }}</v-icon>
                    </template>
                  </v-list-item>
                </template>
              </v-select>
            </v-col>
            <v-col cols="12"><v-textarea v-model="form.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#42A5F5" rows="2" hide-details="auto"></v-textarea></v-col>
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
                  <div class="ccm-toggle-label">{{ $t(toggle.label) }}</div>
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

    <!-- CONFIRM DELETE DIALOG -->
    <v-dialog v-model="confirmDeleteDialog" max-width="440">
      <v-card class="param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(239, 68, 68, 0.12); color: #ef4444; width: 56px; height: 56px;">
            <v-icon size="28">mdi-trash-can-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            {{ $t('confirm_delete_message') }}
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
import { useDetailChargeCategory } from '@/stores/DetailChargeCategory';
import { getStockRegimeOptions, getStockRegimeMeta, normalizeAllowedStockRegimes } from '@/utils/warehouseSelectHelper';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

export default {
  name: 'DetailChargeCategoryManagement',
  components: { ErpDataTable },
  props: { embedded: { type: Boolean, default: false } },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      items: [], loading: false, selectedChargeCategoryId: null,
      dialog: false, editing: null, form: this.emptyForm(), saving: false,
      confirmDeleteDialog: false, deleteTarget: null, deleting: false,
      articleTypes: ['text', 'FishType', 'GuanoType', 'PackageType'],
      warehouseOps: [{ title: 'Stock In', value: 'stock_in' }, { title: 'Stock Out', value: 'stock_out' }],
      booleanKeys: ['allow_weight', 'allow_unit_price', 'allow_price', 'allow_package_type', 'allow_nbr_box', 'allow_warehouse', 'allow_detail_truck_id', 'include_in_invoice'],
      toggleFields: [
        { key: 'allow_weight', label: 'allow_weight', icon: 'mdi-weight-kilogram', activeColor: '#2196F3' },
        { key: 'allow_unit_price', label: 'allow_unit_price', icon: 'mdi-cash', activeColor: '#4CAF50' },
        { key: 'allow_price', label: 'allow_price', icon: 'mdi-currency-usd', activeColor: '#FF9800' },
        { key: 'allow_package_type', label: 'allow_package_type', icon: 'mdi-package-variant', activeColor: '#9C27B0' },
        { key: 'allow_nbr_box', label: 'allow_nbr_box', icon: 'mdi-archive-outline', activeColor: '#607D8B' },
        { key: 'allow_warehouse', label: 'allow_warehouse', icon: 'mdi-warehouse', activeColor: '#009688' },
        { key: 'allow_detail_truck_id', label: 'allow_detail_truck_id', icon: 'mdi-truck', activeColor: '#795548' },
        { key: 'include_in_invoice', label: 'include_in_invoice', icon: 'mdi-file-document-check-outline', activeColor: '#FF5722' },
      ],
      summarySnackbar: { show: false, title: '', detail: '', color: 'success' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    chargeCategoryStore() { return useChargeCategory(); },
    detailStore() { return useDetailChargeCategory(); },
    stockRegimeOptions() {
      return getStockRegimeOptions(this.$t);
    },
    chargeCategoryOptions() {
      return this.chargeCategoryStore.list.map(c => ({ title: c[`name_${this.main.lang?.code || 'en'}`] || c.name || `#${c.id}`, value: c.id }));
    },
    scopedItems() {
      return this.selectedChargeCategoryId
        ? this.items.filter(i => i.charge_category_id === this.selectedChargeCategoryId)
        : this.items;
    },
    headers() {
      return [
        { title: this.$t('charge_category'), key: 'charge_category_name', align: 'center', width: '175px', minWidth: '140px', skeletonType: 'chip', skeletonWidth: 110 },
        { title: this.$t('name_fr'), key: 'name_fr', align: 'start', width: '170px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('name_en'), key: 'name_en', align: 'start', width: '170px', minWidth: '130px', skeletonType: 'text' },
        { title: this.$t('type_article'), key: 'article_type', align: 'center', width: '145px', minWidth: '120px', skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('fish_type_filter'), key: 'fish_type_filter', align: 'center', width: '145px', minWidth: '120px', skeletonType: 'chip', skeletonWidth: 78 },
        { title: this.$t('allow_weight'), key: 'allow_weight', align: 'center', width: '125px', minWidth: '105px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('allow_unit_price'), key: 'allow_unit_price', align: 'center', width: '135px', minWidth: '110px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('allow_price'), key: 'allow_price', align: 'center', width: '125px', minWidth: '105px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('allow_warehouse'), key: 'allow_warehouse', align: 'center', width: '135px', minWidth: '110px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('warehouse_operation'), key: 'warehouse_operation', align: 'center', width: '155px', minWidth: '125px', skeletonType: 'chip', skeletonWidth: 88 },
        { title: this.$t('allowed_stock_regimes'), key: 'allowed_stock_regimes', align: 'center', width: '220px', minWidth: '170px', skeletonType: 'chips', skeletonCount: 2, skeletonWidth: 72 },
        { title: this.$t('include_in_invoice'), key: 'include_in_invoice', align: 'center', width: '145px', minWidth: '115px', skeletonType: 'chip', skeletonWidth: 48 },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: '120px', minWidth: '120px', skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
  },
  watch: {
    'form.allow_warehouse'(val) {
      if (!val) {
        this.form.allowed_stock_regimes = [];
      }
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
      if (model === 'ChargeCategory') {
        if (isBulk) this.fetchItems(true);
        return;
      }
      if (model !== 'DetailChargeCategory') return;
      if (isBulk || (action !== 'deleted' && !recordData)) {
        this.fetchItems(true);
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();
      const payload = { action, record_id: recordId, record_data: recordData };
      patchUnscopedList(this.items, payload);
      if (this.detailStore.list !== this.items && Array.isArray(this.detailStore.list)) {
        patchUnscopedList(this.detailStore.list, payload);
      }
      if (!isLocal && this._isActive && action) {
        const actionText = action === 'created' ? this.$t('created') : action === 'updated' ? this.$t('updated') : this.$t('deleted');
        this.triggerSummarySnackbar(
          `${this.$t('detail_charge_category')}: ${actionText}`,
          recordData?.name_fr || recordData?.name_en || (recordId ? `#${recordId}` : ''),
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
    emptyForm() {
      return { name_fr: '', name_en: '', name_es: '', description: '', article_type: 'text', fish_type_filter: 'all', allow_weight: false, allow_unit_price: false, allow_price: false, allow_package_type: false, allow_nbr_box: false, allow_warehouse: false, allow_detail_truck_id: false, warehouse_operation: null, allowed_stock_regimes: [], include_in_invoice: true, charge_category_id: null };
    },
    getAllowedStockRegimeChips(item) {
      if (!item?.allow_warehouse) return [];
      return normalizeAllowedStockRegimes(item.allowed_stock_regimes)
        .map((regime) => getStockRegimeMeta(regime, this.$t));
    },
    clearExternalFilters() {
      this.selectedChargeCategoryId = null;
    },
    getCategoryName(categoryId) {
      const cat = this.chargeCategoryStore.list.find(c => c.id === categoryId);
      return cat ? (cat[`name_${this.main.lang?.code || 'en'}`] || cat.name || `#${categoryId}`) : `#${categoryId}`;
    },
    getCellDisplayValue(item, key) {
      if (key === 'charge_category_name') return this.getCategoryName(item.charge_category_id);
      if (this.booleanKeys.includes(key)) return item[key] ? this.$t('yes') : this.$t('no');
      if (key === 'article_type') return item.article_type || '';
      if (key === 'fish_type_filter') return item.article_type === 'FishType' ? this.$t(item.fish_type_filter || 'all') : '—';
      if (key === 'warehouse_operation') return item.warehouse_operation || '—';
      if (key === 'allowed_stock_regimes') {
        if (!item.allow_warehouse) return '—';
        const chips = this.getAllowedStockRegimeChips(item);
        return chips.length > 0 ? chips.map(c => c.title) : [this.$t('all_stock_regimes')];
      }
      return String(item[key] ?? '');
    },
    getCellSortValue(item, key) {
      if (this.booleanKeys.includes(key)) return item[key] ? 1 : 0;
      if (key === 'charge_category_name') return this.getCategoryName(item.charge_category_id);
      if (key === 'fish_type_filter') return item.article_type === 'FishType' ? this.$t(item.fish_type_filter || 'all') : '';
      if (key === 'allowed_stock_regimes') {
        if (!item.allow_warehouse) return '';
        const chips = this.getAllowedStockRegimeChips(item);
        return chips.length > 0 ? chips.map(c => c.title).join(', ') : this.$t('all_stock_regimes');
      }
      return undefined;
    },
    articleTypeColor(t) { return { text: 'grey', FishType: 'blue', GuanoType: 'brown', PackageType: 'green' }[t] || 'grey'; },
    fishFilterColor(f) { return { all: '#42A5F5', fresh: 'cyan', frozen: 'indigo' }[f] || 'grey'; },
    async fetchItems(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loading = true;
      try {
        const res = await axios.get('/api/detail-charge-categories');
        this.items = res.data.detail_charge_categories || [];
        this.detailStore.list = this.items;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    openDialog(item) {
      this.editing = item;
      if (item) {
        this.form = {
          ...this.emptyForm(),
          ...item,
          allowed_stock_regimes: normalizeAllowedStockRegimes(item.allowed_stock_regimes),
        };
      } else {
        this.form = this.emptyForm();
        this.form.charge_category_id = this.selectedChargeCategoryId;
      }
      this.dialog = true;
    },
    async save() {
      this.saving = true;
      try {
        const displayName = this.form.name_fr || this.form.name_en || '';
        const wasEdit = Boolean(this.editing);
        const normalizedAllowedRegimes = this.form.allow_warehouse
          ? normalizeAllowedStockRegimes(this.form.allowed_stock_regimes)
          : [];
        const requestPayload = {
          ...this.form,
          allowed_stock_regimes: normalizedAllowedRegimes.length > 0 ? normalizedAllowedRegimes : null,
        };
        const res = wasEdit
          ? await axios.put(`/api/detail-charge-categories/${this.editing.id}`, requestPayload)
          : await axios.post('/api/detail-charge-categories', requestPayload);
        const saved = res.data?.detail_charge_category || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEdit ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.items, payload);
          if (this.detailStore.list !== this.items && Array.isArray(this.detailStore.list)) {
            patchUnscopedList(this.detailStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'DetailChargeCategory', ...payload, _local: true });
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
        await axios.delete(`/api/detail-charge-categories/${targetId}`);
        const payload = { action: 'deleted', record_id: targetId, record_data: null };
        patchUnscopedList(this.items, payload);
        if (this.detailStore.list !== this.items && Array.isArray(this.detailStore.list)) {
          patchUnscopedList(this.detailStore.list, payload);
        }
        mitt.emit('model-changed', { model: 'DetailChargeCategory', ...payload, _local: true });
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
.dccm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.dccm-embedded { z-index: auto !important; overflow: visible !important; }
.dccm-hero { background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.dccm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.dccm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.dccm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.ccm-toggle-card { display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; border-radius: 12px; border: 1.5px solid rgba(var(--v-border-color), .12); cursor: pointer; transition: all .2s ease; }
.ccm-toggle-card:hover { border-color: rgba(var(--v-border-color), .25); }
.ccm-toggle-active { border-color: var(--toggle-color) !important; background: color-mix(in srgb, var(--toggle-color) 4%, transparent); }
.ccm-toggle-left { display: flex; align-items: center; gap: 10px; }
.ccm-toggle-icon-wrap { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; }
.ccm-toggle-label { font-size: 13px; font-weight: 600; }
</style>
