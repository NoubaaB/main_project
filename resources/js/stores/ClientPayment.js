import { defineStore } from 'pinia';
import axios from 'axios';
import { gqlGetClientPayments, gqlGetClientBalance, gqlGetClientYearSummary } from '@/services/appGraphql.js';
import {
  normalizeYmd,
  extractWsPayload,
  patchUnscopedList,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';
import { useClientInvoice } from './ClientInvoice';
import { useClient } from './Client';

const _wsEventResultCache = new WeakMap();
const _inFlightPayments = new Map();
const _inFlightBalance = new Map();
const _inFlightSummary = new Map();
let _inFlightClosings = null;

const _seqPayments = new Map();
const _seqBalance = new Map();
const _seqSummary = new Map();
let _seqClosings = 0;

function extractStoreErrorMessage(err) {
  const data = err?.response?.data;
  if (data) {
    if (data.errors && typeof data.errors === 'object') {
      const firstKey = Object.keys(data.errors)[0];
      const firstVal = firstKey ? data.errors[firstKey] : null;
      if (Array.isArray(firstVal) && firstVal[0]) return String(firstVal[0]);
      if (typeof firstVal === 'string' && firstVal) return firstVal;
    }
    if (typeof data.message === 'string' && data.message.trim()) {
      return data.message.trim();
    }
  }
  return err?.message || 'Error';
}

export const useClientPayment = defineStore('clientPayment', {
  state: () => ({
    payments: [],
    balance: [],
    clients: {},
    yearSummary: [],
    closings: [],
    currentClosing: null,
    carryForwardTotal: 0,
    currentYear: new Date().getFullYear(),
    loading: false,
    balanceLoading: false,
    summaryLoading: false,
    loadedYears: {},
    activePaymentsYear: null,
    activeBalanceYear: null,
    activeSummaryYear: null,
    closingsLoaded: false,
    closingsSeq: null,
    loadError: null,
    _yearCache: {},
  }),
  actions: {
    _enrichSummaryPartnerMeta(summaryList) {
      if (!Array.isArray(summaryList)) return [];
      let partnerMap = null;
      try {
        const list = useClient().list || [];
        if (list.length) {
          partnerMap = new Map(list.map((c) => [Number(c.id), c]));
        }
      } catch (e) { /* ignore */ }

      return summaryList.map((row) => {
        const cid = Number(row.client_id ?? row.id ?? 0);
        const partner = partnerMap ? partnerMap.get(cid) : null;
        const name = row.client_name || row.name || partner?.name || this.clients?.[cid] || '—';
        if (cid && name && name !== '—' && !this.clients?.[cid]) {
          this.clients = { ...(this.clients || {}), [cid]: name };
        }
        return {
          ...row,
          client_id: cid || row.client_id,
          client_name: name,
          enable_plafond: row.enable_plafond !== undefined ? Boolean(row.enable_plafond) : Boolean(partner?.enable_plafond),
          plafond_amount: row.plafond_amount !== undefined
            ? (row.plafond_amount !== null ? Number(row.plafond_amount) : null)
            : (partner?.plafond_amount !== null && partner?.plafond_amount !== undefined ? Number(partner.plafond_amount) : null),
          block_on_plafond: row.block_on_plafond !== undefined ? Boolean(row.block_on_plafond) : Boolean(partner?.block_on_plafond),
          plafond_mode: row.plafond_mode || partner?.plafond_mode || 'monthly',
        };
      });
    },
    _ensureYearCache(year) {
      if (!this._yearCache[year]) {
        this._yearCache[year] = {};
      }
      return this._yearCache[year];
    },
    _ensureLoadedYearMeta(year) {
      if (!this.loadedYears[year]) {
        this.loadedYears[year] = {
          payments: false,
          balance: false,
          summary: false,
          paymentsSeq: 0,
          balanceSeq: 0,
          summarySeq: 0,
        };
      }
      return this.loadedYears[year];
    },
    _adjustSummaryAndBalance(year, partnerId, dateVal, deltaAmount, deltaCount, partnerName = null) {
      const targetYear = Number(year);
      const cid = Number(partnerId || 0);
      if (!cid) return;
      const amt = Number(deltaAmount || 0);
      const cnt = Number(deltaCount || 0);
      if (amt === 0 && cnt === 0) return;

      const cacheEntry = this._yearCache[targetYear];
      const summaryArr = targetYear === Number(this.activeSummaryYear)
        ? this.yearSummary
        : cacheEntry?.yearSummary;

      if (Array.isArray(summaryArr)) {
        const sIdx = summaryArr.findIndex((r) => Number(r.client_id) === cid);
        if (sIdx !== -1) {
          const row = summaryArr[sIdx];
          const totalPayments = Math.round((Number(row.total_payments || 0) + amt) * 100) / 100;
          const paymentCount = Math.max(0, Number(row.payment_count || 0) + cnt);
          const cf = Number(row.carry_forward || 0);
          const totalInvoices = Number(row.total_invoices || 0);
          summaryArr.splice(sIdx, 1, {
            ...row,
            total_payments: totalPayments,
            payment_count: paymentCount,
            balance: Math.round((cf + totalInvoices - totalPayments) * 100) / 100,
          });
        } else if (cnt > 0) {
          let partner = null;
          try {
            partner = (useClient().list || []).find((c) => Number(c.id) === cid) || null;
          } catch (e) { /* ignore */ }
          const resolvedName = partnerName || partner?.name || this.clients?.[cid] || '—';
          if (resolvedName !== '—' && !this.clients?.[cid]) {
            this.clients = { ...(this.clients || {}), [cid]: resolvedName };
          }
          summaryArr.push({
            client_id: cid,
            client_name: resolvedName,
            enable_plafond: Boolean(partner?.enable_plafond),
            plafond_amount: partner?.plafond_amount !== null && partner?.plafond_amount !== undefined ? Number(partner.plafond_amount) : null,
            block_on_plafond: Boolean(partner?.block_on_plafond),
            plafond_mode: partner?.plafond_mode || 'monthly',
            carry_forward: 0,
            total_invoices: 0,
            total_payments: Math.round(amt * 100) / 100,
            balance: Math.round(-amt * 100) / 100,
            invoice_count: 0,
            payment_count: cnt,
          });
        }
      }

      const ymd = normalizeYmd(dateVal);
      const monthNum = ymd ? Number(ymd.slice(5, 7)) : 0;
      const balanceArr = targetYear === Number(this.activeBalanceYear)
        ? this.balance
        : cacheEntry?.balance;

      if (Array.isArray(balanceArr) && monthNum >= 1 && monthNum <= 12) {
        const bIdx = balanceArr.findIndex((r) => Number(r.client_id) === cid);
        if (bIdx !== -1) {
          const bRow = balanceArr[bIdx];
          const months = { ...(bRow.months || {}) };
          const curMonth = { ...(months[monthNum] || { invoices: 0, payments: 0, balance: 0 }) };
          curMonth.payments = Math.round((Number(curMonth.payments || 0) + amt) * 100) / 100;
          months[monthNum] = curMonth;
          let running = Number(bRow.carry_forward || 0);
          for (let m = 1; m <= 12; m++) {
            const cell = { ...(months[m] || { invoices: 0, payments: 0, balance: 0 }) };
            running += Number(cell.invoices || 0) - Number(cell.payments || 0);
            cell.balance = Math.round(running * 100) / 100;
            months[m] = cell;
          }
          balanceArr.splice(bIdx, 1, { ...bRow, months });
        }
      }
    },

    async fetchPayments(year, options = {}) {
      const targetYear = Number(year || this.currentYear || new Date().getFullYear());
      const force = typeof options === 'boolean' ? options : Boolean(options?.force);
      const meta = this.loadedYears[targetYear];
      const cached = this._yearCache[targetYear];

      if (!force && meta?.payments && !hasMissedWsSince(meta.paymentsSeq)) {
        if (Number(this.activePaymentsYear) !== targetYear && Array.isArray(cached?.payments)) {
          this.payments = cached.payments;
          this.activePaymentsYear = targetYear;
        }
        return this.payments;
      }

      if (!force && _inFlightPayments.has(targetYear)) {
        return _inFlightPayments.get(targetYear);
      }

      const reqSeq = (_seqPayments.get(targetYear) || 0) + 1;
      _seqPayments.set(targetYear, reqSeq);
      this.loading = true;

      const promise = (async () => {
        try {
          let rows = [];
          try {
            rows = await gqlGetClientPayments(targetYear);
          } catch (gqlErr) {
            console.warn('[ClientPaymentStore] GraphQL fetchPayments failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/client_payments', { params: { year: targetYear } });
            rows = r.data.payments || [];
          }
          if (_seqPayments.get(targetYear) !== reqSeq) {
            return this.payments;
          }
          this.payments = Array.isArray(rows) ? rows : [];
          this.activePaymentsYear = targetYear;
          this._ensureYearCache(targetYear).payments = this.payments;
          const nextMeta = this._ensureLoadedYearMeta(targetYear);
          nextMeta.payments = true;
          nextMeta.paymentsSeq = getWsReconnectSeq();
        } catch (e) {
          console.error(e);
          this.loadError = extractStoreErrorMessage(e);
        } finally {
          if (_seqPayments.get(targetYear) === reqSeq) {
            _inFlightPayments.delete(targetYear);
            this.loading = false;
          }
        }
        return this.payments;
      })();

      _inFlightPayments.set(targetYear, promise);
      return promise;
    },
    async createPayment(data) {
      const r = await axios.post('/api/client_payments', data);
      const payment = r.data.payment;
      if (payment) {
        if (payment.client_id && payment.client?.name) {
          this.clients = { ...(this.clients || {}), [payment.client_id]: payment.client.name };
        }
        const ymd = normalizeYmd(payment.date);
        const payYear = ymd ? Number(ymd.slice(0, 4)) : Number(this.currentYear);
        if (this.activePaymentsYear !== null && Number(this.activePaymentsYear) === payYear) {
          if (!this.payments.some((p) => Number(p.id) === Number(payment.id))) {
            this.payments.unshift(payment);
          }
        } else if (Array.isArray(this._yearCache[payYear]?.payments)) {
          if (!this._yearCache[payYear].payments.some((p) => Number(p.id) === Number(payment.id))) {
            this._yearCache[payYear].payments.unshift(payment);
          }
        }
        this._adjustSummaryAndBalance(payYear, payment.client_id, payment.date, Number(payment.amount || 0), 1, payment.client?.name);
      }
      return payment;
    },
    async updatePayment(id, data) {
      const r = await axios.put(`/api/client_payments/${id}`, data);
      const payment = r.data.payment;
      const numId = Number(id);
      if (payment) {
        if (payment.client_id && payment.client?.name) {
          this.clients = { ...(this.clients || {}), [payment.client_id]: payment.client.name };
        }
        const idx = this.payments.findIndex((p) => Number(p.id) === numId);
        const prev = idx !== -1 ? this.payments[idx] : null;
        const ymd = normalizeYmd(payment.date);
        const payYear = ymd ? Number(ymd.slice(0, 4)) : Number(this.activePaymentsYear || this.currentYear);
        if (prev) {
          this._adjustSummaryAndBalance(this.activePaymentsYear || payYear, prev.client_id, prev.date, -Number(prev.amount || 0), -1);
        }
        if (this.activePaymentsYear !== null && Number(this.activePaymentsYear) === payYear) {
          if (idx !== -1) this.payments.splice(idx, 1, payment);
          else this.payments.unshift(payment);
        } else {
          if (idx !== -1) {
            this.payments.splice(idx, 1);
          }
          if (Array.isArray(this._yearCache[payYear]?.payments)) {
            const cIdx = this._yearCache[payYear].payments.findIndex((p) => Number(p.id) === numId);
            if (cIdx !== -1) this._yearCache[payYear].payments.splice(cIdx, 1, payment);
            else this._yearCache[payYear].payments.unshift(payment);
          }
        }
        this._adjustSummaryAndBalance(payYear, payment.client_id, payment.date, Number(payment.amount || 0), 1, payment.client?.name);
      }
      return payment;
    },
    async deletePayments(ids) {
      const numIds = (Array.isArray(ids) ? ids : [ids]).map(Number).filter((n) => Number.isFinite(n) && n > 0);
      await axios.delete('/api/client_payments', { data: { ids: numIds } });
      const idSet = new Set(numIds);
      for (let i = this.payments.length - 1; i >= 0; i--) {
        const p = this.payments[i];
        if (idSet.has(Number(p.id))) {
          this._adjustSummaryAndBalance(this.activePaymentsYear || this.currentYear, p.client_id, p.date, -Number(p.amount || 0), -1);
          this.payments.splice(i, 1);
        }
      }
    },
    async fetchBalance(year, options = {}) {
      const targetYear = Number(year || this.currentYear || new Date().getFullYear());
      const force = typeof options === 'boolean' ? options : Boolean(options?.force);
      const meta = this.loadedYears[targetYear];
      const cached = this._yearCache[targetYear];

      if (!force && meta?.balance && !hasMissedWsSince(meta.balanceSeq)) {
        if (Number(this.activeBalanceYear) !== targetYear && cached?.balance) {
          this.balance = cached.balance;
          this.clients = cached.clients || {};
          this.carryForwardTotal = cached.carryForwardTotal || 0;
          this.activeBalanceYear = targetYear;
        }
        return this.balance;
      }

      if (!force && _inFlightBalance.has(targetYear)) {
        return _inFlightBalance.get(targetYear);
      }

      const reqSeq = (_seqBalance.get(targetYear) || 0) + 1;
      _seqBalance.set(targetYear, reqSeq);
      this.balanceLoading = true;

      const promise = (async () => {
        try {
          let res;
          try {
            res = await gqlGetClientBalance(targetYear);
          } catch (gqlErr) {
            console.warn('[ClientPaymentStore] GraphQL fetchBalance failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/client_payments/balance', { params: { year: targetYear } });
            res = r.data || {};
          }
          if (_seqBalance.get(targetYear) !== reqSeq) {
            return this.balance;
          }
          this.balance = res.balance || [];
          this.clients = res.clients || {};
          this.carryForwardTotal = res.carry_forward_total || 0;
          this.activeBalanceYear = targetYear;
          const cEntry = this._ensureYearCache(targetYear);
          cEntry.balance = this.balance;
          cEntry.clients = this.clients;
          cEntry.carryForwardTotal = this.carryForwardTotal;
          const nextMeta = this._ensureLoadedYearMeta(targetYear);
          nextMeta.balance = true;
          nextMeta.balanceSeq = getWsReconnectSeq();
        } catch (e) {
          console.error(e);
          this.loadError = extractStoreErrorMessage(e);
        } finally {
          if (_seqBalance.get(targetYear) === reqSeq) {
            _inFlightBalance.delete(targetYear);
            this.balanceLoading = false;
          }
        }
        return this.balance;
      })();

      _inFlightBalance.set(targetYear, promise);
      return promise;
    },
    async fetchYearSummary(year, options = {}) {
      const targetYear = Number(year || this.currentYear || new Date().getFullYear());
      const force = typeof options === 'boolean' ? options : Boolean(options?.force);
      const meta = this.loadedYears[targetYear];
      const cached = this._yearCache[targetYear];

      if (!force && meta?.summary && !hasMissedWsSince(meta.summarySeq)) {
        if (Number(this.activeSummaryYear) !== targetYear && cached?.yearSummary) {
          this.yearSummary = cached.yearSummary;
          this.currentClosing = cached.currentClosing || null;
          this.activeSummaryYear = targetYear;
        }
        return this.yearSummary;
      }

      if (!force && _inFlightSummary.has(targetYear)) {
        return _inFlightSummary.get(targetYear);
      }

      const reqSeq = (_seqSummary.get(targetYear) || 0) + 1;
      _seqSummary.set(targetYear, reqSeq);
      this.summaryLoading = true;

      const promise = (async () => {
        try {
          let res;
          try {
            res = await gqlGetClientYearSummary(targetYear);
          } catch (gqlErr) {
            console.warn('[ClientPaymentStore] GraphQL fetchYearSummary failed, falling back to REST:', gqlErr);
            const r = await axios.get('/api/client_payments/year-summary', { params: { year: targetYear } });
            res = r.data || {};
          }
          if (_seqSummary.get(targetYear) !== reqSeq) {
            return this.yearSummary;
          }
          this.yearSummary = this._enrichSummaryPartnerMeta(res.summary || []);
          this.currentClosing = res.closing || null;
          this.activeSummaryYear = targetYear;
          const cEntry = this._ensureYearCache(targetYear);
          cEntry.yearSummary = this.yearSummary;
          cEntry.currentClosing = this.currentClosing;
          const nextMeta = this._ensureLoadedYearMeta(targetYear);
          nextMeta.summary = true;
          nextMeta.summarySeq = getWsReconnectSeq();
        } catch (e) {
          console.error(e);
          this.loadError = extractStoreErrorMessage(e);
        } finally {
          if (_seqSummary.get(targetYear) === reqSeq) {
            _inFlightSummary.delete(targetYear);
            this.summaryLoading = false;
          }
        }
        return this.yearSummary;
      })();

      _inFlightSummary.set(targetYear, promise);
      return promise;
    },
    async fetchClosings(options = {}) {
      const force = typeof options === 'boolean' ? options : Boolean(options?.force);
      if (!force && this.closingsLoaded && !hasMissedWsSince(this.closingsSeq)) {
        return this.closings;
      }
      if (!force && _inFlightClosings) {
        return _inFlightClosings;
      }

      const reqSeq = ++_seqClosings;
      _inFlightClosings = (async () => {
        try {
          const r = await axios.get('/api/client_fiscal_year_closings');
          if (_seqClosings !== reqSeq) {
            return this.closings;
          }
          this.closings = r.data.closings || [];
          this.closingsLoaded = true;
          this.closingsSeq = getWsReconnectSeq();
        } catch (e) {
          console.error(e);
          this.loadError = extractStoreErrorMessage(e);
        } finally {
          if (_seqClosings === reqSeq) {
            _inFlightClosings = null;
          }
        }
        return this.closings;
      })();

      return _inFlightClosings;
    },
    async closeYear(year) {
      const y = Number(year);
      const r = await axios.post('/api/client_fiscal_year_closings', { year: y });
      this.closingsLoaded = false;
      this.invalidateYearCache(y);
      this.invalidateYearCache(y + 1);
      return r.data.closing;
    },
    async reopenYear(id) {
      const r = await axios.put(`/api/client_fiscal_year_closings/${id}/reopen`);
      this.closingsLoaded = false;
      this.loadedYears = {};
      this._yearCache = {};
      return r.data.closing;
    },
    async refreshAll(year, options = {}) {
      const y = Number(year || this.currentYear);
      this.loadError = null;
      await Promise.all([
        this.fetchPayments(y, options),
        this.fetchBalance(y, options),
        this.fetchYearSummary(y, options),
        this.fetchClosings(options),
      ]);
    },

    /**
     * Surgically apply a `ClientPayment` WS event against the active or cached year.
     */
    handlePaymentWs(d, currentYear = null) {
      const targetYear = Number(currentYear || this.currentYear || new Date().getFullYear());
      if (d && typeof d === 'object') {
        const cachedRes = _wsEventResultCache.get(d);
        if (cachedRes && cachedRes.targetYear === targetYear) {
          return cachedRes.result;
        }
      }

      const { action, recordId, recordData, isBulk } = extractWsPayload(d);

      const finish = (result) => {
        if (d && typeof d === 'object') {
          _wsEventResultCache.set(d, { targetYear, result });
        }
        return result;
      };

      if (isBulk) {
        this.loadedYears = {};
        this._yearCache = {};
        return finish({ changed: false, op: 'bulk', needsFullRefresh: true, yearMatch: true });
      }

      if (action === 'deleted') {
        if (!recordId) return finish({ changed: false, op: 'noop', needsFullRefresh: false });
        let removed = null;
        const idx = this.payments.findIndex((p) => Number(p.id) === recordId);
        if (idx !== -1) {
          removed = this.payments[idx];
          this.payments.splice(idx, 1);
          const remYear = normalizeYmd(removed.date) ? Number(normalizeYmd(removed.date).slice(0, 4)) : targetYear;
          this._adjustSummaryAndBalance(remYear, removed.client_id, removed.date, -Number(removed.amount || 0), -1);
        } else {
          for (const [yrStr, entry] of Object.entries(this._yearCache)) {
            if (!Array.isArray(entry?.payments)) continue;
            const cIdx = entry.payments.findIndex((p) => Number(p.id) === recordId);
            if (cIdx !== -1) {
              removed = entry.payments[cIdx];
              entry.payments.splice(cIdx, 1);
              this._adjustSummaryAndBalance(Number(yrStr), removed.client_id, removed.date, -Number(removed.amount || 0), -1);
              break;
            }
          }
        }
        this.applyInvoiceSettlement(d);
        return finish({
          changed: Boolean(removed),
          op: removed ? 'deleted' : 'noop',
          record: removed,
          yearMatch: idx !== -1,
          needsFullRefresh: false,
        });
      }

      if (!recordData || typeof recordData !== 'object') {
        this.loadedYears = {};
        return finish({ changed: false, op: 'missing_payload', needsFullRefresh: true, needsSingleFetchId: recordId || null });
      }

      const ymd = normalizeYmd(recordData.date);
      const payYear = ymd ? Number(ymd.slice(0, 4)) : targetYear;
      const targetId = recordId || Number(recordData.id || 0);
      const existingIdx = targetId ? this.payments.findIndex((p) => Number(p.id) === targetId) : -1;
      const prev = existingIdx !== -1 ? this.payments[existingIdx] : null;
      const isViewingTargetYear = this.activePaymentsYear !== null && Number(this.activePaymentsYear) === payYear;

      if (recordData.client_id && recordData.client?.name) {
        this.clients = { ...(this.clients || {}), [recordData.client_id]: recordData.client.name };
      }

      if (payYear === targetYear) {
        if (prev) {
          this._adjustSummaryAndBalance(targetYear, prev.client_id, prev.date, -Number(prev.amount || 0), -1);
        }
        let patchRes;
        if (this.loadedYears[targetYear]?.payments || isViewingTargetYear || existingIdx !== -1) {
          patchRes = patchUnscopedList(this.payments, {
            action: action || 'updated',
            record_id: targetId,
            record_data: recordData,
          });
        } else {
          patchRes = { changed: false, op: 'noop', record: recordData, needsFullRefresh: false };
        }
        if (patchRes.changed || prev) {
          this._adjustSummaryAndBalance(
            targetYear,
            recordData.client_id,
            recordData.date,
            Number(recordData.amount || 0),
            1,
            recordData.client?.name
          );
        }
        this.applyInvoiceSettlement(d);
        return finish({ ...patchRes, yearMatch: true });
      }

      let removedFromCurrent = false;
      if (existingIdx !== -1) {
        this.payments.splice(existingIdx, 1);
        this._adjustSummaryAndBalance(targetYear, prev.client_id, prev.date, -Number(prev.amount || 0), -1);
        removedFromCurrent = true;
      }

      if (this._yearCache[payYear]?.payments) {
        const cachedArr = this._yearCache[payYear].payments;
        const cIdx = targetId ? cachedArr.findIndex((p) => Number(p.id) === targetId) : -1;
        const cPrev = cIdx !== -1 ? cachedArr[cIdx] : null;
        if (cPrev) {
          this._adjustSummaryAndBalance(payYear, cPrev.client_id, cPrev.date, -Number(cPrev.amount || 0), -1);
        }
        const cRes = patchUnscopedList(cachedArr, {
          action: action || 'updated',
          record_id: targetId,
          record_data: recordData,
        });
        if (cRes.changed || cPrev) {
          this._adjustSummaryAndBalance(
            payYear,
            recordData.client_id,
            recordData.date,
            Number(recordData.amount || 0),
            1,
            recordData.client?.name
          );
        }
      } else {
        delete this.loadedYears[payYear];
      }

      this.applyInvoiceSettlement(d);
      return finish({
        changed: removedFromCurrent,
        op: removedFromCurrent ? 'removed_out_of_year' : 'other_year',
        record: removedFromCurrent ? prev : recordData,
        yearMatch: false,
        needsFullRefresh: false,
      });
    },

    /**
     * Surgically patch invoice settlement fields (`paid_amount`, `remaining_amount`,
     * `settlement_status`) on matching invoices in `targetList`, `this.payments`, and `useClientInvoice()`.
     */
    applyInvoiceSettlement(d, targetList = null) {
      const raw = d?.record_data ?? d?.data ?? d;
      if (!raw || typeof raw !== 'object') return 0;

      const entries = [];
      if (raw.invoice_settlement && raw.invoice_settlement.id) {
        entries.push(raw.invoice_settlement);
      }
      if (Array.isArray(raw.invoice_settlements)) {
        raw.invoice_settlements.forEach((s) => {
          if (s && s.id) entries.push(s);
        });
      }
      if (!entries.length && raw.client_invoice && raw.client_invoice.id && raw.client_invoice.settlement_status !== undefined) {
        entries.push(raw.client_invoice);
      }
      if (!entries.length && d?.model === 'ClientInvoice' && raw.id && (raw.paid_amount !== undefined || raw.settlement_status !== undefined)) {
        entries.push(raw);
      }

      if (!entries.length) return 0;

      const byId = new Map();
      entries.forEach((s) => byId.set(Number(s.id), s));

      const applyFields = (inv, s) => {
        const next = { ...inv };
        if (s.paid_amount !== undefined) next.paid_amount = Number(s.paid_amount);
        if (s.remaining_amount !== undefined) next.remaining_amount = s.remaining_amount !== null ? Number(s.remaining_amount) : null;
        if (s.settlement_status !== undefined) next.settlement_status = s.settlement_status;
        if (s.days_overdue !== undefined) next.days_overdue = Number(s.days_overdue);
        if (s.days_until_due !== undefined) next.days_until_due = s.days_until_due !== null ? Number(s.days_until_due) : null;
        if (s.effective_due_date !== undefined) next.effective_due_date = s.effective_due_date;
        return next;
      };

      let patchedCount = 0;
      const patchArray = (arr, countPatches = false) => {
        if (!Array.isArray(arr)) return;
        for (let i = 0; i < arr.length; i++) {
          const item = arr[i];
          if (!item) continue;
          const s = byId.get(Number(item.id));
          if (!s) continue;
          arr.splice(i, 1, applyFields(item, s));
          if (countPatches) patchedCount++;
        }
      };

      if (Array.isArray(targetList)) {
        patchArray(targetList, true);
      }

      if (Array.isArray(this.payments)) {
        for (let i = 0; i < this.payments.length; i++) {
          const p = this.payments[i];
          const inv = p?.client_invoice;
          if (!inv) continue;
          const s = byId.get(Number(inv.id));
          if (s) {
            this.payments.splice(i, 1, { ...p, client_invoice: applyFields(inv, s) });
          }
        }
      }

      try {
        const ciStore = useClientInvoice();
        patchArray(ciStore.client_invoice_fetch_items, !Array.isArray(targetList));
        patchArray(ciStore.list, false);
      } catch (e) { /* ignore */ }

      return patchedCount;
    },

    invalidateYearCache(year = null) {
      if (year) {
        const y = Number(year);
        if (this.loadedYears[y]) {
          this.loadedYears[y].balance = false;
          this.loadedYears[y].summary = false;
        }
        if (this._yearCache[y]) {
          delete this._yearCache[y].balance;
          delete this._yearCache[y].yearSummary;
        }
      } else {
        this.loadedYears = {};
        this._yearCache = {};
      }
    },

    handleRapportANouveauWs(d) {
      const { action, recordData, isBulk } = extractWsPayload(d);
      if (recordData?.partner_type && recordData.partner_type !== 'client') {
        return { irrelevant: true };
      }

      const yr = Number(recordData?.year || this.activeSummaryYear || this.currentYear || new Date().getFullYear());

      if (isBulk || action === 'deleted' || !recordData?.partner_id || recordData.effective_amount === undefined) {
        this.invalidateYearCache(recordData?.year ? yr : null);
        return {
          needsFullRefresh: Number(this.activeSummaryYear) === yr || Number(this.activeBalanceYear) === yr || (isBulk && !recordData?.year),
          year: yr,
        };
      }

      const cid = Number(recordData.partner_id);
      const effAmt = Math.round(Number(recordData.effective_amount || 0) * 100) / 100;
      const mode = recordData.mode || 'automatic';
      const label = recordData.label || (mode === 'manual' ? 'Manuel' : 'Automatique');
      const color = recordData.color || (mode === 'manual' ? '#7B1FA2' : '#2E7D32');

      const patchSummaryArr = (arr) => {
        if (!Array.isArray(arr)) return false;
        const sIdx = arr.findIndex((r) => Number(r.client_id) === cid);
        if (sIdx !== -1) {
          const row = arr[sIdx];
          const totalInv = Number(row.total_invoices || 0);
          const totalPay = Number(row.total_payments || 0);
          arr.splice(sIdx, 1, {
            ...row,
            carry_forward: effAmt,
            rapport_mode: mode,
            rapport_label: label,
            rapport_color: color,
            rapport_configured: true,
            balance: Math.round((effAmt + totalInv - totalPay) * 100) / 100,
          });
          return true;
        }
        return false;
      };

      const patchBalanceArr = (arr) => {
        if (!Array.isArray(arr)) return false;
        const bIdx = arr.findIndex((r) => Number(r.client_id) === cid);
        if (bIdx !== -1) {
          const bRow = arr[bIdx];
          const months = { ...(bRow.months || {}) };
          let running = effAmt;
          for (let m = 1; m <= 12; m++) {
            const cell = { ...(months[m] || { invoices: 0, payments: 0, balance: 0 }) };
            running += Number(cell.invoices || 0) - Number(cell.payments || 0);
            cell.balance = Math.round(running * 100) / 100;
            months[m] = cell;
          }
          arr.splice(bIdx, 1, {
            ...bRow,
            carry_forward: effAmt,
            rapport_mode: mode,
            rapport_label: label,
            rapport_color: color,
            rapport_configured: true,
            months,
          });
          return true;
        }
        return false;
      };

      let foundSummary = false;
      let foundBalance = false;
      if (Number(this.activeSummaryYear) === yr) {
        foundSummary = patchSummaryArr(this.yearSummary);
      } else if (this._yearCache[yr]?.yearSummary) {
        foundSummary = patchSummaryArr(this._yearCache[yr].yearSummary);
        if (!foundSummary) delete this._yearCache[yr].yearSummary;
      }

      if (Number(this.activeBalanceYear) === yr) {
        foundBalance = patchBalanceArr(this.balance);
        if (foundBalance) {
          this.carryForwardTotal = Math.round(
            this.balance.reduce((s, r) => s + Number(r.carry_forward || 0), 0) * 100
          ) / 100;
        }
      } else if (this._yearCache[yr]?.balance) {
        foundBalance = patchBalanceArr(this._yearCache[yr].balance);
        if (foundBalance) {
          this._yearCache[yr].carryForwardTotal = Math.round(
            this._yearCache[yr].balance.reduce((s, r) => s + Number(r.carry_forward || 0), 0) * 100
          ) / 100;
        } else {
          delete this._yearCache[yr].balance;
        }
      }

      if (!foundSummary || !foundBalance) {
        if (this.loadedYears[yr]) {
          if (!foundSummary) this.loadedYears[yr].summary = false;
          if (!foundBalance) this.loadedYears[yr].balance = false;
        }
      }

      return {
        needsFullRefresh: (Number(this.activeSummaryYear) === yr && !foundSummary)
          || (Number(this.activeBalanceYear) === yr && !foundBalance),
        year: yr,
      };
    },
  },
});
