import axios from 'axios';
import { defineStore } from 'pinia';
import mitt from '@/plugins/mitt';
import {
  normalizeYmd,
  extractWsPayload,
  patchUnscopedList,
  patchLinkedInvoiceRefs,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';

let _sparePartSyncBound = false;

const API_PARTS = '/api/spare-parts';
const API_CATEGORIES = '/api/spare-part-categories';
const API_MOVEMENTS = '/api/spare-part-movements';

let _summaryRefreshTimer = null;
let _categoriesRefreshTimer = null;
let _partsRefreshTimer = null;
let _movementsRefreshTimer = null;
const _recentSparePartWs = new Map();
const SPARE_WS_DEDUP_MS = 1200;

function createDefaultSummary() {
  return {
    total_skus: 0,
    active_skus: 0,
    total_units: 0,
    total_stock_value: 0,
    low_stock_count: 0,
    out_of_stock_count: 0,
    critical_count: 0,
    period_stock_in_count: 0,
    period_stock_in_value: 0,
    period_stock_out_count: 0,
    period_stock_out_qty: 0,
    period_stock_out_value: 0,
    low_stock_parts: [],
  };
}

function computeStockStatus(part) {
  const stock = Number(part?.current_stock ?? 0);
  const minStock = Number(part?.min_stock ?? 0);
  if (stock <= 0) return 'out_of_stock';
  if (minStock > 0 && stock <= minStock) return 'low_stock';
  return 'in_stock';
}

function normalizeIdArray(val) {
  if (!Array.isArray(val)) return [];
  return [...new Set(val.map(Number).filter((n) => Number.isFinite(n) && n > 0))];
}

export const useSparePart = defineStore('spare_part', {
  state: () => ({
    list: [],
    categories: [],
    movements: [],
    summary: createDefaultSummary(),
    currentPart: null,
    nextReference: '',
    loading: false,
    loadingCategories: false,
    loadingMovements: false,
    loadingSummary: false,
    saving: false,
    hasLoadedParts: false,
    hasLoadedCategories: false,
    hasLoadedMovements: false,
    hasLoadedSummary: false,
    summaryDirty: false,
    lastPartsParams: {},
    lastPartsQueryKey: null,
    lastMovementsParams: {},
    lastMovementsQueryKey: null,
    lastSummaryParams: {},
    lastSummaryQueryKey: null,
    _lastPartsReconnectSeq: null,
    _lastCategoriesReconnectSeq: null,
    _lastMovementsReconnectSeq: null,
    _lastSummaryReconnectSeq: null,
    _lastWsSeq: 0,
  }),

  getters: {
    lowStockParts: (state) =>
      state.list.filter((p) => {
        const status = p.stock_status || computeStockStatus(p);
        return status === 'low_stock' || status === 'out_of_stock';
      }),
    activeParts: (state) =>
      state.list.filter((p) => p.is_active !== false && p.is_active !== 0),
    outOfStockParts: (state) =>
      state.list.filter((p) => (p.stock_status || computeStockStatus(p)) === 'out_of_stock'),
    getPartById: (state) => (id) =>
      state.list.find((p) => Number(p.id) === Number(id)) || null,
  },

  actions: {
    initSync() {
      if (_sparePartSyncBound) return;
      _sparePartSyncBound = true;
      mitt.on('model-changed', (data) => {
        if (!data || !data.model) return;
        if (data.model === 'SupplierInvoice' || data.model === 'ClientInvoice') {
          this.handleInvoiceWsEvent(data);
        } else if (
          data.model === 'SparePart' ||
          data.model === 'SparePartCategory' ||
          data.model === 'SparePartMovement'
        ) {
          this.handleWsUpdate(data);
        }
      });
    },

    handleInvoiceWsEvent(data) {
      if (!data || typeof data !== 'object') return;
      const isSupplier = data.model === 'SupplierInvoice';
      const isClient = data.model === 'ClientInvoice';
      if (!isSupplier && !isClient) return;

      const { action, recordId, recordData, isBulk, isLocal } = extractWsPayload(data);
      const idKey = isSupplier ? 'supplier_invoice_id' : 'client_invoice_id';
      const relKey = isSupplier ? 'supplier_invoice' : 'client_invoice';

      this._lastWsSeq += 1;

      if (isBulk) {
        if (this.hasLoadedMovements) {
          this.fetchMovements(this.lastMovementsParams || {}, true).catch(() => {});
        }
        if (this.hasLoadedParts) {
          this.fetchParts(this.lastPartsParams || {}, true).catch(() => {});
        }
        return;
      }

      let normalizedData = recordData;
      if (
        normalizedData &&
        typeof normalizedData === 'object' &&
        !Array.isArray(normalizedData.spare_part_movement_ids) &&
        Array.isArray(normalizedData.spare_part_items)
      ) {
        const derivedIds = normalizedData.spare_part_items
          .map((it) => Number(it?.spare_part_movement_id))
          .filter((n) => Number.isFinite(n) && n > 0);
        if (derivedIds.length > 0) {
          normalizedData = { ...normalizedData, spare_part_movement_ids: derivedIds };
        }
      }

      const patchPayload = {
        ...data,
        record_id: recordId,
        record_data: normalizedData,
      };

      const patchedCount = patchLinkedInvoiceRefs(this.movements, patchPayload, {
        targetIdsField: 'spare_part_movement_ids',
        idKey,
        relKey,
      });

      if (this.currentPart && Array.isArray(this.currentPart.movements)) {
        patchLinkedInvoiceRefs(this.currentPart.movements, patchPayload, {
          targetIdsField: 'spare_part_movement_ids',
          idKey,
          relKey,
        });
      }

      const numRecordId = Number(recordId);
      const idsField = isSupplier ? 'supplier_invoice_ids' : 'client_invoice_ids';
      const countField = isSupplier ? 'supplier_invoices_count' : 'client_invoices_count';
      let matchedCatalogPart = false;
      if (action === 'deleted' && Number.isFinite(numRecordId) && numRecordId > 0 && Array.isArray(this.parts)) {
        this.parts.forEach((p) => {
          if (p && Array.isArray(p[idsField]) && p[idsField].includes(numRecordId)) {
            p[idsField] = p[idsField].filter((id) => id !== numRecordId);
            p[countField] = Math.max(0, Number(p[countField] || 0) - 1);
            matchedCatalogPart = true;
          }
        });
      }

      const expectedMovementIdsCount = Array.isArray(normalizedData?.spare_part_movement_ids)
        ? normalizedData.spare_part_movement_ids.length
        : 0;
      const hasSpareItems =
        expectedMovementIdsCount > 0 ||
        (Array.isArray(normalizedData?.spare_part_items) && normalizedData.spare_part_items.length > 0);
      const hasSparePartIds =
        Array.isArray(normalizedData?.spare_part_items) &&
        normalizedData.spare_part_items.some((it) => Number(it?.spare_part_id) > 0);
      const touchesSpareParts = hasSpareItems || hasSparePartIds || patchedCount > 0 || matchedCatalogPart;

      if (
        (action === 'created' || action === 'updated') &&
        hasSpareItems &&
        this.hasLoadedMovements &&
        (patchedCount === 0 || (expectedMovementIdsCount > 0 && patchedCount < expectedMovementIdsCount))
      ) {
        this.fetchMovements(this.lastMovementsParams || {}, true).catch(() => {});
      }

      if (!isLocal && touchesSpareParts && this.hasLoadedParts) {
        this.fetchParts(this.lastPartsParams || {}, true).catch(() => {});
      }
    },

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

    _normalizePart(part, prev = null) {
      if (!part || typeof part !== 'object') return part;
      const merged = prev ? { ...prev, ...part } : { ...part };

      const currentStock = Number(merged.current_stock ?? 0);
      const minStock = Number(merged.min_stock ?? 0);
      const unitPrice = Number(merged.unit_price ?? 0);

      merged.current_stock = Number.isFinite(currentStock) ? currentStock : 0;
      merged.min_stock = Number.isFinite(minStock) ? minStock : 0;
      merged.unit_price = Number.isFinite(unitPrice) ? unitPrice : 0;

      if (merged.max_stock !== null && merged.max_stock !== undefined && merged.max_stock !== '') {
        const maxStock = Number(merged.max_stock);
        merged.max_stock = Number.isFinite(maxStock) ? maxStock : null;
      } else {
        merged.max_stock = null;
      }

      merged.is_active = merged.is_active === undefined ? true : Boolean(merged.is_active);
      merged.stock_status = computeStockStatus(merged);
      merged.stock_value = Math.round(merged.current_stock * merged.unit_price * 100) / 100;
      merged.supplier_invoice_ids = normalizeIdArray(merged.supplier_invoice_ids);
      merged.client_invoice_ids = normalizeIdArray(merged.client_invoice_ids);
      merged.supplier_invoices_count = Number(merged.supplier_invoices_count ?? 0) || 0;
      merged.client_invoices_count = Number(merged.client_invoices_count ?? 0) || 0;

      if (merged.spare_part_category_id) {
        const catId = Number(merged.spare_part_category_id);
        if (!merged.category || Number(merged.category.id) !== catId) {
          const cachedCat = this.categories.find((c) => Number(c.id) === catId);
          if (cachedCat) {
            merged.category = { ...cachedCat };
          }
        }
      } else if (Object.prototype.hasOwnProperty.call(part, 'spare_part_category_id') && !part.spare_part_category_id) {
        merged.category = null;
      }

      if (Object.prototype.hasOwnProperty.call(part, 'supplier_id') && !part.supplier_id) {
        merged.supplier = null;
      }
      if (Object.prototype.hasOwnProperty.call(part, 'warehouse_id') && !part.warehouse_id) {
        merged.warehouse = null;
      }

      return merged;
    },

    _normalizeMovement(movement, prev = null) {
      if (!movement || typeof movement !== 'object') return movement;
      const merged = prev ? { ...prev, ...movement } : { ...movement };

      if (merged.date) {
        merged.date = normalizeYmd(merged.date) || merged.date;
      }

      if (merged.spare_part_id && (!merged.spare_part || Number(merged.spare_part.id) !== Number(merged.spare_part_id))) {
        const part = this.list.find((p) => Number(p.id) === Number(merged.spare_part_id));
        if (part) {
          merged.spare_part = {
            id: part.id,
            reference: part.reference,
            name: part.name,
            unit: part.unit,
            bin_location: part.bin_location,
          };
        }
      }

      return merged;
    },

    _upsertPart(part, { prepend = true } = {}) {
      if (!part || !part.id) return null;
      const targetId = Number(part.id);
      const idx = this.list.findIndex((p) => Number(p.id) === targetId);
      const prev = idx !== -1 ? this.list[idx] : null;
      const normalized = this._normalizePart(part, prev);
      if (idx !== -1) {
        this.list.splice(idx, 1, normalized);
      } else if (prepend) {
        this.list.unshift(normalized);
      } else {
        this.list.push(normalized);
      }
      return normalized;
    },

    _upsertMovement(movement, { prepend = true } = {}) {
      if (!movement || !movement.id) return null;
      const targetId = Number(movement.id);
      const idx = this.movements.findIndex((m) => Number(m.id) === targetId);
      const prev = idx !== -1 ? this.movements[idx] : null;
      const normalized = this._normalizeMovement(movement, prev);
      if (idx !== -1) {
        this.movements.splice(idx, 1, normalized);
      } else if (prepend) {
        this.movements.unshift(normalized);
      } else {
        this.movements.push(normalized);
      }
      return normalized;
    },

    _upsertCategory(category) {
      if (!category || !category.id) return null;
      const targetId = Number(category.id);
      const idx = this.categories.findIndex((c) => Number(c.id) === targetId);
      const prev = idx !== -1 ? this.categories[idx] : null;
      const normalized = prev ? { ...prev, ...category } : { ...category };
      if (idx !== -1) {
        this.categories.splice(idx, 1, normalized);
      } else {
        this.categories.push(normalized);
      }
      return normalized;
    },

    _scheduleSummaryRefresh() {
      if (_summaryRefreshTimer) {
        clearTimeout(_summaryRefreshTimer);
      }
      _summaryRefreshTimer = setTimeout(() => {
        _summaryRefreshTimer = null;
        this.fetchSummary(this.lastSummaryParams || {}, true).catch(() => {});
      }, 250);
    },

    _scheduleCategoriesRefresh() {
      if (_categoriesRefreshTimer) {
        clearTimeout(_categoriesRefreshTimer);
      }
      _categoriesRefreshTimer = setTimeout(() => {
        _categoriesRefreshTimer = null;
        this.fetchCategories(true).catch(() => {});
      }, 250);
    },

    _schedulePartsRefresh() {
      if (_partsRefreshTimer) {
        clearTimeout(_partsRefreshTimer);
      }
      _partsRefreshTimer = setTimeout(() => {
        _partsRefreshTimer = null;
        this.fetchParts(this.lastPartsParams || {}, true).catch(() => {});
      }, 150);
    },

    _scheduleMovementsRefresh() {
      if (_movementsRefreshTimer) {
        clearTimeout(_movementsRefreshTimer);
      }
      _movementsRefreshTimer = setTimeout(() => {
        _movementsRefreshTimer = null;
        this.fetchMovements(this.lastMovementsParams || {}, true).catch(() => {});
      }, 150);
    },

    _applyMovementResponse(data) {
      if (!data || typeof data !== 'object') return;
      if (data.spare_part) {
        const normalizedPart = this._upsertPart(data.spare_part);
        if (this.currentPart && normalizedPart && Number(this.currentPart.id) === Number(normalizedPart.id)) {
          const existingMovements = Array.isArray(this.currentPart.movements) ? this.currentPart.movements : [];
          this.currentPart = {
            ...this.currentPart,
            ...normalizedPart,
            movements: existingMovements,
          };
        }
      }
      if (data.movement) {
        const normalizedMove = this._upsertMovement(data.movement);
        if (this.currentPart && normalizedMove && Number(this.currentPart.id) === Number(normalizedMove.spare_part_id)) {
          if (!Array.isArray(this.currentPart.movements)) {
            this.currentPart.movements = [];
          }
          const mId = Number(normalizedMove.id || 0);
          if (!mId || !this.currentPart.movements.some((m) => Number(m.id) === mId)) {
            this.currentPart.movements.unshift(normalizedMove);
          }
        }
      }
      this.invalidateSummary();
      if (this.hasLoadedSummary) {
        this._scheduleSummaryRefresh();
      }
    },

    async fetchParts(params = {}, forceOrOptions = false) {
      this.initSync();
      const force = typeof forceOrOptions === 'boolean' ? forceOrOptions : Boolean(forceOrOptions?.force);
      const queryKey = this._buildQueryKey(params);

      if (
        !force &&
        this.hasLoadedParts &&
        this.lastPartsQueryKey === queryKey &&
        !hasMissedWsSince(this._lastPartsReconnectSeq)
      ) {
        return this.list;
      }

      this.loading = true;
      this.lastPartsParams = { ...(params || {}) };
      try {
        const res = await axios.get(API_PARTS, { params });
        const rows = res.data?.spare_parts || res.data?.parts || [];
        this.list = Array.isArray(rows) ? rows.map((p) => this._normalizePart(p)) : [];

        if (res.data?.summary && (queryKey === '{}' || !this.hasLoadedSummary)) {
          this.summary = { ...createDefaultSummary(), ...res.data.summary };
          this.hasLoadedSummary = true;
          this.summaryDirty = false;
          this._lastSummaryReconnectSeq = getWsReconnectSeq();
        }

        this.hasLoadedParts = true;
        this.lastPartsQueryKey = queryKey;
        this._lastPartsReconnectSeq = getWsReconnectSeq();
        return this.list;
      } catch (err) {
        console.error('[useSparePart] fetchParts failed:', err);
        throw err;
      } finally {
        this.loading = false;
      }
    },

    async fetchCategories(forceOrOptions = false) {
      this.initSync();
      const force = typeof forceOrOptions === 'boolean' ? forceOrOptions : Boolean(forceOrOptions?.force);

      if (
        !force &&
        this.hasLoadedCategories &&
        !hasMissedWsSince(this._lastCategoriesReconnectSeq)
      ) {
        return this.categories;
      }

      this.loadingCategories = true;
      try {
        const res = await axios.get(API_CATEGORIES);
        const rows = res.data?.categories || res.data?.spare_part_categories || [];
        this.categories = Array.isArray(rows) ? rows : [];
        this.hasLoadedCategories = true;
        this._lastCategoriesReconnectSeq = getWsReconnectSeq();
        return this.categories;
      } catch (err) {
        console.error('[useSparePart] fetchCategories failed:', err);
        throw err;
      } finally {
        this.loadingCategories = false;
      }
    },

    async fetchMovements(params = {}, forceOrOptions = false) {
      this.initSync();
      const force = typeof forceOrOptions === 'boolean' ? forceOrOptions : Boolean(forceOrOptions?.force);
      const queryKey = this._buildQueryKey(params);

      if (
        !force &&
        this.hasLoadedMovements &&
        this.lastMovementsQueryKey === queryKey &&
        !hasMissedWsSince(this._lastMovementsReconnectSeq)
      ) {
        return this.movements;
      }

      this.loadingMovements = true;
      this.lastMovementsParams = { ...(params || {}) };
      try {
        const res = await axios.get(API_MOVEMENTS, { params });
        const rows = res.data?.movements || res.data?.spare_part_movements || [];
        this.movements = Array.isArray(rows) ? rows.map((m) => this._normalizeMovement(m)) : [];
        this.hasLoadedMovements = true;
        this.lastMovementsQueryKey = queryKey;
        this._lastMovementsReconnectSeq = getWsReconnectSeq();
        return this.movements;
      } catch (err) {
        console.error('[useSparePart] fetchMovements failed:', err);
        throw err;
      } finally {
        this.loadingMovements = false;
      }
    },

    async fetchSummary(params = {}, forceOrOptions = false) {
      this.initSync();
      const force = typeof forceOrOptions === 'boolean' ? forceOrOptions : Boolean(forceOrOptions?.force);
      const queryKey = this._buildQueryKey(params);

      if (
        !force &&
        !this.summaryDirty &&
        this.hasLoadedSummary &&
        this.lastSummaryQueryKey === queryKey &&
        !hasMissedWsSince(this._lastSummaryReconnectSeq)
      ) {
        return this.summary;
      }

      if (_summaryRefreshTimer) {
        clearTimeout(_summaryRefreshTimer);
        _summaryRefreshTimer = null;
      }

      this.loadingSummary = true;
      this.lastSummaryParams = { ...(params || {}) };
      try {
        const res = await axios.get(`${API_PARTS}/summary`, { params });
        this.summary = { ...createDefaultSummary(), ...(res.data?.summary || {}) };
        this.hasLoadedSummary = true;
        this.summaryDirty = false;
        this.lastSummaryQueryKey = queryKey;
        this._lastSummaryReconnectSeq = getWsReconnectSeq();
        return this.summary;
      } catch (err) {
        console.error('[useSparePart] fetchSummary failed:', err);
        throw err;
      } finally {
        this.loadingSummary = false;
      }
    },

    async fetchNextReference() {
      try {
        const res = await axios.get(`${API_PARTS}/next-reference`);
        const nextRef = res.data?.next_reference || '';
        this.nextReference = nextRef;
        return nextRef;
      } catch (err) {
        console.error('[useSparePart] fetchNextReference failed:', err);
        return '';
      }
    },

    async fetchPartDetail(id) {
      if (!id) return null;
      try {
        const data = await fetchSingleRecordCoalesced(`${API_PARTS}/${id}`);
        const rawPart = data?.spare_part || data;
        if (!rawPart || !rawPart.id) return null;
        const normalized = this._normalizePart(rawPart);
        if (Array.isArray(rawPart.movements)) {
          normalized.movements = rawPart.movements.map((m) => this._normalizeMovement(m));
        }
        this._upsertPart(normalized);
        this.currentPart = normalized;
        return normalized;
      } catch (err) {
        console.error('[useSparePart] fetchPartDetail failed:', err);
        throw err;
      }
    },

    async createPart(payload) {
      this.saving = true;
      try {
        const res = await axios.post(API_PARTS, payload);
        const part = res.data?.spare_part || res.data;
        const saved = part && part.id ? this._upsertPart(part, { prepend: true }) : part;

        if (res.data?.movement) {
          this._upsertMovement(res.data.movement);
        } else if (this.hasLoadedMovements && Number(saved?.current_stock || 0) > 0) {
          this.fetchMovements(this.lastMovementsParams || {}, true).catch(() => {});
        }

        if (this.hasLoadedCategories) {
          this._scheduleCategoriesRefresh();
        }
        this.invalidateSummary();
        if (this.hasLoadedSummary) {
          this._scheduleSummaryRefresh();
        }

        return saved;
      } finally {
        this.saving = false;
      }
    },

    async updatePart(id, payload) {
      this.saving = true;
      try {
        const res = await axios.put(`${API_PARTS}/${id}`, payload);
        const part = res.data?.spare_part || res.data;
        const updated = part && part.id ? this._upsertPart(part) : part;

        if (this.currentPart && updated && Number(this.currentPart.id) === Number(updated.id)) {
          this.currentPart = { ...this.currentPart, ...updated };
        }
        if (this.hasLoadedCategories) {
          this._scheduleCategoriesRefresh();
        }
        this.invalidateSummary();
        if (this.hasLoadedSummary) {
          this._scheduleSummaryRefresh();
        }

        return updated;
      } finally {
        this.saving = false;
      }
    },

    _removePartsLocally(ids = []) {
      const idSet = new Set((ids || []).map(Number).filter((n) => Number.isFinite(n) && n > 0));
      if (!idSet.size) return;
      this.list = this.list.filter((p) => !idSet.has(Number(p.id)));
      this.movements = this.movements.filter((m) => !idSet.has(Number(m.spare_part_id)));
      if (this.currentPart && idSet.has(Number(this.currentPart.id))) {
        this.currentPart = null;
      }
      if (this.hasLoadedCategories) {
        this._scheduleCategoriesRefresh();
      }
      this.invalidateSummary();
      if (this.hasLoadedSummary) {
        this._scheduleSummaryRefresh();
      }
    },

    _removeCategoriesLocally(ids = []) {
      const idSet = new Set((ids || []).map(Number).filter((n) => Number.isFinite(n) && n > 0));
      if (!idSet.size) return;
      this.categories = this.categories.filter((c) => !idSet.has(Number(c.id)));
      this.list = this.list.map((p) =>
        idSet.has(Number(p.spare_part_category_id))
          ? { ...p, spare_part_category_id: null, category: null }
          : p
      );
    },

    async deletePart(id) {
      this.saving = true;
      const numId = Number(id);
      try {
        const res = await axios.delete(`${API_PARTS}/${numId}`);
        this._removePartsLocally([numId]);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    async bulkDeleteParts(ids = []) {
      const cleanIds = [...new Set((ids || []).map(Number).filter((n) => Number.isFinite(n) && n > 0))];
      if (!cleanIds.length) {
        return { deleted_ids: [], deleted_count: 0 };
      }
      this.saving = true;
      try {
        const res = await axios.post(`${API_PARTS}/bulk-delete`, { ids: cleanIds });
        const deletedIds = Array.isArray(res.data?.deleted_ids) && res.data.deleted_ids.length
          ? res.data.deleted_ids
          : cleanIds;
        this._removePartsLocally(deletedIds);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    async stockIn(partId, payload) {
      this.saving = true;
      try {
        const res = await axios.post(`${API_PARTS}/${partId}/stock-in`, payload);
        this._applyMovementResponse(res.data);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    async stockOut(partId, payload) {
      this.saving = true;
      try {
        const res = await axios.post(`${API_PARTS}/${partId}/stock-out`, payload);
        this._applyMovementResponse(res.data);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    async adjustStock(partId, payload) {
      this.saving = true;
      try {
        const res = await axios.post(`${API_PARTS}/${partId}/adjust`, payload);
        this._applyMovementResponse(res.data);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    async createCategory(payload) {
      this.saving = true;
      try {
        const res = await axios.post(API_CATEGORIES, payload);
        const category = res.data?.category || res.data;
        const saved = category && category.id ? this._upsertCategory(category) : category;
        return saved;
      } finally {
        this.saving = false;
      }
    },

    async updateCategory(id, payload) {
      this.saving = true;
      try {
        const res = await axios.put(`${API_CATEGORIES}/${id}`, payload);
        const category = res.data?.category || res.data;
        const updated = category && category.id ? this._upsertCategory(category) : category;
        if (updated && updated.id) {
          const catId = Number(updated.id);
          this.list = this.list.map((p) =>
            Number(p.spare_part_category_id) === catId
              ? { ...p, category: { ...(p.category || {}), ...updated } }
              : p
          );
        }
        return updated;
      } finally {
        this.saving = false;
      }
    },

    async deleteCategory(id) {
      this.saving = true;
      const numId = Number(id);
      try {
        const res = await axios.delete(`${API_CATEGORIES}/${numId}`);
        this._removeCategoriesLocally([numId]);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    async bulkDeleteCategories(ids = []) {
      const cleanIds = [...new Set((ids || []).map(Number).filter((n) => Number.isFinite(n) && n > 0))];
      if (!cleanIds.length) {
        return { deleted_ids: [], deleted_count: 0 };
      }
      this.saving = true;
      try {
        const res = await axios.post(`${API_CATEGORIES}/bulk-delete`, { ids: cleanIds });
        const deletedIds = Array.isArray(res.data?.deleted_ids) && res.data.deleted_ids.length
          ? res.data.deleted_ids
          : cleanIds;
        this._removeCategoriesLocally(deletedIds);
        return res.data;
      } finally {
        this.saving = false;
      }
    },

    invalidateSummary() {
      this.summaryDirty = true;
      this.lastSummaryQueryKey = null;
    },

    handleWsUpdate(payload) {
      if (!payload || typeof payload !== 'object') return;

      const parsed = extractWsPayload(payload);
      const { action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = parsed;
      const inferredModel =
        parsed.model ||
        payload.model ||
        (recordData?.spare_part_id !== undefined
          ? 'SparePartMovement'
          : recordData?.parts_count !== undefined
          ? 'SparePartCategory'
          : 'SparePart');

      const hasDeletedIdsList =
        action === 'deleted' &&
        Array.isArray(recordData?.deleted_ids) &&
        recordData.deleted_ids.length > 0;
      const isBulkEvent = Boolean(
        isBulk ||
        isBulkSummary ||
        (requiresRefresh && !recordId) ||
        Boolean(recordData?.requires_refresh || payload.requires_refresh) ||
        (!recordId && !hasDeletedIdsList)
      );

      // Deduplicate identical OnlineUsers.updateLocalStore() + mitt.emit('model-changed') pairs
      const rd = (recordData && typeof recordData === 'object') ? recordData : {};
      const dedupAction = isBulkEvent ? 'bulk' : action;
      const dedupId = isBulkEvent ? 0 : recordId;
      const dedupSourceRef = String(
        rd.batch_uuid || payload.batch_uuid || rd.proposal_uuid || payload.proposal_uuid || ''
      );
      const dedupRowSig = isBulkEvent
        ? `${Number(rd.inserted_count || 0)}:${Number(rd.updated_count || 0)}:${Number(rd.deleted_count || 0)}:${Number(rd.rolled_back_count || 0)}:${Number(rd.affected_count || 0)}`
        : `${rd.updated_at ?? ''}|${rd.current_stock ?? rd.stock_after ?? ''}`;
      const dedupKey = `${inferredModel}|${dedupAction}|${dedupId}|${dedupSourceRef}|${dedupRowSig}`;
      const now = Date.now();
      const prevTs = _recentSparePartWs.get(dedupKey);
      if (prevTs && (now - prevTs) < SPARE_WS_DEDUP_MS) {
        return;
      }
      _recentSparePartWs.set(dedupKey, now);
      if (_recentSparePartWs.size > 100) {
        for (const [k, ts] of _recentSparePartWs.entries()) {
          if (now - ts >= SPARE_WS_DEDUP_MS) _recentSparePartWs.delete(k);
        }
      }

      this._lastWsSeq += 1;

      if (isBulkEvent) {
        if (inferredModel === 'SparePartCategory') {
          if (this.hasLoadedCategories) {
            this._scheduleCategoriesRefresh();
          }
          if (this.hasLoadedParts) {
            this._schedulePartsRefresh();
          }
          return;
        }
        if (inferredModel === 'SparePartMovement') {
          if (this.hasLoadedMovements) {
            this._scheduleMovementsRefresh();
          }
          if (this.hasLoadedParts) {
            this._schedulePartsRefresh();
          }
          if (this.currentPart?.id) {
            this.fetchPartDetail(this.currentPart.id).catch(() => {});
          }
          this.invalidateSummary();
          if (this.hasLoadedSummary) {
            this._scheduleSummaryRefresh();
          }
          return;
        }
        if (this.hasLoadedParts) {
          this._schedulePartsRefresh();
        }
        if (this.hasLoadedCategories) {
          this._scheduleCategoriesRefresh();
        }
        if (this.hasLoadedMovements) {
          this._scheduleMovementsRefresh();
        }
        if (this.currentPart?.id) {
          this.fetchPartDetail(this.currentPart.id).catch(() => {});
        }
        this.invalidateSummary();
        if (this.hasLoadedSummary) {
          this._scheduleSummaryRefresh();
        }
        return;
      }

      if (inferredModel === 'SparePartCategory') {
        if (hasDeletedIdsList) {
          this._removeCategoriesLocally(recordData.deleted_ids);
          return;
        }

        const res = patchUnscopedList(
          this.categories,
          { action, record_id: recordId, record_data: recordData },
          { prepend: false }
        );

        if (res.needsFullRefresh) {
          if (this.hasLoadedCategories) this._scheduleCategoriesRefresh();
          return;
        }

        if (action === 'deleted' && recordId) {
          this._removeCategoriesLocally([recordId]);
        } else if ((action === 'created' || action === 'updated') && recordData) {
          const catId = Number(recordId || recordData.id || 0);
          if (catId) {
            this.list = this.list.map((p) =>
              Number(p.spare_part_category_id) === catId
                ? { ...p, category: { ...(p.category || {}), ...recordData } }
                : p
            );
          }
        } else if (res.needsSingleFetchId && this.hasLoadedCategories) {
          this._scheduleCategoriesRefresh();
        }
        return;
      }

      if (inferredModel === 'SparePartMovement') {
        const res = patchUnscopedList(
          this.movements,
          { action, record_id: recordId, record_data: recordData },
          {
            prepend: true,
            mapFn: (r, prev) => this._normalizeMovement(r, prev),
          }
        );

        if (res.needsFullRefresh) {
          if (this.hasLoadedMovements) this._scheduleMovementsRefresh();
          if (this.hasLoadedParts) this._schedulePartsRefresh();
          this.invalidateSummary();
          if (this.hasLoadedSummary) this._scheduleSummaryRefresh();
          return;
        }

        const partId = Number(recordData?.spare_part_id || 0);
        if (partId && this.currentPart && Number(this.currentPart.id) === partId) {
          if (!Array.isArray(this.currentPart.movements)) {
            this.currentPart.movements = [];
          }
          patchUnscopedList(
            this.currentPart.movements,
            { action, record_id: recordId, record_data: recordData },
            {
              prepend: true,
              mapFn: (r, prev) => this._normalizeMovement(r, prev),
            }
          );
        }

        // Keep cached part stock aligned immediately if SparePartMovement arrives before SparePart event
        if (partId && action === 'created' && recordData?.stock_after !== undefined) {
          const idx = this.list.findIndex((p) => Number(p.id) === partId);
          if (idx !== -1) {
            const patchedPart = this._normalizePart(
              { current_stock: recordData.stock_after },
              this.list[idx]
            );
            this.list.splice(idx, 1, patchedPart);
          }
          if (this.currentPart && Number(this.currentPart.id) === partId) {
            const updatedCurrent = this._normalizePart(
              { current_stock: recordData.stock_after },
              this.currentPart
            );
            this.currentPart = { ...this.currentPart, ...updatedCurrent };
          }
        }

        if (res.needsSingleFetchId && this.hasLoadedMovements) {
          this._scheduleMovementsRefresh();
        }

        this.invalidateSummary();
        if (this.hasLoadedSummary) {
          this._scheduleSummaryRefresh();
        }
        return;
      }

      // Default: SparePart model
      if (hasDeletedIdsList) {
        this._removePartsLocally(recordData.deleted_ids);
        return;
      }

      const res = patchUnscopedList(
        this.list,
        { action, record_id: recordId, record_data: recordData },
        {
          prepend: true,
          mapFn: (r, prev) => this._normalizePart(r, prev),
        }
      );

      if (res.needsFullRefresh) {
        if (this.hasLoadedParts) this._schedulePartsRefresh();
        this.invalidateSummary();
        if (this.hasLoadedSummary) this._scheduleSummaryRefresh();
        return;
      }

      if (res.needsSingleFetchId && this.hasLoadedParts) {
        this.fetchPartDetail(res.needsSingleFetchId).catch(() => {});
      }

      const targetPartId = Number(recordId || recordData?.id || 0);
      if (action === 'deleted' && targetPartId) {
        this.movements = this.movements.filter((m) => Number(m.spare_part_id) !== targetPartId);
      }
      if (targetPartId && this.currentPart && Number(this.currentPart.id) === targetPartId) {
        if (action === 'deleted') {
          this.currentPart = null;
        } else if (recordData) {
          const existingMovements = Array.isArray(this.currentPart.movements)
            ? this.currentPart.movements
            : undefined;
          const updatedCurrent = this._normalizePart(recordData, this.currentPart);
          this.currentPart = {
            ...this.currentPart,
            ...updatedCurrent,
            ...(existingMovements ? { movements: existingMovements } : {}),
          };
        }
      }

      if ((action === 'created' || action === 'deleted') && this.hasLoadedCategories) {
        this._scheduleCategoriesRefresh();
      }

      this.invalidateSummary();
      if (this.hasLoadedSummary) {
        this._scheduleSummaryRefresh();
      }
    },
  },
});
