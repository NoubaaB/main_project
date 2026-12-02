import axios from 'axios';
import { defineStore } from 'pinia';
import {
  normalizeYmd,
  extractWsPayload,
  patchDateScopedList,
  patchUnscopedList,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';

const API_BASE = '/api/supplier-payment-orders';

function normalizeIds(ids) {
  if (Array.isArray(ids)) {
    return ids.map(v => Number(v)).filter(v => Number.isFinite(v) && v > 0);
  }
  if (typeof ids === 'string') {
    return ids
      .replace(/[\[\]\s]/g, '')
      .split(',')
      .map(v => Number(v))
      .filter(v => Number.isFinite(v) && v > 0);
  }
  if (ids !== null && ids !== undefined && Number(ids) > 0) {
    return [Number(ids)];
  }
  return [];
}

export const useSupplierPaymentOrder = defineStore('supplierPaymentOrder', {
  state: () => ({
    orders: [],
    loading: false,
    saving: false,
    currentOrder: null,
    nextOrderNumber: '',
    lastFetchParams: {},
    lastQueryKey: null,
    lastSyncedReconnectSeq: null,
    hasFetched: false,
    // Display / print controls (matching SupplierInvoice view)
    allow_qr_code: true,
    allow_bg_image: true,
    show_bank_details: true,
    show_invoices_table: true,
  }),

  actions: {
    _buildQueryKey(params = {}) {
      const normalized = {};
      if (params && typeof params === 'object') {
        const keys = Object.keys(params).sort();
        for (const k of keys) {
          const val = params[k];
          if (val === undefined || val === null || val === '') continue;
          if (k === 'date_start' || k === 'date_end') {
            normalized[k] = normalizeYmd(val);
          } else {
            normalized[k] = val;
          }
        }
      }
      return JSON.stringify(normalized);
    },

    /**
     * Upsert a payment order record into the cached list.
     */
    _upsertOrder(order) {
      if (!order || !order.id) return;
      const orderId = Number(order.id);
      const idx = this.orders.findIndex(o => Number(o.id) === orderId);
      if (idx !== -1) {
        this.orders.splice(idx, 1, { ...this.orders[idx], ...order });
      } else {
        this.orders.unshift(order);
      }
      if (this.currentOrder && Number(this.currentOrder.id) === orderId) {
        this.currentOrder = { ...this.currentOrder, ...order };
      }
    },

    /**
     * Fetch payment orders list using optional filters (date_start, date_end, status, supplier_id, search).
     * Skips HTTP when query key matches cached state and no WS disconnect occurred unless `force` is true.
     */
    async fetchOrders(params = {}, options = {}) {
      const force = typeof options === 'boolean' ? options : Boolean(options?.force);
      const queryKey = this._buildQueryKey(params);

      if (
        !force &&
        this.hasFetched &&
        this.lastQueryKey === queryKey &&
        !hasMissedWsSince(this.lastSyncedReconnectSeq)
      ) {
        return this.orders;
      }

      this.loading = true;
      this.lastFetchParams = { ...params };
      try {
        const res = await axios.get(API_BASE, { params });
        const rows = res.data?.payment_orders || res.data?.supplier_payment_orders || res.data?.orders || [];
        this.orders = Array.isArray(rows) ? rows : [];
        this.hasFetched = true;
        this.lastQueryKey = queryKey;
        this.lastSyncedReconnectSeq = getWsReconnectSeq();
        return this.orders;
      } catch (err) {
        console.error('[SupplierPaymentOrder] fetchOrders error:', err);
        throw err;
      } finally {
        this.loading = false;
      }
    },

    /**
     * Fetch the next auto-generated payment order number (e.g. OP-2026-0001).
     */
    async fetchNextNumber(date = null) {
      try {
        const params = date ? { date } : {};
        const res = await axios.get(`${API_BASE}/next-number`, { params });
        const num = res.data?.next_order_number || res.data?.order_number || res.data?.next_number || '';
        this.nextOrderNumber = num;
        return num;
      } catch (err) {
        console.error('[SupplierPaymentOrder] fetchNextNumber error:', err);
        return '';
      }
    },

    /**
     * Fetch one or more payment orders by IDs for viewing / batch printing.
     */
    async getOrdersByIds(ids) {
      const cleanIds = normalizeIds(ids);
      if (!cleanIds.length) return [];
      try {
        const res = await axios.get(`${API_BASE}/by-ids`, {
          params: { ids: cleanIds },
        });
        const rows = res.data?.payment_orders || res.data?.supplier_payment_orders || res.data?.orders || [];
        rows.forEach(o => this._upsertOrder(o));
        return rows;
      } catch (err) {
        console.error('[SupplierPaymentOrder] getOrdersByIds error:', err);
        throw err;
      }
    },

    /**
     * Fetch a single payment order by ID.
     */
    async getOrder(id) {
      if (!id) return null;
      try {
        const res = await axios.get(`${API_BASE}/${id}`);
        const order = res.data?.payment_order || res.data?.supplier_payment_order || res.data?.order || null;
        if (order) {
          this.currentOrder = order;
          this._upsertOrder(order);
        }
        return order;
      } catch (err) {
        console.error('[SupplierPaymentOrder] getOrder error:', err);
        throw err;
      }
    },

    /**
     * Create a single payment order and cache it immediately.
     */
    async createOrder(payload) {
      this.saving = true;
      try {
        const res = await axios.post(API_BASE, payload);
        const order = res.data?.payment_order || res.data?.supplier_payment_order || res.data?.order || res.data;
        if (order && order.id) {
          this._upsertOrder(order);
        }
        return order;
      } finally {
        this.saving = false;
      }
    },

    /**
     * Create grouped payment orders per supplier in a single batch transaction.
     */
    async batchCreateOrders(payload) {
      this.saving = true;
      try {
        const res = await axios.post(`${API_BASE}/batch`, payload);
        const created = res.data?.payment_orders || res.data?.supplier_payment_orders || res.data?.orders || [];
        if (Array.isArray(created)) {
          created.forEach(o => this._upsertOrder(o));
        }
        return Array.isArray(created) ? created : [];
      } finally {
        this.saving = false;
      }
    },

    /**
     * Update an existing payment order.
     */
    async updateOrder(id, payload) {
      this.saving = true;
      try {
        const res = await axios.put(`${API_BASE}/${id}`, payload);
        const order = res.data?.payment_order || res.data?.supplier_payment_order || res.data?.order || res.data;
        if (order && order.id) {
          this._upsertOrder(order);
        }
        return order;
      } finally {
        this.saving = false;
      }
    },

    /**
     * Transition payment order workflow status (draft -> issued -> executed / cancelled),
     * optionally recording supplier settlement payment(s).
     */
    async updateStatus(id, status, recordSupplierPayment = false) {
      this.saving = true;
      try {
        const res = await axios.post(`${API_BASE}/${id}/status`, {
          status,
          record_supplier_payment: Boolean(recordSupplierPayment),
        });
        const order = res.data?.payment_order || res.data?.supplier_payment_order || res.data?.order || null;
        if (order && order.id) {
          this._upsertOrder(order);
        }
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    /**
     * Bulk transition workflow status across multiple selected payment orders at once.
     */
    async bulkUpdateStatus(ids, status, recordSupplierPayment = false) {
      const cleanIds = normalizeIds(ids);
      if (!cleanIds.length) return null;
      this.saving = true;
      try {
        const res = await axios.post(`${API_BASE}/bulk-status`, {
          ids: cleanIds,
          status,
          record_supplier_payment: Boolean(recordSupplierPayment),
        });
        const updated = res.data?.payment_orders || [];
        if (Array.isArray(updated)) {
          updated.forEach(o => this._upsertOrder(o));
        }
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    /**
     * Increment print counter for a payment order.
     */
    async incrementPrintCounter(id) {
      if (!id) return null;
      try {
        const res = await axios.post(`${API_BASE}/${id}/increment-print-counter`);
        const count = res.data?.print_counter;
        const numId = Number(id);
        const item = this.orders.find(o => Number(o.id) === numId);
        if (item && count !== undefined) {
          item.print_counter = count;
        }
        if (this.currentOrder && Number(this.currentOrder.id) === numId && count !== undefined) {
          this.currentOrder.print_counter = count;
        }
        return count;
      } catch (err) {
        console.error('[SupplierPaymentOrder] incrementPrintCounter error:', err);
        return null;
      }
    },

    /**
     * Delete one or multiple payment orders by IDs.
     */
    async deleteOrders(ids) {
      const cleanIds = normalizeIds(ids);
      if (!cleanIds.length) return null;
      const res = await axios.delete(API_BASE, {
        data: { ids: cleanIds },
        params: { ids: cleanIds },
      });
      const idSet = new Set(cleanIds.map(Number));
      this.orders = this.orders.filter(o => !idSet.has(Number(o.id)));
      if (this.currentOrder && idSet.has(Number(this.currentOrder.id))) {
        this.currentOrder = null;
      }
      return res.data;
    },

    /**
     * Synchronize cached orders from real-time WebSocket `model-changed` events.
     */
    handleWsUpdate(payload) {
      if (!payload) return { changed: false, op: 'noop', needsFullRefresh: false };

      const { action, recordId, recordData, isBulk } = extractWsPayload(payload);

      if (isBulk) {
        if (this.hasFetched) {
          this.fetchOrders(this.lastFetchParams || {}, { force: true }).catch(() => {});
        }
        return { changed: false, op: 'bulk', needsFullRefresh: true };
      }

      if (action === 'deleted') {
        if (!recordId) return { changed: false, op: 'noop', needsFullRefresh: false };
        const idx = this.orders.findIndex(o => Number(o.id) === recordId);
        if (idx !== -1) {
          this.orders.splice(idx, 1);
        }
        if (this.currentOrder && Number(this.currentOrder.id) === recordId) {
          this.currentOrder = null;
        }
        return { changed: idx !== -1, op: idx !== -1 ? 'deleted' : 'noop', needsFullRefresh: false };
      }

      if (!recordData || typeof recordData !== 'object') {
        if (recordId && this.hasFetched) {
          fetchSingleRecordCoalesced(`${API_BASE}/${recordId}`)
            .then((res) => {
              const order = res?.payment_order || res?.supplier_payment_order || res?.order || null;
              if (order && order.id) {
                this.handleWsUpdate({ action: action || 'updated', record_id: order.id, record_data: order });
              }
            })
            .catch(() => {});
        }
        return { changed: false, op: 'missing_payload', needsFullRefresh: false, needsSingleFetchId: recordId || null };
      }

      const normalizedEvent = {
        action: action || 'updated',
        record_id: recordId || Number(recordData.id || 0),
        record_data: recordData,
      };

      const hasDateScope = Boolean(this.lastFetchParams?.date_start || this.lastFetchParams?.date_end);
      const extraFilterFn = (row) => {
        if (this.lastFetchParams?.status && row.status && row.status !== this.lastFetchParams.status) {
          return false;
        }
        if (this.lastFetchParams?.supplier_id && Number(row.supplier_id) !== Number(this.lastFetchParams.supplier_id)) {
          return false;
        }
        return true;
      };

      let res;
      if (hasDateScope && recordData.date) {
        res = patchDateScopedList(this.orders, normalizedEvent, {
          dateRange: [
            this.lastFetchParams.date_start || this.lastFetchParams.date_end,
            this.lastFetchParams.date_end || this.lastFetchParams.date_start,
          ],
          mergeFieldsFn: (mapped, prev) => ({ ...prev, ...mapped }),
          extraFilterFn,
        });
      } else {
        res = patchUnscopedList(this.orders, normalizedEvent);
      }

      const targetId = normalizedEvent.record_id;
      if (this.currentOrder && targetId && Number(this.currentOrder.id) === targetId) {
        this.currentOrder = { ...this.currentOrder, ...recordData };
      }

      if (res.needsSingleFetchId && this.hasFetched) {
        fetchSingleRecordCoalesced(`${API_BASE}/${res.needsSingleFetchId}`)
          .then((fetched) => {
            const order = fetched?.payment_order || fetched?.supplier_payment_order || fetched?.order || null;
            if (order && order.id) {
              this._upsertOrder(order);
            }
          })
          .catch(() => {});
      }

      return res;
    },
  },

  getters: {
    getList: state => state.orders,
    statusCounts: state => {
      const counts = { all: state.orders.length, draft: 0, issued: 0, sent_to_bank: 0, executed: 0, cancelled: 0 };
      state.orders.forEach(o => {
        const s = o.status || 'issued';
        if (counts[s] !== undefined) counts[s]++;
      });
      return counts;
    },
  },
});
