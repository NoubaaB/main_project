import axios from 'axios';
import { defineStore } from 'pinia';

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
    hasFetched: false,
    // Display / print controls (matching SupplierInvoice view)
    allow_qr_code: true,
    allow_bg_image: true,
    show_bank_details: true,
    show_invoices_table: true,
  }),

  actions: {
    /**
     * Upsert a payment order record into the cached list.
     */
    _upsertOrder(order) {
      if (!order || !order.id) return;
      const idx = this.orders.findIndex(o => o.id === order.id);
      if (idx !== -1) {
        this.orders.splice(idx, 1, { ...this.orders[idx], ...order });
      } else {
        this.orders.unshift(order);
      }
      if (this.currentOrder && this.currentOrder.id === order.id) {
        this.currentOrder = { ...this.currentOrder, ...order };
      }
    },

    /**
     * Fetch payment orders list using optional filters (date_start, date_end, status, supplier_id, search).
     */
    async fetchOrders(params = {}) {
      this.loading = true;
      this.lastFetchParams = { ...params };
      try {
        const res = await axios.get(API_BASE, { params });
        const rows = res.data?.payment_orders || res.data?.supplier_payment_orders || res.data?.orders || [];
        this.orders = Array.isArray(rows) ? rows : [];
        this.hasFetched = true;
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
        const item = this.orders.find(o => o.id === id);
        if (item && count !== undefined) {
          item.print_counter = count;
        }
        if (this.currentOrder && this.currentOrder.id === id && count !== undefined) {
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
      const idSet = new Set(cleanIds);
      this.orders = this.orders.filter(o => !idSet.has(o.id));
      if (this.currentOrder && idSet.has(this.currentOrder.id)) {
        this.currentOrder = null;
      }
      return res.data;
    },

    /**
     * Synchronize cached orders from real-time WebSocket `model-changed` events.
     */
    handleWsUpdate(payload) {
      if (!payload) return;
      const action = payload.action;
      const id = payload.id || payload.record_id;
      const data = payload.data || payload.record_data;

      if (action === 'deleted' && id) {
        this.orders = this.orders.filter(o => o.id !== Number(id));
        if (this.currentOrder && this.currentOrder.id === Number(id)) {
          this.currentOrder = null;
        }
        return;
      }

      if (data && data.id) {
        this._upsertOrder(data);
        return;
      }

      if (this.hasFetched) {
        this.fetchOrders(this.lastFetchParams).catch(() => {});
      }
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
