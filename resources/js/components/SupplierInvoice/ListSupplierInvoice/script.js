import axios from 'axios';
import { gqlGetSupplierInvoices } from '@/services/appGraphql.js';
import { useMain } from '@/stores/Main';
import { useSupplierInvoice } from '@/stores/SupplierInvoice';
import { useAuth } from '@/stores/Auth';
import mitt from '@/plugins/mitt.js';
import tableConfigMixin from '@/utils/tableConfigMixin.js';
import virtualTableMixin from '@/utils/virtualTableMixin.js';
import { createSegmentedTabMixin, matchesRouteName } from '@/composables/useSegmentedTabRoute';
import { getDatePresetRange, detectMatchingPreset, getDatePresetOptions } from '@/utils/datePresets.js';
import {
  normalizeYmd,
  isDateInRange,
  extractWsPayload,
  patchDateScopedList,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';

const SUPPLIER_INVOICE_ROUTES = ['list_supplier_invoice', 'supplier_payment_orders'];

const supplierInvoiceTabMixin = createSegmentedTabMixin({
  routeNames: SUPPLIER_INVOICE_ROUTES,
  prop: null,
  defaultTab: 'invoices',
  toQuery: (val) => (val === 'payment_orders' || val === 'rapport_a_nouveau' ? val : null),
  fromQuery: (q, vm) => {
    if (q === 'payment_orders' || vm?.$route?.name === 'supplier_payment_orders') return 'payment_orders';
    if (q === 'rapport_a_nouveau') return 'rapport_a_nouveau';
    return 'invoices';
  },
  targetRouteName: (val, vm, currentRoute) => (
    currentRoute?.name === 'supplier_payment_orders' && val !== 'payment_orders'
      ? 'list_supplier_invoice'
      : currentRoute?.name
  ),
  getTab: (vm) => vm.activeTab,
  setTab: (vm, val) => {
    vm.activeTab = val;
    if (val === 'payment_orders') {
      vm.hasMountedPaymentOrders = true;
    } else if (val === 'rapport_a_nouveau') {
      vm.hasMountedRapportANouveau = true;
    }
  },
});

export default {
  name: 'ListSupplierInvoice',
  mixins: [tableConfigMixin, virtualTableMixin, supplierInvoiceTabMixin],
  data() {
    const n = new Date();
    const sm = new Date(n.getFullYear(), n.getMonth(), 1);
    return {
      activeTab: 'invoices',
      hasMountedPaymentOrders: false,
      hasMountedRapportANouveau: false,
      _isActive: true,
      _skipInitialActivated: false,
      _hasLoaded: false,
      _lastWsSeq: 0,
      invoices: [],
      loading: false,
      selected: [],
      dateRange: [sm, n],
      datePreset: 'this_month',
      searchQuery: '',
      colFilters: {},
      colSorts: [],
      pinState: {},
      expanded: {},
      deleteDialog: false,
      deleting: false,
      deleteId: null,
      deleteBulk: false,
      filterMenus: {},
      columnOrder: null,
      dragCol: null,
      dragOverCol: null,
      colWidths: {},
      chartMode: 'daily',
      paymentOrderDialogOpen: false,
      paymentOrderInitialInvoices: [],
      summarySnackbar: { show: false, isError: false, title: '', detail: '' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    store() { return useSupplierInvoice(); },
    today() { return new Date().toISOString().slice(0, 10); },
    tableModuleKey() { return 'supplier_invoice'; },
    moduleColor() { return '#E65100'; },
    datePickerColor() { return 'orange'; },
    datePresetOptions() { return getDatePresetOptions(this.$t); },
    tabItems() {
      return [
        { value: 'invoices', label: this.$t('supplier_invoices'), icon: 'mdi-file-document-multiple-outline' },
        { value: 'payment_orders', label: this.$t('payment_orders'), icon: 'mdi-bank-transfer-out' },
        { value: 'rapport_a_nouveau', label: this.$t('rapport_a_nouveau'), icon: 'mdi-book-open-page-variant-outline' },
      ];
    },
    canCreatePaymentOrder() {
      return this.auth.hasPermission('supplier_invoices.create')
        || this.auth.hasPermission('supplier_invoices.settlement');
    },
    selectedInvoiceObjects() {
      return this.mappedInvoices.filter(inv => this.selectedSet.has(inv.id));
    },
    overdueCount() {
      return this.colFilteredItems.filter(i => i._settlement_status === 'overdue').length;
    },
    dueTodayCount() {
      return this.colFilteredItems.filter(i => i._settlement_status === 'due_today').length;
    },
    totalRemainingAmount() {
      return this.colFilteredItems.reduce((s, i) => s + Number(i._remaining_amount || 0), 0);
    },
    selectedSet() { return new Set(this.selected); },
    selectAll: {
      get() {
        return this.colFilteredItems.length > 0 && this.colFilteredItems.every(i => this.selectedSet.has(i.id));
      },
      set(val) {
        if (val) {
          const set = new Set(this.selected);
          this.colFilteredItems.forEach(i => set.add(i.id));
          this.selected = Array.from(set);
        } else {
          const visibleIds = new Set(this.colFilteredItems.map(i => i.id));
          this.selected = this.selected.filter(id => !visibleIds.has(id));
        }
      },
    },
    dateRangeVC: {
      get() { return { start: this.dateRange[0], end: this.dateRange[1] || this.dateRange[0] }; },
      set(v) { if (v && v.start && v.end) this.dateRange = [v.start, v.end]; },
    },
    allHeaders() {
      return [
        { title: '', key: 'expand', sortable: false, width: 40, fixed: true },
        { title: this.$t('date'), key: 'date', align: 'center' },
        { title: this.$t('due_date'), key: '_due_date', align: 'center' },
        { title: this.$t('settlement_status'), key: '_settlement_status', align: 'center' },
        { title: this.$t('supplier_invoice_number_short'), key: '_tracking_numbers', align: 'center' },
        { title: this.$t('suppliers'), key: '_suppliers', align: 'center' },
        { title: this.$t('total_weight'), key: 'total_weight', align: 'center' },
        { title: this.$t('price_dh', { currency: this.main.currency }), key: 'total_price', align: 'center' },
        { title: this.$t('print_counter'), key: 'print_counter', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, fixed: true, width: 144 },
      ];
    },
    headers() {
      const hiddenSet = new Set(this.hiddenColumns || []);
      const expandCol = this.allHeaders.find(h => h.key === 'expand');
      const actionsCol = this.allHeaders.find(h => h.key === 'actions');
      const baseToggleable = this.allHeaders.filter(h => !h.fixed && !hiddenSet.has(h.key));
      let orderedCols = baseToggleable;
      if (this.columnOrder && this.columnOrder.length) {
        const map = Object.fromEntries(this.allHeaders.map(h => [h.key, h]));
        const ordered = this.columnOrder
          .filter(k => map[k] && !map[k].fixed && !hiddenSet.has(k))
          .map(k => map[k]);
        const unhandled = baseToggleable.filter(h => !this.columnOrder.includes(h.key));
        orderedCols = [...ordered, ...unhandled];
      }
      const res = [];
      if (expandCol) res.push(expandCol);
      res.push(...orderedCols.filter(h => this.pinState[h.key] === 'left'));
      res.push(...orderedCols.filter(h => !this.pinState[h.key]));
      res.push(...orderedCols.filter(h => this.pinState[h.key] === 'right'));
      if (actionsCol) res.push(actionsCol);
      return res;
    },
    mappedInvoices() {
      const todayStr = this.today;
      return (this.invoices || []).map(inv => {
        const suppliers = new Set();
        if (inv.supplier?.name) suppliers.add(inv.supplier.name);
        (inv.charges || []).forEach(c => {
          if (c.supplier?.name) suppliers.add(c.supplier.name);
          (c.suppliers || []).forEach(s => s?.name && suppliers.add(s.name));
        });
        (inv.productions || []).forEach(p => {
          if (p.supplier?.name) suppliers.add(p.supplier.name);
          (p.suppliers || []).forEach(s => s?.name && suppliers.add(s.name));
        });

        const dueDate = inv.effective_due_date || inv.due_date || null;
        const effectiveTotal = Number(inv.effective_total_amount ?? inv.total_ttc ?? inv.total_price ?? 0);
        const paidAmount = Number(inv.paid_amount ?? 0);
        const remainingAmount = inv.remaining_amount !== undefined && inv.remaining_amount !== null
          ? Number(inv.remaining_amount)
          : Math.max(0, Number((effectiveTotal - paidAmount).toFixed(2)));

        let settlementStatus = inv.settlement_status;
        let daysOverdue = Number(inv.days_overdue ?? 0);
        let daysUntilDue = Number(inv.days_until_due ?? 0);

        if (!settlementStatus) {
          if (effectiveTotal > 0 && remainingAmount <= 0.01) {
            settlementStatus = 'settled';
          } else if (paidAmount > 0 && remainingAmount > 0.01) {
            settlementStatus = 'partial';
          } else if (dueDate) {
            const dStr = String(dueDate).slice(0, 10);
            if (dStr < todayStr) {
              settlementStatus = 'overdue';
              daysOverdue = Math.max(1, Math.round((new Date(todayStr) - new Date(dStr)) / 86400000));
            } else if (dStr === todayStr) {
              settlementStatus = 'due_today';
            } else {
              settlementStatus = 'upcoming';
              daysUntilDue = Math.max(1, Math.round((new Date(dStr) - new Date(todayStr)) / 86400000));
            }
          } else {
            settlementStatus = 'no_delay';
          }
        }

        return {
          ...inv,
          _tracking_numbers: (inv.tracking_numbers || []).join(', ') || '-',
          _suppliers: [...suppliers].join(', ') || '-',
          _due_date: dueDate ? String(dueDate).slice(0, 10) : null,
          _settlement_status: settlementStatus,
          _effective_total: effectiveTotal,
          _paid_amount: paidAmount,
          _remaining_amount: remainingAmount,
          _days_overdue: daysOverdue,
          _days_until_due: daysUntilDue,
          _payment_orders_count: Number(inv.payment_orders_count ?? 0),
        };
      });
    },
    colFilteredItems() {
      let items = this.mappedInvoices;
      if (this.searchQuery && this.searchQuery.trim()) {
        const q = this.searchQuery.trim().toLowerCase();
        items = items.filter(it => {
          const spareMatch = (it.spare_part_items || []).some(sp =>
            (sp.part_reference || '').toLowerCase().includes(q)
            || (sp.reference || '').toLowerCase().includes(q)
            || (sp.designation || '').toLowerCase().includes(q)
          );
          return (it._tracking_numbers || '').toLowerCase().includes(q)
            || (it._suppliers || '').toLowerCase().includes(q)
            || (it.invoice_number || '').toLowerCase().includes(q)
            || String(it.total_weight || '').includes(q)
            || String(it.total_price || '').includes(q)
            || spareMatch;
        });
      }
      Object.entries(this.colFilters).forEach(([k, vals]) => {
        if (!vals || !vals.length) return;
        items = items.filter(it => vals.includes(this.cellText(k, it)));
      });
      return this.sortItems(items);
    },
    totalWeight() { return this.colFilteredItems.reduce((s, c) => s + Number(c.total_weight || 0), 0); },
    totalPrice() { return this.colFilteredItems.reduce((s, c) => s + Number(c.total_price || 0), 0); },
    totalChargesCount() { return this.colFilteredItems.reduce((s, inv) => s + (inv.charges || []).length, 0); },
    totalProductionsCount() { return this.colFilteredItems.reduce((s, inv) => s + (inv.productions || []).length, 0); },
    totalSparePartItemsCount() { return this.colFilteredItems.reduce((s, inv) => s + (inv.spare_part_items || []).length, 0); },
    supplierStats() {
      const map = {};
      this.colFilteredItems.forEach(inv => {
        const suppliers = new Set();
        if (inv.supplier?.name) suppliers.add(inv.supplier.name);
        (inv.charges || []).forEach(c => {
          if (c.supplier?.name) suppliers.add(c.supplier.name);
          (c.suppliers || []).forEach(s => s?.name && suppliers.add(s.name));
        });
        (inv.productions || []).forEach(p => {
          if (p.supplier?.name) suppliers.add(p.supplier.name);
          (p.suppliers || []).forEach(s => s?.name && suppliers.add(s.name));
        });
        const names = [...suppliers];
        if (!names.length) names.push('-');
        names.forEach(name => {
          if (!map[name]) map[name] = { name, weight: 0, price: 0, count: 0 };
          map[name].weight += Number(inv.total_weight || 0);
          map[name].price += Number(inv.total_price || 0);
          map[name].count++;
        });
      });
      return Object.values(map).sort((a, b) => b.weight - a.weight);
    },
    chartSeries() {
      const items = this.colFilteredItems;
      const buckets = {};
      items.forEach(inv => {
        const d = new Date(inv.date);
        const dateStr = typeof inv.date === 'string' ? inv.date.slice(0, 10) : d.toISOString().slice(0, 10);
        let key;
        if (this.chartMode === 'daily') key = dateStr;
        else if (this.chartMode === 'monthly') key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
        else key = String(d.getFullYear());
        if (!buckets[key]) buckets[key] = { w: 0, p: 0, n: 0 };
        buckets[key].w += Number(inv.total_weight || 0);
        buckets[key].p += Number(inv.total_price || 0);
        buckets[key].n++;
      });
      const sorted = Object.keys(buckets).sort();
      return [
        { name: this.$t('total_weight') + ' (Kg)', type: 'area', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].w * 100) / 100 })) },
        { name: this.$t('total_price') + ' (' + this.main.currency + ')', type: 'line', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].p * 100) / 100 })) },
      ];
    },
    chartOptions() {
      return {
        chart: { type: 'line', height: 260, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', animations: { enabled: true, easing: 'easeinout', speed: 600 } },
        stroke: { width: [2, 3], curve: 'smooth', dashArray: [0, 0] },
        fill: { type: ['gradient', 'solid'], gradient: { shadeIntensity: 1, opacityFrom: .4, opacityTo: .05, stops: [0, 90, 100] } },
        colors: ['#E65100', '#2E7D32'],
        xaxis: { type: 'category', labels: { style: { fontSize: '10px', fontWeight: 600 }, rotate: -45, rotateAlways: this.chartMode === 'daily' }, tooltip: { enabled: false } },
        yaxis: [
          { title: { text: this.$t('total_weight') + ' (Kg)', style: { fontSize: '11px', fontWeight: 700, color: '#E65100' } }, labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } },
          { opposite: true, title: { text: this.$t('total_price') + ' (' + this.main.currency + ')', style: { fontSize: '11px', fontWeight: 700, color: '#2E7D32' } }, labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } },
        ],
        tooltip: { shared: true, intersect: false, y: { formatter: v => this.main.formatDisplayNumber(v) } },
        grid: { borderColor: 'rgba(0,0,0,.06)', strokeDashArray: 4 },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: this.main.is_dark ? 'dark' : 'light' },
      };
    },
  },
  watch: {
    '$route.query.createPaymentOrderFor'(raw) {
      if (!this._isActive || !matchesRouteName(this.$route?.name, SUPPLIER_INVOICE_ROUTES)) return;
      if (raw) {
        this.handleCreatePaymentOrderQuery(raw);
      }
    },
  },
  mounted() {
    this._isActive = true;
    this._skipInitialActivated = true;
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    this.syncCreatePaymentOrderFromRoute();
    this.fetchInvoices(true);
    mitt.on('model-changed', this.onMC);
  },
  activated() {
    this._isActive = true;
    this.syncCreatePaymentOrderFromRoute();
    if (this._skipInitialActivated) {
      this._skipInitialActivated = false;
      return;
    }
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchInvoices(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    onSnackbarModelUpdate(val) {
      if (!val && this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },
    triggerSummarySnackbar(isError, title, detail = '') {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar = { show: true, isError: Boolean(isError), title, detail };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.5);
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
          this.summarySnackbar.show = false;
        }
      }, 90);
    },
    syncCreatePaymentOrderFromRoute() {
      if (!matchesRouteName(this.$route?.name, SUPPLIER_INVOICE_ROUTES)) return;
      if (this.$route?.query?.createPaymentOrderFor) {
        this.handleCreatePaymentOrderQuery(this.$route.query.createPaymentOrderFor);
      }
    },
    onMainTabChange(val) {
      const target = (val === 'payment_orders' || val === 'rapport_a_nouveau') ? val : 'invoices';
      if (target === 'payment_orders') {
        this.hasMountedPaymentOrders = true;
      } else if (target === 'rapport_a_nouveau') {
        this.hasMountedRapportANouveau = true;
      }
      this.pushSegmentedTab(target);
    },
    async handleCreatePaymentOrderQuery(rawIds) {
      if (!this.canCreatePaymentOrder) return;
      if (!matchesRouteName(this.$route?.name, SUPPLIER_INVOICE_ROUTES)) return;
      const ids = Array.isArray(rawIds)
        ? rawIds.map(v => Number(v)).filter(Boolean)
        : String(rawIds).replace(/[\[\]\s]/g, '').split(',').map(v => Number(v)).filter(Boolean);
      if (!ids.length) return;
      try {
        const res = await axios.get('/api/supplier_invoice/supplier-invoices-by-ids', { params: { ids } });
        const invs = res.data?.supplier_invoices || [];
        if (invs.length) {
          this.openPaymentOrderForInvoices(invs);
        }
      } catch (e) {
        const fallback = this.mappedInvoices.filter(i => ids.includes(i.id));
        if (fallback.length) this.openPaymentOrderForInvoices(fallback);
      }
      if (matchesRouteName(this.$route?.name, SUPPLIER_INVOICE_ROUTES) && this.$route?.query?.createPaymentOrderFor !== undefined) {
        const nextQuery = { ...this.$route.query };
        delete nextQuery.createPaymentOrderFor;
        this.$router.replace({ name: this.$route.name, query: nextQuery }).catch(() => {});
      }
    },
    _applySettlementPatches(entries) {
      if (!Array.isArray(entries) || !entries.length) return [];
      const patchedIds = [];
      const byId = new Map();
      entries.forEach((s) => {
        if (s && s.id) byId.set(Number(s.id), s);
      });
      for (let i = 0; i < this.invoices.length; i++) {
        const inv = this.invoices[i];
        if (!inv) continue;
        const s = byId.get(Number(inv.id));
        if (!s) continue;
        const next = { ...inv };
        if (s.paid_amount !== undefined) next.paid_amount = Number(s.paid_amount);
        if (s.remaining_amount !== undefined) next.remaining_amount = s.remaining_amount !== null ? Number(s.remaining_amount) : null;
        if (s.settlement_status !== undefined) next.settlement_status = s.settlement_status;
        if (s.days_overdue !== undefined) next.days_overdue = Number(s.days_overdue);
        if (s.days_until_due !== undefined) next.days_until_due = s.days_until_due !== null ? Number(s.days_until_due) : null;
        if (s.effective_due_date !== undefined) next.effective_due_date = s.effective_due_date;
        if (s.payment_orders_count !== undefined) next.payment_orders_count = Number(s.payment_orders_count);
        this.invoices.splice(i, 1, next);
        patchedIds.push(Number(inv.id));
      }
      return patchedIds;
    },
    _collectAffectedInvoiceIds(recordData) {
      if (!recordData || typeof recordData !== 'object') return [];
      const rawIds = [];
      if (recordData.supplier_invoice_id) rawIds.push(Number(recordData.supplier_invoice_id));
      if (Array.isArray(recordData.invoice_ids)) {
        recordData.invoice_ids.forEach(id => rawIds.push(Number(id)));
      }
      if (Array.isArray(recordData.invoices)) {
        recordData.invoices.forEach(inv => rawIds.push(Number(inv?.supplier_invoice_id ?? inv?.id)));
      }
      if (Array.isArray(recordData.invoice_items)) {
        recordData.invoice_items.forEach(inv => rawIds.push(Number(inv?.supplier_invoice_id ?? inv?.id)));
      }
      return Array.from(new Set(rawIds.filter(n => Number.isFinite(n) && n > 0)));
    },
    async _fetchAndPatchSingleInvoices(ids) {
      const cleanIds = Array.from(new Set((ids || []).map(Number).filter(n => Number.isFinite(n) && n > 0)));
      if (!cleanIds.length) return [];
      try {
        const resData = await fetchSingleRecordCoalesced('/api/supplier_invoice/supplier-invoices-by-ids', {
          params: { ids: cleanIds },
        });
        const fetched = resData?.supplier_invoices || [];
        const updated = [];
        for (const inv of fetched) {
          if (!inv || !inv.id) continue;
          const idx = this.invoices.findIndex(x => Number(x.id) === Number(inv.id));
          if (isDateInRange(inv.date, this.dateRange)) {
            if (idx !== -1) this.invoices.splice(idx, 1, { ...this.invoices[idx], ...inv });
            else this.invoices.unshift(inv);
            updated.push(inv);
          } else if (idx !== -1) {
            this.invoices.splice(idx, 1);
          }
        }
        return updated;
      } catch (e) {
        console.warn('[ListSupplierInvoice] single invoice fetch failed:', e);
        return [];
      }
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(d);

      if (model === 'SupplierInvoice') {
        // Settlement-only update payload without date
        if (action === 'updated' && recordData && !recordData.date && recordId) {
          const existingIdx = this.invoices.findIndex(x => Number(x.id) === recordId);
          if (existingIdx !== -1) {
            this.invoices.splice(existingIdx, 1, { ...this.invoices[existingIdx], ...recordData });
            this._lastWsSeq = getWsReconnectSeq();
            if (!isLocal && this._isActive) {
              const label = (recordData.tracking_numbers || []).join(', ') || `#${recordId}`;
              this.triggerSummarySnackbar(false, this.$t('realtime_sync'), `${this.$t('supplier_invoice')} ${label}`);
            }
          }
          return;
        }

        const res = patchDateScopedList(this.invoices, d, {
          dateRange: this.dateRange,
          mergeFieldsFn: (mapped, prev) => ({ ...prev, ...mapped }),
        });

        if (res.needsFullRefresh) {
          await this.fetchInvoices(true);
        } else if (res.needsSingleFetchId) {
          await this._fetchAndPatchSingleInvoices([res.needsSingleFetchId]);
        }

        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && (res.changed || res.needsSingleFetchId)) {
          const label = (recordData?.tracking_numbers || []).join(', ') || `#${recordId}`;
          const actionText = action === 'deleted' ? this.$t('deleted') : action === 'created' ? this.$t('created') : this.$t('updated');
          this.triggerSummarySnackbar(false, `${this.$t('supplier_invoice')} • ${actionText}`, label);
        }
        return;
      }

      if (model === 'SupplierPayment' || model === 'SupplierPaymentOrder') {
        if (isBulk) {
          await this.fetchInvoices(true);
          return;
        }

        const settlements = [];
        if (recordData?.invoice_settlement && recordData.invoice_settlement.id) {
          settlements.push(recordData.invoice_settlement);
        }
        if (Array.isArray(recordData?.invoice_settlements)) {
          recordData.invoice_settlements.forEach(s => {
            if (s && s.id) settlements.push(s);
          });
        }
        if (!settlements.length && recordData?.supplier_invoice && recordData.supplier_invoice.id && recordData.supplier_invoice.settlement_status !== undefined) {
          settlements.push(recordData.supplier_invoice);
        }

        const patchedIds = this._applySettlementPatches(settlements);

        const loadedSet = new Set(this.invoices.map(inv => Number(inv.id)));
        const candidateIds = this._collectAffectedInvoiceIds(recordData).filter(id => loadedSet.has(id));
        const patchedSet = new Set(patchedIds);
        const missingIds = candidateIds.filter(id => !patchedSet.has(id));

        let fetchedRows = [];
        if (missingIds.length) {
          fetchedRows = await this._fetchAndPatchSingleInvoices(missingIds);
        }

        this._lastWsSeq = getWsReconnectSeq();
        const totalUpdated = patchedIds.length + fetchedRows.length;
        if (!isLocal && this._isActive && totalUpdated > 0) {
          const label = model === 'SupplierPaymentOrder'
            ? (recordData?.order_number || `#${recordId}`)
            : (recordData?.reference || `#${recordId}`);
          this.triggerSummarySnackbar(
            false,
            `${this.$t('realtime_sync')} (${totalUpdated} ${this.$t('supplier_invoices')})`,
            label
          );
        }
      }
    },
    onDatePresetChange(preset) {
      if (!preset) return;
      const range = getDatePresetRange(preset);
      if (range && range.start && range.end) {
        this.dateRange = [range.start, range.end];
        this.fetchInvoices(true);
      } else if (Array.isArray(range) && range.length === 2) {
        this.dateRange = [range[0], range[1]];
        this.fetchInvoices(true);
      }
    },
    onDateRangeChange(val) {
      if (val && val.start && val.end) {
        this.dateRange = [val.start, val.end];
      }
      this.datePreset = detectMatchingPreset(this.dateRange[0], this.dateRange[1]);
      this.fetchInvoices(true);
    },
    onColFilterChange() {
      this.resetTableScroll?.();
    },
    async fetchInvoices(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) {
        return;
      }
      this.loading = true;
      try {
        const ds = this.dateRange[0], de = this.dateRange[1] || this.dateRange[0];
        const date_start = this.fmtDate(ds), date_end = this.fmtDate(de);
        let items = [];
        try {
          items = await gqlGetSupplierInvoices({ date_start, date_end });
        } catch (gqlErr) {
          console.warn('[ListSupplierInvoice] GraphQL fetch failed, falling back to REST:', gqlErr);
          const r = await axios.get('/api/supplier_invoice', { params: { date_start, date_end } });
          items = r.data.supplier_invoices || [];
        }
        this.invoices = items || [];
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) {
        console.error(e);
      }
      this.loading = false;
    },
    fmtDate(d) { return normalizeYmd(d); },
    cellText(key, item) {
      if (!item) return '-';
      if (key === 'date') return this.main.formateDate(item.date);
      if (key === '_due_date') return item._due_date ? this.main.formateDate(item._due_date) : '-';
      if (key === '_settlement_status') return this.$t(item._settlement_status || 'no_delay');
      const v = item[key];
      return v == null ? '-' : String(v);
    },
    filterOpts(key) {
      const s = new Set();
      (this.mappedInvoices || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') s.add(v);
      });
      return [...s].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
    },
    filterCounts(key) {
      const counts = {};
      (this.mappedInvoices || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') counts[v] = (counts[v] || 0) + 1;
      });
      return counts;
    },
    sortDir(key) { const s = this.colSorts.find(x => x.key === key); return s ? s.dir : null; },
    sortIdx(key) { return this.colSorts.findIndex(x => x.key === key) + 1; },
    sortItems(items) {
      if (!this.colSorts.length) return items;
      return [...items].sort((a, b) => {
        for (const { key, dir } of this.colSorts) {
          let va = a[key], vb = b[key];
          if (va == null) va = '';
          if (vb == null) vb = '';
          const n = typeof va === 'number' && typeof vb === 'number';
          if (n) {
            if (va !== vb) return dir === 'asc' ? va - vb : vb - va;
          } else {
            const c = String(va).localeCompare(String(vb));
            if (c) return dir === 'asc' ? c : -c;
          }
        }
        return 0;
      });
    },
    toggleItemSelect(id) {
      const idx = this.selected.indexOf(id);
      if (idx > -1) this.selected.splice(idx, 1);
      else this.selected.push(id);
    },
    togglePin(k) {
      const cur = this.pinState[k];
      if (!cur) this.pinState[k] = 'left';
      else if (cur === 'left') this.pinState[k] = 'right';
      else delete this.pinState[k];
      this.pinState = { ...this.pinState };
    },
    isPinned(k) { return !!this.pinState[k]; },
    pinSide(k) { return this.pinState[k] || null; },
    toggleExpand(id) {
      this.expanded[id] = !this.expanded[id];
      this.expanded = { ...this.expanded };
    },
    onDragStart(key) { this.dragCol = key; },
    onDragOver(key, e) { e.preventDefault(); this.dragOverCol = key; },
    onDragEnd() {
      if (this.dragCol && this.dragOverCol && this.dragCol !== this.dragOverCol) {
        const order = [...this.columnOrder];
        const fromIdx = order.indexOf(this.dragCol);
        const toIdx = order.indexOf(this.dragOverCol);
        if (fromIdx > -1 && toIdx > -1) {
          order.splice(fromIdx, 1);
          order.splice(toIdx, 0, this.dragCol);
          this.columnOrder = order;
        }
      }
      this.dragCol = null;
      this.dragOverCol = null;
    },
    viewSelected() {
      if (!this.selected.length) return;
      this.$router.push({ name: 'view_supplier_invoice', query: { ids: this.selected } });
    },
    openPaymentOrderForSelected() {
      if (!this.selectedInvoiceObjects.length) return;
      this.openPaymentOrderForInvoices(this.selectedInvoiceObjects);
    },
    openPaymentOrderForInvoices(invoices) {
      this.paymentOrderInitialInvoices = Array.isArray(invoices) ? invoices : [invoices];
      this.paymentOrderDialogOpen = true;
    },
    async onPaymentOrderSaved(ev) {
      const orders = Array.isArray(ev?.orders) ? ev.orders : [];
      const loadedSet = new Set(this.invoices.map(i => Number(i.id)));
      const affectedIds = [];
      for (const ord of orders) {
        const ids = this._collectAffectedInvoiceIds(ord);
        ids.forEach(id => { if (loadedSet.has(id)) affectedIds.push(id); });
      }
      if (affectedIds.length) {
        await this._fetchAndPatchSingleInvoices(affectedIds);
      }
    },
    settlementStatusColor(status) {
      switch (status) {
        case 'settled': return 'success';
        case 'overdue': return 'error';
        case 'due_today': return 'warning';
        case 'partial': return '#F57C00';
        case 'upcoming': return '#E65100';
        default: return 'grey';
      }
    },
    settlementStatusLabel(item) {
      const s = item?._settlement_status || 'no_delay';
      if (s === 'overdue' && item?._days_overdue > 0) {
        return `${this.$t('overdue')} +${item._days_overdue}${this.$t('days_short')}`;
      }
      return this.$t(s);
    },
    toggleOverdueFilter() {
      const target = this.$t('overdue');
      const cur = this.colFilters._settlement_status || [];
      if (cur.length === 1 && cur[0] === target) {
        const next = { ...this.colFilters };
        delete next._settlement_status;
        this.colFilters = next;
      } else {
        this.colFilters = { ...this.colFilters, _settlement_status: [target] };
      }
    },
    confirmDelete(id) { this.deleteId = id; this.deleteBulk = false; this.deleteDialog = true; },
    confirmBulkDelete() { this.deleteBulk = true; this.deleteDialog = true; },
    async execDelete() {
      this.deleting = true;
      try {
        const ids = (this.deleteBulk ? [...this.selected] : [this.deleteId]).map(Number).filter(Boolean);
        await this.store.deleteInvoices(ids);
        const idSet = new Set(ids);
        this.invoices = this.invoices.filter(inv => !idSet.has(Number(inv.id)));
        this.selected = [];
        this.deleteDialog = false;
        ids.forEach(id => {
          mitt.emit('model-changed', {
            model: 'SupplierInvoice',
            action: 'deleted',
            record_id: id,
            _local: true,
          });
        });
        this.triggerSummarySnackbar(false, `${this.$t('supplier_invoice')} • ${this.$t('deleted')}`, `${ids.length} ${this.$t('records')}`);
      } catch (e) { console.error(e); }
      this.deleting = false;
    },
    supplierName(record) {
      if (!record) return '-';
      const names = [];
      if (record.supplier?.name) names.push(record.supplier.name);
      (record.suppliers || []).forEach(s => {
        if (s?.name && !names.includes(s.name)) names.push(s.name);
      });
      return names.join(', ') || '-';
    },
    catName(charge) {
      const lang = this.main.lang?.code || 'en';
      const c = charge.charge_category;
      return c ? (c[`name_${lang}`] || c.name || '-') : '-';
    },
    prodCatName(prod) {
      const lang = this.main.lang?.code || 'en';
      const c = prod.production_category;
      return c ? (c[`name_${lang}`] || c.name || '-') : '-';
    },
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.main.add_snackbar({ show: true, message: this.$t('copy_success'), color: 'success' });
        }).catch(() => {
          this.main.add_snackbar({ show: true, message: String(text), color: '#E65100' });
        });
      } else {
        this.main.add_snackbar({ show: true, message: String(text), color: '#E65100' });
      }
    },
    getSupplierInvoiceMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions (Top horizontal card in FileContextMenu)
      const commonItems = [
        {
          title: this.$t('view_item'),
          icon: 'mdi-eye-outline',
          color: '#E65100',
          action: () => this.$router.push({ name: 'view_supplier_invoice', query: { ids: [item.id] } })
        }
      ];

      if (this.canCreatePaymentOrder) {
        commonItems.push({
          title: this.$t('create_payment_order'),
          icon: 'mdi-bank-transfer-out',
          color: '#E65100',
          action: () => this.openPaymentOrderForInvoices([item])
        });
      }

      if (typeof this.exportTableToExcel === 'function') {
        commonItems.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`supplier_invoice_${item.reference || item.id}`, [item])
        });
      }

      commonItems.push({
        title: this.$t('print_document'),
        icon: 'mdi-printer',
        color: 'blue-grey',
        action: () => this.$router.push({ name: 'view_supplier_invoice', query: { ids: [item.id], autoPrint: 1 } })
      });

      const refText = (item.tracking_numbers && item.tracking_numbers.length)
        ? item.tracking_numbers.join(', ')
        : (item.reference || item.id);
      if (refText) {
        commonItems.push({
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(refText)
        });
      }

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Danger Zone
      if (this.auth.hasPermission('supplier_invoices.delete')) {
        sections.push({
          key: 'danger',
          subheader: this.$t('danger_zone'),
          items: [
            {
              title: this.$t('delete_item'),
              icon: 'mdi-delete-outline',
              color: 'error',
              destructive: true,
              shortcut: 'DELETE',
              action: () => this.confirmDelete(item.id)
            }
          ]
        });
      }

      return sections;
    },
  },
};
