import { useMain } from '@/stores/Main';
import { useSupplierPayment } from '@/stores/SupplierPayment';
import { useSupplier } from '@/stores/Supplier';
import { useBankName } from '@/stores/BankName';
import { useCompanySettings } from '@/stores/CompanySettings';
import mitt from '@/plugins/mitt.js';
import axios from 'axios';
import { gqlGetSupplierInvoices } from '@/services/appGraphql.js';
import * as XLSX from 'xlsx';
import {
  normalizeYmd,
  extractWsPayload,
  patchDateScopedList,
  patchUnscopedList,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';

const supplierSettlementTabMixin = createSegmentedTabMixin({
  routeNames: 'supplier_settlement',
  prop: 'activeTab',
  defaultTab: 'balance',
  toQuery: (val) => (val === 'analytics' ? 'analytics' : null),
  fromQuery: (q) => (q === 'analytics' ? 'analytics' : 'balance'),
});

export default {
  name: 'SupplierSettlement',
  mixins: [supplierSettlementTabMixin],
  data() {
    return {
      _isActive: true,
      _skipInitialActivated: false,
      _hasLoaded: false,
      _loadedYear: null,
      _loadedInvoicesYear: null,
      _yearInvoicesCache: {},
      _yearInvoicesInFlight: {},
      _yearInvoicesReqSeq: {},
      _yearInvoicesError: null,
      _loadYearInFlight: null,
      _loadYearInFlightYear: null,
      _lastWsSeq: 0,
      currentYear: new Date().getFullYear(),
      yearInvoices: [],
      yearInvoicesLoading: false,
      supplierInvoices: [],
      // Add payment form
      payForm: {
        date: null,
        supplier_id: null,
        supplier_invoice_id: null,
        payment_type: 'cash',
        amount: null,
        reference: '',
        bank_name: '',
        due_date: null,
        notes: '',
      },
      payValid: true,
      bankNameSearch: '',
      editId: null,
      showPayForm: false,
      saving: false,
      // Selection states for invoices and payments
      selected: [],
      selectedPayments: [],
      selectedInvoices: [],
      deleteDialog: false, deleting: false, deleteBulk: false, deleteId: null,
      // Close year
      closeYearDialog: false, closingYear: false,
      reopenDialog: false, reopening: false,
      // Tab
      activeTab: 'balance',
      // Supplier filter for balance grid
      selectedSupplierIds: [],
      // Expanded months
      expandedMonths: {},
      // Print Customizer State
      printOptionsDialog: false,
      printOptions: {
        preset: 'active',
        monthMode: 'active',
        selectedMonths: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
        includeHeader: true,
        includeKpis: true,
        includeInvoices: true,
        includePayments: true,
        includeYearSummary: true,
        includeAnalytics: true,
        includeSignatures: true,
        compactMode: false,
        notes: '',
      },
      // Rich Analytics State
      analyticsPeriod: 'year', // 'year' | 'q1' | 'q2' | 'q3' | 'q4' | 'active'
      analyticsChartType: 'flow', // 'flow' | 'cumulative' | 'rate'
      // Legacy print state
      printReady: false,
      printLoading: false,
      // Rule 5: Summary Snackbar with Countdown Progress Bar
      summarySnackbar: {
        show: false,
        title: '',
        detail: '',
        color: 'success',
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain() },
    store() { return useSupplierPayment() },
    supplierStore() { return useSupplier() },
    suppliers() { return this.supplierStore.list || [] },
    supplierItems() {
      return this.suppliers.map(s => ({ title: s.name, value: s.id }));
    },
    bankNameStore() { return useBankName(); },
    companySettings() { return useCompanySettings(); },
    logoUrl() {
      const cs = useCompanySettings();
      if (cs.settings.logo_invoice_url) return cs.settings.logo_invoice_url;
      return new URL('/storage/images/logo_login.png', window.location.origin).href;
    },
    bankNameItems() {
      return this.bankNameStore.list.map(b => ({ title: b.name, value: b.name }));
    },
    yearOptions() {
      const y = new Date().getFullYear();
      const years = [];
      for (let i = y; i >= y - 10; i--) years.push(i);
      return years;
    },
    paymentTypes() {
      return [
        { title: this.$t('cash'), value: 'cash' },
        { title: this.$t('check'), value: 'check' },
        { title: this.$t('bank_transfer'), value: 'bank_transfer' },
        { title: this.$t('bill_of_exchange'), value: 'bill_of_exchange' },
        { title: this.$t('offset'), value: 'offset' },
      ];
    },
    months() {
      return Array.from({ length: 12 }, (_, i) => ({
        num: i + 1,
        label: new Date(this.currentYear, i, 1).toLocaleString(this.main.lang?.short || 'fr', { month: 'long' }),
        short: new Date(this.currentYear, i, 1).toLocaleString(this.main.lang?.short || 'fr', { month: 'short' }),
      }));
    },
    isClosed() {
      return this.store.currentClosing?.is_closed === true;
    },
    currentMonth() {
      const now = new Date();
      return { year: now.getFullYear(), month: now.getMonth() + 1 };
    },
    minPayDate() {
      return new Date(this.currentYear, 0, 1);
    },
    maxPayDate() {
      const now = new Date();
      const yearEnd = new Date(this.currentYear, 11, 31);
      if (this.currentYear > now.getFullYear()) return yearEnd;
      return yearEnd < now ? yearEnd : now;
    },
    payDateModel: {
      get() {
        const ymd = normalizeYmd(this.payForm.date);
        if (!ymd) return null;
        const d = new Date(ymd + 'T00:00:00');
        return isNaN(d) ? null : d;
      },
      set(val) {
        if (!val) { this.payForm.date = null; return; }
        const d = val instanceof Date ? val : new Date(val);
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        this.payForm.date = `${y}-${m}-${day}`;
      },
    },
    payDateInitialPage() {
      const ymd = normalizeYmd(this.payForm.date);
      if (ymd && ymd.length >= 7) {
        const year = Number(ymd.slice(0, 4));
        const month = Number(ymd.slice(5, 7));
        if (year >= 2000 && month >= 1 && month <= 12) {
          return { month, year };
        }
      }
      const now = new Date();
      return {
        month: Number(this.currentYear) === now.getFullYear() ? now.getMonth() + 1 : 12,
        year: Number(this.currentYear) || now.getFullYear(),
      };
    },
    // Print: label showing which suppliers are filtered
    printSupplierLabel() {
      if (!this.selectedSupplierIds.length) return '';
      return this.suppliers
        .filter(s => this.selectedSupplierIds.includes(s.id))
        .map(s => s.name)
        .join(', ');
    },
    // Print: only months that have data (invoices or payments)
    printMonths() {
      const now = new Date();
      const curYear = now.getFullYear();
      const curMonth = now.getMonth() + 1;
      return this.months.filter(m => {
        if (this.currentYear > curYear) return false;
        if (this.currentYear === curYear && m.num > curMonth) return false;
        const hasInv = this.invoicesByMonth[m.num] && this.invoicesByMonth[m.num].length > 0;
        const hasPay = this.paymentsByMonth[m.num] && this.paymentsByMonth[m.num].length > 0;
        return hasInv || hasPay;
      });
    },
    // Print: statistics for the footer
    printStats() {
      let invoiceCount = 0;
      let totalWeight = 0;
      let paymentCount = 0;
      const methodCounts = {};
      for (let m = 1; m <= 12; m++) {
        const invs = this.invoicesByMonth[m] || [];
        invoiceCount += invs.length;
        invs.forEach(inv => { totalWeight += Number(inv.total_weight || 0); });
        const pays = this.paymentsByMonth[m] || [];
        paymentCount += pays.length;
        pays.forEach(p => {
          const type = this.paymentTypeLabel(p.payment_type);
          methodCounts[type] = (methodCounts[type] || 0) + 1;
        });
      }
      const paymentMethodsSummary = Object.entries(methodCounts)
        .map(([type, count]) => `${type} (${count})`)
        .join(', ') || '-';
      return { invoiceCount, totalWeight, paymentCount, paymentMethodsSummary };
    },
    filteredInvoices() {
      if (!this.payForm.supplier_id) return [];
      return this.supplierInvoices;
    },
    supplierInvoiceOptions() {
      return (this.supplierInvoices || []).map(i => {
        const track = i.tracking_numbers?.length ? i.tracking_numbers.join(', ') : `#${i.id}`;
        const effTotal = this.getEffectiveInvoiceAmount(i);
        const rem = i.remaining_amount !== undefined && i.remaining_amount !== null ? Number(i.remaining_amount) : null;
        const statusLabel = i.settlement_status === 'settled'
          ? this.$t('settled')
          : i.settlement_status === 'partial'
            ? this.$t('partial')
            : '';
        const remPart = rem !== null && rem > 0 && rem < effTotal
          ? ` • ${this.$t('remaining_amount')}: ${this.main.formatDisplayNumber(rem)} ${this.main.currency}`
          : '';
        const statusPart = statusLabel ? ` [${statusLabel}]` : '';
        return {
          title: `${track} (${this.main.formatDisplayNumber(effTotal)} ${this.main.currency}${remPart})${statusPart}`,
          value: i.id,
        };
      });
    },
    selectedInvoiceSummary() {
      if (!this.payForm.supplier_invoice_id) return null;
      const id = Number(this.payForm.supplier_invoice_id);
      const inv = (this.supplierInvoices || []).find(i => Number(i.id) === id)
        || (this.yearInvoices || []).find(i => Number(i.id) === id);
      if (!inv) return null;
      const effectiveTotal = this.getEffectiveInvoiceAmount(inv);
      const paidAmount = Number(inv.paid_amount || 0);
      const remainingAmount = inv.remaining_amount !== undefined && inv.remaining_amount !== null
        ? Number(inv.remaining_amount)
        : Math.max(0, effectiveTotal - paidAmount);
      return {
        id: inv.id,
        tracking: inv.tracking_numbers?.join(', ') || `#${inv.id}`,
        effectiveTotal,
        paidAmount,
        remainingAmount,
        status: inv.settlement_status || null,
        dueDate: inv.effective_due_date || inv.due_date || null,
      };
    },
    selectedPartnerPlafondInfo() {
      const sid = Number(this.payForm.supplier_id || 0);
      if (!sid) return null;
      const summaryRow = (this.store.yearSummary || []).find(r => Number(r.supplier_id) === sid);
      const partner = (this.suppliers || []).find(s => Number(s.id) === sid);
      const enabled = Boolean(summaryRow?.enable_plafond ?? partner?.enable_plafond);
      const plafondAmount = Number(summaryRow?.plafond_amount ?? partner?.plafond_amount ?? 0);
      const blockOnPlafond = Boolean(summaryRow?.block_on_plafond ?? partner?.block_on_plafond);
      const plafondMode = summaryRow?.plafond_mode || partner?.plafond_mode || 'monthly';
      const currentBalance = Number(summaryRow?.balance || 0);
      const payAmt = Number(this.payForm.amount || 0);
      const projectedBalance = currentBalance - payAmt;
      return {
        name: summaryRow?.supplier_name || partner?.name || this.supplierName(sid),
        enabled,
        plafondAmount,
        blockOnPlafond,
        plafondMode,
        currentBalance,
        projectedBalance,
        exceeded: enabled && plafondAmount > 0 && currentBalance >= plafondAmount,
      };
    },
    filteredYearSummary() {
      const sel = this.selectedSupplierIds.map(Number);
      if (!sel.length) return this.store.yearSummary;
      return this.store.yearSummary.filter(r => sel.includes(Number(r.supplier_id)));
    },
    totalInvoices() {
      return this.filteredYearSummary.reduce((s, r) => s + Number(r.total_invoices || 0), 0);
    },
    totalPayments() {
      return this.filteredYearSummary.reduce((s, r) => s + Number(r.total_payments || 0), 0);
    },
    totalCarryForward() {
      return this.filteredYearSummary.reduce((s, r) => s + Number(r.carry_forward || 0), 0);
    },
    totalBalance() {
      return this.filteredYearSummary.reduce((s, r) => s + Number(r.balance || 0), 0);
    },
    // Extract supplier IDs from an invoice and group by month, filtered by selected suppliers
    // Partnerless invoices are excluded so Monthly Accordions & Analytics match Year Summary & Closing
    unassignedInvoicesMeta() {
      let count = 0;
      let total = 0;
      (this.yearInvoices || []).forEach(inv => {
        const m = this.getMonthFromYmd(inv.date, this.currentYear);
        if (m < 1 || m > 12) return;
        const invIds = this.getInvoiceSuppliers(inv).map(s => Number(s.id)).filter(Boolean);
        if (!invIds.length) {
          count += 1;
          total += this.getEffectiveInvoiceAmount(inv);
        }
      });
      return { count, total: Math.round(total * 100) / 100 };
    },
    invoicesByMonth() {
      const sel = this.selectedSupplierIds.map(Number);
      const grouped = {};
      for (let m = 1; m <= 12; m++) grouped[m] = [];
      (this.yearInvoices || []).forEach(inv => {
        const m = this.getMonthFromYmd(inv.date, this.currentYear);
        if (!grouped[m]) return;
        const invSuppliers = this.getInvoiceSuppliers(inv);
        const invIds = invSuppliers.map(s => Number(s.id)).filter(Boolean);
        if (!invIds.length) return;
        if (sel.length && !sel.some(id => invIds.includes(id))) return;
        const sName = inv.supplier?.name
          || invSuppliers.map(s => s.name).filter(Boolean).join(', ')
          || '-';
        grouped[m].push({
          ...inv,
          _supplierNames: sName,
          _trackingStr: (inv.tracking_numbers || []).join(', ') || `#${inv.id}`,
        });
      });
      return grouped;
    },
    // Group payments by month, filtered by selected suppliers
    paymentsByMonth() {
      const sel = this.selectedSupplierIds.map(Number);
      const grouped = {};
      for (let m = 1; m <= 12; m++) grouped[m] = [];
      (this.store.payments || []).forEach(p => {
        const m = this.getMonthFromYmd(p.date, this.currentYear);
        if (!grouped[m]) return;
        if (sel.length && !sel.includes(Number(p.supplier_id))) return;
        grouped[m].push({
          ...p,
          _supplierName: p.supplier?.name || this.supplierName(p.supplier_id),
          _trackingStr: p.supplier_invoice?.tracking_numbers?.join(', ') || '-',
        });
      });
      return grouped;
    },
    // Month totals
    monthTotals() {
      const totals = {};
      for (let m = 1; m <= 12; m++) {
        const invTotal = this.invoicesByMonth[m].reduce((s, inv) => s + this.getEffectiveInvoiceAmount(inv), 0);
        const payTotal = this.paymentsByMonth[m].reduce((s, p) => s + Number(p.amount || 0), 0);
        totals[m] = { invoices: invTotal, payments: payTotal, balance: invTotal - payTotal };
      }
      return totals;
    },
    paymentHeaders() {
      return [
        { title: this.$t('date'), key: 'date' },
        { title: this.$t('suppliers'), key: 'supplier_name' },
        { title: this.$t('invoice_tracking_number'), key: 'invoice_tracking' },
        { title: this.$t('payment_type'), key: 'payment_type' },
        { title: this.$t('payment_amount'), key: 'amount' },
        { title: this.$t('payment_reference'), key: 'reference' },
        { title: this.$t('bank_name'), key: 'bank_name' },
        { title: this.$t('due_date'), key: 'due_date' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: 144 },
      ];
    },
    mappedPayments() {
      return this.store.payments.map(p => ({
        ...p,
        supplier_name: p.supplier?.name || '-',
        invoice_tracking: p.supplier_invoice?.tracking_numbers?.join(', ') || '-',
      }));
    },
    // Analytics month totals filtered by selectedSupplierIds
    analyticsMonthTotals() {
      const sel = this.selectedSupplierIds.map(Number);
      const totals = {};
      for (let m = 1; m <= 12; m++) {
        let invTotal = 0;
        let payTotal = 0;
        (this.yearInvoices || []).forEach(inv => {
          if (this.getMonthFromYmd(inv.date, this.currentYear) !== m) return;
          const invIds = this.getInvoiceSuppliers(inv).map(s => Number(s.id)).filter(Boolean);
          if (!invIds.length) return;
          if (sel.length && !sel.some(id => invIds.includes(id))) return;
          invTotal += this.getEffectiveInvoiceAmount(inv);
        });
        (this.store.payments || []).forEach(p => {
          if (this.getMonthFromYmd(p.date, this.currentYear) !== m) return;
          if (sel.length && !sel.includes(Number(p.supplier_id))) return;
          payTotal += Number(p.amount || 0);
        });
        totals[m] = { invoices: invTotal, payments: payTotal, balance: invTotal - payTotal };
      }
      return totals;
    },
    analyticsMonthlyRunningBalance() {
      let running = this.totalCarryForward;
      const map = {};
      for (let m = 1; m <= 12; m++) {
        running += (this.analyticsMonthTotals[m]?.invoices || 0) - (this.analyticsMonthTotals[m]?.payments || 0);
        map[m] = Math.round(running * 100) / 100;
      }
      return map;
    },
    activeMonthsList() {
      return this.months
        .filter(m => (this.invoicesByMonth[m.num]?.length > 0 || this.paymentsByMonth[m.num]?.length > 0))
        .map(m => m.num);
    },
    printableMonths() {
      if (this.printOptions.monthMode === 'all') return this.months;
      if (this.printOptions.monthMode === 'active') {
        const active = this.months.filter(m => (this.invoicesByMonth[m.num]?.length > 0 || this.paymentsByMonth[m.num]?.length > 0));
        return active.length ? active : this.months.slice(0, 1);
      }
      return this.months.filter(m => this.printOptions.selectedMonths.includes(m.num));
    },
    printableInvoicesCount() {
      return this.printableMonths.reduce((s, m) => s + (this.invoicesByMonth[m.num]?.length || 0), 0);
    },
    printablePaymentsCount() {
      return this.printableMonths.reduce((s, m) => s + (this.paymentsByMonth[m.num]?.length || 0), 0);
    },
    // Analytics period months array
    analyticsPeriodMonths() {
      if (this.analyticsPeriod === 'q1') return [1, 2, 3];
      if (this.analyticsPeriod === 'q2') return [4, 5, 6];
      if (this.analyticsPeriod === 'q3') return [7, 8, 9];
      if (this.analyticsPeriod === 'q4') return [10, 11, 12];
      if (this.analyticsPeriod === 'active') {
        const active = this.activeMonthsList;
        return active.length ? active : [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
      }
      return [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
    },
    analyticsKPIs() {
      const months = this.analyticsPeriodMonths;
      let invoiced = 0;
      let payments = 0;
      let invoiceCount = 0;
      let paymentCount = 0;
      let totalWeight = 0;
      let peakMonthVal = -1;
      let peakMonthLabel = '-';

      months.forEach(m => {
        const invTotal = this.analyticsMonthTotals[m]?.invoices || 0;
        const payTotal = this.analyticsMonthTotals[m]?.payments || 0;
        invoiced += invTotal;
        payments += payTotal;
        const invs = this.invoicesByMonth[m] || [];
        invoiceCount += invs.length;
        invs.forEach(i => { totalWeight += Number(i.total_weight || 0); });
        paymentCount += (this.paymentsByMonth[m] || []).length;
        if (invTotal > peakMonthVal && invTotal > 0) {
          peakMonthVal = invTotal;
          peakMonthLabel = this.months[m - 1]?.label || '-';
        }
      });

      const netBalance = invoiced - payments;
      const settlementRate = invoiced > 0 ? Math.min(100, Math.round((payments / invoiced) * 1000) / 10) : (payments > 0 ? 100 : 0);
      const avgInvoice = invoiceCount > 0 ? Math.round((invoiced / invoiceCount) * 100) / 100 : 0;
      const avgPayment = paymentCount > 0 ? Math.round((payments / paymentCount) * 100) / 100 : 0;

      return {
        invoiced,
        payments,
        invoiceCount,
        paymentCount,
        avgInvoice,
        avgPayment,
        totalWeight,
        netBalance,
        settlementRate,
        peakMonthLabel,
        peakMonthVal: peakMonthVal > -1 ? peakMonthVal : 0,
      };
    },
    topSuppliersList() {
      const summary = [...(this.filteredYearSummary || [])];
      summary.sort((a, b) => Number(b.total_invoices || 0) - Number(a.total_invoices || 0));
      const totalInv = this.totalInvoices || 1;
      return summary.slice(0, 5).map((s, idx) => {
        const inv = Number(s.total_invoices || 0);
        const pay = Number(s.total_payments || 0);
        const share = Math.round((inv / totalInv) * 1000) / 10;
        const rate = inv > 0 ? Math.min(100, Math.round((pay / inv) * 100)) : (pay > 0 ? 100 : 0);
        return {
          rank: idx + 1,
          id: s.supplier_id,
          name: s.supplier_name || this.supplierName(s.supplier_id),
          totalInvoiced: inv,
          totalPayments: pay,
          balance: Number(s.balance || 0),
          share,
          rate,
        };
      });
    },
    paymentMethodsDistribution() {
      const counts = {};
      const amounts = {};
      this.paymentTypes.forEach(t => {
        counts[t.value] = 0;
        amounts[t.value] = 0;
      });

      const months = this.analyticsPeriodMonths;
      months.forEach(m => {
        (this.paymentsByMonth[m] || []).forEach(p => {
          const type = p.payment_type || 'cash';
          counts[type] = (counts[type] || 0) + 1;
          amounts[type] = (amounts[type] || 0) + Number(p.amount || 0);
        });
      });

      const totalAmount = Object.values(amounts).reduce((a, b) => a + b, 0);
      const details = this.paymentTypes.map(t => {
        const amt = amounts[t.value] || 0;
        const cnt = counts[t.value] || 0;
        const pct = totalAmount > 0 ? Math.round((amt / totalAmount) * 1000) / 10 : 0;
        return {
          type: t.value,
          title: t.title,
          count: cnt,
          amount: amt,
          percent: pct,
        };
      }).filter(d => d.count > 0 || totalAmount === 0);

      const hasData = totalAmount > 0;
      const series = details.map(d => Math.round(d.amount * 100) / 100);
      const labels = details.map(d => d.title);

      return { details, hasData, series, labels, totalAmount };
    },
    donutChartOptions() {
      const isDark = this.main.is_dark;
      return {
        chart: {
          type: 'donut',
          height: 260,
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          foreColor: isDark ? '#CBD5E1' : '#334155',
        },
        labels: this.paymentMethodsDistribution.labels,
        colors: ['#E65100', '#00897B', '#1E88E5', '#8E24AA', '#546E7A'],
        legend: { position: 'bottom', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: true, formatter: val => `${val.toFixed(1)}%` },
        tooltip: {
          theme: isDark ? 'dark' : 'light',
          y: { formatter: v => `${this.main.formatDisplayNumber(v)} ${this.main.currency}` }
        },
        plotOptions: {
          pie: {
            donut: {
              size: '68%',
              labels: {
                show: true,
                total: {
                  show: true,
                  label: this.$t('payments'),
                  fontSize: '11px',
                  fontWeight: 600,
                  color: isDark ? '#CBD5E1' : '#334155',
                  formatter: () => `${this.main.formatDisplayNumber(this.paymentMethodsDistribution.totalAmount)} ${this.main.currency}`
                }
              }
            }
          }
        },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },
    primaryChartSeries() {
      const months = this.analyticsPeriodMonths;
      const r = v => v === null ? 0 : Math.round(v * 100) / 100;

      if (this.analyticsChartType === 'rate') {
        const rates = months.map(m => {
          const inv = this.analyticsMonthTotals[m].invoices || 0;
          const pay = this.analyticsMonthTotals[m].payments || 0;
          if (inv === 0 && pay === 0) return 0;
          if (inv === 0 && pay > 0) return 100;
          return Math.min(100, Math.round((pay / inv) * 1000) / 10);
        });
        return [{ name: this.$t('settlement_rate'), type: 'bar', data: rates }];
      }

      if (this.analyticsChartType === 'cumulative') {
        const data = months.map(m => r(this.analyticsMonthlyRunningBalance[m] ?? 0));
        return [{ name: this.$t('chart_cumulative_mode'), type: 'area', data }];
      }

      // Default: 'flow' (Comparison)
      const invData = months.map(m => r(this.analyticsMonthTotals[m].invoices));
      const payData = months.map(m => r(this.analyticsMonthTotals[m].payments));
      const balData = months.map(m => r(this.analyticsMonthlyRunningBalance[m] ?? 0));

      return [
        { name: this.$t('supplier_invoices'), type: 'bar', data: invData },
        { name: this.$t('payments'), type: 'bar', data: payData },
        { name: this.$t('outstanding_balance'), type: 'line', data: balData },
      ];
    },
    primaryChartOptions() {
      const categories = this.analyticsPeriodMonths.map(m => this.months[m - 1].short);
      const isDark = this.main.is_dark;
      const foreColor = isDark ? '#CBD5E1' : '#334155';

      if (this.analyticsChartType === 'rate') {
        return {
          chart: { type: 'bar', height: 330, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', foreColor },
          plotOptions: { bar: { borderRadius: 6, columnWidth: '40%', dataLabels: { position: 'top' } } },
          colors: ['#00897B'],
          xaxis: { categories, labels: { style: { fontSize: '11px', fontWeight: 600 } } },
          yaxis: { max: 100, labels: { formatter: v => `${v}%` } },
          dataLabels: { enabled: true, formatter: v => `${v}%`, offsetY: -18, style: { fontSize: '10px', colors: [isDark ? '#E0E0E0' : '#37474F'] } },
          grid: { borderColor: isDark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)', strokeDashArray: 4 },
          tooltip: { theme: isDark ? 'dark' : 'light', y: { formatter: v => `${v}%` } },
          theme: { mode: isDark ? 'dark' : 'light' },
        };
      }

      if (this.analyticsChartType === 'cumulative') {
        return {
          chart: { type: 'area', height: 330, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', foreColor },
          stroke: { curve: 'smooth', width: 3 },
          colors: ['#E65100'],
          fill: {
            type: 'gradient',
            gradient: { shadeIntensity: 1, opacityFrom: 0.45, opacityTo: 0.05, stops: [0, 95, 100] }
          },
          markers: { size: 4, colors: ['#E65100'], strokeWidth: 2, strokeColors: '#fff' },
          xaxis: { categories, labels: { style: { fontSize: '11px', fontWeight: 600 } } },
          yaxis: { labels: { formatter: v => this.main.formatDisplayNumber(v) } },
          grid: { borderColor: isDark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)', strokeDashArray: 4 },
          tooltip: { theme: isDark ? 'dark' : 'light', y: { formatter: v => `${this.main.formatDisplayNumber(v)} ${this.main.currency}` } },
          theme: { mode: isDark ? 'dark' : 'light' },
        };
      }

      // Default: 'flow'
      return {
        chart: { type: 'line', height: 330, toolbar: { show: false }, fontFamily: 'Inter, sans-serif', background: 'transparent', foreColor },
        stroke: { width: [0, 0, 3], curve: 'smooth' },
        plotOptions: { bar: { borderRadius: 4, columnWidth: '45%' } },
        colors: ['#F57C00', '#26A69A', '#E53935'],
        fill: { opacity: [1, 1, 1] },
        markers: { size: [0, 0, 4], colors: ['#E53935'], strokeWidth: 0 },
        xaxis: { categories, labels: { style: { fontSize: '11px', fontWeight: 600 } } },
        yaxis: { labels: { style: { fontSize: '10px' }, formatter: v => this.main.formatDisplayNumber(v) } },
        tooltip: {
          shared: true,
          intersect: false,
          theme: isDark ? 'dark' : 'light',
          y: { formatter: v => v !== null ? `${this.main.formatDisplayNumber(v)} ${this.main.currency}` : '-' }
        },
        grid: { borderColor: isDark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)', strokeDashArray: 4 },
        legend: { position: 'top', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: false },
        theme: { mode: isDark ? 'dark' : 'light' },
      };
    },
    monthlyLedgerData() {
      return this.analyticsPeriodMonths.map(m => {
        const invTotal = this.analyticsMonthTotals[m]?.invoices || 0;
        const payTotal = this.analyticsMonthTotals[m]?.payments || 0;
        const net = invTotal - payTotal;
        const running = this.analyticsMonthlyRunningBalance[m] ?? this.totalCarryForward;
        const invs = this.invoicesByMonth[m] || [];
        const pays = this.paymentsByMonth[m] || [];
        const rate = invTotal > 0 ? Math.min(100, Math.round((payTotal / invTotal) * 100)) : (payTotal > 0 ? 100 : 0);
        return {
          monthNum: m,
          monthLabel: this.months[m - 1]?.label || `Month ${m}`,
          invoicesCount: invs.length,
          invoicesTotal: invTotal,
          paymentsCount: pays.length,
          paymentsTotal: payTotal,
          net,
          cumulative: running,
          settlementRate: rate,
        };
      });
    },
    // Backwards compatibility for existing chart
    chartSeries() {
      return this.primaryChartSeries;
    },
    chartOptions() {
      return this.primaryChartOptions;
    },
  },
  watch: {
    '$route.query': {
      deep: true,
      handler(q) {
        if (!this._isActive || this.$route?.name !== 'supplier_settlement') return;
        const changed = this.applyRouteQuery(q);
        if (changed) {
          this.loadYear();
        }
      },
    },
  },
  mounted() {
    this._isActive = true;
    this._skipInitialActivated = true;
    this.applyRouteQuery(this.$route?.query, { skipLoad: true });
    this.loadYear();
    this.bankNameStore.fetchAll();
    mitt.on('model-changed', this.onMC);
  },
  activated() {
    this._isActive = true;
    if (this._skipInitialActivated) {
      this._skipInitialActivated = false;
      return;
    }
    const queryChanged = this.applyRouteQuery(this.$route?.query, { skipLoad: true });
    if (queryChanged || !this._hasLoaded || this._loadedYear !== Number(this.currentYear) || hasMissedWsSince(this._lastWsSeq)) {
      this.loadYear();
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
    mitt.off('model-changed', this.onMC);
  },
  methods: {
    extractApiError(e) {
      const errors = e?.response?.data?.errors;
      if (errors && typeof errors === 'object') {
        const msgs = Object.values(errors).flat().filter(Boolean);
        if (msgs.length) return msgs.join(' • ');
      }
      return e?.response?.data?.message || e?.message || this.$t('an_error_occurred') || this.$t('error');
    },
    getEffectiveInvoiceAmount(inv) {
      if (!inv) return 0;
      const eff = Number(inv.effective_total_amount || 0);
      if (eff > 0) return eff;
      const ttc = Number(inv.total_ttc || 0);
      if (ttc > 0) return ttc;
      return Number(inv.total_price || 0);
    },
    getInvoiceSuppliers(inv) {
      if (!inv) return [];
      const map = new Map();
      if (inv.supplier_id) {
        const sid = Number(inv.supplier_id);
        map.set(sid, inv.supplier?.name || this.supplierName(sid));
      }
      if (!map.size) {
        for (const c of (inv.charges || [])) {
          const sid = Number(c?.supplier?.id || c?.supplier_id || 0);
          if (sid && !map.has(sid)) {
            map.set(sid, c?.supplier?.name || this.supplierName(sid));
          }
        }
        for (const p of (inv.productions || [])) {
          const sid = Number(p?.supplier?.id || p?.supplier_id || 0);
          if (sid && !map.has(sid)) {
            map.set(sid, p?.supplier?.name || this.supplierName(sid));
          }
        }
      }
      return Array.from(map.entries()).map(([id, name]) => ({ id, name }));
    },
    getMonthFromYmd(dateVal, targetYear = this.currentYear) {
      const ymd = normalizeYmd(dateVal);
      if (!ymd || ymd.length < 7) return 0;
      const y = Number(ymd.slice(0, 4));
      if (y !== Number(targetYear)) return 0;
      return Number(ymd.slice(5, 7));
    },
    applyRouteQuery(query, { skipLoad = false } = {}) {
      if (!query) return false;
      let yearChanged = false;
      if (query.year !== undefined && query.year !== null && query.year !== '') {
        const qYear = Number(query.year);
        if (!Number.isNaN(qYear) && qYear >= 2000 && qYear !== Number(this.currentYear)) {
          this.currentYear = qYear;
          yearChanged = true;
        }
      }
      if (query.supplier_id !== undefined && query.supplier_id !== null && query.supplier_id !== '') {
        const sid = Number(query.supplier_id);
        if (sid > 0 && !this.selectedSupplierIds.map(Number).includes(sid)) {
          this.selectedSupplierIds = [sid];
        }
      }
      if (query.invoice_id !== undefined && query.invoice_id !== null && query.invoice_id !== '') {
        const invId = Number(query.invoice_id);
        if (invId > 0) {
          if (!query.tab) {
            this.activeTab = 'balance';
          }
          if (!this.selectedInvoices.includes(invId)) {
            this.selectedInvoices = [invId];
          }
          const matchedInv = (this.yearInvoices || []).find(i => Number(i.id) === invId);
          if (matchedInv) {
            const mNum = this.getMonthFromYmd(matchedInv.date, this.currentYear);
            if (mNum >= 1 && mNum <= 12) {
              this.jumpToMonthInGrid(mNum);
            }
          }
        }
      }
      if (yearChanged && !skipLoad) {
        return true;
      }
      return yearChanged;
    },
    onSnackbarModelUpdate(val) {
      if (!val && this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },
    triggerSummarySnackbar(title, detail = '', color = 'success') {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar = { show: true, title, detail, color };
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
    toggleAllMonths() {
      const activeMonths = this.months.filter(m => !this.isFutureMonth(m.num));
      const allExpanded = activeMonths.length > 0 && activeMonths.every(m => !!this.expandedMonths[m.num]);
      const nextState = {};
      activeMonths.forEach(m => {
        nextState[m.num] = !allExpanded;
      });
      this.expandedMonths = nextState;
    },
    isAllMonthsExpanded() {
      const activeMonths = this.months.filter(m => !this.isFutureMonth(m.num));
      return activeMonths.length > 0 && activeMonths.every(m => !!this.expandedMonths[m.num]);
    },
    syncPayDatePickerPage() {
      this.$nextTick(() => {
        const ymd = normalizeYmd(this.payForm.date);
        if (!ymd || !this.$refs.payDatePickerRef?.move) return;
        const year = Number(ymd.slice(0, 4));
        const month = Number(ymd.slice(5, 7));
        if (year >= 2000 && month >= 1 && month <= 12) {
          this.$refs.payDatePickerRef.move({ month, year });
        }
      });
    },
    setPayDateToday() {
      const now = new Date();
      if (now.getFullYear() === Number(this.currentYear)) {
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        this.payForm.date = `${y}-${m}-${day}`;
      } else {
        this.payForm.date = `${this.currentYear}-12-31`;
      }
      this.syncPayDatePickerPage();
    },
    setPayDateYesterday() {
      const now = new Date();
      if (now.getFullYear() === Number(this.currentYear)) {
        now.setDate(now.getDate() - 1);
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        this.payForm.date = `${y}-${m}-${day}`;
      } else {
        this.payForm.date = `${this.currentYear}-12-30`;
      }
      this.syncPayDatePickerPage();
    },
    setPayDateForMonth(monthNum) {
      const y = Number(this.currentYear);
      const m = Number(monthNum);
      if (!Number.isInteger(m) || m < 1 || m > 12) {
        this.setPayDateToday();
        return;
      }
      const now = new Date();
      const nowYear = now.getFullYear();
      const nowMonth = now.getMonth() + 1;
      let target;
      if (y === nowYear && m === nowMonth) {
        target = new Date(nowYear, nowMonth - 1, now.getDate());
      } else {
        const lastDay = new Date(y, m, 0).getDate();
        target = new Date(y, m - 1, lastDay);
      }
      if (target > this.maxPayDate) {
        target = new Date(this.maxPayDate.getFullYear(), this.maxPayDate.getMonth(), this.maxPayDate.getDate());
      }
      if (target < this.minPayDate) {
        target = new Date(this.minPayDate.getFullYear(), this.minPayDate.getMonth(), this.minPayDate.getDate());
      }
      const ty = target.getFullYear();
      const tm = String(target.getMonth() + 1).padStart(2, '0');
      const td = String(target.getDate()).padStart(2, '0');
      this.payForm.date = `${ty}-${tm}-${td}`;
      this.syncPayDatePickerPage();
    },
    _applyInvoiceDeltaToSummaryAndBalance(year, partnerId, dateVal, deltaAmount, deltaCount, partnerName = null) {
      const sid = Number(partnerId || 0);
      const amt = Number(deltaAmount || 0);
      const cnt = Number(deltaCount || 0);
      if (!sid || (amt === 0 && cnt === 0) || Number(year) !== Number(this.currentYear)) return;

      if (Array.isArray(this.store.yearSummary)) {
        const sIdx = this.store.yearSummary.findIndex(r => Number(r.supplier_id) === sid);
        if (sIdx !== -1) {
          const row = this.store.yearSummary[sIdx];
          const totalInvoices = Math.round((Number(row.total_invoices || 0) + amt) * 100) / 100;
          const invoiceCount = Math.max(0, Number(row.invoice_count || 0) + cnt);
          const cf = Number(row.carry_forward || 0);
          const totalPayments = Number(row.total_payments || 0);
          this.store.yearSummary.splice(sIdx, 1, {
            ...row,
            total_invoices: totalInvoices,
            invoice_count: invoiceCount,
            balance: Math.round((cf + totalInvoices - totalPayments) * 100) / 100,
          });
        } else if (cnt > 0) {
          this.store.yearSummary.push({
            supplier_id: sid,
            supplier_name: partnerName || this.supplierName(sid),
            enable_plafond: false,
            plafond_amount: null,
            block_on_plafond: false,
            plafond_mode: 'monthly',
            carry_forward: 0,
            total_invoices: Math.round(amt * 100) / 100,
            total_payments: 0,
            balance: Math.round(amt * 100) / 100,
            invoice_count: cnt,
            payment_count: 0,
          });
        }
      }

      const ymd = normalizeYmd(dateVal);
      const monthNum = ymd ? Number(ymd.slice(5, 7)) : 0;
      if (Array.isArray(this.store.balance) && monthNum >= 1 && monthNum <= 12) {
        const bIdx = this.store.balance.findIndex(r => Number(r.supplier_id) === sid);
        if (bIdx !== -1) {
          const bRow = this.store.balance[bIdx];
          const months = { ...(bRow.months || {}) };
          const curMonth = { ...(months[monthNum] || { invoices: 0, payments: 0, balance: 0 }) };
          curMonth.invoices = Math.round((Number(curMonth.invoices || 0) + amt) * 100) / 100;
          months[monthNum] = curMonth;
          let running = Number(bRow.carry_forward || 0);
          for (let m = 1; m <= 12; m++) {
            const cell = { ...(months[m] || { invoices: 0, payments: 0, balance: 0 }) };
            running += Number(cell.invoices || 0) - Number(cell.payments || 0);
            cell.balance = Math.round(running * 100) / 100;
            months[m] = cell;
          }
          this.store.balance.splice(bIdx, 1, { ...bRow, months });
        }
      }
    },
    async _fetchSingleYearInvoice(id) {
      if (!id) return null;
      try {
        const resData = await fetchSingleRecordCoalesced('/api/supplier_invoice/supplier-invoices-by-ids', {
          params: { ids: [Number(id)] },
        });
        return resData?.supplier_invoices?.[0] || null;
      } catch (e) {
        return null;
      }
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(d);

      if (model === 'SupplierPayment') {
        if (isLocal) {
          this.store.applyInvoiceSettlement(d, this.yearInvoices);
          if (Array.isArray(this.supplierInvoices) && this.supplierInvoices.length) {
            this.store.applyInvoiceSettlement(d, this.supplierInvoices);
          }
          this._lastWsSeq = getWsReconnectSeq();
          return;
        }
        const res = this.store.handlePaymentWs(d, this.currentYear);
        if (res?.needsFullRefresh) {
          await Promise.all([
            this.store.fetchPayments(this.currentYear, { force: true }),
            this.store.fetchYearSummary(this.currentYear, { force: true }),
            this.store.fetchBalance(this.currentYear, { force: true }),
          ]);
        }
        this.store.applyInvoiceSettlement(d, this.yearInvoices);
        if (Array.isArray(this.supplierInvoices) && this.supplierInvoices.length) {
          this.store.applyInvoiceSettlement(d, this.supplierInvoices);
        }
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && (res?.yearMatch || res?.changed)) {
          const sName = recordData?.supplier?.name || this.supplierName(recordData?.supplier_id);
          this.triggerSummarySnackbar(
            this.$t('realtime_sync'),
            sName && sName !== '-' ? `${this.$t('payments')} • ${sName}` : this.$t('payments'),
            'info'
          );
        }
        return;
      }

      if (model === 'SupplierInvoice') {
        const prevIdx = recordId ? this.yearInvoices.findIndex(i => Number(i.id) === recordId) : -1;
        const prevInv = prevIdx !== -1 ? { ...this.yearInvoices[prevIdx] } : null;
        const yearRange = [`${this.currentYear}-01-01`, `${this.currentYear}-12-31`];

        if (action === 'updated' && recordData && !recordData.date && prevInv) {
          const merged = { ...prevInv, ...recordData };
          this.yearInvoices.splice(prevIdx, 1, merged);
          this.store.applyInvoiceSettlement(d, this.yearInvoices);
          this._lastWsSeq = getWsReconnectSeq();
          return;
        }

        const res = patchDateScopedList(this.yearInvoices, d, {
          dateRange: yearRange,
          mergeFieldsFn: (mapped, prev) => ({ ...prev, ...mapped }),
        });

        let latestInv = res.record || null;
        if (res.needsFullRefresh) {
          await this.fetchYearInvoices(true);
          await Promise.all([
            this.store.fetchYearSummary(this.currentYear, { force: true }),
            this.store.fetchBalance(this.currentYear, { force: true }),
          ]);
        } else if (res.needsSingleFetchId) {
          const fetched = await this._fetchSingleYearInvoice(res.needsSingleFetchId);
          if (fetched) {
            const yr = normalizeYmd(fetched.date) ? Number(normalizeYmd(fetched.date).slice(0, 4)) : 0;
            if (yr === Number(this.currentYear)) {
              const existing = this.yearInvoices.findIndex(i => Number(i.id) === Number(fetched.id));
              if (existing !== -1) this.yearInvoices.splice(existing, 1, fetched);
              else this.yearInvoices.unshift(fetched);
              latestInv = fetched;
            }
          }
        }

        this._yearInvoicesCache[this.currentYear] = this.yearInvoices;

        if (!res.needsFullRefresh) {
          if (prevInv && (res.op === 'deleted' || res.op === 'removed_out_of_year' || res.op === 'updated')) {
            const prevAmt = this.getEffectiveInvoiceAmount(prevInv);
            const prevSups = this.getInvoiceSuppliers(prevInv);
            prevSups.forEach((s, idx) => {
              this._applyInvoiceDeltaToSummaryAndBalance(
                this.currentYear,
                s.id,
                prevInv.date,
                idx === 0 ? -prevAmt : 0,
                -1
              );
            });
          }
          if (latestInv && (res.op === 'created' || res.op === 'updated')) {
            const nextAmt = this.getEffectiveInvoiceAmount(latestInv);
            const nextSups = this.getInvoiceSuppliers(latestInv);
            nextSups.forEach((s, idx) => {
              this._applyInvoiceDeltaToSummaryAndBalance(
                this.currentYear,
                s.id,
                latestInv.date,
                idx === 0 ? nextAmt : 0,
                1,
                s.name
              );
            });
          }
          if (this.payForm.supplier_id) {
            const sid = Number(this.payForm.supplier_id);
            this.supplierInvoices = (this.yearInvoices || []).filter(inv =>
              this.getInvoiceSuppliers(inv).some(s => Number(s.id) === sid)
            );
          }
        }

        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && (res.changed || res.needsFullRefresh || res.needsSingleFetchId)) {
          this.triggerSummarySnackbar(this.$t('realtime_sync'), this.$t('supplier_invoices'), 'info');
        }
        return;
      }

      if (model === 'FiscalYearClosing') {
        if (isLocal) {
          this._lastWsSeq = getWsReconnectSeq();
          return;
        }
        const closedYear = Number(recordData?.year || 0);
        if (closedYear > 0) {
          this.store.invalidateYearCache(closedYear);
          this.store.invalidateYearCache(closedYear + 1);
        } else {
          this.store.loadedYears = {};
        }
        this.store.closingsLoaded = false;
        const curY = Number(this.currentYear);
        const affectsCurrent = !closedYear || closedYear === curY || closedYear + 1 === curY;
        const tasks = [this.store.fetchClosings({ force: true })];
        if (affectsCurrent) {
          tasks.push(
            this.store.fetchYearSummary(curY, { force: true }),
            this.store.fetchBalance(curY, { force: true })
          );
        }
        await Promise.all(tasks);
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && affectsCurrent) {
          this.triggerSummarySnackbar(this.$t('realtime_sync'), this.$t('fiscal_year_closing'), 'info');
        }
        return;
      }

      if (model === 'RapportANouveau') {
        if (recordData?.partner_type && recordData.partner_type !== 'supplier') return;
        const res = this.store.handleRapportANouveauWs(d);
        if (res?.needsFullRefresh && Number(recordData?.year || this.currentYear) === Number(this.currentYear)) {
          await Promise.all([
            this.store.fetchYearSummary(this.currentYear, { force: true }),
            this.store.fetchBalance(this.currentYear, { force: true }),
          ]);
        }
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && Number(recordData?.year || this.currentYear) === Number(this.currentYear)) {
          const detail = [recordData?.partner_name, recordData?.label].filter(Boolean).join(' • ');
          this.triggerSummarySnackbar(this.$t('rapport_a_nouveau'), detail || this.$t('realtime_sync'), 'info');
        }
        return;
      }

      if (model === 'BankName') {
        if (isBulk) {
          this.bankNameStore.fetchAll();
        } else {
          patchUnscopedList(this.bankNameStore.list, d);
        }
      }
    },
    async loadYear(force = false) {
      const y = Number(this.currentYear);
      if (!force && this._loadYearInFlight && this._loadYearInFlightYear === y) {
        return this._loadYearInFlight;
      }
      this.store.currentYear = y;
      const task = (async () => {
        await Promise.all([
          this.store.refreshAll(y, { force }),
          this.fetchYearInvoices(force),
        ]);
        if (Number(this.currentYear) !== y) return;
        this._hasLoaded = true;
        this._loadedYear = y;
        this._lastWsSeq = getWsReconnectSeq();
        if (this.payForm.supplier_id && this.showPayForm) {
          await this.fetchSupplierInvoices();
        }
        const qInvId = Number(this.$route?.query?.invoice_id || 0);
        if (qInvId > 0) {
          const matched = (this.yearInvoices || []).find(i => Number(i.id) === qInvId);
          if (matched) {
            const mNum = this.getMonthFromYmd(matched.date, y);
            if (mNum >= 1 && mNum <= 12) this.jumpToMonthInGrid(mNum);
          }
        }
        const err = this.store.loadError || this._yearInvoicesError;
        if (err && this._isActive) {
          this.triggerSummarySnackbar(this.$t('error'), err, 'error');
        }
      })();
      this._loadYearInFlight = task;
      this._loadYearInFlightYear = y;
      try {
        return await task;
      } finally {
        if (this._loadYearInFlight === task) {
          this._loadYearInFlight = null;
          this._loadYearInFlightYear = null;
        }
      }
    },
    async fetchYearInvoices(force = false) {
      const y = Number(this.currentYear);
      if (!force && this._loadedInvoicesYear === y && Array.isArray(this._yearInvoicesCache[y]) && !hasMissedWsSince(this._lastWsSeq)) {
        this.yearInvoices = this._yearInvoicesCache[y];
        this._yearInvoicesError = null;
        return this.yearInvoices;
      }
      if (!force && Array.isArray(this._yearInvoicesCache[y]) && this._loadedInvoicesYear !== y && !hasMissedWsSince(this._lastWsSeq)) {
        this.yearInvoices = this._yearInvoicesCache[y];
        this._loadedInvoicesYear = y;
        this._yearInvoicesError = null;
        return this.yearInvoices;
      }
      if (!force && this._yearInvoicesInFlight[y]) {
        return this._yearInvoicesInFlight[y];
      }

      const seq = (this._yearInvoicesReqSeq[y] || 0) + 1;
      this._yearInvoicesReqSeq[y] = seq;
      this.yearInvoicesLoading = true;
      this._yearInvoicesError = null;

      const date_start = `${y}-01-01`;
      const date_end = `${y}-12-31`;
      const promise = (async () => {
        try {
          let items = [];
          try {
            items = await gqlGetSupplierInvoices({ date_start, date_end });
          } catch (gqlErr) {
            console.warn('[SupplierSettlement] GraphQL fetchYearInvoices failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/supplier_invoice', {
              params: { date_start, date_end },
            });
            items = r.data.supplier_invoices || [];
          }
          const resolved = items || [];
          this._yearInvoicesCache[y] = resolved;
          if (seq === this._yearInvoicesReqSeq[y] && Number(this.currentYear) === y) {
            this.yearInvoices = resolved;
            this._loadedInvoicesYear = y;
          }
          return resolved;
        } catch (e) {
          console.error(e);
          this._yearInvoicesError = this.extractApiError(e);
          if (seq === this._yearInvoicesReqSeq[y] && Number(this.currentYear) === y) {
            this.yearInvoices = [];
          }
          return this.yearInvoices;
        } finally {
          if (seq === this._yearInvoicesReqSeq[y] && Number(this.currentYear) === y) {
            this.yearInvoicesLoading = false;
          }
          if (this._yearInvoicesInFlight[y] === promise) {
            delete this._yearInvoicesInFlight[y];
          }
        }
      })();
      this._yearInvoicesInFlight[y] = promise;
      return promise;
    },
    async fetchSupplierInvoices() {
      if (!this.payForm.supplier_id) { this.supplierInvoices = []; return; }
      const sid = Number(this.payForm.supplier_id);
      if (this._loadedInvoicesYear !== Number(this.currentYear)) {
        await this.fetchYearInvoices();
      }
      this.supplierInvoices = (this.yearInvoices || []).filter(inv =>
        this.getInvoiceSuppliers(inv).some(s => Number(s.id) === sid)
      );
    },
    onSupplierChange() {
      this.payForm.supplier_invoice_id = null;
      this.fetchSupplierInvoices();
    },
    onInvoiceChange(invId) {
      if (!invId || this.editId) return;
      const curAmt = Number(this.payForm.amount || 0);
      if (curAmt > 0) return;
      const inv = (this.supplierInvoices || []).find(i => Number(i.id) === Number(invId));
      if (!inv) return;
      const eff = this.getEffectiveInvoiceAmount(inv);
      const rem = inv.remaining_amount !== undefined && inv.remaining_amount !== null
        ? Number(inv.remaining_amount)
        : eff;
      const targetAmt = rem > 0 ? rem : eff;
      if (targetAmt > 0) {
        this.payForm.amount = Math.round(targetAmt * 100) / 100;
      }
    },
    resetPayForm() {
      this.payForm = { date: null, supplier_id: null, supplier_invoice_id: null, payment_type: 'cash', amount: null, reference: '', bank_name: '', due_date: null, notes: '' };
      this.editId = null;
      this.bankNameSearch = '';
    },
    changeYear(delta) {
      this.currentYear += delta;
      this.selected = [];
      this.selectedPayments = [];
      this.selectedInvoices = [];
      this.expandedMonths = {};
      this.loadYear();
    },
    _resolveDefaultSupplierForMonth(targetMonth) {
      const normalizeId = (id) => {
        const num = Number(id || 0);
        if (!num) return null;
        const found = (this.suppliers || []).find(s => Number(s.id) === num);
        return found ? found.id : num;
      };

      const sel = (this.selectedSupplierIds || []).map(Number).filter(Boolean);
      if (sel.length === 1) {
        return normalizeId(sel[0]);
      }

      if (targetMonth !== null) {
        const pickInvSupplier = (inv) => {
          const sups = this.getInvoiceSuppliers(inv);
          return sel.length ? sups.find(s => sel.includes(Number(s.id))) : sups[0];
        };
        const monthInvs = this.invoicesByMonth[targetMonth] || [];
        const openInv = monthInvs.find(inv => inv.settlement_status !== 'settled' && Boolean(pickInvSupplier(inv)));
        const preferredInv = openInv || monthInvs.find(inv => Boolean(pickInvSupplier(inv)));
        if (preferredInv) {
          const matchedSup = pickInvSupplier(preferredInv);
          if (matchedSup) return normalizeId(matchedSup.id);
        }
        const monthPays = this.paymentsByMonth[targetMonth] || [];
        const matchedPay = monthPays.find(p => Number(p.supplier_id || 0) > 0 && (!sel.length || sel.includes(Number(p.supplier_id))));
        if (matchedPay) {
          return normalizeId(matchedPay.supplier_id);
        }
      }

      if (sel.length) {
        return normalizeId(sel[0]);
      }
      if (this.filteredYearSummary?.length) {
        return normalizeId(this.filteredYearSummary[0].supplier_id);
      }
      if (this.store.yearSummary?.length) {
        return normalizeId(this.store.yearSummary[0].supplier_id);
      }
      if (this.suppliers.length) {
        return this.suppliers[0].id;
      }
      return null;
    },
    async openAddPayment(monthNum = null) {
      if (this.isClosed) return;
      const targetMonth = (typeof monthNum === 'number' && Number.isInteger(monthNum) && monthNum >= 1 && monthNum <= 12)
        ? monthNum
        : null;
      this.resetPayForm();
      if (targetMonth !== null) {
        this.setPayDateForMonth(targetMonth);
      } else {
        this.setPayDateToday();
      }
      this.payForm.supplier_id = this._resolveDefaultSupplierForMonth(targetMonth);
      this.showPayForm = true;
      this.syncPayDatePickerPage();
      await this.fetchSupplierInvoices();
      this.$nextTick(() => {
        this.$refs.payFormRef?.resetValidation();
        this.syncPayDatePickerPage();
      });
    },
    async createBankNameIfNew() {
      const search = (this.bankNameSearch || '').trim();
      if (!search) return;
      // Check if already exists (case-insensitive)
      const existing = this.bankNameStore.list.find(b => b.name.toLowerCase() === search.toLowerCase());
      if (existing) {
        this.payForm.bank_name = existing.name;
        this.bankNameSearch = '';
        this.$nextTick(() => { this.$refs.bankNameInput?.blur(); });
        return;
      }
      try {
        const created = await this.bankNameStore.create(search);
        this.payForm.bank_name = created.name;
        this.bankNameSearch = '';
        this.triggerSummarySnackbar(this.$t('bank_name_created'), created.name, 'success');
        this.$nextTick(() => { this.$refs.bankNameInput?.blur(); });
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error'), this.extractApiError(e), 'error');
      }
    },
    async editPayment(p) {
      if (this.isClosed) return;
      this.payForm = {
        date: normalizeYmd(p.date) || null,
        supplier_id: p.supplier_id,
        supplier_invoice_id: p.supplier_invoice_id || null,
        payment_type: p.payment_type,
        amount: p.amount,
        reference: p.reference || '',
        bank_name: p.bank_name || '',
        due_date: normalizeYmd(p.due_date) || null,
        notes: p.notes || '',
      };
      this.editId = p.id;
      this.showPayForm = true;
      this.syncPayDatePickerPage();
      await this.fetchSupplierInvoices();
      if (p.supplier_invoice_id && p.supplier_invoice && !this.supplierInvoices.some(i => Number(i.id) === Number(p.supplier_invoice_id))) {
        this.supplierInvoices = [p.supplier_invoice, ...this.supplierInvoices];
      }
      this.$nextTick(() => {
        this.$refs.payFormRef?.resetValidation();
        this.syncPayDatePickerPage();
      });
    },
    async savePayment() {
      if (this.isClosed) return;
      if (this.$refs.payFormRef) {
        const res = await this.$refs.payFormRef.validate();
        if (res && res.valid === false) return;
      }
      if (!this.payForm.supplier_id || !this.payForm.amount || Number(this.payForm.amount) <= 0 || !this.payForm.date) return;
      this.saving = true;
      try {
        const payload = {
          ...this.payForm,
          supplier_invoice_id: this.payForm.supplier_invoice_id || null,
          due_date: this.payForm.due_date || null,
          bank_name: this.payForm.bank_name || null,
          reference: this.payForm.reference || null,
          notes: this.payForm.notes || null,
        };
        const sName = this.supplierName(payload.supplier_id);
        const amtStr = `${this.main.formatDisplayNumber(payload.amount)} ${this.main.currency}`;
        let saved;
        const wasEdit = Boolean(this.editId);
        if (wasEdit) {
          saved = await this.store.updatePayment(this.editId, payload);
          this.triggerSummarySnackbar(this.$t('payment_updated'), `${sName} • ${amtStr}`, 'success');
        } else {
          saved = await this.store.createPayment(payload);
          this.triggerSummarySnackbar(this.$t('payment_created'), `${sName} • ${amtStr}`, 'success');
        }
        if (saved && saved.id) {
          mitt.emit('model-changed', {
            model: 'SupplierPayment',
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(saved.id),
            record_data: saved,
            _local: true,
          });
          if (saved.supplier_invoice_id) {
            const refreshedInv = await this._fetchSingleYearInvoice(saved.supplier_invoice_id);
            if (refreshedInv) {
              const idx = this.yearInvoices.findIndex(i => Number(i.id) === Number(refreshedInv.id));
              if (idx !== -1) this.yearInvoices.splice(idx, 1, refreshedInv);
            }
          }
        }
        const savedMonth = this.getMonthFromYmd(saved?.date || payload.date, this.currentYear);
        if (savedMonth >= 1 && savedMonth <= 12 && !this.expandedMonths[savedMonth]) {
          this.expandedMonths = { ...this.expandedMonths, [savedMonth]: true };
        }
        this.showPayForm = false;
        this.resetPayForm();
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error'), this.extractApiError(e), 'error');
      }
      this.saving = false;
    },
    // === Invoices Multi-Selection Methods ===
    isInvoiceSelected(id) {
      return this.selectedInvoices.includes(id);
    },
    toggleInvoice(id) {
      const idx = this.selectedInvoices.indexOf(id);
      if (idx > -1) {
        this.selectedInvoices.splice(idx, 1);
      } else {
        this.selectedInvoices.push(id);
      }
    },
    isAllInvoicesMonthSelected(mNum) {
      const monthInvs = this.invoicesByMonth[mNum] || [];
      if (!monthInvs.length) return false;
      return monthInvs.every(inv => this.selectedInvoices.includes(inv.id));
    },
    isSomeInvoicesMonthSelected(mNum) {
      const monthInvs = this.invoicesByMonth[mNum] || [];
      if (!monthInvs.length) return false;
      const count = monthInvs.filter(inv => this.selectedInvoices.includes(inv.id)).length;
      return count > 0 && count < monthInvs.length;
    },
    toggleAllInvoicesMonth(mNum) {
      const monthInvs = this.invoicesByMonth[mNum] || [];
      if (!monthInvs.length) return;
      const allSelected = this.isAllInvoicesMonthSelected(mNum);
      const ids = monthInvs.map(i => i.id);
      if (allSelected) {
        this.selectedInvoices = this.selectedInvoices.filter(id => !ids.includes(id));
      } else {
        const toAdd = ids.filter(id => !this.selectedInvoices.includes(id));
        this.selectedInvoices = [...this.selectedInvoices, ...toAdd];
      }
    },
    getSelectedInvoicesCountMonth(mNum) {
      const monthInvs = this.invoicesByMonth[mNum] || [];
      return monthInvs.filter(i => this.selectedInvoices.includes(i.id)).length;
    },
    getSelectedInvoicesTotalMonth(mNum) {
      const monthInvs = this.invoicesByMonth[mNum] || [];
      return monthInvs
        .filter(i => this.selectedInvoices.includes(i.id))
        .reduce((acc, i) => acc + this.getEffectiveInvoiceAmount(i), 0);
    },
    viewSelectedInvoices(mNum) {
      const monthInvs = this.invoicesByMonth[mNum] || [];
      let ids = monthInvs.filter(i => this.selectedInvoices.includes(i.id)).map(i => i.id);
      if (!ids.length) ids = this.selectedInvoices;
      if (!ids.length) return;
      this.$router.push({ name: 'view_supplier_invoice', query: { ids } });
    },

    // === Payments Multi-Selection Methods ===
    isPaymentSelected(id) {
      return this.selectedPayments.includes(id);
    },
    togglePayment(id) {
      const idx = this.selectedPayments.indexOf(id);
      if (idx > -1) {
        this.selectedPayments.splice(idx, 1);
      } else {
        this.selectedPayments.push(id);
      }
      this.selected = [...this.selectedPayments];
    },
    isAllPaymentsMonthSelected(mNum) {
      const monthPays = this.paymentsByMonth[mNum] || [];
      if (!monthPays.length) return false;
      return monthPays.every(p => this.selectedPayments.includes(p.id));
    },
    isSomePaymentsMonthSelected(mNum) {
      const monthPays = this.paymentsByMonth[mNum] || [];
      if (!monthPays.length) return false;
      const count = monthPays.filter(p => this.selectedPayments.includes(p.id)).length;
      return count > 0 && count < monthPays.length;
    },
    toggleAllPaymentsMonth(mNum) {
      const monthPays = this.paymentsByMonth[mNum] || [];
      if (!monthPays.length) return;
      const allSelected = this.isAllPaymentsMonthSelected(mNum);
      const ids = monthPays.map(p => p.id);
      if (allSelected) {
        this.selectedPayments = this.selectedPayments.filter(id => !ids.includes(id));
      } else {
        const toAdd = ids.filter(id => !this.selectedPayments.includes(id));
        this.selectedPayments = [...this.selectedPayments, ...toAdd];
      }
      this.selected = [...this.selectedPayments];
    },
    getSelectedPaymentsCountMonth(mNum) {
      const monthPays = this.paymentsByMonth[mNum] || [];
      return monthPays.filter(p => this.selectedPayments.includes(p.id)).length;
    },
    getSelectedPaymentsTotalMonth(mNum) {
      const monthPays = this.paymentsByMonth[mNum] || [];
      return monthPays
        .filter(p => this.selectedPayments.includes(p.id))
        .reduce((acc, p) => acc + (parseFloat(p.amount) || 0), 0);
    },
    getSelectedPaymentsTotal() {
      if (this.deleteBulk) {
        return this.store.payments
          .filter(p => this.selected.includes(p.id))
          .reduce((acc, p) => acc + (parseFloat(p.amount) || 0), 0);
      }
      const single = this.store.payments.find(p => Number(p.id) === Number(this.deleteId));
      return single ? (parseFloat(single.amount) || 0) : 0;
    },
    confirmDelete(id) {
      if (this.isClosed) return;
      this.deleteId = id;
      this.deleteBulk = false;
      this.deleteDialog = true;
    },
    confirmBulkDelete() {
      if (this.isClosed) return;
      this.deleteBulk = true;
      this.deleteDialog = true;
    },
    confirmBulkDeleteMonth(mNum) {
      if (this.isClosed) return;
      const monthPays = this.paymentsByMonth[mNum] || [];
      const ids = monthPays.filter(p => this.selectedPayments.includes(p.id)).map(p => p.id);
      if (!ids.length) return;
      this.selected = ids;
      this.deleteBulk = true;
      this.deleteDialog = true;
    },
    async execDelete() {
      if (this.isClosed) return;
      this.deleting = true;
      try {
        const ids = (this.deleteBulk ? [...this.selected] : [this.deleteId]).map(Number).filter(Boolean);
        const affectedPayments = this.store.payments.filter(p => ids.includes(Number(p.id)));
        await this.store.deletePayments(ids);
        this.triggerSummarySnackbar(this.$t('payment_deleted'), `${ids.length} ${this.$t('payments').toLowerCase()}`, 'success');
        this.selectedPayments = this.selectedPayments.filter(id => !ids.includes(Number(id)));
        this.selected = [...this.selectedPayments];
        this.deleteDialog = false;
        ids.forEach(id => {
          const p = affectedPayments.find(x => Number(x.id) === id);
          mitt.emit('model-changed', {
            model: 'SupplierPayment',
            action: 'deleted',
            record_id: id,
            record_data: p ? { id, supplier_invoice_id: p.supplier_invoice_id } : { id },
            _local: true,
          });
        });
        const invIds = [...new Set(affectedPayments.map(p => p.supplier_invoice_id).filter(Boolean))];
        for (const invId of invIds) {
          const refreshedInv = await this._fetchSingleYearInvoice(invId);
          if (refreshedInv) {
            const idx = this.yearInvoices.findIndex(i => Number(i.id) === Number(refreshedInv.id));
            if (idx !== -1) this.yearInvoices.splice(idx, 1, refreshedInv);
          }
        }
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error'), this.extractApiError(e), 'error');
      }
      this.deleting = false;
    },
    async doCloseYear() {
      this.closingYear = true;
      const y = Number(this.currentYear);
      try {
        await this.store.closeYear(y);
        this.store.invalidateYearCache(y + 1);
        this.triggerSummarySnackbar(this.$t('year_closed_success', { year: y }), '', 'success');
        this.closeYearDialog = false;
        mitt.emit('model-changed', {
          model: 'FiscalYearClosing',
          action: 'created',
          record_data: { year: y },
          _local: true,
        });
        await this.loadYear(true);
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error'), this.extractApiError(e), 'error');
      }
      this.closingYear = false;
    },
    async doReopenYear() {
      if (!this.store.currentClosing) return;
      this.reopening = true;
      const y = Number(this.currentYear);
      const closingId = this.store.currentClosing.id;
      try {
        await this.store.reopenYear(closingId);
        this.store.invalidateYearCache(y + 1);
        this.triggerSummarySnackbar(this.$t('year_reopened_success', { year: y }), '', 'success');
        this.reopenDialog = false;
        mitt.emit('model-changed', {
          model: 'FiscalYearClosing',
          action: 'deleted',
          record_id: closingId,
          record_data: { year: y },
          _local: true,
        });
        await this.loadYear(true);
      } catch (e) {
        console.error(e);
        this.triggerSummarySnackbar(this.$t('error'), this.extractApiError(e), 'error');
      }
      this.reopening = false;
    },
    toggleMonth(m) {
      this.expandedMonths = { ...this.expandedMonths, [m]: !this.expandedMonths[m] };
    },
    isFutureMonth(monthNum) {
      if (this.currentYear < this.currentMonth.year) return false;
      if (this.currentYear > this.currentMonth.year) return true;
      return monthNum > this.currentMonth.month;
    },
    cumulativeBalance(monthNum) {
      // Carry forward from previous year + cumulative balance up to this month
      let total = this.totalCarryForward;
      for (let m = 1; m <= monthNum; m++) {
        total += this.monthTotals[m].balance;
      }
      return total;
    },
    viewInvoiceSource(inv) {
      this.$router.push({ name: 'view_supplier_invoice', query: { ids: [inv.id] } });
    },
    fmtDate(d) {
      if (!d) return '-';
      return this.main.formateDate(d);
    },
    paymentTypeLabel(type) {
      const found = this.paymentTypes.find(t => t.value === type);
      return found ? found.title : type;
    },
    supplierName(id) {
      return this.store.suppliers[id] || this.suppliers.find(s => Number(s.id) === Number(id))?.name || '-';
    },
    exportExcel() {
      const wb = XLSX.utils.book_new();
      const t = (k) => this.$t(k);
      const fmt = (v) => Number(v || 0);
      const r2 = v => Math.round(v * 100) / 100;

      // Supplier name(s) for filename
      const supNames = this.selectedSupplierIds.length
        ? this.suppliers.filter(s => this.selectedSupplierIds.includes(s.id)).map(s => s.name).join('_')
        : 'all';

      // -- Sheet 1: Month × Supplier breakdown --
      const rows = [];
      for (let m = 1; m <= 12; m++) {
        const mLabel = this.months[m - 1].label;
        const invBySup = {}, payBySup = {};

        (this.invoicesByMonth[m] || []).forEach(inv => {
          const sups = this.getInvoiceSuppliers(inv);
          const sId = sups[0]?.id || inv.supplier_id;
          const sName = sups.map(s => s.name).join(', ') || inv._supplierNames || '-';
          if (sId) { if (!invBySup[sId]) invBySup[sId] = { name: sName, total: 0 }; invBySup[sId].total += this.getEffectiveInvoiceAmount(inv); }
        });
        (this.paymentsByMonth[m] || []).forEach(p => {
          if (!payBySup[p.supplier_id]) payBySup[p.supplier_id] = { name: p._supplierName, total: 0 };
          payBySup[p.supplier_id].total += fmt(p.amount);
        });

        // Build per-supplier carry forward for this month
        const cfBySup = {};
        (this.filteredYearSummary || []).forEach(s => {
          cfBySup[s.supplier_id] = Number(s.carry_forward || 0);
        });
        for (let pm = 1; pm < m; pm++) {
          const pInv = {}, pPay = {};
          (this.invoicesByMonth[pm] || []).forEach(inv => {
            const sId = this.getInvoiceSuppliers(inv)[0]?.id || inv.supplier_id;
            if (sId) { if (!pInv[sId]) pInv[sId] = 0; pInv[sId] += this.getEffectiveInvoiceAmount(inv); }
          });
          (this.paymentsByMonth[pm] || []).forEach(p => {
            pPay[p.supplier_id] = (pPay[p.supplier_id] || 0) + fmt(p.amount);
          });
          new Set([...Object.keys(pInv), ...Object.keys(pPay)]).forEach(sid => {
            cfBySup[sid] = (cfBySup[sid] || 0) + (pInv[sid] || 0) - (pPay[sid] || 0);
          });
        }

        const allIds = new Set([...Object.keys(invBySup), ...Object.keys(payBySup), ...Object.keys(cfBySup)]);
        allIds.forEach(sid => {
          const cf = cfBySup[sid] || 0;
          const inv = invBySup[sid]?.total || 0;
          const pay = payBySup[sid]?.total || 0;
          const bal = cf + inv - pay;
          const name = invBySup[sid]?.name || payBySup[sid]?.name || this.suppliers.find(s => s.id == sid)?.name || '-';
          rows.push({
            [t('month')]: mLabel,
            [t('suppliers')]: name,
            [t('carry_forward')]: r2(cf),
            [t('supplier_invoices')]: r2(inv),
            [t('payments')]: r2(pay),
            [t('outstanding_balance')]: r2(bal),
          });
        });
      }
      // Totals row
      rows.push({
        [t('month')]: t('total'),
        [t('suppliers')]: '',
        [t('carry_forward')]: r2(this.totalCarryForward),
        [t('supplier_invoices')]: r2(this.totalInvoices),
        [t('payments')]: r2(this.totalPayments),
        [t('outstanding_balance')]: r2(this.totalBalance),
      });
      const sheetTitle = supNames !== 'all' ? supNames + ' - ' + this.currentYear : t('year_summary');
      XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(rows), sheetTitle.substring(0, 31));

      XLSX.writeFile(wb, `supplier_settlement_${supNames.replace(/\s+/g, '_')}_${this.currentYear}.xlsx`);
    },
    exportMonthExcel(monthNum, monthLabel) {
      const t = (k) => this.$t(k);
      const fmt = (v) => Number(v || 0);
      const mLabel = monthLabel + ' ' + this.currentYear;
      const mTotals = this.monthTotals[monthNum];
      const rows = [];

      // Invoice rows
      (this.invoicesByMonth[monthNum] || []).forEach(inv => {
        rows.push({
          [t('date')]: this.fmtDate(inv.date),
          [t('suppliers')]: inv._supplierNames,
          [t('invoice_tracking_number')]: inv._trackingStr,
          [t('weight')]: fmt(inv.total_weight),
          [t('price')]: this.getEffectiveInvoiceAmount(inv),
          [t('payment_type')]: '',
          [t('payment_reference')]: '',
          [t('payment_amount')]: '',
        });
      });

      // Payment rows
      (this.paymentsByMonth[monthNum] || []).forEach(p => {
        rows.push({
          [t('date')]: this.fmtDate(p.date),
          [t('suppliers')]: p._supplierName,
          [t('invoice_tracking_number')]: '',
          [t('weight')]: '',
          [t('price')]: '',
          [t('payment_type')]: this.paymentTypeLabel(p.payment_type),
          [t('payment_reference')]: p.reference || '',
          [t('payment_amount')]: fmt(p.amount),
        });
      });

      // Totals row
      rows.push({
        [t('date')]: t('total'),
        [t('suppliers')]: '',
        [t('invoice_tracking_number')]: '',
        [t('weight')]: '',
        [t('price')]: fmt(mTotals.invoices),
        [t('payment_type')]: '',
        [t('payment_reference')]: '',
        [t('payment_amount')]: fmt(mTotals.payments),
      });

      const wb = XLSX.utils.book_new();
      const supNames = this.selectedSupplierIds.length
        ? this.suppliers.filter(s => this.selectedSupplierIds.includes(s.id)).map(s => s.name).join('_')
        : '';
      const sheetTitle = supNames ? supNames + ' - ' + mLabel : mLabel;
      XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(rows), sheetTitle.substring(0, 31));
      const fileSupNames = supNames || 'all';
      XLSX.writeFile(wb, `supplier_settlement_${fileSupNames.replace(/\s+/g, '_')}_${monthLabel}-${this.currentYear}.xlsx`);
    },
    openPrintCustomizer() {
      const active = this.activeMonthsList;
      if (active.length) {
        this.printOptions.monthMode = 'active';
        this.printOptions.selectedMonths = [...active];
        this.printOptions.preset = 'active';
      } else {
        this.printOptions.monthMode = 'all';
        this.printOptions.selectedMonths = Array.from({ length: 12 }, (_, i) => i + 1);
        this.printOptions.preset = 'full';
      }
      this.printOptionsDialog = true;
    },
    applyPrintPreset(preset) {
      this.printOptions.preset = preset;
      if (preset === 'full') {
        this.printOptions.monthMode = 'all';
        this.printOptions.selectedMonths = Array.from({ length: 12 }, (_, i) => i + 1);
        this.printOptions.includeHeader = true;
        this.printOptions.includeKpis = true;
        this.printOptions.includeInvoices = true;
        this.printOptions.includePayments = true;
        this.printOptions.includeYearSummary = true;
        this.printOptions.includeAnalytics = true;
        this.printOptions.includeSignatures = true;
      } else if (preset === 'active') {
        this.printOptions.monthMode = 'active';
        const active = this.activeMonthsList;
        this.printOptions.selectedMonths = active.length ? [...active] : [1];
        this.printOptions.includeHeader = true;
        this.printOptions.includeKpis = true;
        this.printOptions.includeInvoices = true;
        this.printOptions.includePayments = true;
        this.printOptions.includeYearSummary = true;
        this.printOptions.includeAnalytics = true;
        this.printOptions.includeSignatures = true;
      } else if (preset === 'summary') {
        this.printOptions.monthMode = 'all';
        this.printOptions.includeHeader = true;
        this.printOptions.includeKpis = true;
        this.printOptions.includeInvoices = false;
        this.printOptions.includePayments = false;
        this.printOptions.includeYearSummary = true;
        this.printOptions.includeAnalytics = true;
        this.printOptions.includeSignatures = true;
      } else if (preset === 'current') {
        const now = new Date();
        const curM = this.currentYear === now.getFullYear() ? (now.getMonth() + 1) : 1;
        this.printOptions.monthMode = 'custom';
        this.printOptions.selectedMonths = [curM];
        this.printOptions.includeHeader = true;
        this.printOptions.includeKpis = true;
        this.printOptions.includeInvoices = true;
        this.printOptions.includePayments = true;
        this.printOptions.includeYearSummary = false;
        this.printOptions.includeAnalytics = false;
        this.printOptions.includeSignatures = true;
      }
    },
    togglePrintMonth(mNum) {
      this.printOptions.monthMode = 'custom';
      this.printOptions.preset = 'custom';
      const idx = this.printOptions.selectedMonths.indexOf(mNum);
      if (idx > -1) {
        if (this.printOptions.selectedMonths.length > 1) {
          this.printOptions.selectedMonths.splice(idx, 1);
        }
      } else {
        this.printOptions.selectedMonths.push(mNum);
        this.printOptions.selectedMonths.sort((a, b) => a - b);
      }
    },
    isPrintMonthSelected(mNum) {
      if (this.printOptions.monthMode === 'all') return true;
      if (this.printOptions.monthMode === 'active') {
        return (this.invoicesByMonth[mNum]?.length > 0 || this.paymentsByMonth[mNum]?.length > 0);
      }
      return this.printOptions.selectedMonths.includes(mNum);
    },
    jumpToMonthInGrid(mNum) {
      this.activeTab = 'balance';
      this.expandedMonths = { ...this.expandedMonths, [mNum]: true };
      this.$nextTick(() => {
        const el = document.getElementById(`month-row-${mNum}`);
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      });
    },
    prepareSettlementPrint() {
      this.openPrintCustomizer();
    },
  },
};
