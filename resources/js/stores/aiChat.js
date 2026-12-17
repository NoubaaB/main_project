import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import axios from 'axios';
import i18n from '@/plugins/i18n';
import mitt from '@/plugins/mitt';
import { useAuth } from '@/stores/Auth';

const STORAGE_RECT_KEY = 'jupiter_ai_window_rect_v3';
const STORAGE_FAB_KEY = 'jupiter_ai_fab_pos_v3';
const STORAGE_THINKING_KEY = 'jupiter_ai_thinking_mode_v3';
const STORAGE_MODEL_KEY = 'jupiter_ai_selected_model_v3';
const STORAGE_SIDEBAR_KEY = 'jupiter_ai_sidebar_open_v3';

const EMBEDDING_MODEL_RE = /(?:embedding|embeddings|\bembed\b|nomic|(?:^|[\/_.-])bge[-_]?|(?:^|[\/_.-])e5[-_]?|rerank|minilm)/i;

function tSafe(key, params = {}, fallback = '') {
  try {
    const t = i18n?.global?.t;
    if (typeof t === 'function') {
      const res = t(key, params);
      if (res && res !== key) return res;
    }
  } catch {
    // ignore i18n lookup failure
  }
  return fallback || key;
}

export function isEmbeddingModelEntry(entry) {
  if (!entry) return false;
  if (typeof entry === 'string') return EMBEDDING_MODEL_RE.test(entry);
  if (typeof entry !== 'object') return false;
  if (entry.is_embedding === true) return true;
  const typeStr = String(entry.type || entry.model_type || entry.modelType || '').trim().toLowerCase();
  if (['embedding', 'embeddings', 'rerank', 'reranker'].includes(typeStr)) return true;
  const archStr = String(entry.arch || entry.architecture || '').trim();
  if (/(?:bert|nomic|bge|e5|rerank|minilm)/i.test(archStr)) return true;
  const probe = [entry.id, entry.key, entry.slug, entry.model_key, entry.name, entry.label, entry.display_name]
    .filter(Boolean)
    .join(' ');
  return EMBEDDING_MODEL_RE.test(probe);
}

function sanitizeModelEntry(raw, index = 0) {
  if (!raw || isEmbeddingModelEntry(raw)) return null;
  if (typeof raw === 'string') {
    const id = raw.trim();
    if (!id) return null;
    const slug = id.includes('/') ? id.slice(id.lastIndexOf('/') + 1) : id;
    return {
      id,
      key: id,
      slug,
      name: slug,
      label: slug,
      display_label: slug,
      is_loaded: false,
      supports_reasoning: true,
      thinking_modes: ['off', 'low', 'medium', 'high'],
      supports_vision: false,
      supports_tools: false,
      capabilities_detected: false,
      max_context_length: null,
      quantization: '',
      params_string: '',
      architecture: '',
      tag: 'LLM',
      is_embedding: false,
    };
  }

  if (typeof raw !== 'object') return null;
  const id = String(raw.id || raw.key || raw.model_key || raw.slug || '').trim();
  if (!id) return null;

  const slug = String(raw.slug || (id.includes('/') ? id.slice(id.lastIndexOf('/') + 1) : id)).trim();
  const displayLabel = String(
    raw.display_label || raw.display_name || raw.label || raw.name || slug || `AI Model ${index + 1}`
  ).trim();
  const thinkingModes = Array.isArray(raw.thinking_modes) && raw.thinking_modes.length
    ? raw.thinking_modes
    : (raw.supports_reasoning === false ? ['off'] : ['off', 'low', 'medium', 'high']);

  return {
    ...raw,
    id,
    key: String(raw.key || id),
    slug,
    name: String(raw.name || displayLabel),
    label: String(raw.label || displayLabel),
    display_label: displayLabel,
    is_loaded: Boolean(
      raw.is_loaded
      || raw.loaded === true
      || raw.status?.value === 'loaded'
      || (Array.isArray(raw.loaded_instances) && raw.loaded_instances.length > 0)
      || raw.state === 'loaded'
    ),
    supports_reasoning: raw.supports_reasoning !== false,
    thinking_modes: thinkingModes,
    supports_vision: Boolean(raw.supports_vision),
    supports_tools: Boolean(raw.supports_tools),
    capabilities_detected: Boolean(raw.capabilities_detected),
    max_context_length: raw.max_context_length ?? raw.native_context_length ?? raw.context_length ?? null,
    quantization: raw.quantization || raw.quant || '',
    params_string: raw.params_string || raw.params || '',
    architecture: raw.architecture || raw.arch || '',
    tag: raw.tag || (raw.owned_by === 'unsloth-studio' ? 'Unsloth Studio' : (raw.supports_vision ? 'VLM' : 'LLM')),
    is_embedding: false,
  };
}

