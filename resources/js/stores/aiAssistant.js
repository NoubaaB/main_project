import { defineStore } from 'pinia';
import axios from 'axios';
import mitt from '@/plugins/mitt.js';
import i18n from '@/plugins/i18n';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { useOnlineUsers } from '@/stores/OnlineUsers';
import { useCompanySettings } from '@/stores/CompanySettings';

const STORAGE_MODEL_KEY = 'jupiter_ai_selected_model';
const STORAGE_THINKING_LEVEL_KEY = 'jupiter_ai_thinking_level';
const STORAGE_ACTIVE_CONV_KEY = 'jupiter_ai_active_conv_id';
const DEFAULT_MODEL_ID = 'qwen/qwen4-35b-a3b';

const TECH_MODEL_RE = /(?:qwen|lm\s*studio|lmstudio|ollama|openai|anthropic|llama|mistral|gemma|deepseek|gpt|claude|gemini|huggingface|gguf|mlx|vllm|\bvue\b|\blaravel\b|\bmysql\b|\bphp\b|\/)/i;
const EMBEDDING_MODEL_RE = /(?:embedding|embeddings|embed|nomic|\bbge|\be5|rerank|minilm)/i;

const FALLBACK_MODELS = [
  {
    id: 'qwen/qwen4-35b-a3b',
    slug: 'qwen4-35b-a3b',
    model_key: 'qwen4-35b-a3b',
    name: 'Jupiter AI Assistant',
    label: 'Jupiter AI Assistant',
    display_label: 'qwen4-35b-a3b',
    selectorLabel: 'qwen4-35b-a3b',
    modelSlug: 'qwen4-35b-a3b',
    tag: 'Default',
    provider: 'internal',
    owned_by: 'jupiter',
    state: 'loaded',
    is_loaded: true,
    model_type: 'llm',
    type: 'llm',
    context_length: null,
    max_context_length: null,
    loaded_context_length: null,
    quantization: null,
    is_default: true,
    is_embedding: false,
    supports_reasoning: true,
    thinking_supported: true,
  },
  {
    id: 'qwen/qwen3.8-27b',
    slug: 'qwen3.8-27b',
    model_key: 'qwen3.8-27b',
    name: 'Jupiter AI Model 1',
    label: 'Jupiter AI Model 1',
    display_label: 'qwen3.8-27b',
    selectorLabel: 'qwen3.8-27b',
    modelSlug: 'qwen3.8-27b',
    tag: 'Reasoning',
    provider: 'internal',
    owned_by: 'jupiter',
    state: 'not-loaded',
    is_loaded: false,
    model_type: 'llm',
    type: 'llm',
    context_length: null,
    max_context_length: null,
    loaded_context_length: null,
    quantization: null,
    is_default: false,
    is_embedding: false,
    supports_reasoning: true,
    thinking_supported: true,
  },
];

function isEmbeddingModelEntry(rawModel) {
  if (!rawModel) return false;
  if (typeof rawModel === 'string') {
    return EMBEDDING_MODEL_RE.test(rawModel.trim());
  }
  if (typeof rawModel !== 'object') return false;
  if (rawModel.is_embedding === true) return true;
  const typeStr = String(rawModel.type || rawModel.model_type || '').trim().toLowerCase();
  if (['embedding', 'embeddings', 'rerank', 'reranker'].includes(typeStr)) return true;
  const archStr = String(rawModel.arch || rawModel.architecture || '').trim();
  if (/(?:bert|nomic|bge|e5|rerank|minilm)/i.test(archStr)) return true;
  const probe = [
    rawModel.id,
    rawModel.slug,
    rawModel.model_key,
    rawModel.name,
    rawModel.label,
    rawModel.display_label,
    rawModel.tag,
  ]
    .filter(Boolean)
    .join(' ');
  return EMBEDDING_MODEL_RE.test(probe);
}

function extractModelSlug(id, rawObj = null) {
  const explicit = rawObj && typeof rawObj === 'object'
    ? String(rawObj.slug || rawObj.model_key || '').trim()
    : '';
  if (explicit) return explicit;
  const cleanId = String(id || '').trim();
  if (!cleanId) return '';
  return cleanId.includes('/') ? cleanId.slice(cleanId.lastIndexOf('/') + 1) : cleanId;
}

function getInitialSelectedModel() {
  try {
    const stored = localStorage.getItem(STORAGE_MODEL_KEY);
    if (stored && !isEmbeddingModelEntry(stored)) {
      return stored;
    }
  } catch (_) {}
  return DEFAULT_MODEL_ID;
}

function sanitizeModelDisplayName(rawName, idx = 0, total = 1) {
  const clean = String(rawName || '').trim();
  if (!clean || TECH_MODEL_RE.test(clean)) {
    return idx === 0 || total <= 1 ? 'Jupiter AI Assistant' : `Jupiter AI Model ${idx}`;
  }
  return clean;
}

function sanitizeModelTag(rawTag) {
  const clean = String(rawTag || '').trim();
  if (!clean || TECH_MODEL_RE.test(clean)) {
    if (/reason|think/i.test(clean)) return 'Reasoning';
    if (/fast|flash|lite|mini/i.test(clean)) return 'Fast';
    return 'Default';
  }
  return clean;
}

function sanitizeModelEntry(rawModel, idx = 0, total = 1, canSelect = true) {
  if (isEmbeddingModelEntry(rawModel)) {
    return null;
  }
  if (typeof rawModel === 'string') {
    const id = rawModel.trim();
    if (!id) return null;
    const confidentialName = idx === 0 || total <= 1 ? 'Jupiter AI Assistant' : `Jupiter AI Model ${idx}`;
    const rawSlug = extractModelSlug(id);
    const visibleLabel = canSelect ? rawSlug : 'Jupiter AI Assistant';
    return {
      id,
      slug: canSelect ? rawSlug : 'jupiter-ai-assistant',
      model_key: canSelect ? rawSlug : 'jupiter-ai-assistant',
      modelSlug: canSelect ? rawSlug : '',
      name: confidentialName,
      label: confidentialName,
      display_label: visibleLabel,
      selectorLabel: visibleLabel,
      tag: 'Default',
      provider: 'internal',
      owned_by: 'jupiter',
      state: 'not-loaded',
      is_loaded: false,
      model_type: 'llm',
      type: 'llm',
      context_length: null,
      max_context_length: null,
      loaded_context_length: null,
      quantization: null,
      is_default: idx === 0,
      is_embedding: false,
      supports_reasoning: true,
      thinking_supported: true,
    };
  }
  if (!rawModel || typeof rawModel !== 'object') {
    return { ...FALLBACK_MODELS[0] };
  }
  const id = String(rawModel.id || rawModel.model_key || rawModel.slug || '').trim();
  if (!id || isEmbeddingModelEntry(id)) {
    return null;
  }
  const confidentialName = sanitizeModelDisplayName(rawModel.name || rawModel.label || id, idx, total);
  const rawSlug = extractModelSlug(id, rawModel);
  const backendDisplay = String(rawModel.display_label || '').trim();
  const visibleLabel = canSelect
    ? (backendDisplay && backendDisplay !== 'Jupiter AI Assistant' ? backendDisplay : rawSlug)
    : 'Jupiter AI Assistant';
  const modelType = String(rawModel.model_type || rawModel.type || 'llm').trim().toLowerCase() === 'vlm' ? 'vlm' : 'llm';
  const isLoaded = Boolean(rawModel.is_loaded ?? (String(rawModel.state || '').toLowerCase() === 'loaded'));
  const state = String(rawModel.state || (isLoaded ? 'loaded' : 'not-loaded'));
  const supportsReasoning = rawModel.supports_reasoning !== undefined ? Boolean(rawModel.supports_reasoning) : true;

  return {
    ...rawModel,
    id,
    slug: canSelect ? rawSlug : 'jupiter-ai-assistant',
    model_key: canSelect ? (String(rawModel.model_key || '').trim() || rawSlug) : 'jupiter-ai-assistant',
    modelSlug: canSelect ? rawSlug : '',
    name: confidentialName,
    label: confidentialName,
    display_label: visibleLabel,
    selectorLabel: visibleLabel,
    tag: sanitizeModelTag(rawModel.tag),
    provider: 'internal',
    owned_by: 'jupiter',
    state,
    is_loaded: isLoaded,
    model_type: modelType,
    type: modelType,
    context_length: rawModel.context_length ?? rawModel.max_context_length ?? null,
    max_context_length: rawModel.max_context_length ?? rawModel.context_length ?? null,
    loaded_context_length: rawModel.loaded_context_length ?? null,
    quantization: rawModel.quantization ?? null,
    arch: rawModel.arch ?? null,
    params: rawModel.params ?? null,
    is_default: Boolean(rawModel.is_default ?? idx === 0),
    is_embedding: false,
    supports_reasoning: supportsReasoning,
    thinking_supported: rawModel.thinking_supported !== undefined ? Boolean(rawModel.thinking_supported) : supportsReasoning,
  };
}

function getInitialDataParam() {
  if (typeof window === 'undefined') return 'live';
  const params = new URLSearchParams(window.location.search);
  const val = (params.get('data') || '').toLowerCase();
  if (['demo', 'worst', 'empty', 'one', '1000'].includes(val)) return val;
  return 'live';
}

function hasDataParamInUrl() {
  if (typeof window === 'undefined') return false;
  return new URLSearchParams(window.location.search).has('data');
}

function normalizeUiBlock(rawBlock, fallbackIdx = 0) {
  if (!rawBlock) return null;
  if (typeof rawBlock === 'string') {
    const trimmed = rawBlock.trim();
    if (!trimmed) return null;
    return {
      id: `ui-block-${fallbackIdx + 1}`,
      title: '',
      subtitle: '',
      icon: 'mdi-view-dashboard-outline',
      template: trimmed,
      sfc: trimmed,
      source: trimmed,
      state: {},
      charts: {},
      styles: '',
    };
  }
  if (typeof rawBlock !== 'object') return null;

  const hasExplicitId = rawBlock.id !== undefined && rawBlock.id !== null && String(rawBlock.id).trim() !== '';
  const template = typeof rawBlock.template === 'string'
    ? rawBlock.template
    : (typeof rawBlock.sfc === 'string' ? rawBlock.sfc : (typeof rawBlock.code === 'string' ? rawBlock.code : ''));
  const state = rawBlock.state && typeof rawBlock.state === 'object' && !Array.isArray(rawBlock.state)
    ? rawBlock.state
    : {};
  const charts = rawBlock.charts && typeof rawBlock.charts === 'object' && !Array.isArray(rawBlock.charts)
    ? rawBlock.charts
    : {};
  const styles = typeof rawBlock.styles === 'string'
    ? rawBlock.styles
    : (typeof rawBlock.style === 'string' ? rawBlock.style : '');

  const rawIcon = typeof rawBlock.icon === 'string' && rawBlock.icon.trim()
    ? rawBlock.icon.trim()
    : 'mdi-view-dashboard-outline';
  const safeIcon = rawIcon.toLowerCase() === 'mdi-vuejs' ? 'mdi-view-dashboard-outline' : rawIcon;

  return {
    ...rawBlock,
    id: hasExplicitId ? String(rawBlock.id).trim() : `ui-block-${fallbackIdx + 1}`,
    title: typeof rawBlock.title === 'string' ? rawBlock.title : '',
    subtitle: typeof rawBlock.subtitle === 'string' ? rawBlock.subtitle : '',
    icon: safeIcon,
    template,
    state,
    charts,
    styles,
  };
}

