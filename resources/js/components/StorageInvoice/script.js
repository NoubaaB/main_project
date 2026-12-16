import axios from 'axios';
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useCompanySettings } from '@/stores/CompanySettings';
import * as XLSX from 'xlsx';
import {
  extractWsPayload,
  patchUnscopedList,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';
import {
  runOneShotTableWorker,
  workerTablePipeline,
} from '@/components/warehouses/composables/useWarehouseWorkerTable.js';

export default {
  name: 'StorageInvoiceList',
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _loadedFilterKey: '',
      _lastWsSeq: 0,
      selectedWarehouses: [], selectedYear: new Date().getFullYear(), selectedMonth: new Date().getMonth() + 1,
      warehouses: [], invoices: [],
      loading: false, previewing: false, generating: false, deleting: false,
      previewData: null, deleteDialog: false, deleteTarget: null,
      printInvoice: null,
      tvaRateInput: null,
      tvaOverridden: false,
      summarySnackbar: { show: false, title: '', warehouse: '', period: '', total: '', totalHt: '', tvaRate: 0, tvaAmount: '', totalTtc: '', isError: false },
      snackbarProgress: 100, snackbarTimer: null,
      // Filter/sort/pin state (like ListCharge)
      colFilters: {}, colSorts: [], pinState: {}, filterMenus: {},
      columnOrder: null, dragCol: null, dragOverCol: null, colWidths: {},
      // Off-thread worker state
      workerFilteredInvoices: [],
      workerFilterOptions: {},
      workerFilterCounts: {},
      workerTotals: {
        total_stock_in_kg: 0,
        total_stock_out_kg: 0,
        manipulation_in_amount: 0,
        manipulation_out_amount: 0,
        sejour_amount: 0,
        total_amount: 0,
        total_ht: 0,
        tva_amount: 0,
      },
      isWorkerBusy: false,
      _workerRunSeq: 0,
      _workerApplied: false,
      // Selection & batch print
      selectedIds: [], printInvoices: [], loadingBatchPrint: false,
      // Analytics
      chartMode: 'monthly',
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    csStore() { return useCompanySettings(); },
    defaultCompanyTvaRate() { return Number(this.csStore.defaultTvaRate || 0); },
    effectiveTvaRate() {
      if (this.tvaOverridden && this.tvaRateInput !== null && this.tvaRateInput !== '') {
        const n = Number(this.tvaRateInput);
        return Number.isFinite(n) ? Math.max(0, Math.min(100, n)) : 0;
      }
      return this.defaultCompanyTvaRate;
    },
    logoUrl() {
      const cs = useCompanySettings();
      if (cs.settings.logo_invoice_url) return cs.settings.logo_invoice_url;
      return new URL('/storage/images/logo_login.png', window.location.origin).href;
    },
    sejourWarehouses() { return this.warehouses.filter(w => w.has_sejour); },
    allSelected() { return this.colFilteredItems.length > 0 && this.colFilteredItems.every(i => this.selectedIds.includes(i.id)); },
    someSelected() { return this.colFilteredItems.some(i => this.selectedIds.includes(i.id)); },
    yearOptions() { const c = new Date().getFullYear(); return Array.from({ length: 10 }, (_, i) => c - i); },
    monthOptions() { return Array.from({ length: 12 }, (_, i) => ({ title: this.monthName(i + 1), value: i + 1 })); },
    allHeaders() {
      return [
        { title: 'N°', key: 'invoice_number', align: 'center' },
        { title: this.$t('invoice_period'), key: '_period', align: 'center' },
        { title: this.$t('warehouse'), key: '_warehouse', align: 'center' },
        { title: this.$t('stock_in') + ' (KG)', key: 'total_stock_in_kg', align: 'center' },
        { title: this.$t('stock_out') + ' (KG)', key: 'total_stock_out_kg', align: 'center' },
        { title: this.$t('manipulation_in'), key: 'manipulation_in_amount', align: 'center' },
        { title: this.$t('manipulation_out'), key: 'manipulation_out_amount', align: 'center' },
        { title: this.$t('sejour_stockage'), key: 'sejour_amount', align: 'center' },
        { title: this.$t('total') + ' (MAD)', key: 'total_amount', align: 'center' },
        { title: this.$t('status'), key: 'status', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, fixed: true, width: 144 },
      ];
    },
    headers() {
      if (!this.columnOrder) return this.allHeaders;
      const map = Object.fromEntries(this.allHeaders.map(h => [h.key, h]));
      const fixed = this.allHeaders.filter(h => h.fixed);
      const ordered = this.columnOrder.filter(k => map[k] && !map[k].fixed).map(k => map[k]);
      return [...ordered.filter(h => this.pinState[h.key] === 'left'), ...ordered.filter(h => !this.pinState[h.key]), ...ordered.filter(h => this.pinState[h.key] === 'right'), ...fixed];
    },
    colFilteredItems() {
      if (this._workerApplied) {
        return this.workerFilteredInvoices;
      }
      let items = this.invoices || [];
      Object.entries(this.colFilters || {}).forEach(([k, vals]) => {
        if (!vals || !vals.length) return;
        items = items.filter(it => vals.includes(this.cellText(k, it)));
      });
      return this.sortItems(items);
    },
    activeFilterChips() {
      const map = Object.fromEntries((this.allHeaders || []).map(h => [h.key, h.title]));
      return Object.entries(this.colFilters || {})
        .filter(([, vals]) => Array.isArray(vals) && vals.length > 0)
        .map(([key, vals]) => ({
          key,
          title: map[key] || key,
          count: vals.length,
          values: [...vals],
        }));
    },
    activeFilterCount() {
      return this.activeFilterChips.reduce((sum, c) => sum + c.count, 0);
    },
    // Statistics (sourced from off-thread workerTotals when ready)
    totalManipIn() { return this._workerApplied ? Number(this.workerTotals.manipulation_in_amount || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.manipulation_in_amount || 0), 0); },
    totalManipOut() { return this._workerApplied ? Number(this.workerTotals.manipulation_out_amount || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.manipulation_out_amount || 0), 0); },
    totalSejour() { return this._workerApplied ? Number(this.workerTotals.sejour_amount || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.sejour_amount || 0), 0); },
    totalAmount() { return this._workerApplied ? Number(this.workerTotals.total_amount || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.total_amount || 0), 0); },
    totalHtAmount() { return this._workerApplied ? Number(this.workerTotals.total_ht || 0) : this.colFilteredItems.reduce((s, i) => s + this.invTotalHt(i), 0); },
    totalTvaAmount() { return this._workerApplied ? Number(this.workerTotals.tva_amount || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.tva_amount || 0), 0); },
    totalStockIn() { return this._workerApplied ? Number(this.workerTotals.total_stock_in_kg || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.total_stock_in_kg || 0), 0); },
    totalStockOut() { return this._workerApplied ? Number(this.workerTotals.total_stock_out_kg || 0) : this.colFilteredItems.reduce((s, i) => s + Number(i.total_stock_out_kg || 0), 0); },
    warehouseStats() {
      const map = {};
      this.colFilteredItems.forEach(inv => {
        const wn = inv._warehouse;
        if (!map[wn]) map[wn] = { name: wn, count: 0, manipIn: 0, manipOut: 0, sejour: 0, total: 0 };
        map[wn].count++;
        map[wn].manipIn += Number(inv.manipulation_in_amount || 0);
        map[wn].manipOut += Number(inv.manipulation_out_amount || 0);
        map[wn].sejour += Number(inv.sejour_amount || 0);
        map[wn].total += Number(inv.total_amount || 0);
      });
      return Object.values(map);
    },
    // Chart
    chartSeries() {
      const buckets = {};
      this.colFilteredItems.forEach(inv => {
        let key;
        if (this.chartMode === 'monthly') key = inv.year + '-' + String(inv.month).padStart(2, '0');
        else key = String(inv.year);
        if (!buckets[key]) buckets[key] = { mi: 0, mo: 0, sj: 0 };
        buckets[key].mi += Number(inv.manipulation_in_amount || 0);
        buckets[key].mo += Number(inv.manipulation_out_amount || 0);
        buckets[key].sj += Number(inv.sejour_amount || 0);
      });
      const sorted = Object.keys(buckets).sort();
      return [
        { name: this.$t('manipulation_in'), data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].mi * 100) / 100 })) },
        { name: this.$t('manipulation_out'), data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].mo * 100) / 100 })) },
        { name: this.$t('sejour_stockage'), data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].sj * 100) / 100 })) },
      ];
    },
    chartOptions() {
      return {
        chart: { type: 'bar', height: 280, stacked: true, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', animations: { enabled: true, easing: 'easeinout', speed: 600 } },
        plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
        colors: ['#7E57C2', '#CE93D8', '#AB47BC'],
        xaxis: { type: 'category', labels: { style: { fontSize: '10px', fontWeight: 600 } } },
        yaxis: { title: { text: 'MAD', style: { fontSize: '11px', fontWeight: 700, color: '#7E57C2' } }, labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } },
        tooltip: { shared: true, intersect: false, y: { formatter: v => this.main.formatDisplayNumber(v) + ' MAD' } },
        grid: { borderColor: 'rgba(0,0,0,.06)', strokeDashArray: 4 },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: this.main.is_dark ? 'dark' : 'light' },
      };
    },
    previewHeaders() {
      return [
        { title: this.$t('prestations'), key: 'description' },
        { title: this.$t('quantity_kg') + ' (KG)', key: 'quantity_kg', align: 'center' },
        { title: this.$t('quantity_days_short') + ' (J)', key: 'quantity_days', align: 'center' },
        { title: this.$t('unit_price_pu') + ' (MAD)', key: 'unit_price', align: 'center' },
        { title: this.$t('total') + ' (MAD)', key: 'total_amount', align: 'end' },
      ];
    },
  },
  mounted() {
    this._isActive = true;
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    this.tvaRateInput = this.defaultCompanyTvaRate;
    this.recomputeTableWorker();
    this.fetchWarehouses();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      if (!this.warehouses.length) this.fetchWarehouses();
      if (this.selectedWarehouses.length) this.fetchInvoices(true);
      else this._lastWsSeq = getWsReconnectSeq();
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() { mitt.off('model-changed', this._onModelChanged); clearInterval(this.snackbarTimer); },
  methods: {
    formatNum(v) { return this.main.formatDisplayNumber(v); },
    invTotalHt(inv) {
      if (!inv) return 0;
      if (inv.total_ht !== null && inv.total_ht !== undefined && inv.total_ht !== '') {
        return Number(inv.total_ht) || 0;
      }
      const amt = Number(inv.total_amount || 0);
      const tvaAmt = Number(inv.tva_amount || 0);
      if (tvaAmt > 0) return Number((amt - tvaAmt).toFixed(2));
      const mi = Number(inv.manipulation_in_amount || 0);
      const mo = Number(inv.manipulation_out_amount || 0);
      const sj = Number(inv.sejour_amount || 0);
      if (mi || mo || sj) return Number((mi + mo + sj).toFixed(2));
      return amt;
    },
    onTvaRateChange(val) {
      if (val === null || val === undefined || val === '') {
        this.resetTvaOverride();
        return;
      }
      const n = Number(val);
      this.tvaOverridden = true;
      this.tvaRateInput = Number.isFinite(n) ? Math.max(0, Math.min(100, n)) : 0;
    },
    resetTvaOverride() {
      this.tvaOverridden = false;
      this.tvaRateInput = this.defaultCompanyTvaRate;
    },
    monthName(m) {
      const k = ['', 'month_january', 'month_february', 'month_march', 'month_april', 'month_may', 'month_june', 'month_july', 'month_august', 'month_september', 'month_october', 'month_november', 'month_december'];
      return this.$t(k[m] || '');
    },
    _matchesCurrentScope(recordData) {
      if (!recordData) return false;
      const yearOk = Number(recordData.year) === Number(this.selectedYear);
      const whOk = this.selectedWarehouses.some(id => Number(id) === Number(recordData.warehouse_id));
      return yearOk && whOk;
    },
    async _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(data);

      if (model === 'Warehouse') {
        if (isBulk) {
          await this.fetchWarehouses();
        } else {
          patchUnscopedList(this.warehouses, data);
        }
        return;
      }

      if (model !== 'StorageInvoice') return;

      if (isBulk) {
        if (this.selectedWarehouses.length) await this.fetchInvoices(true);
        return;
      }

      if (action === 'deleted') {
        const prev = this.invoices.find(i => Number(i.id) === recordId);
        const res = patchUnscopedList(this.invoices, data);
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && res.changed && prev) {
          this.showSnackbar(
            false,
            this.$t('invoice_deleted_success'),
            prev._warehouse || prev.warehouse?.name || '',
            `${this.monthName(prev.month)} ${prev.year}`,
            ''
          );
        }
        return;
      }

      let inv = recordData;
      if ((!inv || inv._ws_details_omitted) && recordId && this.selectedWarehouses.length) {
        try {
          const fetched = await fetchSingleRecordCoalesced(`/api/storage-invoices/${recordId}`);
          if (fetched?.storage_invoice) inv = fetched.storage_invoice;
        } catch (e) { /* keep wire payload */ }
      }

      if (!inv || !inv.id) return;

      if (this._matchesCurrentScope(inv)) {
        const res = patchUnscopedList(this.invoices, {
          action: action || 'updated',
          record_id: Number(inv.id),
          record_data: inv,
        }, { mapFn: i => this.mapInvoice(i) });
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && res.changed) {
          this.showSnackbar(
            false,
            action === 'created' ? this.$t('invoice_generated_success') : `${this.$t('storage_invoice')} • ${this.$t('updated')}`,
            inv.warehouse?.name || '',
            `${this.monthName(inv.month)} ${inv.year}`,
            `${this.formatNum(inv.total_amount)} MAD`
          );
        }
      } else if (recordId) {
        const idx = this.invoices.findIndex(i => Number(i.id) === recordId);
        if (idx !== -1) this.invoices.splice(idx, 1);
      }
    },
    mapInvoice(inv) {
      return { ...inv, _period: this.monthName(inv.month) + ' ' + inv.year, _warehouse: inv.warehouse?.name || '-' };
    },
    // Data
    async fetchWarehouses() {
      try {
        const r = await axios.get('/api/warehouses');
        this.warehouses = r.data.warehouses || [];
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
    },
    async fetchInvoices(force = false) {
      if (!this.selectedWarehouses.length) {
        this.invoices = [];
        this._loadedFilterKey = '';
        return;
      }
      const filterKey = `${[...this.selectedWarehouses].sort((a, b) => Number(a) - Number(b)).join(',')}@${this.selectedYear}`;
      if (!force && this._hasLoaded && this._loadedFilterKey === filterKey && !hasMissedWsSince(this._lastWsSeq)) {
        return;
      }
      this.loading = true;
      try {
        const r = await axios.get('/api/storage-invoices', {
          params: { warehouse_ids: this.selectedWarehouses.join(','), year: this.selectedYear },
        });
        this.invoices = (r.data.storage_invoices || []).map(i => this.mapInvoice(i));
        this._loadedFilterKey = filterKey;
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    async previewInvoice() {
      this.previewing = true; this.previewData = null;
      try {
        const params = { warehouse_id: this.selectedWarehouses[0], year: this.selectedYear, month: this.selectedMonth };
        if (this.tvaOverridden) params.tva_rate = this.effectiveTvaRate;
        const r = await axios.get('/api/storage-invoices/preview', { params });
        this.previewData = r.data.preview;
      }
      catch (e) { this.main.add_snackbar({ show: true, message: this.$t(e.response?.data?.error || 'error_occurred'), color: 'error' }); }
      this.previewing = false;
    },
    async generateInvoice() {
      this.generating = true;
      try {
        const payload = { warehouse_id: this.selectedWarehouses[0], year: this.selectedYear, month: this.selectedMonth };
        if (this.tvaOverridden) payload.tva_rate = this.effectiveTvaRate;
        const r = await axios.post('/api/storage-invoices/generate', payload);
        const inv = r.data.storage_invoice;
        this.previewData = null;
        if (inv && inv.id) {
          if (this._matchesCurrentScope(inv)) {
            const mapped = this.mapInvoice(inv);
            const idx = this.invoices.findIndex(x => Number(x.id) === Number(inv.id));
            if (idx !== -1) this.invoices.splice(idx, 1, mapped);
            else this.invoices.unshift(mapped);
          }
          mitt.emit('model-changed', {
            model: 'StorageInvoice',
            action: 'created',
            record_id: Number(inv.id),
            record_data: inv,
            _local: true,
          });
        }
        const tvaRate = Number(inv.tva_rate || 0);
        this.showSnackbar(
          false,
          this.$t('invoice_generated_success'),
          inv.warehouse?.name,
          `${this.monthName(inv.month)} ${inv.year}`,
          `${this.formatNum(inv.total_amount)} MAD`,
          {
            totalHt: `${this.formatNum(this.invTotalHt(inv))} MAD`,
            tvaRate,
            tvaAmount: `${this.formatNum(inv.tva_amount || 0)} MAD`,
            totalTtc: `${this.formatNum(inv.total_amount)} MAD`,
          }
        );
      } catch (e) {
        const ek = e.response?.data?.error;
        this.showSnackbar(true, ek === 'invoice_already_exists' ? this.$t('invoice_already_exists') : ek === 'warehouse_no_sejour' ? this.$t('warehouse_no_sejour_error') : this.$t('error_occurred'), '', '', '');
      }
      this.generating = false;
    },
    confirmDelete(item) { this.deleteTarget = item; this.deleteDialog = true; },
    async executeDelete() {
      if (!this.deleteTarget) return;
      this.deleting = true;
      const target = { ...this.deleteTarget };
      const targetId = Number(target.id);
      try {
        await axios.delete(`/api/storage-invoices/${targetId}`);
        this.deleteDialog = false;
        this.invoices = this.invoices.filter(i => Number(i.id) !== targetId);
        this.selectedIds = this.selectedIds.filter(id => Number(id) !== targetId);
        mitt.emit('model-changed', {
          model: 'StorageInvoice',
          action: 'deleted',
          record_id: targetId,
          _local: true,
        });
        this.showSnackbar(false, this.$t('invoice_deleted_success'), target._warehouse, `${this.monthName(target.month)} ${target.year}`, '');
      }
      catch (e) { this.main.add_snackbar({ show: true, message: this.$t('error_occurred'), color: 'error' }); }
      this.deleting = false; this.deleteTarget = null;
    },
    async loadPrintInvoice(item) {
      try {
        const r = await axios.get(`/api/storage-invoices/${item.id}`);
        this.printInvoice = r.data.storage_invoice;
        this.printInvoices = [r.data.storage_invoice];
        axios.post(`/api/storage-invoices/${item.id}/increment-print-counter`).catch(() => {});
      } catch (e) { console.error(e); }
    },
    async loadPrintMultiple() {
      this.loadingBatchPrint = true;
      try {
        const results = await Promise.all(this.selectedIds.map(id => axios.get(`/api/storage-invoices/${id}`)));
        this.printInvoices = results.map(r => r.data.storage_invoice);
        this.printInvoice = this.printInvoices[0];
        this.selectedIds.forEach(id => axios.post(`/api/storage-invoices/${id}/increment-print-counter`).catch(() => {}));
      } catch (e) { console.error(e); }
      this.loadingBatchPrint = false;
    },
    toggleSelect(id) {
      const i = this.selectedIds.indexOf(id);
      if (i === -1) this.selectedIds.push(id); else this.selectedIds.splice(i, 1);
    },
    toggleSelectAll(val) {
      if (val) { const ids = this.colFilteredItems.map(i => i.id); this.selectedIds = [...new Set([...this.selectedIds, ...ids])]; }
      else { const ids = new Set(this.colFilteredItems.map(i => i.id)); this.selectedIds = this.selectedIds.filter(id => !ids.has(id)); }
    },
    // Filter/Sort/Pin (same as ListCharge + off-thread Web Worker)
    _buildInvoiceWorkerPayload() {
      const filterCols = (this.allHeaders || []).filter(h => h.key !== 'actions');
      const filterKeys = filterCols.map(h => h.key);
      const numKeys = [
        'total_stock_in_kg',
        'total_stock_out_kg',
        'manipulation_in_amount',
        'manipulation_out_amount',
        'sejour_amount',
        'total_amount',
        'total_ht',
        'tva_amount',
      ];
      const numericColSet = new Set([
        'total_stock_in_kg',
        'total_stock_out_kg',
        'manipulation_in_amount',
        'manipulation_out_amount',
        'sejour_amount',
        'total_amount',
      ]);
      const raw = Array.isArray(this.invoices) ? this.invoices : [];
      const rows = raw.map((inv, idx) => {
        const f = {};
        for (let i = 0; i < filterKeys.length; i++) {
          const k = filterKeys[i];
          f[k] = this.cellText(k, inv);
        }
        const n = {
          total_stock_in_kg: Number(inv.total_stock_in_kg || 0) || 0,
          total_stock_out_kg: Number(inv.total_stock_out_kg || 0) || 0,
          manipulation_in_amount: Number(inv.manipulation_in_amount || 0) || 0,
          manipulation_out_amount: Number(inv.manipulation_out_amount || 0) || 0,
          sejour_amount: Number(inv.sejour_amount || 0) || 0,
          total_amount: Number(inv.total_amount || 0) || 0,
          total_ht: this.invTotalHt(inv),
          tva_amount: Number(inv.tva_amount || 0) || 0,
        };
        return { __idx: idx, f, n };
      });

      const plainFilters = {};
      Object.entries(this.colFilters || {}).forEach(([k, vals]) => {
        if (Array.isArray(vals) && vals.length > 0) {
          plainFilters[k] = vals.map(v => String(v));
        }
      });

      const plainSorts = (this.colSorts || []).map(s => ({
        key: String(s.key),
        dir: s.dir === 'desc' ? 'desc' : 'asc',
        numeric: numericColSet.has(s.key),
      }));

      return {
        rows,
        filterKeys,
        searchKeys: filterKeys,
        numKeys,
        searchQuery: '',
        colFilters: plainFilters,
        colSorts: plainSorts,
      };
    },
    _applyWorkerResult(res, rawInvoices) {
      if (!res) return;
      const indices = Array.isArray(res.indices) ? res.indices : [];
      const next = new Array(indices.length);
      for (let i = 0; i < indices.length; i++) {
        next[i] = rawInvoices[indices[i]];
      }
      this.workerFilteredInvoices = next.filter(Boolean);
      this.workerFilterOptions = res.optionsByCol || {};
      this.workerFilterCounts = res.countsByCol || {};
      this.workerTotals = res.totals || {};
      this._workerApplied = true;
    },
    async recomputeTableWorker() {
      const seq = ++this._workerRunSeq;
      const rawInvoices = Array.isArray(this.invoices) ? [...this.invoices] : [];
      const payload = this._buildInvoiceWorkerPayload();
      if (!this._workerApplied) {
        // Synchronous initial fallback for zero flash before worker completes
        this._applyWorkerResult(workerTablePipeline(payload), rawInvoices);
      }
      this.isWorkerBusy = true;
      try {
        const res = await runOneShotTableWorker(payload);
        if (seq !== this._workerRunSeq) return;
        this._applyWorkerResult(res, rawInvoices);
      } catch (e) {
        if (seq !== this._workerRunSeq) return;
        this._applyWorkerResult(workerTablePipeline(payload), rawInvoices);
      } finally {
        if (seq === this._workerRunSeq) {
          this.isWorkerBusy = false;
        }
      }
    },
    cellText(key, item) {
      if (key === '_period') return item._period;
      if (key === '_warehouse') return item._warehouse;
      if (key === 'status') return this.$t(item.status);
      const v = item[key]; return v == null ? '-' : String(v);
    },
    filterOpts(key) {
      if (this._workerApplied) {
        return this.workerFilterOptions[key] || [];
      }
      const s = new Set();
      (this.invoices || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') s.add(v);
      });
      return [...s].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
    },
    filterCounts(key) {
      if (this._workerApplied) {
        return this.workerFilterCounts[key] || {};
      }
      const counts = {};
      (this.invoices || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') counts[v] = (counts[v] || 0) + 1;
      });
      return counts;
    },
    toggleSort(key, event) {
      const isMulti = Boolean(event && (event.shiftKey || event.ctrlKey || event.metaKey));
      const current = Array.isArray(this.colSorts) ? this.colSorts : [];
      const i = current.findIndex(s => s.key === key);
      if (i === -1) {
        if (isMulti) this.colSorts = [...current, { key, dir: 'asc' }];
        else this.colSorts = [{ key, dir: 'asc' }];
      } else if (current[i].dir === 'asc') {
        this.colSorts = current.map((s, idx) => (idx === i ? { ...s, dir: 'desc' } : s));
      } else {
        this.colSorts = current.filter((_, idx) => idx !== i);
      }
    },
    clearColFilter(key) {
      const next = { ...(this.colFilters || {}) };
      delete next[key];
      this.colFilters = next;
    },
    clearAllColFilters() {
      this.colFilters = {};
    },
    removeColSort(key) {
      this.colSorts = (this.colSorts || []).filter(s => s.key !== key);
    },
    clearColSorts() {
      this.colSorts = [];
    },
    getHeaderTitle(key) {
      const found = (this.allHeaders || []).find(h => h.key === key);
      return found ? found.title : key;
    },
    sortDir(key) { const s = this.colSorts.find(x => x.key === key); return s ? s.dir : null; },
    sortIdx(key) { return this.colSorts.findIndex(x => x.key === key) + 1; },
    sortItems(items) {
      if (!this.colSorts.length) return items;
      return [...items].sort((a, b) => { for (const { key, dir } of this.colSorts) { let va = a[key], vb = b[key]; if (va == null) va = ''; if (vb == null) vb = ''; const n = typeof va === 'number' && typeof vb === 'number'; if (n) { if (va !== vb) return dir === 'asc' ? va - vb : vb - va; } else { const c = String(va).localeCompare(String(vb)); if (c) return dir === 'asc' ? c : -c; } } return 0; });
    },
    togglePin(k) { const cur = this.pinState[k]; if (!cur) this.pinState[k] = 'left'; else if (cur === 'left') this.pinState[k] = 'right'; else delete this.pinState[k]; this.pinState = { ...this.pinState }; },
    isPinned(k) { return !!this.pinState[k]; },
    pinSide(k) { return this.pinState[k] || null; },
    getPinLeft(key) { let o = 0; for (const h of this.headers) { if (h.key === key) break; if (this.pinState[h.key] === 'left') o += (this.colWidths[h.key] || 120); } return o; },
    getPinRight(key) { let o = 0; const rev = [...this.headers].reverse(); for (const h of rev) { if (h.key === key) break; if (this.pinState[h.key] === 'right') o += (this.colWidths[h.key] || 120); } return o; },
    colPinStyle(key, z) { const side = this.pinSide(key); if (!side) return {}; const bg = this.main?.is_dark ? '#1c1f28' : '#F5F5F5'; if (side === 'left') return { position: 'sticky', left: this.getPinLeft(key) + 'px', zIndex: z, background: bg }; return { position: 'sticky', right: this.getPinRight(key) + 'px', zIndex: z, background: bg }; },
    measureColWidths() { this.$nextTick(() => { const ths = this.$refs.tableWrap?.querySelectorAll('thead th'); if (!ths) return; const w = {}; ths.forEach((th, i) => { const key = this.headers[i]?.key; if (key) w[key] = th.offsetWidth; }); this.colWidths = w; }); },
    // Drag columns
    onDragStart(key) { this.dragCol = key; },
    onDragOver(key, e) { e.preventDefault(); this.dragOverCol = key; },
    onDragEnd() {
      if (this.dragCol && this.dragOverCol && this.dragCol !== this.dragOverCol) {
        const order = [...this.columnOrder]; const fi = order.indexOf(this.dragCol); const ti = order.indexOf(this.dragOverCol);
        if (fi > -1 && ti > -1) { order.splice(fi, 1); order.splice(ti, 0, this.dragCol); this.columnOrder = order; }
      }
      this.dragCol = null; this.dragOverCol = null;
    },
    // Export
    exportExcel() {
      const data = this.colFilteredItems.map(c => { const row = {}; this.headers.filter(h => h.key !== 'actions').forEach(h => { row[h.title] = this.cellText(h.key, c); }); return row; });
      const ws = XLSX.utils.json_to_sheet(data); const wb = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(wb, ws, 'StorageInvoices'); XLSX.writeFile(wb, `storage_invoices_${new Date().toISOString().slice(0, 10)}.xlsx`);
    },
    showSnackbar(isError, title, warehouse, period, total, fiscal = {}) {
      clearInterval(this.snackbarTimer);
      this.summarySnackbar = {
        show: true,
        isError,
        title,
        warehouse,
        period,
        total,
        totalHt: fiscal.totalHt || '',
        tvaRate: Number(fiscal.tvaRate || 0),
        tvaAmount: fiscal.tvaAmount || '',
        totalTtc: fiscal.totalTtc || total || '',
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => { this.snackbarProgress -= 1.25; if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer); }, 100);
    },
    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.showSnackbar(false, this.$t('copy_reference'), this.$t('copy_success'), '', '');
        }).catch(() => {
          this.showSnackbar(false, this.$t('copy_reference'), String(text), '', '');
        });
      }
    },
    getStorageInvoiceMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions (Top horizontal card in FileContextMenu)
      const commonItems = [
        {
          title: this.$t('print_document'),
          icon: 'mdi-printer',
          color: '#a21ee5',
          action: () => this.loadPrintInvoice(item)
        }
      ];

      if (typeof this.exportTableToExcel === 'function') {
        commonItems.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`storage_invoice_${item.invoice_number || item.id}`, [item])
        });
      }

      if (item.invoice_number) {
        commonItems.push({
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(item.invoice_number)
        });
      }

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Danger Zone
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
  watch: {
    headers() { this.measureColWidths(); },
    pinState: { handler() { this.measureColWidths(); }, deep: true },
    invoices: {
      handler() {
        this._workerApplied = false;
        this.recomputeTableWorker();
      },
      deep: true,
    },
    colFilters: {
      handler() {
        this.recomputeTableWorker();
      },
      deep: true,
    },
    colSorts: {
      handler() {
        this.recomputeTableWorker();
      },
      deep: true,
    },
    '$i18n.locale'() {
      this.invoices = (this.invoices || []).map(i => this.mapInvoice(i));
    },
    'csStore.defaultTvaRate'(newRate) {
      if (!this.tvaOverridden) {
        this.tvaRateInput = Number(newRate || 0);
        if (this.previewData && this.selectedWarehouses.length) {
          this.previewInvoice();
        }
      }
    },
  },
  updated() { this.measureColWidths(); },
};
