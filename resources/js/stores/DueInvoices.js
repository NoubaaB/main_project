import { defineStore } from 'pinia';
import axios from 'axios';
import i18n from '@/plugins/i18n';
import { useAuth } from './Auth';

function defaultSummary() {
  return {
    total_count: 0,
    supplier_count: 0,
    client_count: 0,
    supplier_overdue_count: 0,
    supplier_due_today_count: 0,
    client_overdue_count: 0,
    client_due_today_count: 0,
    supplier_total_remaining: 0,
    client_total_remaining: 0,
  };
}

function formatTrackingRef(raw) {
  if (!raw) return '';
  if (Array.isArray(raw.tracking_numbers) && raw.tracking_numbers.length) {
    return raw.tracking_numbers.join(', ');
  }
  if (typeof raw.tracking_numbers === 'string' && raw.tracking_numbers.trim()) {
    return raw.tracking_numbers.trim();
  }
  if (raw.tracking_number) return String(raw.tracking_number);
  if (raw.tracking) return String(raw.tracking);
  if (raw.reference) return String(raw.reference);
  if (raw.invoice_number) return String(raw.invoice_number);
  return raw.id ? `#${raw.id}` : '';
}

function normalizeDueInvoice(raw, kind) {
  if (!raw || typeof raw !== 'object') return null;
  const partnerObj = kind === 'supplier' ? raw.supplier : raw.client;
  const totalAmount = Number(
    raw.effective_total_amount ?? raw.total_ttc ?? raw.total_price ?? 0
  );
  const paidAmount = Number(raw.paid_amount ?? 0);
  const remainingAmount = Number(
    raw.remaining_amount ?? Math.max(0, totalAmount - paidAmount)
  );
  const daysOverdue = Number(raw.days_overdue ?? 0);
  const daysUntilDue = Number(raw.days_until_due ?? 0);
  const effectiveDueDate = raw.effective_due_date || raw.due_date || null;

  return {
    ...raw,
    kind,
    id: raw.id,
    trackingNumbers: formatTrackingRef(raw),
    partnerId:
      raw.partner_id ??
      (kind === 'supplier' ? raw.supplier_id : raw.client_id) ??
      partnerObj?.id ??
      null,
    partnerName:
      raw.partner_name ??
      (kind === 'supplier' ? raw.supplier_name : raw.client_name) ??
      partnerObj?.name ??
      '-',
    rib:
      raw.partner_rib ??
      raw.rib ??
      partnerObj?.rib ??
      '',
    bankName:
      raw.partner_bank_name ??
      raw.bank_name ??
      partnerObj?.bank_name ??
      '',
    bankAgency:
      raw.partner_bank_agency ??
      raw.bank_agency ??
      partnerObj?.bank_agency ??
      '',
    iban:
      raw.partner_iban ??
      raw.iban ??
      partnerObj?.iban ??
      '',
    swiftCode:
      raw.partner_swift_code ??
      raw.swift_code ??
      partnerObj?.swift_code ??
      '',
    issueDate: raw.date ? String(raw.date).slice(0, 10) : '',
    dueDate: effectiveDueDate ? String(effectiveDueDate).slice(0, 10) : '',
    paymentDelayDays: Number(
      raw.effective_payment_delay_days ??
      raw.payment_delay_days ??
      partnerObj?.payment_delay_days ??
      0
    ),
    totalAmount,
    paidAmount,
    remainingAmount,
    settlementStatus:
      raw.settlement_status ||
      (daysOverdue > 0 ? 'overdue' : 'due_today'),
    daysOverdue,
    daysUntilDue,
    paymentOrdersCount: Number(raw.payment_orders_count ?? 0),
  };
}

