import { defineStore } from 'pinia';
import axios from 'axios';
import i18n from '@/plugins/i18n';
import { useAuth } from '@/stores/Auth';
import { useAiChat } from '@/stores/aiChat';
import { getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch';

const API_BASE = '/api/ai/business-knowledge';
const LOCAL_DEDUP_TTL_MS = 10000;

function defaultCapabilities() {
  return {
    view: false,
    use: false,
    create: false,
    edit: false,
    test: false,
    approve: false,
    archive: false,
    raw: {},
  };
}

function defaultFilters() {
  return {
    q: '',
    category: '',
    scope: '',
    status: '',
    includeArchived: false,
  };
}

function defaultUsageLogsMeta() {
  return {
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 0,
  };
}

function tSafe(key, params = {}, fallback = '') {
  try {
    if (i18n?.global?.t) {
      const res = i18n.global.t(key, params);
      if (res && res !== key) return res;
    }
  } catch {
    // ignore i18n errors
  }
  return fallback || key;
}

function currentUiLang() {
  try {
    const loc = i18n?.global?.locale;
    const val = typeof loc === 'string' ? loc : (loc?.value || 'en');
    const clean = String(val).trim().toLowerCase().slice(0, 2);
    return ['en', 'fr', 'es'].includes(clean) ? clean : 'en';
  } catch {
    return 'en';
  }
}

function pickLocalizedField(obj, prefix) {
  if (!obj || typeof obj !== 'object') return '';
  const lang = currentUiLang();
  const order = lang === 'fr'
    ? [`${prefix}_fr`, `${prefix}_en`, `${prefix}_es`, `${prefix}_ar`]
    : (lang === 'es'
      ? [`${prefix}_es`, `${prefix}_en`, `${prefix}_fr`, `${prefix}_ar`]
      : [`${prefix}_en`, `${prefix}_fr`, `${prefix}_es`, `${prefix}_ar`]);
  for (const field of order) {
    const v = obj[field];
    if (typeof v === 'string' && v.trim()) return v.trim();
  }
  return '';
}

function extractApiError(err, fallback = 'Error') {
  const data = err?.response?.data;
  if (data && typeof data === 'object') {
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
  return err?.message || fallback;
}

function resolveLifecycleMeta(modelKind, lifecycleAction, status = '') {
  const act = String(lifecycleAction || 'updated').toLowerCase();
  const iconMap = {
    created: modelKind === 'note' ? 'mdi-note-plus-outline' : 'mdi-book-plus-outline',
    updated: modelKind === 'note' ? 'mdi-note-edit-outline' : 'mdi-book-edit-outline',
    version_created: 'mdi-source-branch-plus',
    submitted: 'mdi-send-check-outline',
    approved: 'mdi-check-decagram-outline',
    rejected: 'mdi-close-octagon-outline',
    rolled_back: 'mdi-history',
    archived: 'mdi-archive-outline',
  };
  const colorMap = {
    created: '#42A5F5',
    updated: '#42A5F5',
    version_created: '#42A5F5',
    submitted: '#42A5F5',
    approved: 'success',
    rejected: 'error',
    rolled_back: '#42A5F5',
    archived: 'light-green-darken-1',
  };
  const titleKeyMap = {
    created: modelKind === 'note' ? 'ai_bk_snackbar_note_created' : 'ai_bk_snackbar_rule_created',
    updated: modelKind === 'note' ? 'ai_bk_snackbar_note_updated' : 'ai_bk_snackbar_rule_updated',
    version_created: 'ai_bk_snackbar_version_branched',
    submitted: modelKind === 'note' ? 'ai_bk_snackbar_note_submitted' : 'ai_bk_snackbar_rule_submitted',
    approved: modelKind === 'note' ? 'ai_bk_snackbar_note_approved' : 'ai_bk_snackbar_rule_approved',
    rejected: modelKind === 'note' ? 'ai_bk_snackbar_note_rejected' : 'ai_bk_snackbar_rule_rejected',
    rolled_back: 'ai_bk_snackbar_rule_rolled_back',
    archived: modelKind === 'note' ? 'ai_bk_snackbar_note_archived' : 'ai_bk_snackbar_rule_archived',
  };
  const statusFallback = status || act;
  return {
    icon: iconMap[act] || 'mdi-book-education-outline',
    color: colorMap[act] || '#42A5F5',
    titleKey: titleKeyMap[act] || (modelKind === 'note' ? 'ai_bk_snackbar_note_updated' : 'ai_bk_snackbar_rule_updated'),
    statusLabel: tSafe(`ai_bk_status_${statusFallback}`, {}, statusFallback),
  };
}

let _inFlightCapabilities = null;
let _inFlightSources = null;
let _inFlightRules = null;
let _inFlightRulesKey = '';
let _inFlightNotes = null;
let _inFlightNotesKey = '';
const _recentLocalEvents = new Map();

function pruneLocalDedup(now = Date.now()) {
  if (_recentLocalEvents.size <= 100) return;
  for (const [k, ts] of _recentLocalEvents.entries()) {
    if (now - ts >= LOCAL_DEDUP_TTL_MS) {
      _recentLocalEvents.delete(k);
    }
  }
}

export const useAiBusinessKnowledge = defineStore('aiBusinessKnowledge', {
  state: () => ({
    capabilities: defaultCapabilities(),
    capabilitiesLoaded: false,
    capabilitiesSeq: null,

    sources: [],
    sourceCatalog: {
      sources: [],
      aggregates: [],
      operators: [],
      runtime_filters: [],
      rounding_modes: [],
      zero_denominator_policies: [],
      null_policies: [],
    },
    sourcesLoaded: false,
    sourcesSeq: null,

    rules: [],
    rulesLoaded: false,
    rulesSeq: null,
    lastRulesParamsKey: '',

    selectedRule: null,
    selectedRuleSourceAccess: null,

    notes: [],
    notesLoaded: false,
    notesSeq: null,
    lastNotesParamsKey: '',

    usageLogs: [],
    usageLogsMeta: defaultUsageLogsMeta(),

    loading: false,
    loadingDetail: false,
    loadingNotes: false,
    loadingUsageLogs: false,
    testing: false,
    previewing: false,
    saving: false,
    error: null,

    filters: defaultFilters(),
    lastTestResult: null,
    lastPreviewResult: null,
  }),

  getters: {
    canView: (state) => Boolean(state.capabilities?.view),
    canUse: (state) => Boolean(state.capabilities?.use),
    canCreate: (state) => Boolean(state.capabilities?.create),
    canEdit: (state) => Boolean(state.capabilities?.edit),
    canTest: (state) => Boolean(state.capabilities?.test),
    canApprove: (state) => Boolean(state.capabilities?.approve),
    canArchive: (state) => Boolean(state.capabilities?.archive),
    activeRulesCount: (state) =>
      (state.rules || []).filter((r) => !r.is_archived && r.active_version_id).length,
    pendingRulesCount: (state) =>
      (state.rules || []).filter((r) =>
        (r.versions || []).some((v) => v.status === 'pending') || r.latest_version?.status === 'pending'
      ).length,
    activeNotesCount: (state) =>
      (state.notes || []).filter((n) => n.status === 'active').length,
  },

  actions: {
    setFilters(partial = {}) {
      this.filters = {
        ...this.filters,
        ...partial,
      };
    },

    resetFilters() {
      this.filters = defaultFilters();
    },

    resetCache() {
      _inFlightCapabilities = null;
      _inFlightSources = null;
      _inFlightRules = null;
      _inFlightRulesKey = '';
      _inFlightNotes = null;
      _inFlightNotesKey = '';
      _recentLocalEvents.clear();

      this.capabilities = defaultCapabilities();
      this.capabilitiesLoaded = false;
      this.capabilitiesSeq = null;
      this.sources = [];
      this.sourceCatalog = {
        sources: [],
        aggregates: [],
        operators: [],
        runtime_filters: [],
        rounding_modes: [],
        zero_denominator_policies: [],
        null_policies: [],
      };
      this.sourcesLoaded = false;
      this.sourcesSeq = null;
      this.rules = [];
      this.rulesLoaded = false;
      this.rulesSeq = null;
      this.lastRulesParamsKey = '';
      this.selectedRule = null;
      this.selectedRuleSourceAccess = null;
      this.notes = [];
      this.notesLoaded = false;
      this.notesSeq = null;
      this.lastNotesParamsKey = '';
      this.usageLogs = [];
      this.usageLogsMeta = defaultUsageLogsMeta();
      this.loading = false;
      this.loadingDetail = false;
      this.loadingNotes = false;
      this.loadingUsageLogs = false;
      this.testing = false;
      this.previewing = false;
      this.saving = false;
      this.error = null;
      this.filters = defaultFilters();
      this.lastTestResult = null;
      this.lastPreviewResult = null;
    },

    _markLocalMutation(model, id, action) {
      const now = Date.now();
      _recentLocalEvents.set(`${model}|${Number(id || 0)}|${action}`, now);
      pruneLocalDedup(now);
    },

    _isRecentLocalMutation(model, id, action) {
      const now = Date.now();
      const key = `${model}|${Number(id || 0)}|${action}`;
      const ts = _recentLocalEvents.get(key);
      return Boolean(ts && (now - ts) < LOCAL_DEDUP_TTL_MS);
    },

    _upsertRuleInList(rule) {
      if (!rule || !rule.id) return;
      const idx = this.rules.findIndex((r) => Number(r.id) === Number(rule.id));
      if (idx !== -1) {
        this.rules.splice(idx, 1, { ...this.rules[idx], ...rule });
      } else if (this.rulesLoaded) {
        this.rules.unshift(rule);
      }
      if (this.selectedRule && Number(this.selectedRule.id) === Number(rule.id)) {
        this.selectedRule = { ...this.selectedRule, ...rule };
      }
    },

    _upsertNoteInList(note) {
      if (!note || !note.id) return;
      const idx = this.notes.findIndex((n) => Number(n.id) === Number(note.id));
      if (idx !== -1) {
        this.notes.splice(idx, 1, { ...this.notes[idx], ...note });
      } else if (this.notesLoaded) {
        this.notes.unshift(note);
      }
    },

    _notifySummarySnackbar({
      modelKind = 'rule',
      lifecycleAction = 'updated',
      code = '',
      versionNumber = null,
      title = '',
      status = '',
      actor = '',
      realtime = false,
      extraDetails = [],
    }) {
      try {
        const aiChat = useAiChat();
        const auth = useAuth();
        const meta = resolveLifecycleMeta(modelKind, lifecycleAction, status);
        const versionBadge = versionNumber ? `v${versionNumber}` : '';
        const subtitleParts = [code, versionBadge, title].filter(Boolean);
        const details = [
          code ? { label: tSafe('code', {}, 'Code'), value: code, icon: 'mdi-identifier' } : null,
          versionBadge ? { label: tSafe('ai_bk_version', {}, 'Version'), value: versionBadge, icon: 'mdi-source-branch' } : null,
          meta.statusLabel ? { label: tSafe('status', {}, 'Status'), value: meta.statusLabel, icon: 'mdi-tag-outline' } : null,
          ...extraDetails,
        ].filter(Boolean);

        aiChat.showSummarySnackbar({
          title: tSafe(meta.titleKey, { code: code || '', version: versionBadge }, meta.titleKey),
          subtitle: subtitleParts.join(' • '),
          icon: meta.icon,
          color: meta.color,
          progressColor: '#42A5F5',
          actor: actor || auth.user?.name || '',
          realtime: Boolean(realtime),
          details,
        });
      } catch (e) {
        console.warn('[aiBusinessKnowledge] Failed to display Summary Snackbar:', e);
      }
    },

    _notifyRuleMutation(lifecycleAction, data, fallbackRule = null) {
      const rule = data?.rule || fallbackRule || this.selectedRule || {};
      const ver = data?.version || rule?.latest_version || rule?.active_version || null;
      const sn = data?.snackbar || {};
      const id = Number(rule?.id || sn?.rule_id || 0);
      this._markLocalMutation('AiBusinessRule', id, lifecycleAction);

      const displayName =
        pickLocalizedField(sn, 'name') ||
        pickLocalizedField(ver, 'name') ||
        pickLocalizedField(rule?.latest_version, 'name') ||
        pickLocalizedField(rule?.active_version, 'name') ||
        '';

      this._notifySummarySnackbar({
        modelKind: 'rule',
        lifecycleAction,
        code: sn?.code || rule?.code || '',
        versionNumber: sn?.version_number || ver?.version_number || rule?.latest_version_number || null,
        title: displayName,
        status: sn?.status || ver?.status || (rule?.is_archived ? 'archived' : ''),
        actor: sn?.actor_name || '',
        realtime: false,
      });
    },

    _notifyNoteMutation(lifecycleAction, data, fallbackNote = null) {
      const note = data?.note || fallbackNote || {};
      const sn = data?.snackbar || {};
      const id = Number(note?.id || sn?.note_id || 0);
      this._markLocalMutation('AiBusinessKnowledgeNote', id, lifecycleAction);

      const displayTitle =
        pickLocalizedField(sn, 'title') ||
        pickLocalizedField(note, 'title') ||
        '';

      this._notifySummarySnackbar({
        modelKind: 'note',
        lifecycleAction,
        code: sn?.code || note?.code || '',
        versionNumber: null,
        title: displayTitle,
        status: sn?.status || note?.status || '',
        actor: sn?.actor_name || '',
        realtime: false,
      });
    },

    async fetchCapabilities(force = false) {
      if (!force && this.capabilitiesLoaded && !hasMissedWsSince(this.capabilitiesSeq)) {
        return this.capabilities;
      }
      if (!force && _inFlightCapabilities) {
        return _inFlightCapabilities;
      }

      _inFlightCapabilities = (async () => {
        try {
          const { data } = await axios.get(`${API_BASE}/capabilities`);
          const perms = data?.permissions && typeof data.permissions === 'object'
            ? data.permissions
            : {};
          this.capabilities = {
            view: Boolean(perms.view),
            use: Boolean(perms.use),
            create: Boolean(perms.create),
            edit: Boolean(perms.edit),
            test: Boolean(perms.test),
            approve: Boolean(perms.approve),
            archive: Boolean(perms.archive),
            raw: perms.raw && typeof perms.raw === 'object' ? perms.raw : {},
          };
          this.capabilitiesLoaded = true;
          this.capabilitiesSeq = getWsReconnectSeq();
          return this.capabilities;
        } catch (err) {
          if (err?.response?.status === 403 || err?.response?.status === 401) {
            this.capabilities = defaultCapabilities();
            this.capabilitiesLoaded = true;
            this.capabilitiesSeq = getWsReconnectSeq();
            return this.capabilities;
          }
          this.error = extractApiError(err);
          throw err;
        } finally {
          _inFlightCapabilities = null;
        }
      })();

      return _inFlightCapabilities;
    },

    async fetchSources(force = false) {
      if (!force && this.sourcesLoaded && !hasMissedWsSince(this.sourcesSeq)) {
        return this.sourceCatalog;
      }
      if (!force && _inFlightSources) {
        return _inFlightSources;
      }

      _inFlightSources = (async () => {
        try {
          const { data } = await axios.get(`${API_BASE}/sources`);
          const list = Array.isArray(data?.sources) ? data.sources : [];
          this.sources = list;
          this.sourceCatalog = {
            sources: list,
            aggregates: Array.isArray(data?.aggregates) ? data.aggregates : [],
            operators: Array.isArray(data?.operators) ? data.operators : [],
            runtime_filters: Array.isArray(data?.runtime_filters) ? data.runtime_filters : [],
            rounding_modes: Array.isArray(data?.rounding_modes) ? data.rounding_modes : [],
            zero_denominator_policies: Array.isArray(data?.zero_denominator_policies) ? data.zero_denominator_policies : [],
            null_policies: Array.isArray(data?.null_policies) ? data.null_policies : [],
          };
          this.sourcesLoaded = true;
          this.sourcesSeq = getWsReconnectSeq();
          return this.sourceCatalog;
        } catch (err) {
          this.error = extractApiError(err);
          throw err;
        } finally {
          _inFlightSources = null;
        }
      })();

      return _inFlightSources;
    },

    async fetchRules(params = {}, { force = false } = {}) {
      const merged = {
        q: params.q !== undefined ? params.q : this.filters.q,
        category: params.category !== undefined ? params.category : this.filters.category,
        scope: params.scope !== undefined ? params.scope : this.filters.scope,
        status: params.status !== undefined ? params.status : this.filters.status,
        include_archived: params.include_archived !== undefined
          ? (params.include_archived ? 1 : 0)
          : ((params.includeArchived !== undefined ? params.includeArchived : this.filters.includeArchived) ? 1 : 0),
      };

      const cleanParams = {};
      if (String(merged.q || '').trim()) cleanParams.q = String(merged.q).trim();
      if (String(merged.category || '').trim()) cleanParams.category = String(merged.category).trim();
      if (String(merged.scope || '').trim()) cleanParams.scope = String(merged.scope).trim();
      if (String(merged.status || '').trim()) cleanParams.status = String(merged.status).trim();
      if (merged.include_archived) cleanParams.include_archived = 1;

      const paramsKey = JSON.stringify(cleanParams);

      if (
        !force &&
        this.rulesLoaded &&
        this.lastRulesParamsKey === paramsKey &&
        !hasMissedWsSince(this.rulesSeq)
      ) {
        return this.rules;
      }

      if (!force && _inFlightRules && _inFlightRulesKey === paramsKey) {
        return _inFlightRules;
      }

      this.loading = true;
      this.error = null;
      _inFlightRulesKey = paramsKey;

      _inFlightRules = (async () => {
        try {
          const { data } = await axios.get(`${API_BASE}/rules`, { params: cleanParams });
          const list = Array.isArray(data?.rules) ? data.rules : [];
          this.rules = list;
          this.rulesLoaded = true;
          this.rulesSeq = getWsReconnectSeq();
          this.lastRulesParamsKey = paramsKey;

          if (this.selectedRule?.id) {
            const matched = list.find((r) => Number(r.id) === Number(this.selectedRule.id));
            if (matched) {
              this.selectedRule = { ...this.selectedRule, ...matched };
            }
          }
          return list;
        } catch (err) {
          this.error = extractApiError(err);
          throw err;
        } finally {
          if (_inFlightRulesKey === paramsKey) {
            _inFlightRules = null;
            _inFlightRulesKey = '';
          }
          this.loading = false;
        }
      })();

      return _inFlightRules;
    },

    async fetchRuleDetail(ruleId) {
      if (!ruleId) return null;
      this.loadingDetail = true;
      this.error = null;
      try {
        const { data } = await axios.get(`${API_BASE}/rules/${ruleId}`);
        const rule = data?.rule || null;
        this.selectedRuleSourceAccess = data?.source_access || null;
        if (rule) {
          const enriched = data?.source_access
            ? { ...rule, source_access: data.source_access }
            : rule;
          this.selectedRule = enriched;
          this._upsertRuleInList(rule);
        }
        return this.selectedRule;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.loadingDetail = false;
      }
    },

    async createRule(payload) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/rules`, payload);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('created', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async branchVersion(ruleId, payload = {}) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/rules/${ruleId}/versions`, payload);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('version_created', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async updateDraftVersion(versionId, payload) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.put(`${API_BASE}/versions/${versionId}`, payload);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('updated', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async submitVersion(versionId) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/versions/${versionId}/submit`);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('submitted', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async approveVersion(versionId, payload = {}) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/versions/${versionId}/approve`, payload);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('approved', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async rejectVersion(versionId, reason) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/versions/${versionId}/reject`, { reason });
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('rejected', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async rollbackRule(ruleId, payload) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/rules/${ruleId}/rollback`, payload);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          this.selectedRule = data.rule;
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('rolled_back', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async archiveRule(ruleId, reason = null) {
      this.saving = true;
      this.error = null;
      try {
        const body = reason ? { reason } : {};
        const { data } = await axios.post(`${API_BASE}/rules/${ruleId}/archive`, body);
        if (data?.rule) {
          this._upsertRuleInList(data.rule);
          if (this.selectedRule && Number(this.selectedRule.id) === Number(data.rule.id)) {
            this.selectedRule = data.rule;
          }
        }
        this.rulesSeq = getWsReconnectSeq();
        this._notifyRuleMutation('archived', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async saveFixtures(versionId, fixtures, mode = 'replace') {
      this.saving = true;
      this.error = null;
      try {
        const body = Array.isArray(fixtures) ? { tests: fixtures, mode } : fixtures;
        const { data } = await axios.post(`${API_BASE}/versions/${versionId}/tests`, body);
        const savedTests = Array.isArray(data?.tests) ? data.tests : [];
        if (this.selectedRule?.versions && Array.isArray(this.selectedRule.versions)) {
          const vIdx = this.selectedRule.versions.findIndex((v) => Number(v.id) === Number(versionId));
          if (vIdx !== -1) {
            this.selectedRule.versions.splice(vIdx, 1, {
              ...this.selectedRule.versions[vIdx],
              tests: savedTests,
            });
          }
        }
        this._notifySummarySnackbar({
          modelKind: 'rule',
          lifecycleAction: 'updated',
          code: this.selectedRule?.code || '',
          versionNumber: null,
          title: tSafe('ai_bk_fixtures_saved', { count: savedTests.length }, `${savedTests.length} test fixtures saved`),
          status: 'draft',
          realtime: false,
        });
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async runTests(versionId, sampleInputs = null) {
      this.testing = true;
      this.error = null;
      try {
        const body = sampleInputs && typeof sampleInputs === 'object'
          ? { sample_inputs: sampleInputs }
          : {};
        const { data } = await axios.post(`${API_BASE}/versions/${versionId}/run-tests`, body);
        this.lastTestResult = data;
        if (Array.isArray(data?.tests) && this.selectedRule?.versions) {
          const vIdx = this.selectedRule.versions.findIndex((v) => Number(v.id) === Number(versionId));
          if (vIdx !== -1) {
            this.selectedRule.versions.splice(vIdx, 1, {
              ...this.selectedRule.versions[vIdx],
              tests: data.tests,
            });
          }
        }
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.testing = false;
      }
    },

    async previewPeriod(versionId, params) {
      this.previewing = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/versions/${versionId}/preview-period`, params);
        this.lastPreviewResult = data;
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.previewing = false;
      }
    },

    async fetchNotes(params = {}, { force = false } = {}) {
      const cleanParams = {};
      if (String(params.q || '').trim()) cleanParams.q = String(params.q).trim();
      if (String(params.category || '').trim()) cleanParams.category = String(params.category).trim();
      if (String(params.status || '').trim()) cleanParams.status = String(params.status).trim();

      const paramsKey = JSON.stringify(cleanParams);
      if (
        !force &&
        this.notesLoaded &&
        this.lastNotesParamsKey === paramsKey &&
        !hasMissedWsSince(this.notesSeq)
      ) {
        return this.notes;
      }

      if (!force && _inFlightNotes && _inFlightNotesKey === paramsKey) {
        return _inFlightNotes;
      }

      this.loadingNotes = true;
      this.error = null;
      _inFlightNotesKey = paramsKey;

      _inFlightNotes = (async () => {
        try {
          const { data } = await axios.get(`${API_BASE}/notes`, { params: cleanParams });
          const list = Array.isArray(data?.notes) ? data.notes : [];
          this.notes = list;
          this.notesLoaded = true;
          this.notesSeq = getWsReconnectSeq();
          this.lastNotesParamsKey = paramsKey;
          return list;
        } catch (err) {
          this.error = extractApiError(err);
          throw err;
        } finally {
          if (_inFlightNotesKey === paramsKey) {
            _inFlightNotes = null;
            _inFlightNotesKey = '';
          }
          this.loadingNotes = false;
        }
      })();

      return _inFlightNotes;
    },

    async createNote(payload) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/notes`, payload);
        if (data?.note) {
          this._upsertNoteInList(data.note);
        }
        this.notesSeq = getWsReconnectSeq();
        this._notifyNoteMutation('created', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async updateNote(noteId, payload) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.put(`${API_BASE}/notes/${noteId}`, payload);
        if (data?.note) {
          this._upsertNoteInList(data.note);
        }
        this.notesSeq = getWsReconnectSeq();
        this._notifyNoteMutation('updated', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async submitNote(noteId) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/notes/${noteId}/submit`);
        if (data?.note) {
          this._upsertNoteInList(data.note);
        }
        this.notesSeq = getWsReconnectSeq();
        this._notifyNoteMutation('submitted', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async approveNote(noteId) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/notes/${noteId}/approve`);
        if (data?.note) {
          this._upsertNoteInList(data.note);
        }
        this.notesSeq = getWsReconnectSeq();
        this._notifyNoteMutation('approved', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async rejectNote(noteId, reason) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/notes/${noteId}/reject`, { reason });
        if (data?.note) {
          this._upsertNoteInList(data.note);
        }
        this.notesSeq = getWsReconnectSeq();
        this._notifyNoteMutation('rejected', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async archiveNote(noteId) {
      this.saving = true;
      this.error = null;
      try {
        const { data } = await axios.post(`${API_BASE}/notes/${noteId}/archive`);
        if (data?.note) {
          this._upsertNoteInList(data.note);
        }
        this.notesSeq = getWsReconnectSeq();
        this._notifyNoteMutation('archived', data);
        return data;
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.saving = false;
      }
    },

    async fetchUsageLogs(params = {}) {
      this.loadingUsageLogs = true;
      this.error = null;
      try {
        const cleanParams = {};
        if (params.rule_id) cleanParams.rule_id = Number(params.rule_id);
        if (params.outcome) cleanParams.outcome = String(params.outcome);
        if (params.action) cleanParams.action = String(params.action);
        if (params.per_page) cleanParams.per_page = Number(params.per_page);
        if (params.page) cleanParams.page = Number(params.page);

        const { data } = await axios.get(`${API_BASE}/usage-logs`, { params: cleanParams });
        this.usageLogs = Array.isArray(data?.logs) ? data.logs : [];
        this.usageLogsMeta = data?.pagination || defaultUsageLogsMeta();
        return {
          logs: this.usageLogs,
          pagination: this.usageLogsMeta,
        };
      } catch (err) {
        this.error = extractApiError(err);
        throw err;
      } finally {
        this.loadingUsageLogs = false;
      }
    },

    handleRealtimeEvent(wsData) {
      if (!wsData || typeof wsData !== 'object') return;
      const auth = useAuth();
      if (typeof auth.hasPermission === 'function' && !auth.hasPermission('ai.business_knowledge.view')) {
        return;
      }

      const rawModel = String(wsData.model || wsData.model_class || wsData.type || '');
      const model = rawModel.split(/[\\/]/).pop();
      if (model !== 'AiBusinessRule' && model !== 'AiBusinessKnowledgeNote') {
        return;
      }

      const rd = (wsData.record_data && typeof wsData.record_data === 'object') ? wsData.record_data : {};
      const recordId = Number(wsData.record_id ?? rd.id ?? 0);
      const lifecycleAction = String(rd.action || wsData.action || 'updated').toLowerCase();
      const isLocal = Boolean(wsData._local);
      const isOwnAction = isLocal || Boolean(
        wsData.actor_id && auth.user?.id && Number(wsData.actor_id) === Number(auth.user.id)
      );
      const isDedupLocal = this._isRecentLocalMutation(model, recordId, lifecycleAction);

      if (model === 'AiBusinessRule') {
        this.rulesSeq = null;
        if (recordId > 0) {
          const idx = this.rules.findIndex((r) => Number(r.id) === recordId);
          if (idx !== -1) {
            const existing = this.rules[idx];
            this.rules.splice(idx, 1, {
              ...existing,
              ...(rd.code ? { code: rd.code } : {}),
              ...(rd.category ? { category: rd.category } : {}),
              ...(rd.scope ? { scope: rd.scope } : {}),
              ...(rd.version_number !== undefined ? { latest_version_number: rd.version_number } : {}),
              ...(rd.is_archived !== undefined ? { is_archived: Boolean(rd.is_archived) } : {}),
              ...(rd.updated_at ? { updated_at: rd.updated_at } : {}),
            });
          }
          if (this.selectedRule && Number(this.selectedRule.id) === recordId && !isLocal) {
            this.fetchRuleDetail(recordId).catch(() => {});
          }
        }
        if (this.rulesLoaded && !isLocal) {
          this.fetchRules({}, { force: true }).catch(() => {});
        }

        if (!isLocal && !isOwnAction && !isDedupLocal) {
          const ruleInList = recordId > 0
            ? this.rules.find((r) => Number(r.id) === recordId)
            : null;
          const displayName =
            pickLocalizedField(rd, 'name') ||
            pickLocalizedField(ruleInList?.latest_version, 'name') ||
            pickLocalizedField(ruleInList?.active_version, 'name') ||
            '';

          this._notifySummarySnackbar({
            modelKind: 'rule',
            lifecycleAction,
            code: rd.code || ruleInList?.code || '',
            versionNumber: rd.version_number || ruleInList?.latest_version_number || null,
            title: displayName,
            status: rd.status || (rd.is_archived ? 'archived' : ''),
            actor: wsData.user_name || '',
            realtime: !wsData._local,
          });
        }
      } else if (model === 'AiBusinessKnowledgeNote') {
        this.notesSeq = null;
        if (recordId > 0) {
          const idx = this.notes.findIndex((n) => Number(n.id) === recordId);
          if (idx !== -1) {
            this.notes.splice(idx, 1, {
              ...this.notes[idx],
              ...rd,
              id: recordId,
            });
          }
        }
        if (this.notesLoaded && !isLocal) {
          this.fetchNotes({}, { force: true }).catch(() => {});
        }

        if (!isLocal && !isOwnAction && !isDedupLocal) {
          const noteInList = recordId > 0
            ? this.notes.find((n) => Number(n.id) === recordId)
            : null;
          const displayTitle =
            pickLocalizedField(rd, 'title') ||
            pickLocalizedField(noteInList, 'title') ||
            '';

          this._notifySummarySnackbar({
            modelKind: 'note',
            lifecycleAction,
            code: rd.code || noteInList?.code || '',
            versionNumber: null,
            title: displayTitle,
            status: rd.status || noteInList?.status || '',
            actor: wsData.user_name || '',
            realtime: !wsData._local,
          });
        }
      }
    },
  },
});
