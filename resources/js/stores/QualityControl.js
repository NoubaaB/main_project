import axios from 'axios';
import { defineStore } from 'pinia';
import {
  DEFAULT_QUALITY_SETTINGS,
  filterParametersForContext,
} from '@/utils/qcEvaluation';
import { patchUnscopedList } from '@/utils/wsTablePatch';

let _wsInspectionsRefreshTimer = null;

function sortByDisplayOrder(list) {
  if (!Array.isArray(list)) return [];
  return [...list].sort((a, b) => {
    const orderDiff = Number(a?.display_order ?? 0) - Number(b?.display_order ?? 0);
    if (orderDiff !== 0) return orderDiff;
    return Number(a?.id ?? 0) - Number(b?.id ?? 0);
  });
}

function upsertSorted(list, record) {
  if (!Array.isArray(list) || !record || record.id == null) return list;
  const targetId = Number(record.id);
  const idx = list.findIndex((item) => Number(item?.id) === targetId);
  if (idx !== -1) {
    list.splice(idx, 1, { ...list[idx], ...record });
  } else {
    list.push({ ...record });
  }
  const sorted = sortByDisplayOrder(list);
  list.splice(0, list.length, ...sorted);
  return list;
}

export const useQualityControl = defineStore('QualityControl', {
  state: () => ({
    parameters: [],
    templates: [],
    settings: null,
    inspections: [],
    kpis: null,
    loadingParameters: false,
    loadingTemplates: false,
    loadingSettings: false,
    loadingInspections: false,
    parametersLoaded: false,
    templatesLoaded: false,
    settingsLoaded: false,
    inspectionsLoaded: false,
    lastInspectionsParams: {},
  }),

  getters: {
    activeParameters: (state) =>
      sortByDisplayOrder((state.parameters || []).filter((p) => p && p.is_active !== false)),

    activeTemplates: (state) =>
      sortByDisplayOrder((state.templates || []).filter((t) => t && t.is_active !== false)),

    effectiveSettings: (state) => ({
      ...DEFAULT_QUALITY_SETTINGS,
      ...(state.settings && typeof state.settings === 'object' ? state.settings : {}),
    }),

    parametersById: (state) => {
      const map = {};
      for (const param of state.parameters || []) {
        if (param && param.id !== undefined && param.id !== null) {
          map[param.id] = param;
          map[String(param.id)] = param;
        }
      }
      return map;
    },

    getParametersForContext: (state) => (ctx = {}) =>
      filterParametersForContext(state.parameters || [], ctx),
  },

  actions: {
    hydrateBootstrap({ quality_parameters, quality_templates, quality_settings } = {}) {
      if (Array.isArray(quality_parameters)) {
        this.parameters = sortByDisplayOrder(quality_parameters);
        this.parametersLoaded = true;
      }
      if (Array.isArray(quality_templates)) {
        this.templates = sortByDisplayOrder(quality_templates);
        this.templatesLoaded = true;
      }
      if (quality_settings && typeof quality_settings === 'object') {
        this.settings = { ...DEFAULT_QUALITY_SETTINGS, ...quality_settings };
        this.settingsLoaded = true;
      }
    },

    async fetchParameters(force = false) {
      if (!force && this.parametersLoaded && this.parameters.length > 0) {
        return this.parameters;
      }
      this.loadingParameters = true;
      try {
        const res = await axios.get('/api/quality-parameters');
        const list =
          res.data?.parameters ??
          res.data?.quality_parameters ??
          (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);
        this.parameters = sortByDisplayOrder(list);
        this.parametersLoaded = true;
        return this.parameters;
      } finally {
        this.loadingParameters = false;
      }
    },

    async fetchTemplates(force = false) {
      if (!force && this.templatesLoaded && this.templates.length > 0) {
        return this.templates;
      }
      this.loadingTemplates = true;
      try {
        const res = await axios.get('/api/quality-templates');
        const list =
          res.data?.templates ??
          res.data?.quality_templates ??
          (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);
        this.templates = sortByDisplayOrder(list);
        this.templatesLoaded = true;
        return this.templates;
      } finally {
        this.loadingTemplates = false;
      }
    },

    async fetchSettings(force = false) {
      if (!force && this.settingsLoaded && this.settings) {
        return this.effectiveSettings;
      }
      this.loadingSettings = true;
      try {
        const res = await axios.get('/api/quality-settings');
        const raw =
          res.data?.settings ??
          res.data?.quality_setting ??
          res.data?.quality_settings ??
          res.data?.data ??
          res.data;
        if (raw && typeof raw === 'object') {
          this.settings = { ...DEFAULT_QUALITY_SETTINGS, ...raw };
          this.settingsLoaded = true;
        }
        return this.effectiveSettings;
      } finally {
        this.loadingSettings = false;
      }
    },

    async fetchInspections(params = {}) {
      this.loadingInspections = true;
      this.lastInspectionsParams = { ...(params || {}) };
      try {
        const res = await axios.get('/api/quality-controls', { params: this.lastInspectionsParams });
        const list =
          res.data?.quality_controls ??
          res.data?.inspections ??
          (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);
        this.inspections = list;
        this.kpis = res.data?.kpis ?? res.data?.summary ?? null;
        this.inspectionsLoaded = true;
        return {
          quality_controls: this.inspections,
          kpis: this.kpis,
        };
      } finally {
        this.loadingInspections = false;
      }
    },

    async fetchByIds(ids) {
      const rawList = Array.isArray(ids)
        ? ids
        : typeof ids === 'string'
          ? ids.split(',')
          : ids != null
            ? [ids]
            : [];
      const orderedIds = [];
      const seen = new Set();
      for (const raw of rawList) {
        const num = Number(raw);
        if (Number.isFinite(num) && num > 0 && !seen.has(num)) {
          seen.add(num);
          orderedIds.push(num);
        }
      }
      if (orderedIds.length === 0) return [];

      const res = await axios.get('/api/quality-controls', {
        params: { ids: orderedIds },
      });
      const list =
        res.data?.quality_controls ??
        res.data?.inspections ??
        (Array.isArray(res.data?.data) ? res.data.data : Array.isArray(res.data) ? res.data : []);

      const byId = new Map(list.map((qc) => [Number(qc?.id), qc]));
      const ordered = [];
      for (const id of orderedIds) {
        if (byId.has(id)) {
          ordered.push(byId.get(id));
        }
      }
      return ordered;
    },

    async fetchBySource(sourceType, sourceId) {
      if (!sourceType || !sourceId) return [];
      const res = await axios.get(
        `/api/quality-controls/by-source/${encodeURIComponent(sourceType)}/${encodeURIComponent(sourceId)}`
      );
      return res.data?.quality_controls ?? res.data?.data ?? [];
    },

    async fetchSourceOptions(sourceType, params = {}) {
      if (!sourceType || sourceType === 'standalone') return [];
      const res = await axios.get(
        `/api/quality-controls/source-options/${encodeURIComponent(sourceType)}`,
        { params }
      );
      return res.data?.options ?? res.data?.records ?? res.data?.data ?? [];
    },

    async createParameter(payload) {
      const res = await axios.post('/api/quality-parameters', payload);
      const saved = res.data?.parameter ?? res.data?.quality_parameter ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        upsertSorted(this.parameters, saved);
        this.parametersLoaded = true;
      }
      return saved;
    },

    async updateParameter(id, payload) {
      const res = await axios.put(`/api/quality-parameters/${id}`, payload);
      const saved = res.data?.parameter ?? res.data?.quality_parameter ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        upsertSorted(this.parameters, saved);
      }
      return saved;
    },

    async toggleParameterActive(id, isActive) {
      const res = await axios.patch(`/api/quality-parameters/${id}/toggle-active`, {
        is_active: Boolean(isActive),
      });
      const saved = res.data?.parameter ?? res.data?.quality_parameter ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        upsertSorted(this.parameters, saved);
      } else {
        const idx = this.parameters.findIndex((p) => Number(p?.id) === Number(id));
        if (idx !== -1) {
          this.parameters.splice(idx, 1, {
            ...this.parameters[idx],
            is_active: Boolean(isActive),
          });
        }
      }
      return saved;
    },

    async reorderParameters(order) {
      const normalized = Array.isArray(order)
        ? order.map((entry, idx) =>
            typeof entry === 'object' && entry !== null
              ? { id: Number(entry.id), display_order: Number(entry.display_order ?? (idx + 1) * 10) }
              : { id: Number(entry), display_order: (idx + 1) * 10 }
          )
        : [];
      const res = await axios.post('/api/quality-parameters/reorder', { items: normalized });
      const returnedList = res.data?.quality_parameters ?? res.data?.parameters;
      if (Array.isArray(returnedList)) {
        this.parameters = sortByDisplayOrder(returnedList);
      } else if (normalized.length > 0) {
        const orderMap = new Map(normalized.map((item) => [item.id, item.display_order]));
        this.parameters = sortByDisplayOrder(
          this.parameters.map((p) =>
            orderMap.has(Number(p.id)) ? { ...p, display_order: orderMap.get(Number(p.id)) } : p
          )
        );
      }
      return this.parameters;
    },

    async deleteParameter(id) {
      await axios.delete(`/api/quality-parameters/${id}`);
      const targetId = Number(id);
      this.parameters = this.parameters.filter((p) => Number(p?.id) !== targetId);
      return true;
    },

    async createTemplate(payload) {
      const res = await axios.post('/api/quality-templates', payload);
      const saved = res.data?.template ?? res.data?.quality_template ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        if (saved.is_default) {
          this.templates = this.templates.map((t) =>
            t.source_module === saved.source_module &&
            t.storage_type === saved.storage_type &&
            Number(t.id) !== Number(saved.id)
              ? { ...t, is_default: false }
              : t
          );
        }
        upsertSorted(this.templates, saved);
        this.templatesLoaded = true;
      }
      return saved;
    },

    async updateTemplate(id, payload) {
      const res = await axios.put(`/api/quality-templates/${id}`, payload);
      const saved = res.data?.template ?? res.data?.quality_template ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        if (saved.is_default) {
          this.templates = this.templates.map((t) =>
            t.source_module === saved.source_module &&
            t.storage_type === saved.storage_type &&
            Number(t.id) !== Number(saved.id)
              ? { ...t, is_default: false }
              : t
          );
        }
        upsertSorted(this.templates, saved);
      }
      return saved;
    },

    async deleteTemplate(id) {
      await axios.delete(`/api/quality-templates/${id}`);
      const targetId = Number(id);
      this.templates = this.templates.filter((t) => Number(t?.id) !== targetId);
      return true;
    },

    async saveSettings(payload) {
      const res = await axios.put('/api/quality-settings', payload);
      const saved =
        res.data?.settings ??
        res.data?.quality_setting ??
        res.data?.quality_settings ??
        res.data?.data ??
        res.data;
      if (saved && typeof saved === 'object') {
        this.settings = { ...DEFAULT_QUALITY_SETTINGS, ...saved };
        this.settingsLoaded = true;
      }
      return this.effectiveSettings;
    },

    async resetSettings() {
      const res = await axios.post('/api/quality-settings/reset');
      const saved =
        res.data?.settings ??
        res.data?.quality_setting ??
        res.data?.quality_settings ??
        res.data?.data ??
        res.data;
      this.settings = {
        ...DEFAULT_QUALITY_SETTINGS,
        ...(saved && typeof saved === 'object' ? saved : {}),
      };
      this.settingsLoaded = true;
      return this.effectiveSettings;
    },

    async createInspection(payload) {
      const res = await axios.post('/api/quality-control', payload);
      const saved = res.data?.quality_control ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        patchUnscopedList(this.inspections, {
          action: 'created',
          record_id: Number(saved.id),
          record_data: saved,
        });
      }
      return saved;
    },

    async updateInspection(id, payload) {
      const res = await axios.put(`/api/quality-control/${id}`, payload);
      const saved = res.data?.quality_control ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        patchUnscopedList(this.inspections, {
          action: 'updated',
          record_id: Number(saved.id),
          record_data: saved,
        });
      }
      return saved;
    },

    async deleteInspection(id) {
      await axios.delete(`/api/quality-control/${id}`);
      const targetId = Number(id);
      this.inspections = this.inspections.filter((qc) => Number(qc?.id) !== targetId);
      return true;
    },

    async approveInspection(id, payload) {
      const res = await axios.post(`/api/quality-control/${id}/approve`, payload);
      const saved = res.data?.quality_control ?? res.data?.data ?? res.data;
      if (saved && saved.id != null) {
        patchUnscopedList(this.inspections, {
          action: 'updated',
          record_id: Number(saved.id),
          record_data: saved,
        });
      }
      return saved;
    },

    async bulkApproveInspections(ids, payload = {}) {
      const cleanIds = Array.isArray(ids)
        ? [...new Set(ids.map((n) => Number(n)).filter((n) => Number.isFinite(n) && n > 0))]
        : [];
      if (cleanIds.length === 0) {
        return { updated_count: 0, updated_ids: [], quality_controls: [] };
      }

      const res = await axios.post('/api/quality-controls/bulk-approve', {
        ids: cleanIds,
        ...(payload && typeof payload === 'object' ? payload : {}),
      });

      const updatedList = Array.isArray(res.data?.quality_controls)
        ? res.data.quality_controls
        : Array.isArray(res.data?.data)
          ? res.data.data
          : [];

      if (updatedList.length > 0) {
        for (const qc of updatedList) {
          if (qc && qc.id != null) {
            patchUnscopedList(this.inspections, {
              action: 'updated',
              record_id: Number(qc.id),
              record_data: qc,
            });
          }
        }
      } else if (payload && typeof payload === 'object' && payload.approval_status) {
        const updatedSet = new Set(
          Array.isArray(res.data?.updated_ids) && res.data.updated_ids.length > 0
            ? res.data.updated_ids.map((n) => Number(n))
            : cleanIds
        );
        for (let i = 0; i < this.inspections.length; i += 1) {
          const existing = this.inspections[i];
          if (existing && updatedSet.has(Number(existing.id))) {
            this.inspections.splice(i, 1, {
              ...existing,
              approval_status: payload.approval_status,
              reinspection_required: payload.approval_status === 'needs_reinspection',
            });
          }
        }
      }

      return res.data;
    },

    async bulkDeleteInspections(ids) {
      const cleanIds = Array.isArray(ids)
        ? [...new Set(ids.map((n) => Number(n)).filter((n) => Number.isFinite(n) && n > 0))]
        : [];
      if (cleanIds.length === 0) {
        return { deleted_count: 0, deleted_ids: [] };
      }

      const res = await axios.post('/api/quality-controls/bulk-delete', {
        ids: cleanIds,
      });

      const deletedIds =
        Array.isArray(res.data?.deleted_ids) && res.data.deleted_ids.length > 0
          ? res.data.deleted_ids.map((n) => Number(n))
          : cleanIds;
      const deletedSet = new Set(deletedIds);
      this.inspections = this.inspections.filter((qc) => !deletedSet.has(Number(qc?.id)));

      return res.data;
    },

    scheduleCoalescedInspectionsRefresh() {
      if (_wsInspectionsRefreshTimer) {
        clearTimeout(_wsInspectionsRefreshTimer);
      }
      _wsInspectionsRefreshTimer = setTimeout(() => {
        _wsInspectionsRefreshTimer = null;
        this.fetchInspections(this.lastInspectionsParams || {}).catch(() => {});
      }, 120);
    },

    patchParameterFromWs(action, id, data) {
      const act = String(action || '').toLowerCase();
      if (act === 'deleted') {
        const targetId = Number(id || data?.id || 0);
        if (targetId) {
          this.parameters = this.parameters.filter((p) => Number(p?.id) !== targetId);
        }
        return;
      }
      if (act === 'reordered' || Boolean(data?.reordered) || (!data && act !== 'deleted')) {
        this.fetchParameters(true).catch(() => {});
        return;
      }
      if (data && typeof data === 'object' && (data.id != null || id)) {
        upsertSorted(this.parameters, { ...data, id: data.id ?? id });
        this.parametersLoaded = true;
      } else {
        this.fetchParameters(true).catch(() => {});
      }
    },

    patchTemplateFromWs(action, id, data) {
      const act = String(action || '').toLowerCase();
      if (act === 'deleted') {
        const targetId = Number(id || data?.id || 0);
        if (targetId) {
          this.templates = this.templates.filter((t) => Number(t?.id) !== targetId);
        }
        return;
      }
      if (data && typeof data === 'object' && (data.id != null || id)) {
        const record = { ...data, id: data.id ?? id };
        if (record.is_default) {
          this.templates = this.templates.map((t) =>
            t.source_module === record.source_module &&
            t.storage_type === record.storage_type &&
            Number(t.id) !== Number(record.id)
              ? { ...t, is_default: false }
              : t
          );
        }
        upsertSorted(this.templates, record);
        this.templatesLoaded = true;
      } else {
        this.fetchTemplates(true).catch(() => {});
      }
    },

    patchSettingFromWs(data) {
      if (data && typeof data === 'object' && Object.keys(data).length > 0) {
        this.settings = {
          ...DEFAULT_QUALITY_SETTINGS,
          ...(this.settings || {}),
          ...data,
        };
        this.settingsLoaded = true;
      } else {
        this.fetchSettings(true).catch(() => {});
      }
    },

    patchInspectionFromWs(action, id, data) {
      const act = String(action || '').toLowerCase();
      const deletedIds = Array.isArray(data?.deleted_ids)
        ? data.deleted_ids.map((n) => Number(n)).filter((n) => Number.isFinite(n) && n > 0)
        : [];
      const updatedIds = Array.isArray(data?.updated_ids)
        ? data.updated_ids.map((n) => Number(n)).filter((n) => Number.isFinite(n) && n > 0)
        : [];
      const hasBulkCounts =
        Number(data?.deleted_count || 0) > 0 ||
        Number(data?.updated_count || 0) > 0 ||
        Boolean(data?.is_bulk_summary);
      const isBulkPayload =
        deletedIds.length > 0 ||
        updatedIds.length > 0 ||
        hasBulkCounts ||
        act.startsWith('bulk') ||
        act === 'refresh';

      if (isBulkPayload) {
        if (deletedIds.length > 0) {
          const delSet = new Set(deletedIds);
          this.inspections = this.inspections.filter((qc) => !delSet.has(Number(qc?.id)));
        }
        if (
          this.inspectionsLoaded ||
          this.inspections.length > 0 ||
          Object.keys(this.lastInspectionsParams || {}).length > 0
        ) {
          this.scheduleCoalescedInspectionsRefresh();
        }
        return;
      }

      const targetId = Number(id || data?.id || 0);
      if (act === 'deleted') {
        if (targetId) {
          this.inspections = this.inspections.filter((qc) => Number(qc?.id) !== targetId);
        }
        return;
      }
      if (data && typeof data === 'object' && targetId) {
        patchUnscopedList(this.inspections, {
          action: act === 'created' ? 'created' : 'updated',
          record_id: targetId,
          record_data: { ...data, id: targetId },
        });
      } else if (
        this.inspectionsLoaded ||
        this.inspections.length > 0 ||
        Object.keys(this.lastInspectionsParams || {}).length > 0
      ) {
        this.scheduleCoalescedInspectionsRefresh();
      }
    },
  },
});