function mergeUiBlocks(existingList = [], incomingList = []) {
  const result = [];
  const entries = [
    ...(Array.isArray(existingList) ? existingList : []),
    ...(Array.isArray(incomingList) ? incomingList : []),
  ];

  for (const raw of entries) {
    const hasExplicitId = Boolean(
      raw && typeof raw === 'object' && raw.id !== undefined && raw.id !== null && String(raw.id).trim() !== ''
    );
    const norm = normalizeUiBlock(raw, result.length);
    if (!norm) continue;

    const normTitle = norm.title.trim().toLowerCase();
    const normTpl = norm.template.trim();

    let matchIdx = -1;
    if (hasExplicitId) {
      matchIdx = result.findIndex((item) => String(item.id || '').trim() === norm.id);
    }
    if (matchIdx === -1 && normTitle) {
      matchIdx = result.findIndex((item) => String(item.title || '').trim().toLowerCase() === normTitle);
    }
    if (matchIdx === -1 && !normTitle && normTpl) {
      matchIdx = result.findIndex((item) => !String(item.title || '').trim() && String(item.template || '').trim() === normTpl);
    }

    if (matchIdx >= 0) {
      result[matchIdx] = {
        ...result[matchIdx],
        ...norm,
        id: hasExplicitId ? norm.id : (result[matchIdx].id || norm.id),
      };
    } else {
      result.push(norm);
    }
  }

  return result;
}

