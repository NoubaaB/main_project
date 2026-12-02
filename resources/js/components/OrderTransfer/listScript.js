import axios from 'axios';
import { gqlGetOrderTransfers } from '@/services/appGraphql.js';
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import * as XLSX from 'xlsx';
import { numberToFrenchWords } from '@/utils/numberToFrenchWords';
import tableConfigMixin from '@/utils/tableConfigMixin.js';
import virtualTableMixin from '@/utils/virtualTableMixin.js';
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

export default {
  name: 'OrderTransferList',
  mixins: [tableConfigMixin, virtualTableMixin],
  emits: ['edit'],
  data() {
    const n = new Date();
    const sm = new Date(n.getFullYear(), n.getMonth(), 1);
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      transfers: [],
      loading: false,
      dateRange: [sm, n],
      datePreset: 'this_month',
      searchQuery: '',
      colFilters: {},
      colSorts: [],
      pinState: {},
      filterMenus: {},
      columnOrder: null,
      dragCol: null,
      dragOverCol: null,
      colWidths: {},
      selectedIds: [],
      chartMode: 'monthly',
      deleteDialog: false,
      deleting: false,
      deleteId: null,
      deleteBulk: false,
      printTransfers: [],
      loadingBatchPrint: false,
      companySettings: {},
      summarySnackbar: { show: false, title: '', isError: false, number: '', amount: '', beneficiaries: '' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    today() { return new Date().toISOString().slice(0, 10); },
    tableModuleKey() { return 'order_transfers'; },
    moduleColor() { return '#00897B'; },
    datePickerColor() { return 'teal'; },
    datePresetOptions() { return getDatePresetOptions(this.$t); },
    selectedSet() { return new Set(this.selectedIds); },
    logoUrl() {
      if (this.companySettings.logo_invoice_url) return this.companySettings.logo_invoice_url;
      return new URL('/storage/images/logo_login.png', window.location.origin).href;
    },
    dateRangeVC: {
      get() { return { start: this.dateRange[0], end: this.dateRange[1] || this.dateRange[0] }; },
      set(v) { if (v && v.start && v.end) this.dateRange = [v.start, v.end]; },
    },
    allHeaders() {
      return [
        { title: this.$t('transfer_number'), key: 'transfer_number', align: 'center' },
        { title: this.$t('date'), key: 'date', align: 'center' },
        { title: this.$t('amount'), key: 'amount', align: 'center' },
        { title: this.$t('currency'), key: 'currency', align: 'center' },
        { title: this.$t('beneficiaries'), key: '_beneficiaries', align: 'center' },
        { title: this.$t('motif'), key: 'motif', align: 'center' },
        { title: this.$t('created_by'), key: '_created_by', align: 'center' },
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
    colFilteredItems() {
      let items = this.transfers;
      if (this.searchQuery && this.searchQuery.trim()) {
        const q = this.searchQuery.trim().toLowerCase();
        items = items.filter(it => {
          return (it.transfer_number || '').toLowerCase().includes(q)
            || (it._beneficiaries || '').toLowerCase().includes(q)
            || (it.motif || '').toLowerCase().includes(q)
            || (it.currency || '').toLowerCase().includes(q)
            || (it._created_by || '').toLowerCase().includes(q)
            || String(it.amount || '').includes(q);
        });
      }
      Object.entries(this.colFilters).forEach(([k, vals]) => {
        if (!vals || !vals.length) return;
        items = items.filter(it => vals.includes(this.cellText(k, it)));
      });
      return this.sortItems(items);
    },
    allSelected() { return this.colFilteredItems.length > 0 && this.colFilteredItems.every(i => this.selectedIds.includes(i.id)); },
    someSelected() { return this.colFilteredItems.some(i => this.selectedIds.includes(i.id)); },
    selectAll: {
      get() { return this.allSelected; },
      set(val) { this.toggleSelectAll(val); },
    },
    totalAmount() { return this.colFilteredItems.reduce((s, t) => s + Number(t.amount || 0), 0); },
    totalMAD() { return this.colFilteredItems.filter(t => t.currency === 'MAD').reduce((s, t) => s + Number(t.amount || 0), 0); },
    totalEUR() { return this.colFilteredItems.filter(t => t.currency === 'EUR').reduce((s, t) => s + Number(t.amount || 0), 0); },
    totalUSD() { return this.colFilteredItems.filter(t => t.currency === 'USD').reduce((s, t) => s + Number(t.amount || 0), 0); },
    currencyStats() {
      const map = {};
      this.colFilteredItems.forEach(t => {
        if (!map[t.currency]) map[t.currency] = { name: t.currency, count: 0, total: 0 };
        map[t.currency].count++;
        map[t.currency].total += Number(t.amount || 0);
      });
      return Object.values(map);
    },
    chartSeries() {
      const buckets = {};
      this.colFilteredItems.forEach(t => {
        const d = new Date(t.date);
        let key;
        if (this.chartMode === 'monthly') key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
        else key = String(d.getFullYear());
        if (!buckets[key]) buckets[key] = { mad: 0, eur: 0, usd: 0 };
        if (t.currency === 'MAD') buckets[key].mad += Number(t.amount || 0);
        else if (t.currency === 'EUR') buckets[key].eur += Number(t.amount || 0);
        else buckets[key].usd += Number(t.amount || 0);
      });
      const sorted = Object.keys(buckets).sort();
      return [
        { name: 'MAD', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].mad * 100) / 100 })) },
        { name: 'EUR', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].eur * 100) / 100 })) },
        { name: 'USD', data: sorted.map(k => ({ x: k, y: Math.round(buckets[k].usd * 100) / 100 })) },
      ];
    },
    chartOptions() {
      return {
        chart: { type: 'bar', height: 260, stacked: true, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent' },
        plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
        colors: ['#00897B', '#1565C0', '#F57C00'],
        xaxis: { type: 'category', labels: { style: { fontSize: '10px', fontWeight: 600 } } },
        yaxis: { labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } },
        tooltip: { shared: true, intersect: false, y: { formatter: v => this.main.formatDisplayNumber(v) } },
        grid: { borderColor: 'rgba(0,0,0,.06)', strokeDashArray: 4 },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: this.main.is_dark ? 'dark' : 'light' },
      };
    },
    printCfg() { return { id: 'ot-print-area', popTitle: 'Order Transfer' }; },
  },
  mounted() {
    this._isActive = true;
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    this.fetchTransfers(true);
    this.fetchCompanySettings();
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchTransfers(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onMC);
    clearInterval(this.snackbarTimer);
  },
  methods: {
    numberToFrenchWords,
    formatNum(v) { return this.main.formatDisplayNumber(v); },
    currencySymbol(c) { return c === 'EUR' ? '€' : c === 'USD' ? '$' : 'DH'; },
    async _onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isLocal } = extractWsPayload(d);
      if (model !== 'OrderTransfer') return;

      const res = patchDateScopedList(this.transfers, d, {
        dateRange: this.dateRange,
        mapFn: t => this.mapTransfer(t),
      });

      let latestRecord = res.record || recordData || null;
      if (res.needsFullRefresh) {
        await this.fetchTransfers(true);
      } else if (res.needsSingleFetchId) {
        try {
          const fetched = await fetchSingleRecordCoalesced(`/api/order-transfers/${res.needsSingleFetchId}`);
          const ot = fetched?.order_transfer;
          if (ot && ot.id) {
            latestRecord = ot;
            const idx = this.transfers.findIndex(x => Number(x.id) === Number(ot.id));
            if (isDateInRange(ot.date, this.dateRange)) {
              const mapped = this.mapTransfer(ot);
              if (idx !== -1) this.transfers.splice(idx, 1, mapped);
              else this.transfers.unshift(mapped);
            } else if (idx !== -1) {
              this.transfers.splice(idx, 1);
            }
          }
        } catch (e) { /* keep wire row */ }
      }

      this._lastWsSeq = getWsReconnectSeq();
      if (!isLocal && this._isActive && (res.changed || res.needsSingleFetchId)) {
        const benNames = (latestRecord?.beneficiary_names || []).map(b => b.name).join(', ');
        const title = action === 'deleted'
          ? this.$t('order_transfer_deleted')
          : action === 'created'
            ? this.$t('order_transfer_created')
            : this.$t('order_transfer_updated');
        this.showSnackbar(
          false,
          title,
          latestRecord?.transfer_number || `#${recordId}`,
          latestRecord?.amount ? `${this.formatNum(latestRecord.amount)} ${latestRecord.currency || 'MAD'}` : '',
          benNames
        );
      }
    },
    mapTransfer(t) {
      return {
        ...t,
        _beneficiaries: (t.beneficiary_names || []).map(b => b.name).join(', ') || '-',
        _created_by: t.created_by_user ? t.created_by_user.name : (t.created_by?.name || '-'),
      };
    },
    onDatePresetChange(preset) {
      if (!preset) return;
      const range = getDatePresetRange(preset);
      if (range && range.length === 2) {
        this.dateRange = [range[0], range[1]];
        this.fetchTransfers(true);
      }
    },
    onDateRangeChange(val) {
      if (val && val.start && val.end) {
        this.dateRange = [val.start, val.end];
      }
      this.datePreset = detectMatchingPreset(this.dateRange[0], this.dateRange[1]);
      this.fetchTransfers(true);
    },
    onColFilterChange() {
      this.resetTableScroll?.();
    },
    async fetchTransfers(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) {
        return;
      }
      this.loading = true;
      try {
        const ds = this.fmtDate(this.dateRange[0]), de = this.fmtDate(this.dateRange[1] || this.dateRange[0]);
        let items = [];
        try {
          items = await gqlGetOrderTransfers({ date_start: ds, date_end: de });
        } catch (gqlErr) {
          console.warn('[OrderTransferList] GraphQL fetch failed, falling back to REST:', gqlErr);
          const r = await axios.get('/api/order-transfers', { params: { date_start: ds, date_end: de } });
          items = r.data.order_transfers || [];
        }
        this.transfers = (items || []).map(t => this.mapTransfer(t));
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loading = false;
    },
    async fetchCompanySettings() {
      try { const r = await axios.get('/api/company-settings'); this.companySettings = r.data.settings || {}; } catch (e) { console.error(e); }
    },
    fmtDate(d) {
      return normalizeYmd(d);
    },
    formatDateFrench(dateStr) {
      const months = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
      const d = new Date(dateStr);
      return `${d.getDate()} ${months[d.getMonth()+1]} ${d.getFullYear()}`;
    },
    cellText(key, item) {
      if (!item) return '-';
      if (key === 'date') return this.main.formateDate(item.date);
      if (key === 'amount') return this.main.formatDisplayNumber(item.amount);
      const v = item[key]; return v == null ? '-' : String(v);
    },
    filterOpts(key) {
      const s = new Set();
      (this.transfers || []).forEach(i => {
        const v = this.cellText(key, i);
        if (v && v !== '-') s.add(v);
      });
      return [...s].sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
    },
    filterCounts(key) {
      const counts = {};
      (this.transfers || []).forEach(i => {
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
    togglePin(k) {
      const cur = this.pinState[k];
      if (!cur) this.pinState[k] = 'left';
      else if (cur === 'left') this.pinState[k] = 'right';
      else delete this.pinState[k];
      this.pinState = { ...this.pinState };
    },
    isPinned(k) { return !this.pinState[k]; },
    pinSide(k) { return this.pinState[k] || null; },
    toggleItemSelect(id) {
      this.toggleSelect(id);
    },
    toggleSelect(id) {
      const i = this.selectedIds.indexOf(id);
      if (i === -1) this.selectedIds.push(id);
      else this.selectedIds.splice(i, 1);
    },
    toggleSelectAll(val) {
      if (val) {
        const ids = this.colFilteredItems.map(i => i.id);
        this.selectedIds = [...new Set([...this.selectedIds, ...ids])];
      } else {
        const ids = new Set(this.colFilteredItems.map(i => i.id));
        this.selectedIds = this.selectedIds.filter(id => !ids.has(id));
      }
    },
    onDragStart(key) { this.dragCol = key; },
    onDragOver(key, e) { e.preventDefault(); this.dragOverCol = key; },
    onDragEnd() {
      if (this.dragCol && this.dragOverCol && this.dragCol !== this.dragOverCol) {
        const order = [...this.columnOrder];
        const fi = order.indexOf(this.dragCol);
        const ti = order.indexOf(this.dragOverCol);
        if (fi > -1 && ti > -1) {
          order.splice(fi, 1);
          order.splice(ti, 0, this.dragCol);
          this.columnOrder = order;
        }
      }
      this.dragCol = null;
      this.dragOverCol = null;
    },
    confirmDelete(id) { this.deleteId = id; this.deleteBulk = false; this.deleteDialog = true; },
    confirmBulkDelete() { this.deleteBulk = true; this.deleteDialog = true; },
    async execDelete() {
      this.deleting = true;
      try {
        const ids = (this.deleteBulk ? [...this.selectedIds] : [this.deleteId]).map(Number).filter(Boolean);
        await axios.delete('/api/order-transfers', { data: { ids } });
        const idSet = new Set(ids);
        this.transfers = this.transfers.filter(t => !idSet.has(Number(t.id)));
        this.showSnackbar(false, this.$t('order_transfer_deleted'), `${ids.length} ${this.$t('records')}`, '', '');
        this.selectedIds = [];
        this.deleteDialog = false;
        ids.forEach(id => {
          mitt.emit('model-changed', {
            model: 'OrderTransfer',
            action: 'deleted',
            record_id: id,
            _local: true,
          });
        });
      } catch (e) { console.error(e); }
      this.deleting = false;
    },
    editTransfer(item) { this.$emit('edit', item); },
    async loadPrintSingle(item) {
      try {
        const r = await axios.get(`/api/order-transfers/${item.id}`);
        this.printTransfers = [this.mapTransfer(r.data.order_transfer)];
      } catch (e) { console.error(e); }
    },
    async loadPrintMultiple() {
      this.loadingBatchPrint = true;
      try {
        const results = await Promise.all(this.selectedIds.map(id => axios.get(`/api/order-transfers/${id}`)));
        this.printTransfers = results.map(r => this.mapTransfer(r.data.order_transfer));
      } catch (e) { console.error(e); }
      this.loadingBatchPrint = false;
    },
    showSnackbar(isError, title, number, amount, beneficiaries) {
      clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, number, amount, beneficiaries };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 1.25;
        if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer);
      }, 100);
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
    getOrderTransferMenuSections(item) {
      if (!item) return [];
      const sections = [];

      // 1. Common Actions (Top horizontal card in FileContextMenu)
      const commonItems = [];
      if (this.auth.hasPermission('order_transfers.edit')) {
        commonItems.push({
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: '#00897B',
          action: () => this.editTransfer(item)
        });
      }

      if (typeof this.exportTableToExcel === 'function') {
        commonItems.push({
          title: this.$t('export'),
          icon: 'mdi-download-outline',
          color: 'blue-grey',
          action: () => this.exportTableToExcel(`order_transfer_${item.transfer_number || item.id}`, [item])
        });
      }

      commonItems.push({
        title: this.$t('print_document'),
        icon: 'mdi-printer',
        color: 'blue-grey',
        action: () => this.loadPrintSingle(item)
      });

      if (item.transfer_number) {
        commonItems.push({
          title: this.$t('copy_reference'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(item.transfer_number)
        });
      }

      sections.push({
        key: 'common',
        subheader: this.$t('common_actions'),
        items: commonItems
      });

      // 2. Danger Zone
      if (this.auth.hasPermission('order_transfers.delete')) {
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
              action: () => this.confirmDelete(item.id)
            }
          ]
        });
      }

      return sections;
    },
  },
};