export const useDueInvoices = defineStore('dueInvoices', {
  state: () => ({
    loading: false,
    checking: false,
    loadedOnce: false,
    lastFetchedAt: null,
    summary: defaultSummary(),
    supplierInvoices: [],
    clientInvoices: [],
    dialogOpen: false,
    activeTab: 'all',

    // Top alert banner snackbar on app access / live alerts
    bannerSnackbar: {
      show: false,
      dismissed: false,
      title: '',
      message: '',
      count: 0,
      supplierCount: 0,
      clientCount: 0,
    },

    // Rule 5 Summary Snackbar with countdown bar
    summarySnackbar: {
      show: false,
      type: 'warning',
      kind: 'supplier',
      color: '#E65100',
      icon: 'mdi-calendar-alert',
      title: '',
      reference: '',
      partnerName: '',
      dueDate: '',
      daysOverdue: 0,
      amount: null,
      statusLabel: '',
      invoiceId: null,
      orderId: null,
      timer: null,
      progress: 100,
    },

    _refreshTimer: null,
  }),

  getters: {
    hasAnyAccess() {
      const auth = useAuth();
      if (!auth.is_auth) return false;
      return (
        auth.hasPermission('supplier_invoices.view') ||
        auth.hasPermission('supplier_invoices.settlement') ||
        auth.hasPermission('client_invoices.view') ||
        auth.hasPermission('client_invoices.settlement')
      );
    },

    allDueInvoices(state) {
      const combined = [
        ...(state.supplierInvoices || []),
        ...(state.clientInvoices || []),
      ];
      return combined.sort((a, b) => {
        if ((b.daysOverdue || 0) !== (a.daysOverdue || 0)) {
          return (b.daysOverdue || 0) - (a.daysOverdue || 0);
        }
        return String(a.dueDate || '').localeCompare(String(b.dueDate || ''));
      });
    },

    hasDueInvoices: (state) => (state.summary?.total_count || 0) > 0,
  },

  actions: {
    async checkOnAppAccess(force = false) {
      const auth = useAuth();
      if (!auth.is_auth) return;

      const hasPerm =
        auth.hasPermission('supplier_invoices.view') ||
        auth.hasPermission('supplier_invoices.settlement') ||
        auth.hasPermission('client_invoices.view') ||
        auth.hasPermission('client_invoices.settlement');

      if (!hasPerm) {
        this.summary = defaultSummary();
        this.supplierInvoices = [];
        this.clientInvoices = [];
        this.bannerSnackbar.show = false;
        return;
      }

      if (!force && this.loadedOnce && this.lastFetchedAt && Date.now() - this.lastFetchedAt < 15000) {
        return;
      }

      this.loading = true;
      try {
        const { data } = await axios.get('/api/invoices/due-alerts');
        this.applyDueAlertsPayload(data);
      } catch (err) {
        console.warn('[DueInvoices] checkOnAppAccess failed:', err);
      } finally {
        this.loading = false;
      }
    },

    applyDueAlertsPayload(data) {
      if (!data || typeof data !== 'object') return;

      const rawSup = Array.isArray(data.supplier_invoices) ? data.supplier_invoices : [];
      const rawCli = Array.isArray(data.client_invoices) ? data.client_invoices : [];

      this.supplierInvoices = rawSup
        .map((item) => normalizeDueInvoice(item, 'supplier'))
        .filter(Boolean);
      this.clientInvoices = rawCli
        .map((item) => normalizeDueInvoice(item, 'client'))
        .filter(Boolean);

      const s = data.summary || {};
      const supplierCount = Number(s.supplier_count ?? this.supplierInvoices.length);
      const clientCount = Number(s.client_count ?? this.clientInvoices.length);
      const totalCount = Number(s.total_count ?? (supplierCount + clientCount));

      this.summary = {
        ...defaultSummary(),
        ...s,
        supplier_count: supplierCount,
        client_count: clientCount,
        total_count: totalCount,
        supplier_total_remaining: Number(
          s.supplier_total_remaining ??
          this.supplierInvoices.reduce((acc, inv) => acc + (inv.remainingAmount || 0), 0)
        ),
        client_total_remaining: Number(
          s.client_total_remaining ??
          this.clientInvoices.reduce((acc, inv) => acc + (inv.remainingAmount || 0), 0)
        ),
      };

      this.loadedOnce = true;
      this.lastFetchedAt = Date.now();

      const t = i18n.global.t;
      if (this.summary.total_count > 0 && !this.bannerSnackbar.dismissed) {
        this.bannerSnackbar.show = true;
        this.bannerSnackbar.count = this.summary.total_count;
        this.bannerSnackbar.supplierCount = this.summary.supplier_count;
        this.bannerSnackbar.clientCount = this.summary.client_count;
        this.bannerSnackbar.title = t('due_invoices_alert_title');
        this.bannerSnackbar.message = t('due_invoices_alert_desc', { count: this.summary.total_count });
      } else if (this.summary.total_count === 0) {
        this.bannerSnackbar.show = false;
        this.bannerSnackbar.count = 0;
        this.bannerSnackbar.supplierCount = 0;
        this.bannerSnackbar.clientCount = 0;
      }
    },

    async triggerManualCheck() {
      const auth = useAuth();
      if (!auth.is_auth || this.checking) return;

      this.checking = true;
      const t = i18n.global.t;
      try {
        const { data } = await axios.post('/api/invoices/check-due-alerts');
        if (data && (data.summary || data.supplier_invoices || data.client_invoices)) {
          this.applyDueAlertsPayload(data);
        } else {
          await this.checkOnAppAccess(true);
        }

        const total = this.summary.total_count || 0;
        const createdAlerts = Number(data?.notifications_created ?? data?.created_count ?? 0);
        this.triggerSummarySnackbar({
          type: total > 0 ? 'warning' : 'success',
          kind: 'check',
          color: total > 0 ? '#E65100' : '#2E7D32',
          icon: total > 0 ? 'mdi-calendar-alert' : 'mdi-check-decagram',
          title: t('due_alerts_check_completed'),
          reference: total > 0
            ? t('due_invoices_count_pill', { count: total })
            : t('all_invoices_settled'),
          partnerName: createdAlerts > 0
            ? t('new_due_alerts_dispatched', { count: createdAlerts })
            : '',
          amount: total > 0
            ? (this.summary.supplier_total_remaining + this.summary.client_total_remaining)
            : null,
        });
      } catch (err) {
        console.error('[DueInvoices] triggerManualCheck failed:', err);
        this.triggerSummarySnackbar({
          type: 'error',
          kind: 'error',
          color: '#D32F2F',
          icon: 'mdi-alert-circle',
          title: t('error'),
          partnerName: err.response?.data?.message || t('action_failed'),
        });
      } finally {
        this.checking = false;
      }
    },

    openDialog(tab = 'all') {
      this.activeTab = tab || 'all';
      this.dialogOpen = true;
      this.bannerSnackbar.show = false;
      this.checkOnAppAccess(true);
    },

    closeDialog() {
      this.dialogOpen = false;
    },

    dismissBanner() {
      this.bannerSnackbar.show = false;
      this.bannerSnackbar.dismissed = true;
    },

    triggerSummarySnackbar(opts = {}) {
      if (this.summarySnackbar.timer) {
        clearInterval(this.summarySnackbar.timer);
      }

      this.summarySnackbar = {
        show: true,
        type: opts.type || 'warning',
        kind: opts.kind || 'supplier',
        color: opts.color || '#E65100',
        icon: opts.icon || 'mdi-calendar-alert',
        title: opts.title || '',
        reference: opts.reference || '',
        partnerName: opts.partnerName || '',
        dueDate: opts.dueDate || '',
        daysOverdue: Number(opts.daysOverdue ?? 0),
        amount: opts.amount !== undefined ? opts.amount : null,
        statusLabel: opts.statusLabel || '',
        invoiceId: opts.invoiceId || null,
        orderId: opts.orderId || null,
        timer: null,
        progress: 100,
      };

      const duration = 7000;
      const interval = 70;
      const step = (interval / duration) * 100;

      this.summarySnackbar.timer = setInterval(() => {
        this.summarySnackbar.progress = Math.max(0, this.summarySnackbar.progress - step);
        if (this.summarySnackbar.progress <= 0) {
          clearInterval(this.summarySnackbar.timer);
          this.summarySnackbar.timer = null;
          this.summarySnackbar.show = false;
        }
      }, interval);
    },

    closeSummarySnackbar() {
      if (this.summarySnackbar.timer) {
        clearInterval(this.summarySnackbar.timer);
        this.summarySnackbar.timer = null;
      }
      this.summarySnackbar.show = false;
    },

    scheduleDebouncedRefresh() {
      if (this._refreshTimer) {
        clearTimeout(this._refreshTimer);
      }
      this._refreshTimer = setTimeout(() => {
        this._refreshTimer = null;
        this.checkOnAppAccess(true);
      }, 350);
    },

    handleRealtimeEvent(eventData) {
      if (!eventData || typeof eventData !== 'object') return;
      const auth = useAuth();
      if (!auth.is_auth) return;

      const model = eventData.model;
      const action = eventData.action;
      const recordData = eventData.record_data || {};
      const isOwnAction = Boolean(
        eventData.actor_id && auth.user?.id && eventData.actor_id === auth.user.id
      );
      const t = i18n.global.t;

      const relevantModels = new Set([
        'SupplierInvoiceDue',
        'ClientInvoiceDue',
        'SupplierInvoice',
        'ClientInvoice',
        'SupplierPayment',
        'ClientPayment',
        'SupplierPaymentOrder',
      ]);

      const isPartnerDelayChange =
        (model === 'Supplier' || model === 'Client') &&
        recordData.payment_delay_days !== undefined;

      if (!relevantModels.has(model) && !isPartnerDelayChange) {
        return;
      }

      // Always debounce-refresh cached due alerts list & summary
      this.scheduleDebouncedRefresh();

      // Due / Overdue invoice real-time alert
      if ((model === 'SupplierInvoiceDue' || model === 'ClientInvoiceDue') && action !== 'deleted') {
        const isSupplier = model === 'SupplierInvoiceDue';
        const allowed = isSupplier
          ? (auth.hasPermission('supplier_invoices.view') || auth.hasPermission('supplier_invoices.settlement'))
          : (auth.hasPermission('client_invoices.view') || auth.hasPermission('client_invoices.settlement'));

        if (!allowed) return;

        const daysOverdue = Number(recordData.days_overdue ?? 0);
        const ref = formatTrackingRef(recordData) || `#${recordData.invoice_id || eventData.record_id || ''}`;
        const partnerName =
          recordData.partner_name ||
          recordData.supplier_name ||
          recordData.client_name ||
          '';
        const remaining =
          recordData.remaining_amount ??
          recordData.total_ttc ??
          recordData.total_price ??
          recordData.price ??
          null;

        this.triggerSummarySnackbar({
          type: daysOverdue > 0 ? 'error' : 'warning',
          kind: isSupplier ? 'supplier' : 'client',
          color: isSupplier ? '#E65100' : '#00838F',
          icon: daysOverdue > 0 ? 'mdi-calendar-alert' : 'mdi-clock-alert-outline',
          title: daysOverdue > 0 ? t('invoice_overdue_alert_title') : t('invoice_due_today_alert_title'),
          reference: ref,
          partnerName,
          dueDate: recordData.effective_due_date || recordData.due_date || '',
          daysOverdue,
          amount: remaining,
          invoiceId: recordData.invoice_id || eventData.record_id || null,
        });

        if (!this.bannerSnackbar.dismissed) {
          this.bannerSnackbar.show = true;
        }
        return;
      }

      // Payment Order / Payment real-time Summary Snackbar for other users (Rule 5)
      if (!isOwnAction && model === 'SupplierPaymentOrder') {
        const allowed =
          auth.hasPermission('supplier_invoices.view') ||
          auth.hasPermission('supplier_invoices.settlement');
        if (!allowed) return;

        const orderNum = recordData.order_number || `#${eventData.record_id}`;
        const actionTitleMap = {
          created: t('payment_order_created_title'),
          updated: t('payment_order_updated_title'),
          deleted: t('payment_order_deleted_title'),
        };

        this.triggerSummarySnackbar({
          type: action === 'deleted' ? 'warning' : 'success',
          kind: 'payment_order',
          color: '#E65100',
          icon: 'mdi-bank-transfer-out',
          title: actionTitleMap[action] || t('payment_order_updated_title'),
          reference: orderNum,
          partnerName: recordData.beneficiary_name || eventData.user_name || '',
          amount: recordData.total_amount ?? null,
          statusLabel: recordData.status ? t(`payment_order_status_${recordData.status}`) : '',
          orderId: eventData.record_id || recordData.id || null,
        });
        return;
      }

      if (!isOwnAction && (model === 'SupplierPayment' || model === 'ClientPayment') && action === 'created') {
        const isSupPay = model === 'SupplierPayment';
        const allowed = isSupPay
          ? (auth.hasPermission('supplier_invoices.view') || auth.hasPermission('supplier_invoices.settlement'))
          : (auth.hasPermission('client_invoices.view') || auth.hasPermission('client_invoices.settlement'));
        if (!allowed) return;

        this.triggerSummarySnackbar({
          type: 'success',
          kind: isSupPay ? 'supplier' : 'client',
          color: isSupPay ? '#E65100' : '#00838F',
          icon: 'mdi-cash-check',
          title: isSupPay ? t('supplier_payment_recorded') : t('client_payment_recorded'),
          reference: formatTrackingRef(recordData) || recordData.reference || '',
          partnerName: recordData.supplier_name || recordData.client_name || eventData.user_name || '',
          amount: recordData.amount ?? null,
        });
      }
    },

    resetOnLogout() {
      if (this._refreshTimer) {
        clearTimeout(this._refreshTimer);
        this._refreshTimer = null;
      }
      this.closeSummarySnackbar();
      this.summary = defaultSummary();
      this.supplierInvoices = [];
      this.clientInvoices = [];
      this.loadedOnce = false;
      this.lastFetchedAt = null;
      this.dialogOpen = false;
      this.bannerSnackbar = {
        show: false,
        dismissed: false,
        title: '',
        message: '',
        count: 0,
        supplierCount: 0,
        clientCount: 0,
      };
    },
  },
});