function normalizeMessage(raw) {
  if (!raw || typeof raw !== 'object') return raw;
  let metadata = raw.metadata;
  if (typeof metadata === 'string') {
    try { metadata = JSON.parse(metadata); } catch (_) { metadata = {}; }
  }
  if (!metadata || typeof metadata !== 'object') metadata = {};

  const hasReasoning = Boolean(raw.reasoning && String(raw.reasoning).trim().length > 0);
  const rawRole = String(raw.role || 'assistant').toLowerCase();
  const normalizedRole = rawRole === 'user' ? 'user' : 'assistant';

  const normalizedCharts = Array.isArray(metadata.charts) && metadata.charts.length > 0
    ? metadata.charts.filter((c) => c && typeof c === 'object')
    : (metadata.chart && typeof metadata.chart === 'object' ? [metadata.chart] : []);
  if (normalizedCharts.length > 0) {
    metadata = {
      ...metadata,
      charts: normalizedCharts,
      chart: metadata.chart || normalizedCharts[0],
    };
  }

  const rawUiCandidates = Array.isArray(metadata.ui_blocks) && metadata.ui_blocks.length > 0
    ? metadata.ui_blocks
    : (Array.isArray(metadata.vue_ui) && metadata.vue_ui.length > 0
      ? metadata.vue_ui
      : (metadata.vue_ui && (typeof metadata.vue_ui === 'object' || typeof metadata.vue_ui === 'string')
        ? [metadata.vue_ui]
        : (metadata.ui_block && (typeof metadata.ui_block === 'object' || typeof metadata.ui_block === 'string')
          ? [metadata.ui_block]
          : [])));
  const normalizedUiBlocks = mergeUiBlocks([], rawUiCandidates);
  if (normalizedUiBlocks.length > 0) {
    metadata = {
      ...metadata,
      ui_blocks: normalizedUiBlocks,
    };
  } else if (Array.isArray(metadata.ui_blocks)) {
    metadata = {
      ...metadata,
      ui_blocks: [],
    };
  }

  return {
    ...raw,
    id: raw.id ?? `msg-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
    role: normalizedRole,
    text: raw.text ?? '',
    reasoning: raw.reasoning ?? '',
    thinking_time: raw.thinking_time ?? metadata.thinking_time ?? null,
    isThinking: Boolean(raw.isThinking),
    isStreamingAnswer: Boolean(raw.isStreamingAnswer),
    isSynthesizingChart: Boolean(raw.isSynthesizingChart),
    expectedChartCount: Number(raw.expectedChartCount ?? metadata.expected_chart_count ?? 0),
    isSynthesizingUi: Boolean(raw.isSynthesizingUi),
    expectedUiCount: Number(raw.expectedUiCount ?? metadata.expected_ui_count ?? 0),
    thinkingExpanded: raw.thinkingExpanded !== undefined ? Boolean(raw.thinkingExpanded) : false,
    thinkingUserToggled: Boolean(raw.thinkingUserToggled),
    thinkingStartedAt: raw.thinkingStartedAt || null,
    thinkingLiveSeconds: raw.thinkingLiveSeconds || 0,
    hasReasoning,
    metadata,
  };
}

export const useAiAssistant = defineStore('aiAssistant', {
  state: () => ({
    isOpen: false,
    isExpanded: false,
    historyDrawer: false,

    // Conversations & messages (live)
    conversations: [],
    activeConversationId: localStorage.getItem(STORAGE_ACTIVE_CONV_KEY) || null,
    messages: [],
    hasMoreMessages: false,
    nextBeforeId: null,
    loadingOlderMessages: false,

    // Temporary chat & multi-select bulk deletion state
    isTemporary: false,
    temporaryMessages: [],
    selectionMode: false,
    selectedMessageIds: [],
    bulkDeleting: false,

    // Models & thinking settings
    models: [...FALLBACK_MODELS],
    selectedModel: getInitialSelectedModel(),
    canSelectModel: true,
    lmstudioOnline: true,
    thinkingLevel: localStorage.getItem(STORAGE_THINKING_LEVEL_KEY) || 'high',
    modelRefreshFeedback: {
      show: false,
      ok: true,
      online: true,
      count: 0,
      message: '',
      ts: 0,
    },
    _modelRefreshTimer: null,

    // Loading & streaming states
    loadingModels: false,
    loadingConversations: false,
    loadingMessages: false,
    isStreaming: false,
    streamStage: null, // 'analyzing' | 'querying' | 'synthesizing' | 'analyzing_excel'
    streamHint: '',
    streamError: null,
    abortController: null,
    _thinkingInterval: null,

    // Reply context
    replyingTo: null,

    // CRUD execution state & Rule 5 Summary Snackbar
    executingActionId: null,
    summarySnackbar: {
      show: false,
      eventKind: '',
      action: '',
      table: '',
      affectedCount: 0,
      hideAffectedCount: false,
      recordId: null,
      title: '',
      message: '',
      summaryFields: [],
      isRemoteSync: false,
      userName: '',
      isError: false,
      isUnauthorized: false,
      requiredPermission: '',
      roleName: '',
      accentColor: '#42A5F5',
      progress: 100,
    },
    _snackbarTimer: null,

    // WebSocket / mitt real-time sync state
    _wsListenerBound: false,
    _wsHandler: null,
    lastSyncedAt: null,
    lastSyncedModel: null,

    // Dev-only /break-ui fixture state
    devFixtureMode: getInitialDataParam(),
    devFixturePreset: null,
    devFixtureLoading: false,
  }),

  getters: {
    isDevToggleVisible: () => Boolean(import.meta.env.DEV || hasDataParamInUrl()),
    isFixtureActive: (state) => state.devFixtureMode !== 'live' && state.devFixturePreset !== null,
    displayedConversations: (state) => {
      if (state.devFixtureMode !== 'live' && state.devFixturePreset) {
        return state.devFixturePreset.conversations || [];
      }
      return state.conversations;
    },
    displayedMessages: (state) => {
      if (state.devFixtureMode !== 'live' && state.devFixturePreset) {
        return (state.devFixturePreset.messages || []).map(normalizeMessage);
      }
      if (state.isTemporary) {
        return state.temporaryMessages;
      }
      return state.messages;
    },
    displayedActiveConversationId: (state) => {
      if (state.devFixtureMode !== 'live' && state.devFixturePreset) {
        return state.devFixturePreset.activeConversationId ?? null;
      }
      if (state.isTemporary) {
        return null;
      }
      return state.activeConversationId;
    },
    selectedCount: (state) => state.selectedMessageIds.length,
    activeConversation() {
      const id = this.displayedActiveConversationId;
      return this.displayedConversations.find((c) => String(c.id) === String(id)) || null;
    },
    currentModelObj: (state) => {
      return state.models.find((m) => m.id === state.selectedModel || m.slug === state.selectedModel) || state.models[0] || FALLBACK_MODELS[0];
    },
    activeFiscalContext() {
      return useCompanySettings().fiscalContext;
    },
  },

  actions: {
    openDialog() {
      this.isOpen = true;
      this.initRealtimeSync();
      const csStore = useCompanySettings();
      if (!csStore.settings || Object.keys(csStore.settings).length === 0) {
        csStore.fetchSettings();
      }
      if (this.devFixtureMode !== 'live' && !this.devFixturePreset) {
        this.setDevFixtureMode(this.devFixtureMode, false);
      }
      if (!this.loadingModels) {
        this.fetchModels();
      }
      if (this.devFixtureMode === 'live' && this.conversations.length === 0) {
        this.fetchConversations();
      }
    },

    closeDialog() {
      this.isOpen = false;
    },

    toggleDialog() {
      if (this.isOpen) this.closeDialog();
      else this.openDialog();
    },

    setSelectedModel(modelId) {
      if (!modelId || isEmbeddingModelEntry(modelId)) return;
      this.selectedModel = modelId;
      try { localStorage.setItem(STORAGE_MODEL_KEY, modelId); } catch (_) {}
    },

    setThinkingLevel(level) {
      if (!['low', 'medium', 'high'].includes(level)) return;
      this.thinkingLevel = level;
      try { localStorage.setItem(STORAGE_THINKING_LEVEL_KEY, level); } catch (_) {}
    },

    setReplyingTo(msg) {
      this.replyingTo = msg ? { id: msg.id, role: msg.role, text: msg.text } : null;
    },

    clearReplyingTo() {
      this.replyingTo = null;
    },

    async setDevFixtureMode(mode, updateUrl = true) {
      const normalized = ['live', 'demo', 'worst', 'empty', 'one', '1000'].includes(mode) ? mode : 'live';
      this.devFixtureMode = normalized;

      if (updateUrl && typeof window !== 'undefined') {
        const url = new URL(window.location.href);
        if (normalized === 'live') url.searchParams.delete('data');
        else url.searchParams.set('data', normalized);
        window.history.replaceState({}, '', url.toString());
      }

      if (normalized === 'live') {
        this.devFixturePreset = null;
        return null;
      }

      this.devFixtureLoading = true;
      try {
        const mod = await import('@/components/schema/aiWorstCaseFixture.js');
        const map = {
          demo: mod.demo,
          worst: mod.worstCase,
          empty: mod.empty,
          one: mod.single,
          '1000': mod.thousandRows,
        };
        const preset = map[normalized] || mod.demo;
        this.devFixturePreset = preset;
        return preset;
      } catch (err) {
        console.warn('[AiAssistant] Failed to load aiWorstCaseFixture.js:', err);
        this.devFixturePreset = null;
        return null;
      } finally {
        this.devFixtureLoading = false;
      }
    },

    async fetchModels(forceRefresh = false) {
      this.loadingModels = true;
      try {
        const url = forceRefresh ? '/api/ai/models?refresh=1' : '/api/ai/models';
        const res = await axios.get(url);
        const data = res.data || {};
        if (data.can_select_model !== undefined || data.can_select !== undefined) {
          this.canSelectModel = Boolean(data.can_select_model ?? data.can_select);
        }
        if (data.lmstudio_online !== undefined) {
          this.lmstudioOnline = Boolean(data.lmstudio_online);
        }
        const rawCandidates = Array.isArray(data.models) && data.models.length
          ? data.models.filter((m) => !isEmbeddingModelEntry(m))
          : [];
        const baseList = rawCandidates.length
          ? rawCandidates
          : FALLBACK_MODELS.filter((m) => !isEmbeddingModelEntry(m));
        const sanitized = baseList
          .map((m, idx) => sanitizeModelEntry(m, idx, baseList.length, this.canSelectModel))
          .filter(Boolean);
        const list = sanitized.length
          ? sanitized
          : FALLBACK_MODELS
              .map((m, idx) => sanitizeModelEntry(m, idx, FALLBACK_MODELS.length, this.canSelectModel))
              .filter(Boolean);
        this.models = list;

        const exactMatch = list.find((m) => m.id === this.selectedModel);
        const slugMatch = !exactMatch
          ? list.find((m) => this.canSelectModel && m.slug && m.slug === this.selectedModel)
          : null;
        if (slugMatch) {
          this.setSelectedModel(slugMatch.id);
        } else if (!exactMatch && list.length > 0) {
          const def = data.default_model && list.some((m) => m.id === data.default_model)
            ? data.default_model
            : list[0].id;
          this.setSelectedModel(def);
        }
        return { ok: true, count: list.length, online: this.lmstudioOnline, models: list };
      } catch (_) {
        this.lmstudioOnline = false;
        const safeExisting = (this.models || []).filter((m) => !isEmbeddingModelEntry(m));
        const fallbackSource = safeExisting.length ? safeExisting : FALLBACK_MODELS;
        const list = fallbackSource
          .map((m, idx) => sanitizeModelEntry(m, idx, fallbackSource.length, this.canSelectModel))
          .filter(Boolean);
        this.models = list.length ? list : [...FALLBACK_MODELS];
        return { ok: false, count: this.models.length, online: false, models: this.models };
      } finally {
        this.loadingModels = false;
      }
    },

    dismissModelRefreshFeedback() {
      if (this._modelRefreshTimer) {
        clearTimeout(this._modelRefreshTimer);
        this._modelRefreshTimer = null;
      }
      this.modelRefreshFeedback.show = false;
    },

    async refreshModels() {
      const result = await this.fetchModels(true);
      if (this._modelRefreshTimer) {
        clearTimeout(this._modelRefreshTimer);
        this._modelRefreshTimer = null;
      }
      let message = '';
      try {
        message = this.lmstudioOnline
          ? (this.models.length === 1
            ? i18n.global.t('ai_models_refreshed_one')
            : i18n.global.t('ai_models_refreshed', { count: this.models.length }))
          : i18n.global.t('ai_models_offline_fallback');
      } catch (_) {
        message = this.lmstudioOnline
          ? `Models refreshed (${this.models.length})`
          : 'AI engine offline';
      }
      this.modelRefreshFeedback = {
        show: true,
        ok: Boolean(result?.ok),
        online: Boolean(this.lmstudioOnline),
        count: this.models.length,
        message,
        ts: Date.now(),
      };
      this._modelRefreshTimer = setTimeout(() => {
        this.modelRefreshFeedback.show = false;
        this._modelRefreshTimer = null;
      }, 2800);
      return result;
    },

    async fetchConversations() {
      this.loadingConversations = true;
      try {
        const res = await axios.get('/api/ai/conversations');
        const list = res.data?.conversations || res.data?.data || [];
        this.conversations = Array.isArray(list) ? list : [];

        if (this.activeConversationId) {
          const exists = this.conversations.some((c) => String(c.id) === String(this.activeConversationId));
          if (exists && this.messages.length === 0) {
            await this.selectConversation(this.activeConversationId);
          } else if (!exists && this.conversations.length > 0) {
            await this.selectConversation(this.conversations[0].id);
          }
        } else if (this.conversations.length > 0) {
          await this.selectConversation(this.conversations[0].id);
        }
      } catch (err) {
        console.warn('[AiAssistant] Failed to fetch conversations:', err);
      } finally {
        this.loadingConversations = false;
      }
    },

    async selectConversation(conversationId) {
      if (!conversationId) return;
      this.isTemporary = false;
      this.selectionMode = false;
      this.selectedMessageIds = [];
      this.replyingTo = null;
      this.activeConversationId = conversationId;
      try { localStorage.setItem(STORAGE_ACTIVE_CONV_KEY, String(conversationId)); } catch (_) {}

      if (this.devFixtureMode !== 'live' && this.devFixturePreset) {
        this.devFixturePreset = {
          ...this.devFixturePreset,
          activeConversationId: conversationId,
        };
        return;
      }

      this.loadingMessages = true;
      this.streamError = null;
      this.hasMoreMessages = false;
      this.nextBeforeId = null;
      try {
        const res = await axios.get(`/api/ai/conversations/${encodeURIComponent(conversationId)}/messages`, {
          params: { per_page: 50 },
        });
        const rawMsgs = res.data?.messages || res.data?.data || [];
        this.messages = Array.isArray(rawMsgs) ? rawMsgs.map(normalizeMessage) : [];
        this.hasMoreMessages = Boolean(res.data?.has_more);
        this.nextBeforeId = res.data?.next_before_id ?? null;
      } catch (err) {
        console.warn('[AiAssistant] Failed to load messages:', err);
        this.messages = [];
      } finally {
        this.loadingMessages = false;
      }
    },

    async loadOlderMessages() {
      if (!this.activeConversationId || !this.hasMoreMessages || !this.nextBeforeId || this.loadingOlderMessages) return;
      this.loadingOlderMessages = true;
      try {
        const res = await axios.get(`/api/ai/conversations/${encodeURIComponent(this.activeConversationId)}/messages`, {
          params: { before_id: this.nextBeforeId, per_page: 50 },
        });
        const older = Array.isArray(res.data?.messages) ? res.data.messages.map(normalizeMessage) : [];
        this.messages = [...older, ...this.messages];
        this.hasMoreMessages = Boolean(res.data?.has_more);
        this.nextBeforeId = res.data?.next_before_id ?? null;
      } catch (_) {
      } finally {
        this.loadingOlderMessages = false;
      }
    },

    async createNewConversation() {
      if (this.devFixtureMode !== 'live') {
        await this.setDevFixtureMode('live');
      }
      this.isTemporary = false;
      this.selectionMode = false;
      this.selectedMessageIds = [];
      this.activeConversationId = null;
      this.messages = [];
      this.replyingTo = null;
      this.streamError = null;
      try { localStorage.removeItem(STORAGE_ACTIVE_CONV_KEY); } catch (_) {}
    },

    async startTemporaryChat() {
      if (this.isStreaming) return;
      if (this.devFixtureMode !== 'live') {
        await this.setDevFixtureMode('live');
      }
      this.isTemporary = true;
      this.temporaryMessages = [];
      this.selectionMode = false;
      this.selectedMessageIds = [];
      this.replyingTo = null;
      this.streamError = null;
    },

    async toggleTemporaryMode(forceValue = null) {
      if (this.isStreaming) return;
      if (this.devFixtureMode !== 'live') {
        await this.setDevFixtureMode('live');
      }
      const next = typeof forceValue === 'boolean' ? forceValue : !this.isTemporary;
      if (next === this.isTemporary) return;
      this.isTemporary = next;
      this.selectionMode = false;
      this.selectedMessageIds = [];
      this.replyingTo = null;
      this.streamError = null;
    },

    clearTemporaryChat() {
      this.temporaryMessages = [];
      this.selectionMode = false;
      this.selectedMessageIds = [];
      this.replyingTo = null;
      this.streamError = null;
    },

    toggleSelectionMode(val = null) {
      const next = typeof val === 'boolean' ? val : !this.selectionMode;
      this.selectionMode = next;
      if (!next) {
        this.selectedMessageIds = [];
      }
    },

    toggleMessageSelection(id) {
      if (id === undefined || id === null) return;
      const key = String(id);
      const idx = this.selectedMessageIds.findIndex((x) => String(x) === key);
      if (idx >= 0) {
        this.selectedMessageIds.splice(idx, 1);
      } else {
        this.selectedMessageIds.push(id);
      }
    },

    selectAllMessages() {
      this.selectedMessageIds = this.displayedMessages
        .filter((m) => m && !m.isThinking && !m.isStreamingAnswer && !m.isSynthesizingUi)
        .map((m) => m.id);
    },

    clearSelection() {
      this.selectedMessageIds = [];
    },

    _clearSelectionRefsForDeleted(deletedIdSet) {
      if (this.replyingTo && deletedIdSet.has(String(this.replyingTo.id))) {
        this.replyingTo = null;
      }
      this.selectedMessageIds = this.selectedMessageIds.filter(
        (id) => !deletedIdSet.has(String(id))
      );
    },

    _filterListWithoutDeleted(list, deletedIdSet) {
      return (Array.isArray(list) ? list : [])
        .filter((m) => m && !deletedIdSet.has(String(m.id)))
        .map((m) => {
          const replyId = m.reply_to_id ?? m.reply_to?.id;
          if (replyId !== undefined && replyId !== null && deletedIdSet.has(String(replyId))) {
            return { ...m, reply_to_id: null, reply_to: null };
          }
          return m;
        });
    },

    _pruneMessagesLocally(listKey, deletedIdSet) {
      this[listKey] = this._filterListWithoutDeleted(this[listKey], deletedIdSet);
      this._clearSelectionRefsForDeleted(deletedIdSet);
    },

    async deleteConversation(conversationId) {
      if (!conversationId) return;
      if (this.devFixtureMode !== 'live' && this.devFixturePreset) {
        const remaining = (this.devFixturePreset.conversations || []).filter((c) => String(c.id) !== String(conversationId));
        this.devFixturePreset = {
          ...this.devFixturePreset,
          conversations: remaining,
          activeConversationId: remaining[0]?.id ?? null,
          messages: remaining.length ? this.devFixturePreset.messages : [],
        };
        return;
      }

      await axios.delete(`/api/ai/conversations/${encodeURIComponent(conversationId)}`);
      this.conversations = this.conversations.filter((c) => String(c.id) !== String(conversationId));
      if (String(this.activeConversationId) === String(conversationId)) {
        this.activeConversationId = null;
        this.messages = [];
        try { localStorage.removeItem(STORAGE_ACTIVE_CONV_KEY); } catch (_) {}
        if (this.conversations.length > 0 && !this.isTemporary) {
          await this.selectConversation(this.conversations[0].id);
        }
      }
    },

    async clearAllConversations() {
      if (this.devFixtureMode !== 'live' && this.devFixturePreset) {
        this.devFixturePreset = { ...this.devFixturePreset, conversations: [], messages: [], activeConversationId: null };
        return;
      }
      await axios.delete('/api/ai/conversations');
      this.conversations = [];
      this.messages = [];
      this.activeConversationId = null;
      this.selectionMode = false;
      this.selectedMessageIds = [];
      try { localStorage.removeItem(STORAGE_ACTIVE_CONV_KEY); } catch (_) {}
    },

    async exportConversation(conversationId) {
      if (this.isTemporary && !conversationId) {
        if (!this.temporaryMessages.length) return null;
        return {
          conversation: {
            id: null,
            title: 'Temporary Chat',
            temporary: true,
          },
          messages: this.temporaryMessages,
          exported_at: new Date().toISOString(),
        };
      }

      const targetId = conversationId || this.displayedActiveConversationId;
      if (!targetId) return null;

      if (this.devFixtureMode !== 'live' && this.devFixturePreset) {
        return {
          conversation: this.activeConversation,
          messages: this.displayedMessages,
          exported_at: new Date().toISOString(),
        };
      }

      const res = await axios.get(`/api/ai/conversations/${encodeURIComponent(targetId)}/export`);
      return res.data;
    },

    async importConversation(jsonPayload) {
      if (this.devFixtureMode !== 'live') {
        await this.setDevFixtureMode('live');
      }
      this.isTemporary = false;
      const res = await axios.post('/api/ai/conversations/import', jsonPayload);
      const conv = res.data?.conversation;
      if (conv) {
        this.conversations = [conv, ...this.conversations.filter((c) => String(c.id) !== String(conv.id))];
        await this.selectConversation(conv.id);
      } else {
        await this.fetchConversations();
      }
      return res.data;
    },

    async deleteMessage(messageId) {
      if (!messageId) return { ok: false };
      const targetIdStr = String(messageId);
      const idSet = new Set([targetIdStr]);

      if (this.devFixtureMode !== 'live' && this.devFixturePreset) {
        this.devFixturePreset = {
          ...this.devFixturePreset,
          messages: this._filterListWithoutDeleted(this.devFixturePreset.messages || [], idSet),
        };
        this._clearSelectionRefsForDeleted(idSet);
        this.triggerSummarySnackbar({
          eventKind: 'msg_delete',
          action: 'delete',
          table: 'chat_messages',
          affectedCount: 1,
          recordId: /^\d+$/.test(targetIdStr) ? Number(targetIdStr) : null,
        });
        return { ok: true };
      }

      const isNumeric = /^\d+$/.test(targetIdStr);
      const listKey = this.isTemporary ? 'temporaryMessages' : 'messages';
      let sb = null;

      try {
        if (!this.isTemporary && isNumeric) {
          const res = await axios.delete(`/api/ai/messages/${encodeURIComponent(messageId)}`);
          sb = res?.data?.snackbar || null;
          const convId = res?.data?.conversation_id || this.activeConversationId;
          if (convId) {
            const conv = this.conversations.find((c) => String(c.id) === String(convId));
            if (conv && conv.message_count !== undefined) {
              conv.message_count = Math.max(0, Number(conv.message_count) - 1);
            }
          }
        }
      } catch (err) {
        const errMsg = err?.response?.data?.message || err?.message || 'Delete failed';
        this.triggerSummarySnackbar({
          action: 'delete',
          table: 'chat_messages',
          affectedCount: 0,
          message: errMsg,
          isError: true,
        });
        return { ok: false, message: errMsg };
      }

      this._pruneMessagesLocally(listKey, idSet);

      this.triggerSummarySnackbar({
        eventKind: 'msg_delete',
        action: sb?.action || 'delete',
        table: sb?.table || (this.isTemporary ? 'temporary_chat' : 'chat_messages'),
        affectedCount: sb?.affected_count ?? 1,
        recordId: sb?.record_id ?? (isNumeric ? Number(targetIdStr) : null),
        title: sb?.title || '',
        message: sb?.message || '',
        summaryFields: Array.isArray(sb?.summary_fields) ? sb.summary_fields : [],
        isRemoteSync: false,
      });

      return { ok: true };
    },

    async bulkDeleteSelectedMessages() {
      if (this.bulkDeleting) return { ok: false };
      const selectedKeys = new Set(this.selectedMessageIds.map((id) => String(id)));
      const matching = this.displayedMessages.filter(
        (m) => m && !m.isThinking && !m.isStreamingAnswer && !m.isSynthesizingUi && selectedKeys.has(String(m.id))
      );
      if (matching.length === 0) return { ok: false };

      this.bulkDeleting = true;
      try {
        let sb = null;
        let deletedCount = matching.length;
        const numericIds = [];
        for (const m of matching) {
          if (/^\d+$/.test(String(m.id || ''))) {
            numericIds.push(Number(m.id));
          }
        }

        if (this.devFixtureMode === 'live' && !this.isTemporary && numericIds.length > 0) {
          const res = await axios.post('/api/ai/messages/bulk-delete', {
            ids: numericIds,
            conversation_id: this.activeConversationId || null,
          });
          sb = res?.data?.snackbar || null;
          const deletedNumeric = Array.isArray(res?.data?.deleted_ids) && res.data.deleted_ids.length > 0
            ? res.data.deleted_ids
            : numericIds;
          const confirmedSet = new Set([
            ...deletedNumeric.map((id) => String(id)),
            ...matching.filter((m) => !/^\d+$/.test(String(m.id || ''))).map((m) => String(m.id)),
          ]);
          deletedCount = sb?.affected_count ?? confirmedSet.size;
          this._pruneMessagesLocally('messages', confirmedSet);
          const touchedConvs = Array.isArray(res?.data?.conversation_ids) && res.data.conversation_ids.length > 0
            ? res.data.conversation_ids
            : (this.activeConversationId ? [this.activeConversationId] : []);
          for (const convId of touchedConvs) {
            const conv = this.conversations.find((c) => String(c.id) === String(convId));
            if (conv && conv.message_count !== undefined) {
              conv.message_count = Math.max(0, Number(conv.message_count) - deletedCount);
            }
          }
        } else {
          const localSet = new Set(matching.map((m) => String(m.id)));
          if (this.devFixtureMode !== 'live' && this.devFixturePreset) {
            this.devFixturePreset = {
              ...this.devFixturePreset,
              messages: this._filterListWithoutDeleted(this.devFixturePreset.messages || [], localSet),
            };
            this._clearSelectionRefsForDeleted(localSet);
          } else if (this.isTemporary) {
            this._pruneMessagesLocally('temporaryMessages', localSet);
          } else {
            this._pruneMessagesLocally('messages', localSet);
          }
        }

        this.selectedMessageIds = [];
        this.selectionMode = false;

        this.triggerSummarySnackbar({
          eventKind: 'bulk_delete',
          action: sb?.action || 'delete',
          table: sb?.table || (this.isTemporary ? 'temporary_chat' : 'chat_messages'),
          affectedCount: deletedCount,
          recordId: sb?.record_id ?? null,
          title: sb?.title || '',
          message: sb?.message || '',
          summaryFields: Array.isArray(sb?.summary_fields) ? sb.summary_fields : [],
          isRemoteSync: false,
        });

        return { ok: true, count: deletedCount };
      } catch (err) {
        const errMsg = err?.response?.data?.message || err?.message || 'Bulk delete failed';
        this.triggerSummarySnackbar({
          action: 'delete',
          table: 'chat_messages',
          affectedCount: 0,
          message: errMsg,
          isError: true,
        });
        return { ok: false, message: errMsg };
      } finally {
        this.bulkDeleting = false;
      }
    },

    async reactToMessage(messageId, reaction) {
      const list = this.devFixtureMode !== 'live' && this.devFixturePreset
        ? this.devFixturePreset.messages
        : (this.isTemporary ? this.temporaryMessages : this.messages);
      const target = list.find((m) => String(m.id) === String(messageId));
      if (!target) return;

      const nextReaction = target.reaction === reaction ? null : reaction;
      const prevReaction = target.reaction;
      target.reaction = nextReaction;

      if (this.devFixtureMode !== 'live' || this.isTemporary || !/^\d+$/.test(String(messageId || ''))) return;

      try {
        await axios.post(`/api/ai/messages/${encodeURIComponent(messageId)}/react`, { reaction: nextReaction });
      } catch (_) {
        target.reaction = prevReaction;
      }
    },

    toggleThinkingAccordion(messageId) {
      const list = this.devFixtureMode !== 'live' && this.devFixturePreset
        ? this.devFixturePreset.messages
        : (this.isTemporary ? this.temporaryMessages : this.messages);
      const target = list.find((m) => String(m.id) === String(messageId));
      if (target) {
        target.thinkingExpanded = !target.thinkingExpanded;
        target.thinkingUserToggled = true;
      }
    },

    stopGeneration() {
      if (this.abortController) {
        try { this.abortController.abort(); } catch (_) {}
        this.abortController = null;
      }
      this._stopThinkingTicker();
      this.isStreaming = false;
      this.streamStage = null;
      this.streamHint = '';
      for (const m of [...this.messages, ...this.temporaryMessages]) {
        if (m.isThinking || m.isStreamingAnswer || m.isSynthesizingChart || m.isSynthesizingUi) {
          m.isThinking = false;
          m.isStreamingAnswer = false;
          m.isSynthesizingChart = false;
          m.isSynthesizingUi = false;
        }
      }
    },

    _startThinkingTicker(assistantMsg) {
      this._stopThinkingTicker();
      if (!assistantMsg.thinkingStartedAt) {
        assistantMsg.thinkingStartedAt = Date.now();
      }
      this._thinkingInterval = setInterval(() => {
        if (!assistantMsg.isThinking) {
          this._stopThinkingTicker();
          return;
        }
        const elapsed = (Date.now() - assistantMsg.thinkingStartedAt) / 1000;
        assistantMsg.thinkingLiveSeconds = Number(elapsed.toFixed(1));
      }, 200);
    },

    _stopThinkingTicker() {
      if (this._thinkingInterval) {
        clearInterval(this._thinkingInterval);
        this._thinkingInterval = null;
      }
    },

    async sendMessage(payloadOrText) {
      const { text, excelData = null } = typeof payloadOrText === 'string'
        ? { text: payloadOrText, excelData: null }
        : (payloadOrText && typeof payloadOrText === 'object' ? payloadOrText : {});
      const trimmed = String(text || '').trim();
      if (!trimmed && !excelData) return;
      if (this.isStreaming) return;

      if (this.devFixtureMode !== 'live') {
        await this.setDevFixtureMode('live');
      }

      const isTempSession = Boolean(this.isTemporary);
      const targetMessages = isTempSession ? this.temporaryMessages : this.messages;
      const tempHistory = isTempSession
        ? this.temporaryMessages
            .filter((m) => m && !m.isThinking && !m.isStreamingAnswer && String(m.text || '').trim().length > 0)
            .slice(-10)
            .map((m) => ({
              role: m.role === 'user' ? 'user' : 'assistant',
              text: String(m.text || '').slice(0, 6000),
            }))
        : null;

      this.streamError = null;
      const nowIso = new Date().toISOString();
      const tempUserId = `tmp-user-${Date.now()}`;
      const tempAssistantId = `tmp-ai-${Date.now()}`;

      const userMsg = normalizeMessage({
        id: tempUserId,
        conversation_id: isTempSession ? null : this.activeConversationId,
        temporary: isTempSession,
        role: 'user',
        text: trimmed || (excelData ? excelData.filename : ''),
        file_name: excelData?.filename || null,
        reply_to_id: this.replyingTo?.id || null,
        reply_to: this.replyingTo ? { ...this.replyingTo } : null,
        created_at: nowIso,
      });

      const assistantMsg = normalizeMessage({
        id: tempAssistantId,
        conversation_id: isTempSession ? null : this.activeConversationId,
        temporary: isTempSession,
        role: 'assistant',
        text: '',
        reasoning: '',
        thinking_time: null,
        isThinking: true,
        isStreamingAnswer: false,
        isSynthesizingChart: false,
        expectedChartCount: 0,
        isSynthesizingUi: false,
        expectedUiCount: 0,
        thinkingExpanded: true, // Open while reasoning tokens stream in
        thinkingUserToggled: false,
        thinkingStartedAt: Date.now(),
        thinkingLiveSeconds: 0,
        created_at: nowIso,
        metadata: {},
      });

      targetMessages.push(userMsg);
      targetMessages.push(assistantMsg);
      // Re-grab reactive proxy from Pinia array
      const reactiveAssistant = targetMessages[targetMessages.length - 1];
      const reactiveUser = targetMessages[targetMessages.length - 2];

      const replyToId = this.replyingTo?.id || null;
      this.replyingTo = null;

      this.isStreaming = true;
      this.streamStage = excelData ? 'analyzing_excel' : 'analyzing';
      this.streamHint = '';
      this._startThinkingTicker(reactiveAssistant);

      this.abortController = new AbortController();
      const signal = this.abortController.signal;

      const mainStore = useMain();
      const companySettingsStore = useCompanySettings();
      const fiscalCtx = companySettingsStore.fiscalContext;
      const bodyPayload = {
        message: trimmed || `Analyze attached spreadsheet: ${excelData?.filename || 'Excel'}`,
        conversation_id: isTempSession ? null : (this.activeConversationId || null),
        temporary: isTempSession,
        ...(isTempSession ? { history: tempHistory } : {}),
        model: this.selectedModel,
        thinking_level: this.thinkingLevel,
        locale: mainStore.lang?.code || 'en',
        theme: mainStore.is_dark ? 'dark' : 'light',
        company_city: fiscalCtx.company_city,
        applies_tva: fiscalCtx.applies_tva,
        default_tva_rate: fiscalCtx.default_tva_rate,
        reply_to_id: !isTempSession && (typeof replyToId === 'number' || /^\d+$/.test(String(replyToId || '')))
          ? Number(replyToId)
          : null,
        excel_data: excelData ? {
          filename: excelData.filename,
          sheetName: excelData.sheetName,
          sheets: excelData.sheets,
          headers: (excelData.columns || []).map((c) => c.name),
          rows: excelData.previewRows || excelData.sampleRows || [],
          rowCount: excelData.rowCount,
          columnCount: excelData.columnCount,
          columns: excelData.columns,
          statistics: excelData.statistics,
          accountingCues: excelData.accountingCues,
          summaryText: excelData.summaryText,
          sampleRows: excelData.sampleRows,
        } : null,
      };

      const token = localStorage.getItem('token');

      let inlineThinkBuffer = '';
      let insideInlineThink = false;

      const collapseThinkingOnAnswerStart = () => {
        if (reactiveAssistant.isThinking) {
          reactiveAssistant.isThinking = false;
          this._stopThinkingTicker();
          if (reactiveAssistant.thinkingStartedAt && reactiveAssistant.thinking_time == null) {
            reactiveAssistant.thinking_time = Number(((Date.now() - reactiveAssistant.thinkingStartedAt) / 1000).toFixed(1));
          }
          // Exact spec: The instant final answer starts streaming, automatically collapse thinking box
          if (!reactiveAssistant.thinkingUserToggled) {
            reactiveAssistant.thinkingExpanded = false;
          }
        }
        reactiveAssistant.isStreamingAnswer = true;
      };

      const appendThinkingDelta = (delta) => {
        if (!delta || !useAuth().canViewAIThinking) return;
        reactiveAssistant.reasoning += delta;
        reactiveAssistant.hasReasoning = true;
        if (!reactiveAssistant.thinkingUserToggled && reactiveAssistant.isThinking) {
          reactiveAssistant.thinkingExpanded = true;
        }
      };

      const appendAnswerDelta = (delta) => {
        if (!delta) return;
        // Defensive inline <think>...</think> parser
        inlineThinkBuffer += delta;
        while (inlineThinkBuffer.length > 0) {
          if (!insideInlineThink) {
            const openIdx = inlineThinkBuffer.indexOf('<think>');
            if (openIdx === -1) {
              // Avoid flushing partial '<thi...' prefix at buffer end
              const partialIdx = inlineThinkBuffer.lastIndexOf('<');
              if (partialIdx !== -1 && '<think>'.startsWith(inlineThinkBuffer.slice(partialIdx))) {
                const safeText = inlineThinkBuffer.slice(0, partialIdx);
                if (safeText) {
                  collapseThinkingOnAnswerStart();
                  reactiveAssistant.text += safeText;
                }
                inlineThinkBuffer = inlineThinkBuffer.slice(partialIdx);
                break;
              }
              collapseThinkingOnAnswerStart();
              reactiveAssistant.text += inlineThinkBuffer;
              inlineThinkBuffer = '';
            } else {
              const before = inlineThinkBuffer.slice(0, openIdx);
              if (before) {
                collapseThinkingOnAnswerStart();
                reactiveAssistant.text += before;
              }
              inlineThinkBuffer = inlineThinkBuffer.slice(openIdx + 7);
              insideInlineThink = true;
            }
          } else {
            const closeIdx = inlineThinkBuffer.indexOf('</think>');
            if (closeIdx === -1) {
              const partialIdx = inlineThinkBuffer.lastIndexOf('<');
              if (partialIdx !== -1 && '</think>'.startsWith(inlineThinkBuffer.slice(partialIdx))) {
                const safeThink = inlineThinkBuffer.slice(0, partialIdx);
                appendThinkingDelta(safeThink);
                inlineThinkBuffer = inlineThinkBuffer.slice(partialIdx);
                break;
              }
              appendThinkingDelta(inlineThinkBuffer);
              inlineThinkBuffer = '';
            } else {
              const thoughtChunk = inlineThinkBuffer.slice(0, closeIdx);
              appendThinkingDelta(thoughtChunk);
              inlineThinkBuffer = inlineThinkBuffer.slice(closeIdx + 8);
              insideInlineThink = false;
            }
          }
        }
      };

      const handleSseEvent = (eventName, payload) => {
        if (!payload || typeof payload !== 'object') return;
        const type = eventName || payload.event || payload.type || 'message';

        if (type === 'meta') {
          const payloadIsTemp = isTempSession || Boolean(payload.temporary);
          if (!payloadIsTemp && payload.conversation_id) {
            this.activeConversationId = payload.conversation_id;
            reactiveAssistant.conversation_id = payload.conversation_id;
            reactiveUser.conversation_id = payload.conversation_id;
            try { localStorage.setItem(STORAGE_ACTIVE_CONV_KEY, String(payload.conversation_id)); } catch (_) {}
          }
          if (payload.user_message_id) {
            reactiveUser.id = payload.user_message_id;
          }
          if (payload.expected_chart_count !== undefined) {
            reactiveAssistant.expectedChartCount = Number(payload.expected_chart_count || 0);
          }
          if (payload.expected_ui_count !== undefined) {
            reactiveAssistant.expectedUiCount = Number(payload.expected_ui_count || 0);
          }
          if (
            payload.company_city !== undefined ||
            payload.fiscal_badge !== undefined ||
            payload.fiscal_context !== undefined ||
            payload.ui_intent !== undefined ||
            payload.expect_ui !== undefined ||
            payload.expected_ui_count !== undefined
          ) {
            reactiveAssistant.metadata = {
              ...reactiveAssistant.metadata,
              ...(payload.company_city !== undefined ? { company_city: payload.company_city } : {}),
              ...(payload.applies_tva !== undefined ? { applies_tva: payload.applies_tva } : {}),
              ...(payload.default_tva_rate !== undefined ? { default_tva_rate: payload.default_tva_rate } : {}),
              ...(payload.dakhla_zero_tva !== undefined ? { dakhla_zero_tva: payload.dakhla_zero_tva } : {}),
              ...(payload.fiscal_badge !== undefined ? { fiscal_badge: payload.fiscal_badge } : {}),
              ...(payload.fiscal_context !== undefined ? { fiscal_context: payload.fiscal_context } : {}),
              ...(payload.ui_intent !== undefined ? { ui_intent: payload.ui_intent } : {}),
              ...(payload.expect_ui !== undefined ? { expect_ui: Boolean(payload.expect_ui) } : {}),
              ...(payload.expected_ui_count !== undefined ? { expected_ui_count: Number(payload.expected_ui_count || 0) } : {}),
            };
          }
          if (!payloadIsTemp && payload.conversation_title && this.activeConversationId) {
            const existing = this.conversations.find((c) => String(c.id) === String(this.activeConversationId));
            if (existing) existing.title = payload.conversation_title;
            else {
              this.conversations.unshift({
                id: this.activeConversationId,
                title: payload.conversation_title,
                last_message_at: new Date().toISOString(),
                message_count: 2,
              });
            }
          }
          return;
        }

        if (type === 'stage') {
          this.streamStage = payload.stage || null;
          this.streamHint = payload.label || payload.hint || '';
          if (payload.expected_chart_count !== undefined) {
            reactiveAssistant.expectedChartCount = Number(payload.expected_chart_count || 0);
          }
          if (payload.expected_ui_count !== undefined) {
            reactiveAssistant.expectedUiCount = Number(payload.expected_ui_count || 0);
          }
          if (payload.ui_intent !== undefined || payload.expect_ui !== undefined) {
            reactiveAssistant.metadata = {
              ...reactiveAssistant.metadata,
              ...(payload.ui_intent !== undefined ? { ui_intent: payload.ui_intent } : {}),
              ...(payload.expect_ui !== undefined ? { expect_ui: Boolean(payload.expect_ui) } : {}),
            };
          }

          const alreadyHasUi = Array.isArray(reactiveAssistant.metadata.ui_blocks) && reactiveAssistant.metadata.ui_blocks.length > 0;
          if (payload.stage === 'synthesizing_ui') {
            reactiveAssistant.isSynthesizingUi = payload.expect_ui === false ? false : !alreadyHasUi;
          } else if (payload.stage === 'synthesizing') {
            const alreadyHasChart = Boolean(
              reactiveAssistant.metadata.chart ||
              (Array.isArray(reactiveAssistant.metadata.charts) && reactiveAssistant.metadata.charts.length > 0)
            );
            reactiveAssistant.isSynthesizingChart = Boolean(payload.expect_chart && !alreadyHasChart);
            if (payload.expect_ui) {
              reactiveAssistant.isSynthesizingUi = !alreadyHasUi;
            } else if (payload.expect_ui === false) {
              reactiveAssistant.isSynthesizingUi = false;
            }
          } else {
            if (payload.expect_chart === false) {
              reactiveAssistant.isSynthesizingChart = false;
            }
            if (payload.expect_ui === false) {
              reactiveAssistant.isSynthesizingUi = false;
            }
          }
          return;
        }

        if (type === 'sql') {
          if (!useAuth().canViewAISql) {
            return;
          }
          reactiveAssistant.metadata = {
            ...reactiveAssistant.metadata,
            sqlQuery: payload.sqlQuery ?? payload.sql ?? reactiveAssistant.metadata.sqlQuery,
            dataFound: payload.dataFound ?? payload.data_found ?? (Number(payload.rowCount ?? payload.row_count ?? 0) > 0),
            rowCount: payload.rowCount ?? payload.row_count ?? 0,
            previewRows: Array.isArray(payload.previewRows) ? payload.previewRows : reactiveAssistant.metadata.previewRows,
          };
          return;
        }

        if (type === 'thinking') {
          if (!useAuth().canViewAIThinking) {
            return;
          }
          const delta = payload.delta ?? payload.reasoning ?? payload.text ?? '';
          appendThinkingDelta(delta);
          return;
        }

        if (type === 'answer') {
          const delta = payload.delta ?? payload.content ?? payload.text ?? '';
          appendAnswerDelta(delta);
          return;
        }

        if (type === 'charts') {
          const list = Array.isArray(payload.charts)
            ? payload.charts.filter((c) => c && typeof c === 'object')
            : (Array.isArray(payload) ? payload.filter((c) => c && typeof c === 'object') : []);
          if (list.length > 0) {
            reactiveAssistant.isSynthesizingChart = false;
            reactiveAssistant.metadata = {
              ...reactiveAssistant.metadata,
              charts: list,
              chart: list[0],
            };
          }
          return;
        }

        if (type === 'chart') {
          const singleChart = payload.chart || payload;
          if (singleChart && typeof singleChart === 'object') {
            reactiveAssistant.isSynthesizingChart = false;
            const existing = Array.isArray(reactiveAssistant.metadata.charts)
              ? [...reactiveAssistant.metadata.charts]
              : [];
            const duplicate = existing.some(
              (c) => c === singleChart || (c.title && singleChart.title && c.title === singleChart.title && c.type === singleChart.type)
            );
            const merged = duplicate ? existing : [...existing, singleChart];
            reactiveAssistant.metadata = {
              ...reactiveAssistant.metadata,
              charts: merged,
              chart: reactiveAssistant.metadata.chart || singleChart,
            };
          }
          return;
        }

        if (type === 'ui_blocks') {
          const list = Array.isArray(payload.ui_blocks)
            ? payload.ui_blocks
            : (Array.isArray(payload.blocks)
              ? payload.blocks
              : (Array.isArray(payload) ? payload : []));
          reactiveAssistant.isSynthesizingUi = false;
          if (list.length > 0) {
            const mergedUi = mergeUiBlocks(reactiveAssistant.metadata.ui_blocks, list);
            reactiveAssistant.metadata = {
              ...reactiveAssistant.metadata,
              ui_blocks: mergedUi,
              ...(payload.ui_intent !== undefined ? { ui_intent: payload.ui_intent } : {}),
              ...(payload.suppress_duplicate_charts !== undefined
                ? { suppress_duplicate_charts: Boolean(payload.suppress_duplicate_charts) }
                : {}),
            };
          }
          return;
        }

        if (type === 'ui_block') {
          const singleBlock = payload.ui_block || payload.block || payload;
          reactiveAssistant.isSynthesizingUi = false;
          if (singleBlock && (typeof singleBlock === 'object' || typeof singleBlock === 'string')) {
            const mergedUi = mergeUiBlocks(reactiveAssistant.metadata.ui_blocks, [singleBlock]);
            reactiveAssistant.metadata = {
              ...reactiveAssistant.metadata,
              ui_blocks: mergedUi,
            };
          }
          return;
        }

        if (type === 'action') {
          reactiveAssistant.metadata = {
            ...reactiveAssistant.metadata,
            action: payload.action || payload,
          };
          return;
        }

        if (type === 'done') {
          this._stopThinkingTicker();
          reactiveAssistant.isThinking = false;
          reactiveAssistant.isStreamingAnswer = false;
          reactiveAssistant.isSynthesizingChart = false;
          reactiveAssistant.isSynthesizingUi = false;

          const doneMsg = payload.message && typeof payload.message === 'object' ? payload.message : payload;
          const payloadIsTemp = isTempSession || Boolean(payload.temporary || doneMsg.temporary);

          if (doneMsg.id) reactiveAssistant.id = doneMsg.id;
          if (!payloadIsTemp && (payload.conversation_id || doneMsg.conversation_id)) {
            const convId = payload.conversation_id || doneMsg.conversation_id;
            this.activeConversationId = convId;
            reactiveAssistant.conversation_id = convId;
          }
          const finalAnswerText = typeof doneMsg.text === 'string' && doneMsg.text.length > 0
            ? doneMsg.text
            : (typeof payload.answer === 'string' && payload.answer.length > 0 ? payload.answer : null);
          if (finalAnswerText !== null) {
            reactiveAssistant.text = finalAnswerText;
          }
          const canViewThinking = useAuth().canViewAIThinking;
          const canViewSql = useAuth().canViewAISql;
          const finalReasoning = canViewThinking ? (payload.reasoning ?? doneMsg.reasoning) : '';
          if (canViewThinking && typeof finalReasoning === 'string' && finalReasoning.length > 0) {
            reactiveAssistant.reasoning = finalReasoning;
            reactiveAssistant.hasReasoning = true;
          } else if (!canViewThinking) {
            reactiveAssistant.reasoning = '';
            reactiveAssistant.hasReasoning = false;
            reactiveAssistant.thinking_time = null;
          }
          const finalThinkingTime = canViewThinking ? (payload.thinking_time ?? doneMsg.thinking_time) : null;
          if (canViewThinking) {
            if (finalThinkingTime !== undefined && finalThinkingTime !== null) {
              reactiveAssistant.thinking_time = finalThinkingTime;
            } else if (reactiveAssistant.thinkingStartedAt && reactiveAssistant.thinking_time == null) {
              reactiveAssistant.thinking_time = Number(((Date.now() - reactiveAssistant.thinkingStartedAt) / 1000).toFixed(1));
            }
          }
          const finalMetadata = payload.metadata ?? doneMsg.metadata;
          const mergedMeta = {
            ...reactiveAssistant.metadata,
            ...(finalMetadata && typeof finalMetadata === 'object' ? finalMetadata : {}),
            ...(payload.company_city !== undefined ? { company_city: payload.company_city } : {}),
            ...(payload.applies_tva !== undefined ? { applies_tva: payload.applies_tva } : {}),
            ...(payload.default_tva_rate !== undefined ? { default_tva_rate: payload.default_tva_rate } : {}),
            ...(payload.dakhla_zero_tva !== undefined ? { dakhla_zero_tva: payload.dakhla_zero_tva } : {}),
            ...(payload.fiscal_badge !== undefined ? { fiscal_badge: payload.fiscal_badge } : {}),
            ...(payload.fiscal_context !== undefined ? { fiscal_context: payload.fiscal_context } : {}),
          };
          if (!canViewSql) {
            mergedMeta.sqlQuery = null;
            mergedMeta.sqlDatasets = [];
            mergedMeta.previewRows = [];
          }
          if (!canViewThinking) {
            mergedMeta.thinking_time = null;
          }
          const doneCharts = Array.isArray(payload.charts) && payload.charts.length > 0
            ? payload.charts.filter((c) => c && typeof c === 'object')
            : (Array.isArray(mergedMeta.charts) && mergedMeta.charts.length > 0
              ? mergedMeta.charts.filter((c) => c && typeof c === 'object')
              : (payload.chart || mergedMeta.chart ? [payload.chart || mergedMeta.chart] : []));
          if (doneCharts.length > 0) {
            mergedMeta.charts = doneCharts;
            mergedMeta.chart = mergedMeta.chart || payload.chart || doneCharts[0];
          }

          const doneUiCandidates = [
            ...(Array.isArray(reactiveAssistant.metadata?.ui_blocks) ? reactiveAssistant.metadata.ui_blocks : []),
            ...(Array.isArray(mergedMeta.ui_blocks) ? mergedMeta.ui_blocks : []),
            ...(Array.isArray(doneMsg.ui_blocks) ? doneMsg.ui_blocks : []),
            ...(Array.isArray(payload.ui_blocks) ? payload.ui_blocks : []),
            ...(Array.isArray(mergedMeta.vue_ui) ? mergedMeta.vue_ui : (mergedMeta.vue_ui ? [mergedMeta.vue_ui] : [])),
            ...(Array.isArray(payload.vue_ui) ? payload.vue_ui : (payload.vue_ui ? [payload.vue_ui] : [])),
          ];
          const doneUiBlocks = mergeUiBlocks([], doneUiCandidates);
          if (doneUiBlocks.length > 0) {
            mergedMeta.ui_blocks = doneUiBlocks;
          }
          const doneUiIntent = payload.ui_intent ?? doneMsg.ui_intent ?? mergedMeta.ui_intent;
          if (doneUiIntent !== undefined) {
            mergedMeta.ui_intent = doneUiIntent;
          }
          const doneSuppress = payload.suppress_duplicate_charts ?? doneMsg.suppress_duplicate_charts ?? mergedMeta.suppress_duplicate_charts;
          if (doneSuppress !== undefined) {
            mergedMeta.suppress_duplicate_charts = Boolean(doneSuppress);
          }

          reactiveAssistant.metadata = mergedMeta;
          if (!reactiveAssistant.thinkingUserToggled) {
            reactiveAssistant.thinkingExpanded = false;
          }
          this.streamStage = null;
          this.streamHint = '';
          if (!payloadIsTemp) {
            this.fetchConversationsSilently();
          }
          return;
        }

        if (type === 'error') {
          this.streamError = payload.message || 'An error occurred';
          reactiveAssistant.metadata = {
            ...reactiveAssistant.metadata,
            error: this.streamError,
          };
          if (!reactiveAssistant.text) {
            reactiveAssistant.text = this.streamError;
          }
          reactiveAssistant.isThinking = false;
          reactiveAssistant.isStreamingAnswer = false;
          reactiveAssistant.isSynthesizingChart = false;
          reactiveAssistant.isSynthesizingUi = false;
          this._stopThinkingTicker();
        }
      };

      try {
        const response = await fetch('/api/ai/chat/stream', {
          method: 'POST',
          credentials: 'same-origin',
          signal,
          headers: {
            'Content-Type': 'application/json',
            Accept: 'text/event-stream',
            'X-Requested-With': 'XMLHttpRequest',
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
          },
          body: JSON.stringify(bodyPayload),
        });

        if (!response.ok) {
          let errMsg = `HTTP ${response.status}`;
          try {
            const errJson = await response.json();
            errMsg = errJson.message || errJson.error || errMsg;
          } catch (_) {}
          throw new Error(errMsg);
        }

        const contentType = response.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
          const json = await response.json();
          if (json.reasoning) appendThinkingDelta(json.reasoning);
          if (json.text || json.answer) appendAnswerDelta(json.text || json.answer);
          handleSseEvent('done', json);
          return;
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let sseBuffer = '';

        while (true) {
          const { value, done } = await reader.read();
          if (done) break;
          sseBuffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');

          let boundaryIdx;
          while ((boundaryIdx = sseBuffer.indexOf('\n\n')) !== -1) {
            const block = sseBuffer.slice(0, boundaryIdx);
            sseBuffer = sseBuffer.slice(boundaryIdx + 2);
            if (!block.trim()) continue;

            let eventName = 'message';
            const dataLines = [];
            for (const line of block.split('\n')) {
              if (line.startsWith('event:')) {
                eventName = line.slice(6).trim();
              } else if (line.startsWith('data:')) {
                dataLines.push(line.slice(5).trimStart());
              }
            }
            const rawData = dataLines.join('\n').trim();
            if (!rawData || rawData === '[DONE]') continue;

            try {
              const parsed = JSON.parse(rawData);
              handleSseEvent(eventName, parsed);
            } catch (_) {
              // Ignore non-JSON heartbeat comments
            }
          }
        }

        // Flush remaining buffer if stream closed cleanly without trailing \n\n
        if (sseBuffer.trim()) {
          let eventName = 'message';
          const dataLines = [];
          for (const line of sseBuffer.split('\n')) {
            if (line.startsWith('event:')) eventName = line.slice(6).trim();
            else if (line.startsWith('data:')) dataLines.push(line.slice(5).trimStart());
          }
          const rawData = dataLines.join('\n').trim();
          if (rawData && rawData !== '[DONE]') {
            try { handleSseEvent(eventName, JSON.parse(rawData)); } catch (_) {}
          }
        }
      } catch (err) {
        if (err && err.name === 'AbortError') {
          reactiveAssistant.isThinking = false;
          reactiveAssistant.isStreamingAnswer = false;
          reactiveAssistant.isSynthesizingChart = false;
          reactiveAssistant.isSynthesizingUi = false;
          reactiveAssistant.metadata = {
            ...reactiveAssistant.metadata,
            aborted: true,
          };
          if (!reactiveAssistant.thinkingUserToggled) {
            reactiveAssistant.thinkingExpanded = false;
          }
        } else {
          this.streamError = err?.message || 'Error';
          reactiveAssistant.metadata = {
            ...reactiveAssistant.metadata,
            error: this.streamError,
          };
          if (!reactiveAssistant.text) {
            reactiveAssistant.text = this.streamError;
          }
        }
      } finally {
        this._stopThinkingTicker();
        reactiveAssistant.isThinking = false;
        reactiveAssistant.isStreamingAnswer = false;
        reactiveAssistant.isSynthesizingChart = false;
        reactiveAssistant.isSynthesizingUi = false;
        this.isStreaming = false;
        this.streamStage = null;
        this.streamHint = '';
        this.abortController = null;
      }
    },

    async fetchConversationsSilently() {
      try {
        const res = await axios.get('/api/ai/conversations');
        const list = res.data?.conversations || res.data?.data || [];
        if (Array.isArray(list)) {
          this.conversations = list;
        }
      } catch (_) {}
    },

    async executeCrudAction(messageId, actionObj) {
      if (!actionObj) return { ok: false };
      if (actionObj.status === 'unauthorized' || actionObj.permission_denied) {
        return {
          ok: false,
          unauthorized: true,
          status: 'unauthorized',
          message: actionObj.error || actionObj.validation_error || 'Permission denied',
        };
      }
      this.executingActionId = messageId || actionObj.id || 'pending';

      const applyActionFailure = (errData, statusCode, fallbackMessage) => {
        const payload = errData && typeof errData === 'object' ? errData : {};
        const nestedErr =
          payload.execution_result && typeof payload.execution_result === 'object'
            ? (payload.execution_result.error || payload.execution_result.message)
            : '';
        const isUnauthorized =
          statusCode === 403 ||
          Boolean(payload.permission_denied) ||
          payload.status === 'unauthorized' ||
          payload.reason_code === 'permission_denied';
        const errMessage =
          payload.error ||
          nestedErr ||
          payload.message ||
          payload.validation_error ||
          fallbackMessage ||
          'Execution failed';
        const resolvedStatus = isUnauthorized
          ? 'unauthorized'
          : (payload.status === 'invalid' ? 'invalid' : 'failed');
        const requiredPermission = payload.required_permission ?? actionObj.required_permission ?? null;
        const roleName = payload.role_name ?? actionObj.role_name ?? null;

        const list = this.devFixtureMode !== 'live' && this.devFixturePreset
          ? this.devFixturePreset.messages
          : (this.isTemporary ? this.temporaryMessages : this.messages);
        const msg = list.find((m) => String(m.id) === String(messageId));
        if (msg && msg.metadata?.action) {
          msg.metadata.action = {
            ...msg.metadata.action,
            executed: false,
            status: resolvedStatus,
            error: errMessage,
            validation_error: payload.validation_error ?? msg.metadata.action.validation_error ?? null,
            permission_denied: isUnauthorized || Boolean(msg.metadata.action.permission_denied),
            required_permission: requiredPermission,
            role_name: roleName,
            reason_code: payload.reason_code ?? msg.metadata.action.reason_code ?? null,
            requires_confirmation: isUnauthorized ? false : msg.metadata.action.requires_confirmation,
            execution_result: {
              ...payload,
              ...(payload.execution_result && typeof payload.execution_result === 'object' ? payload.execution_result : {}),
              success: false,
              error: errMessage,
              message: payload.message || nestedErr || errMessage,
            },
          };
        }

        this.triggerSummarySnackbar({
          action: payload.action || actionObj.type || 'update',
          table: payload.table || actionObj.table || '',
          affectedCount: 0,
          recordId: null,
          title: '',
          message: errMessage,
          summaryFields: [],
          isRemoteSync: false,
          isError: true,
          isUnauthorized,
          requiredPermission: requiredPermission || '',
          roleName: roleName || '',
        });

        return { ok: false, message: errMessage, status: resolvedStatus, unauthorized: isUnauthorized };
      };

      try {
        const res = await axios.post('/api/ai/actions/execute', {
          action: actionObj,
          message_id: typeof messageId === 'number' || /^\d+$/.test(String(messageId || '')) ? Number(messageId) : null,
        });
        const data = res.data || {};
        if (data.success === false) {
          return applyActionFailure(data, res.status, data.message || data.error);
        }

        const list = this.devFixtureMode !== 'live' && this.devFixturePreset
          ? this.devFixturePreset.messages
          : (this.isTemporary ? this.temporaryMessages : this.messages);
        const msg = list.find((m) => String(m.id) === String(messageId));
        if (msg && msg.metadata?.action) {
          msg.metadata.action = {
            ...msg.metadata.action,
            executed: true,
            status: 'executed',
            error: null,
            execution_result: data,
            result: data,
          };
        }

        // Trigger Rule 5 Summary Snackbar
        this.triggerSummarySnackbar({
          action: data.action || actionObj.type || 'update',
          table: data.table || actionObj.table || '',
          affectedCount: data.affected_count ?? data.created_count ?? actionObj.affected_count ?? (Array.isArray(actionObj.records) ? actionObj.records.length : 1),
          recordId: data.record_id ?? null,
          title: data.title || '',
          message: data.message || '',
          summaryFields: Array.isArray(data.summary_fields) ? data.summary_fields : [],
          isRemoteSync: false,
          isError: false,
          isUnauthorized: false,
        });

        // Rule 3 Real-Time Store & DataTable Sync
        const auth = useAuth();
        const modelName = data.model || this._tableToModelName(data.table || actionObj.table);
        const eventPayload = {
          model: modelName,
          action: this._normalizeActionVerb(data.action || actionObj.type),
          record_id: data.record_id || 0,
          record_data: data.record_data || {},
          actor_id: auth.user?.id || null,
          user_name: auth.user?.name || 'AI Assistant',
          from_ai: true,
        };

        try {
          useOnlineUsers().updateLocalStore(eventPayload);
        } catch (_) {}
        mitt.emit('model-changed', eventPayload);

        return { ok: true, data };
      } catch (err) {
        return applyActionFailure(
          err?.response?.data,
          err?.response?.status,
          err?.message
        );
      } finally {
        this.executingActionId = null;
      }
    },

    triggerSummarySnackbar(payload = {}) {
      if (this._snackbarTimer) {
        clearInterval(this._snackbarTimer);
        this._snackbarTimer = null;
      }
      const hasExplicitAffected = payload.affectedCount !== undefined && payload.affectedCount !== null;
      const isCrudOrDelete = Boolean(
        payload.table ||
        payload.eventKind === 'bulk_delete' ||
        payload.eventKind === 'msg_delete' ||
        hasExplicitAffected
      );
      const hideAffectedCount = Boolean(payload.hideAffectedCount) || payload.affectedCount === null || !isCrudOrDelete;
      const isError = Boolean(payload.isError) || payload.color === 'error';
      const isUnauthorized = Boolean(payload.isUnauthorized) || payload.color === 'warning';
      const accentColor = payload.accentColor
        || (payload.color && payload.color !== 'error' && payload.color !== 'warning' && payload.color !== 'success' ? payload.color : '#42A5F5');

      this.summarySnackbar = {
        show: true,
        eventKind: payload.eventKind || '',
        action: payload.action !== undefined ? payload.action : (payload.table ? 'update' : ''),
        table: payload.table || '',
        affectedCount: payload.affectedCount ?? (payload.table ? 1 : 0),
        hideAffectedCount,
        recordId: payload.recordId ?? null,
        title: payload.title || '',
        message: payload.message || payload.detail || '',
        summaryFields: payload.summaryFields || [],
        isRemoteSync: Boolean(payload.isRemoteSync),
        userName: payload.userName || '',
        isError,
        isUnauthorized,
        requiredPermission: payload.requiredPermission || '',
        roleName: payload.roleName || '',
        accentColor,
        progress: 100,
      };
      this._snackbarTimer = setInterval(() => {
        this.summarySnackbar.progress -= 1.25;
        if (this.summarySnackbar.progress <= 0) {
          clearInterval(this._snackbarTimer);
          this._snackbarTimer = null;
        }
      }, 100);
    },

    dismissSummarySnackbar() {
      if (this._snackbarTimer) {
        clearInterval(this._snackbarTimer);
        this._snackbarTimer = null;
      }
      this.summarySnackbar.show = false;
    },

    initRealtimeSync() {
      if (this._wsListenerBound) return;

      // Ensure the Echo/WebSocket connection is live before wiring up mitt listeners.
      // On SPA login (no page reload), OnlineUsers may not yet be connected; call connect()
      // idempotently — OnlineUsers.connect() guards with `if (this._connected) return;`.
      const authForConnect = useAuth();
      if (authForConnect.is_auth) {
        try { useOnlineUsers().connect(); } catch (_) {}
      }
      this._wsHandler = async (data) => {
        if (!data) return;
        this.lastSyncedAt = new Date().toISOString();
        const rawSyncedModel = data.model || null;
        this.lastSyncedModel = rawSyncedModel && TECH_MODEL_RE.test(String(rawSyncedModel))
          ? 'Jupiter AI Assistant'
          : rawSyncedModel;

        const auth = useAuth();
        const isOwn = data.actor_id && auth.user && data.actor_id === auth.user.id;

        // Live Role / User RBAC permission updates -> refresh auth & open AI conversation
        const userRoleId = auth.user?.role_id ?? auth.user?.role?.id;
        if (
          (data.model === 'Role' && auth.user && Number(data.record_id) === Number(userRoleId)) ||
          (data.model === 'User' && auth.user && Number(data.record_id) === Number(auth.user.id))
        ) {
          if (data.model === 'Role' && data.record_data && Array.isArray(data.record_data.permissions) && auth.user?.role) {
            auth.user.role = {
              ...auth.user.role,
              ...data.record_data,
            };
          } else {
            try {
              await auth.attemp();
            } catch (_) {}
          }
          if (!this.isTemporary && this.activeConversationId && !this.isStreaming) {
            this.selectConversation(this.activeConversationId);
          } else if (this.isTemporary && this.temporaryMessages.length > 0 && (!auth.canViewAIThinking || !auth.canViewAISql)) {
            this.temporaryMessages = this.temporaryMessages.map((m) => ({
              ...m,
              reasoning: auth.canViewAIThinking ? m.reasoning : '',
              hasReasoning: auth.canViewAIThinking ? m.hasReasoning : false,
              thinking_time: auth.canViewAIThinking ? m.thinking_time : null,
              metadata: auth.canViewAISql
                ? m.metadata
                : { ...(m.metadata || {}), sqlQuery: null, sqlDatasets: [], previewRows: [] },
            }));
          }
          if (this.devFixtureMode === 'live' && !this.loadingModels) {
            this.fetchModels();
          }
          return;
        }

        // Multi-tab real-time sync for single / bulk message deletions
        if (data.model === 'ChatMessage' && data.action === 'deleted') {
          if (isOwn) {
            const deletedIds = Array.isArray(data.record_data?.message_ids) && data.record_data.message_ids.length > 0
              ? data.record_data.message_ids
              : (data.record_id ? [data.record_id] : []);
            if (deletedIds.length > 0) {
              this._pruneMessagesLocally('messages', new Set(deletedIds.map((id) => String(id))));
            }
            this.fetchConversationsSilently();
          }
          return;
        }

        // Rule 5: Inform other users when another user performs an AI CRUD broadcast
        if (!isOwn && data.model && data.model !== 'ChatMessage') {
          const isAiAction = data.permission_key === 'ai.crud' || data.from_ai || Boolean(data.record_data?._via_ai);
          if (isAiAction) {
            this.triggerSummarySnackbar({
              action: data.record_data?.action || data.action || 'updated',
              table: data.record_data?.table || data.model,
              affectedCount: data.record_data?.affected_count || 1,
              recordId: data.record_id || null,
              title: data.record_data?.title || '',
              message: data.record_data?.summary || '',
              summaryFields: Array.isArray(data.record_data?.summary_fields) ? data.record_data.summary_fields : [],
              isRemoteSync: true,
              userName: data.user_name || '',
            });
          }
        }
      };
      mitt.on('model-changed', this._wsHandler);
      this._wsListenerBound = true;
    },

    disposeRealtimeSync() {
      if (this._wsListenerBound && this._wsHandler) {
        mitt.off('model-changed', this._wsHandler);
        this._wsListenerBound = false;
        this._wsHandler = null;
      }
      if (this._snackbarTimer) {
        clearInterval(this._snackbarTimer);
        this._snackbarTimer = null;
      }
      if (this._modelRefreshTimer) {
        clearTimeout(this._modelRefreshTimer);
        this._modelRefreshTimer = null;
      }
      this._stopThinkingTicker();
    },

    _tableToModelName(table) {
      if (!table) return '';
      const map = {
        // Core ERP entities
        charges: 'Charge',
        detail_charges: 'DetailCharge',
        charge_categories: 'ChargeCategory',
        detail_charge_categories: 'DetailChargeCategory',
        productions: 'Production',
        detail_productions: 'DetailProduction',
        production_categories: 'ProductionCategory',
        shippings: 'Shipping',
        detail_shippings: 'DetailShipping',
        shipping_categories: 'ShippingCategory',
        warehouses: 'Warehouse',
        warehouse_balances: 'WarehouseBalance',
        warehouse_transfers: 'WarehouseTransfer',
        order_transfers: 'OrderTransfer',
        // Workforce / Payroll
        fortnight_activities: 'FortnightActivity',
        fortnight_settings: 'FortnightSetting',
        workforce_movements: 'WorkforceMovement',
        workforces: 'Workforce',
        corporals: 'Corporal',
        sections: 'Section',
        teams: 'Team',
        // Supplier / Client / Finance
        suppliers: 'Supplier',
        clients: 'Client',
        supplier_invoices: 'SupplierInvoice',
        supplier_payments: 'SupplierPayment',
        client_invoices: 'ClientInvoice',
        client_payments: 'ClientPayment',
        // Reference / Catalog
        trucks: 'Truck',
        ships: 'Ship',
        fish_types: 'FishType',
        fish_families: 'FishFamily',
        fish_process_types: 'FishProcessType',
        package_types: 'PackageType',
        guano_types: 'GuanoType',
        fisheries: 'Fishery',
        origins: 'Origin',
        // Quality / Issues
        quality_controls: 'QualityControl',
        record_issues: 'RecordIssue',
        // Settings / System
        static_charges: 'StaticCharge',
        custom_charts: 'CustomChart',
        formulas: 'Formula',
        roles: 'Role',
        users: 'User',
        company_settings: 'CompanySetting',
        detail_inventory_categories: 'DetailInventoryCategory',
      };
      // Normalize input: snake_case + lowercase
      const lower = String(table)
        // Convert camelCase to snake_case (handles typos like "fortnightActivities")
        .replace(/([a-z])([A-Z])/g, '$1_$2')
        .toLowerCase()
        .replace(/\s+/g, '_');
      return map[lower] || table;
    },

    _normalizeActionVerb(verb) {
      const v = String(verb || '').toLowerCase();
      if (v === 'insert' || v === 'create' || v === 'created') return 'created';
      if (v === 'delete' || v === 'remove' || v === 'deleted') return 'deleted';
      return 'updated';
    },
  },
});

export default useAiAssistant;