function stripSpecialFences(text, trim = true) {
  if (!text) return '';
  const cleaned = String(text)
    .replace(/```(?:ui-json|action-json|trigger-json)[\s\S]*?(?:```|$)/gi, '')
    .replace(/(?:^|\n)[ \t]*(?:ui-json|action-json|trigger-json)[ \t]*\r?\n?[ \t]*[\[{][\s\S]*$/gi, '')
    .replace(/\n{3,}/g, '\n\n');
  return trim ? cleaned.trimEnd() : cleaned;
}

function isSqlMetadataKey(key) {
  return /(^|_)(sql|executed_sql|sql_summary|sql_queries|raw_sql|sql_query|query_sql)(_|$)/i.test(String(key || ''));
}

function stripSqlFromObject(obj, stripColumns = false) {
  if (!obj || typeof obj !== 'object') return obj;
  if (Array.isArray(obj)) {
    return obj.map((item) => stripSqlFromObject(item, stripColumns));
  }
  const clean = {};
  for (const [k, v] of Object.entries(obj)) {
    if (isSqlMetadataKey(k)) continue;
    if (stripColumns && String(k).toLowerCase() === 'columns') continue;
    clean[k] = v && typeof v === 'object' ? stripSqlFromObject(v, stripColumns) : v;
  }
  return clean;
}

function scrubSqlErrorText(msg) {
  if (msg === null || msg === undefined) return '';
  let text = String(msg).trim();
  if (!text) return '';
  text = text
    .replace(/\s*\(\s*Connection:\s*[^)]*?\bSQL:\s*[\s\S]*$/i, '')
    .replace(/\s*\(\s*SQL:\s*[\s\S]*$/i, '')
    .trim();
  text = text
    .replace(/\b(?:SELECT|WITH)\b[\s\S]*?\bFROM\b[\s\S]*/gi, '[SQL redacted]')
    .replace(/\b(?:INSERT\s+INTO|UPDATE\s+[`"\w.]+\s+SET|DELETE\s+FROM)\b[\s\S]*/gi, '[SQL redacted]')
    .replace(/\b(?:INNER|LEFT|RIGHT|CROSS)?\s*JOIN\s+[`"\w.]+[\s\S]*/gi, '[SQL redacted]')
    .replace(/\bWHERE\s+[`"\w.]+\s*(?:=|!=|<>|<|>|IN\b|LIKE\b|IS\b)[\s\S]*/gi, '[SQL redacted]')
    .trim();
  if (!text || /\b(SELECT|FROM|JOIN|WHERE|GROUP\s+BY|ORDER\s+BY|HAVING|UNION)\b/i.test(text)) {
    return tSafe('ai_tool_status_error', {}, 'Error');
  }
  return text;
}

function sanitizeToolArgsForView(args, allowSql) {
  if (args === undefined || args === null) return null;
  if (allowSql) return args;
  if (typeof args === 'string') return '';
  if (typeof args === 'object') return stripSqlFromObject(args, false);
  return args;
}

function sanitizeToolResultSummaryForView(summary, allowSql) {
  if (summary === undefined || summary === null) return null;
  if (allowSql) return summary;
  if (typeof summary === 'string') return '';
  if (typeof summary === 'object') return stripSqlFromObject(summary, true);
  return summary;
}

function sanitizeToolCallRecord(raw, allowSql = true) {
  if (!raw || typeof raw !== 'object') return null;
  const cleaned = { ...raw };
  if (!allowSql) {
    delete cleaned.sql;
    delete cleaned.executed_sql;
    delete cleaned.sql_summary;
    if (cleaned.arguments_preview !== undefined) {
      cleaned.arguments_preview = sanitizeToolArgsForView(cleaned.arguments_preview, false);
    }
    if (cleaned.arguments !== undefined) {
      cleaned.arguments = sanitizeToolArgsForView(cleaned.arguments, false);
    }
    if (cleaned.result_summary !== undefined) {
      cleaned.result_summary = sanitizeToolResultSummaryForView(cleaned.result_summary, false);
    }
    if (cleaned.error_message) {
      cleaned.error_message = scrubSqlErrorText(cleaned.error_message);
    }
  }
  return cleaned;
}

function normalizeMessageRecord(raw, allowSql = true) {
  if (!raw || typeof raw !== 'object') return null;
  const rawTools = Array.isArray(raw.tool_calls) ? raw.tool_calls : [];
  return {
    id: raw.id ?? null,
    localId: raw.localId || `msg_${raw.id || Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
    conversation_id: raw.conversation_id ?? null,
    role: raw.role || 'assistant',
    content: stripSpecialFences(String(raw.content ?? raw.answer ?? '')),
    reasoning: String(raw.reasoning ?? raw.thinking ?? ''),
    thinking_ms: Number(raw.thinking_ms ?? 0),
    model_id: raw.model_id || raw.model || '',
    thinking_mode: raw.thinking_mode || '',
    feedback: raw.feedback ?? null,
    reply_to_id: raw.reply_to_id ?? raw.reply_to?.id ?? null,
    reply_to: raw.reply_to || null,
    agent_run_id: raw.agent_run_id || null,
    tool_calls: rawTools.map((tc) => sanitizeToolCallRecord(tc, allowSql)).filter(Boolean),
    sql_queries: allowSql
      ? (Array.isArray(raw.sql_queries) ? raw.sql_queries : (raw.sql ? [raw.sql] : []))
      : [],
    ui_components: Array.isArray(raw.ui_components)
      ? raw.ui_components
      : (Array.isArray(raw.ui) ? raw.ui : (Array.isArray(raw.ui_blocks) ? raw.ui_blocks : [])),
    action_payload: raw.action_payload || raw.action || null,
    trigger_payload: raw.trigger_payload || raw.trigger || null,
    excel_meta: raw.excel_meta || null,
    attachments: Array.isArray(raw.attachments) ? raw.attachments : [],
    created_at: raw.created_at || new Date().toISOString(),
    isStreaming: Boolean(raw.isStreaming),
    isThinking: Boolean(raw.isThinking),
    stage: raw.stage || null,
    stageLabel: raw.stageLabel || '',
    error_message: raw.error_message
      ? (allowSql ? String(raw.error_message) : scrubSqlErrorText(raw.error_message))
      : '',
    vision_not_supported: Boolean(raw.vision_not_supported),
    available_vision_models: Array.isArray(raw.available_vision_models) ? raw.available_vision_models : [],
    thinkingCollapsed: raw.thinkingCollapsed ?? true,
  };
}

function parseStoredJson(key, fallback) {
  try {
    const raw = localStorage.getItem(key);
    if (!raw) return fallback;
    return JSON.parse(raw);
  } catch {
    return fallback;
  }
}

export const useAiChat = defineStore('aiChat', () => {
  /* ── Window & Layout State ───────────────────────── */
  const isOpen = ref(false);
  const isExpanded = ref(false);
  const sidebarOpen = ref(
    localStorage.getItem(STORAGE_SIDEBAR_KEY) !== null
      ? localStorage.getItem(STORAGE_SIDEBAR_KEY) === 'true'
      : true
  );
  const activeTab = ref('chat'); // 'chat' | 'triggers'

  const windowRect = ref(
    parseStoredJson(STORAGE_RECT_KEY, {
      x: null,
      y: null,
      width: 980,
      height: 680,
    })
  );

  const fabPosition = ref(
    parseStoredJson(STORAGE_FAB_KEY, {
      right: 26,
      bottom: 26,
    })
  );

  /* ── Models & Thinking State ─────────────────────── */
  const models = ref([]);
  const loadingModels = ref(false);
  const switchingModel = ref(false);
  const loadingModelTarget = ref('');
  const unloadingModel = ref('');
  const defaultModel = ref('lmstudio-community/Qwen3.8-27B-GGUF');
  const selectedModel = ref(localStorage.getItem(STORAGE_MODEL_KEY) || '');
  const thinkingMode = ref(localStorage.getItem(STORAGE_THINKING_KEY) || 'medium');
  const modelFeedback = ref({ show: false, message: '', color: '#42A5F5' });
  const lmOnline = ref(true);
  const serverPermissions = ref({
    select_model: null,
    view_thinking: null,
    view_sql: null,
  });

  /* ── Native Agent Tools & Execution History ──────── */
  const availableTools = ref([]);
  const toolHistory = ref([]);
  const loadingToolHistory = ref(false);

  /* ── Conversation & Message State ────────────────── */
  const incognito = ref(false);
  const conversations = ref([]);
  const loadingConversations = ref(false);
  const conversationSearch = ref('');
  const activeConversationId = ref(null);
  const loadingMessages = ref(false);
  const messages = ref([]);
  const incognitoMessages = ref([]);
  const streaming = ref(false);
  const abortController = ref(null);
  const replyToMessage = ref(null);
  const autoExecuteCrud = ref(false);
  const lastExcelData = ref(null);

  /* ── Multimodal Attachments State ────────────────── */
  const MAX_ATTACHMENTS_PER_TURN = 5;
  const MAX_IMAGES_PER_TURN = 3;
  const pendingAttachments = ref([]);
  const uploadingAttachments = ref(false);
  const attachmentError = ref('');
  const attachmentBlobCache = ref({});
  const attachmentBlobPromises = new Map();

  /* ── Multi-Select Mode ───────────────────────────── */
  const multiSelectMode = ref(false);
  const selectedMessageIds = ref([]);
  const bulkDeleting = ref(false);

  /* ── Triggers & Watchers State ───────────────────── */
  const triggers = ref([]);
  const loadingTriggers = ref(false);
  const evaluatingTriggerId = ref(null);
  const togglingTriggerId = ref(null);
  const deletingTriggerId = ref(null);
  const triggerLogs = ref({});
  const loadingTriggerLogs = ref({});
  const triggersLoadedOnce = ref(false);

  /* ── Stage 4A Mutation Safety Foundation State ────── */
  const mutationStatus = ref({
    enabled: false,
    stage: '4a_foundation_non_executable',
    execution_allowed: false,
    permissions: {},
  });
  const activeMutationProposal = ref(null);
  const mutationActionLoading = ref(false);
  const mutationActionError = ref('');

  /* ── Rule 5 Summary Snackbar State ───────────────── */
  const summarySnackbar = ref({
    show: false,
    title: '',
    subtitle: '',
    icon: 'mdi-check-circle',
    color: 'success',
    details: [],
    actor: '',
    realtime: false,
    progress: 100,
  });
  let snackbarTimer = null;

  /* ── Computed Getters ────────────────────────────── */
  const auth = () => useAuth();

  const currentMessages = computed(() =>
    incognito.value ? incognitoMessages.value : messages.value
  );

  const canSelectModel = computed(() =>
    serverPermissions.value.select_model !== null
      ? Boolean(serverPermissions.value.select_model)
      : Boolean(auth().canSelectAIModel)
  );
  const canViewThinking = computed(() =>
    serverPermissions.value.view_thinking !== null
      ? Boolean(serverPermissions.value.view_thinking)
      : Boolean(auth().canViewAIThinking)
  );
  const canViewSql = computed(() =>
    serverPermissions.value.view_sql !== null
      ? Boolean(serverPermissions.value.view_sql)
      : Boolean(auth().canViewAISql)
  );

  const currentModelObj = computed(() => {
    const id = selectedModel.value || defaultModel.value;
    return (
      models.value.find((m) => m.id === id || m.slug === id || m.key === id) ||
      models.value[0] ||
      null
    );
  });

  const currentModelSupportsVision = computed(() => Boolean(currentModelObj.value?.supports_vision));
  const visionCapableModels = computed(() => models.value.filter((m) => Boolean(m.supports_vision)));
  const hasPendingImageAttachment = computed(() => pendingAttachments.value.some((a) => a?.kind === 'image'));
  const pendingImageCount = computed(() => pendingAttachments.value.filter((a) => a?.kind === 'image').length);

  const availableThinkingModes = computed(() => {
    const m = currentModelObj.value;
    if (m && Array.isArray(m.thinking_modes) && m.thinking_modes.length > 0) {
      return m.thinking_modes;
    }
    return ['off', 'low', 'medium', 'high'];
  });

  const filteredConversations = computed(() => {
    const q = conversationSearch.value.trim().toLowerCase();
    if (!q) return conversations.value;
    return conversations.value.filter((c) =>
      String(c.title || '').toLowerCase().includes(q)
    );
  });

  const activeTriggerCount = computed(() =>
    triggers.value.filter((t) => Boolean(t.is_active)).length
  );

  const selectedCount = computed(() => selectedMessageIds.value.length);

  /* ── Layout Helpers ──────────────────────────────── */
  function saveWindowRect(rect) {
    windowRect.value = { ...rect };
    try {
      localStorage.setItem(STORAGE_RECT_KEY, JSON.stringify(windowRect.value));
    } catch {
      // ignore storage quota errors
    }
  }

  function saveFabPosition(pos) {
    fabPosition.value = { ...pos };
    try {
      localStorage.setItem(STORAGE_FAB_KEY, JSON.stringify(fabPosition.value));
    } catch {
      // ignore
    }
  }

  function toggleSidebar() {
    sidebarOpen.value = !sidebarOpen.value;
    try {
      localStorage.setItem(STORAGE_SIDEBAR_KEY, String(sidebarOpen.value));
    } catch {
      // ignore
    }
  }

  function openWidget(tab = 'chat') {
    isOpen.value = true;
    activeTab.value = tab;
    fetchModels(false);
    fetchAvailableTools();
    if (!incognito.value && conversations.value.length === 0) {
      fetchConversations();
    }
    if (tab === 'triggers' || !triggersLoadedOnce.value) {
      fetchTriggers();
    }
  }

  function closeWidget() {
    isOpen.value = false;
  }

  function toggleWidget() {
    if (isOpen.value) {
      closeWidget();
    } else {
      openWidget('chat');
    }
  }

  function setThinkingMode(mode) {
    const allowed = availableThinkingModes.value;
    const next = allowed.includes(mode) ? mode : (allowed[0] || 'off');
    thinkingMode.value = next;
    try {
      localStorage.setItem(STORAGE_THINKING_KEY, next);
    } catch {
      // ignore
    }
  }

  function toggleIncognito() {
    incognito.value = !incognito.value;
    replyToMessage.value = null;
    multiSelectMode.value = false;
    selectedMessageIds.value = [];
    if (incognito.value) {
      incognitoMessages.value = [];
    }
  }

  /* ── Rule 5 Summary Snackbar ─────────────────────── */
  function showSummarySnackbar(opts = {}) {
    if (snackbarTimer) {
      clearInterval(snackbarTimer);
      snackbarTimer = null;
    }
    summarySnackbar.value = {
      show: true,
      title: opts.title || tSafe('ai_action_success', {}, 'Action completed'),
      subtitle: opts.subtitle || '',
      icon: opts.icon || 'mdi-check-circle',
      color: opts.color || 'success',
      details: Array.isArray(opts.details) ? opts.details : [],
      actor: opts.actor || auth().user?.name || '',
      realtime: Boolean(opts.realtime),
      progress: 100,
    };

    snackbarTimer = setInterval(() => {
      if (!summarySnackbar.value.show) {
        clearInterval(snackbarTimer);
        snackbarTimer = null;
        return;
      }
      summarySnackbar.value.progress -= 1.25;
      if (summarySnackbar.value.progress <= 0) {
        summarySnackbar.value.show = false;
        clearInterval(snackbarTimer);
        snackbarTimer = null;
      }
    }, 100);
  }

  function closeSummarySnackbar() {
    summarySnackbar.value.show = false;
    if (snackbarTimer) {
      clearInterval(snackbarTimer);
      snackbarTimer = null;
    }
  }

  /* ── Models Discovery & Load ─────────────────────── */
  async function fetchModels(refresh = false) {
    loadingModels.value = true;
    try {
      const { data } = await axios.get('/api/ai/models', {
        params: refresh ? { refresh: 1 } : {},
      });
      const rawList = Array.isArray(data?.models) ? data.models : (Array.isArray(data) ? data : []);
      const clean = rawList
        .map((m, idx) => sanitizeModelEntry(m, idx))
        .filter(Boolean);

      models.value = clean;
      lmOnline.value = data?.online !== false;
      if (data?.can_select_model !== undefined) serverPermissions.value.select_model = Boolean(data.can_select_model);
      if (data?.can_view_thinking !== undefined) serverPermissions.value.view_thinking = Boolean(data.can_view_thinking);
      if (data?.can_view_sql !== undefined) serverPermissions.value.view_sql = Boolean(data.can_view_sql);
      if (data?.default_model && !isEmbeddingModelEntry(data.default_model)) {
        defaultModel.value = data.default_model;
      } else if (clean.length > 0) {
        const loadedOne = clean.find((m) => m.is_loaded);
        defaultModel.value = (loadedOne || clean[0]).id;
      }

      // Ensure selectedModel is valid & non-embedding
      const currentValid = clean.some(
        (m) => m.id === selectedModel.value || m.slug === selectedModel.value
      );
      if (!selectedModel.value || isEmbeddingModelEntry(selectedModel.value) || !currentValid) {
        const loadedOne = clean.find((m) => m.is_loaded);
        const target = (loadedOne || clean[0])?.id || defaultModel.value;
        selectedModel.value = target;
        try {
          localStorage.setItem(STORAGE_MODEL_KEY, target);
        } catch {
          // ignore
        }
      }

      if (refresh) {
        modelFeedback.value = {
          show: true,
          message: clean.length === 1
            ? tSafe('ai_models_refreshed_one', {}, 'Models refreshed (1 available)')
            : tSafe('ai_models_refreshed', { count: clean.length }, `Models refreshed (${clean.length} available)`),
          color: lmOnline.value ? '#42A5F5' : 'warning',
        };
      }
    } catch (err) {
      lmOnline.value = false;
      if (refresh) {
        modelFeedback.value = {
          show: true,
          message: err?.response?.data?.message || tSafe('ai_models_offline_fallback', {}, 'Unsloth Studio unreachable'),
          color: 'warning',
        };
      }
    } finally {
      loadingModels.value = false;
    }
  }

  async function selectAndLoadModel(modelId) {
    if (!modelId || isEmbeddingModelEntry(modelId)) return;
    if (!canSelectModel.value) return;

    const targetObj = models.value.find((m) => m.id === modelId || m.slug === modelId);
    const resolvedId = targetObj?.id || modelId;
    const prevModel = selectedModel.value;
    const prevThinkingMode = thinkingMode.value;

    const revertSelection = () => {
      selectedModel.value = prevModel;
      try {
        if (prevModel) {
          localStorage.setItem(STORAGE_MODEL_KEY, prevModel);
        } else {
          localStorage.removeItem(STORAGE_MODEL_KEY);
        }
      } catch {
        // ignore
      }
      setThinkingMode(prevThinkingMode);
    };

    selectedModel.value = resolvedId;
    try {
      localStorage.setItem(STORAGE_MODEL_KEY, resolvedId);
    } catch {
      // ignore
    }

    // Clamp thinkingMode if newly selected model doesn't support reasoning
    if (targetObj && !targetObj.supports_reasoning) {
      setThinkingMode('off');
    }

    // If already loaded, no need to show heavy loader unless server confirms
    if (targetObj?.is_loaded) {
      return;
    }

    switchingModel.value = true;
    loadingModelTarget.value = targetObj?.display_label || targetObj?.label || resolvedId;

    try {
      const { data } = await axios.post('/api/ai/models/load', { model: resolvedId }, { timeout: 300000 });
      if (data?.loaded === false || data?.ok === false) {
        revertSelection();
        modelFeedback.value = {
          show: true,
          message: data?.message || data?.error || tSafe('ai_model_load_failed', {}, 'Failed to load model'),
          color: 'error',
        };
        return;
      }
      const resolvedLoadedId = data?.model || resolvedId;
      // Update local catalog immediately, then sync live loaded/available state from backend
      models.value = models.value.map((m) => ({
        ...m,
        is_loaded: m.id === resolvedLoadedId || m.id === resolvedId,
      }));
      await fetchModels(false);
      modelFeedback.value = {
        show: true,
        message: tSafe(
          'ai_model_loaded_toast',
          { model: loadingModelTarget.value },
          `${loadingModelTarget.value} ready`
        ),
        color: 'success',
      };
    } catch (err) {
      revertSelection();
      modelFeedback.value = {
        show: true,
        message: err?.response?.data?.message || tSafe('ai_model_load_failed', {}, 'Failed to load model'),
        color: 'error',
      };
    } finally {
      switchingModel.value = false;
      loadingModelTarget.value = '';
    }
  }

  async function unloadModel(modelId) {
    if (!modelId || !canSelectModel.value || unloadingModel.value || switchingModel.value) return;

    const targetObj = models.value.find((m) => m.id === modelId || m.slug === modelId || m.key === modelId);
    const resolvedId = targetObj?.id || modelId;
    const displayLabel = targetObj?.display_label || targetObj?.label || resolvedId;

    unloadingModel.value = resolvedId;
    try {
      const { data } = await axios.post('/api/ai/models/unload', { model: resolvedId }, { timeout: 60000 });
      if (data?.ok === false) {
        modelFeedback.value = {
          show: true,
          message: data?.message || data?.error || tSafe('ai_model_unload_failed', {}, 'Failed to unload model'),
          color: 'error',
        };
        return;
      }
      models.value = models.value.map((m) => (
        m.id === resolvedId ? { ...m, is_loaded: false } : m
      ));
      await fetchModels(false);
      modelFeedback.value = {
        show: true,
        message: tSafe(
          'ai_model_unloaded',
          { model: displayLabel },
          `${displayLabel} unloaded`
        ),
        color: '#42A5F5',
      };
    } catch (err) {
      modelFeedback.value = {
        show: true,
        message: err?.response?.data?.message || tSafe('ai_model_unload_failed', {}, 'Failed to unload model'),
        color: 'error',
      };
    } finally {
      unloadingModel.value = '';
    }
  }

  /* ── Conversations CRUD ──────────────────────────── */
  async function fetchConversations() {
    loadingConversations.value = true;
    try {
      const { data } = await axios.get('/api/ai/conversations');
      const list = Array.isArray(data?.conversations) ? data.conversations : (Array.isArray(data) ? data : []);
      conversations.value = list;
    } catch (err) {
      console.warn('[aiChat] fetchConversations failed:', err);
    } finally {
      loadingConversations.value = false;
    }
  }

  function startNewChat() {
    activeConversationId.value = null;
    if (incognito.value) {
      incognitoMessages.value = [];
    } else {
      messages.value = [];
    }
    replyToMessage.value = null;
    attachmentError.value = '';
    multiSelectMode.value = false;
    selectedMessageIds.value = [];
    activeTab.value = 'chat';
  }

  async function selectConversation(conversationId) {
    if (!conversationId) return;
    if (incognito.value) {
      incognito.value = false;
    }
    activeConversationId.value = conversationId;
    activeTab.value = 'chat';
    multiSelectMode.value = false;
    selectedMessageIds.value = [];
    replyToMessage.value = null;
    attachmentError.value = '';
    loadingMessages.value = true;

    try {
      const { data } = await axios.get(`/api/ai/conversations/${conversationId}/messages`);
      const list = Array.isArray(data?.messages) ? data.messages : (Array.isArray(data) ? data : []);
      messages.value = list.map((m) => normalizeMessageRecord(m, canViewSql.value)).filter(Boolean);
    } catch (err) {
      console.warn('[aiChat] selectConversation failed:', err);
      messages.value = [];
    } finally {
      loadingMessages.value = false;
    }
  }

  async function deleteConversation(conversationId) {
    if (!conversationId) return;
    try {
      await axios.delete(`/api/ai/conversations/${conversationId}`);
      conversations.value = conversations.value.filter((c) => Number(c.id) !== Number(conversationId));
      if (Number(activeConversationId.value) === Number(conversationId)) {
        revokeAttachmentsInMessages(messages.value);
        activeConversationId.value = null;
        messages.value = [];
      }
      showSummarySnackbar({
        title: tSafe('delete_conversation', {}, 'Conversation Deleted'),
        subtitle: tSafe('ai_snackbar_conv_deleted_desc', {}, 'Conversation history removed.'),
        icon: 'mdi-delete-check-outline',
        color: '#42A5F5',
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    }
  }

  async function clearAllConversations() {
    try {
      await axios.delete('/api/ai/conversations');
      revokeAttachmentsInMessages(messages.value);
      conversations.value = [];
      activeConversationId.value = null;
      messages.value = [];
      showSummarySnackbar({
        title: tSafe('clear_all_conversations', {}, 'All Conversations Cleared'),
        subtitle: tSafe('ai_snackbar_all_conv_deleted_desc', {}, 'All saved conversations have been deleted.'),
        icon: 'mdi-broom',
        color: '#42A5F5',
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    }
  }

  /* ── Native Tools & Execution History API ────────── */
  async function fetchAvailableTools() {
    try {
      const { data } = await axios.get('/api/ai/tools');
      const list = Array.isArray(data?.tools) ? data.tools : (Array.isArray(data) ? data : []);
      availableTools.value = list;
      return list;
    } catch (err) {
      console.warn('[aiChat] fetchAvailableTools failed:', err);
      return [];
    }
  }

  async function fetchToolHistory(params = {}) {
    loadingToolHistory.value = true;
    try {
      const { data } = await axios.get('/api/ai/tool-calls', { params });
      const list = Array.isArray(data?.tool_calls)
        ? data.tool_calls
        : (Array.isArray(data?.data) ? data.data : (Array.isArray(data) ? data : []));
      toolHistory.value = list.map((tc) => sanitizeToolCallRecord(tc, canViewSql.value)).filter(Boolean);
      return data;
    } catch (err) {
      console.warn('[aiChat] fetchToolHistory failed:', err);
      return null;
    } finally {
      loadingToolHistory.value = false;
    }
  }

  function upsertToolCall(assistantMsg, incoming) {
    if (!assistantMsg || !incoming || typeof incoming !== 'object') return;
    const list = Array.isArray(assistantMsg.tool_calls) ? [...assistantMsg.tool_calls] : [];
    const cleanIncoming = sanitizeToolCallRecord(
      Object.fromEntries(Object.entries(incoming).filter(([, v]) => v !== undefined)),
      canViewSql.value
    );
    if (!cleanIncoming) return;

    let idx = -1;
    if (cleanIncoming.tool_call_id) {
      idx = list.findIndex((t) => t.tool_call_id && t.tool_call_id === cleanIncoming.tool_call_id);
    }
    if (idx < 0 && cleanIncoming.id) {
      idx = list.findIndex((t) => t.id && t.id === cleanIncoming.id);
    }
    if (idx < 0 && cleanIncoming.index !== undefined && cleanIncoming.index !== null) {
      idx = list.findIndex(
        (t) =>
          t.index !== undefined &&
          t.index === cleanIncoming.index &&
          (cleanIncoming.round_number === undefined || t.round_number === cleanIncoming.round_number)
      );
    }
    if (idx < 0 && cleanIncoming.tool_name) {
      for (let i = list.length - 1; i >= 0; i -= 1) {
        const item = list[i];
        if (
          item.tool_name === cleanIncoming.tool_name &&
          ['running', 'pending'].includes(item.status) &&
          (cleanIncoming.round_number === undefined || item.round_number === cleanIncoming.round_number)
        ) {
          idx = i;
          break;
        }
      }
    }

    if (idx >= 0) {
      list.splice(idx, 1, { ...list[idx], ...cleanIncoming });
    } else {
      list.push(cleanIncoming);
    }
    assistantMsg.tool_calls = list;
  }

  /* ── SSE Streaming Chat ──────────────────────────── */
  function stopStreaming() {
    if (abortController.value) {
      abortController.value.abort();
      abortController.value = null;
    }
    streaming.value = false;
    const targetList = incognito.value ? incognitoMessages.value : messages.value;
    const last = targetList[targetList.length - 1];
    if (last && last.role === 'assistant') {
      if (Array.isArray(last.tool_calls) && last.tool_calls.length > 0) {
        last.tool_calls = last.tool_calls.map((tc) =>
          tc && (tc.status === 'running' || tc.status === 'pending')
            ? { ...tc, status: 'aborted' }
            : tc
        );
      }
      if (last.isStreaming) {
        last.isStreaming = false;
        last.isThinking = false;
        last.stage = 'aborted';
        if (!last.content) {
          last.content = tSafe('ai_stream_aborted', {}, 'Generation stopped.');
        }
      }
    }
  }

  function applySseEvent(eventName, payload, userMsg, assistantMsg) {
    if (!payload && eventName !== 'thinking_done' && eventName !== 'done') return;

    const data = typeof payload === 'object' && payload !== null ? payload : { delta: String(payload ?? '') };

    switch (eventName) {
      case 'meta': {
        if (data.conversation_id && !incognito.value) {
          activeConversationId.value = data.conversation_id;
          userMsg.conversation_id = data.conversation_id;
          assistantMsg.conversation_id = data.conversation_id;
        }
        if (data.user_message_id) userMsg.id = data.user_message_id;
        if (data.assistant_message_id) assistantMsg.id = data.assistant_message_id;
        if (data.agent_run_id) assistantMsg.agent_run_id = data.agent_run_id;
        if (data.model) assistantMsg.model_id = data.model;
        if (data.thinking_mode) assistantMsg.thinking_mode = data.thinking_mode;
        if (Array.isArray(data.attachments)) {
          userMsg.attachments = data.attachments;
        }
        if (Array.isArray(data.available_tools)) {
          availableTools.value = data.available_tools;
        }
        if (data.permissions && typeof data.permissions === 'object') {
          if (data.permissions.select_model !== undefined) serverPermissions.value.select_model = Boolean(data.permissions.select_model);
          if (data.permissions.view_thinking !== undefined) serverPermissions.value.view_thinking = Boolean(data.permissions.view_thinking);
          if (data.permissions.view_sql !== undefined) serverPermissions.value.view_sql = Boolean(data.permissions.view_sql);
        }
        break;
      }

      case 'stage': {
        const st = data.stage || data.name || '';
        assistantMsg.stage = st;
        assistantMsg.stageLabel = data.label || data.message || '';
        if (st === 'thinking') {
          assistantMsg.isThinking = true;
        } else if (st === 'synthesizing' || st === 'answering' || st === 'running_tools') {
          assistantMsg.isThinking = false;
        }
        if (st === 'loading_model') {
          switchingModel.value = true;
          loadingModelTarget.value = data.model_label || data.model || selectedModel.value;
        } else if (switchingModel.value) {
          switchingModel.value = false;
          loadingModelTarget.value = '';
        }
        break;
      }

      case 'tool_start': {
        if (switchingModel.value) {
          switchingModel.value = false;
          loadingModelTarget.value = '';
        }
        assistantMsg.isThinking = false;
        assistantMsg.stage = 'running_tools';
        assistantMsg.stageLabel = data.label || data.stage_label || '';
        upsertToolCall(assistantMsg, {
          tool_call_id: data.tool_call_id ?? null,
          id: data.id ?? null,
          index: data.index ?? null,
          tool_name: data.tool_name || data.name || '',
          round_number: data.round_number !== undefined ? Number(data.round_number) : 1,
          status: 'running',
          arguments_preview: sanitizeToolArgsForView(
            data.arguments_preview ?? data.arguments ?? null,
            canViewSql.value
          ),
        });
        break;
      }

      case 'tool_result': {
        assistantMsg.isThinking = false;
        upsertToolCall(assistantMsg, {
          tool_call_id: data.tool_call_id ?? null,
          id: data.id ?? null,
          index: data.index ?? null,
          tool_name: data.tool_name || data.name || '',
          round_number: data.round_number !== undefined ? Number(data.round_number) : undefined,
          status: data.status || (data.error_message ? 'error' : 'success'),
          permission_granted: data.permission_granted !== undefined ? Boolean(data.permission_granted) : undefined,
          row_count: data.row_count !== undefined && data.row_count !== null ? Number(data.row_count) : null,
          duration_ms: data.duration_ms !== undefined && data.duration_ms !== null ? Number(data.duration_ms) : null,
          result_summary: sanitizeToolResultSummaryForView(data.result_summary ?? null, canViewSql.value),
          error_message: data.error_message ?? null,
        });
        break;
      }

      case 'sql': {
        if (!canViewSql.value) break;
        const entry = data.query || data.sql || data;
        if (entry) {
          assistantMsg.sql_queries = [...(assistantMsg.sql_queries || []), entry];
        }
        break;
      }

      case 'thinking_delta': {
        if (switchingModel.value) {
          switchingModel.value = false;
          loadingModelTarget.value = '';
        }
        assistantMsg.isThinking = true;
        assistantMsg.stage = 'thinking';
        if (canViewThinking.value) {
          const chunk = data.delta ?? data.text ?? '';
          if (chunk) {
            assistantMsg.reasoning = `${assistantMsg.reasoning || ''}${chunk}`;
            assistantMsg.thinkingCollapsed = false;
          }
        }
        if (data.elapsed_ms !== undefined) {
          assistantMsg.thinking_ms = Number(data.elapsed_ms);
        }
        break;
      }

      case 'thinking_done': {
        assistantMsg.isThinking = false;
        assistantMsg.stage = 'answering';
        if (data.elapsed_ms !== undefined) {
          assistantMsg.thinking_ms = Number(data.elapsed_ms);
        }
        break;
      }

      case 'answer_delta': {
        if (switchingModel.value) {
          switchingModel.value = false;
          loadingModelTarget.value = '';
        }
        assistantMsg.isThinking = false;
        assistantMsg.stage = 'answering';
        const chunk = data.delta ?? data.text ?? '';
        if (chunk) {
          assistantMsg.content = stripSpecialFences(`${assistantMsg.content || ''}${chunk}`, false);
        }
        break;
      }

      case 'answer': {
        assistantMsg.isThinking = false;
        assistantMsg.stage = 'answering';
        const fullText = data.content ?? data.answer ?? data.text ?? '';
        if (fullText) {
          assistantMsg.content = stripSpecialFences(String(fullText));
        }
        break;
      }

      case 'ui':
      case 'ui_components':
      case 'ui_blocks': {
        const list = Array.isArray(data)
          ? data
          : (Array.isArray(data.ui_components)
            ? data.ui_components
            : (Array.isArray(data.components)
              ? data.components
              : (Array.isArray(data.ui_blocks) ? data.ui_blocks : (data.type ? [data] : []))));
        if (list.length > 0) {
          assistantMsg.ui_components = [...(assistantMsg.ui_components || []), ...list];
        }
        break;
      }

      case 'action':
      case 'action_payload': {
        const act = data.action_payload || data.action || data;
        assistantMsg.action_payload = act;
        const sb = act?.snackbar || act?.summary_snackbar;
        if ((act?.status === 'executed' || act?.executed) && sb) {
          showSummarySnackbar({
            title: sb.title || tSafe('ai_action_success', {}, 'AI Operation Executed'),
            subtitle: act.message || sb.subtitle || '',
            icon: sb.icon || 'mdi-check-decagram',
            color: sb.color || '#42A5F5',
            actor: sb.actor_name,
            realtime: true,
            details: [
              sb.table ? { label: tSafe('ai_crud_target_table', {}, 'Table'), value: sb.table, icon: 'mdi-table' } : null,
              sb.affected_count !== undefined ? { label: tSafe('affected_rows', {}, 'Affected Rows'), value: String(sb.affected_count), icon: 'mdi-layers-triple' } : null,
              Number(sb.total_weight || 0) > 0 ? { label: tSafe('total_weight', {}, 'Total Weight'), value: `${sb.total_weight} Kg`, icon: 'mdi-weight-kilogram' } : null,
              Number(sb.total_price || 0) > 0 ? { label: tSafe('total_price', {}, 'Total Price'), value: `${sb.total_price} Dh`, icon: 'mdi-cash' } : null,
            ].filter(Boolean),
          });
          emitModelChangesFromAction(act);
        }
        break;
      }

      case 'trigger':
      case 'trigger_payload': {
        const trig = data.trigger_payload || data.trigger || data;
        assistantMsg.trigger_payload = trig;
        if (trig && trig.id) {
          upsertLocalTrigger(trig);
          showSummarySnackbar({
            title: tSafe('ai_trigger_created_title', {}, 'AI Trigger Created'),
            subtitle: trig.title || trig.natural_prompt || '',
            icon: 'mdi-bell-ring-outline',
            color: '#42A5F5',
            details: [
              { label: tSafe('ai_trigger_scope', {}, 'Scope'), value: trig.scope || 'daily', icon: 'mdi-calendar-clock' },
              { label: tSafe('ai_trigger_threshold', {}, 'Threshold'), value: `${trig.operator || '>='} ${trig.threshold}`, icon: 'mdi-gauge' },
            ],
          });
        }
        break;
      }

      case 'done': {
        assistantMsg.isStreaming = false;
        assistantMsg.isThinking = false;
        assistantMsg.stage = data.aborted ? 'aborted' : 'done';
        switchingModel.value = false;
        loadingModelTarget.value = '';
        if (assistantMsg.content) {
          assistantMsg.content = stripSpecialFences(assistantMsg.content);
        }
        const resolvedRunId = data.agent_run_id || data.message?.agent_run_id || null;
        if (resolvedRunId) {
          assistantMsg.agent_run_id = resolvedRunId;
        }
        if (data.message && typeof data.message === 'object') {
          const srv = normalizeMessageRecord(data.message, canViewSql.value);
          if (srv) {
            assistantMsg.id = srv.id ?? assistantMsg.id;
            assistantMsg.created_at = srv.created_at || assistantMsg.created_at;
            if (srv.agent_run_id) assistantMsg.agent_run_id = srv.agent_run_id;
            if (srv.content && !assistantMsg.content) assistantMsg.content = srv.content;
            if (srv.reasoning && !assistantMsg.reasoning && canViewThinking.value) assistantMsg.reasoning = srv.reasoning;
            if (srv.thinking_ms) assistantMsg.thinking_ms = srv.thinking_ms;
            if (srv.sql_queries?.length && canViewSql.value) assistantMsg.sql_queries = srv.sql_queries;
            if (srv.ui_components?.length && !assistantMsg.ui_components?.length) assistantMsg.ui_components = srv.ui_components;
            if (srv.action_payload && !assistantMsg.action_payload) assistantMsg.action_payload = srv.action_payload;
            if (srv.trigger_payload && !assistantMsg.trigger_payload) assistantMsg.trigger_payload = srv.trigger_payload;
          }
        }
        const rawDoneTools = Array.isArray(data.tool_calls) && data.tool_calls.length > 0
          ? data.tool_calls
          : (Array.isArray(data.message?.tool_calls) && data.message.tool_calls.length > 0
            ? data.message.tool_calls
            : null);
        if (rawDoneTools) {
          assistantMsg.tool_calls = rawDoneTools
            .map((tc) => sanitizeToolCallRecord(tc, canViewSql.value))
            .filter(Boolean);
        } else if (Array.isArray(assistantMsg.tool_calls) && assistantMsg.tool_calls.length > 0) {
          assistantMsg.tool_calls = assistantMsg.tool_calls.map((tc) =>
            tc && (tc.status === 'running' || tc.status === 'pending')
              ? { ...tc, status: data.aborted ? 'aborted' : 'success' }
              : tc
          );
        }
        if (data.conversation && !incognito.value) {
          upsertConversation(data.conversation);
        }
        if (data.user_message_id) userMsg.id = data.user_message_id;
        if (data.assistant_message_id) assistantMsg.id = data.assistant_message_id;
        break;
      }

      case 'error': {
        assistantMsg.isStreaming = false;
        assistantMsg.isThinking = false;
        assistantMsg.stage = 'error';
        switchingModel.value = false;
        loadingModelTarget.value = '';
        if (Array.isArray(assistantMsg.tool_calls) && assistantMsg.tool_calls.length > 0) {
          assistantMsg.tool_calls = assistantMsg.tool_calls.map((tc) =>
            tc && (tc.status === 'running' || tc.status === 'pending')
              ? { ...tc, status: 'error' }
              : tc
          );
        }
        if (data.vision_not_supported) {
          assistantMsg.vision_not_supported = true;
          assistantMsg.available_vision_models = Array.isArray(data.available_vision_models)
            ? data.available_vision_models
            : [];
        }
        const errText = data.message || data.error || tSafe('an_error_occurred', {}, 'An error occurred');
        assistantMsg.error_message = canViewSql.value ? String(errText) : scrubSqlErrorText(errText);
        break;
      }

      default:
        break;
    }
  }

  function upsertConversation(conv) {
    if (!conv || !conv.id) return;
    const idx = conversations.value.findIndex((c) => Number(c.id) === Number(conv.id));
    if (idx >= 0) {
      conversations.value.splice(idx, 1, { ...conversations.value[idx], ...conv });
    } else {
      conversations.value.unshift(conv);
    }
  }

  /* ── Multimodal Attachment Actions ───────────────── */
  function revokeAttachmentBlob(uuid) {
    if (!uuid || !attachmentBlobCache.value[uuid]) return;
    try {
      URL.revokeObjectURL(attachmentBlobCache.value[uuid]);
    } catch {
      // ignore revoke error
    }
    const next = { ...attachmentBlobCache.value };
    delete next[uuid];
    attachmentBlobCache.value = next;
  }

  function revokeAttachmentsInMessages(msgList) {
    if (!Array.isArray(msgList)) return;
    for (const msg of msgList) {
      const atts = Array.isArray(msg?.attachments) ? msg.attachments : [];
      for (const att of atts) {
        if (att?.uuid) {
          revokeAttachmentBlob(String(att.uuid));
        }
      }
    }
  }

  function resetUserSessionState() {
    for (const uuid of Object.keys(attachmentBlobCache.value || {})) {
      revokeAttachmentBlob(uuid);
    }
    attachmentBlobPromises.clear();
    pendingAttachments.value = [];
    uploadingAttachments.value = false;
    attachmentError.value = '';
    messages.value = [];
    incognitoMessages.value = [];
    conversations.value = [];
    activeConversationId.value = null;
    toolHistory.value = [];
    replyToMessage.value = null;
    lastExcelData.value = null;
    selectedMessageIds.value = [];
    multiSelectMode.value = false;
    mutationStatus.value = {
      enabled: false,
      stage: '4a_foundation_non_executable',
      execution_allowed: false,
      permissions: {},
    };
    activeMutationProposal.value = null;
    mutationActionLoading.value = false;
    mutationActionError.value = '';
  }

  async function loadAttachmentPreviewUrl(attachment) {
    if (!attachment || attachment.kind !== 'image' || !attachment.uuid) return null;
    const uuid = String(attachment.uuid);
    if (attachmentBlobCache.value[uuid]) {
      return attachmentBlobCache.value[uuid];
    }
    if (attachmentBlobPromises.has(uuid)) {
      return attachmentBlobPromises.get(uuid);
    }

    const url = attachment.preview_url || `/api/ai/attachments/${encodeURIComponent(uuid)}/preview`;
    const promise = axios
      .get(url, { responseType: 'blob' })
      .then((res) => {
        const objUrl = URL.createObjectURL(res.data);
        attachmentBlobCache.value = { ...attachmentBlobCache.value, [uuid]: objUrl };
        return objUrl;
      })
      .catch(() => null)
      .finally(() => {
        attachmentBlobPromises.delete(uuid);
      });

    attachmentBlobPromises.set(uuid, promise);
    return promise;
  }

  async function downloadAttachment(attachment) {
    if (!attachment?.uuid) return;
    const uuid = String(attachment.uuid);
    const url = attachment.download_url || `/api/ai/attachments/${encodeURIComponent(uuid)}/download`;
    try {
      const res = await axios.get(url, { responseType: 'blob' });
      const blobUrl = URL.createObjectURL(res.data);
      const link = document.createElement('a');
      link.href = blobUrl;
      link.download = attachment.original_name || `attachment-${uuid}`;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      setTimeout(() => {
        try {
          URL.revokeObjectURL(blobUrl);
        } catch {
          // ignore
        }
      }, 1500);
    } catch (err) {
      attachmentError.value = err?.response?.data?.message || tSafe('ai_attachment_upload_failed', {}, 'Failed to download file');
    }
  }

  async function uploadAttachments(fileList) {
    const incoming = Array.from(fileList || []).filter(Boolean);
    if (incoming.length === 0) return [];

    attachmentError.value = '';
    if (pendingAttachments.value.length >= MAX_ATTACHMENTS_PER_TURN) {
      attachmentError.value = tSafe(
        'ai_attachment_max_files',
        { max: MAX_ATTACHMENTS_PER_TURN },
        `Maximum ${MAX_ATTACHMENTS_PER_TURN} files per message.`
      );
      return [];
    }

    const uploaded = [];
    uploadingAttachments.value = true;
    try {
      for (const file of incoming) {
        if (pendingAttachments.value.length >= MAX_ATTACHMENTS_PER_TURN) {
          attachmentError.value = tSafe(
            'ai_attachment_max_files',
            { max: MAX_ATTACHMENTS_PER_TURN },
            `Maximum ${MAX_ATTACHMENTS_PER_TURN} files per message.`
          );
          break;
        }
        const fd = new FormData();
        fd.append('file', file);
        if (!incognito.value && activeConversationId.value) {
          fd.append('conversation_id', String(activeConversationId.value));
        }
        fd.append('incognito', incognito.value ? '1' : '0');

        const { data } = await axios.post('/api/ai/attachments', fd, {
          headers: { 'Content-Type': 'multipart/form-data' },
        });
        if (data?.ok && data?.attachment) {
          const att = data.attachment;
          if (!pendingAttachments.value.some((p) => p.uuid === att.uuid)) {
            pendingAttachments.value.push(att);
          }
          uploaded.push(att);
          if (att.kind === 'image') {
            loadAttachmentPreviewUrl(att);
          }
        }
      }

      if (uploaded.length > 0) {
        const currentImages = pendingAttachments.value.filter((a) => a.kind === 'image').length;
        if (currentImages > MAX_IMAGES_PER_TURN) {
          attachmentError.value = tSafe(
            'ai_attachment_max_files',
            { max: MAX_IMAGES_PER_TURN },
            `Maximum ${MAX_IMAGES_PER_TURN} images per turn.`
          );
        }
        showSummarySnackbar({
          title: tSafe('ai_attachment_uploaded_title', {}, 'File Uploaded'),
          subtitle: uploaded.map((u) => u.original_name).join(', '),
          icon: 'mdi-paperclip-check',
          color: '#42A5F5',
        });
      }
    } catch (err) {
      attachmentError.value = err?.response?.data?.message
        || tSafe('ai_attachment_upload_failed', {}, 'Failed to upload file');
    } finally {
      uploadingAttachments.value = false;
    }

    return uploaded;
  }

  async function removePendingAttachment(uuid, deleteOnServer = true) {
    if (!uuid) return;
    const item = pendingAttachments.value.find((a) => a.uuid === uuid);
    pendingAttachments.value = pendingAttachments.value.filter((a) => a.uuid !== uuid);
    revokeAttachmentBlob(uuid);

    if (deleteOnServer) {
      try {
        await axios.delete(`/api/ai/attachments/${encodeURIComponent(uuid)}`);
        showSummarySnackbar({
          title: tSafe('ai_attachment_removed_title', {}, 'Attachment Removed'),
          subtitle: item?.original_name || uuid,
          icon: 'mdi-paperclip-remove',
          color: '#42A5F5',
        });
      } catch {
        // ignore best-effort cleanup error
      }
    }
  }

  function clearPendingAttachments(deleteOnServer = false) {
    const items = [...pendingAttachments.value];
    pendingAttachments.value = [];
    attachmentError.value = '';
    for (const item of items) {
      if (!item?.uuid) continue;
      revokeAttachmentBlob(item.uuid);
      if (deleteOnServer) {
        axios.delete(`/api/ai/attachments/${encodeURIComponent(item.uuid)}`).catch(() => {});
      }
    }
  }

  async function sendMessage({ text, excelData = null, excelMeta = null, attachmentUuids = null, attachments = null, autoExecute = null } = {}) {
    const cleanText = String(text || '').trim();
    const turnAttachments = Array.isArray(attachments) ? [...attachments] : [...pendingAttachments.value];
    const turnAttachmentUuids = Array.isArray(attachmentUuids)
      ? attachmentUuids.filter(Boolean)
      : turnAttachments.map((a) => a?.uuid).filter(Boolean);

    if (!cleanText && !excelData && turnAttachmentUuids.length === 0) return;
    if (streaming.value) return;

    const restoredDrafts = [...turnAttachments];
    pendingAttachments.value = [];
    attachmentError.value = '';

    const targetList = incognito.value ? incognitoMessages.value : messages.value;
    const replySnapshot = replyToMessage.value
      ? {
          id: replyToMessage.value.id,
          role: replyToMessage.value.role,
          content: String(replyToMessage.value.content || '').slice(0, 180),
          created_at: replyToMessage.value.created_at,
        }
      : null;

    const userMsg = normalizeMessageRecord({
      id: null,
      conversation_id: incognito.value ? null : activeConversationId.value,
      role: 'user',
      content: cleanText,
      reply_to_id: replySnapshot?.id ?? null,
      reply_to: replySnapshot,
      excel_meta: excelMeta,
      attachments: turnAttachments,
      model_id: selectedModel.value,
      created_at: new Date().toISOString(),
    });

    const assistantMsg = normalizeMessageRecord({
      id: null,
      conversation_id: incognito.value ? null : activeConversationId.value,
      role: 'assistant',
      content: '',
      reasoning: '',
      thinking_ms: 0,
      model_id: selectedModel.value,
      thinking_mode: thinkingMode.value,
      reply_to_id: null,
      created_at: new Date().toISOString(),
      isStreaming: true,
      isThinking: thinkingMode.value !== 'off',
      stage: thinkingMode.value !== 'off' ? 'thinking' : 'answering',
      thinkingCollapsed: false,
    });

    targetList.push(userMsg);
    targetList.push(assistantMsg);

    // Get reactive proxies inside targetList so mutations trigger immediate re-renders
    const reactiveUserMsg = targetList[targetList.length - 2];
    const reactiveAssistantMsg = targetList[targetList.length - 1];

    replyToMessage.value = null;
    streaming.value = true;
    activeTab.value = 'chat';

    const controller = new AbortController();
    abortController.value = controller;

    try {
      const token = localStorage.getItem('token') || auth().token || '';
      const socketId = typeof window !== 'undefined' && window.Echo?.socketId ? window.Echo.socketId() : null;
      const headers = {
        'Content-Type': 'application/json',
        Accept: 'text/event-stream',
        'X-Requested-With': 'XMLHttpRequest',
      };
      if (token) headers.Authorization = `Bearer ${token}`;
      if (socketId) headers['X-Socket-Id'] = socketId;

      const bodyPayload = {
        message: cleanText,
        conversation_id: incognito.value ? null : activeConversationId.value,
        model: selectedModel.value || defaultModel.value,
        thinking_mode: thinkingMode.value,
        incognito: incognito.value,
        reply_to_id: replySnapshot?.id ?? null,
        auto_execute: autoExecute ?? autoExecuteCrud.value,
        lang: i18n?.global?.locale?.value || localStorage.getItem('language') || 'en',
      };

      if (excelData) {
        bodyPayload.excel_data = excelData;
        lastExcelData.value = excelData;
      }
      if (excelMeta) bodyPayload.excel_meta = excelMeta;
      if (turnAttachmentUuids.length > 0) {
        bodyPayload.attachment_uuids = turnAttachmentUuids;
      }

      const response = await fetch('/api/ai/chat/stream', {
        method: 'POST',
        headers,
        body: JSON.stringify(bodyPayload),
        signal: controller.signal,
      });

      if (!response.ok) {
        let errMessage = `HTTP ${response.status}`;
        let errJson = null;
        try {
          errJson = await response.json();
          errMessage = errJson?.message || errMessage;
        } catch {
          // ignore non-json error body
        }
        if (errJson?.vision_not_supported) {
          if (pendingAttachments.value.length === 0 && restoredDrafts.length > 0) {
            pendingAttachments.value = restoredDrafts;
          }
          applySseEvent(
            'error',
            {
              message: errMessage,
              vision_not_supported: true,
              available_vision_models: errJson.available_vision_models || [],
            },
            reactiveUserMsg,
            reactiveAssistantMsg
          );
          return;
        }
        throw new Error(errMessage);
      }

      if (!response.body) {
        const json = await response.json();
        applySseEvent('done', { message: json.message || json, conversation: json.conversation }, reactiveUserMsg, reactiveAssistantMsg);
        return;
      }

      const reader = response.body.getReader();
      const decoder = new TextDecoder('utf-8');
      let buffer = '';
      let currentEvent = 'message';
      let currentDataLines = [];

      const flushFrame = () => {
        if (currentDataLines.length === 0) {
          currentEvent = 'message';
          return;
        }
        const rawData = currentDataLines.join('\n').trim();
        currentDataLines = [];
        if (!rawData || rawData === '[DONE]') {
          currentEvent = 'message';
          return;
        }
        let parsed = rawData;
        try {
          parsed = JSON.parse(rawData);
        } catch {
          // plain string delta
        }
        const evt = currentEvent === 'message' && parsed && typeof parsed === 'object' && parsed.event
          ? parsed.event
          : currentEvent;
        applySseEvent(evt, parsed, reactiveUserMsg, reactiveAssistantMsg);
        currentEvent = 'message';
      };

      while (true) {
        const { value, done } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true });

        const lines = buffer.split(/\r?\n/);
        buffer = lines.pop() ?? '';

        for (const line of lines) {
          if (line === '') {
            flushFrame();
          } else if (line.startsWith('event:')) {
            currentEvent = line.slice(6).trim();
          } else if (line.startsWith('data:')) {
            currentDataLines.push(line.slice(5).trimStart());
          }
        }
      }

      if (buffer.trim()) {
        if (buffer.startsWith('data:')) {
          currentDataLines.push(buffer.slice(5).trimStart());
        }
      }
      flushFrame();

      if (reactiveAssistantMsg.vision_not_supported && pendingAttachments.value.length === 0 && restoredDrafts.length > 0) {
        pendingAttachments.value = restoredDrafts;
      }

      if (!incognito.value && activeConversationId.value) {
        fetchConversations();
      }
    } catch (err) {
      if (err?.name !== 'AbortError') {
        applySseEvent(
          'error',
          { message: err?.message || tSafe('ai_streaming_failed', {}, 'Streaming failed') },
          reactiveUserMsg,
          reactiveAssistantMsg
        );
      }
    } finally {
      reactiveAssistantMsg.isStreaming = false;
      reactiveAssistantMsg.isThinking = false;
      if (
        !reactiveAssistantMsg.stage
        || reactiveAssistantMsg.stage === 'thinking'
        || reactiveAssistantMsg.stage === 'answering'
        || reactiveAssistantMsg.stage === 'running_tools'
      ) {
        reactiveAssistantMsg.stage = 'done';
      }
      if (Array.isArray(reactiveAssistantMsg.tool_calls) && reactiveAssistantMsg.tool_calls.length > 0) {
        reactiveAssistantMsg.tool_calls = reactiveAssistantMsg.tool_calls.map((tc) =>
          tc && (tc.status === 'running' || tc.status === 'pending')
            ? { ...tc, status: 'aborted' }
            : tc
        );
      }
      switchingModel.value = false;
      loadingModelTarget.value = '';
      streaming.value = false;
      abortController.value = null;
    }
  }

  /* ── Message Actions: Feedback, Delete, Bulk Delete ─ */
  async function submitFeedback(message, value) {
    if (!message) return;
    const next = message.feedback === value ? null : value;
    const prev = message.feedback;
    message.feedback = next;

    if (!message.id || incognito.value) return;

    try {
      await axios.post(`/api/ai/messages/${message.id}/feedback`, { feedback: next });
    } catch (err) {
      message.feedback = prev;
      console.warn('[aiChat] submitFeedback failed:', err);
    }
  }

  function setReplyTarget(message) {
    replyToMessage.value = message;
  }

  function clearReplyTarget() {
    replyToMessage.value = null;
  }

  async function deleteMessage(message) {
    if (!message) return;
    const targetList = incognito.value ? incognitoMessages : messages;

    if (!message.id || incognito.value) {
      revokeAttachmentsInMessages([message]);
      targetList.value = targetList.value.filter((m) => m.localId !== message.localId);
      selectedMessageIds.value = selectedMessageIds.value.filter((id) => id !== (message.id || message.localId));
      showSummarySnackbar({
        title: tSafe('ai_snackbar_msg_deleted_title', {}, 'Message Deleted'),
        subtitle: tSafe('ai_snackbar_msg_deleted_desc', {}, 'Message removed from conversation.'),
        icon: 'mdi-delete-check',
        color: '#42A5F5',
      });
      return;
    }

    try {
      await axios.delete(`/api/ai/messages/${message.id}`);
      revokeAttachmentsInMessages([message]);
      targetList.value = targetList.value.filter((m) => Number(m.id) !== Number(message.id));
      selectedMessageIds.value = selectedMessageIds.value.filter((id) => Number(id) !== Number(message.id));
      showSummarySnackbar({
        title: tSafe('ai_snackbar_msg_deleted_title', {}, 'Message Deleted'),
        subtitle: tSafe('ai_snackbar_msg_deleted_desc', {}, 'Message deleted from conversation.'),
        icon: 'mdi-delete-check',
        color: '#42A5F5',
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    }
  }

  function toggleMultiSelect() {
    multiSelectMode.value = !multiSelectMode.value;
    if (!multiSelectMode.value) {
      selectedMessageIds.value = [];
    }
  }

  function toggleMessageSelection(message) {
    const key = message?.id || message?.localId;
    if (!key) return;
    const idx = selectedMessageIds.value.indexOf(key);
    if (idx >= 0) {
      selectedMessageIds.value.splice(idx, 1);
    } else {
      selectedMessageIds.value.push(key);
    }
  }

  function selectAllMessages() {
    const allKeys = currentMessages.value.map((m) => m.id || m.localId).filter(Boolean);
    if (selectedMessageIds.value.length === allKeys.length) {
      selectedMessageIds.value = [];
    } else {
      selectedMessageIds.value = allKeys;
    }
  }

  async function bulkDeleteSelectedMessages() {
    if (selectedMessageIds.value.length === 0) return;
    const targetList = incognito.value ? incognitoMessages : messages;
    const keysToDelete = [...selectedMessageIds.value];

    if (incognito.value) {
      const keySet = new Set(keysToDelete);
      targetList.value = targetList.value.filter((m) => !keySet.has(m.id || m.localId));
      selectedMessageIds.value = [];
      multiSelectMode.value = false;
      showSummarySnackbar({
        title: tSafe('ai_snackbar_bulk_deleted_title', {}, 'Messages Deleted'),
        subtitle: tSafe('ai_snackbar_bulk_deleted_desc', { count: keysToDelete.length }, `${keysToDelete.length} message(s) removed.`),
        icon: 'mdi-delete-sweep-outline',
        color: '#42A5F5',
        details: [
          { label: tSafe('deleted_count', {}, 'Deleted Count'), value: String(keysToDelete.length), icon: 'mdi-counter' },
        ],
      });
      return;
    }

    const dbIds = keysToDelete.filter((k) => typeof k === 'number' || /^\d+$/.test(String(k))).map(Number);
    const localOnlySet = new Set(keysToDelete.filter((k) => !dbIds.includes(Number(k))));

    bulkDeleting.value = true;
    try {
      let deletedCount = localOnlySet.size;
      if (dbIds.length > 0) {
        const { data } = await axios.post('/api/ai/messages/bulk-delete', {
          ids: dbIds,
          conversation_id: activeConversationId.value,
        });
        deletedCount += Number(data?.deleted_count ?? dbIds.length);
      }

      const dbIdSet = new Set(dbIds);
      const removedMsgs = targetList.value.filter(
        (m) => (m.id ? dbIdSet.has(Number(m.id)) : localOnlySet.has(m.localId))
      );
      revokeAttachmentsInMessages(removedMsgs);
      targetList.value = targetList.value.filter(
        (m) => !(m.id ? dbIdSet.has(Number(m.id)) : localOnlySet.has(m.localId))
      );
      selectedMessageIds.value = [];
      multiSelectMode.value = false;

      showSummarySnackbar({
        title: tSafe('ai_snackbar_bulk_deleted_title', {}, 'Messages Deleted'),
        subtitle: tSafe('ai_snackbar_bulk_deleted_desc', { count: deletedCount }, `${deletedCount} message(s) deleted.`),
        icon: 'mdi-delete-sweep-outline',
        color: '#42A5F5',
        details: [
          { label: tSafe('deleted_count', {}, 'Deleted Count'), value: String(deletedCount), icon: 'mdi-counter' },
        ],
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    } finally {
      bulkDeleting.value = false;
    }
  }

  /* ── CRUD Action Execution ───────────────────────── */
  function emitModelChangesFromAction(actionResult) {
    const modelName = actionResult?.model_name || actionResult?.model;
    if (!modelName) return;
    const ids = Array.isArray(actionResult?.affected_ids) ? actionResult.affected_ids : [];
    const affectedCount = Number(actionResult?.affected_count ?? ids.length ?? 0);
    mitt.emit('model-changed', {
      model: modelName,
      action: actionResult?.operation === 'delete' ? 'deleted' : (actionResult?.operation === 'insert' ? 'created' : 'updated'),
      record_id: ids.length === 1 ? Number(ids[0]) : Number(actionResult?.record_id || 0),
      record_data: actionResult?.record_data || { is_bulk_summary: affectedCount > 1, affected_ids: ids },
      _local: true,
    });
  }

  async function executeAction(message) {
    if (!message || !message.action_payload) return;
    const action = message.action_payload;
    const spec = (action.spec && typeof action.spec === 'object') ? action.spec : action;
    action.executing = true;
    try {
      const payload = {
        action: spec,
        message_id: message.id,
      };
      if (spec.from_excel && lastExcelData.value) {
        payload.excel_data = lastExcelData.value;
      }
      const { data } = await axios.post('/api/ai/actions/execute', payload);

      const affected = Number(data?.affected_count ?? data?.affected_rows ?? 1);
      const sb = data?.snackbar || data?.summary_snackbar || {};
      message.action_payload = {
        ...action,
        ...data,
        status: data?.permission_denied ? 'unauthorized' : (data?.ok === false ? 'failed' : 'executed'),
        executing: false,
        affected_count: affected,
      };

      if (!data?.permission_denied && data?.ok !== false) {
        emitModelChangesFromAction({ ...action, ...data, affected_count: affected });
      }

      const op = String(action.operation || data?.operation || 'update').toLowerCase();
      const titleKey = op === 'insert'
        ? 'ai_snackbar_title_insert'
        : (op === 'delete' ? 'ai_snackbar_title_delete' : 'ai_snackbar_title_update');

      showSummarySnackbar({
        title: tSafe(titleKey, {}, sb.title || 'AI Operation Executed'),
        subtitle: data?.message || action.summary || '',
        icon: sb.icon || (op === 'delete' ? 'mdi-delete-check' : 'mdi-check-decagram'),
        color: sb.color || (op === 'delete' ? '#EF5350' : '#42A5F5'),
        actor: sb.actor_name,
        realtime: true,
        details: [
          {
            label: tSafe('ai_crud_target_table', {}, 'Table'),
            value: data?.table || action.table || '',
            icon: 'mdi-table',
          },
          {
            label: tSafe('affected_rows', {}, 'Affected Rows'),
            value: String(affected),
            icon: 'mdi-layers-triple',
          },
          Number(data?.total_weight || sb.total_weight || 0) > 0
            ? { label: tSafe('total_weight', {}, 'Total Weight'), value: `${data?.total_weight ?? sb.total_weight} Kg`, icon: 'mdi-weight-kilogram' }
            : null,
          Number(data?.total_price || sb.total_price || 0) > 0
            ? { label: tSafe('total_price', {}, 'Total Price'), value: `${data?.total_price ?? sb.total_price} Dh`, icon: 'mdi-cash' }
            : null,
        ].filter((d) => d && d.value),
      });
    } catch (err) {
      const status = err?.response?.status;
      const errData = err?.response?.data || {};
      message.action_payload = {
        ...action,
        executing: false,
        status: (status === 403 || errData.permission_denied) ? 'unauthorized' : 'failed',
        error_message: errData.message || err?.message || tSafe('ai_crud_failed_title', {}, 'Operation Failed'),
        required_permission: errData.required_permission || action.required_permission,
      };

      showSummarySnackbar({
        title: (status === 403 || errData.permission_denied)
          ? tSafe('ai_crud_unauthorized_title', {}, 'Permission Denied')
          : tSafe('ai_crud_failed_title', {}, 'Operation Failed'),
        subtitle: message.action_payload.error_message,
        icon: 'mdi-shield-alert-outline',
        color: 'error',
      });
    }
  }

  function cancelAction(message) {
    if (!message || !message.action_payload) return;
    message.action_payload = {
      ...message.action_payload,
      status: 'cancelled',
    };
  }

  /* ── Stage 4A Mutation Safety Foundation Actions ─── */
  async function fetchMutationStatus() {
    try {
      const { data } = await axios.get('/api/ai/mutations/status');
      mutationStatus.value = {
        enabled: Boolean(data?.enabled),
        stage: String(data?.stage || '4a_foundation_non_executable'),
        execution_allowed: Boolean(data?.execution_allowed),
        permissions: (data?.permissions && typeof data.permissions === 'object') ? data.permissions : {},
      };
      return mutationStatus.value;
    } catch (err) {
      console.warn('[aiChat] fetchMutationStatus failed:', err);
      return mutationStatus.value;
    }
  }

  function openMutationPreview(proposal) {
    mutationActionError.value = '';
    activeMutationProposal.value = proposal ? { ...proposal } : null;
  }

  function closeMutationPreview() {
    activeMutationProposal.value = null;
    mutationActionLoading.value = false;
    mutationActionError.value = '';
  }

  async function confirmMutationProposal(uuid, { proposal_hash, acknowledged, challenge_phrase } = {}) {
    if (!uuid) return { ok: false };
    mutationActionLoading.value = true;
    mutationActionError.value = '';
    try {
      const payload = {
        proposal_hash: proposal_hash ?? activeMutationProposal.value?.proposal_hash ?? '',
        acknowledged: Boolean(acknowledged),
      };
      if (challenge_phrase !== undefined && challenge_phrase !== null && String(challenge_phrase).trim() !== '') {
        payload.challenge_phrase = String(challenge_phrase).trim();
      }
      const { data } = await axios.post(`/api/ai/mutations/proposals/${encodeURIComponent(uuid)}/confirm`, payload);
      const updatedProposal = data?.proposal || (activeMutationProposal.value
        ? { ...activeMutationProposal.value, status: 'confirmed', executable: false }
        : null);
      if (updatedProposal) {
        activeMutationProposal.value = updatedProposal;
      }

      const sb = data?.snackbar || {};
      const modLabel = updatedProposal?.module_key || sb.module_key || '';
      const actionLabel = updatedProposal?.action_name || sb.action_name || '';
      const targetCount = updatedProposal?.target_count ?? sb.target_count;
      showSummarySnackbar({
        title: sb.title || tSafe('ai_mutation_snackbar_confirmed_title', {}, 'Safety Preview Confirmed (Non-Executable)'),
        subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_snackbar_confirmed_desc', {}, 'Stage 4A confirmation recorded in audit log. No database writes were performed.'),
        icon: sb.icon || 'mdi-shield-check-outline',
        color: sb.color || '#42A5F5',
        actor: sb.actor_name || sb.actor || auth().user?.name || '',
        realtime: Boolean(sb.realtime),
        details: Array.isArray(sb.details) && sb.details.length > 0
          ? sb.details
          : [
              modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
              actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
              targetCount !== undefined ? { label: tSafe('ai_mutation_target_count', {}, 'Targets'), value: String(targetCount), icon: 'mdi-layers-triple-outline' } : null,
              data?.audit_ref ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(data.audit_ref), icon: 'mdi-file-document-check-outline' } : null,
            ].filter(Boolean),
      });

      return data;
    } catch (err) {
      const errData = err?.response?.data || {};
      const errMsg = errData.message || err?.message || tSafe('ai_mutation_confirm_failed', {}, 'Failed to confirm mutation preview');
      mutationActionError.value = errMsg;
      if (errData.proposal && typeof errData.proposal === 'object') {
        activeMutationProposal.value = errData.proposal;
      }
      showSummarySnackbar({
        title: tSafe('ai_mutation_snackbar_error_title', {}, 'Safety Preview Blocked'),
        subtitle: errMsg,
        icon: 'mdi-shield-alert-outline',
        color: 'error',
      });
      return { ok: false, message: errMsg, status: err?.response?.status, data: errData };
    } finally {
      mutationActionLoading.value = false;
    }
  }

  async function cancelMutationProposal(uuid, reason = '') {
    if (!uuid) return { ok: false };
    mutationActionLoading.value = true;
    mutationActionError.value = '';
    try {
      const cleanReason = String(reason || '').trim();
      const { data } = await axios.post(`/api/ai/mutations/proposals/${encodeURIComponent(uuid)}/cancel`, {
        reason: cleanReason || undefined,
      });
      const updatedProposal = data?.proposal || (activeMutationProposal.value
        ? { ...activeMutationProposal.value, status: 'cancelled', cancellation_reason: cleanReason }
        : null);
      if (updatedProposal) {
        activeMutationProposal.value = updatedProposal;
      }

      const sb = data?.snackbar || {};
      const modLabel = updatedProposal?.module_key || sb.module_key || '';
      const actionLabel = updatedProposal?.action_name || sb.action_name || '';
      showSummarySnackbar({
        title: sb.title || tSafe('ai_mutation_snackbar_cancelled_title', {}, 'Mutation Proposal Cancelled'),
        subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_snackbar_cancelled_desc', {}, 'Proposal cancelled safely. No database writes were performed.'),
        icon: sb.icon || 'mdi-cancel',
        color: sb.color || 'warning',
        actor: sb.actor_name || sb.actor || auth().user?.name || '',
        realtime: Boolean(sb.realtime),
        details: Array.isArray(sb.details) && sb.details.length > 0
          ? sb.details
          : [
              modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
              actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
              data?.audit_ref ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(data.audit_ref), icon: 'mdi-file-document-check-outline' } : null,
            ].filter(Boolean),
      });

      return data;
    } catch (err) {
      const errData = err?.response?.data || {};
      const errMsg = errData.message || err?.message || tSafe('ai_mutation_cancel_failed', {}, 'Failed to cancel mutation proposal');
      mutationActionError.value = errMsg;
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: errMsg,
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return { ok: false, message: errMsg, status: err?.response?.status, data: errData };
    } finally {
      mutationActionLoading.value = false;
    }
  }

  /* ── Triggers & Watchers CRUD ────────────────────── */
  function upsertLocalTrigger(trigger) {
    if (!trigger || !trigger.id) return;
    const idx = triggers.value.findIndex((t) => Number(t.id) === Number(trigger.id));
    if (idx >= 0) {
      triggers.value.splice(idx, 1, { ...triggers.value[idx], ...trigger });
    } else {
      triggers.value.unshift(trigger);
    }
  }

  async function fetchTriggers() {
    loadingTriggers.value = true;
    try {
      const { data } = await axios.get('/api/ai/triggers');
      const list = Array.isArray(data?.triggers) ? data.triggers : (Array.isArray(data) ? data : []);
      triggers.value = list;
      triggersLoadedOnce.value = true;
    } catch (err) {
      console.warn('[aiChat] fetchTriggers failed:', err);
    } finally {
      loadingTriggers.value = false;
    }
  }

  async function createTrigger(payload) {
    try {
      const { data } = await axios.post('/api/ai/triggers', payload);
      const created = data?.trigger || data;
      if (created?.id) upsertLocalTrigger(created);
      showSummarySnackbar({
        title: tSafe('ai_trigger_created_title', {}, 'AI Trigger Created'),
        subtitle: created?.title || payload?.title || '',
        icon: 'mdi-bell-plus-outline',
        color: '#42A5F5',
        realtime: true,
        details: [
          { label: tSafe('ai_trigger_scope', {}, 'Scope'), value: created?.scope || 'daily', icon: 'mdi-calendar-clock' },
          { label: tSafe('ai_trigger_threshold', {}, 'Threshold'), value: `${created?.operator || '>='} ${created?.threshold}`, icon: 'mdi-gauge' },
        ],
      });
      return created;
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return null;
    }
  }

  async function toggleTrigger(trigger) {
    if (!trigger?.id) return;
    togglingTriggerId.value = trigger.id;
    try {
      const nextActive = !trigger.is_active;
      const { data } = await axios.patch(`/api/ai/triggers/${trigger.id}`, { is_active: nextActive });
      const updated = data?.trigger || { ...trigger, is_active: nextActive };
      upsertLocalTrigger(updated);
      showSummarySnackbar({
        title: nextActive
          ? tSafe('ai_trigger_resumed_title', {}, 'Trigger Activated')
          : tSafe('ai_trigger_paused_title', {}, 'Trigger Paused'),
        subtitle: updated.title || trigger.title,
        icon: nextActive ? 'mdi-play-circle-outline' : 'mdi-pause-circle-outline',
        color: nextActive ? '#42A5F5' : 'warning',
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    } finally {
      togglingTriggerId.value = null;
    }
  }

  async function evaluateTrigger(trigger) {
    if (!trigger?.id) return;
    evaluatingTriggerId.value = trigger.id;
    try {
      const { data } = await axios.post(`/api/ai/triggers/${trigger.id}/evaluate`);
      if (data?.trigger) {
        upsertLocalTrigger(data.trigger);
      } else {
        await fetchTriggers();
      }
      if (triggerLogs.value[trigger.id]) {
        fetchTriggerLogs(trigger.id);
      }
      const matched = Boolean(data?.matched ?? data?.triggered);
      showSummarySnackbar({
        title: matched
          ? tSafe('ai_trigger_fired_title', {}, 'Trigger Condition Met!')
          : tSafe('ai_trigger_evaluated_title', {}, 'Trigger Evaluated'),
        subtitle: data?.message || trigger.title,
        icon: matched ? 'mdi-bell-ring' : 'mdi-radar',
        color: matched ? 'warning' : '#42A5F5',
        details: [
          {
            label: tSafe('ai_trigger_current_value', {}, 'Current Value'),
            value: String(data?.measured_value ?? data?.trigger?.last_value ?? 0),
            icon: 'mdi-chart-line',
          },
          {
            label: tSafe('ai_trigger_threshold', {}, 'Threshold'),
            value: `${trigger.operator} ${trigger.threshold}`,
            icon: 'mdi-gauge',
          },
        ],
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    } finally {
      evaluatingTriggerId.value = null;
    }
  }

  async function deleteTrigger(trigger) {
    if (!trigger?.id) return;
    deletingTriggerId.value = trigger.id;
    try {
      await axios.delete(`/api/ai/triggers/${trigger.id}`);
      triggers.value = triggers.value.filter((t) => Number(t.id) !== Number(trigger.id));
      delete triggerLogs.value[trigger.id];
      showSummarySnackbar({
        title: tSafe('ai_trigger_deleted_title', {}, 'Trigger Deleted'),
        subtitle: trigger.title || '',
        icon: 'mdi-delete-check',
        color: '#EF5350',
      });
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
    } finally {
      deletingTriggerId.value = null;
    }
  }

  async function fetchTriggerLogs(triggerId) {
    if (!triggerId) return;
    loadingTriggerLogs.value = { ...loadingTriggerLogs.value, [triggerId]: true };
    try {
      const { data } = await axios.get(`/api/ai/triggers/${triggerId}/logs`);
      const logs = Array.isArray(data?.logs) ? data.logs : (Array.isArray(data) ? data : []);
      triggerLogs.value = { ...triggerLogs.value, [triggerId]: logs };
    } catch (err) {
      console.warn('[aiChat] fetchTriggerLogs failed:', err);
    } finally {
      loadingTriggerLogs.value = { ...loadingTriggerLogs.value, [triggerId]: false };
    }
  }

  function handleRealtimeEvent(wsData) {
    if (!wsData) return;
    const model = wsData.model;
    const rd = (wsData.record_data && typeof wsData.record_data === 'object') ? wsData.record_data : {};

    if (model === 'AiTriggerAlert') {
      const trigId = Number(rd.trigger_id || wsData.record_id || 0);
      if (trigId && triggersLoadedOnce.value) {
        fetchTriggers();
        if (triggerLogs.value[trigId]) fetchTriggerLogs(trigId);
      }
      showSummarySnackbar({
        title: rd.title || tSafe('ai_trigger_fired_title', {}, 'AI Trigger Alert'),
        subtitle: rd.message || '',
        icon: 'mdi-robot-excited-outline',
        color: 'warning',
        actor: wsData.user_name || tSafe('ai_assistant', {}, 'AI Assistant'),
        realtime: true,
        details: [
          rd.current_value !== undefined
            ? { label: tSafe('ai_trigger_current_value', {}, 'Current'), value: `${rd.current_value}${rd.unit ? ' ' + rd.unit : ''}`, icon: 'mdi-chart-line' }
            : null,
          rd.threshold !== undefined
            ? { label: tSafe('ai_trigger_threshold', {}, 'Threshold'), value: `${rd.threshold}${rd.unit ? ' ' + rd.unit : ''}`, icon: 'mdi-gauge' }
            : null,
        ].filter(Boolean),
      });
    } else if (model === 'AiTrigger') {
      if (wsData.action === 'deleted') {
        triggers.value = triggers.value.filter((t) => Number(t.id) !== Number(wsData.record_id));
      } else if (rd && rd.id) {
        upsertLocalTrigger(rd);
      } else if (triggersLoadedOnce.value) {
        fetchTriggers();
      }
    } else if (model === 'AiMutationProposal') {
      if (rd?.uuid && activeMutationProposal.value?.uuid === rd.uuid) {
        activeMutationProposal.value = { ...activeMutationProposal.value, ...rd };
      }
      if (!wsData._local && wsData.snackbar) {
        showSummarySnackbar({
          ...wsData.snackbar,
          actor: wsData.user_name || wsData.snackbar.actor || '',
          realtime: true,
        });
      }
    } else if ((model === 'Role' || model === 'User') && !wsData._local) {
      fetchModels(false);
      fetchAvailableTools();
      fetchMutationStatus();
    }
  }

  return {
    // Window & layout state
    isOpen,
    isExpanded,
    sidebarOpen,
    activeTab,
    windowRect,
    fabPosition,
    // Models & thinking
    models,
    loadingModels,
    switchingModel,
    loadingModelTarget,
    unloadingModel,
    defaultModel,
    selectedModel,
    thinkingMode,
    modelFeedback,
    lmOnline,
    // Native Agent Tools
    availableTools,
    toolHistory,
    loadingToolHistory,
    // Conversations & messages
    incognito,
    conversations,
    loadingConversations,
    conversationSearch,
    activeConversationId,
    loadingMessages,
    messages,
    incognitoMessages,
    currentMessages,
    streaming,
    replyToMessage,
    autoExecuteCrud,
    // Multimodal Attachments
    pendingAttachments,
    uploadingAttachments,
    attachmentError,
    attachmentBlobCache,
    // Multi-select
    multiSelectMode,
    selectedMessageIds,
    selectedCount,
    bulkDeleting,
    // Triggers
    triggers,
    loadingTriggers,
    evaluatingTriggerId,
    togglingTriggerId,
    deletingTriggerId,
    triggerLogs,
    loadingTriggerLogs,
    activeTriggerCount,
    // Stage 4A Mutation Safety Foundation
    mutationStatus,
    activeMutationProposal,
    mutationActionLoading,
    mutationActionError,
    // Summary snackbar
    summarySnackbar,
    // Getters
    canSelectModel,
    canViewThinking,
    canViewSql,
    currentModelObj,
    currentModelSupportsVision,
    visionCapableModels,
    hasPendingImageAttachment,
    pendingImageCount,
    availableThinkingModes,
    filteredConversations,
    // Actions
    saveWindowRect,
    saveFabPosition,
    toggleSidebar,
    openWidget,
    closeWidget,
    toggleWidget,
    setThinkingMode,
    toggleIncognito,
    showSummarySnackbar,
    closeSummarySnackbar,
    fetchModels,
    fetchAvailableTools,
    fetchToolHistory,
    selectAndLoadModel,
    unloadModel,
    fetchConversations,
    startNewChat,
    selectConversation,
    deleteConversation,
    clearAllConversations,
    sendMessage,
    uploadAttachments,
    removePendingAttachment,
    clearPendingAttachments,
    loadAttachmentPreviewUrl,
    downloadAttachment,
    resetUserSessionState,
    stopStreaming,
    submitFeedback,
    setReplyTarget,
    clearReplyTarget,
    deleteMessage,
    toggleMultiSelect,
    toggleMessageSelection,
    selectAllMessages,
    bulkDeleteSelectedMessages,
    executeAction,
    cancelAction,
    fetchMutationStatus,
    openMutationPreview,
    closeMutationPreview,
    confirmMutationProposal,
    cancelMutationProposal,
    fetchTriggers,
    createTrigger,
    toggleTrigger,
    evaluateTrigger,
    deleteTrigger,
    fetchTriggerLogs,
    handleRealtimeEvent,
  };
});
