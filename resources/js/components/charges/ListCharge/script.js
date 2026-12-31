import { toRaw } from 'vue';
import axios from 'axios';
import { gqlGetCharges } from '@/services/appGraphql.js';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { useCompanySettings } from '@/stores/CompanySettings';
import { useSupplier } from '@/stores/Supplier';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useFishFamily } from '@/stores/FishFamily';
import { useFishType } from '@/stores/FishType';
import { useGuanoType } from '@/stores/GuanoType';
import { usePackageType } from '@/stores/PackageType';
import { useWarehouse } from '@/stores/Warehouse';
import { useFishProcessType } from '@/stores/FishProcessType';
import mitt from '@/plugins/mitt.js';
import * as XLSX from 'xlsx';
import {
  createListWorker,
  extractAdvFilterOptions,
  filterDetailsForItem,
  computeDetailTotalsForItems,
  getDetailMatchKey,
} from '@/utils/listDataWorker.js';
import TableEmptyState from '@/components/common/TableEmptyState.vue';
import { getDatePresetRange, detectMatchingPreset, getDatePresetOptions } from '@/utils/datePresets.js';
import {
  patchDateScopedList,
  patchLinkedInvoiceRefs,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
  extractWsPayload,
} from '@/utils/wsTablePatch.js';
import { summarizeRecordQc, QC_ACCENT } from '@/utils/qcEvaluation';
export default {
  name: 'ListCharge',
  components: {
    TableEmptyState,
  },
  data() {
    const range = getDatePresetRange('this_week');
    const start = range ? range.start : new Date();
    const end = range ? range.end : new Date();
    return {
      charges: [], loading: false, selected: [],
      _isActive: true,
      _hasLoaded: false,
      _skipInitialActivated: false,
      _suppressNextDateRangeFetch: false,
      _lastRequestedRangeKey: '',
      _fetchInFlight: null,
      _fetchInFlightKey: '',
      _fetchSeq: 0,
      _lastWsSeq: 0,
      _wsDirty: false,
      _closedYearsLoadedAt: 0,
      showBulkEdit: false,
      tableModuleKey: 'charge',
      moduleColor: '#42A5F5',
      dateRange: [start, end], dateMenu: false,
      datePreset: 'this_week',
      colFilters: {}, colSorts: [], pinState: {},
      expanded: {},
      showAdvanced: false, showInvoice: false,
      invoiceStatusFilter: 'all',
      priceMismatchOnly: false,
      _lastEvaluatedPriceVersion: '',
      recentlyInvoicedIds: {},
      _recentlyInvoicedTimers: {},
      advFilter: {
        articleTypes: [],
        articleType: null,
        fishFamilies: [],
        fishFreshFrozen: [],
        fishProcessTypes: [],
        fishTypes: [],
        guanoTypes: [],
        packageTypes: [],
        warehouses: []
      },
      workerAdvOptions: null,
      invForm: { date: null, type_invoice: 'local', trackingNumbers: [], trackingInput: '', tax_percentage: 0, openPaymentOrderAfterSave: false },
      invTaxOverridden: false,
      invChecking: false,
      paymentOrderDialogOpen: false,
      paymentOrderInitialInvoices: [],
      summarySnackbar: { show: false, title: '', tracking: '', supplier: '', weight: '', subtotalHt: '', tvaRate: 0, tvaAmount: '', totalTtc: '', dueDate: '', createdSupplierInvoice: null, isError: false },
      snackbarProgress: 100,
      snackbarTimer: null,
      deleteDialog: false, deleting: false, deleteId: null, deleteBulk: false,
      filterMenus: {},
      columnOrder: null, // will be initialized from allHeaders keys
      dragCol: null, dragOverCol: null,
      colWidths: {},
      chartMode: 'daily',
      closedYears: [],
      searchQuery: '',
      workerFilteredIds: null,
      workerTotals: null,
      workerCategoryStats: null,
      workerChartBuckets: null,
      workerFilterOptions: {},
      workerFilterOptionCounts: {},
      workerHasDetailFilter: false,
      workerFilteredDetailIdsByParent: null,
      workerFilteredDetailStatsByParent: null,
      workerDetailTotals: null,
      workerDetailStatsByParent: null,
      _detailFilterVersion: 0,
      isWorkerFiltering: false,
    };
  },
  computed: {
    main() { return useMain() },
    canCreateCharge() {
      return useAuth().hasPermission('charges.create');
    },
    canViewQc() {
      return useAuth().hasPermission('quality_control.view');
    },
    canCreateQc() {
      return useAuth().hasPermission('quality_control.create');
    },
    canCreatePaymentOrder() {
      const auth = useAuth();
      return auth.hasPermission('supplier_invoices.create') || auth.hasPermission('supplier_invoices.settlement');
    },
    csStore() { return useCompanySettings() },
    supplierStore() { return useSupplier() },
    currentLang() { return useMain().lang?.code || 'en' },
    currentCurrency() { return useMain().currency || 'Dh' },
    isDarkTheme() { return Boolean(useMain().is_dark) },
    cats() { return useChargeCategory().list },
    fishFamilies() { return useFishFamily().list },
    fishTypeStore() { return useFishType() },
    fishTypes() { return this.fishTypeStore.list },
    guanoTypeStore() { return useGuanoType() },
    guanoTypes() { return this.guanoTypeStore.list },
    packageTypeStore() { return usePackageType() },
    packageTypes() { return this.packageTypeStore.list },
    allWarehouses() { return useWarehouse().list },
    warehouses() { return useWarehouse().merchandiseWarehouses },
    fishProcessTypes() { return useFishProcessType().list },
    fishFamilyById() {
      const m = new Map();
      for (const f of (this.fishFamilies || [])) {
        if (f && f.id != null) m.set(Number(f.id), f);
      }
      return m;
    },
    fishTypeById() {
      const m = new Map();
      for (const ft of (this.fishTypes || [])) {
        if (ft && ft.id != null) m.set(Number(ft.id), ft);
      }
      return m;
    },
    guanoTypeById() {
      const m = new Map();
      for (const gt of (this.guanoTypes || [])) {
        if (gt && gt.id != null) m.set(Number(gt.id), gt);
      }
      return m;
    },
    fishProcessTypeById() {
      const m = new Map();
      for (const p of (this.fishProcessTypes || [])) {
        if (p && p.id != null) m.set(Number(p.id), p);
      }
      return m;
    },
    today() { return new Date().toISOString().slice(0, 10) },
    datePresetOptions() { return getDatePresetOptions(this.$t); },
    dateRangeVC: { get() { return { start: this.dateRange[0], end: this.dateRange[1] || this.dateRange[0] } }, set(v) { if (v && v.start && v.end) this.dateRange = [v.start, v.end] } },
    catName() { return (id) => { const l = this.currentLang; const c = this.cats.find(x => x.id === id); return c ? (c[`name_${l}`] || c.name || `#${id}`) : `#${id}` } },
    selectedSet() { return new Set(this.selected || []) },
    selectAll: {
      get() {
        const total = this.colFilteredItems?.length || 0;
        return total > 0 && (this.selected?.length || 0) === total;
      },
      set(val) {
        if (val) {
          this.selected = (this.colFilteredItems || []).map(c => c.id);
        } else {
          this.selected = [];
        }
      }
    },
    activeFilterCount() {
      let count = 0;
      if (this.searchQuery && this.searchQuery.trim()) count++;
      if (this.invoiceStatusFilter !== 'all') count++;
      if (this.priceMismatchOnly) count++;
      if (this.colFilters) {
        Object.values(this.colFilters).forEach(v => {
          if (Array.isArray(v) && v.length) count += v.length;
        });
      }
      count += this.activeAdvFilterCount;
      return count;
    },
    activeAdvFilterCount() {
      if (!this.advFilter) return 0;
      const af = this.advFilter;
      let count = 0;
      if (af.articleTypes?.length) count += af.articleTypes.length;
      else if (af.articleType) count++;
      if (af.warehouses?.length) count += af.warehouses.length;
      if (af.fishFamilies?.length) count += af.fishFamilies.length;
      if (af.fishFreshFrozen?.length) count += af.fishFreshFrozen.length;
      if (af.fishProcessTypes?.length) count += af.fishProcessTypes.length;
      if (af.fishTypes?.length) count += af.fishTypes.length;
      if (af.guanoTypes?.length) count += af.guanoTypes.length;
      if (af.packageTypes?.length) count += af.packageTypes.length;
      return count;
    },
    isAnyListFilterActive() {
      if (this.activeAdvFilterCount > 0) return true;
      if (this.searchQuery && String(this.searchQuery).trim().length > 0) return true;
      if (this.invoiceStatusFilter && this.invoiceStatusFilter !== 'all') return true;
      if (this.priceMismatchOnly) return true;
      if (this.colFilters && typeof this.colFilters === 'object') {
        const vals = Object.values(this.colFilters);
        for (let i = 0; i < vals.length; i++) {
          const v = vals[i];
          if (Array.isArray(v) ? v.length > 0 : (v !== null && v !== undefined && String(v).trim() !== '')) {
            return true;
          }
        }
      }
      return false;
    },
    dynamicAdvOptions() {
      if (this.workerAdvOptions) {
        return this.workerAdvOptions;
      }
      const items = this.charges || [];
      if (items.length > 100) {
        return {
          articleTypes: [],
          warehouses: [],
          fishFamilies: [],
          fishFreshFrozen: [],
          fishProcessTypes: [],
          fishTypes: [],
          guanoTypes: [],
          packageTypes: []
        };
      }
      return extractAdvFilterOptions(
        items,
        this.advFilter || {},
        {
          fishFamilies: this.fishFamilies,
          fishTypes: this.fishTypes,
          fishProcessTypes: this.fishProcessTypes,
          guanoTypes: this.guanoTypes,
          packageTypes: this.packageTypes,
          warehouses: this.warehouses,
        },
        this.currentLang
      );
    },
    articleTypeOptions() {
      return this.dynamicAdvOptions?.articleTypes || [];
    },
    warehouseOptions() {
      const opts = this.dynamicAdvOptions?.warehouses || [];
      const allList = this.allWarehouses || [];
      if (!allList.length) return opts;
      const merchIds = new Set((this.warehouses || []).map(w => Number(w.id)));
      return opts.filter(o => merchIds.has(Number(o.value)));
    },
    fishFamilyOptions() {
      return this.dynamicAdvOptions?.fishFamilies || [];
    },
    fishFreshFrozenOptions() {
      return this.dynamicAdvOptions?.fishFreshFrozen || [];
    },
    fishProcessTypeOptions() {
      return this.dynamicAdvOptions?.fishProcessTypes || [];
    },
    fishTypeOptions() {
      return this.dynamicAdvOptions?.fishTypes || [];
    },
    guanoTypeOptions() {
      return this.dynamicAdvOptions?.guanoTypes || [];
    },
    packageTypeOptions() {
      return this.dynamicAdvOptions?.packageTypes || [];
    },
    allHeaders() {
      return [
        { title: '', key: 'expand', sortable: false, width: 40, fixed: true },
        { title: this.$t('date'), key: 'date', align: 'center' },
        { title: this.$t('charge_category'), key: 'charge_category_id', align: 'center' },
        { title: this.$t('supplier'), key: '_suppliers', align: 'center' },
        { title: this.$t('reception_tracking_number'), key: '_tracking', align: 'center' },
        { title: this.$t('tracking_onp_numbers'), key: '_onp_tracking', align: 'center' },
        { title: this.$t('fishery'), key: '_fishery', align: 'center' },
        { title: this.$t('origin'), key: '_origin', align: 'center' },
        { title: this.$t('ship'), key: '_ship', align: 'center' },
        { title: this.$t('trucks'), key: '_trucks', align: 'center' },
        { title: this.$t('total_weight'), key: 'total_weight', align: 'center' },
        { title: this.$t('total_weight_invoice'), key: '_total_weight_invoice', align: 'center' },
        { title: this.$t('total_price'), key: 'total_price', align: 'center' },
        { title: this.$t('invoice_state'), key: '_invoice_state', align: 'center' },
        { title: this.$t('quality_control'), key: '_qc_status', align: 'center', width: 130 },
        { title: this.$t('unit_price_status_col'), key: '_price_status', align: 'center', width: 132, skeletonType: 'chip' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, fixed: true, width: 172 },
      ]
    },
    headers() {
      const hiddenSet = new Set(this.hiddenColumns || []);
      if (!this.columnOrder) {
        return this.allHeaders.filter(h => h.fixed || !hiddenSet.has(h.key));
      }
      const map = Object.fromEntries(this.allHeaders.map(h => [h.key, h]));
      const fixed = this.allHeaders.filter(h => h.fixed);
      const ordered = this.columnOrder
        .filter(k => map[k] && !map[k].fixed && !hiddenSet.has(k))
        .map(k => map[k]);
      return [
        fixed[0],
        ...ordered.filter(h => this.pinState[h.key] === 'left'),
        ...ordered.filter(h => !this.pinState[h.key]),
        ...ordered.filter(h => this.pinState[h.key] === 'right'),
        fixed[fixed.length - 1]
      ];
    },
    itemsById() {
      const m = new Map();
      const arr = this.charges || [];
      for (let i = 0; i < arr.length; i++) {
        m.set(arr[i].id, arr[i]);
      }
      return m;
    },
    spotlightBaseItems() {
      if (!this.workerFilteredIds) {
        return this.charges || [];
      }
      const map = this.itemsById;
      const res = [];
      const ids = this.workerFilteredIds;
      for (let i = 0; i < ids.length; i++) {
        const item = map.get(ids[i]);
        if (item) res.push(item);
      }
      return res;
    },
    spotlightCounts() {
      const base = this.spotlightBaseItems;
      let invoiced = 0;
      for (let i = 0; i < base.length; i++) {
        if (base[i]._is_invoiced) invoiced++;
      }
      return {
        all: base.length,
        invoiced,
        not_invoiced: base.length - invoiced,
      };
    },
    priceMismatchCount() {
      const base = this.spotlightBaseItems;
      let count = 0;
      for (let i = 0; i < base.length; i++) {
        const it = base[i];
        if (this.invoiceStatusFilter === 'invoiced' && !it._is_invoiced) continue;
        if (this.invoiceStatusFilter === 'not_invoiced' && it._is_invoiced) continue;
        if (it._has_price_mismatch) count++;
      }
      return count;
    },
    colFilteredItems() {
      let base = this.spotlightBaseItems;
      if (this.invoiceStatusFilter === 'invoiced') {
        base = base.filter(it => Boolean(it._is_invoiced));
      } else if (this.invoiceStatusFilter === 'not_invoiced') {
        base = base.filter(it => !it._is_invoiced);
      }
      if (this.priceMismatchOnly) {
        base = base.filter(it => Boolean(it._has_price_mismatch));
      }
      return base;
    },
    totalWeight() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalWeight === 'number') {
        return this.workerTotals.totalWeight;
      }
      return this.colFilteredItems.reduce((s, c) => s + Number(c.total_weight || 0), 0);
    },
    totalWeightInvoice() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalWeightInvoice === 'number') {
        return this.workerTotals.totalWeightInvoice;
      }
      return this.colFilteredItems.reduce((s, c) => s + Number(c._total_weight_invoice || 0), 0);
    },
    totalPrice() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalPrice === 'number') {
        return this.workerTotals.totalPrice;
      }
      return this.colFilteredItems.reduce((s, c) => s + Number(c.total_price || 0), 0);
    },
    tfootSummary() {
      void this._detailFilterVersion;
      if (!this.isAnyListFilterActive) {
        const dt = this.workerDetailTotals;
        return {
          weight: Number(this.totalWeight || 0),
          weightInvoice: Number(this.totalWeightInvoice || 0),
          price: Number(this.totalPrice || 0),
          secondaryPackagingCost: 0,
          boxes: Number(dt?.totalBoxes || 0),
          matchedDetailCount: Number(dt?.matchedDetailCount || 0),
          totalDetailCount: Number(dt?.totalDetailCount || 0),
          isDetailFiltered: false,
        };
      }
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerDetailTotals && !this.isWorkerFiltering) {
        const dt = this.workerDetailTotals;
        return {
          weight: Number(dt.totalWeight || 0),
          weightInvoice: Number(dt.totalWeightInvoice || 0),
          price: Number(dt.totalPrice || 0),
          secondaryPackagingCost: Number(dt.totalSecondaryPackagingCost || 0),
          boxes: Number(dt.totalBoxes || 0),
          matchedDetailCount: Number(dt.matchedDetailCount || 0),
          totalDetailCount: Number(dt.totalDetailCount || 0),
          isDetailFiltered: Boolean(dt.isDetailFiltered),
        };
      }
      const dt = computeDetailTotalsForItems(this.colFilteredItems, {
        moduleType: 'charge',
        advFilter: this.advFilter,
        searchQuery: this.searchQuery,
        lookups: this._buildDetailFilterLookups(),
        lang: this.currentLang || this.$i18n?.locale || 'en',
        detailStatsByParent: !this.isWorkerFiltering ? this.workerDetailStatsByParent : null,
      });
      return {
        weight: Number(dt?.totalWeight || 0),
        weightInvoice: Number(dt?.totalWeightInvoice || 0),
        price: Number(dt?.totalPrice || 0),
        secondaryPackagingCost: Number(dt?.totalSecondaryPackagingCost || 0),
        boxes: Number(dt?.totalBoxes || 0),
        matchedDetailCount: Number(dt?.matchedDetailCount || 0),
        totalDetailCount: Number(dt?.totalDetailCount || 0),
        isDetailFiltered: Boolean(dt?.isDetailFiltered),
      };
    },
    tfootTotalWeight() {
      return this.main.formatDisplayNumber(this.tfootSummary.weight);
    },
    tfootTotalWeightInvoice() {
      return this.main.formatDisplayNumber(this.tfootSummary.weightInvoice);
    },
    tfootTotalPrice() {
      return this.main.formatDisplayNumber(this.tfootSummary.price);
    },
    totalInvoiced() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalInvoiced === 'number') {
        return this.workerTotals.totalInvoiced;
      }
      return this.colFilteredItems.filter(c => c._is_invoiced).length;
    },
    totalNotInvoiced() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalNotInvoiced === 'number') {
        return this.workerTotals.totalNotInvoiced;
      }
      return this.colFilteredItems.filter(c => !c._is_invoiced).length;
    },
    categoryStats() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerCategoryStats && this.workerCategoryStats.length) {
        return this.workerCategoryStats;
      }
      const lang = this.currentLang;
      const map = {};
      this.colFilteredItems.forEach(c => {
        const catId = c.charge_category_id;
        if (!map[catId]) {
          const cat = this.cats.find(x => x.id === catId);
          map[catId] = { name: cat ? (cat[`name_${lang}`] || cat.name || `#${catId}`) : `#${catId}`, weight: 0, price: 0, weightInvoice: 0, count: 0 };
        }
        map[catId].weight += Number(c.total_weight || 0);
        map[catId].price += Number(c.total_price || 0);
        map[catId].weightInvoice += Number(c._total_weight_invoice || 0);
        map[catId].count++;
      });
      return Object.values(map);
    },
    chartSeries() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerChartBuckets) {
        const buckets = this.workerChartBuckets;
        const sorted = Object.keys(buckets).sort();
        return [
          { name: this.$t('total_weight') + ' (Kg)', type: 'area', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].w * 100) / 100 })) },
          { name: this.$t('total_price') + ' (' + this.currentCurrency + ')', type: 'line', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].p * 100) / 100 })) }
        ];
      }
      const items = this.colFilteredItems;
      const buckets = {};
      items.forEach(c => {
        const d = new Date(c.date);
        const dateStr = typeof c.date === 'string' ? c.date.slice(0, 10) : d.toISOString().slice(0, 10);
        let key;
        if (this.chartMode === 'daily') key = dateStr;
        else if (this.chartMode === 'monthly') key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
        else key = String(d.getFullYear());
        if (!buckets[key]) buckets[key] = { w: 0, p: 0 };
        buckets[key].w += Number(c.total_weight || 0);
        buckets[key].p += Number(c.total_price || 0);
      });
      const sorted = Object.keys(buckets).sort();
      return [{ name: this.$t('total_weight') + ' (Kg)', type: 'area', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].w * 100) / 100 })) }, { name: this.$t('total_price') + ' (' + this.currentCurrency + ')', type: 'line', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].p * 100) / 100 })) }];
    },
    chartOptions() {
      return {
        chart: { type: 'line', height: 260, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', animations: { enabled: true, easing: 'easeinout', speed: 600 } },
        stroke: { width: [2, 3], curve: 'smooth', dashArray: [0, 0] },
        fill: { type: ['gradient', 'solid'], gradient: { shadeIntensity: 1, opacityFrom: .4, opacityTo: .05, stops: [0, 90, 100] } },
        colors: ['#42A5F5', '#FF7043'],
        xaxis: { type: 'category', labels: { style: { fontSize: '10px', fontWeight: 600 }, rotate: -45, rotateAlways: this.chartMode === 'daily' }, tooltip: { enabled: false } },
        yaxis: [{ title: { text: this.$t('total_weight') + ' (Kg)', style: { fontSize: '11px', fontWeight: 700, color: '#42A5F5' } }, labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } }, { opposite: true, title: { text: this.$t('total_price') + ' (' + this.currentCurrency + ')', style: { fontSize: '11px', fontWeight: 700, color: '#FF7043' } }, labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } }],
        tooltip: { shared: true, intersect: false, y: { formatter: v => this.main.formatDisplayNumber(v) } },
        grid: { borderColor: 'rgba(0,0,0,.06)', strokeDashArray: 4 },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: this.isDarkTheme ? 'dark' : 'light' },
      };
    },
    selectedCharges() { return this.charges.filter(c => this.selectedSet.has(c.id)) },
    uninvoicedSelectedCharges() { return this.selectedCharges.filter(c => !c._is_invoiced) },
    invSelectedWeight() { return this.uninvoicedSelectedCharges.reduce((s, c) => s + Number(c.total_weight || 0), 0) },
    invSelectedSubtotalHt() { return Number(this.uninvoicedSelectedCharges.reduce((s, c) => s + Number(c.total_price || 0), 0).toFixed(2)) },
    effectiveInvTvaRate() {
      const r = Number(this.invForm.tax_percentage ?? 0);
      return Number.isFinite(r) ? Math.max(0, Math.min(100, r)) : 0;
    },
    invSelectedTvaAmount() { return Number(((this.invSelectedSubtotalHt * this.effectiveInvTvaRate) / 100).toFixed(2)) },
    invSelectedTotalTtc() { return Number((this.invSelectedSubtotalHt + this.invSelectedTvaAmount).toFixed(2)) },
    invoiceSuppliers() {
      const s = new Set();
      this.uninvoicedSelectedCharges.forEach(c => { if (c.supplier?.name) s.add(c.supplier.name) });
      return [...s];
    },
    invSupplierObj() {
      const sid = this.uninvoicedSelectedCharges[0]?.supplier_id;
      if (!sid) return null;
      const fromStore = (this.supplierStore.list || []).find(s => Number(s.id) === Number(sid));
      return fromStore || this.uninvoicedSelectedCharges[0]?.supplier || null;
    },
    invSupplierDelayDays() {
      const val = this.invSupplierObj?.payment_delay_days;
      return val !== null && val !== undefined && val !== '' ? Number(val) : null;
    },
    invComputedDueDate() {
      if (this.invSupplierDelayDays === null) return null;
      const baseStr = this.invForm.date ? this.fmtDate(this.invForm.date) : this.fmtDate(new Date());
      if (!baseStr) return null;
      const d = new Date(`${baseStr}T00:00:00`);
      if (isNaN(d)) return null;
      d.setDate(d.getDate() + this.invSupplierDelayDays);
      return this.fmtDate(d);
    },
    canSetupInvoice() {
      if (!this.uninvoicedSelectedCharges.length) return false;
      const ids = this.uninvoicedSelectedCharges.map(c => c.supplier_id).filter(Boolean);
      if (!ids.length) return false;
      return new Set(ids).size === 1;
    },
    selectedChargeRecords() {
      const idSet = new Set((this.selected || []).map(Number));
      return (this.charges || []).filter(c => idSet.has(Number(c.id)));
    },
    invMinDate() {
      if (!this.uninvoicedSelectedCharges.length) return null;
      const dates = this.uninvoicedSelectedCharges.map(c => new Date(c.date)).filter(d => !isNaN(d));
      return dates.length ? new Date(Math.min(...dates)) : null;
    },
    invMaxDate() {
      if (!this.uninvoicedSelectedCharges.length) return null;
      const dates = this.uninvoicedSelectedCharges.map(c => new Date(c.date)).filter(d => !isNaN(d));
      return dates.length ? new Date(Math.max(...dates)) : null;
    },
    invDisabledDates() {
      const rules = [];
      if (this.invMinDate) rules.push({ start: null, end: new Date(this.invMinDate.getTime() - 86400000) });
      if (this.invMaxDate) rules.push({ start: new Date(this.invMaxDate.getTime() + 86400000), end: null });
      // Disable all dates in closed fiscal years
      this.closedYears.forEach(y => {
        rules.push({ start: new Date(y, 0, 1), end: new Date(y, 11, 31) });
      });
      return rules.length ? rules : undefined;
    },
  },
  mounted() {
    useWarehouse().initSync?.();
    useFishProcessType().ensureLoaded?.();
    this.packageTypeStore.ensurePricesLoaded?.();
    this.fishTypeStore.ensurePricesLoaded?.();
    this.guanoTypeStore.ensurePricesLoaded?.();
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    if (this.loadTableConfig) this.loadTableConfig();
    if (!this.invTaxOverridden) {
      this.invForm.tax_percentage = this.invForm.type_invoice === 'export' ? 0 : this.csStore.defaultTvaRate;
    }
    this._isActive = true;
    this._skipInitialActivated = true;
    this._captureQcLabelSnapshot();
    this._capturePriceLabelSnapshot();
    this.fetchCharges(true); this.fetchClosedYears(); mitt.on('model-changed', this.onMC);
  },
  activated() {
    this._isActive = true;
    if (this._skipInitialActivated) {
      this._skipInitialActivated = false;
      return;
    }
    if (!this._closedYearsLoadedAt || Date.now() - this._closedYearsLoadedAt > 300000) {
      this.fetchClosedYears();
    }
    if (!this._hasLoaded || this._wsDirty || hasMissedWsSince(this._lastWsSeq)) {
      this._wsDirty = false;
      this._wsCatalogDirty = false;
      this.fetchCharges(true);
    } else if (this._hasLoaded && this._lastEvaluatedPriceVersion !== this._getCombinedPriceVersionKey()) {
      this._wsCatalogDirty = false;
      this._recomputeAllPriceMismatches();
    } else if (this._wsCatalogDirty) {
      this._wsCatalogDirty = false;
      this._clearGroupDetailsCache();
      this._syncWorkerAfterPatch(0);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) {
      clearInterval(this.snackbarTimer);
      this.snackbarTimer = null;
    }
    if (this._wsWorkerSyncTimer) {
      clearTimeout(this._wsWorkerSyncTimer);
      this._wsWorkerSyncTimer = null;
    }
    if (this._recentlyInvoicedTimers) {
      Object.values(this._recentlyInvoicedTimers).forEach((t) => clearTimeout(t));
      this._recentlyInvoicedTimers = {};
    }
    this._workerReqSeq = (this._workerReqSeq || 0) + 1;
    this._listWorker?.terminate?.();
    this._listWorker = null;
  },
  methods: {
    initWorker() {
      if (!this._listWorker) {
        this._listWorker = createListWorker();
      }
    },
    async dispatchWorkerFilter(debounceMs = 0) {
      this.initWorker();
      this._cachedWorkerItems = toRaw(this.charges || []);
      const reqSeq = (this._workerReqSeq = (this._workerReqSeq || 0) + 1);
      this.isWorkerFiltering = true;
      const payload = {
        items: toRaw(this._cachedWorkerItems),
        moduleType: 'charge',
        searchQuery: this.searchQuery,
        colFilters: toRaw(this.colFilters || {}),
        advFilter: toRaw(this.advFilter || {}),
        colSorts: toRaw(this.colSorts || []),
        chartMode: this.chartMode,
        langCode: this.currentLang,
        cats: toRaw(this.cats || []),
        fishFamilies: toRaw(this.fishFamilies || []),
        fishTypes: toRaw(this.fishTypes || []),
        fishProcessTypes: toRaw(this.fishProcessTypes || []),
        guanoTypes: toRaw(this.guanoTypes || []),
        packageTypes: toRaw(this.packageTypes || []),
        warehouses: toRaw(this.warehouses || []),
        allHeaderKeys: this.allHeaders.map(h => h.key),
      };
      try {
        const workerCall = this._listWorker?.execute || this._listWorker?.run;
        const res = workerCall ? await workerCall(payload, debounceMs) : null;
        if (!res || reqSeq !== this._workerReqSeq) return;
        this.workerFilteredIds = res.filteredIds;
        this.workerTotals = res.totals;
        this.workerCategoryStats = res.categoryStats;
        this.workerChartBuckets = res.chartBuckets;
        this.workerFilterOptions = res.filterOptions || {};
        this.workerFilterOptionCounts = res.filterOptionCounts || {};
        if (res.advFilterOptions) {
          this.workerAdvOptions = res.advFilterOptions;
        }
        this.workerHasDetailFilter = Boolean(res.hasDetailFilter);
        this.workerFilteredDetailIdsByParent = res.filteredDetailIdsByParent || null;
        this.workerFilteredDetailStatsByParent = res.filteredDetailStatsByParent || null;
        this.workerDetailTotals = res.detailTotals || null;
        this.workerDetailStatsByParent = res.detailStatsByParent || null;
        this._detailFilterVersion = (this._detailFilterVersion || 0) + 1;
        this._clearGroupDetailsCache();
      } catch (e) {
        if (reqSeq !== this._workerReqSeq) return;
        console.error('[dispatchWorkerFilter error]', e);
      } finally {
        if (reqSeq === this._workerReqSeq) {
          this.isWorkerFiltering = false;
        }
      }
    },
    _clearGroupDetailsCache() {
      if (this._cachedGroupDetails) this._cachedGroupDetails = null;
      for (const row of (this.charges || [])) {
        if (row) {
          if (row._cachedGroupDetails) delete row._cachedGroupDetails;
          if (row._cachedGroupDetailsVersion !== undefined) delete row._cachedGroupDetailsVersion;
        }
      }
    },
    _invalidateDetailFilterCache(clearWorkerMaps = true) {
      if (clearWorkerMaps) {
        this.workerHasDetailFilter = false;
        this.workerFilteredDetailIdsByParent = null;
        this.workerFilteredDetailStatsByParent = null;
        this.workerDetailTotals = null;
        this.workerDetailStatsByParent = null;
      }
      this._detailFilterVersion = (this._detailFilterVersion || 0) + 1;
      this._clearGroupDetailsCache();
    },
    _buildDetailFilterLookups() {
      return {
        cats: this.cats || [],
        fishFamilies: this.fishFamilies || [],
        fishTypes: this.fishTypes || [],
        fishProcessTypes: this.fishProcessTypes || [],
        guanoTypes: this.guanoTypes || [],
        packageTypes: this.packageTypes || [],
        warehouses: this.allWarehouses?.length ? this.allWarehouses : (this.warehouses || []),
      };
    },
    _syncCatalogRefsOnRows(model, recordData) {
      if (!recordData || recordData.id == null) return;
      const recId = Number(recordData.id);
      if (!Number.isFinite(recId)) return;
      for (const row of (this.charges || [])) {
        const details = row?.detail_charges;
        if (!Array.isArray(details)) continue;
        for (const dc of details) {
          if (!dc?.stockable || !String(dc.stockable_type || '').includes('FishType')) continue;
          if (model === 'FishType' && Number(dc.stockable_id ?? dc.stockable.id) === recId) {
            const nextStockable = { ...dc.stockable, ...recordData };
            if (recordData.fish_process_type_id !== undefined && !recordData.fish_process_type) {
              const proc = this.fishProcessTypeById.get(Number(recordData.fish_process_type_id));
              nextStockable.fish_process_type = proc ? { id: proc.id, name: proc.name, productivity_color: proc.productivity_color } : null;
            }
            dc.stockable = nextStockable;
          } else if (model === 'FishProcessType') {
            const curPid = Number(dc.stockable.fish_process_type_id ?? dc.stockable.fish_process_type?.id);
            if (curPid === recId) {
              dc.stockable = {
                ...dc.stockable,
                fish_process_type: { ...(dc.stockable.fish_process_type || {}), ...recordData },
              };
            }
          }
        }
      }
    },
    _syncWorkerAfterPatch(debounceMs = 0) {
      this._invalidateDetailFilterCache(true);
      this._cachedWorkerItems = toRaw(this.charges || []);
      if (debounceMs > 0) {
        if (this._wsWorkerSyncTimer) clearTimeout(this._wsWorkerSyncTimer);
        this._wsWorkerSyncTimer = setTimeout(() => {
          this._wsWorkerSyncTimer = null;
          this._cachedWorkerItems = toRaw(this.charges || []);
          this.dispatchWorkerFilter(0);
        }, debounceMs);
        return;
      }
      if (this._wsWorkerSyncTimer) {
        clearTimeout(this._wsWorkerSyncTimer);
        this._wsWorkerSyncTimer = null;
      }
      this.dispatchWorkerFilter(0);
    },
    markRecentlyInvoiced(ids) {
      const validIds = (Array.isArray(ids) ? ids : [])
        .map(Number)
        .filter((id) => Number.isFinite(id) && id > 0);
      if (!validIds.length) return;
      if (!this._recentlyInvoicedTimers) this._recentlyInvoicedTimers = {};
      const next = { ...(this.recentlyInvoicedIds || {}) };
      for (const id of validIds) {
        next[id] = true;
        if (this._recentlyInvoicedTimers[id]) {
          clearTimeout(this._recentlyInvoicedTimers[id]);
        }
        this._recentlyInvoicedTimers[id] = setTimeout(() => {
          if (this.recentlyInvoicedIds && this.recentlyInvoicedIds[id]) {
            const updated = { ...this.recentlyInvoicedIds };
            delete updated[id];
            this.recentlyInvoicedIds = updated;
          }
          if (this._recentlyInvoicedTimers) {
            delete this._recentlyInvoicedTimers[id];
          }
        }, 2600);
      }
      this.recentlyInvoicedIds = next;
    },
    _notifyWsSync(action, recordId, extra = '') {
      if (!this._isActive) return;
      const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
      const label = `${this.$t('realtime_sync')}: ${this.$t(actionKey)} #${recordId || ''}${extra ? ' · ' + extra : ''}`;
      if (typeof this.showSummarySnackbar === 'function') {
        this.showSummarySnackbar({ title: label });
      } else {
        this.main.add_snackbar({ show: true, message: label, color: '#42A5F5' });
      }
    },
    _formatBulkSummaryDetail(payload) {
      const p = payload || {};
      const moduleLabel = this.$t('charges');
      const inserted = Number(p.inserted_count ?? 0);
      const updated = Number(p.updated_count ?? (Array.isArray(p.updated_ids) ? p.updated_ids.length : (Array.isArray(p.records) ? p.records.length : 0)));
      const deleted = Number(p.deleted_count ?? 0);
      const rolledBack = Number(p.rolled_back_count ?? 0);
      const affected = Number(p.affected_count ?? (inserted + updated + deleted + rolledBack));
      const detailUpd = Number(p.detail_updated_count || 0);
      const detailAdd = Number(p.detail_added_count || 0);
      const skipped = Array.isArray(p.skipped_invoiced_ids) ? p.skipped_invoiced_ids.length : 0;
      const detailParts = [];
      if (rolledBack > 0) {
        detailParts.push(this.$t('bulk_ws_summary_rolled_back', { count: rolledBack, module: moduleLabel }));
      } else {
        if (inserted > 0) detailParts.push(this.$t('bulk_ws_summary_created', { count: inserted, module: moduleLabel }));
        if (updated > 0) {
          detailParts.push(
            inserted > 0
              ? this.$t('bulk_ws_summary_updated_count', { count: updated })
              : this.$t('bulk_ws_summary_records', { count: updated, module: moduleLabel })
          );
        }
        if (deleted > 0) detailParts.push(this.$t('bulk_ws_summary_deleted', { count: deleted, module: moduleLabel }));
        if (!detailParts.length) {
          detailParts.push(
            affected > 0
              ? this.$t('bulk_ws_summary_synced', { count: affected, module: moduleLabel })
              : this.$t('bulk_ws_summary_records', { count: updated, module: moduleLabel })
          );
        }
      }
      if (detailUpd > 0) detailParts.push(this.$t('bulk_ws_summary_details_updated', { count: detailUpd }));
      if (detailAdd > 0) detailParts.push(this.$t('bulk_ws_summary_details_added', { count: detailAdd }));
      if (p.warehouse_touched) detailParts.push(this.$t('bulk_warehouse_synced'));
      if (skipped > 0) detailParts.push(`${skipped} ${this.$t('invoiced')}`);
      return { count: affected || updated, detail: detailParts.join(' • ') };
    },
    _notifyBulkWsSummary(d, recordData) {
      if (!this._isActive) return;
      const actor = d?.user_name || this.$t('system');
      const { detail } = this._formatBulkSummaryDetail(recordData);
      const title = `${this.$t('realtime_sync')}: ${this.$t('bulk_edit')} (${actor})`;
      if (typeof this.showSummarySnackbar === 'function') {
        this.showSummarySnackbar({ title, detail });
      } else {
        this.main.add_snackbar({ show: true, message: `${title} — ${detail}`, color: '#42A5F5' });
      }
    },
    _closeExpandedForIds(ids = []) {
      if (!this.expanded || !Object.keys(this.expanded).length) return;
      const validIds = new Set((this.charges || []).map(c => Number(c.id)));
      const dropIds = new Set((ids || []).map(Number).filter(Boolean));
      const next = {};
      let changed = false;
      for (const [k, v] of Object.entries(this.expanded)) {
        const numId = Number(k);
        if (!v || dropIds.has(numId) || !validIds.has(numId)) {
          changed = true;
          continue;
        }
        next[k] = v;
      }
      if (changed) {
        this.expanded = next;
      }
    },
    _mergeChargeFields(mapped, prev) {
      if (mapped) {
        if (mapped._cachedGroupDetails) delete mapped._cachedGroupDetails;
        if (mapped._cachedGroupDetailsVersion !== undefined) delete mapped._cachedGroupDetailsVersion;
      }
      if (!prev) return;
      if (prev._cachedGroupDetails) delete prev._cachedGroupDetails;
      if (prev._cachedGroupDetailsVersion !== undefined) delete prev._cachedGroupDetailsVersion;
      if (prev._open_issues !== undefined) mapped._open_issues = prev._open_issues;
      if (!mapped._qc_loaded && prev._qc_loaded) {
        mapped.quality_controls = prev.quality_controls;
        mapped.quality_control = prev.quality_control;
        mapped._qc = prev._qc;
        mapped._qc_summary = prev._qc_summary;
        mapped._qc_status = prev._qc_status;
        mapped._qc_loaded = prev._qc_loaded;
      }
    },
    _normalizeQcList(record) {
      if (Array.isArray(record?.quality_controls)) {
        return record.quality_controls.filter(Boolean);
      }
      if (record?.quality_control && typeof record.quality_control === 'object') {
        return [record.quality_control];
      }
      return [];
    },
    _getQcKnownLabelKeys() {
      return [
        'qc_conformity_pass',
        'qc_not_inspected',
        'qc_conformity_warning',
        'qc_conformity_fail',
        'qc_conformity_pending',
        'qc_grade_extra',
        'qc_grade_a',
        'qc_grade_b',
        'qc_grade_non_admis',
      ];
    },
    _captureQcLabelSnapshot() {
      const snap = {};
      for (const key of this._getQcKnownLabelKeys()) {
        snap[key] = this.$t(key);
      }
      this._qcLabelSnapshot = snap;
    },
    _buildQcRowFields(record) {
      if (!this._qcLabelSnapshot) {
        this._captureQcLabelSnapshot();
      }
      const qcLoaded = Boolean(
        record && (
          Array.isArray(record.quality_controls) ||
          Object.prototype.hasOwnProperty.call(record, 'quality_controls') ||
          (record.quality_control && typeof record.quality_control === 'object')
        )
      );
      const qcList = this._normalizeQcList(record);
      const summary = summarizeRecordQc(qcList);
      const hasQc = Boolean(summary && summary.count > 0);
      const notInspectedLabel = this.$t('qc_not_inspected');
      const statusLabel = hasQc
        ? (summary.labelKey ? this.$t(summary.labelKey) : (summary.conformity_status || summary.overall_grade || notInspectedLabel))
        : notInspectedLabel;
      return {
        quality_controls: qcList,
        quality_control: summary?.latest || record?.quality_control || null,
        _qc: summary?.latest || record?.quality_control || null,
        _qc_summary: summary || {
          count: 0,
          latest: null,
          conformity_status: null,
          conformity_score: null,
          overall_grade: null,
          decision: null,
          approval_status: null,
          badgeColor: QC_ACCENT,
          badgeIcon: 'mdi-clipboard-plus-outline',
          labelKey: null,
        },
        _qc_status: statusLabel,
        _qc_loaded: qcLoaded,
      };
    },
    _applyQcUpdateToList(targetId, action, qcPayload, qcIdFallback = 0) {
      const parentId = Number(targetId || 0);
      const qcId = Number(qcPayload?.id || qcIdFallback || 0);
      let idx = -1;
      if (parentId > 0) {
        idx = this.charges.findIndex(c => Number(c.id) === parentId);
      } else if (action === 'deleted' && qcId > 0) {
        idx = this.charges.findIndex(c =>
          (Array.isArray(c.quality_controls) && c.quality_controls.some(q => Number(q.id) === qcId)) ||
          Number(c.quality_control?.id || c._qc?.id || 0) === qcId
        );
      }
      if (idx === -1) return null;

      const existing = this.charges[idx];
      const prevList = this._normalizeQcList(existing);
      let nextList;
      if (action === 'deleted') {
        nextList = qcId > 0 ? prevList.filter(q => Number(q.id) !== qcId) : [];
      } else if (qcPayload && typeof qcPayload === 'object') {
        const recQcId = Number(qcPayload.id || qcId || 0);
        const existingQcIdx = recQcId > 0 ? prevList.findIndex(q => Number(q.id) === recQcId) : -1;
        if (existingQcIdx >= 0) {
          nextList = [...prevList];
          nextList.splice(existingQcIdx, 1, { ...prevList[existingQcIdx], ...qcPayload });
        } else {
          nextList = [qcPayload, ...prevList];
        }
      } else {
        return { needsRefetchId: Number(existing.id), parentId: Number(existing.id) };
      }

      const qcFields = this._buildQcRowFields({ ...existing, quality_controls: nextList });
      const updatedRow = {
        ...existing,
        ...qcFields,
      };
      this.charges.splice(idx, 1, updatedRow);
      if (this.qcTargetCharge && Number(this.qcTargetCharge.id) === Number(existing.id)) {
        this.qcTargetCharge = updatedRow;
      }
      return { patched: true, parentId: Number(existing.id) };
    },
    _refreshQcLabelsForLang() {
      const oldToNew = new Map();
      if (this._qcLabelSnapshot && typeof this._qcLabelSnapshot === 'object') {
        for (const [key, oldLabel] of Object.entries(this._qcLabelSnapshot)) {
          const newLabel = this.$t(key);
          if (oldLabel && newLabel && oldLabel !== newLabel) {
            oldToNew.set(oldLabel, newLabel);
          }
        }
      }
      const notInspectedLabel = this.$t('qc_not_inspected');
      for (const row of (this.charges || [])) {
        if (!row) continue;
        const prevLabel = row._qc_status;
        let nextLabel;
        if (row._qc_summary && row._qc_summary.count > 0) {
          nextLabel = row._qc_summary.labelKey
            ? this.$t(row._qc_summary.labelKey)
            : (row._qc_summary.conformity_status || row._qc_summary.overall_grade || prevLabel || notInspectedLabel);
        } else {
          nextLabel = notInspectedLabel;
        }
        row._qc_status = nextLabel;
        if (prevLabel && nextLabel && prevLabel !== nextLabel) {
          oldToNew.set(prevLabel, nextLabel);
        }
      }
      this._captureQcLabelSnapshot();
      if (this.workerFilterOptions && Object.prototype.hasOwnProperty.call(this.workerFilterOptions, '_qc_status')) {
        const nextOpts = { ...this.workerFilterOptions };
        delete nextOpts._qc_status;
        this.workerFilterOptions = nextOpts;
      }
      if (this.workerFilterOptionCounts && Object.prototype.hasOwnProperty.call(this.workerFilterOptionCounts, '_qc_status')) {
        const nextCounts = { ...this.workerFilterOptionCounts };
        delete nextCounts._qc_status;
        this.workerFilterOptionCounts = nextCounts;
      }
      if (Array.isArray(this.colFilters?._qc_status) && this.colFilters._qc_status.length > 0 && oldToNew.size > 0) {
        let changed = false;
        const remapped = [];
        const seen = new Set();
        for (const val of this.colFilters._qc_status) {
          const nextVal = oldToNew.get(val) || val;
          if (nextVal !== val) changed = true;
          if (!seen.has(nextVal)) {
            seen.add(nextVal);
            remapped.push(nextVal);
          }
        }
        if (changed) {
          this.colFilters._qc_status = remapped;
        }
      }
    },
    _isPackageTypeDetail(dc) {
      if (!dc) return false;
      const st = String(dc.stockable_type || '');
      const sid = Number(dc.stockable_id ?? dc.stockable?.id ?? 0);
      return st.includes('PackageType') && sid > 0;
    },
    _isFishTypeDetail(dc) {
      if (!dc) return false;
      const st = String(dc.stockable_type || '');
      const sid = Number(dc.stockable_id ?? dc.stockable?.id ?? 0);
      return st.includes('FishType') && sid > 0;
    },
    _isGuanoTypeDetail(dc) {
      if (!dc) return false;
      const st = String(dc.stockable_type || '');
      const sid = Number(dc.stockable_id ?? dc.stockable?.id ?? 0);
      return st.includes('GuanoType') && sid > 0;
    },
    _resolvePackageName(dc) {
      const lang = this.currentLang || 'en';
      if (dc?.stockable && typeof dc.stockable === 'object') {
        const inlineName = dc.stockable[`name_${lang}`] || dc.stockable.name || dc.stockable.name_fr || dc.stockable.name_en;
        if (inlineName) return inlineName;
      }
      const pkgId = Number(dc?.stockable_id ?? dc?.stockable?.id ?? 0);
      if (pkgId > 0) {
        const found = (this.packageTypes || []).find(p => Number(p.id) === pkgId);
        if (found) return found[`name_${lang}`] || found.name || found.name_fr || found.name_en || `#${pkgId}`;
        return `#${pkgId}`;
      }
      return '-';
    },
    _resolveFishName(dc) {
      const lang = this.currentLang || 'en';
      if (dc?.stockable && typeof dc.stockable === 'object') {
        const inlineName = dc.stockable[`name_${lang}`] || dc.stockable.name || dc.stockable.name_fr || dc.stockable.name_en;
        if (inlineName) return inlineName;
      }
      const fishId = Number(dc?.stockable_id ?? dc?.stockable?.id ?? 0);
      if (fishId > 0) {
        const found = this.fishTypeById.get(fishId) || (this.fishTypes || []).find(f => Number(f.id) === fishId);
        if (found) return found[`name_${lang}`] || found.name || found.name_fr || found.name_en || `#${fishId}`;
        return `#${fishId}`;
      }
      return '-';
    },
    _resolveGuanoName(dc) {
      const lang = this.currentLang || 'en';
      if (dc?.stockable && typeof dc.stockable === 'object') {
        const inlineName = dc.stockable[`name_${lang}`] || dc.stockable.name || dc.stockable.name_fr || dc.stockable.name_en;
        if (inlineName) return inlineName;
      }
      const guanoId = Number(dc?.stockable_id ?? dc?.stockable?.id ?? 0);
      if (guanoId > 0) {
        const found = this.guanoTypeById.get(guanoId) || (this.guanoTypes || []).find(g => Number(g.id) === guanoId);
        if (found) return found[`name_${lang}`] || found.name || found.name_fr || found.name_en || `#${guanoId}`;
        return `#${guanoId}`;
      }
      return '-';
    },
    formatSignedPriceDiff(diff) {
      if (diff === null || diff === undefined || !Number.isFinite(Number(diff))) return '0';
      const n = Number(diff);
      const sign = n > 0 ? '+' : n < 0 ? '-' : '';
      return `${sign}${this.main.formatDisplayNumber(Math.abs(n))}`;
    },
    _capturePriceLabelSnapshot() {
      this._priceLabelSnapshot = {
        pkg_price_mismatch: this.$t('pkg_price_mismatch'),
        pkg_price_matches: this.$t('pkg_price_matches'),
      };
    },
    _getCombinedPriceVersionKey() {
      const pkgV = Number(this.packageTypeStore?.priceVersion ?? -1);
      const fishV = Number(this.fishTypeStore?.priceVersion ?? -1);
      const guanoV = Number(this.guanoTypeStore?.priceVersion ?? -1);
      return `${pkgV}:${fishV}:${guanoV}`;
    },
    _buildPriceMismatchRowFields(record) {
      if (!this._priceLabelSnapshot) {
        this._capturePriceLabelSnapshot();
      }
      const dateStr = record?.date
        ? (typeof record.date === 'string' ? record.date.slice(0, 10) : this.fmtDate(record.date))
        : '';
      const chargeCategoryId = record?.charge_category_id ?? record?.charge_category?.id ?? null;
      const pkgStore = this.packageTypeStore;
      const fishStore = this.fishTypeStore;
      const guanoStore = this.guanoTypeStore;
      const useLivePkgStore = Boolean(pkgStore?.pricesLoaded && typeof pkgStore?.checkPriceMismatch === 'function');
      const useLiveFishStore = Boolean(fishStore?.pricesLoaded && typeof fishStore?.checkPriceMismatch === 'function');
      const useLiveGuanoStore = Boolean(guanoStore?.pricesLoaded && typeof guanoStore?.checkPriceMismatch === 'function');
      const rawDetails = Array.isArray(record?.detail_charges) ? record.detail_charges : [];
      let hasConfiguredPriceLine = false;
      let packageMismatchCount = 0;
      let fishMismatchCount = 0;
      let guanoMismatchCount = 0;
      const mismatchItems = [];

      const mappedDetails = rawDetails.map(dc => {
        const isPkg = this._isPackageTypeDetail(dc);
        const isFish = !isPkg && this._isFishTypeDetail(dc);
        const isGuano = !isPkg && !isFish && this._isGuanoTypeDetail(dc);
        if (!isPkg && !isFish && !isGuano) return dc;

        const stockableId = Number(dc.stockable_id ?? dc.stockable?.id ?? 0);
        const actual = dc.unit_price !== null && dc.unit_price !== undefined && dc.unit_price !== ''
          ? Number(dc.unit_price)
          : null;

        let expected = null;
        let mismatch = false;
        let diff = null;
        let direction = null;
        let ruleId = null;
        let isReadonly = false;
        let ruleStart = null;
        let ruleEnd = null;

        if (isPkg && useLivePkgStore) {
          const res = pkgStore.checkPriceMismatch(stockableId, dateStr, 'purchase_unit_price', actual);
          expected = res?.expected ?? null;
          mismatch = Boolean(res?.mismatch);
          diff = res?.diff ?? null;
          direction = res?.direction ?? null;
          ruleId = res?.rule?.id ?? dc.price_rule_id ?? null;
          isReadonly = Boolean(res?.is_readonly ?? res?.rule?.is_readonly);
          ruleStart = res?.rule?.date_start || null;
          ruleEnd = res?.rule?.date_end || null;
        } else if (isFish && useLiveFishStore) {
          const res = fishStore.checkPriceMismatch(stockableId, 'charge', chargeCategoryId, dateStr, actual);
          expected = res?.expected ?? null;
          mismatch = Boolean(res?.mismatch);
          diff = res?.diff ?? null;
          direction = res?.direction ?? null;
          ruleId = res?.rule?.id ?? dc.price_rule_id ?? null;
          isReadonly = Boolean(res?.is_readonly ?? res?.rule?.is_readonly);
          ruleStart = res?.rule?.date_start || null;
          ruleEnd = res?.rule?.date_end || null;
        } else if (isGuano && useLiveGuanoStore) {
          const res = guanoStore.checkPriceMismatch(stockableId, 'charge', chargeCategoryId, dateStr, actual);
          expected = res?.expected ?? null;
          mismatch = Boolean(res?.mismatch);
          diff = res?.diff ?? null;
          direction = res?.direction ?? null;
          ruleId = res?.rule?.id ?? dc.price_rule_id ?? null;
          isReadonly = Boolean(res?.is_readonly ?? res?.rule?.is_readonly);
          ruleStart = res?.rule?.date_start || null;
          ruleEnd = res?.rule?.date_end || null;
        } else {
          expected = dc.expected_unit_price != null ? Number(dc.expected_unit_price) : null;
          mismatch = Boolean(dc.price_mismatch);
          diff = dc.price_difference != null
            ? Number(dc.price_difference)
            : (expected !== null && actual !== null ? Math.round((actual - expected) * 100) / 100 : null);
          direction = dc.price_mismatch_direction || (mismatch && diff !== null ? (diff > 0 ? 'higher' : 'lower') : null);
          ruleId = dc.price_rule_id ?? null;
          isReadonly = Boolean(dc.price_rule_is_readonly);
        }

        if (expected !== null) {
          hasConfiguredPriceLine = true;
        }
        if (mismatch) {
          if (isPkg) packageMismatchCount++;
          else if (isFish) fishMismatchCount++;
          else if (isGuano) guanoMismatchCount++;
          mismatchItems.push({
            detailId: dc.id ?? null,
            articleType: isPkg ? 'PackageType' : (isFish ? 'FishType' : 'GuanoType'),
            stockableId,
            packageTypeId: isPkg ? stockableId : null,
            fishTypeId: isFish ? stockableId : null,
            guanoTypeId: isGuano ? stockableId : null,
            name: isPkg ? this._resolvePackageName(dc) : (isFish ? this._resolveFishName(dc) : this._resolveGuanoName(dc)),
            entered: actual,
            expected,
            diff,
            direction,
            ruleId,
            isReadonly,
            dateStart: ruleStart,
            dateEnd: ruleEnd,
          });
        }

        return {
          ...dc,
          expected_unit_price: expected,
          price_mismatch: mismatch,
          price_difference: diff,
          price_mismatch_direction: direction,
          price_rule_id: ruleId,
          price_rule_source: isPkg ? 'package' : (isFish ? 'fish' : 'guano'),
          price_rule_is_readonly: isReadonly,
          _price_rule_start: ruleStart,
          _price_rule_end: ruleEnd,
        };
      });

      let mismatchCount = mismatchItems.length;
      let hasMismatch = mismatchCount > 0;
      if (rawDetails.length === 0) {
        if (record?.has_price_mismatch) {
          hasMismatch = true;
          mismatchCount = Number(record.price_mismatch_count || record.package_price_mismatch_count || record.fish_price_mismatch_count || record.guano_price_mismatch_count || 1);
        } else if (record?.has_package_price_mismatch || record?.has_fish_price_mismatch || record?.has_guano_price_mismatch) {
          hasMismatch = true;
          mismatchCount = (Number(record.package_price_mismatch_count || 0) + Number(record.fish_price_mismatch_count || 0) + Number(record.guano_price_mismatch_count || 0)) || 1;
        }
      } else if (!hasMismatch && !useLivePkgStore && !useLiveFishStore && !useLiveGuanoStore && (record?.has_price_mismatch || record?.has_package_price_mismatch || record?.has_fish_price_mismatch || record?.has_guano_price_mismatch)) {
        hasMismatch = true;
        mismatchCount = Number(record.price_mismatch_count || record.package_price_mismatch_count || record.fish_price_mismatch_count || record.guano_price_mismatch_count || 1);
      }

      const priceStatus = hasMismatch
        ? this.$t('pkg_price_mismatch')
        : (hasConfiguredPriceLine ? this.$t('pkg_price_matches') : '-');

      return {
        detail_charges: mappedDetails,
        has_price_mismatch: hasMismatch,
        price_mismatch_count: mismatchCount,
        has_package_price_mismatch: packageMismatchCount > 0 || (rawDetails.length === 0 && Boolean(record?.has_package_price_mismatch)),
        package_price_mismatch_count: rawDetails.length > 0 ? packageMismatchCount : Number(record?.package_price_mismatch_count || 0),
        has_fish_price_mismatch: fishMismatchCount > 0 || (rawDetails.length === 0 && Boolean(record?.has_fish_price_mismatch)),
        fish_price_mismatch_count: rawDetails.length > 0 ? fishMismatchCount : Number(record?.fish_price_mismatch_count || 0),
        has_guano_price_mismatch: guanoMismatchCount > 0 || (rawDetails.length === 0 && Boolean(record?.has_guano_price_mismatch)),
        guano_price_mismatch_count: rawDetails.length > 0 ? guanoMismatchCount : Number(record?.guano_price_mismatch_count || 0),
        _has_price_mismatch: hasMismatch,
        _price_mismatch_count: mismatchCount,
        _price_mismatch_items: mismatchItems,
        _has_configured_price: hasConfiguredPriceLine,
        _has_configured_pkg_price: hasConfiguredPriceLine,
        _price_status: priceStatus,
      };
    },
    _refreshPriceLabelsForLang() {
      const oldToNew = new Map();
      if (this._priceLabelSnapshot && typeof this._priceLabelSnapshot === 'object') {
        for (const [key, oldLabel] of Object.entries(this._priceLabelSnapshot)) {
          const newLabel = this.$t(key);
          if (oldLabel && newLabel && oldLabel !== newLabel) {
            oldToNew.set(oldLabel, newLabel);
          }
        }
      }
      const mismatchLabel = this.$t('pkg_price_mismatch');
      const matchesLabel = this.$t('pkg_price_matches');
      for (const row of (this.charges || [])) {
        if (!row) continue;
        const prevLabel = row._price_status;
        const hasConfigured = Boolean(row._has_configured_price || row._has_configured_pkg_price);
        const nextLabel = row._has_price_mismatch
          ? mismatchLabel
          : (hasConfigured ? matchesLabel : '-');
        row._price_status = nextLabel;
        if (prevLabel && nextLabel && prevLabel !== '-' && nextLabel !== '-' && prevLabel !== nextLabel) {
          oldToNew.set(prevLabel, nextLabel);
        }
        if (Array.isArray(row._price_mismatch_items) && row._price_mismatch_items.length) {
          row._price_mismatch_items = row._price_mismatch_items.map(m => ({
            ...m,
            name: m.articleType === 'FishType'
              ? this._resolveFishName({ stockable_id: m.fishTypeId ?? m.stockableId })
              : (m.articleType === 'GuanoType'
                ? this._resolveGuanoName({ stockable_id: m.guanoTypeId ?? m.stockableId })
                : this._resolvePackageName({ stockable_id: m.packageTypeId ?? m.stockableId })),
          }));
        }
      }
      this._capturePriceLabelSnapshot();
      if (this.workerFilterOptions && Object.prototype.hasOwnProperty.call(this.workerFilterOptions, '_price_status')) {
        const nextOpts = { ...this.workerFilterOptions };
        delete nextOpts._price_status;
        this.workerFilterOptions = nextOpts;
      }
      if (this.workerFilterOptionCounts && Object.prototype.hasOwnProperty.call(this.workerFilterOptionCounts, '_price_status')) {
        const nextCounts = { ...this.workerFilterOptionCounts };
        delete nextCounts._price_status;
        this.workerFilterOptionCounts = nextCounts;
      }
      if (Array.isArray(this.colFilters?._price_status) && this.colFilters._price_status.length > 0 && oldToNew.size > 0) {
        let changed = false;
        const remapped = [];
        const seen = new Set();
        for (const val of this.colFilters._price_status) {
          const nextVal = oldToNew.get(val) || val;
          if (nextVal !== val) changed = true;
          if (!seen.has(nextVal)) {
            seen.add(nextVal);
            remapped.push(nextVal);
          }
        }
        if (changed) {
          this.colFilters._price_status = remapped;
        }
      }
    },
    _recomputeAllPriceMismatches() {
      this._lastEvaluatedPriceVersion = this._getCombinedPriceVersionKey();
      if (!Array.isArray(this.charges) || !this.charges.length) return;
      this.charges = this.charges.map(row => {
        const priceFields = this._buildPriceMismatchRowFields(row);
        const updated = { ...row, ...priceFields };
        if (updated._cachedGroupDetails) delete updated._cachedGroupDetails;
        if (updated._cachedGroupDetailsVersion !== undefined) delete updated._cachedGroupDetailsVersion;
        return updated;
      });
      this._invalidateDetailFilterCache(true);
      if (this._isActive) {
        this._syncWorkerAfterPatch(50);
      } else {
        this._wsCatalogDirty = true;
      }
    },
    async _fetchAndPatchSingleCharge(id, action, isLocal = false, suppressNotify = false) {
      try {
        const res = await fetchSingleRecordCoalesced(`/api/charge/${id}`);
        const raw = res?.charge || res?.data?.charge || res;
        if (!raw || !raw.id) return;
        const patchRes = patchDateScopedList(this.charges, { model: 'Charge', action, record_id: id, record_data: raw }, {
          dateRange: this.dateRange,
          mapFn: r => this.mapCharge(r),
          mergeFieldsFn: (m, p) => this._mergeChargeFields(m, p),
        });
        if (patchRes.changed) {
          if (patchRes.op === 'deleted' || patchRes.op === 'removed_out_of_range') {
            this._closeExpandedForIds([id]);
          }
          this._syncWorkerAfterPatch();
          if (!isLocal && !suppressNotify) this._notifyWsSync(action, id);
        }
      } catch (e) { console.error('[ListCharge] single charge fetch failed:', e); }
    },
    onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      const isOwnActor = Boolean(
        isLocal ||
        d?._isOwnAction ||
        (d?.actor_id && Number(d.actor_id) === Number(useAuth().user?.id || 0))
      );
      if (model === 'Charge') {
        const source = String(recordData?.source ?? d.source ?? '').toLowerCase();
        if (isBulkSummary) {
          const needsBulkRefetch = Boolean(
            requiresRefresh ||
            recordData?.requires_refresh ||
            source === 'ai_mutation' ||
            source === 'ai_data_entry' ||
            action === 'refresh'
          );
          if (needsBulkRefetch) {
            if (this._isActive) {
              this.fetchCharges(true);
            } else {
              this._wsDirty = true;
            }
          }
          if (!isOwnActor && this._isActive) {
            this._notifyBulkWsSummary(d, recordData);
          }
          return;
        }
        if (isBulk || (requiresRefresh && !recordId) || Boolean(recordData?.requires_refresh || d.requires_refresh)) {
          if (this._isActive) {
            this.fetchCharges(true);
          } else {
            this._wsDirty = true;
          }
          return;
        }
        const isBulkPart = Boolean(recordData?._is_bulk_part || d._is_bulk_part);
        const res = patchDateScopedList(this.charges, d, {
          dateRange: this.dateRange,
          mapFn: r => this.mapCharge(r),
          mergeFieldsFn: (m, p) => this._mergeChargeFields(m, p),
        });
        if (res.needsFullRefresh) {
          if (this._isActive) {
            this.fetchCharges(true);
          } else {
            this._wsDirty = true;
          }
          return;
        }
        if (res.needsSingleFetchId) {
          this._fetchAndPatchSingleCharge(res.needsSingleFetchId, action, isOwnActor, isBulkPart);
          return;
        }
        if (res.changed) {
          if (res.op === 'deleted' || res.op === 'removed_out_of_range') {
            this._closeExpandedForIds([recordId]);
          }
          this._syncWorkerAfterPatch();
          if (!isOwnActor && !isBulkPart) this._notifyWsSync(action, recordId);
        }
      } else if (model === 'DetailCharge') {
        const chargeId = Number(recordData?.charge_id || d.charge_id || 0);
        if (!chargeId || !this.charges.some(c => Number(c.id) === chargeId)) return;
        this._fetchAndPatchSingleCharge(chargeId, 'updated', isOwnActor);
      } else if (model === 'SupplierInvoice') {
        const patched = patchLinkedInvoiceRefs(this.charges, d, {
          targetIdsField: 'charge_ids',
          idKey: 'invoice_id',
          relKey: 'supplier_invoice',
          mappedRelKey: '_invoice_state',
          isInvoicedKey: '_is_invoiced',
        });
        if (patched > 0) {
          if (action === 'created') {
            const rawIds = recordData?.charge_ids || d.charge_ids || (Array.isArray(recordData?.charges) ? recordData.charges.map(c => c?.id) : []);
            this.markRecentlyInvoiced(rawIds);
          }
          this._syncWorkerAfterPatch();
          if (!isOwnActor) this._notifyWsSync(action, recordId, `${patched} ${this.$t('records')}`);
        }
      } else if (model === 'QualityControl') {
        const chargeId = Number(recordData?.charge_id || d.charge_id || 0);
        const res = this._applyQcUpdateToList(chargeId, action, recordData, recordId);
        if (!res) return;
        if (res.needsRefetchId) {
          this._fetchAndPatchSingleCharge(res.needsRefetchId, 'updated', isOwnActor);
          return;
        }
        this._syncWorkerAfterPatch();
        if (!isOwnActor) this._notifyWsSync(action, res.parentId, 'QC');
      } else if (model === 'PackageTypePrice') {
        if (this.packageTypeStore?.pricesLoaded) {
          this._recomputeAllPriceMismatches();
        } else if (this._isActive) {
          this.fetchCharges(true);
        } else {
          this._wsDirty = true;
        }
        if (!isOwnActor && this._isActive) {
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('pkg_price_modal_title')}`,
            detail: this.$t(actionKey),
          });
        }
      } else if (model === 'FishTypePrice') {
        if (this.fishTypeStore?.pricesLoaded) {
          this._recomputeAllPriceMismatches();
        } else if (this._isActive) {
          this.fetchCharges(true);
        } else {
          this._wsDirty = true;
        }
        if (!isOwnActor && this._isActive) {
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('fish_price_modal_title')}`,
            detail: this.$t(actionKey),
          });
        }
      } else if (model === 'GuanoTypePrice') {
        if (this.guanoTypeStore?.pricesLoaded) {
          this._recomputeAllPriceMismatches();
        } else if (this._isActive) {
          this.fetchCharges(true);
        } else {
          this._wsDirty = true;
        }
        if (!isOwnActor && this._isActive) {
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('guano_price_modal_title')}`,
            detail: this.$t(actionKey),
          });
        }
      } else if (model === 'FishProcessType' || model === 'FishType' || model === 'FishFamily') {
        this._syncCatalogRefsOnRows(model, recordData);
        this._invalidateDetailFilterCache(true);
        if (this._isActive) {
          this._syncWorkerAfterPatch(50);
        } else {
          this._wsCatalogDirty = true;
        }
      } else if (model === 'RecordIssue') {
        const rt = recordData?.record_type || d.record_type;
        if (this._hasLoaded && (!rt || rt === 'Charge')) {
          this._fetchIssueCounts('Charge');
        }
      }
      if (model === 'FiscalYearClosing') this.fetchClosedYears();
    },
    mapCharge(c) {
      const lang = this.main.lang?.code || 'en';
      const totWeight = Number(c.total_weight ?? 0) > 0
        ? Number(c.total_weight)
        : (c.detail_charges || []).reduce((s, dc) => s + Number(dc.weight || 0), 0);
      const totPrice = Number(c.total_price ?? 0) > 0
        ? Number(c.total_price)
        : (c.detail_charges || []).reduce((s, dc) => s + Number(dc.total_price || (Number(dc.weight || dc.nbr_box || 0) * Number(dc.unit_price || 0)) || 0), 0);
      const totWeightInvoice = Number(c.total_weight_invoice ?? 0) > 0
        ? Number(c.total_weight_invoice)
        : (c.detail_charges || []).reduce((s, dc) => s + Number(dc.weight_invoice ?? dc.weight ?? 0), 0);
      const invoiceIds = [...new Set([
        ...(Array.isArray(c.supplier_invoice_ids) ? c.supplier_invoice_ids : []),
        c.invoice_id,
        c.supplier_invoice_id,
        c.supplier_invoice?.id,
      ].map(Number).filter((id) => Number.isFinite(id) && id > 0))];

      return {
        ...c,
        id: Number(c.id),
        total_weight: totWeight,
        total_price: totPrice,
        total_weight_invoice: totWeightInvoice,
        _total_weight_invoice: totWeightInvoice,
        _suppliers: c.supplier?.name || '-',
        _tracking: (c.reception_tracking_number || []).join(', ') || '-',
        _onp_tracking: (c.tracking_onp_numbers || []).join(', ') || '-',
        _fishery: c.fishery ? (c.fishery[`name_${lang}`] || c.fishery.name || '-') : '-',
        _origin: c.origin ? (c.origin[`name_${lang}`] || c.origin.name || '-') : '-',
        _ship: c.ship ? (c.ship[`name_${lang}`] || c.ship.name || '-') : '-',
        _trucks: (c.trucks || []).map(t => t.registration_plate || t.name || t[`name_${lang}`] || t.matricule || '').filter(Boolean).join(', ') || '-',
        _invoice_state: c.supplier_invoice ? (c.supplier_invoice.tracking_numbers || []).join(', ') : null,
        _is_invoiced: invoiceIds.length > 0,
        ...this._buildQcRowFields(c),
        ...this._buildPriceMismatchRowFields(c),
      };
    },
    onDateRangeChange(val) {
      if (val && val.start && val.end) {
        const newKey = `${this.fmtDate(val.start)}|${this.fmtDate(val.end)}`;
        this.dateRange = [val.start, val.end];
        this.datePreset = detectMatchingPreset(val.start, val.end);
        if (this._suppressNextDateRangeFetch) {
          this._suppressNextDateRangeFetch = false;
          if (newKey === this._lastRequestedRangeKey) return;
        }
        if (newKey === this._lastRequestedRangeKey && (this._hasLoaded || this._fetchInFlight)) {
          return;
        }
        this._lastRequestedRangeKey = newKey;
        this.fetchCharges(true);
      }
    },
    onDatePresetChange(val) {
      if (!val) return;
      this.datePreset = val;
      const range = getDatePresetRange(val);
      if (!range) return;
      const newKey = `${this.fmtDate(range.start)}|${this.fmtDate(range.end)}`;
      if (newKey === this._lastRequestedRangeKey && (this._hasLoaded || this._fetchInFlight)) {
        return;
      }
      this._suppressNextDateRangeFetch = true;
      this._lastRequestedRangeKey = newKey;
      this.dateRange = [range.start, range.end];
      this.$nextTick(() => {
        this._suppressNextDateRangeFetch = false;
      });
      this.fetchCharges(true);
    },
    async fetchClosedYears() {
      try {
        const r = await axios.get('/api/fiscal_year_closings');
        this.closedYears = (r.data.closings || []).filter(c => c.is_closed).map(c => c.year);
        this._closedYearsLoadedAt = Date.now();
      } catch (e) { console.error(e) }
    },
    async fetchCharges(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      const ds = this.dateRange[0], de = this.dateRange[1] || this.dateRange[0];
      const date_start = this.fmtDate(ds), date_end = this.fmtDate(de);
      const reqKey = `${date_start}|${date_end}`;
      if (this._fetchInFlight && this._fetchInFlightKey === reqKey) {
        return this._fetchInFlight;
      }
      this._lastRequestedRangeKey = reqKey;
      const seq = ++this._fetchSeq;
      this.loading = true;
      const task = (async () => {
        try {
          let items = [];
          try {
            items = await gqlGetCharges({ date_start, date_end });
          } catch (gqlErr) {
            console.warn('[ListCharge] GraphQL fetch failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/charges/get_charges', { params: { date_start, date_end } });
            items = r.data.charges || [];
          }
          if (seq !== this._fetchSeq) return;
          this.charges = (items || []).map(c => this.mapCharge(c));
          this._lastEvaluatedPriceVersion = this._getCombinedPriceVersionKey();
          this._invalidateDetailFilterCache(true);
          this._cachedWorkerItems = toRaw(this.charges);
          this.dispatchWorkerFilter(0);
          this._hasLoaded = true;
          this._wsDirty = false;
          this._lastWsSeq = getWsReconnectSeq();
          // Fetch open issue counts and merge
          this._fetchIssueCounts('Charge');
        } catch (e) {
          console.error(e);
        } finally {
          if (seq === this._fetchSeq) {
            this.loading = false;
            this._fetchInFlight = null;
            this._fetchInFlightKey = '';
          }
        }
      })();
      this._fetchInFlight = task;
      this._fetchInFlightKey = reqKey;
      return task;
    },
    async _fetchIssueCounts(type) {
      try {
        const ids = this.charges.map(c => c.id);
        if (!ids.length) return;
        const r = await axios.post('/api/record-issues/batch-counts', { record_type: type, record_ids: ids });
        const counts = r.data.counts || {};
        this.charges = this.charges.map(c => ({ ...c, _open_issues: counts[c.id] || 0 }));
        this._cachedWorkerItems = toRaw(this.charges || []);
      } catch (e) { /* silent */ }
    },
    fmtDate(d) { if (!d) return ''; if (typeof d === 'string') return d; const y = d.getFullYear(); const m = String(d.getMonth() + 1).padStart(2, '0'); const day = String(d.getDate()).padStart(2, '0'); return `${y}-${m}-${day}` },
    cellText(key, item) {
      if (key === 'charge_category_id') return this.catName(item.charge_category_id);
      if (key === 'date') return this.main.formateDate(item.date);
      if (key === '_qc_status') {
        if (item?._qc_summary?.count > 0 && item._qc_summary.labelKey) {
          return this.$t(item._qc_summary.labelKey);
        }
        return item?._qc_status || this.$t('qc_not_inspected');
      }
      if (key === '_price_status') {
        if (item?._has_price_mismatch) return this.$t('pkg_price_mismatch');
        if (item?._has_configured_price || item?._has_configured_pkg_price) return this.$t('pkg_price_matches');
        return item?._price_status || '-';
      }
      const v = item[key]; return v == null ? '-' : String(v);
    },
    filterOpts(key) {
      if (key === '_qc_status') {
        const passLabel = this.$t('qc_conformity_pass');
        const notInspectedLabel = this.$t('qc_not_inspected');
        const canonical = [passLabel, notInspectedLabel].filter(Boolean);
        const canonicalSet = new Set(canonical);
        const extras = new Set();
        const baseOpts = (this.workerFilterOptions && Array.isArray(this.workerFilterOptions[key]) && this.workerFilterOptions[key].length)
          ? this.workerFilterOptions[key]
          : (this.charges || []).map(i => this.cellText(key, i));
        baseOpts.forEach(v => {
          if (v && v !== '-' && !canonicalSet.has(v)) extras.add(v);
        });
        const sortedExtras = [...extras].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
        return [...canonical, ...sortedExtras];
      }
      if (key === '_price_status') {
        const mismatchLabel = this.$t('pkg_price_mismatch');
        const matchesLabel = this.$t('pkg_price_matches');
        const canonical = [mismatchLabel, matchesLabel].filter(Boolean);
        const canonicalSet = new Set(canonical);
        const extras = new Set();
        const baseOpts = (this.workerFilterOptions && Array.isArray(this.workerFilterOptions[key]) && this.workerFilterOptions[key].length)
          ? this.workerFilterOptions[key]
          : (this.charges || []).map(i => this.cellText(key, i));
        baseOpts.forEach(v => {
          if (v && v !== '-' && !canonicalSet.has(v)) extras.add(v);
        });
        const sortedExtras = [...extras].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
        return [...canonical, ...sortedExtras];
      }
      if (this.workerFilterOptions && this.workerFilterOptions[key] && this.workerFilterOptions[key].length) {
        return this.workerFilterOptions[key];
      }
      // Compute from full dataset so options NEVER vanish when any filter is selected
      const s = new Set();
      this.charges.forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') s.add(v);
      });
      return [...s].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
    },
    filterCounts(key) {
      if (key === '_qc_status') {
        const passLabel = this.$t('qc_conformity_pass');
        const notInspectedLabel = this.$t('qc_not_inspected');
        const hasWorkerCounts = Boolean(
          this.workerFilterOptionCounts &&
          this.workerFilterOptionCounts[key] &&
          Object.keys(this.workerFilterOptionCounts[key]).length > 0
        );
        const baseCounts = hasWorkerCounts ? { ...this.workerFilterOptionCounts[key] } : {};
        if (!hasWorkerCounts) {
          (this.charges || []).forEach(i => {
            const v = this.cellText(key, i);
            if (v && v !== '-') baseCounts[v] = (baseCounts[v] || 0) + 1;
          });
        }
        if (passLabel && baseCounts[passLabel] == null) {
          baseCounts[passLabel] = 0;
        }
        if (notInspectedLabel && baseCounts[notInspectedLabel] == null) {
          baseCounts[notInspectedLabel] = 0;
        }
        return baseCounts;
      }
      if (key === '_price_status') {
        const mismatchLabel = this.$t('pkg_price_mismatch');
        const matchesLabel = this.$t('pkg_price_matches');
        const hasWorkerCounts = Boolean(
          this.workerFilterOptionCounts &&
          this.workerFilterOptionCounts[key] &&
          Object.keys(this.workerFilterOptionCounts[key]).length > 0
        );
        const baseCounts = hasWorkerCounts ? { ...this.workerFilterOptionCounts[key] } : {};
        if (!hasWorkerCounts) {
          (this.charges || []).forEach(i => {
            const v = this.cellText(key, i);
            if (v && v !== '-') baseCounts[v] = (baseCounts[v] || 0) + 1;
          });
        }
        if (mismatchLabel && baseCounts[mismatchLabel] == null) baseCounts[mismatchLabel] = 0;
        if (matchesLabel && baseCounts[matchesLabel] == null) baseCounts[matchesLabel] = 0;
        return baseCounts;
      }
      if (this.workerFilterOptionCounts && this.workerFilterOptionCounts[key]) {
        return this.workerFilterOptionCounts[key];
      }
      const counts = {};
      this.charges.forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') counts[v] = (counts[v] || 0) + 1;
      });
      return counts;
    },
    onColFilterChange() {
      this._invalidateDetailFilterCache(true);
      this.dispatchWorkerFilter(0);
    },
    sortItems(items) {
      if (!this.colSorts || !this.colSorts.length) return items;
      return [...items].sort((a, b) => { for (const { key, dir } of this.colSorts) { let va = key === 'charge_category_id' ? this.catName(a[key]) : a[key], vb = key === 'charge_category_id' ? this.catName(b[key]) : b[key]; if (va == null) va = ''; if (vb == null) vb = ''; const n = typeof va === 'number' && typeof vb === 'number'; if (n) { if (va !== vb) return dir === 'asc' ? va - vb : vb - va } else { const c = String(va).localeCompare(String(vb)); if (c) return dir === 'asc' ? c : -c } } return 0 });
    },
    toggleItemSelect(id) {
      const idx = this.selected.indexOf(id);
      if (idx > -1) {
        this.selected.splice(idx, 1);
      } else {
        this.selected.push(id);
      }
    },
    getFilteredDetails(charge) {
      void this._detailFilterVersion;
      const rawDetails = Array.isArray(charge?.detail_charges) ? charge.detail_charges : [];
      const hasSearch = Boolean(this.searchQuery && String(this.searchQuery).trim());
      if (!rawDetails.length || (!this.activeAdvFilterCount && !hasSearch)) {
        return rawDetails;
      }
      const parentKey = charge && charge.id != null ? String(charge.id) : null;
      if (
        parentKey !== null &&
        this.workerHasDetailFilter &&
        this.workerFilteredDetailIdsByParent &&
        Object.prototype.hasOwnProperty.call(this.workerFilteredDetailIdsByParent, parentKey)
      ) {
        const allowedIds = this.workerFilteredDetailIdsByParent[parentKey];
        if (!Array.isArray(allowedIds) || !allowedIds.length) {
          return [];
        }
        const allowedSet = new Set(allowedIds);
        const matched = [];
        for (let i = 0; i < rawDetails.length; i++) {
          const dc = rawDetails[i];
          if (allowedSet.has(getDetailMatchKey(dc, i))) {
            matched.push(dc);
          }
        }
        return matched;
      }
      if (
        parentKey !== null &&
        !this.isWorkerFiltering &&
        this.workerDetailStatsByParent &&
        Object.prototype.hasOwnProperty.call(this.workerDetailStatsByParent, parentKey) &&
        !this.workerDetailStatsByParent[parentKey]?.isDetailNarrowed &&
        !this.activeAdvFilterCount
      ) {
        return rawDetails;
      }
      const res = filterDetailsForItem(charge, {
        moduleType: 'charge',
        advFilter: this.advFilter,
        searchQuery: this.searchQuery,
        lookups: this._buildDetailFilterLookups(),
        lang: this.currentLang || this.$i18n?.locale || 'en',
      });
      return Array.isArray(res?.details) ? res.details : rawDetails;
    },
    getDetailFilterMeta(charge) {
      void this._detailFilterVersion;
      const rawDetails = Array.isArray(charge?.detail_charges) ? charge.detail_charges : [];
      const totalCount = rawDetails.length;
      const hasSearch = Boolean(this.searchQuery && String(this.searchQuery).trim());
      const isFilteredByProcessType = Boolean(this.advFilter?.fishProcessTypes?.length > 0);
      if (!this.activeAdvFilterCount && !hasSearch) {
        return {
          isFiltered: false,
          matchedCount: totalCount,
          totalCount,
          isFilteredByProcessType: false,
          stats: null,
        };
      }
      const parentKey = charge && charge.id != null ? String(charge.id) : null;
      const workerFilteredStats = (
        parentKey !== null &&
        this.workerHasDetailFilter &&
        this.workerFilteredDetailStatsByParent &&
        Object.prototype.hasOwnProperty.call(this.workerFilteredDetailStatsByParent, parentKey)
      )
        ? this.workerFilteredDetailStatsByParent[parentKey]
        : null;
      const workerParentStats = (
        !workerFilteredStats &&
        parentKey !== null &&
        !this.isWorkerFiltering &&
        this.workerDetailStatsByParent &&
        Object.prototype.hasOwnProperty.call(this.workerDetailStatsByParent, parentKey)
      )
        ? this.workerDetailStatsByParent[parentKey]
        : null;
      const workerStats = workerFilteredStats || workerParentStats;
      if (workerStats) {
        const matchedCount = Number(workerStats.matchedCount ?? 0);
        const statTotal = Number(workerStats.totalCount ?? totalCount);
        const isNarrowed = Boolean(
          this.activeAdvFilterCount > 0 ||
          workerStats.isDetailNarrowed ||
          matchedCount < statTotal
        );
        if (!isNarrowed) {
          return {
            isFiltered: false,
            matchedCount: statTotal,
            totalCount: statTotal,
            isFilteredByProcessType: false,
            stats: null,
          };
        }
        return {
          isFiltered: true,
          matchedCount,
          totalCount: statTotal,
          isFilteredByProcessType,
          stats: workerStats,
        };
      }
      const res = filterDetailsForItem(charge, {
        moduleType: 'charge',
        advFilter: this.advFilter,
        searchQuery: this.searchQuery,
        lookups: this._buildDetailFilterLookups(),
        lang: this.currentLang || this.$i18n?.locale || 'en',
      });
      const matchedCount = Number(res?.matchedCount ?? 0);
      const resTotal = Number(res?.totalCount ?? totalCount);
      const isNarrowed = Boolean(
        this.activeAdvFilterCount > 0 ||
        res?.isDetailNarrowed ||
        matchedCount < resTotal
      );
      if (!isNarrowed) {
        return {
          isFiltered: false,
          matchedCount: resTotal,
          totalCount: resTotal,
          isFilteredByProcessType: false,
          stats: null,
        };
      }
      return {
        isFiltered: true,
        matchedCount,
        totalCount: resTotal,
        isFilteredByProcessType,
        stats: {
          matchedCount,
          totalCount: resTotal,
          weight: Number(res?.weight || 0),
          weightInvoice: Number(res?.weightInvoice || 0),
          price: Number(res?.price || 0),
          boxes: Number(res?.boxes || 0),
          secondaryPackagingCost: Number(res?.secondaryPackagingCost || 0),
          isDetailNarrowed: Boolean(res?.isDetailNarrowed),
        },
      };
    },
    groupDetails(charge) {
      if (!charge) return [];
      const version = this._detailFilterVersion || 0;
      if (charge._cachedGroupDetails && charge._cachedGroupDetailsVersion === version) {
        return charge._cachedGroupDetails;
      }
      const groups = {};
      this.getFilteredDetails(charge).forEach(dc => {
        const catId = dc.detail_charge_category_id;
        if (!groups[catId]) groups[catId] = { category: dc.detail_charge_category, items: [], totalW: 0, totalP: 0, totalWI: 0 };
        groups[catId].items.push(dc);
        groups[catId].totalW += Number(dc.weight || 0);
        groups[catId].totalP += Number(dc.total_price || 0);
        groups[catId].totalWI += Number(dc.weight_invoice || 0);
      });
      charge._cachedGroupDetails = Object.values(groups);
      charge._cachedGroupDetailsVersion = version;
      return charge._cachedGroupDetails;
    },
    resolveFishProcessTypeName(pid) {
      const numId = Number(pid);
      const opt = (this.fishProcessTypeOptions || []).find(p => Number(p.value) === numId);
      if (opt?.rawTitle) return opt.rawTitle;
      const proc = this.fishProcessTypeById.get(numId);
      if (proc) return proc[`name_${this.currentLang}`] || proc.name || `#${pid}`;
      return opt?.title || `#${pid}`;
    },
    articleName(dc) {
      if (!dc.stockable_type || dc.stockable_type === 'text') return dc.article_description || '-';
      const s = dc.stockable; return s ? (s.name || s[`name_${this.currentLang}`] || '-') : '-';
    },
    articleFamily(dc) {
      if (dc?.stockable_type === 'FishType' || String(dc?.stockable_type || '').includes('FishType')) {
        const storeFt = this.fishTypeById.get(Number(dc.stockable_id ?? dc.stockable?.id));
        const famId = dc.stockable?.fish_family_id ?? storeFt?.fish_family_id;
        if (famId != null) {
          const fam = this.fishFamilyById.get(Number(famId));
          return fam ? (fam[`name_${this.currentLang}`] || fam.name || '-') : '-';
        }
      }
      return '-';
    },
    articleProcessType(dc) {
      if (!dc?.stockable_type || (dc.stockable_type !== 'FishType' && !String(dc.stockable_type).includes('FishType'))) {
        return null;
      }
      const storeFt = this.fishTypeById.get(Number(dc.stockable_id ?? dc.stockable?.id));
      const rawPid = dc.stockable?.fish_process_type_id ?? dc.stockable?.fish_process_type?.id ?? storeFt?.fish_process_type_id ?? null;
      const pid = rawPid != null && rawPid !== '' ? Number(rawPid) : null;
      const proc = (pid != null && Number.isFinite(pid)) ? this.fishProcessTypeById.get(pid) : null;
      const inlineProc = dc.stockable?.fish_process_type || null;
      const langKey = `name_${this.currentLang}`;
      const name = proc?.[langKey] || proc?.name || inlineProc?.[langKey] || inlineProc?.name || dc.stockable?.process || storeFt?.process || null;
      if (!name) return null;
      return {
        name,
        color: proc?.productivity_color || inlineProc?.productivity_color || '#42A5F5',
      };
    },
    catHasProduction(charge) { const cat = this.cats.find(c => c.id === charge.charge_category_id); return cat && cat.is_production },
    catHasQualityControl(charge) {
      const storeCat = this.cats.find(c => Number(c.id) === Number(charge?.charge_category_id));
      if (storeCat && storeCat.enable_quality_control !== undefined) {
        return Boolean(storeCat.enable_quality_control);
      }
      return Boolean(charge?.charge_category?.enable_quality_control);
    },
    clearAdvFilters() {
      this.advFilter = {
        articleTypes: [],
        articleType: null,
        fishFamilies: [],
        fishFreshFrozen: [],
        fishProcessTypes: [],
        fishTypes: [],
        guanoTypes: [],
        packageTypes: [],
        warehouses: [],
      };
      this._invalidateDetailFilterCache(true);
      this.dispatchWorkerFilter(0);
    },
    clearAllFilters() {
      this.searchQuery = '';
      this.invoiceStatusFilter = 'all';
      this.priceMismatchOnly = false;
      this.colFilters = {};
      this.clearAdvFilters();
      if (this.resetTableScroll) this.resetTableScroll();
    },
    removeAdvFilterItem(category, val) {
      if (!this.advFilter) return;
      if (Array.isArray(this.advFilter[category])) {
        this.advFilter[category] = this.advFilter[category].filter(x => String(x) !== String(val));
      } else if (String(this.advFilter[category]) === String(val)) {
        this.advFilter[category] = null;
      }
      this._invalidateDetailFilterCache(true);
      this.dispatchWorkerFilter(0);
    },
    confirmDelete(id) { this.deleteId = id; this.deleteBulk = false; this.deleteDialog = true },
    confirmBulkDelete() { this.deleteBulk = true; this.deleteDialog = true },
    async execDelete() {
      this.deleting = true;
      try {
        const ids = (this.deleteBulk ? this.selected : [this.deleteId]).map(Number).filter(Boolean);
        await axios.delete('/api/charge', { data: { ids } });
        const idSet = new Set(ids);
        this.charges = this.charges.filter(c => !idSet.has(Number(c.id)));
        this._syncWorkerAfterPatch();
        this.main.add_snackbar({ show: true, message: this.$t('charges_deleted_successfully'), color: 'success' });
        this.selected = []; this.deleteDialog = false;
        mitt.emit('model-changed', {
          model: 'Charge',
          action: 'deleted',
          record_id: ids.length === 1 ? ids[0] : 0,
          record_ids: ids,
          _local: true,
        });
      } catch (e) { console.error(e) }
      this.deleting = false;
    },
    onBulkUpdated(payload) {
      const updated = payload?.records || [];
      const isMulti = updated.length > 1;
      let changed = false;
      const updatedIds = [];
      for (const rec of updated) {
        updatedIds.push(Number(rec.id));
        const res = patchDateScopedList(this.charges, {
          model: 'Charge',
          action: 'updated',
          record_id: rec.id,
          record_data: rec,
        }, {
          dateRange: this.dateRange,
          mapFn: r => this.mapCharge(r),
          mergeFieldsFn: (m, p) => this._mergeChargeFields(m, p),
        });
        if (res.changed) changed = true;
        mitt.emit('model-changed', {
          model: 'Charge',
          action: 'updated',
          record_id: Number(rec.id),
          record_data: isMulti ? { ...rec, _is_bulk_part: true } : rec,
          _local: true,
        });
      }
      if (payload?.warehouse_touched) {
        mitt.emit('model-changed', {
          model: 'WarehouseBalance',
          action: 'updated',
          record_id: 0,
          record_data: { warehouse_touched: true, is_bulk_summary: true },
          _local: true,
        });
      }
      this._closeExpandedForIds(updatedIds);
      this._invalidateDetailFilterCache(true);
      if (changed || updated.length > 0) this._syncWorkerAfterPatch();
      this.selected = [];
      const { count, detail } = this._formatBulkSummaryDetail(payload);
      this.showSummarySnackbar({
        title: `${this.$t('bulk_edit')}: ${count} ${this.$t('records')}`,
        detail,
      });
    },
    getInvoiceYear() {
      if (this.invForm.date) {
        const d = typeof this.invForm.date === 'string' ? new Date(this.invForm.date) : this.invForm.date;
        if (!isNaN(d)) return String(d.getFullYear()).slice(-2);
      }
      return String(new Date().getFullYear()).slice(-2);
    },
    getChargeCategoryId() {
      if (!this.uninvoicedSelectedCharges.length) return null;
      const ids = [...new Set(this.uninvoicedSelectedCharges.map(c => c.charge_category_id))];
      return ids.length === 1 ? ids[0] : ids[0];
    },
    async fetchNextTracking(type) {
      try {
        const params = { type: type || 'local' };
        const catId = this.getChargeCategoryId();
        if (catId) params.charge_category_id = catId;
        const dateStr = this.invForm.date ? this.fmtDate(this.invForm.date) : null;
        if (dateStr) params.date = dateStr;
        const r = await axios.get('/api/supplier_invoice/next-tracking-number', { params });
        if (r.data.next_tracking_number) {
          this.invForm.trackingNumbers = [r.data.next_tracking_number];
        }
      } catch (e) { console.error(e) }
    },
    async onTypeInvoiceChange(val) {
      this.invForm.trackingNumbers = [];
      this.invTaxOverridden = false;
      this.invForm.tax_percentage = val === 'export' ? 0 : this.csStore.defaultTvaRate;
      if (val) await this.fetchNextTracking(val);
    },
    onInvTvaChange(val) {
      if (val === null || val === undefined || val === '') {
        this.resetInvTvaOverride();
        return;
      }
      const n = Number(val);
      this.invTaxOverridden = true;
      this.invForm.tax_percentage = Number.isFinite(n) ? Math.max(0, Math.min(100, n)) : 0;
    },
    resetInvTvaOverride() {
      this.invTaxOverridden = false;
      this.invForm.tax_percentage = this.invForm.type_invoice === 'export' ? 0 : this.csStore.defaultTvaRate;
    },
    onSnackbarModelUpdate(val) {
      if (!val && this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },
    showSummarySnackbar({ isError = false, title = '', detail = '', tracking = '', supplier = '', weight = '', subtotalHt = '', tvaRate = 0, tvaAmount = '', totalTtc = '', dueDate = '', createdSupplierInvoice = null }) {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar = { show: true, isError, title, detail, tracking, supplier, weight, subtotalHt, tvaRate, tvaAmount, totalTtc, dueDate, createdSupplierInvoice };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.25);
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
        }
      }, 100);
    },
    openPaymentOrderForCreatedInvoice(inv) {
      if (!inv || !this.canCreatePaymentOrder) return;
      this.paymentOrderInitialInvoices = [inv];
      this.paymentOrderDialogOpen = true;
      this.summarySnackbar.show = false;
    },
    async onTrackingUpdate(val) {
      if (!val || !val.length) return;
      const raw = val[val.length - 1]; if (!raw || !raw.trim()) return;
      let v = raw.trim();
      const y = this.getInvoiceYear();
      const type = this.invForm.type_invoice || 'local';
      if (type === 'export') {
        if (!v.startsWith(y + '-E')) v = y + '-E' + v.replace(/^0+/, '').padStart(4, '0');
      } else {
        if (!v.startsWith(y + '-')) v = y + '-' + v.replace(/^0+/, '').padStart(4, '0');
      }
      // Replace raw with formatted
      this.invForm.trackingNumbers.splice(this.invForm.trackingNumbers.length - 1, 1);
      if (this.invForm.trackingNumbers.includes(v)) { this.main.add_snackbar({ show: true, message: this.$t('tracking_number_exists_in_invoice'), color: 'warning' }); return; }
      this.invChecking = true;
      try {
        const params = { tracking_number: v, type_invoice: type };
        const catId = this.getChargeCategoryId();
        if (catId) params.charge_category_id = catId;
        const r = await axios.get('/api/supplier_invoice/check-tracking-number', { params });
        if (r.data.exists) { this.main.add_snackbar({ show: true, message: this.$t('tracking_number_exists_in_invoice'), color: 'warning' }) }
        else { this.invForm.trackingNumbers.push(v) }
      } catch (e) { console.error(e) }
      this.invChecking = false;
    },
    async submitInvoice() {
      const uninvoicedIds = this.uninvoicedSelectedCharges.map(c => c.id);
      if (!uninvoicedIds.length || !this.invForm.trackingNumbers.length) return;
      const supplierId = this.uninvoicedSelectedCharges[0]?.supplier_id;
      const openPoAfterSave = Boolean(this.invForm.openPaymentOrderAfterSave);
      const previewDue = this.invComputedDueDate;
      const snap = {
        tracking: this.invForm.trackingNumbers.join(', '),
        supplier: this.invoiceSuppliers.join(', '),
        weight: this.main.formatDisplayNumber(this.invSelectedWeight),
        subtotalHt: this.main.formatDisplayNumber(this.invSelectedSubtotalHt),
        tvaRate: this.effectiveInvTvaRate,
        tvaAmount: this.main.formatDisplayNumber(this.invSelectedTvaAmount),
        totalTtc: this.main.formatDisplayNumber(this.invSelectedTotalTtc),
      };
      try {
        const res = await axios.post('/api/supplier_invoice', {
          date: this.fmtDate(this.invForm.date) || this.fmtDate(new Date()),
          type_invoice: this.invForm.type_invoice || 'local',
          tracking_numbers: this.invForm.trackingNumbers,
          charge_ids: uninvoicedIds,
          supplier_id: supplierId,
          tax_percentage: this.effectiveInvTvaRate,
          tva_rate: this.effectiveInvTvaRate,
        });
        const createdInvoice = res.data?.supplier_invoice || null;
        const resolvedDue = createdInvoice?.effective_due_date || createdInvoice?.due_date || previewDue;
        this.showSummarySnackbar({
          title: this.$t('invoice_created_successfully'),
          ...snap,
          dueDate: resolvedDue ? this.main.formateDate(resolvedDue) : '',
          createdSupplierInvoice: createdInvoice,
        });
        this.invTaxOverridden = false;
        this.invForm = { date: null, type_invoice: 'local', trackingNumbers: [], trackingInput: '', tax_percentage: this.csStore.defaultTvaRate, openPaymentOrderAfterSave: false };
        this.showInvoice = false;
        if (createdInvoice) {
          const invoicePayload = {
            model: 'SupplierInvoice',
            action: 'created',
            record_id: Number(createdInvoice.id),
            record_data: { ...createdInvoice, charge_ids: uninvoicedIds },
            _local: true,
          };
          patchLinkedInvoiceRefs(this.charges, invoicePayload, {
            targetIdsField: 'charge_ids',
            idKey: 'invoice_id',
            relKey: 'supplier_invoice',
            mappedRelKey: '_invoice_state',
            isInvoicedKey: '_is_invoiced',
          });
          this.markRecentlyInvoiced(uninvoicedIds);
          this._syncWorkerAfterPatch();
          mitt.emit('model-changed', invoicePayload);
        }
        this.selected = [];
        if (openPoAfterSave && createdInvoice) {
          this.openPaymentOrderForCreatedInvoice(createdInvoice);
        }
      } catch (e) {
        console.error(e);
        this.showSummarySnackbar({ isError: true, title: e.response?.data?.message || this.$t('error') });
      }
    },
    cancelInvoice() {
      this.selected = [];
      this.invTaxOverridden = false;
      this.invForm = { date: null, type_invoice: 'local', trackingNumbers: [], trackingInput: '', tax_percentage: this.csStore.defaultTvaRate, openPaymentOrderAfterSave: false };
      this.showInvoice = false;
    },
    exportExcel() {
      const data = this.colFilteredItems.map(c => { const row = {}; this.headers.filter(h => h.key !== 'actions' && h.key !== 'expand').forEach(h => { row[h.title] = this.cellText(h.key, c) }); return row });
      const ws = XLSX.utils.json_to_sheet(data); const wb = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(wb, ws, 'Charges'); XLSX.writeFile(wb, `charges_${this.today}.xlsx`);
    },
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.main.add_snackbar({ show: true, message: this.$t('copy_success'), color: 'success' });
        }).catch(() => {
          this.main.add_snackbar({ show: true, message: String(text), color: '#42A5F5' });
        });
      } else {
        this.main.add_snackbar({ show: true, message: String(text), color: '#42A5F5' });
      }
    },
    getCheckboxColWidth() {
      return 72;
    },
    getActionsColWidth() {
      return 172;
    },
    getChargeSupplierInvoiceIds(item) {
      if (!item || item._is_invoiced === false) return [];
      const raw = [];
      if (Array.isArray(item.supplier_invoice_ids)) raw.push(...item.supplier_invoice_ids);
      if (item.invoice_id) raw.push(item.invoice_id);
      if (item.supplier_invoice_id) raw.push(item.supplier_invoice_id);
      if (item.supplier_invoice?.id) raw.push(item.supplier_invoice.id);
      return [...new Set(raw.map(Number).filter((id) => Number.isFinite(id) && id > 0))];
    },
    openChargeInvoice(item) {
      const ids = this.getChargeSupplierInvoiceIds(item);
      if (!ids.length) return;
      this.$router.push({ name: 'view_supplier_invoice', query: { ids } });
    },
    getChargeMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions (Top horizontal card in FileContextMenu)
      const commonItems = [
        {
          title: this.$t('view'),
          icon: 'mdi-eye-outline',
          color: '#42A5F5',
          action: () => this.$router.push({ name: 'view_charge', params: { id: item.id } })
        }
      ];

      if (typeof this.exportTableToExcel === 'function') {
        commonItems.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`charge_${item.reference || item.id}`, [item])
        });
      }

      const refText = item.reference || (item.reception_tracking_number && item.reception_tracking_number.length ? item.reception_tracking_number.join(', ') : null) || item.id;
      if (refText) {
        commonItems.push({
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(refText)
        });
      }

      if (this.auth.hasPermission('charges.edit')) {
        commonItems.push({
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: 'warning',
          disabled: !!item._is_invoiced,
          action: () => this.$router.push({ name: 'edit_charge', params: { id: item.id } })
        });
      }

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Workflows & Quality
      const workflowItems = [];
      if (this.catHasProduction(item)) {
        if (!item.production) {
          workflowItems.push({
            title: this.$t('add_production'),
            icon: 'mdi-factory',
            color: 'purple',
            action: () => this.$router.push({ name: 'add_production', query: { charge_id: item.id } })
          });
        } else {
          workflowItems.push({
            title: this.$t('view_production'),
            icon: 'mdi-factory',
            color: 'purple',
            action: () => this.$router.push({ name: 'view_production', params: { id: item.production.id } })
          });
        }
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
      if (this.auth.hasPermission('charges.delete')) {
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
              disabled: !!item._is_invoiced,
              action: () => this.confirmDelete(item.id)
            }
          ]
        });
      }

      return sections;
    },
  },
  watch: {
    searchQuery() {
      this._invalidateDetailFilterCache(true);
      const delay = this.searchQuery && String(this.searchQuery).trim() ? 150 : 0;
      this.dispatchWorkerFilter(delay);
      if (this.resetTableScroll) this.resetTableScroll();
    },
    invoiceStatusFilter() {
      if (this.resetTableScroll) this.resetTableScroll();
    },
    priceMismatchOnly() {
      if (this.resetTableScroll) this.resetTableScroll();
    },
    colFilters: {
      handler() {
        this._invalidateDetailFilterCache(true);
        this.dispatchWorkerFilter(0);
        if (this.resetTableScroll) this.resetTableScroll();
      },
      deep: true,
    },
    advFilter: {
      handler() {
        this._invalidateDetailFilterCache(true);
        this.dispatchWorkerFilter(0);
        if (this.resetTableScroll) this.resetTableScroll();
      },
      deep: true,
    },
    colSorts: {
      handler() {
        this.dispatchWorkerFilter(0);
      },
      deep: true,
    },
    chartMode() {
      this.dispatchWorkerFilter(0);
    },
    'fishProcessTypes.length'() {
      this._invalidateDetailFilterCache(true);
      if (this._hasLoaded || (this.charges && this.charges.length)) {
        this._syncWorkerAfterPatch(50);
      }
    },
    'fishTypes.length'() {
      this._invalidateDetailFilterCache(true);
      if (this._hasLoaded || (this.charges && this.charges.length)) {
        this._syncWorkerAfterPatch(50);
      }
    },
    'packageTypeStore.priceVersion'() {
      const vKey = this._getCombinedPriceVersionKey();
      if (vKey !== this._lastEvaluatedPriceVersion && (this._hasLoaded || (this.charges && this.charges.length))) {
        this._recomputeAllPriceMismatches();
      }
    },
    'fishTypeStore.priceVersion'() {
      const vKey = this._getCombinedPriceVersionKey();
      if (vKey !== this._lastEvaluatedPriceVersion && (this._hasLoaded || (this.charges && this.charges.length))) {
        this._recomputeAllPriceMismatches();
      }
    },
    'guanoTypeStore.priceVersion'() {
      const vKey = this._getCombinedPriceVersionKey();
      if (vKey !== this._lastEvaluatedPriceVersion && (this._hasLoaded || (this.charges && this.charges.length))) {
        this._recomputeAllPriceMismatches();
      }
    },
    currentLang() {
      this._refreshQcLabelsForLang();
      this._refreshPriceLabelsForLang();
      this._invalidateDetailFilterCache(false);
      if (this._hasLoaded || (this.charges && this.charges.length)) {
        this._syncWorkerAfterPatch(50);
      }
    },
    'csStore.defaultTvaRate'() {
      if (!this.invTaxOverridden) {
        this.invForm.tax_percentage = this.invForm.type_invoice === 'export' ? 0 : this.csStore.defaultTvaRate;
      }
    },
  },
};
