import { toRaw } from 'vue';
import axios from 'axios';
import TableEmptyState from '@/components/common/TableEmptyState.vue';
import { gqlGetProductions, gqlGetProductionAnalytics } from '@/services/appGraphql.js';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { useSupplier } from '@/stores/Supplier';
import { useClient } from '@/stores/Client';
import { useProductionCategory } from '@/stores/ProductionCategory';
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
import { getDatePresetRange, detectMatchingPreset, getDatePresetOptions } from '@/utils/datePresets.js';
import {
  patchDateScopedList,
  patchLinkedInvoiceRefs,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
  extractWsPayload,
  normalizeYmd,
} from '@/utils/wsTablePatch.js';
import { summarizeRecordQc, QC_ACCENT } from '@/utils/qcEvaluation';
export default {
  name: 'ListProduction',
  components: { TableEmptyState },
  data() {
    const range = getDatePresetRange('this_week');
    const start = range ? range.start : new Date();
    const end = range ? range.end : new Date();
    return {
      productions: [], loading: false, selected: [],
      _isActive: true,
      _hasLoaded: false,
      _skipInitialActivated: false,
      _suppressNextDateRangeFetch: false,
      _lastRequestedRangeKey: '',
      _fetchInFlight: null,
      _fetchInFlightKey: '',
      _fetchSeq: 0,
      _analyticsInFlight: null,
      _analyticsInFlightKey: '',
      _analyticsSeq: 0,
      _lastWsSeq: 0,
      _wsDirty: false,
      _closedYearsLoadedAt: 0,
      showBulkEdit: false,
      tableModuleKey: 'production',
      moduleColor: '#00897B',
      searchQuery: '',
      dateRange: [start, end], dateMenu: false,
      datePreset: 'this_week',
      colFilters: {}, colSorts: [], pinState: {},
      invoiceStatusFilter: 'all',
      priceMismatchOnly: false,
      _lastEvaluatedPriceVersion: '',
      recentlyInvoicedIds: {},
      expanded: {},
      showAdvanced: false, showInvoice: false,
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
      invForm: { date: null, type_invoice: 'local', invoiceKind: 'supplier', trackingNumbers: [], trackingInput: '', openPaymentOrderAfterSave: false },
      invChecking: false,
      paymentOrderDialogOpen: false,
      paymentOrderInitialInvoices: [],
      deleteDialog: false, deleting: false, deleteId: null, deleteBulk: false,
      filterMenus: {},
      columnOrder: null, dragCol: null, dragOverCol: null,
      colWidths: {},
      chartMode: 'daily',
      analyticsData: null,
      analyticsLoading: false,
      closedYears: [],
      workerFilteredIds: null,
      workerTotals: null,
      workerCategoryStats: null,
      workerChartBuckets: null,
      workerFilterOptions: {},
      workerFilterOptionCounts: {},
      workerSecondaryPackagingStats: null,
      workerHasDetailFilter: false,
      workerFilteredDetailIdsByParent: null,
      workerFilteredDetailStatsByParent: null,
      workerDetailTotals: null,
      workerDetailStatsByParent: null,
      _detailFilterVersion: 0,
      isWorkerFiltering: false,
      summarySnackbar: {
        show: false,
        title: '',
        detail: '',
        color: 'success',
        isError: false,
        tracking: '',
        partnerLabel: '',
        partner: '',
        weight: '',
        subtotalHt: '',
        tvaRate: 0,
        tvaAmount: '',
        totalTtc: '',
        dueDate: '',
        createdSupplierInvoice: null,
      },
      snackbarProgress: 100,
      snackbarTimer: null,
      secPackDisplayMode: (typeof localStorage !== 'undefined' && localStorage.getItem('jupiter_sec_pack_display_mode')) || 'price',
    };
  },
  computed: {
    main() { return useMain() },
    canCreateProduction() {
      return useAuth().hasPermission('production.create');
    },
    canEditProduction() {
      return useAuth().hasPermission('production.edit');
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
    supplierStore() { return useSupplier() },
    clientStore() { return useClient() },
    currentLang() { return useMain().lang?.code || 'en' },
    currentCurrency() { return useMain().currency || 'Dh' },
    isDarkTheme() { return Boolean(useMain().is_dark) },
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
    cats() { return useProductionCategory().list },
    fishFamilies() { return useFishFamily().list },
    fishTypeStore() { return useFishType() },
    fishTypes() { return this.fishTypeStore.list },
    guanoTypeStore() { return useGuanoType() },
    guanoTypes() { return this.guanoTypeStore.list },
    packageTypes() { return usePackageType().list },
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
    activeFilterCount() {
      let count = 0;
      if (this.searchQuery && this.searchQuery.trim()) count++;
      if (this.invoiceStatusFilter && this.invoiceStatusFilter !== 'all') count++;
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
      const items = this.productions || [];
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
        { title: this.$t('production_category'), key: 'production_category_id', align: 'center' },
        { title: this.$t('production_type'), key: 'production_type', align: 'center' },
        { title: this.$t('supplier'), key: '_suppliers', align: 'center' },
        { title: this.$t('production_tracking_number'), key: '_tracking', align: 'center' },
        { title: this.$t('linked_charge'), key: '_charge', align: 'center' },
        { title: this.$t('total_weight'), key: 'total_weight', align: 'center' },
        { title: this.$t('total_price'), key: 'total_price', align: 'center' },
        { title: this.$t('invoice_state'), key: '_invoice_state', align: 'center' },
        { title: this.$t('quality_control'), key: '_qc_status', align: 'center', width: 130 },
        { title: this.$t('unit_price_status_col'), key: '_price_status', align: 'center', width: 132, skeletonType: 'chip' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, fixed: true, width: 184 },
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
      const arr = this.productions || [];
      for (let i = 0; i < arr.length; i++) {
        m.set(arr[i].id, arr[i]);
      }
      return m;
    },
    spotlightBaseItems() {
      if (!this.workerFilteredIds) {
        return this.productions || [];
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
      const base = this.spotlightBaseItems || [];
      let invoiced = 0;
      for (let i = 0; i < base.length; i++) {
        if (base[i]?._is_invoiced) invoiced++;
      }
      return {
        total: base.length,
        invoiced,
        notInvoiced: base.length - invoiced,
      };
    },
    priceMismatchCount() {
      const base = this.spotlightBaseItems || [];
      let count = 0;
      for (let i = 0; i < base.length; i++) {
        const it = base[i];
        if (this.invoiceStatusFilter === 'invoiced' && !it?._is_invoiced) continue;
        if (this.invoiceStatusFilter === 'not_invoiced' && it?._is_invoiced) continue;
        if (it?._has_price_mismatch) count++;
      }
      return count;
    },
    colFilteredItems() {
      let base = this.spotlightBaseItems;
      if (this.invoiceStatusFilter === 'invoiced') {
        base = base.filter(it => Boolean(it?._is_invoiced));
      } else if (this.invoiceStatusFilter === 'not_invoiced') {
        base = base.filter(it => !it?._is_invoiced);
      }
      if (this.priceMismatchOnly) {
        base = base.filter(it => Boolean(it?._has_price_mismatch));
      }
      return base;
    },
    totalWeight() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalWeight === 'number') {
        return this.workerTotals.totalWeight;
      }
      return this.colFilteredItems.reduce((s, c) => s + Number(c.total_weight || 0), 0);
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
          weightInvoice: 0,
          price: Number(this.totalPrice || 0),
          secondaryPackagingCost: Number(this.totalSecondaryPackagingCost || 0),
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
          weightInvoice: 0,
          price: Number(dt.totalPrice || 0),
          secondaryPackagingCost: Number(dt.totalSecondaryPackagingCost || 0),
          boxes: Number(dt.totalBoxes || 0),
          matchedDetailCount: Number(dt.matchedDetailCount || 0),
          totalDetailCount: Number(dt.totalDetailCount || 0),
          isDetailFiltered: Boolean(dt.isDetailFiltered),
        };
      }
      const dt = computeDetailTotalsForItems(this.colFilteredItems, {
        moduleType: 'production',
        advFilter: this.advFilter,
        searchQuery: this.searchQuery,
        lookups: this._buildDetailFilterLookups(),
        lang: this.currentLang || this.$i18n?.locale || 'en',
        detailStatsByParent: !this.isWorkerFiltering ? this.workerDetailStatsByParent : null,
      });
      return {
        weight: Number(dt?.totalWeight || 0),
        weightInvoice: 0,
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
    tfootTotalPrice() {
      return this.main.formatDisplayNumber(this.tfootSummary.price);
    },
    totalSecondaryPackagingCost() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalSecondaryPackagingCost === 'number') {
        return this.workerTotals.totalSecondaryPackagingCost;
      }
      return this.colFilteredItems.reduce((s, c) => s + Number(c.total_secondary_packaging_cost || 0), 0);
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
    totalInvoiceWeight() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalInvoiceWeight === 'number') {
        return this.workerTotals.totalInvoiceWeight;
      }
      return this.colFilteredItems.filter(c => c._is_invoiced).reduce((s, c) => s + Number(c.total_weight || 0), 0);
    },
    totalInvoicePrice() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerTotals && typeof this.workerTotals.totalInvoicePrice === 'number') {
        return this.workerTotals.totalInvoicePrice;
      }
      return this.colFilteredItems.filter(c => c._is_invoiced).reduce((s, c) => s + Number(c.total_price || 0), 0);
    },
    totalFreshReception() {
      return (this.analyticsData?.fresh_reception || []).reduce((s, p) => s + (p.y || 0), 0);
    },
    totalFrozenProduction() {
      return (this.analyticsData?.frozen_production || []).reduce((s, p) => s + (p.y || 0), 0);
    },
    totalGuanoProduction() {
      return (this.analyticsData?.guano_production || []).reduce((s, p) => s + (p.y || 0), 0);
    },
    totalEquilibrium() {
      return (this.analyticsData?.equilibrium || []).reduce((s, p) => s + (p.y || 0), 0);
    },
    secondaryPackagingStats() {
      const sortComponents = (a, b) => {
        if (b.total_cost !== a.total_cost) return b.total_cost - a.total_cost;
        if (b.qte !== a.qte) return b.qte - a.qte;
        return String(a.label || a.name || a.key || '').localeCompare(String(b.label || b.name || b.key || ''));
      };

      if (
        this.invoiceStatusFilter === 'all' &&
        !this.priceMismatchOnly &&
        !this.isWorkerFiltering &&
        this.workerSecondaryPackagingStats &&
        Array.isArray(this.workerSecondaryPackagingStats.components)
      ) {
        const w = this.workerSecondaryPackagingStats;
        const items = w.components
          .map(c => ({
            ...c,
            label: c.name || c.label || c.key,
            qte: Math.round((Number(c.qte) || 0) * 1000) / 1000,
            total_cost: Math.round((Number(c.total_cost) || 0) * 100) / 100,
          }))
          .filter(c => c.qte > 0 || c.total_cost > 0)
          .sort(sortComponents);
        return {
          items,
          components: items,
          total_cost: Math.round((Number(w.grandTotal) || 0) * 100) / 100,
          totalBoxes: Math.round((Number(w.totalBoxes) || 0) * 100) / 100,
          manualCount: Number(w.manualCount || 0),
          autoCount: 0,
          noneCount: Number(w.noneCount || 0),
        };
      }

      const comps = {};

      const addComp = (key, name, unit, qte, cost, isCustom = false) => {
        if (!key) return;
        const safeQte = Number(qte || 0);
        const safeCost = Number(cost || 0);
        if (safeQte <= 0 && safeCost <= 0) return;
        const resolvedUnit = unit || '';
        if (!comps[key]) {
          comps[key] = {
            key,
            label: name || key,
            unit: resolvedUnit,
            qte: 0,
            total_cost: 0,
            is_custom: Boolean(isCustom),
          };
        } else if (resolvedUnit && !comps[key].unit) {
          comps[key].unit = resolvedUnit;
        }
        comps[key].qte += safeQte;
        comps[key].total_cost += safeCost;
      };

      let directSum = 0;
      let totalBoxes = 0;
      let manualCount = 0;
      let noneCount = 0;

      this.colFilteredItems.forEach(prod => {
        const breakdown = this._parseSecPkgJson(prod.secondary_packaging_breakdown);
        const mode = this.getProductionSecPkgMode(prod);

        if (mode === 'manual') {
          manualCount++;
          const manualBreakdown =
            breakdown &&
            breakdown.mode !== 'automatic' &&
            Array.isArray(breakdown.components) &&
            breakdown.components.length > 0
              ? breakdown
              : null;
          if (manualBreakdown) {
            totalBoxes += Number(manualBreakdown.nbr_box || 0);
            directSum += Number(manualBreakdown.total_cost ?? prod.total_secondary_packaging_cost ?? 0);
            manualBreakdown.components.forEach(c => {
              if (!c) return;
              const k = c.key || c.name;
              const q = Number(c.qte || 0);
              const up = Number(c.unit_price ?? c.price ?? 0);
              const tc = c.total_cost != null ? Number(c.total_cost) : (q * up);
              addComp(k, c.name || k, c.unit || '', q, tc, c.is_custom);
            });
          } else {
            const pkgRows = Array.isArray(prod.detail_production_packages) ? prod.detail_production_packages : [];
            pkgRows.forEach((pr, idx) => {
              const b = Number(pr?.nbr_box || 0);
              const mult = Number(pr?.multiplier ?? 1) > 0 ? Number(pr.multiplier) : 1;
              const qty = pr?.consumed_quantity != null ? Number(pr.consumed_quantity) : (b * mult);
              totalBoxes += b;
              const pt = pr?.package_type || (this.packageTypes || []).find(p => Number(p.id) === Number(pr?.package_type_id));
              const pName = pt ? (pt[`name_${this.currentLang}`] || pt.name || pt.name_fr || pt.name_en || `#${pt.id}`) : `#${pr?.package_type_id || idx}`;
              const up = Number(pr?.unit_price || 0);
              const tc = pr?.total_cost != null ? Number(pr.total_cost) : (qty * up);
              addComp(`pkg_${pr?.package_type_id || idx}`, pName, 'pcs', qty, tc, true);
            });
            directSum += Number(prod.total_secondary_packaging_cost || 0);
          }
          return;
        }

        noneCount++;
      });

      const items = Object.values(comps)
        .map(c => ({
          ...c,
          qte: Math.round(c.qte * 1000) / 1000,
          total_cost: Math.round(c.total_cost * 100) / 100,
        }))
        .filter(c => c.qte > 0 || c.total_cost > 0)
        .sort(sortComponents);

      const calculatedTotal = items.reduce((sum, i) => sum + i.total_cost, 0);
      const grandTotal = Math.max(Math.round(calculatedTotal * 100) / 100, Math.round(directSum * 100) / 100);

      return {
        items,
        components: items,
        total_cost: grandTotal,
        totalBoxes: Math.round(totalBoxes * 100) / 100,
        manualCount,
        autoCount: 0,
        noneCount,
      };
    },
    categoryStats() {
      if (this.invoiceStatusFilter === 'all' && !this.priceMismatchOnly && this.workerCategoryStats && this.workerCategoryStats.length) {
        return this.workerCategoryStats;
      }
      const lang = this.currentLang; const map = {};
      this.colFilteredItems.forEach(c => { const catId = c.production_category_id; if (!map[catId]) { const cat = this.cats.find(x => x.id === catId); map[catId] = { name: cat ? (cat[`name_${lang}`] || cat.name || `#${catId}`) : `#${catId}`, weight: 0, price: 0, invoiceWeight: 0, invoicePrice: 0, count: 0 } } map[catId].weight += Number(c.total_weight || 0); map[catId].price += Number(c.total_price || 0); if (c._is_invoiced) { map[catId].invoiceWeight += Number(c.total_weight || 0); map[catId].invoicePrice += Number(c.total_price || 0); } map[catId].count++ });
      return Object.values(map);
    },
    chartSeries() {
      const d = this.analyticsData;
      if (!d) return [{ name: '-', data: [] }];
      const barSeries = [
        { name: this.$t('fresh_reception') + ' (Kg)', type: 'bar', data: d.fresh_reception || [] },
        { name: this.$t('frozen_production') + ' (Kg)', type: 'bar', data: d.frozen_production || [] },
        { name: this.$t('guano_production') + ' (Kg)', type: 'bar', data: d.guano_production || [] },
        { name: this.$t('equilibrium') + ' (Kg)', type: 'bar', data: d.equilibrium || [] },
      ];
      const yieldLines = (d.yield_series || []).map(ys => ({
        name: ys.name + ' ' + this.$t('yield') + ' (%)',
        type: 'line',
        data: (ys.data || []).map(pt => ({
          x: pt?.x,
          y: Number.isFinite(Number(pt?.y)) ? Number(pt.y) : 0,
        })),
      }));
      return [...barSeries, ...yieldLines];
    },
    chartColors() {
      const d = this.analyticsData;
      const barColors = ['#42A5F5', '#AB47BC', '#8D6E63', '#edcd00ff'];
      const yieldColors = (d?.yield_series || []).map(ys => ys.color || '#FF9800');
      return [...barColors, ...yieldColors];
    },
    chartOptions() {
      const eqData = this.analyticsData?.equilibrium || [];
      const yieldCount = (this.analyticsData?.yield_series || []).length;
      // stroke widths: 0 for bars, 3 for lines
      const strokeWidths = [0, 0, 0, 0, ...Array(yieldCount).fill(3)];
      // Positional yaxis: one per series. All bar axes share the same seriesName for stacking.
      const yieldSeries = this.analyticsData?.yield_series || [];
      const firstBarName = this.$t('fresh_reception') + ' (Kg)';
      const yaxisArr = [
        {
          seriesName: firstBarName,
          title: { text: this.$t('total_weight') + ' (Kg)', style: { fontSize: '11px', fontWeight: 700, color: '#00897B' } },
          labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) },
        },
        { seriesName: firstBarName, show: false, labels: { formatter: v => '' } },
        { seriesName: firstBarName, show: false, labels: { formatter: v => '' } },
        { seriesName: firstBarName, show: false, labels: { formatter: v => '' } },
      ];
      const hasPositiveYield = yieldSeries.some(ys => (ys.data || []).some(pt => Number(pt?.y || 0) > 0));
      yieldSeries.forEach((ys, i) => {
        yaxisArr.push({
          opposite: true,
          seriesName: ys.name + ' ' + this.$t('yield') + ' (%)',
          show: i === 0,
          title: i === 0 ? { text: this.$t('yield') + ' (%)', style: { fontSize: '11px', fontWeight: 700, color: '#FF9800' } } : undefined,
          labels: {
            style: { fontSize: '10px' },
            formatter: v => (v !== null && v !== undefined && Number.isFinite(Number(v)) ? Math.round(Number(v)) + '%' : '0%'),
          },
          min: 0,
          ...(hasPositiveYield ? {} : { max: 100 }),
        });
      });
      return {
        chart: { type: 'line', height: 300, stacked: true, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', animations: { enabled: true, easing: 'easeinout', speed: 600 } },
        plotOptions: { bar: { columnWidth: '60%', borderRadius: 3, colors: { ranges: [{ from: -999999999, to: -0.001, color: '#EF5350' }] } } },
        stroke: { width: strokeWidths, curve: 'smooth' },
        colors: this.chartColors,
        xaxis: { type: 'category', labels: { style: { fontSize: '10px', fontWeight: 600 }, rotate: -45, rotateAlways: this.chartMode === 'daily' }, tooltip: { enabled: false } },
        yaxis: yaxisArr,
        tooltip: {
          shared: true, intersect: false, y: {
            formatter: (v, { seriesIndex, dataPointIndex }) => {
              if (seriesIndex >= 4) {
                return v !== null && v !== undefined && Number.isFinite(Number(v)) ? Math.round(Number(v)) + '%' : '0%';
              }
              const safeVal = v !== null && v !== undefined && Number.isFinite(Number(v)) ? Number(v) : 0;
              let txt = this.main.formatDisplayNumber(safeVal) + ' Kg';
              if (seriesIndex === 3 && eqData[dataPointIndex]) {
                txt += ' (' + this.$t(eqData[dataPointIndex].label || 'equilibrium') + ')';
              }
              return txt;
            }
          }
        },
        grid: { borderColor: 'rgba(0, 0, 0, 0.24)', strokeDashArray: 2 },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: this.isDarkTheme ? 'dark' : 'light' },
        markers: { size: Array(4).fill(0).concat(Array(yieldCount).fill(4)), hover: { sizeOffset: 2 } },
      };
    },
    selectedProductions() { return this.productions.filter(c => this.selectedSet.has(c.id)) },
    uninvoicedSelectedProductions() { return this.selectedProductions.filter(c => !c._is_invoiced) },
    invoiceSuppliers() { const s = new Set(); this.uninvoicedSelectedProductions.forEach(c => { if (c.supplier?.name) s.add(c.supplier.name); if (c.client?.name) s.add(c.client.name) }); return [...s] },
    invPartnerObj() {
      const first = this.uninvoicedSelectedProductions[0];
      if (!first) return null;
      if (this.invForm.invoiceKind === 'supplier') {
        const sid = first.supplier_id;
        return (this.supplierStore.list || []).find(s => Number(s.id) === Number(sid)) || first.supplier || null;
      }
      const cid = first.client_id;
      return (this.clientStore.list || []).find(c => Number(c.id) === Number(cid)) || first.client || null;
    },
    invPartnerDelayDays() {
      const val = this.invPartnerObj?.payment_delay_days;
      return val !== null && val !== undefined && val !== '' ? Number(val) : null;
    },
    invComputedDueDate() {
      if (this.invPartnerDelayDays === null) return null;
      const baseStr = this.invForm.date ? this.fmtDate(this.invForm.date) : this.fmtDate(new Date());
      if (!baseStr) return null;
      const d = new Date(`${baseStr}T00:00:00`);
      if (isNaN(d)) return null;
      d.setDate(d.getDate() + this.invPartnerDelayDays);
      return this.fmtDate(d);
    },
    canSetupInvoice() {
      if (!this.uninvoicedSelectedProductions.length) return false;
      // For supplier invoices, all must have the same supplier_id
      if (this.invForm.invoiceKind === 'supplier') {
        const ids = this.uninvoicedSelectedProductions.map(c => c.supplier_id).filter(Boolean);
        if (!ids.length) return false;
        return new Set(ids).size === 1;
      }
      // For client invoices, all must have the same client_id
      const ids = this.uninvoicedSelectedProductions.map(c => c.client_id).filter(Boolean);
      if (!ids.length) return false;
      return new Set(ids).size === 1;
    },
    invMinDate() {
      if (!this.uninvoicedSelectedProductions.length) return null;
      const dates = this.uninvoicedSelectedProductions.map(c => new Date(c.date)).filter(d => !isNaN(d));
      return dates.length ? new Date(Math.min(...dates)) : null;
    },
    invMaxDate() {
      if (!this.uninvoicedSelectedProductions.length) return null;
      const dates = this.uninvoicedSelectedProductions.map(c => new Date(c.date)).filter(d => !isNaN(d));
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
    selectedProductionRecords() {
      const idSet = new Set((this.selected || []).map(Number));
      return (this.productions || []).filter(p => idSet.has(Number(p.id)));
    },
  },
  mounted() {
    useWarehouse().initSync?.();
    useFishProcessType().ensureLoaded?.();
    this.fishTypeStore.ensurePricesLoaded?.();
    this.guanoTypeStore.ensurePricesLoaded?.();
    this._isActive = true;
    this._skipInitialActivated = true;
    this._captureQcLabelSnapshot();
    this._capturePriceLabelSnapshot();
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    if (this.loadTableConfig) this.loadTableConfig();
    this.fetchProductions(true); this.fetchAnalytics(); this.fetchClosedYears(); mitt.on('model-changed', this.onMC);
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
      this.fetchProductions(true);
      this.fetchAnalytics();
    } else {
      if (this._getCombinedPriceVersionKey() !== this._lastEvaluatedPriceVersion) {
        this._recomputeAllPriceMismatches();
      }
      if (this._wsCatalogDirty) {
        this._wsCatalogDirty = false;
        this._clearGroupDetailsCache();
        this._syncWorkerAfterPatch(0);
      }
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    if (this.snackbarTimer) {
      clearInterval(this.snackbarTimer);
      this.snackbarTimer = null;
    }
    if (this._wsWorkerSyncTimer) {
      clearTimeout(this._wsWorkerSyncTimer);
      this._wsWorkerSyncTimer = null;
    }
    if (this._justInvoicedTimers) {
      Object.values(this._justInvoicedTimers).forEach(t => clearTimeout(t));
      this._justInvoicedTimers = {};
    }
    mitt.off('model-changed', this.onMC);
    this._workerReqSeq = (this._workerReqSeq || 0) + 1;
    this._listWorker?.terminate?.();
    this._listWorker = null;
  },
  watch: {
    invoiceStatusFilter() {
      if (this.resetTableScroll) this.resetTableScroll();
    },
    priceMismatchOnly() {
      if (this.resetTableScroll) this.resetTableScroll();
    },
    secPackDisplayMode(val) {
      try {
        localStorage.setItem('jupiter_sec_pack_display_mode', val);
      } catch (e) {}
    },
    chartMode() {
      this.fetchAnalytics();
      this.dispatchWorkerFilter(0);
    },
    searchQuery() {
      this._invalidateDetailFilterCache(true);
      const delay = this.searchQuery && String(this.searchQuery).trim() ? 150 : 0;
      this.dispatchWorkerFilter(delay);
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
    'fishProcessTypes.length'() {
      this._invalidateDetailFilterCache(true);
      if (this._hasLoaded || (this.productions && this.productions.length)) {
        this._syncWorkerAfterPatch(50);
      }
    },
    'fishTypes.length'() {
      this._invalidateDetailFilterCache(true);
      if (this._hasLoaded || (this.productions && this.productions.length)) {
        this._syncWorkerAfterPatch(50);
      }
    },
    'fishTypeStore.priceVersion'() {
      const vKey = this._getCombinedPriceVersionKey();
      if (vKey !== this._lastEvaluatedPriceVersion && (this._hasLoaded || (this.productions && this.productions.length))) {
        this._recomputeAllPriceMismatches();
      }
    },
    'guanoTypeStore.priceVersion'() {
      const vKey = this._getCombinedPriceVersionKey();
      if (vKey !== this._lastEvaluatedPriceVersion && (this._hasLoaded || (this.productions && this.productions.length))) {
        this._recomputeAllPriceMismatches();
      }
    },
    currentLang() {
      this._refreshQcLabelsForLang();
      this._refreshPriceLabelsForLang();
      this._invalidateDetailFilterCache(false);
      if (this._hasLoaded || (this.productions && this.productions.length)) {
        this._syncWorkerAfterPatch(50);
      }
    },
  },
  methods: {
    initWorker() {
      if (!this._listWorker) {
        this._listWorker = createListWorker();
      }
    },
    async dispatchWorkerFilter(debounceMs = 0) {
      this.initWorker();
      this._cachedWorkerItems = toRaw(this.productions || []);
      const reqSeq = (this._workerReqSeq = (this._workerReqSeq || 0) + 1);
      this.isWorkerFiltering = true;
      const payload = {
        items: toRaw(this._cachedWorkerItems),
        moduleType: 'production',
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
        this.workerSecondaryPackagingStats = res.secondaryPackagingStats;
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
      for (const row of (this.productions || [])) {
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
      for (const row of (this.productions || [])) {
        const details = row?.detail_productions;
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
      this._cachedWorkerItems = toRaw(this.productions || []);
      if (debounceMs > 0) {
        if (this._wsWorkerSyncTimer) clearTimeout(this._wsWorkerSyncTimer);
        this._wsWorkerSyncTimer = setTimeout(() => {
          this._wsWorkerSyncTimer = null;
          this._cachedWorkerItems = toRaw(this.productions || []);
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
    _notifyWsSync(action, recordId, extra = '') {
      if (!this._isActive) return;
      const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
      const msg = `${this.$t('realtime_sync')}: ${this.$t(actionKey)} #${recordId || ''}${extra ? ' · ' + extra : ''}`;
      if (typeof this.triggerSummarySnackbar === 'function') {
        this.triggerSummarySnackbar(this.$t('realtime_sync'), `${this.$t(actionKey)} #${recordId || ''}${extra ? ' · ' + extra : ''}`, '#00897B');
      } else {
        this.main.add_snackbar({ show: true, message: msg, color: '#00897B' });
      }
    },
    _formatBulkSummaryDetail(payload) {
      const p = payload || {};
      const moduleLabel = this.$t('productions');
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
      if (typeof this.triggerSummarySnackbar === 'function') {
        this.triggerSummarySnackbar(title, detail, '#00897B');
      } else {
        this.main.add_snackbar({ show: true, message: `${title} — ${detail}`, color: '#00897B' });
      }
    },
    _closeExpandedForIds(ids = []) {
      if (!this.expanded || !Object.keys(this.expanded).length) return;
      const validIds = new Set((this.productions || []).map(p => Number(p.id)));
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
    _mergeProductionFields(mapped, prev) {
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
        idx = this.productions.findIndex(p => Number(p.id) === parentId);
      } else if (action === 'deleted' && qcId > 0) {
        idx = this.productions.findIndex(p =>
          (Array.isArray(p.quality_controls) && p.quality_controls.some(q => Number(q.id) === qcId)) ||
          Number(p.quality_control?.id || p._qc?.id || 0) === qcId
        );
      }
      if (idx === -1) return null;

      const existing = this.productions[idx];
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
      this.productions.splice(idx, 1, updatedRow);
      if (this.qcTargetProduction && Number(this.qcTargetProduction.id) === Number(existing.id)) {
        this.qcTargetProduction = updatedRow;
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
      for (const row of (this.productions || [])) {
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
    catHasQualityControl(prod) {
      const storeCat = this.cats.find(c => Number(c.id) === Number(prod?.production_category_id));
      if (storeCat && storeCat.enable_quality_control !== undefined) {
        return Boolean(storeCat.enable_quality_control);
      }
      return Boolean(prod?.production_category?.enable_quality_control);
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
    _resolveFishName(dc) {
      const lang = this.currentLang || 'en';
      if (dc?.stockable && typeof dc.stockable === 'object') {
        const inlineName = dc.stockable[`name_${lang}`] || dc.stockable.name || dc.stockable.name_fr || dc.stockable.name_en;
        if (inlineName) return inlineName;
      }
      const fishId = Number(dc?.stockable_id ?? dc?.stockable?.id ?? 0);
      if (fishId > 0) {
        const found = this.fishTypeById.get(fishId);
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
      const fishV = Number(this.fishTypeStore?.priceVersion ?? -1);
      const guanoV = Number(this.guanoTypeStore?.priceVersion ?? -1);
      return `${fishV}:${guanoV}`;
    },
    _buildPriceMismatchRowFields(record) {
      if (!this._priceLabelSnapshot) {
        this._capturePriceLabelSnapshot();
      }
      const dateStr = record?.date
        ? (typeof record.date === 'string' ? record.date.slice(0, 10) : this.fmtDate(record.date))
        : '';
      const categoryId = record?.production_category_id != null && record.production_category_id !== ''
        ? Number(record.production_category_id)
        : null;
      const fishStore = this.fishTypeStore;
      const guanoStore = this.guanoTypeStore;
      const useLiveFishStore = Boolean(fishStore?.pricesLoaded && typeof fishStore?.checkPriceMismatch === 'function');
      const useLiveGuanoStore = Boolean(guanoStore?.pricesLoaded && typeof guanoStore?.checkPriceMismatch === 'function');
      const rawDetails = Array.isArray(record?.detail_productions) ? record.detail_productions : [];
      let hasConfiguredPriceLine = false;
      let fishMismatchCount = 0;
      let guanoMismatchCount = 0;
      const mismatchItems = [];

      const mappedDetails = rawDetails.map(dc => {
        const isFish = this._isFishTypeDetail(dc);
        const isGuano = !isFish && this._isGuanoTypeDetail(dc);
        if (!isFish && !isGuano) return dc;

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

        if (isFish && useLiveFishStore) {
          const res = fishStore.checkPriceMismatch(stockableId, 'production', categoryId, dateStr, actual);
          expected = res?.expected ?? null;
          mismatch = Boolean(res?.mismatch);
          diff = res?.diff ?? null;
          direction = res?.direction ?? null;
          ruleId = res?.rule?.id ?? dc.price_rule_id ?? null;
          isReadonly = Boolean(res?.is_readonly ?? res?.rule?.is_readonly);
          ruleStart = res?.rule?.date_start || null;
          ruleEnd = res?.rule?.date_end || null;
        } else if (isGuano && useLiveGuanoStore) {
          const res = guanoStore.checkPriceMismatch(stockableId, 'production', categoryId, dateStr, actual);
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
          if (isFish) fishMismatchCount++;
          else if (isGuano) guanoMismatchCount++;
          mismatchItems.push({
            detailId: dc.id ?? null,
            articleType: isFish ? 'FishType' : 'GuanoType',
            stockableId,
            fishTypeId: isFish ? stockableId : null,
            guanoTypeId: isGuano ? stockableId : null,
            name: isFish ? this._resolveFishName(dc) : this._resolveGuanoName(dc),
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
          price_rule_source: expected !== null ? (isFish ? 'fish' : 'guano') : (dc.price_rule_source ?? null),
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
          mismatchCount = Number(record.price_mismatch_count || record.fish_price_mismatch_count || record.guano_price_mismatch_count || 1);
        } else if (record?.has_fish_price_mismatch || record?.has_guano_price_mismatch) {
          hasMismatch = true;
          mismatchCount = (Number(record.fish_price_mismatch_count || 0) + Number(record.guano_price_mismatch_count || 0)) || 1;
        }
      } else if (!hasMismatch && !useLiveFishStore && !useLiveGuanoStore && (record?.has_price_mismatch || record?.has_fish_price_mismatch || record?.has_guano_price_mismatch)) {
        hasMismatch = true;
        mismatchCount = Number(record.price_mismatch_count || record.fish_price_mismatch_count || record.guano_price_mismatch_count || 1);
      }

      const priceStatus = hasMismatch
        ? this.$t('pkg_price_mismatch')
        : (hasConfiguredPriceLine ? this.$t('pkg_price_matches') : '-');

      return {
        detail_productions: mappedDetails,
        has_price_mismatch: hasMismatch,
        price_mismatch_count: mismatchCount,
        has_fish_price_mismatch: fishMismatchCount > 0 || (rawDetails.length === 0 && Boolean(record?.has_fish_price_mismatch)),
        fish_price_mismatch_count: rawDetails.length > 0 ? fishMismatchCount : Number(record?.fish_price_mismatch_count || 0),
        has_guano_price_mismatch: guanoMismatchCount > 0 || (rawDetails.length === 0 && Boolean(record?.has_guano_price_mismatch)),
        guano_price_mismatch_count: rawDetails.length > 0 ? guanoMismatchCount : Number(record?.guano_price_mismatch_count || 0),
        _has_price_mismatch: hasMismatch,
        _price_mismatch_count: mismatchCount,
        _price_mismatch_items: mismatchItems,
        _has_configured_price: hasConfiguredPriceLine,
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
      for (const row of (this.productions || [])) {
        if (!row) continue;
        const prevLabel = row._price_status;
        const nextLabel = row._has_price_mismatch
          ? mismatchLabel
          : (row._has_configured_price ? matchesLabel : '-');
        row._price_status = nextLabel;
        if (prevLabel && nextLabel && prevLabel !== '-' && nextLabel !== '-' && prevLabel !== nextLabel) {
          oldToNew.set(prevLabel, nextLabel);
        }
        if (Array.isArray(row._price_mismatch_items) && row._price_mismatch_items.length) {
          row._price_mismatch_items = row._price_mismatch_items.map(m => ({
            ...m,
            name: m.articleType === 'GuanoType'
              ? this._resolveGuanoName({ stockable_id: m.guanoTypeId ?? m.stockableId })
              : this._resolveFishName({ stockable_id: m.fishTypeId ?? m.stockableId }),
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
      if (!Array.isArray(this.productions) || !this.productions.length) return;
      this.productions = this.productions.map(row => {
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
    _bucketKeyForDate(ymd) {
      if (!ymd) return '';
      if (this.chartMode === 'yearly') return ymd.slice(0, 4);
      if (this.chartMode === 'monthly') return ymd.slice(0, 7);
      return ymd.slice(0, 10);
    },
    _recomputeAnalyticsFromProductions() {
      if (!this.analyticsData) return;
      const buckets = new Map();
      const ensureBucket = (x) => {
        if (!buckets.has(x)) buckets.set(x, { fresh: 0, frozen: 0, guano: 0, equilibrium: 0 });
        return buckets.get(x);
      };
      for (const pt of (this.analyticsData.fresh_reception || [])) {
        if (pt?.x) ensureBucket(String(pt.x)).fresh = Number(pt.y || 0);
      }
      for (const prod of (this.productions || [])) {
        const x = this._bucketKeyForDate(normalizeYmd(prod.date));
        if (!x) continue;
        const b = ensureBucket(x);
        const w = Number(prod.total_weight || 0);
        if (prod.production_type === 'guano') {
          b.guano += w;
        } else if (prod.production_type === 'equilibrium' || prod.production_type === 'equilibre') {
          b.equilibrium += w;
        } else {
          b.frozen += w;
        }
      }
      const sortedKeys = Array.from(buckets.keys()).sort();
      this.analyticsData = {
        ...this.analyticsData,
        frozen_production: sortedKeys.map(x => ({ x, y: Math.round(buckets.get(x).frozen * 100) / 100 })),
        guano_production: sortedKeys.map(x => ({ x, y: Math.round(buckets.get(x).guano * 100) / 100 })),
        equilibrium: sortedKeys.map(x => ({ x, y: Math.round(buckets.get(x).equilibrium * 100) / 100 })),
      };
    },
    async _fetchAndPatchSingleProduction(id, action, isLocal = false, suppressNotify = false) {
      try {
        const res = await fetchSingleRecordCoalesced(`/api/productions/${id}`);
        const raw = res?.production || res?.data?.production || res;
        if (!raw || !raw.id) return;
        const patchRes = patchDateScopedList(this.productions, { model: 'Production', action, record_id: id, record_data: raw }, {
          dateRange: this.dateRange,
          mapFn: r => this.mapProduction(r),
          mergeFieldsFn: (m, p) => this._mergeProductionFields(m, p),
        });
        if (patchRes.changed) {
          if (patchRes.op === 'deleted' || patchRes.op === 'removed_out_of_range') {
            this._closeExpandedForIds([id]);
          }
          this._syncWorkerAfterPatch();
          this._recomputeAnalyticsFromProductions();
          if (!isLocal && !suppressNotify) this._notifyWsSync(action, id);
        }
      } catch (e) { console.error('[ListProduction] single production fetch failed:', e); }
    },
    onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(d);
      const isOwnActor = Boolean(
        isLocal ||
        d?._isOwnAction ||
        (d?.actor_id && Number(d.actor_id) === Number(useAuth().user?.id || 0))
      );
      if (model === 'Production') {
        const source = String(recordData?.source ?? d.source ?? '').toLowerCase();
        if (isBulkSummary) {
          const rd = recordData || {};
          const needsBulkRefetch = Boolean(
            requiresRefresh ||
            rd.requires_refresh ||
            source === 'ai_mutation' ||
            source === 'ai_data_entry' ||
            action === 'refresh'
          );
          if (needsBulkRefetch) {
            if (this._isActive) {
              this.fetchProductions(true);
              this.fetchAnalytics();
            } else {
              this._wsDirty = true;
            }
          } else if (!isLocal) {
            this._recomputeAnalyticsFromProductions();
            const changedFields = Array.isArray(rd.changed_fields) ? rd.changed_fields : [];
            if (
              Number(rd.detail_updated_count || 0) > 0 ||
              Number(rd.detail_added_count || 0) > 0 ||
              changedFields.some(f => ['date', 'charge_id', 'production_type'].includes(f))
            ) {
              this.fetchAnalytics();
            }
          }
          if (!isOwnActor && this._isActive) {
            this._notifyBulkWsSummary(d, rd);
          }
          return;
        }
        if (isBulk || (requiresRefresh && !recordId) || Boolean(recordData?.requires_refresh || d.requires_refresh)) {
          if (this._isActive) {
            this.fetchProductions(true);
            this.fetchAnalytics();
          } else {
            this._wsDirty = true;
          }
          return;
        }
        const isBulkPart = Boolean(recordData?._is_bulk_part || d._is_bulk_part);
        const res = patchDateScopedList(this.productions, d, {
          dateRange: this.dateRange,
          mapFn: r => this.mapProduction(r),
          mergeFieldsFn: (m, p) => this._mergeProductionFields(m, p),
        });
        if (res.needsFullRefresh) {
          if (this._isActive) {
            this.fetchProductions(true);
            this.fetchAnalytics();
          } else {
            this._wsDirty = true;
          }
          return;
        }
        if (res.needsSingleFetchId) {
          this._fetchAndPatchSingleProduction(res.needsSingleFetchId, action, isOwnActor, isBulkPart);
          return;
        }
        if (res.changed) {
          if (res.op === 'deleted' || res.op === 'removed_out_of_range') {
            this._closeExpandedForIds([recordId]);
          }
          this._syncWorkerAfterPatch();
          this._recomputeAnalyticsFromProductions();
          if (!isOwnActor && !isBulkPart) this._notifyWsSync(action, recordId);
        }
      } else if (model === 'DetailProduction' || model === 'DetailProductionPackage') {
        const prodId = Number(recordData?.production_id || d.production_id || 0);
        const actorName = d.actor_name || d.user_name || '';
        if (prodId > 0 && this.productions.some(p => Number(p.id) === prodId)) {
          if (this._isActive) {
            this._fetchAndPatchSingleProduction(prodId, 'updated', isOwnActor);
          } else {
            this._wsDirty = true;
          }
        } else if (model === 'DetailProductionPackage') {
          if (this._isActive) {
            this.fetchProductions(true);
            this.fetchAnalytics();
            if (!isOwnActor && typeof this.triggerSummarySnackbar === 'function') {
              this.triggerSummarySnackbar(
                this.$t('realtime_sync'),
                this.$t('detail_package_section_title') + (actorName ? ` (${actorName})` : ''),
                '#00897B'
              );
            }
          } else {
            this._wsDirty = true;
          }
        }
      } else if (model === 'SupplierInvoice') {
        const patched = patchLinkedInvoiceRefs(this.productions, d, {
          targetIdsField: 'production_ids',
          idKey: 'supplier_invoice_id',
          relKey: 'supplier_invoice',
          mappedRelKey: '_invoice_state',
          isInvoicedKey: '_is_invoiced',
        });
        if (patched > 0) {
          this._refreshProductionInvoiceMeta();
          if (action === 'created') {
            const wsProdIds = Array.isArray(recordData?.production_ids)
              ? recordData.production_ids
              : (Array.isArray(recordData?.productions) ? recordData.productions.map(p => p?.id) : []);
            this.markRecentlyInvoiced(wsProdIds);
          }
          this._syncWorkerAfterPatch();
          if (!isOwnActor) this._notifyWsSync(action, recordId, `${patched} ${this.$t('records')}`);
        }
      } else if (model === 'ClientInvoice') {
        const patched = patchLinkedInvoiceRefs(this.productions, d, {
          targetIdsField: 'production_ids',
          idKey: 'client_invoice_id',
          relKey: 'client_invoice',
          mappedRelKey: '_invoice_state',
          isInvoicedKey: '_is_invoiced',
        });
        if (patched > 0) {
          this._refreshProductionInvoiceMeta();
          if (action === 'created') {
            const wsProdIds = Array.isArray(recordData?.production_ids)
              ? recordData.production_ids
              : (Array.isArray(recordData?.productions) ? recordData.productions.map(p => p?.id) : []);
            this.markRecentlyInvoiced(wsProdIds);
          }
          this._syncWorkerAfterPatch();
          if (!isOwnActor) this._notifyWsSync(action, recordId, `${patched} ${this.$t('records')}`);
        }
      } else if (model === 'QualityControl') {
        const prodId = Number(recordData?.production_id || d.production_id || 0);
        const res = this._applyQcUpdateToList(prodId, action, recordData, recordId);
        if (!res) return;
        if (res.needsRefetchId) {
          this._fetchAndPatchSingleProduction(res.needsRefetchId, 'updated', isOwnActor);
          return;
        }
        this._syncWorkerAfterPatch();
        if (!isOwnActor) this._notifyWsSync(action, res.parentId, 'QC');
      } else if (model === 'DetailProductionCategory') {
        const actorName = d.actor_name || d.user_name || '';
        if (this._isActive) {
          this.fetchProductions(true);
          this.fetchAnalytics();
          if (!isOwnActor && typeof this.triggerSummarySnackbar === 'function') {
            this.triggerSummarySnackbar(
              this.$t('realtime_sync'),
              this.$t('detail_production_category') + (actorName ? ` (${actorName})` : ''),
              '#00897B'
            );
          }
        } else {
          this._wsDirty = true;
        }
      } else if (model === 'PackageTypePrice') {
        const actorName = d.actor_name || d.user_name || '';
        if (this._isActive) {
          this.fetchProductions(true);
          this.fetchAnalytics();
          if (!isOwnActor && typeof this.triggerSummarySnackbar === 'function') {
            this.triggerSummarySnackbar(
              this.$t('realtime_sync'),
              this.$t('pkg_price_modal_title') + (actorName ? ` (${actorName})` : ''),
              '#00897B'
            );
          }
        } else {
          this._wsDirty = true;
        }
      } else if (model === 'FishTypePrice') {
        const actorName = d.actor_name || d.user_name || '';
        const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
        if (this.fishTypeStore?.pricesLoaded) {
          this._recomputeAllPriceMismatches();
        } else if (this._isActive) {
          this.fetchProductions(true);
        } else {
          this._wsDirty = true;
        }
        if (!isOwnActor && this._isActive && typeof this.triggerSummarySnackbar === 'function') {
          const detailText = actorName
            ? `${this.$t('fish_price_modal_title')} · ${this.$t(actionKey)} (${actorName})`
            : `${this.$t('fish_price_modal_title')} · ${this.$t(actionKey)}`;
          this.triggerSummarySnackbar(this.$t('realtime_sync'), detailText, '#00897B');
        }
      } else if (model === 'GuanoTypePrice') {
        const actorName = d.actor_name || d.user_name || '';
        const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
        if (this.guanoTypeStore?.pricesLoaded) {
          this._recomputeAllPriceMismatches();
        } else if (this._isActive) {
          this.fetchProductions(true);
        } else {
          this._wsDirty = true;
        }
        if (!isOwnActor && this._isActive && typeof this.triggerSummarySnackbar === 'function') {
          const detailText = actorName
            ? `${this.$t('guano_price_modal_title')} · ${this.$t(actionKey)} (${actorName})`
            : `${this.$t('guano_price_modal_title')} · ${this.$t(actionKey)}`;
          this.triggerSummarySnackbar(this.$t('realtime_sync'), detailText, '#00897B');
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
        if (this._hasLoaded && (!rt || rt === 'Production')) {
          this._fetchIssueCounts('Production');
        }
      }
      if (model === 'FiscalYearClosing') this.fetchClosedYears();
    },
    _formatInvoiceTracking(inv, id) {
      const raw = inv?.tracking_numbers;
      if (Array.isArray(raw) && raw.length) return raw.filter(Boolean).join(', ');
      if (typeof raw === 'string' && raw.trim()) {
        try {
          const parsed = JSON.parse(raw);
          if (Array.isArray(parsed) && parsed.length) return parsed.filter(Boolean).join(', ');
        } catch (e) { /* use raw */ }
        return raw.trim();
      }
      return id ? `#${id}` : null;
    },
    _computeProductionInvoiceFields(c) {
      const hasSup = Boolean(c?.supplier_invoice_id || c?.supplier_invoice?.id);
      const hasCli = Boolean(c?.client_invoice_id || c?.client_invoice?.id);
      const supState = hasSup ? this._formatInvoiceTracking(c.supplier_invoice, c.supplier_invoice_id) : null;
      const cliState = hasCli ? this._formatInvoiceTracking(c.client_invoice, c.client_invoice_id) : null;
      return {
        _supplier_invoice_state: supState,
        _client_invoice_state: cliState,
        _invoice_state: [supState, cliState].filter(Boolean).join(' • ') || null,
        _invoice_type: (hasSup && hasCli) ? 'both' : (hasSup ? 'supplier' : (hasCli ? 'client' : null)),
        _is_invoiced: hasSup || hasCli,
      };
    },
    _refreshProductionInvoiceMeta() {
      for (let i = 0; i < this.productions.length; i++) {
        const p = this.productions[i];
        if (!p) continue;
        Object.assign(p, this._computeProductionInvoiceFields(p));
      }
    },
    markRecentlyInvoiced(ids = []) {
      const cleanIds = (Array.isArray(ids) ? ids : [ids])
        .map(Number)
        .filter(n => Number.isFinite(n) && n > 0);
      if (!cleanIds.length) return;
      if (!this._justInvoicedTimers) this._justInvoicedTimers = {};
      const next = { ...(this.recentlyInvoicedIds || {}) };
      cleanIds.forEach((id) => {
        next[id] = true;
        if (this._justInvoicedTimers[id]) {
          clearTimeout(this._justInvoicedTimers[id]);
        }
        this._justInvoicedTimers[id] = setTimeout(() => {
          if (this.recentlyInvoicedIds && this.recentlyInvoicedIds[id]) {
            const updated = { ...this.recentlyInvoicedIds };
            delete updated[id];
            this.recentlyInvoicedIds = updated;
          }
          delete this._justInvoicedTimers[id];
        }, 2600);
      });
      this.recentlyInvoicedIds = next;
    },
    getActionsColWidth() {
      return 184;
    },
    getCheckboxColWidth() {
      return 72;
    },
    getProductionInvoiceIds(item, kind) {
      if (!item) return [];
      const raw = kind === 'supplier'
        ? [
            item.supplier_invoice_id,
            item.supplier_invoice?.id,
            ...(Array.isArray(item.supplier_invoice_ids) ? item.supplier_invoice_ids : []),
          ]
        : [
            item.client_invoice_id,
            item.client_invoice?.id,
            ...(Array.isArray(item.client_invoice_ids) ? item.client_invoice_ids : []),
          ];
      return [...new Set(raw.map(Number).filter(n => Number.isFinite(n) && n > 0))];
    },
    openProductionInvoice(kind, invoiceIdOrIds) {
      const raw = Array.isArray(invoiceIdOrIds) ? invoiceIdOrIds : [invoiceIdOrIds];
      const ids = [...new Set(raw.map(Number).filter(n => Number.isFinite(n) && n > 0))];
      if (!ids.length) return;
      const name = kind === 'supplier' ? 'view_supplier_invoice' : 'view_client_invoice';
      this.$router.push({ name, query: { ids } });
    },
    _parseSecPkgJson(val) {
      if (val && typeof val === 'object') return val;
      if (typeof val === 'string' && val.trim() !== '') {
        try {
          const parsed = JSON.parse(val);
          return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
          return null;
        }
      }
      return null;
    },
    getProductionSecPkgMode(prod) {
      if (!prod) return 'none';
      if (Array.isArray(prod.detail_production_packages) && prod.detail_production_packages.length > 0) {
        return 'manual';
      }
      if (prod.secondary_packaging_mode === 'manual') {
        return 'manual';
      }
      const breakdown = this._parseSecPkgJson(prod.secondary_packaging_breakdown);
      if (breakdown && breakdown.mode === 'manual' && Array.isArray(breakdown.components) && breakdown.components.length > 0) {
        return 'manual';
      }
      return 'none';
    },
    getSecPkgModeMeta(mode) {
      if (mode === 'manual') {
        return {
          mode: 'manual',
          label: this.$t('secondary_packaging_source_manual'),
          color: '#00897B',
          icon: 'mdi-package-variant-closed',
        };
      }
      return {
        mode: 'none',
        label: this.$t('secondary_packaging_source_none'),
        color: 'grey',
        icon: 'mdi-minus-circle-outline',
      };
    },
    getProductionSecPkgCost(prod) {
      if (!prod || this.getProductionSecPkgMode(prod) !== 'manual') return 0;
      const breakdown = this._parseSecPkgJson(prod.secondary_packaging_breakdown);
      const manualBreakdown = breakdown && breakdown.mode !== 'automatic' ? breakdown : null;
      const raw = prod.total_secondary_packaging_cost != null
        ? Number(prod.total_secondary_packaging_cost)
        : Number(manualBreakdown?.total_cost || 0);
      if (Number.isFinite(raw) && raw > 0) {
        return Math.round(raw * 100) / 100;
      }
      const pkgRows = Array.isArray(prod.detail_production_packages) ? prod.detail_production_packages : [];
      if (pkgRows.length > 0) {
        const rowSum = pkgRows.reduce((sum, pkg) => sum + this.getPkgRowTotalCost(prod, pkg), 0);
        if (Number.isFinite(rowSum) && rowSum > 0) {
          return Math.round(rowSum * 100) / 100;
        }
      }
      return 0;
    },
    getItemPkgUnitPriceMap(item) {
      const map = new Map();
      const breakdown = this._parseSecPkgJson(item?.secondary_packaging_breakdown);
      const comps = Array.isArray(breakdown?.components) ? breakdown.components : [];
      for (let i = 0; i < comps.length; i++) {
        const c = comps[i];
        if (!c) continue;
        let pid = Number(c.package_type_id || 0);
        if (!pid && typeof c.key === 'string' && c.key.startsWith('pkg_')) {
          pid = Number(c.key.slice(4));
        }
        const up = Number(c.unit_price ?? c.price ?? 0);
        if (pid > 0 && Number.isFinite(up) && up > 0) {
          map.set(pid, Math.round(up * 100) / 100);
        }
      }
      return map;
    },
    getPkgRowUnitPrice(item, pkg) {
      if (!pkg) return 0;
      const direct = pkg.unit_price !== undefined && pkg.unit_price !== null ? Number(pkg.unit_price) : NaN;
      if (Number.isFinite(direct) && direct > 0) {
        return Math.round(direct * 100) / 100;
      }
      const pid = Number(pkg.package_type_id || 0);
      if (pid > 0) {
        const mapped = Number(this.getItemPkgUnitPriceMap(item).get(pid) || 0);
        if (Number.isFinite(mapped) && mapped > 0) {
          return Math.round(mapped * 100) / 100;
        }
      }
      const directTotal = pkg.total_cost !== undefined && pkg.total_cost !== null ? Number(pkg.total_cost) : NaN;
      const qty = pkg.consumed_quantity !== undefined && pkg.consumed_quantity !== null
        ? Number(pkg.consumed_quantity)
        : (Number(pkg.nbr_box || 0) * (Number(pkg.multiplier ?? 1) || 1));
      if (Number.isFinite(directTotal) && directTotal > 0 && Number.isFinite(qty) && qty > 0) {
        return Math.round((directTotal / qty) * 100) / 100;
      }
      return 0;
    },
    getPkgRowTotalCost(item, pkg) {
      if (!pkg) return 0;
      const direct = pkg.total_cost !== undefined && pkg.total_cost !== null ? Number(pkg.total_cost) : NaN;
      if (Number.isFinite(direct) && direct > 0) {
        return Math.round(direct * 100) / 100;
      }
      const up = this.getPkgRowUnitPrice(item, pkg);
      if (up <= 0) return 0;
      const qty = pkg.consumed_quantity !== undefined && pkg.consumed_quantity !== null
        ? Number(pkg.consumed_quantity)
        : (Number(pkg.nbr_box || 0) * (Number(pkg.multiplier ?? 1) || 1));
      if (!Number.isFinite(qty) || qty <= 0) return 0;
      return Math.round(qty * up * 100) / 100;
    },
    getItemTotalPackagingCost(item) {
      const rows = Array.isArray(item?.detail_production_packages) ? item.detail_production_packages : [];
      if (rows.length > 0) {
        const sum = Math.round(rows.reduce((acc, pkg) => acc + this.getPkgRowTotalCost(item, pkg), 0) * 100) / 100;
        if (sum > 0) return sum;
      }
      return this.getProductionSecPkgCost(item);
    },
    mapProduction(c) {
      const normalizedDetails = Array.isArray(c.detail_productions) ? c.detail_productions : [];
      const parsedBreakdown = this._parseSecPkgJson(c.secondary_packaging_breakdown);
      const totWeight = Number(c.total_weight ?? 0) > 0
        ? Number(c.total_weight)
        : normalizedDetails.reduce((s, dp) => s + Number(dp.weight || 0), 0);
      const totPrice = Number(c.total_price ?? 0) > 0
        ? Number(c.total_price)
        : normalizedDetails.reduce((s, dp) => s + Number(dp.total_price || (Number(dp.weight || dp.nbr_box || 0) * Number(dp.unit_price || 0)) || 0), 0);
      const detailPackages = Array.isArray(c.detail_production_packages) ? c.detail_production_packages : [];
      const rawTotalPkg = c.total_packaging_consumed != null ? Number(c.total_packaging_consumed) : null;
      const totalPackagingConsumed = rawTotalPkg != null && Number.isFinite(rawTotalPkg)
        ? rawTotalPkg
        : Math.round(detailPackages.reduce((s, pkg) => {
            const qty = pkg?.consumed_quantity != null
              ? Number(pkg.consumed_quantity)
              : (Number(pkg?.nbr_box || 0) * (Number(pkg?.multiplier ?? 1) || 1));
            return s + (Number.isFinite(qty) ? qty : 0);
          }, 0) * 100) / 100;
      const baseMapped = {
        ...c,
        id: Number(c.id),
        total_weight: totWeight,
        total_price: totPrice,
        detail_productions: normalizedDetails,
        detail_production_packages: detailPackages,
        total_packaging_consumed: totalPackagingConsumed,
        secondary_packaging_breakdown: parsedBreakdown,
      };
      const secPkgMode = this.getProductionSecPkgMode(baseMapped);

      return {
        ...baseMapped,
        secondary_packaging_mode: secPkgMode,
        _suppliers: c.supplier?.name || c.client?.name || '-',
        _tracking: (c.production_tracking_number || []).join(', ') || '-',
        _charge: c.charge ? `#${c.charge.id} - ${c.charge.date ? c.charge.date.slice(0, 10) : ''}` : ' -',
        ...this._computeProductionInvoiceFields(c),
        ...this._buildQcRowFields(c),
        ...this._buildPriceMismatchRowFields(baseMapped),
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
        this.fetchProductions(true);
        this.fetchAnalytics();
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
      this.fetchProductions(true);
      this.fetchAnalytics();
    },
    async fetchAnalytics() {
      const ds = this.dateRange[0], de = this.dateRange[1] || this.dateRange[0];
      const date_start = this.fmtDate(ds), date_end = this.fmtDate(de);
      const reqKey = `${date_start}|${date_end}|${this.chartMode}`;
      if (this._analyticsInFlight && this._analyticsInFlightKey === reqKey) {
        return this._analyticsInFlight;
      }
      const seq = ++this._analyticsSeq;
      this.analyticsLoading = true;
      const task = (async () => {
        try {
          let data = null;
          try {
            const analytics = await gqlGetProductionAnalytics({ date_start, date_end, mode: this.chartMode });
            if (analytics) {
              data = analytics;
            } else {
              throw new Error('GraphQL returned null');
            }
          } catch (gqlErr) {
            console.warn('[ListProduction] GraphQL analytics failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/productions/analytics', { params: { date_start, date_end, mode: this.chartMode } });
            data = r.data;
          }
          if (seq === this._analyticsSeq) {
            this.analyticsData = data;
          }
        } catch (e) {
          console.error(e);
          if (seq === this._analyticsSeq) {
            this.analyticsData = null;
          }
        } finally {
          if (seq === this._analyticsSeq) {
            this.analyticsLoading = false;
            this._analyticsInFlight = null;
            this._analyticsInFlightKey = '';
          }
        }
      })();
      this._analyticsInFlight = task;
      this._analyticsInFlightKey = reqKey;
      return task;
    },
    async fetchClosedYears() {
      try {
        const r = await axios.get('/api/fiscal_year_closings');
        this.closedYears = (r.data.closings || []).filter(c => c.is_closed).map(c => c.year);
        this._closedYearsLoadedAt = Date.now();
      } catch (e) { console.error(e) }
    },
    async fetchProductions(force = false) {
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
          let prods = [];
          try {
            prods = await gqlGetProductions({ date_start, date_end });
          } catch (gqlErr) {
            console.warn('[ListProduction] GraphQL fetch failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/productions', { params: { date_start, date_end } });
            prods = r.data.productions || [];
          }
          if (seq !== this._fetchSeq) return;
          this._lastEvaluatedPriceVersion = this._getCombinedPriceVersionKey();
          this.productions = (prods || []).map(c => this.mapProduction(c));
          this._invalidateDetailFilterCache(true);
          this._cachedWorkerItems = toRaw(this.productions);
          this.dispatchWorkerFilter(0);
          this._hasLoaded = true;
          this._wsDirty = false;
          this._lastWsSeq = getWsReconnectSeq();
          // Fetch open issue counts and merge
          this._fetchIssueCounts('Production');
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
        const ids = this.productions.map(c => c.id);
        if (!ids.length) return;
        const r = await axios.post('/api/record-issues/batch-counts', { record_type: type, record_ids: ids });
        const counts = r.data.counts || {};
        this.productions = this.productions.map(c => ({ ...c, _open_issues: counts[c.id] || 0 }));
        this._cachedWorkerItems = toRaw(this.productions || []);
      } catch (e) { /* silent */ }
    },
    fmtDate(d) { if (!d) return ''; if (typeof d === 'string') return d; const y = d.getFullYear(); const m = String(d.getMonth() + 1).padStart(2, '0'); const day = String(d.getDate()).padStart(2, '0'); return `${y}-${m}-${day}` },
    cellText(key, item) {
      if (key === 'production_category_id') return this.catName(item.production_category_id);
      if (key === 'date') return this.main.formateDate(item.date);
      if (key === 'production_type') return item.production_type ? this.$t(item.production_type) : '-';
      if (key === '_qc_status') {
        if (item?._qc_summary?.count > 0 && item._qc_summary.labelKey) {
          return this.$t(item._qc_summary.labelKey);
        }
        return item?._qc_status || this.$t('qc_not_inspected');
      }
      if (key === '_price_status') {
        if (item?._has_price_mismatch) return this.$t('pkg_price_mismatch');
        if (item?._has_configured_price) return this.$t('pkg_price_matches');
        return item?._price_status || '-';
      }
      const v = item[key]; return v == null ? '-' : String(v);
    },
    productionTypeColor(type) {
      if (!type) return 'grey';
      if (type === 'intern' || type === 'standard') return '#00897B';
      if (type === 'extern' || type === 'sous_traitance') return '#FF9800';
      if (type === 'guano') return '#388E3C';
      return '#00897B';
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
          : (this.productions || []).map(i => this.cellText(key, i));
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
          : (this.productions || []).map(i => this.cellText(key, i));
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
      this.productions.forEach(i => {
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
          (this.productions || []).forEach(i => {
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
          (this.productions || []).forEach(i => {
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
      this.productions.forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') counts[v] = (counts[v] || 0) + 1;
      });
      return counts;
    },
    onColFilterChange() {
      this._invalidateDetailFilterCache(true);
      this.dispatchWorkerFilter(0);
    },
    sortItems(items) { if (!this.colSorts || !this.colSorts.length) return items; return [...items].sort((a, b) => { for (const { key, dir } of this.colSorts) { let va = key === 'production_category_id' ? this.catName(a[key]) : a[key], vb = key === 'production_category_id' ? this.catName(b[key]) : b[key]; if (va == null) va = ''; if (vb == null) vb = ''; const n = typeof va === 'number' && typeof vb === 'number'; if (n) { if (va !== vb) return dir === 'asc' ? va - vb : vb - va } else { const c = String(va).localeCompare(String(vb)); if (c) return dir === 'asc' ? c : -c } } return 0 }) },
    toggleItemSelect(id) {
      const idx = this.selected.indexOf(id);
      if (idx > -1) {
        this.selected.splice(idx, 1);
      } else {
        this.selected.push(id);
      }
    },
    getFilteredDetails(prod) {
      void this._detailFilterVersion;
      const rawDetails = Array.isArray(prod?.detail_productions) ? prod.detail_productions : [];
      const hasSearch = Boolean(this.searchQuery && String(this.searchQuery).trim());
      if (!rawDetails.length || (!this.activeAdvFilterCount && !hasSearch)) {
        return rawDetails;
      }
      const parentKey = prod && prod.id != null ? String(prod.id) : null;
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
      const res = filterDetailsForItem(prod, {
        moduleType: 'production',
        advFilter: this.advFilter,
        searchQuery: this.searchQuery,
        lookups: this._buildDetailFilterLookups(),
        lang: this.currentLang || this.$i18n?.locale || 'en',
      });
      return Array.isArray(res?.details) ? res.details : rawDetails;
    },
    getDetailFilterMeta(prod) {
      void this._detailFilterVersion;
      const rawDetails = Array.isArray(prod?.detail_productions) ? prod.detail_productions : [];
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
      const parentKey = prod && prod.id != null ? String(prod.id) : null;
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
      const res = filterDetailsForItem(prod, {
        moduleType: 'production',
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
          weightInvoice: 0,
          price: Number(res?.price || 0),
          boxes: Number(res?.boxes || 0),
          secondaryPackagingCost: Number(res?.secondaryPackagingCost || 0),
          isDetailNarrowed: Boolean(res?.isDetailNarrowed),
        },
      };
    },
    groupDetails(prod) {
      if (!prod) return [];
      const version = this._detailFilterVersion || 0;
      if (prod._cachedGroupDetails && prod._cachedGroupDetailsVersion === version) {
        return prod._cachedGroupDetails;
      }
      const groups = {};
      this.getFilteredDetails(prod).forEach(dc => {
        const catId = dc.detail_production_category_id;
        if (!groups[catId]) groups[catId] = { category: dc.detail_production_category, items: [], totalW: 0, totalP: 0 };
        groups[catId].items.push(dc);
        groups[catId].totalW += Number(dc.weight || 0);
        groups[catId].totalP += Number(dc.total_price || 0);
      });
      prod._cachedGroupDetails = Object.values(groups);
      prod._cachedGroupDetailsVersion = version;
      return prod._cachedGroupDetails;
    },
    resolveFishProcessTypeName(pid) {
      const numId = Number(pid);
      const opt = (this.fishProcessTypeOptions || []).find(p => Number(p.value) === numId);
      if (opt?.rawTitle) return opt.rawTitle;
      const proc = this.fishProcessTypeById.get(numId);
      if (proc) return proc[`name_${this.currentLang}`] || proc.name || `#${pid}`;
      return opt?.title || `#${pid}`;
    },
    articleName(dc) { if (!dc.stockable_type || dc.stockable_type === 'text') return dc.article_description || '-'; const s = dc.stockable; return s ? (s.name || s[`name_${this.currentLang}`] || '-') : '-' },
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
        color: proc?.productivity_color || inlineProc?.productivity_color || '#00897B',
      };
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
      this.resetTableScroll?.();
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
        await axios.delete('/api/productions', { data: { ids } });
        const idSet = new Set(ids);
        this.productions = this.productions.filter(p => !idSet.has(Number(p.id)));
        this._syncWorkerAfterPatch();
        this._recomputeAnalyticsFromProductions();
        this.main.add_snackbar({ show: true, message: this.$t('productions_deleted_successfully'), color: 'success' });
        this.selected = []; this.deleteDialog = false;
        mitt.emit('model-changed', {
          model: 'Production',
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
        const res = patchDateScopedList(this.productions, {
          model: 'Production',
          action: 'updated',
          record_id: rec.id,
          record_data: rec,
        }, {
          dateRange: this.dateRange,
          mapFn: r => this.mapProduction(r),
          mergeFieldsFn: (m, p) => this._mergeProductionFields(m, p),
        });
        if (res.changed) changed = true;
        mitt.emit('model-changed', {
          model: 'Production',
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
      if (changed || updated.length > 0) {
        this._syncWorkerAfterPatch();
        this._recomputeAnalyticsFromProductions();
        this.fetchAnalytics();
      }
      this.selected = [];
      const { count, detail } = this._formatBulkSummaryDetail(payload);
      if (typeof this.triggerSummarySnackbar === 'function') {
        this.triggerSummarySnackbar(`${this.$t('bulk_edit')}: ${count} ${this.$t('records')}`, detail, 'success');
      } else {
        this.main.add_snackbar({ show: true, message: detail, color: 'success' });
      }
    },
    getInvoiceYear() {
      if (this.invForm.date) {
        const d = typeof this.invForm.date === 'string' ? new Date(this.invForm.date) : this.invForm.date;
        if (!isNaN(d)) return String(d.getFullYear()).slice(-2);
      }
      return String(new Date().getFullYear()).slice(-2);
    },
    getProductionCategoryId() {
      if (!this.uninvoicedSelectedProductions.length) return null;
      const ids = [...new Set(this.uninvoicedSelectedProductions.map(c => c.production_category_id))];
      return ids.length === 1 ? ids[0] : ids[0];
    },
    async fetchNextTracking(type) {
      try {
        const params = { type: type || 'local' };
        const catId = this.getProductionCategoryId();
        if (catId) params.production_category_id = catId;
        const dateStr = this.invForm.date ? this.fmtDate(this.invForm.date) : null;
        if (dateStr) params.date = dateStr;
        const ep = this.invForm.invoiceKind === 'supplier' ? '/api/supplier_invoice/next-tracking-number' : '/api/client_invoice/next-tracking-number';
        const r = await axios.get(ep, { params });
        if (r.data.next_tracking_number) {
          this.invForm.trackingNumbers = [r.data.next_tracking_number];
        }
      } catch (e) { console.error(e) }
    },
    async onTypeInvoiceChange(val) {
      this.invForm.trackingNumbers = [];
      if (val) await this.fetchNextTracking(val);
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
      this.invForm.trackingNumbers.splice(this.invForm.trackingNumbers.length - 1, 1);
      if (this.invForm.trackingNumbers.includes(v)) { this.main.add_snackbar({ show: true, message: this.$t('tracking_number_exists_in_invoice'), color: 'warning' }); return; }
      this.invChecking = true;
      const ep = this.invForm.invoiceKind === 'supplier' ? '/api/supplier_invoice/check-tracking-number' : '/api/client_invoice/check-tracking-number';
      try {
        const params = { tracking_number: v, type_invoice: type };
        const catId = this.getProductionCategoryId();
        if (catId) params.production_category_id = catId;
        const r = await axios.get(ep, { params });
        if (r.data.exists) { this.main.add_snackbar({ show: true, message: this.$t('tracking_number_exists_in_invoice'), color: 'warning' }) }
        else { this.invForm.trackingNumbers.push(v) }
      } catch (e) { console.error(e) }
      this.invChecking = false;
    },
    async submitInvoice() {
      const uninvoicedIds = this.uninvoicedSelectedProductions.map(c => c.id);
      if (!uninvoicedIds.length || !this.invForm.trackingNumbers.length) return;
      const totWeight = this.uninvoicedSelectedProductions.reduce((s, c) => s + Number(c.total_weight || 0), 0);
      const totPrice = this.uninvoicedSelectedProductions.reduce((s, c) => s + Number(c.total_price || 0), 0);
      const previewDue = this.invComputedDueDate;
      const openPoAfterSave = Boolean(this.invForm.openPaymentOrderAfterSave);
      const trackingStr = this.invForm.trackingNumbers.join(', ');
      const partnerStr = this.invoiceSuppliers.join(', ');

      if (this.invForm.invoiceKind === 'supplier') {
        const supplierId = this.uninvoicedSelectedProductions[0]?.supplier_id;
        try {
          const res = await axios.post('/api/supplier_invoice', {
            date: this.fmtDate(this.invForm.date) || this.fmtDate(new Date()),
            tracking_numbers: this.invForm.trackingNumbers,
            production_ids: uninvoicedIds,
            supplier_id: supplierId,
            type_invoice: this.invForm.type_invoice || 'local',
          });
          const created = res.data?.supplier_invoice || null;
          const tvaRate = Number(created?.tax_percentage ?? created?.tva_rate ?? 0);
          const subHt = Number(created?.subtotal_ht ?? created?.total_price ?? totPrice);
          const tvaAmt = Number(created?.tva_amount ?? 0);
          const totTtc = Number(created?.total_ttc ?? (subHt + tvaAmt));
          const resolvedDue = created?.effective_due_date || created?.due_date || previewDue;

          this.showInvoiceSummarySnackbar({
            title: this.$t('invoice_created_successfully'),
            tracking: trackingStr,
            partnerLabel: this.$t('supplier'),
            partner: partnerStr,
            weight: this.main.formatDisplayNumber(created?.total_weight ?? totWeight),
            subtotalHt: this.main.formatDisplayNumber(subHt),
            tvaRate,
            tvaAmount: this.main.formatDisplayNumber(tvaAmt),
            totalTtc: this.main.formatDisplayNumber(totTtc),
            dueDate: resolvedDue ? this.main.formateDate(resolvedDue) : '',
            createdSupplierInvoice: created,
          });
          this.cancelInvoice();
          if (created) {
            const invoicePayload = {
              model: 'SupplierInvoice',
              action: 'created',
              record_id: Number(created.id),
              record_data: { ...created, production_ids: uninvoicedIds },
              _local: true,
            };
            patchLinkedInvoiceRefs(this.productions, invoicePayload, {
              targetIdsField: 'production_ids',
              idKey: 'supplier_invoice_id',
              relKey: 'supplier_invoice',
              mappedRelKey: '_invoice_state',
              isInvoicedKey: '_is_invoiced',
            });
            this._refreshProductionInvoiceMeta();
            this.markRecentlyInvoiced(uninvoicedIds);
            this._syncWorkerAfterPatch();
            mitt.emit('model-changed', invoicePayload);
          }
          if (openPoAfterSave && created) {
            this.openPaymentOrderForCreatedInvoice(created);
          }
        } catch (e) {
          console.error(e);
          this.showInvoiceSummarySnackbar({
            isError: true,
            title: e.response?.data?.message || this.$t('error'),
          });
        }
      } else {
        const clientId = this.uninvoicedSelectedProductions[0]?.client_id;
        try {
          const res = await axios.post('/api/client_invoice', {
            date: this.fmtDate(this.invForm.date) || this.fmtDate(new Date()),
            type_invoice: this.invForm.type_invoice || 'local',
            tracking_numbers: this.invForm.trackingNumbers,
            production_ids: uninvoicedIds,
            client_id: clientId,
          });
          const created = res.data?.client_invoice || null;
          const tvaRate = Number(created?.tax_percentage ?? created?.tva_rate ?? 0);
          const subHt = Number(created?.subtotal_ht ?? created?.total_price ?? totPrice);
          const tvaAmt = Number(created?.tva_amount ?? 0);
          const totTtc = Number(created?.total_ttc ?? (subHt + tvaAmt));
          const resolvedDue = created?.effective_due_date || created?.due_date || previewDue;

          this.showInvoiceSummarySnackbar({
            title: this.$t('invoice_created_successfully'),
            tracking: trackingStr,
            partnerLabel: this.$t('client'),
            partner: partnerStr,
            weight: this.main.formatDisplayNumber(created?.total_weight ?? totWeight),
            subtotalHt: this.main.formatDisplayNumber(subHt),
            tvaRate,
            tvaAmount: this.main.formatDisplayNumber(tvaAmt),
            totalTtc: this.main.formatDisplayNumber(totTtc),
            dueDate: resolvedDue ? this.main.formateDate(resolvedDue) : '',
            createdSupplierInvoice: null,
          });
          this.cancelInvoice();
          if (created) {
            const invoicePayload = {
              model: 'ClientInvoice',
              action: 'created',
              record_id: Number(created.id),
              record_data: { ...created, production_ids: uninvoicedIds },
              _local: true,
            };
            patchLinkedInvoiceRefs(this.productions, invoicePayload, {
              targetIdsField: 'production_ids',
              idKey: 'client_invoice_id',
              relKey: 'client_invoice',
              mappedRelKey: '_invoice_state',
              isInvoicedKey: '_is_invoiced',
            });
            this._refreshProductionInvoiceMeta();
            this.markRecentlyInvoiced(uninvoicedIds);
            this._syncWorkerAfterPatch();
            mitt.emit('model-changed', invoicePayload);
          }
        } catch (e) {
          console.error(e);
          this.showInvoiceSummarySnackbar({
            isError: true,
            title: e.response?.data?.message || this.$t('error'),
          });
        }
      }
    },
    cancelInvoice() { this.selected = []; this.invForm = { date: null, type_invoice: 'local', invoiceKind: 'supplier', trackingNumbers: [], trackingInput: '', openPaymentOrderAfterSave: false }; this.showInvoice = false; },
    openPaymentOrderForCreatedInvoice(inv) {
      if (!inv || !this.canCreatePaymentOrder) return;
      this.paymentOrderInitialInvoices = [inv];
      this.paymentOrderDialogOpen = true;
      this.summarySnackbar.show = false;
    },
    exportExcel() { const data = this.colFilteredItems.map(c => { const row = {}; this.headers.filter(h => h.key !== 'actions' && h.key !== 'expand').forEach(h => { row[h.title] = this.cellText(h.key, c) }); return row }); const ws = XLSX.utils.json_to_sheet(data); const wb = XLSX.utils.book_new(); XLSX.utils.book_append_sheet(wb, ws, 'Productions'); XLSX.writeFile(wb, `productions_${this.today}.xlsx`) },
    onSnackbarModelUpdate(val) {
      if (!val && this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },
    showInvoiceSummarySnackbar({ isError = false, title = '', tracking = '', partnerLabel = '', partner = '', weight = '', subtotalHt = '', tvaRate = 0, tvaAmount = '', totalTtc = '', dueDate = '', createdSupplierInvoice = null }) {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar = {
        show: true,
        isError,
        color: isError ? 'error' : 'success',
        title,
        detail: '',
        tracking,
        partnerLabel,
        partner,
        weight,
        subtotalHt,
        tvaRate,
        tvaAmount,
        totalTtc,
        dueDate,
        createdSupplierInvoice,
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.25);
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
        }
      }, 100);
    },
    triggerSummarySnackbar(title, detail = '', color = 'success') {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar = {
        show: true,
        title,
        detail,
        color,
        isError: color === 'error',
        tracking: '',
        partnerLabel: '',
        partner: '',
        weight: '',
        subtotalHt: '',
        tvaRate: 0,
        tvaAmount: '',
        totalTtc: '',
        dueDate: '',
        createdSupplierInvoice: null,
      };
      this.snackbarProgress = 100;
      const duration = 5000;
      const interval = 50;
      const step = (interval / duration) * 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= step;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
          this.summarySnackbar.show = false;
        }
      }, interval);
    },
    getPackagingIcon() {
      return 'mdi-package-variant-closed';
    },
  },
};
