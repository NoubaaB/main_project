import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import axios from 'axios';
import i18n from '@/plugins/i18n';
import mitt from '@/plugins/mitt';
import { useAuth } from '@/stores/Auth';
import { useOnlineUsers } from '@/stores/OnlineUsers';
import { useWebPush } from '@/stores/WebPush';
import { useWarehouse } from '@/stores/Warehouse';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge';
import { normalizeYmd } from '@/utils/wsTablePatch';
import { stripLeakedToolCallXml } from '@/utils/aiContentSanitizer';
import { resolveSafeExportUrl } from '@/utils/aiComponentCompiler';
import { parseContentDispositionFilename, parseBlobErrorPayload } from '@/stores/AccountingFec';

const DATA_ENTRY_TABLE_TO_MODEL = Object.freeze({
  fortnight_activities: 'FortnightActivity',
  charges: 'Charge',
  production: 'Production',
  productions: 'Production',
  shippings: 'Shipping',
  supplier_invoices: 'SupplierInvoice',
  client_invoices: 'ClientInvoice',
  supplier_payments: 'SupplierPayment',
  client_payments: 'ClientPayment',
  clients: 'Client',
  suppliers: 'Supplier',
  categories: 'Category',
  workforces: 'Workforce',
  teams: 'Team',
  workforce_movements: 'WorkforceMovement',
  detail_inventories: 'DetailInventory',
  warehouse_transfers: 'WarehouseTransfer',
  banks: 'BankName',
  bank_names: 'BankName',
  static_charges: 'StaticCharge',
  sections: 'Section',
  corporals: 'Corporal',
  spare_parts: 'SparePart',
  spare_part_categories: 'SparePartCategory',
  warehouses: 'Warehouse',
  warehouse_categories: 'WarehouseCategory',
  fish_types: 'FishType',
  fish_families: 'FishFamily',
  fish_process_types: 'FishProcessType',
  package_types: 'PackageType',
  guano_types: 'GuanoType',
  charge_categories: 'ChargeCategory',
  fisheries: 'Fishery',
  origins: 'Origin',
  ships: 'Ship',
  trucks: 'Truck',
});

const AI_MODULE_KEY_TO_MODEL = Object.freeze({
  charges: 'Charge',
  production: 'Production',
  shippings: 'Shipping',
  spare_parts: 'SparePart',
  workforce: 'FortnightActivity',
  fortnight: 'FortnightActivity',
  supplier_invoices: 'SupplierInvoice',
  client_invoices: 'ClientInvoice',
  supplier_payments: 'SupplierPayment',
  client_payments: 'ClientPayment',
});

const IMAGE_EXTRACTION_MODULE_ACCENTS = Object.freeze({
  charges: '#42A5F5',
  shippings: '#4643a0',
  production: '#00897B',
  fortnight: '#42A5F5',
  supplier_invoices: '#E65100',
  client_invoices: '#00838F',
  supplier_payments: '#E65100',
  client_payments: '#00838F',
});

function resolveTrashModelName(proposal, responseData = null) {
  const rs = responseData?.realtime_sync || responseData?.execution_result?.realtime_sync || responseData?.result?.realtime_sync || null;
  const directModel =
    rs?.model_name
    || rs?.model
    || responseData?.model_name
    || proposal?.model_name
    || proposal?.model
    || proposal?.preview_summary?.model_name
    || proposal?.execution_result?.model_name
    || proposal?.normalized_payload?.model_name
    || '';
  if (directModel && typeof directModel === 'string') {
    return directModel.trim().split(/[\\/]/).pop();
  }
  const rawEntity = String(
    rs?.entity
    || responseData?.entity
    || proposal?.entity
    || proposal?.preview_summary?.entity
    || proposal?.normalized_payload?.entity
    || proposal?.target_table
    || ''
  ).trim().toLowerCase();
  if (!rawEntity) return '';
  const cleanEntity = rawEntity.includes('.') ? rawEntity.split('.').pop().trim() : rawEntity;
  return DATA_ENTRY_TABLE_TO_MODEL[cleanEntity] || AI_MODULE_KEY_TO_MODEL[cleanEntity] || '';
}

function resolveDataEntryModelName(batch) {
  if (!batch || typeof batch !== 'object') return '';
  if (batch.model_name && typeof batch.model_name === 'string') {
    return batch.model_name.trim().split(/[\\/]/).pop();
  }
  let rawTable = String(batch.target_table || '').trim().toLowerCase();
  if (rawTable.includes('.')) {
    rawTable = rawTable.split('.').pop().trim();
  }
  return DATA_ENTRY_TABLE_TO_MODEL[rawTable] || '';
}

function resolveDataEntryDomainAction(batch, { isRollback = false } = {}) {
  const st = String(batch?.status || '').toLowerCase();
  if (isRollback || st === 'rolled_back' || Number(batch?.rolled_back_count || 0) > 0) {
    return 'deleted';
  }
  const inserted = Number(batch?.inserted_count || 0);
  const updated = Number(batch?.updated_count || 0);
  if (inserted > 0 && updated === 0) return 'created';
  if (updated > 0 || inserted > 0) return 'updated';
  return 'refresh';
}

function resolveProposalDomainAction(proposal) {
  const actionName = String(proposal?.action_name || '').toLowerCase();
  const opType = String(proposal?.operation_type || '').toLowerCase();
  if (actionName.includes('restore') || opType === 'restore') {
    return 'created';
  }
  if (actionName.includes('cancel') || actionName.includes('delete') || opType === 'delete' || opType === 'soft_delete') {
    return 'deleted';
  }
  if (actionName.includes('create') || opType === 'create' || opType === 'insert') {
    return 'created';
  }
  return 'updated';
}

function extractPositionalDateSyncMeta({ recordData = null, responseData = null, batch = null, proposal = null } = {}) {
  const dateSet = new Set();
  const monthSet = new Set();
  const wfSet = new Set();
  let datesTruncated = false;

  const addDate = (raw) => {
    const ymd = normalizeYmd(raw);
    if (ymd && /^\d{4}-\d{2}-\d{2}$/.test(ymd)) {
      dateSet.add(ymd);
      monthSet.add(ymd.slice(0, 7));
    }
  };

  const inspect = (obj, { allowSingleDate = false } = {}) => {
    if (!obj || typeof obj !== 'object' || Array.isArray(obj)) return;

    if (obj.affected_dates_truncated === true) {
      datesTruncated = true;
    }

    if (Array.isArray(obj.affected_dates)) {
      for (const d of obj.affected_dates) addDate(d);
    }

    if (allowSingleDate) {
      if (obj.date) addDate(obj.date);
      if (obj.old_date) addDate(obj.old_date);
    }

    if (Array.isArray(obj.affected_months)) {
      for (const m of obj.affected_months) {
        const s = String(m || '').trim();
        if (/^\d{4}-\d{2}$/.test(s)) monthSet.add(s);
      }
    }

    if (Array.isArray(obj.workforce_ids)) {
      for (const id of obj.workforce_ids) {
        const n = Number(id);
        if (Number.isInteger(n) && n > 0) wfSet.add(n);
      }
    }

    if (obj.workforce_id !== undefined && obj.workforce_id !== null) {
      const n = Number(obj.workforce_id);
      if (Number.isInteger(n) && n > 0) wfSet.add(n);
    }
  };

  const inspectContainer = (src, { allowSingleDate = false } = {}) => {
    if (!src || typeof src !== 'object') return;
    inspect(src, { allowSingleDate });
    if (src.realtime_sync && typeof src.realtime_sync === 'object') {
      inspect(src.realtime_sync, { allowSingleDate: true });
    }
    if (src.execution_result && typeof src.execution_result === 'object') {
      inspect(src.execution_result, { allowSingleDate: true });
      if (src.execution_result.realtime_sync && typeof src.execution_result.realtime_sync === 'object') {
        inspect(src.execution_result.realtime_sync, { allowSingleDate: true });
      }
    }
    if (src.result && typeof src.result === 'object') {
      inspect(src.result, { allowSingleDate: true });
      if (src.result.realtime_sync && typeof src.result.realtime_sync === 'object') {
        inspect(src.result.realtime_sync, { allowSingleDate: true });
      }
    }
    if (src.summary && typeof src.summary === 'object') {
      inspect(src.summary, { allowSingleDate: false });
    }
    if (src.summary_meta && typeof src.summary_meta === 'object') {
      inspect(src.summary_meta, { allowSingleDate: false });
    }
    if (src.meta && typeof src.meta === 'object') {
      inspect(src.meta, { allowSingleDate: false });
    }
    if (src.preview_summary && typeof src.preview_summary === 'object') {
      inspect(src.preview_summary, { allowSingleDate: false });
    }
  };

  inspectContainer(recordData, { allowSingleDate: true });
  inspectContainer(responseData, { allowSingleDate: false });
  inspectContainer(batch, { allowSingleDate: false });
  inspectContainer(proposal, { allowSingleDate: false });

  const allDates = Array.from(dateSet).sort();
  if (allDates.length > 31) {
    datesTruncated = true;
  }
  const cappedDates = allDates.slice(0, 31);
  const cappedMonths = Array.from(monthSet).sort().slice(0, 12);
  const cappedWorkforceIds = Array.from(wfSet).slice(0, 30);

  return {
    ...(cappedDates.length > 0 || datesTruncated
      ? { affected_dates: cappedDates, affected_dates_truncated: datesTruncated }
      : {}),
    ...(cappedMonths.length > 0 ? { affected_months: cappedMonths } : {}),
    ...(cappedWorkforceIds.length > 0 ? { workforce_ids: cappedWorkforceIds } : {}),
  };
}

const STORAGE_RECT_KEY = 'jupiter_ai_window_rect_v3';
const STORAGE_FAB_KEY = 'jupiter_ai_fab_pos_v3';
const STORAGE_THINKING_KEY = 'jupiter_ai_thinking_mode_v3';
const STORAGE_MODEL_THINKING_KEY = 'jupiter_ai_model_thinking_v1';
const STORAGE_MODEL_KEY = 'jupiter_ai_selected_model_v3';
const STORAGE_SIDEBAR_KEY = 'jupiter_ai_sidebar_open_v3';

const EMBEDDING_MODEL_RE = /(?:embedding|embeddings|\bembed\b|nomic|(?:^|[\/_.-])bge[-_]?|(?:^|[\/_.-])e5[-_]?|rerank|minilm)/i;
const INTERNAL_ENGINE_LABEL_RE = /\bstudio\b/i;

const CANONICAL_THINKING_ORDER = Object.freeze([
  'off',
  'none',
  'on',
  'minimal',
  'low',
  'medium',
  'high',
  'xhigh',
  'max',
]);

const THINKING_OFF_SET = new Set(['off', 'none']);

const THINKING_MODE_META = Object.freeze({
  off: { value: 'off', label_key: 'thinking_off', short_label_key: 'ai_thinking_short_off', description_key: '', is_off: true },
  none: { value: 'none', label_key: 'thinking_none', short_label_key: 'ai_thinking_short_none', description_key: '', is_off: true },
  on: { value: 'on', label_key: 'thinking_on', short_label_key: 'ai_thinking_short_on', description_key: '', is_off: false },
  minimal: { value: 'minimal', label_key: 'thinking_minimal', short_label_key: 'ai_thinking_short_minimal', description_key: '', is_off: false },
  low: { value: 'low', label_key: 'thinking_low', short_label_key: 'ai_thinking_short_low', description_key: '', is_off: false },
  medium: { value: 'medium', label_key: 'thinking_medium', short_label_key: 'ai_thinking_short_medium', description_key: '', is_off: false },
  high: { value: 'high', label_key: 'thinking_high', short_label_key: 'ai_thinking_short_high', description_key: '', is_off: false },
  xhigh: { value: 'xhigh', label_key: 'thinking_xhigh', short_label_key: 'ai_thinking_short_xhigh', description_key: '', is_off: false },
  max: { value: 'max', label_key: 'thinking_max', short_label_key: 'ai_thinking_short_max', description_key: '', is_off: false },
});

const THINKING_CLOSENESS_MAP = Object.freeze({
  off: ['off', 'none', 'minimal', 'low', 'on', 'medium', 'high', 'xhigh', 'max'],
  none: ['none', 'off', 'minimal', 'low', 'on', 'medium', 'high', 'xhigh', 'max'],
  on: ['on', 'medium', 'low', 'high', 'minimal', 'xhigh', 'max'],
  minimal: ['minimal', 'low', 'on', 'medium', 'off', 'none', 'high', 'xhigh', 'max'],
  low: ['low', 'minimal', 'on', 'medium', 'high', 'xhigh', 'max'],
  medium: ['medium', 'on', 'high', 'low', 'minimal', 'xhigh', 'max'],
  high: ['high', 'xhigh', 'max', 'on', 'medium', 'low', 'minimal'],
  xhigh: ['xhigh', 'max', 'high', 'on', 'medium', 'low', 'minimal'],
  max: ['max', 'xhigh', 'high', 'on', 'medium', 'low', 'minimal'],
});

function sanitizeWhiteLabelTag(rawTag, raw = {}) {
  const cleaned = String(rawTag || '').trim();
  if (cleaned && !INTERNAL_ENGINE_LABEL_RE.test(cleaned)) {
    return cleaned;
  }
  return raw?.supports_vision ? 'VLM' : 'LLM';
}

function sanitizeDisplayLabel(rawLabel, fallback = '') {
  const s = String(rawLabel || '').trim();
  if (!s) return fallback;
  if (s.includes('/')) {
    return s.slice(s.lastIndexOf('/') + 1).trim() || fallback;
  }
  return s;
}

export function normalizeModelThinkingProfile(raw = {}) {
  const backendOptsByVal = new Map();
  if (Array.isArray(raw.thinking_mode_options)) {
    for (const opt of raw.thinking_mode_options) {
      if (!opt || typeof opt !== 'object') continue;
      const val = String(opt.value || '').trim().toLowerCase();
      if (!val) continue;
      backendOptsByVal.set(val, opt);
    }
  }

  let rawModes = [];
  if (Array.isArray(raw.thinking_modes) && raw.thinking_modes.length > 0) {
    rawModes = raw.thinking_modes;
  } else if (backendOptsByVal.size > 0) {
    rawModes = Array.from(backendOptsByVal.keys());
  } else if (Array.isArray(raw.reasoning_effort_options) && raw.reasoning_effort_options.length > 0) {
    rawModes = raw.reasoning_effort_options;
  } else {
    rawModes = raw.supports_reasoning === false ? ['off'] : ['off', 'low', 'medium', 'high'];
  }

  const seen = new Set();
  const normalized = [];
  for (const entry of rawModes) {
    const val = String(entry || '').trim().toLowerCase();
    if (!val || seen.has(val)) continue;
    seen.add(val);
    normalized.push(val);
  }

  // Sort known canonical levels cleanly while keeping any unexpected custom value at the end
  normalized.sort((a, b) => {
    const ia = CANONICAL_THINKING_ORDER.indexOf(a);
    const ib = CANONICAL_THINKING_ORDER.indexOf(b);
    if (ia !== -1 && ib !== -1) return ia - ib;
    if (ia !== -1) return -1;
    if (ib !== -1) return 1;
    return a.localeCompare(b);
  });

  let modes = normalized.length > 0 ? normalized : ['off'];
  const explicitlyUnsupported = raw.supports_reasoning === false;
  if (explicitlyUnsupported) {
    const offOnly = modes.filter((m) => THINKING_OFF_SET.has(m));
    modes = offOnly.length > 0 ? [offOnly[0]] : ['off'];
  }

  const rawDefault = String(raw.default_thinking_mode || '').trim().toLowerCase();
  const flaggedDefault = Array.from(backendOptsByVal.values()).find((o) => o.is_default === true)?.value;
  let defaultMode = '';
  if (rawDefault && modes.includes(rawDefault)) {
    defaultMode = rawDefault;
  } else if (flaggedDefault && modes.includes(String(flaggedDefault).toLowerCase())) {
    defaultMode = String(flaggedDefault).toLowerCase();
  } else {
    defaultMode =
      ['medium', 'on', 'low', 'high', 'minimal', 'off', 'none'].find((m) => modes.includes(m))
      || modes[0]
      || 'off';
  }

  const options = modes.map((val) => {
    const backendOpt = backendOptsByVal.get(val);
    const meta = THINKING_MODE_META[val] || {
      value: val,
      label_key: `thinking_${val}`,
      short_label_key: `ai_thinking_short_${val}`,
      description_key: '',
      is_off: THINKING_OFF_SET.has(val),
    };
    const isOff = backendOpt?.is_off !== undefined ? Boolean(backendOpt.is_off) : Boolean(meta.is_off);
    return {
      value: val,
      label_key: String(backendOpt?.label_key || meta.label_key),
      short_label_key: String(backendOpt?.short_label_key || meta.short_label_key),
      description_key: String(backendOpt?.description_key || meta.description_key || ''),
      is_off: isOff,
      is_default: backendOpt?.is_default !== undefined ? Boolean(backendOpt.is_default) : (val === defaultMode),
      reasoning_effort:
        backendOpt?.reasoning_effort !== undefined
          ? backendOpt.reasoning_effort
          : (isOff ? null : val),
    };
  });

  const hasActiveMode = options.some((o) => !o.is_off);
  const supportsReasoning = !explicitlyUnsupported && hasActiveMode;
  const effortOptions = Array.isArray(raw.reasoning_effort_options) && raw.reasoning_effort_options.length > 0
    ? raw.reasoning_effort_options.map((v) => String(v || '').trim().toLowerCase()).filter(Boolean)
    : options.filter((o) => !o.is_off).map((o) => o.reasoning_effort || o.value);

  return {
    supports_reasoning: supportsReasoning,
    thinking_modes: modes,
    thinking_mode_options: options,
    default_thinking_mode: defaultMode,
    reasoning_effort_options: effortOptions,
  };
}

export function resolveClosestThinkingMode(desiredMode, allowedModes, defaultMode = null) {
  const allowed = Array.isArray(allowedModes)
    ? allowedModes.map((m) => String(m || '').trim().toLowerCase()).filter(Boolean)
    : [];
  if (allowed.length === 0) return 'off';

  const desired = String(desiredMode || '').trim().toLowerCase();
  if (desired && allowed.includes(desired)) return desired;

  const chain = THINKING_CLOSENESS_MAP[desired] || [];
  for (const candidate of chain) {
    if (allowed.includes(candidate)) return candidate;
  }

  const def = String(defaultMode || '').trim().toLowerCase();
  if (def && allowed.includes(def)) return def;

  return allowed[0];
}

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
    const thinkingProfile = normalizeModelThinkingProfile({ supports_reasoning: true });
    return {
      id,
      key: id,
      slug,
      name: slug,
      label: slug,
      display_label: slug,
      is_loaded: false,
      ...thinkingProfile,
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
  const displayLabel = sanitizeDisplayLabel(
    raw.display_label || raw.display_name || raw.label || raw.name || slug || `AI Model ${index + 1}`,
    slug || `AI Model ${index + 1}`
  );
  const thinkingProfile = normalizeModelThinkingProfile(raw);

  return {
    ...raw,
    id,
    key: String(raw.key || id),
    slug,
    name: sanitizeDisplayLabel(raw.name || displayLabel, displayLabel),
    label: sanitizeDisplayLabel(raw.label || displayLabel, displayLabel),
    display_label: displayLabel,
    is_loaded: Boolean(
      raw.is_loaded
      || raw.loaded === true
      || raw.status?.value === 'loaded'
      || (Array.isArray(raw.loaded_instances) && raw.loaded_instances.length > 0)
      || raw.state === 'loaded'
    ),
    ...thinkingProfile,
    supports_vision: Boolean(raw.supports_vision),
    supports_tools: Boolean(raw.supports_tools),
    capabilities_detected: Boolean(raw.capabilities_detected),
    max_context_length: raw.max_context_length ?? raw.native_context_length ?? raw.context_length ?? null,
    quantization: raw.quantization || raw.quant || '',
    params_string: raw.params_string || raw.params || '',
    architecture: raw.architecture || raw.arch || '',
    tag: sanitizeWhiteLabelTag(raw.tag, raw),
    is_embedding: false,
  };
}

function stripSpecialFences(text, streaming = false) {
  if (!text) return '';
  let cleaned = String(text)
    .replace(/```(?:ui-json|action-json|trigger-json)[\s\S]*?(?:```|$)/gi, '')
    .replace(/(?:^|\n)[ \t]*(?:ui-json|action-json|trigger-json)[ \t]*\r?\n?[ \t]*[\[{][\s\S]*$/gi, '');
  cleaned = stripLeakedToolCallXml(cleaned, { streaming: Boolean(streaming) });
  cleaned = cleaned.replace(/\n{3,}/g, '\n\n');
  return streaming ? cleaned : cleaned.trimEnd();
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
  const rawAction = raw.action_payload
    || raw.action
    || (raw.image_extraction_draft ? { ...raw.image_extraction_draft, kind: 'image_extraction_draft' } : null)
    || (raw.charge_reminder_proposal ? { ...raw.charge_reminder_proposal, kind: 'charge_reminder_proposal' } : null)
    || null;
  const rawMutationProposal = raw.mutation_proposal
    || (rawAction && rawAction.kind === 'mutation_proposal' ? rawAction : null);
  const normalizedActionPayload = rawMutationProposal
    ? { ...rawMutationProposal, kind: 'mutation_proposal' }
    : rawAction;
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
    mutation_proposal: rawMutationProposal || null,
    action_payload: normalizedActionPayload,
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
  const activeTab = ref('chat'); // 'chat' | 'triggers' | 'proactive' | 'knowledge'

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
  const defaultModel = ref('');
  const selectedModel = ref(localStorage.getItem(STORAGE_MODEL_KEY) || '');
  const thinkingMode = ref(localStorage.getItem(STORAGE_THINKING_KEY) || 'medium');
  const modelThinkingPrefs = ref((() => {
    try {
      const parsed = JSON.parse(localStorage.getItem(STORAGE_MODEL_THINKING_KEY) || '{}');
      return (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) ? parsed : {};
    } catch {
      return {};
    }
  })());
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
  const scrollToBottomNonce = ref(0);
  const conversationOpenScrollNonce = ref(0);
  let selectConversationSeq = 0;
  const abortController = ref(null);
  const replyToMessage = ref(null);
  const lastExcelData = ref(null);

  /* ── Multimodal Attachments State ────────────────── */
  const MAX_ATTACHMENTS_PER_TURN = 5;
  const MAX_IMAGES_PER_TURN = 3;
  const pendingAttachments = ref([]);
  const uploadingAttachments = ref(false);
  const attachmentError = ref('');
  const attachmentBlobCache = ref({});
  const attachmentBlobPromises = new Map();

  /* ── AI Tabular File Export Download State ───────── */
  const exportingDownloads = ref({});

  /* ── Private LAN Voice-to-Text / Dictate State ───── */
  const defaultVoiceCapabilities = () => ({
    enabled: true,
    available: false,
    busy: false,
    reason: null,
    max_duration_seconds: 90,
    max_bytes: 20971520,
    max_upload_mb: 20,
    supported_languages: ['auto', 'ar', 'fr', 'en', 'es'],
    default_language: 'auto',
    supported_mime_types: ['audio/webm', 'audio/ogg', 'audio/wav', 'audio/mp4', 'audio/mpeg'],
  });
  const voiceCapabilities = ref(defaultVoiceCapabilities());
  const voiceCapabilitiesLoaded = ref(false);
  const voiceCapabilitiesLoading = ref(false);
  const voiceTranscribing = ref(false);
  let voiceCapabilitiesPromise = null;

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

  /* ── Proactive AI Agent State ────────────────────── */
  const proactiveAlerts = ref([]);
  const proactiveReports = ref([]);
  const proactiveLatestRuns = ref([]);
  const proactiveCounts = ref({
    total: 0,
    unread: 0,
    critical: 0,
    warning: 0,
    info: 0,
  });
  const proactiveStatus = ref({
    enabled: false,
    effective_enabled: false,
    allow_in_production: false,
    event_driven_enabled: false,
    daily_report_enabled: false,
    daily_report_email_enabled: false,
    ai_narrative_enabled: false,
    mutations_enabled: false,
    execution_allowed: false,
    cooldown_minutes: 240,
  });

  function mergeProactiveStatus(incoming) {
    if (!incoming || typeof incoming !== 'object') return;
    const { environment: _ignoredEnv, ...safeStatus } = incoming;
    proactiveStatus.value = { ...proactiveStatus.value, ...safeStatus };
  }
  const proactiveLoading = ref(false);
  const proactiveReportsLoading = ref(false);
  const proactiveRunning = ref(false);
  const proactiveGeneratingReport = ref(false);
  const proactivePanelOpen = ref(false);
  const proactiveLoadedOnce = ref(false);
  const proactiveAlertActionId = ref(null);
  const proactivePreparingProposalId = ref(null);
  const proactiveExportingReportId = ref(null);
  const proactiveFilters = ref({
    severity: 'all',
    category: 'all',
    unreadOnly: false,
    includeDismissed: false,
  });

  /* ── Stage 6 Change Intelligence, Push Preferences & Deep-Link State ── */
  const defaultPushPreferences = () => ({
    in_app_enabled: true,
    push_enabled: true,
    min_push_severity: 'warning',
    quiet_hours_enabled: false,
    quiet_hours_start: '22:00',
    quiet_hours_end: '07:00',
    quiet_hours_timezone: 'Africa/Casablanca',
    muted_modules: [],
    muted_tables: [],
  });
  const pushPreferences = ref(defaultPushPreferences());
  const pushPreferencesLoading = ref(false);
  const pushPreferencesSaving = ref(false);
  const pushPreferencesLoadedOnce = ref(false);
  const pushDevices = computed(() => useWebPush().devices);
  const proactiveObservability = ref(null);
  const proactiveObservabilityLoading = ref(false);
  const activeAlertDetail = ref(null);
  const activeAlertDetailLoading = ref(false);
  const deepLinkAccessDenied = ref(false);
  const deepLinkAccessDeniedMessage = ref('');
  const lastSnackbarAlert = ref(null);

  /* ── Stage 4B / 4D / 4E / 4F Mutation Safety & Execution State ── */
  const mutationStatus = ref({
    enabled: false,
    stage: '4f_shipping_pilot',
    execution_allowed: false,
    allowed_modules: ['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash'],
    permissions: {},
  });
  const activeMutationProposal = ref(null);
  const mutationActionLoading = ref(false);
  const mutationExecuting = ref(false);
  const mutationActionError = ref('');
  const lastMutationExecutionResult = ref(null);
  const chargeReminderActionUuid = ref('');
  const _handledChargeReminderEvents = new Set();

  /* ── AI Data Entry Batch Engine State (Wave 2B) ───── */
  // Cache of server-authoritative batch status payloads keyed by batch uuid (numeric id as fallback).
  const dataEntryBatches = ref({});
  const dataEntryBatchLoading = ref({});
  const dataEntryActionLoading = ref(false);
  const dataEntryActionBatchId = ref(null);
  const dataEntryActionKind = ref('');
  const dataEntryKeyAlias = {};
  const dataEntryNotified = {};
  const dataEntryPollers = {};

  /* ── AI Image Analysis & Extraction-to-Form State ── */
  const activeImageExtractionDraft = ref(null);
  const activeImageExtractionMessageId = ref(null);
  const imageExtractionModules = ref([]);
  const imageExtractionOptions = ref({});
  const imageExtractionAnalyzing = ref(false);
  const imageExtractionOptionsLoading = ref(false);
  const imageExtractionSaving = ref(false);
  const imageExtractionError = ref('');
  const imageExtractionFieldErrors = ref({});
  const imageExtractionLastStatus = ref(null);

  /* ── Rule 5 Summary Snackbar State ───────────────── */
  const summarySnackbar = ref({
    show: false,
    title: '',
    subtitle: '',
    icon: 'mdi-check-circle',
    color: 'success',
    progressColor: '#42A5F5',
    details: [],
    actor: '',
    realtime: false,
    progress: 100,
    actionType: null,
    alertUuid: null,
  });
  let snackbarTimer = null;

  /* ── Computed Getters ────────────────────────────── */
  const auth = () => useAuth();

  /* ── Per-Segment Explicit Opt-In RBAC Helpers (Zero Super Admin Bypass) ── */
  function hasExplicitAuthPerm(key) {
    const a = auth();
    if (!a?.user?.role || a.user.is_active === false) return false;
    return Array.isArray(a.user.role.permissions) && a.user.role.permissions.includes(key);
  }

  function canAccessAiChat() {
    const a = auth();
    if (typeof a?.canAccessAiChat === 'boolean') return a.canAccessAiChat;
    return hasExplicitAuthPerm('ai.chat.view') || hasExplicitAuthPerm('ai_prompt.view');
  }

  function canViewAiTriggers() {
    const a = auth();
    if (typeof a?.canViewAiTriggers === 'boolean') return a.canViewAiTriggers;
    return hasExplicitAuthPerm('ai.triggers.view');
  }

  function canCreateAiTriggers() {
    const a = auth();
    if (typeof a?.canCreateAiTriggers === 'boolean') return a.canCreateAiTriggers;
    return hasExplicitAuthPerm('ai.triggers.create');
  }

  function canEditAiTriggers() {
    const a = auth();
    if (typeof a?.canEditAiTriggers === 'boolean') return a.canEditAiTriggers;
    return hasExplicitAuthPerm('ai.triggers.edit');
  }

  function canDeleteAiTriggers() {
    const a = auth();
    if (typeof a?.canDeleteAiTriggers === 'boolean') return a.canDeleteAiTriggers;
    return hasExplicitAuthPerm('ai.triggers.delete');
  }

  function canViewAiProactive() {
    const a = auth();
    if (typeof a?.canViewAiProactive === 'boolean') return a.canViewAiProactive;
    return hasExplicitAuthPerm('ai.proactive.view');
  }

  function canRunAiProactive() {
    const a = auth();
    if (typeof a?.canRunAiProactive === 'boolean') return a.canRunAiProactive;
    return hasExplicitAuthPerm('ai.proactive.view') && hasExplicitAuthPerm('ai.proactive.run');
  }

  function canViewBusinessKnowledge() {
    const a = auth();
    if (typeof a?.canViewBusinessKnowledge === 'boolean') return a.canViewBusinessKnowledge;
    return hasExplicitAuthPerm('ai.business_knowledge.view');
  }

  function canAccessSegment(tab) {
    switch (String(tab || '').toLowerCase()) {
      case 'chat':
        return canAccessAiChat();
      case 'triggers':
        return canViewAiTriggers();
      case 'proactive':
        return canViewAiProactive();
      case 'knowledge':
        return canViewBusinessKnowledge();
      default:
        return false;
    }
  }

  function resolveFirstAllowedTab() {
    for (const tab of ['chat', 'triggers', 'proactive', 'knowledge']) {
      if (canAccessSegment(tab)) return tab;
    }
    return 'chat';
  }

  function hasAnyAllowedSegment() {
    return (
      canAccessAiChat() ||
      canViewAiTriggers() ||
      canViewAiProactive() ||
      canViewBusinessKnowledge()
    );
  }

  function notifySegmentPermissionDenied(subtitle = '') {
    showSummarySnackbar({
      title: tSafe('permission_denied', {}, 'Permission denied'),
      subtitle: subtitle || tSafe('ai_segment_permission_denied', {}, 'You do not have permission to perform this AI action.'),
      icon: 'mdi-shield-lock-outline',
      color: 'warning',
      progressColor: '#42A5F5',
    });
  }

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

  const availableThinkingModeOptions = computed(() => {
    const m = currentModelObj.value;
    if (m && Array.isArray(m.thinking_mode_options) && m.thinking_mode_options.length > 0) {
      return m.thinking_mode_options;
    }
    return normalizeModelThinkingProfile({ thinking_modes: availableThinkingModes.value }).thinking_mode_options;
  });

  const supportsThinking = computed(() => {
    const m = currentModelObj.value;
    if (m && m.supports_reasoning === false) return false;
    return availableThinkingModeOptions.value.some((o) => !o.is_off);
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

  function isProactiveAlertRead(alert) {
    return Boolean(alert?.is_read || alert?.read_at || alert?.state?.read_at || alert?.user_state?.read_at);
  }

  function isProactiveAlertDismissed(alert) {
    return Boolean(alert?.is_dismissed || alert?.dismissed_at || alert?.state?.dismissed_at || alert?.user_state?.dismissed_at);
  }

  const proactiveUnreadCount = computed(() => Number(proactiveCounts.value?.unread ?? 0));

  const proactiveCriticalUnreadCount = computed(() => {
    if (proactiveCounts.value?.unread_critical !== undefined) {
      return Number(proactiveCounts.value.unread_critical);
    }
    const list = proactiveAlerts.value || [];
    if (list.length > 0) {
      return list.filter(
        (a) => String(a?.severity || '').toLowerCase() === 'critical'
          && !isProactiveAlertRead(a)
          && !isProactiveAlertDismissed(a)
      ).length;
    }
    return (Number(proactiveCounts.value?.unread || 0) > 0 && Number(proactiveCounts.value?.critical || 0) > 0)
      ? Number(proactiveCounts.value.critical)
      : 0;
  });

  const proactiveEffectiveEnabled = computed(() => {
    if (proactiveStatus.value?.effective_enabled !== undefined) {
      return Boolean(proactiveStatus.value.effective_enabled);
    }
    return Boolean(proactiveStatus.value?.enabled);
  });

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

  function requestConversationOpenScrollSignal() {
    conversationOpenScrollNonce.value += 1;
  }

  function setActiveTab(tab = 'chat', { triggerScroll = true } = {}) {
    const allowedTabs = ['chat', 'triggers', 'proactive', 'knowledge'];
    const requestedTab = allowedTabs.includes(tab) ? tab : resolveFirstAllowedTab();
    const normalizedTab = canAccessSegment(requestedTab) ? requestedTab : resolveFirstAllowedTab();
    const prevTab = activeTab.value;
    activeTab.value = normalizedTab;
    proactivePanelOpen.value = normalizedTab === 'proactive' && canViewAiProactive();
    if (
      triggerScroll
      && normalizedTab === 'chat'
      && canAccessAiChat()
      && prevTab !== 'chat'
      && isOpen.value
      && !loadingMessages.value
      && currentMessages.value.length > 0
    ) {
      requestConversationOpenScrollSignal();
    }
  }

  function openWidget(tab = null) {
    if (!hasAnyAllowedSegment()) {
      isOpen.value = false;
      return;
    }
    const wasOpen = isOpen.value;
    const prevTab = activeTab.value;
    const requestedTab = tab && canAccessSegment(tab) ? tab : resolveFirstAllowedTab();
    isOpen.value = true;
    setActiveTab(requestedTab);
    const resolvedTab = activeTab.value;
    if (
      resolvedTab === 'chat'
      && canAccessAiChat()
      && !wasOpen
      && prevTab === 'chat'
      && !loadingMessages.value
      && currentMessages.value.length > 0
    ) {
      requestConversationOpenScrollSignal();
    }
    if (canAccessAiChat()) {
      fetchModels(false);
      fetchAvailableTools();
      fetchMutationStatus();
      fetchVoiceCapabilities(false);
      if (!incognito.value && conversations.value.length === 0) {
        fetchConversations();
      }
    }
    if (canViewAiTriggers() && (resolvedTab === 'triggers' || !triggersLoadedOnce.value)) {
      fetchTriggers();
    }
    if (canViewAiProactive()) {
      if (resolvedTab === 'proactive') {
        fetchProactiveAlerts();
        fetchProactiveReports({ silent: true });
      } else if (!proactiveLoadedOnce.value) {
        fetchProactiveAlerts(null, { silent: true });
      }
    }
    if (resolvedTab === 'knowledge' && canViewBusinessKnowledge()) {
      try {
        useAiBusinessKnowledge().fetchCapabilities(false).catch(() => {});
      } catch {
        // ignore
      }
    }
  }

  function closeWidget() {
    isOpen.value = false;
  }

  function toggleWidget() {
    if (isOpen.value) {
      closeWidget();
    } else {
      openWidget(resolveFirstAllowedTab());
    }
  }

  function persistModelThinkingPref(modelObj, mode) {
    const key = modelObj?.id || selectedModel.value;
    if (!key || !mode) return;
    modelThinkingPrefs.value = {
      ...modelThinkingPrefs.value,
      [key]: mode,
    };
    try {
      localStorage.setItem(STORAGE_MODEL_THINKING_KEY, JSON.stringify(modelThinkingPrefs.value));
    } catch {
      // ignore storage quota errors
    }
  }

  function reconcileThinkingModeForModel(modelObj = currentModelObj.value, { preferredMode = null } = {}) {
    if (!modelObj || typeof modelObj !== 'object') return thinkingMode.value;
    const allowed = Array.isArray(modelObj.thinking_modes) && modelObj.thinking_modes.length > 0
      ? modelObj.thinking_modes
      : ['off'];
    const options = Array.isArray(modelObj.thinking_mode_options) && modelObj.thinking_mode_options.length > 0
      ? modelObj.thinking_mode_options
      : normalizeModelThinkingProfile(modelObj).thinking_mode_options;
    const hasActive = modelObj.supports_reasoning !== false && options.some((o) => !o.is_off);

    let next;
    if (!hasActive) {
      next = allowed[0] || 'off';
    } else {
      const explicitPref = String(preferredMode || '').trim().toLowerCase();
      const savedPref = String(modelThinkingPrefs.value?.[modelObj.id] || '').trim().toLowerCase();
      const currentVal = String(thinkingMode.value || '').trim().toLowerCase();

      if (explicitPref && allowed.includes(explicitPref)) {
        next = explicitPref;
      } else if (savedPref && allowed.includes(savedPref)) {
        next = savedPref;
      } else if (currentVal && allowed.includes(currentVal)) {
        next = currentVal;
      } else {
        next = resolveClosestThinkingMode(currentVal, allowed, modelObj.default_thinking_mode);
      }
    }

    thinkingMode.value = next;
    try {
      localStorage.setItem(STORAGE_THINKING_KEY, next);
    } catch {
      // ignore
    }
    return next;
  }

  function setThinkingMode(mode) {
    const normalized = String(mode || '').trim().toLowerCase();
    const allowed = availableThinkingModes.value;
    const next = allowed.includes(normalized)
      ? normalized
      : resolveClosestThinkingMode(normalized, allowed, currentModelObj.value?.default_thinking_mode);
    thinkingMode.value = next;
    try {
      localStorage.setItem(STORAGE_THINKING_KEY, next);
    } catch {
      // ignore
    }
    if (supportsThinking.value && currentModelObj.value) {
      persistModelThinkingPref(currentModelObj.value, next);
    }
  }

  function toggleIncognito() {
    incognito.value = !incognito.value;
    replyToMessage.value = null;
    multiSelectMode.value = false;
    selectedMessageIds.value = [];
    if (incognito.value) {
      incognitoMessages.value = [];
    } else if (
      isOpen.value
      && activeTab.value === 'chat'
      && !loadingMessages.value
      && messages.value.length > 0
    ) {
      requestConversationOpenScrollSignal();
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
      progressColor: opts.progressColor || (typeof opts.color === 'string' && opts.color.startsWith('#') ? opts.color : '#42A5F5'),
      details: Array.isArray(opts.details) ? opts.details : [],
      actor: opts.actor || auth().user?.name || '',
      realtime: Boolean(opts.realtime),
      progress: 100,
      actionType: opts.actionType || null,
      alertUuid: opts.alertUuid || null,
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
    if (!canAccessAiChat()) return [];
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

      // Reconcile thinkingMode against the active model's actual capabilities
      reconcileThinkingModeForModel(currentModelObj.value);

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
          message: err?.response?.data?.message || tSafe('ai_models_offline_fallback', {}, 'AI Engine unreachable'),
          color: 'warning',
        };
      }
    } finally {
      loadingModels.value = false;
    }
  }

  async function selectAndLoadModel(modelId) {
    if (!canAccessAiChat()) return;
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
      const prevObj = models.value.find((m) => m.id === prevModel || m.slug === prevModel);
      reconcileThinkingModeForModel(prevObj || currentModelObj.value, { preferredMode: prevThinkingMode });
    };

    selectedModel.value = resolvedId;
    try {
      localStorage.setItem(STORAGE_MODEL_KEY, resolvedId);
    } catch {
      // ignore
    }

    // Reconcile thinkingMode to the newly selected model's actual supported levels
    reconcileThinkingModeForModel(targetObj || currentModelObj.value);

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
    if (!canAccessAiChat()) return;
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
    if (!canAccessAiChat()) return [];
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
    if (!canAccessAiChat()) return;
    selectConversationSeq += 1;
    loadingMessages.value = false;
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
    setActiveTab('chat');
  }

  async function selectConversation(conversationId) {
    if (!canAccessAiChat()) return;
    if (!conversationId) return;
    if (incognito.value) {
      incognito.value = false;
    }

    const isSameConversationWithMessages = (
      Number(activeConversationId.value) === Number(conversationId)
      && messages.value.length > 0
      && !loadingMessages.value
    );

    const requestSeq = ++selectConversationSeq;
    if (!isSameConversationWithMessages) {
      loadingMessages.value = true;
    }
    activeConversationId.value = conversationId;
    multiSelectMode.value = false;
    selectedMessageIds.value = [];
    replyToMessage.value = null;
    attachmentError.value = '';
    setActiveTab('chat');

    try {
      const { data } = await axios.get(`/api/ai/conversations/${conversationId}/messages`);
      if (requestSeq !== selectConversationSeq) return;
      const list = Array.isArray(data?.messages) ? data.messages : (Array.isArray(data) ? data : []);
      const normalized = list.map((m) => normalizeMessageRecord(m, canViewSql.value)).filter(Boolean);
      messages.value = normalized;
      const convThinkingMode = data?.conversation?.thinking_mode || null;
      reconcileThinkingModeForModel(currentModelObj.value, { preferredMode: convThinkingMode });
      loadingMessages.value = false;
      if (normalized.length > 0) {
        requestConversationOpenScrollSignal();
      }
    } catch (err) {
      if (requestSeq !== selectConversationSeq) return;
      console.warn('[aiChat] selectConversation failed:', err);
      if (!isSameConversationWithMessages) {
        messages.value = [];
      }
    } finally {
      if (requestSeq === selectConversationSeq) {
        loadingMessages.value = false;
      }
    }
  }

  async function deleteConversation(conversationId) {
    if (!canAccessAiChat()) return;
    if (!conversationId) return;
    try {
      await axios.delete(`/api/ai/conversations/${conversationId}`);
      conversations.value = conversations.value.filter((c) => Number(c.id) !== Number(conversationId));
      if (Number(activeConversationId.value) === Number(conversationId)) {
        selectConversationSeq += 1;
        loadingMessages.value = false;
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
    if (!canAccessAiChat()) return;
    try {
      await axios.delete('/api/ai/conversations');
      selectConversationSeq += 1;
      loadingMessages.value = false;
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
    if (!canAccessAiChat()) return [];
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
    if (!canAccessAiChat()) return null;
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
    if (!payload && eventName !== 'thinking_done' && eventName !== 'done' && eventName !== 'answer_reset') return;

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
        // Discard any pre-tool intermediate narration so multi-round chatter never concatenates into the final answer.
        if (assistantMsg.content || assistantMsg._rawStreamContent) {
          assistantMsg.content = '';
          assistantMsg._rawStreamContent = '';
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

      case 'answer_reset': {
        assistantMsg.content = '';
        assistantMsg._rawStreamContent = '';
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
          const nextRaw = `${assistantMsg._rawStreamContent ?? assistantMsg.content ?? ''}${chunk}`;
          assistantMsg._rawStreamContent = nextRaw;
          assistantMsg.content = stripSpecialFences(nextRaw, true);
        }
        break;
      }

      case 'answer': {
        assistantMsg.isThinking = false;
        assistantMsg.stage = 'answering';
        const fullText = data.content ?? data.answer ?? data.text ?? '';
        if (fullText) {
          assistantMsg._rawStreamContent = String(fullText);
          assistantMsg.content = stripSpecialFences(String(fullText), false);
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

      case 'mutation_proposal': {
        const prop = data.proposal || data.mutation_proposal || data;
        if (prop && typeof prop === 'object') {
          assistantMsg.mutation_proposal = prop;
          assistantMsg.action_payload = { ...prop, kind: 'mutation_proposal' };
        }
        break;
      }

      case 'charge_reminder_proposal': {
        const prop = data.proposal || data.action_payload || data;
        if (prop && typeof prop === 'object') {
          const payload = { ...prop, kind: 'charge_reminder_proposal' };
          assistantMsg.action_payload = payload;
          if (payload.proposal_uuid && ['confirmed', 'cancelled', 'expired'].includes(payload.status)) {
            syncChargeReminderProposalAcrossMessages(payload.proposal_uuid, payload);
          }
        }
        break;
      }

      case 'charge_reminder_event': {
        const evt = data.event || data.action_payload || data;
        if (evt && typeof evt === 'object') {
          const payload = { ...evt, kind: 'charge_reminder_event' };
          assistantMsg.action_payload = payload;
          notifyChargeReminderEvent(payload);
        }
        break;
      }

      case 'image_extraction': {
        const draft = data.draft || data.action_payload || data;
        if (draft && typeof draft === 'object') {
          const payload = { ...draft, kind: 'image_extraction_draft' };
          assistantMsg.action_payload = payload;
          prefetchDraftAttachments(payload);
        }
        break;
      }

      case 'action':
      case 'action_payload': {
        const act = data.action_payload || data.action || data;
        if (act && act.kind === 'image_extraction_draft') {
          const payload = { ...act, kind: 'image_extraction_draft' };
          assistantMsg.action_payload = payload;
          prefetchDraftAttachments(payload);
          break;
        }
        if (act && act.kind === 'mutation_proposal') {
          assistantMsg.mutation_proposal = act;
          assistantMsg.action_payload = { ...act, kind: 'mutation_proposal' };
          break;
        }
        if (act && act.kind === 'charge_reminder_proposal') {
          const payload = { ...act, kind: 'charge_reminder_proposal' };
          assistantMsg.action_payload = payload;
          if (payload.proposal_uuid && ['confirmed', 'cancelled', 'expired'].includes(payload.status)) {
            syncChargeReminderProposalAcrossMessages(payload.proposal_uuid, payload);
          }
          break;
        }
        if (act && act.kind === 'charge_reminder_event') {
          const payload = { ...act, kind: 'charge_reminder_event' };
          assistantMsg.action_payload = payload;
          notifyChargeReminderEvent(payload);
          break;
        }
        assistantMsg.action_payload = act;
        const sb = act?.snackbar || act?.summary_snackbar;
        if ((act?.status === 'executed' || act?.executed) && sb) {
          showSummarySnackbar({
            title: sb.title || tSafe('ai_action_success', {}, 'Action completed'),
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
        const rawDraft = assistantMsg._rawStreamContent ?? assistantMsg.content;
        if (rawDraft) {
          assistantMsg.content = stripSpecialFences(rawDraft, false);
        }
        delete assistantMsg._rawStreamContent;
        const resolvedRunId = data.agent_run_id || data.message?.agent_run_id || null;
        if (resolvedRunId) {
          assistantMsg.agent_run_id = resolvedRunId;
        }
        if (data.message && typeof data.message === 'object') {
          const hasServerContent = typeof data.message.content === 'string' || typeof data.message.answer === 'string';
          const srv = normalizeMessageRecord(data.message, canViewSql.value);
          if (srv) {
            assistantMsg.id = srv.id ?? assistantMsg.id;
            assistantMsg.created_at = srv.created_at || assistantMsg.created_at;
            if (srv.agent_run_id) assistantMsg.agent_run_id = srv.agent_run_id;
            if (hasServerContent && typeof srv.content === 'string' && (srv.content.trim().length > 0 || !data.aborted)) {
              assistantMsg.content = stripSpecialFences(srv.content, false);
            }
            if (srv.reasoning && !assistantMsg.reasoning && canViewThinking.value) assistantMsg.reasoning = srv.reasoning;
            if (srv.thinking_ms) assistantMsg.thinking_ms = srv.thinking_ms;
            if (srv.sql_queries?.length && canViewSql.value) assistantMsg.sql_queries = srv.sql_queries;
            if (Array.isArray(srv.ui_components) && srv.ui_components.length > 0) {
              assistantMsg.ui_components = srv.ui_components;
            }
            if (srv.mutation_proposal) assistantMsg.mutation_proposal = srv.mutation_proposal;
            if (srv.action_payload) assistantMsg.action_payload = srv.action_payload;
            if (srv.trigger_payload) assistantMsg.trigger_payload = srv.trigger_payload;
          }
        }
        if (assistantMsg.action_payload?.kind === 'charge_reminder_event') {
          notifyChargeReminderEvent(assistantMsg.action_payload);
        }
        const topLevelDraft = data.image_extraction || data.draft || data.image_extraction_draft || data.message?.image_extraction_draft || null;
        if (topLevelDraft && typeof topLevelDraft === 'object' && (!assistantMsg.action_payload || assistantMsg.action_payload.kind !== 'image_extraction_draft')) {
          const payload = { ...topLevelDraft, kind: 'image_extraction_draft' };
          assistantMsg.action_payload = payload;
          prefetchDraftAttachments(payload);
        }
        const topLevelProp = data.mutation_proposal || data.message?.mutation_proposal || null;
        if (topLevelProp && typeof topLevelProp === 'object') {
          if (!assistantMsg.mutation_proposal) {
            assistantMsg.mutation_proposal = topLevelProp;
          }
          if (!assistantMsg.action_payload || assistantMsg.action_payload.kind !== 'mutation_proposal') {
            assistantMsg.action_payload = { ...topLevelProp, kind: 'mutation_proposal' };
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
    exportingDownloads.value = {};
    voiceCapabilities.value = defaultVoiceCapabilities();
    voiceCapabilitiesLoaded.value = false;
    voiceCapabilitiesLoading.value = false;
    voiceTranscribing.value = false;
    voiceCapabilitiesPromise = null;
    messages.value = [];
    incognitoMessages.value = [];
    scrollToBottomNonce.value = 0;
    conversationOpenScrollNonce.value = 0;
    selectConversationSeq += 1;
    loadingMessages.value = false;
    conversations.value = [];
    activeConversationId.value = null;
    toolHistory.value = [];
    replyToMessage.value = null;
    lastExcelData.value = null;
    selectedMessageIds.value = [];
    multiSelectMode.value = false;
    stopAllDataEntryPolling();
    dataEntryBatches.value = {};
    dataEntryBatchLoading.value = {};
    dataEntryActionLoading.value = false;
    dataEntryActionBatchId.value = null;
    dataEntryActionKind.value = '';
    for (const k of Object.keys(dataEntryNotified)) delete dataEntryNotified[k];
    for (const k of Object.keys(dataEntryKeyAlias)) delete dataEntryKeyAlias[k];
    mutationStatus.value = {
      enabled: false,
      stage: '4f_shipping_pilot',
      execution_allowed: false,
      allowed_modules: ['spare_parts'],
      permissions: {},
    };
    activeMutationProposal.value = null;
    mutationActionLoading.value = false;
    mutationExecuting.value = false;
    mutationActionError.value = '';
    lastMutationExecutionResult.value = null;
    activeImageExtractionDraft.value = null;
    activeImageExtractionMessageId.value = null;
    imageExtractionModules.value = [];
    imageExtractionOptions.value = {};
    imageExtractionAnalyzing.value = false;
    imageExtractionOptionsLoading.value = false;
    imageExtractionSaving.value = false;
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;
    proactiveAlerts.value = [];
    proactiveReports.value = [];
    proactiveLatestRuns.value = [];
    proactiveCounts.value = {
      total: 0,
      unread: 0,
      critical: 0,
      warning: 0,
      info: 0,
    };
    proactiveStatus.value = {
      enabled: false,
      effective_enabled: false,
      allow_in_production: false,
      event_driven_enabled: false,
      daily_report_enabled: false,
      daily_report_email_enabled: false,
      ai_narrative_enabled: false,
      mutations_enabled: false,
      execution_allowed: false,
      cooldown_minutes: 240,
    };
    proactiveLoading.value = false;
    proactiveReportsLoading.value = false;
    proactiveRunning.value = false;
    proactiveGeneratingReport.value = false;
    proactivePanelOpen.value = false;
    proactiveLoadedOnce.value = false;
    proactiveAlertActionId.value = null;
    proactivePreparingProposalId.value = null;
    proactiveExportingReportId.value = null;
    pushPreferences.value = defaultPushPreferences();
    pushPreferencesLoading.value = false;
    pushPreferencesSaving.value = false;
    pushPreferencesLoadedOnce.value = false;
    proactiveObservability.value = null;
    proactiveObservabilityLoading.value = false;
    activeAlertDetail.value = null;
    activeAlertDetailLoading.value = false;
    deepLinkAccessDenied.value = false;
    deepLinkAccessDeniedMessage.value = '';
    lastSnackbarAlert.value = null;
    proactiveFilters.value = {
      severity: 'all',
      category: 'all',
      unreadOnly: false,
      includeDismissed: false,
    };
    try {
      useAiBusinessKnowledge().resetCache();
    } catch {
      // ignore
    }
  }

  async function loadAttachmentPreviewUrl(attachment) {
    if (!attachment || !attachment.uuid) return null;
    if (attachment.kind && attachment.kind !== 'image') return null;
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

  async function downloadAiExport(exportBlock, format = 'xlsx') {
    const safeFormat = String(format || 'xlsx').toLowerCase() === 'csv' ? 'csv' : 'xlsx';
    const exportUuid = String(exportBlock?.export_uuid ?? exportBlock?.export_id ?? exportBlock?.uuid ?? '').trim();
    const rawUrl = safeFormat === 'csv'
      ? (exportBlock?.csv_url ?? exportBlock?.csvUrl ?? '')
      : (exportBlock?.xlsx_url ?? exportBlock?.xlsxUrl ?? '');

    let candidateUrl = String(rawUrl || '').trim();
    if (!candidateUrl && /^[a-zA-Z0-9_-]{4,128}$/.test(exportUuid)) {
      candidateUrl = `/api/ai/exports/${encodeURIComponent(exportUuid)}/download?format=${safeFormat}`;
    }

    const safeUrl = resolveSafeExportUrl(candidateUrl);
    const formatLabel = safeFormat === 'xlsx'
      ? tSafe('ai_export_format_excel', {}, 'Excel (.xlsx)')
      : tSafe('ai_export_format_csv', {}, 'CSV (.csv)');
    const formatIcon = safeFormat === 'xlsx' ? 'mdi-microsoft-excel' : 'mdi-file-delimited-outline';

    if (!safeUrl) {
      const invalidMsg = tSafe('ai_export_invalid_url', {}, 'Invalid or unauthorized export download link.');
      showSummarySnackbar({
        title: tSafe('ai_export_download_failed', {}, 'Export Download Failed'),
        subtitle: invalidMsg,
        icon: 'mdi-alert-circle-outline',
        color: 'error',
        progressColor: '#42A5F5',
      });
      return { ok: false, status: 400, message: invalidMsg };
    }

    const downloadKey = `${exportUuid || safeUrl}:${safeFormat}`;
    if (exportingDownloads.value[downloadKey]) {
      return { ok: false, inFlight: true };
    }

    exportingDownloads.value = {
      ...exportingDownloads.value,
      [downloadKey]: true,
    };

    try {
      const res = await axios.get(safeUrl, { responseType: 'blob' });
      const contentType = String(res?.headers?.['content-type'] || '').toLowerCase();

      if (contentType.includes('application/json') && res?.data && typeof res.data.text === 'function') {
        const txt = await res.data.text();
        let parsed = null;
        try {
          parsed = JSON.parse(txt);
        } catch {
          // ignore malformed JSON
        }
        const errMsg = parsed?.message || tSafe('ai_export_download_failed_desc', {}, 'Unable to download the requested export file.');
        const status = Number(res?.status || 422);
        showSummarySnackbar({
          title: tSafe('ai_export_download_failed', {}, 'Export Download Failed'),
          subtitle: errMsg,
          icon: 'mdi-alert-circle-outline',
          color: 'error',
          progressColor: '#42A5F5',
          details: [
            { label: tSafe('ai_export_format_label', {}, 'Format'), value: formatLabel, icon: formatIcon },
          ],
        });
        return { ok: false, status, message: errMsg };
      }

      const safeBase = String(exportBlock?.filename_base ?? exportBlock?.filenameBase ?? 'ai_export')
        .replace(/[^a-zA-Z0-9._-]+/g, '_')
        .replace(/^_+|_+$/g, '') || 'ai_export';
      const fallbackFilename = `${safeBase}.${safeFormat}`;
      const filename = parseContentDispositionFilename(
        res?.headers?.['content-disposition'],
        fallbackFilename
      );

      if (typeof window !== 'undefined' && typeof document !== 'undefined' && typeof URL?.createObjectURL === 'function') {
        const blob = res.data instanceof Blob ? res.data : new Blob([res.data]);
        const blobUrl = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = blobUrl;
        link.download = filename;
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
      }

      const rowCount = Number(exportBlock?.row_count ?? exportBlock?.rowCount ?? 0);
      const details = [
        { label: tSafe('ai_export_file_label', {}, 'File'), value: filename, icon: formatIcon },
        { label: tSafe('ai_export_format_label', {}, 'Format'), value: formatLabel, icon: 'mdi-file-cog-outline' },
      ];
      if (Number.isFinite(rowCount) && rowCount > 0) {
        details.push({
          label: tSafe('total_rows', {}, 'Total Rows'),
          value: rowCount.toLocaleString(),
          icon: 'mdi-table-row',
        });
      }

      showSummarySnackbar({
        title: tSafe('ai_export_download_success', {}, 'Export Downloaded'),
        subtitle: exportBlock?.title || filename,
        icon: formatIcon,
        color: 'success',
        progressColor: '#42A5F5',
        details,
      });

      return { ok: true, filename, format: safeFormat, row_count: rowCount };
    } catch (err) {
      const parsed = await parseBlobErrorPayload(err);
      const status = Number(parsed?.status || 0);
      let title = tSafe('ai_export_download_failed', {}, 'Export Download Failed');
      let icon = 'mdi-alert-circle-outline';
      let color = 'error';

      if (status === 403) {
        title = tSafe('permission_denied', {}, 'Permission denied');
        icon = 'mdi-shield-lock-outline';
        color = 'warning';
      } else if (status === 410) {
        title = tSafe('ai_export_expired_title', {}, 'Export Link Expired');
        icon = 'mdi-clock-alert-outline';
        color = 'warning';
      } else if (status === 404) {
        title = tSafe('ai_export_not_found_title', {}, 'Export File Not Found');
        icon = 'mdi-file-alert-outline';
        color = 'error';
      }

      const errMsg = parsed?.message || tSafe('ai_export_download_failed_desc', {}, 'Unable to download the requested export file.');
      showSummarySnackbar({
        title,
        subtitle: errMsg,
        icon,
        color,
        progressColor: '#42A5F5',
        details: [
          ...(exportBlock?.title
            ? [{ label: tSafe('ai_export_file_label', {}, 'File'), value: exportBlock.title, icon: formatIcon }]
            : []),
          { label: tSafe('ai_export_format_label', {}, 'Format'), value: formatLabel, icon: 'mdi-file-cog-outline' },
        ],
      });

      return { ok: false, status, message: errMsg };
    } finally {
      const next = { ...exportingDownloads.value };
      delete next[downloadKey];
      exportingDownloads.value = next;
    }
  }

  /* ── Private LAN Voice-to-Text (Capabilities & Transcribe) ── */
  async function fetchVoiceCapabilities(force = false) {
    if (!canAccessAiChat()) {
      return voiceCapabilities.value;
    }
    if (!force && voiceCapabilitiesLoaded.value) {
      return voiceCapabilities.value;
    }
    if (!force && voiceCapabilitiesPromise) {
      return voiceCapabilitiesPromise;
    }

    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      voiceCapabilities.value = {
        ...voiceCapabilities.value,
        available: false,
        busy: false,
        reason: 'offline',
      };
      voiceCapabilitiesLoaded.value = true;
      return voiceCapabilities.value;
    }

    voiceCapabilitiesLoading.value = true;
    const req = (force
      ? axios.get('/api/ai/voice/capabilities', { params: { refresh: 1 } })
      : axios.get('/api/ai/voice/capabilities'))
      .then(({ data }) => {
        const enabled = data?.enabled !== undefined ? Boolean(data.enabled) : true;
        const available = data?.available !== undefined
          ? Boolean(data.available)
          : (data?.server_stt_available !== undefined ? Boolean(data.server_stt_available) : enabled);
        const maxDurationSec = Number(data?.max_duration_seconds);
        const maxBytesVal = Number(data?.max_bytes);
        const maxUploadMbVal = Number(data?.max_upload_mb);
        const supportedLangs = Array.isArray(data?.supported_languages) && data.supported_languages.length > 0
          ? data.supported_languages.map((l) => String(l || '').trim().toLowerCase()).filter(Boolean)
          : ['auto', 'ar', 'fr', 'en', 'es'];
        const supportedMimes = Array.isArray(data?.supported_mime_types) && data.supported_mime_types.length > 0
          ? data.supported_mime_types.map((m) => String(m || '').trim()).filter(Boolean)
          : ['audio/webm', 'audio/ogg', 'audio/wav', 'audio/mp4', 'audio/mpeg'];

        voiceCapabilities.value = {
          enabled,
          available,
          busy: Boolean(data?.busy),
          reason: data?.reason ?? null,
          max_duration_seconds: Number.isFinite(maxDurationSec) && maxDurationSec > 0 ? Math.round(maxDurationSec) : 90,
          max_bytes: Number.isFinite(maxBytesVal) && maxBytesVal > 0 ? Math.round(maxBytesVal) : 20971520,
          max_upload_mb: Number.isFinite(maxUploadMbVal) && maxUploadMbVal > 0 ? maxUploadMbVal : 20,
          supported_languages: supportedLangs,
          default_language: String(data?.default_language || 'auto').trim().toLowerCase() || 'auto',
          supported_mime_types: supportedMimes,
        };
        voiceCapabilitiesLoaded.value = true;
        return voiceCapabilities.value;
      })
      .catch((err) => {
        const status = Number(err?.response?.status || 0);
        const serverCode = String(err?.response?.data?.code || err?.response?.data?.error || '').trim().toLowerCase();
        let reason = 'offline';
        let enabled = voiceCapabilities.value.enabled;
        if (status === 403) {
          reason = 'forbidden';
          enabled = false;
        } else if (status >= 500 || status === 503) {
          reason = serverCode || 'voice_service_unavailable';
        } else if (serverCode) {
          reason = serverCode;
        } else if (status > 0) {
          reason = 'voice_service_unavailable';
        }

        voiceCapabilities.value = {
          ...voiceCapabilities.value,
          enabled,
          available: false,
          busy: false,
          reason,
        };
        voiceCapabilitiesLoaded.value = true;
        return voiceCapabilities.value;
      })
      .finally(() => {
        voiceCapabilitiesLoading.value = false;
        if (voiceCapabilitiesPromise === req) {
          voiceCapabilitiesPromise = null;
        }
      });

    voiceCapabilitiesPromise = req;
    return req;
  }

  async function transcribeVoiceAudio(
    blob,
    { language = 'auto', durationMs = 0, extension = 'webm', signal = null } = {}
  ) {
    if (!canAccessAiChat()) {
      const forbiddenErr = new Error(tSafe('permission_denied', {}, 'Permission denied'));
      forbiddenErr.status = 403;
      forbiddenErr.code = 'forbidden';
      forbiddenErr.requestId = '';
      throw forbiddenErr;
    }
    if (!blob || Number(blob.size || 0) <= 0) {
      const emptyErr = new Error(tSafe('ai_voice_err_empty_desc', {}, 'No audio was captured.'));
      emptyErr.status = 422;
      emptyErr.code = 'empty_audio';
      emptyErr.requestId = '';
      throw emptyErr;
    }

    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      const offlineErr = new Error(tSafe('ai_voice_err_offline_desc', {}, 'You appear to be offline.'));
      offlineErr.status = 0;
      offlineErr.code = 'offline';
      offlineErr.requestId = '';
      throw offlineErr;
    }

    const safeExt = String(extension || 'webm').replace(/^\.+/, '').replace(/[^a-z0-9]/gi, '').toLowerCase() || 'webm';
    const allowedLangs = ['auto', 'ar', 'fr', 'en', 'es'];
    const rawLang = String(language || 'auto').trim().toLowerCase();
    const safeLang = allowedLangs.includes(rawLang)
      ? rawLang
      : (allowedLangs.includes(rawLang.split(/[-_]/)[0]) ? rawLang.split(/[-_]/)[0] : 'auto');
    const safeDurationMs = Math.max(0, Math.round(Number(durationMs) || 0));

    const fd = new FormData();
    fd.append('audio', blob, `recording.${safeExt}`);
    fd.append('language', safeLang);
    fd.append('duration_ms', String(safeDurationMs));

    voiceTranscribing.value = true;
    try {
      const config = {
        headers: { 'Content-Type': 'multipart/form-data' },
      };
      if (signal) {
        config.signal = signal;
      }

      const { data } = await axios.post('/api/ai/voice/transcribe', fd, config);
      if (data?.ok === false) {
        const apiErr = new Error(data?.message || tSafe('ai_voice_err_generic_desc', {}, 'Transcription failed.'));
        apiErr.status = 200;
        apiErr.code = String(data?.code || data?.error || 'transcription_failed');
        apiErr.requestId = String(data?.request_id || '');
        throw apiErr;
      }

      const transcript = String(data?.transcript ?? data?.text ?? '').trim();
      return {
        ok: true,
        transcript,
        text: transcript,
        detected_language: String(data?.detected_language || data?.language || '').trim().toLowerCase(),
        language_probability: data?.language_probability ?? null,
        duration_ms: Number.isFinite(Number(data?.duration_ms)) && Number(data.duration_ms) > 0
          ? Math.round(Number(data.duration_ms))
          : safeDurationMs,
        latency_ms: Number.isFinite(Number(data?.latency_ms)) ? Math.round(Number(data.latency_ms)) : null,
        request_id: String(data?.request_id || ''),
      };
    } catch (err) {
      if (
        err?.code === 'ERR_CANCELED'
        || err?.name === 'AbortError'
        || err?.name === 'CanceledError'
      ) {
        const abortErr = new Error('aborted');
        abortErr.status = 0;
        abortErr.code = 'aborted';
        abortErr.requestId = '';
        throw abortErr;
      }

      if (err && typeof err === 'object' && 'status' in err && 'code' in err && 'requestId' in err) {
        throw err;
      }

      const status = Number(err?.response?.status || 0);
      const resData = err?.response?.data && typeof err.response.data === 'object' ? err.response.data : {};
      let code = String(resData?.code || resData?.error || '').trim().toLowerCase();
      if (!code) {
        if (!err?.response) {
          code = typeof navigator !== 'undefined' && navigator.onLine === false
            ? 'offline'
            : 'voice_service_unavailable';
        } else if (status === 429) {
          code = 'voice_busy';
        } else if (status === 503 || status === 502 || status === 504) {
          code = 'voice_service_unavailable';
        } else if (status === 422) {
          code = 'invalid_audio';
        } else if (status === 403) {
          code = 'forbidden';
        } else {
          code = 'transcription_failed';
        }
      }

      const message = String(resData?.message || err?.message || '').trim()
        || tSafe('ai_voice_err_generic_desc', {}, 'Transcription failed.');
      const structuredErr = new Error(message);
      structuredErr.status = status;
      structuredErr.code = code;
      structuredErr.requestId = String(resData?.request_id || '');
      throw structuredErr;
    } finally {
      voiceTranscribing.value = false;
    }
  }

  async function uploadAttachments(fileList) {
    if (!canAccessAiChat()) return [];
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

  async function sendMessage({ text, excelData = null, excelMeta = null, attachmentUuids = null, attachments = null } = {}) {
    if (!canAccessAiChat()) {
      notifySegmentPermissionDenied();
      return { ok: false, forbidden: true };
    }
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
      isThinking: supportsThinking.value && !THINKING_OFF_SET.has(String(thinkingMode.value || 'off').toLowerCase()),
      stage: (supportsThinking.value && !THINKING_OFF_SET.has(String(thinkingMode.value || 'off').toLowerCase())) ? 'thinking' : 'answering',
      thinkingCollapsed: false,
    });

    selectConversationSeq += 1;
    loadingMessages.value = false;
    setActiveTab('chat', { triggerScroll: false });

    targetList.push(userMsg);
    targetList.push(assistantMsg);
    scrollToBottomNonce.value += 1;

    // Get reactive proxies inside targetList so mutations trigger immediate re-renders
    const reactiveUserMsg = targetList[targetList.length - 2];
    const reactiveAssistantMsg = targetList[targetList.length - 1];

    replyToMessage.value = null;
    streaming.value = true;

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
          if (currentEvent === 'answer_reset') {
            applySseEvent('answer_reset', {}, reactiveUserMsg, reactiveAssistantMsg);
          }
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
      delete reactiveAssistantMsg._rawStreamContent;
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
    if (!canAccessAiChat()) return;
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
    if (!canAccessAiChat()) return;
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
    if (!canAccessAiChat()) return;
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

  /* ── Unified AI Domain Real-Time Sync Helper ─────── */
  function emitAiDomainModelSync({
    model = '',
    action = '',
    recordId = 0,
    recordData = {},
    responseData = null,
    batch = null,
    proposal = null,
    source = null,
    isRollback = false,
  } = {}) {
    const resolvedModel =
      String(model || '').trim()
      || resolveDataEntryModelName(batch)
      || resolveTrashModelName(proposal, responseData)
      || AI_MODULE_KEY_TO_MODEL[String(proposal?.module_key || '').trim().toLowerCase()]
      || '';
    if (!resolvedModel) return false;

    const resolvedSource = source || (batch ? 'ai_data_entry' : 'ai_mutation');
    const numRecordId = Number(recordId || 0) || 0;
    const baseRd = (recordData && typeof recordData === 'object' && !Array.isArray(recordData))
      ? { ...recordData }
      : {};

    const isBulkPayload = Boolean(
      batch
      || numRecordId === 0
      || baseRd.is_bulk_summary
      || proposal?.is_bulk
      || String(proposal?.action_name || '').toLowerCase().startsWith('bulk_')
    );

    const batchInserted = batch ? Number(batch.inserted_count ?? 0) : Number(baseRd.inserted_count ?? 0);
    const batchUpdated = batch ? Number(batch.updated_count ?? 0) : Number(baseRd.updated_count ?? 0);
    const batchRolledBack = batch
      ? Number(baseRd.rolled_back_count ?? batch.rolled_back_count ?? 0)
      : Number(baseRd.rolled_back_count ?? 0);
    const affectedCount = Number(
      baseRd.affected_count
      ?? (batch
        ? (isRollback || batchRolledBack > 0 ? batchRolledBack : (batchInserted + batchUpdated))
        : (proposal?.target_count ?? (numRecordId > 0 ? 1 : 0)))
    );

    const resolvedAction =
      action
      || (batch ? resolveDataEntryDomainAction(batch, { isRollback }) : resolveProposalDomainAction(proposal));

    const positionalMeta = extractPositionalDateSyncMeta({
      recordData: baseRd,
      responseData,
      batch,
      proposal,
    });

    const enrichedRecordData = {
      ...baseRd,
      ...positionalMeta,
      source: resolvedSource,
      ai_mutation: true,
      requires_refresh: true,
      ...(isBulkPayload ? { is_bulk_summary: true } : {}),
      ...(batch?.uuid ? { batch_uuid: String(batch.uuid) } : {}),
      ...(batch?.target_table ? { target_table: String(batch.target_table) } : {}),
      ...(batch?.operation_type ? { operation: isRollback ? 'rollback' : String(batch.operation_type) } : {}),
      ...(proposal?.uuid ? { proposal_uuid: String(proposal.uuid) } : {}),
      ...(batch
        ? {
            inserted_count: batchInserted,
            updated_count: batchUpdated,
            rolled_back_count: batchRolledBack,
            affected_count: affectedCount,
          }
        : (affectedCount > 0 ? { affected_count: affectedCount } : {})),
    };

    const payload = {
      model: resolvedModel,
      action: resolvedAction,
      record_id: isBulkPayload ? 0 : numRecordId,
      record_data: enrichedRecordData,
      actor_id: auth().user?.id ?? null,
      user_name: auth().user?.name || '',
      timestamp: new Date().toISOString(),
      _local: true,
    };

    let synced = false;
    try {
      const online = useOnlineUsers();
      if (typeof online.syncLocalDomainModelChange === 'function') {
        synced = online.syncLocalDomainModelChange(payload);
      } else {
        online.updateLocalStore(payload);
        mitt.emit('model-changed', payload);
        synced = true;
      }
    } catch (e) {
      console.warn('[aiChat] emitAiDomainModelSync fallback to mitt:', e);
      mitt.emit('model-changed', payload);
      synced = true;
    }

    // Companion sync for SparePart Data Entry batches that create/revert opening-stock movements
    if (
      synced
      && batch
      && resolvedModel === 'SparePart'
      && (batchInserted > 0 || batchUpdated > 0 || batchRolledBack > 0)
    ) {
      emitAiDomainModelSync({
        model: 'SparePartMovement',
        action: resolvedAction,
        recordId: 0,
        recordData: {
          ...enrichedRecordData,
          is_bulk_summary: true,
          requires_refresh: true,
        },
        batch,
        proposal,
        source: resolvedSource,
        isRollback,
      });
    }

    return synced;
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
    const retiredMsg = tSafe(
      'ai_legacy_crud_retired_desc',
      {},
      'Direct SQL/CRUD execution is permanently retired. Use Stage 4B domain-service mutation proposals for verified updates.'
    );

    if (message && message.action_payload) {
      message.action_payload = {
        ...message.action_payload,
        executing: false,
        status: 'retired',
        error_message: retiredMsg,
      };
    }

    showSummarySnackbar({
      title: tSafe('ai_legacy_crud_retired_title', {}, 'Legacy CRUD Execution Retired'),
      subtitle: retiredMsg,
      icon: 'mdi-shield-lock-outline',
      color: 'error',
    });

    return { ok: false, retired: true, message: retiredMsg };
  }

  function cancelAction(message) {
    if (!message || !message.action_payload) return;
    message.action_payload = {
      ...message.action_payload,
      status: 'cancelled',
    };
  }

  /* ── AI Image Analysis & Interactive Form-Extraction-to-Save ── */
  function prefetchDraftAttachments(draft) {
    if (!draft || typeof draft !== 'object') return;
    const list = Array.isArray(draft.attachments) ? draft.attachments : [];
    const seen = new Set();
    for (const att of list) {
      if (att?.uuid && !seen.has(att.uuid)) {
        seen.add(att.uuid);
        loadAttachmentPreviewUrl({ ...att, kind: att.kind || 'image' });
      }
    }
    const uuids = Array.isArray(draft.attachment_uuids) ? draft.attachment_uuids : [];
    for (const uuid of uuids) {
      if (uuid && !seen.has(uuid)) {
        seen.add(uuid);
        loadAttachmentPreviewUrl({ uuid, kind: 'image' });
      }
    }
  }

  function syncImageExtractionDraftAcrossMessages(draftUuid, aiMessageId, updatedPayload) {
    if (!updatedPayload || typeof updatedPayload !== 'object') return;
    const normalized = { ...updatedPayload, kind: 'image_extraction_draft' };
    const lists = [messages.value, incognitoMessages.value];
    for (const list of lists) {
      if (!Array.isArray(list)) continue;
      for (const msg of list) {
        if (!msg) continue;
        const msgMatchById = aiMessageId !== null && aiMessageId !== undefined && Number(msg.id) === Number(aiMessageId);
        const msgMatchByDraft = Boolean(
          draftUuid
          && msg.action_payload?.kind === 'image_extraction_draft'
          && msg.action_payload?.draft_uuid === draftUuid
        );
        if (msgMatchById || msgMatchByDraft) {
          const preservedDraftUuid =
            normalized.draft_uuid
            || msg.action_payload?.draft_uuid
            || draftUuid
            || null;
          msg.action_payload = {
            ...(msg.action_payload && typeof msg.action_payload === 'object' ? msg.action_payload : {}),
            ...normalized,
            ...(preservedDraftUuid ? { draft_uuid: preservedDraftUuid } : {}),
            kind: 'image_extraction_draft',
          };
        }
      }
    }
  }

  async function fetchImageExtractionModules({ force = false } = {}) {
    if (!force && imageExtractionModules.value.length > 0) {
      return imageExtractionModules.value;
    }
    try {
      const { data } = await axios.get('/api/ai/image-extract/modules');
      const list = Array.isArray(data?.modules) ? data.modules : [];
      imageExtractionModules.value = list;
      return list;
    } catch (err) {
      console.warn('[aiChat] fetchImageExtractionModules failed:', err);
      return imageExtractionModules.value;
    }
  }

  async function fetchImageExtractionOptions(module, { force = false } = {}) {
    const cleanMod = String(module || '').trim();
    if (!cleanMod) return {};
    if (!force && imageExtractionOptions.value[cleanMod]) {
      return imageExtractionOptions.value[cleanMod];
    }
    imageExtractionOptionsLoading.value = true;
    try {
      const { data } = await axios.get(`/api/ai/image-extract/options/${encodeURIComponent(cleanMod)}`);
      const opts = (data?.options && typeof data.options === 'object') ? data.options : {};
      imageExtractionOptions.value = {
        ...imageExtractionOptions.value,
        [cleanMod]: opts,
      };
      return opts;
    } catch (err) {
      console.warn(`[aiChat] fetchImageExtractionOptions(${cleanMod}) failed:`, err);
      return imageExtractionOptions.value[cleanMod] || {};
    } finally {
      imageExtractionOptionsLoading.value = false;
    }
  }

  function openImageExtractionDialog(draft, aiMessageId = null) {
    if (!draft || typeof draft !== 'object') return;
    const normalized = { ...draft, kind: 'image_extraction_draft' };
    activeImageExtractionDraft.value = normalized;
    activeImageExtractionMessageId.value = aiMessageId ?? null;
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;
    prefetchDraftAttachments(normalized);
    fetchImageExtractionModules();
    if (normalized.module) {
      fetchImageExtractionOptions(normalized.module, { force: true });
    }
  }

  function closeImageExtractionDialog() {
    activeImageExtractionDraft.value = null;
    activeImageExtractionMessageId.value = null;
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;
  }

  async function switchImageExtractionModule(module) {
    const cleanMod = String(module || '').trim();
    if (!cleanMod) return {};
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;
    // Preserve activeImageExtractionDraft.draft_uuid untouched across module switches
    return fetchImageExtractionOptions(cleanMod, { force: true });
  }

  async function analyzeImageForForm({
    attachmentUuids = [],
    targetModule = null,
    prompt = '',
    model = null,
    conversationId = null,
    aiMessageId = null,
    openDialog = true,
  } = {}) {
    const cleanUuids = Array.isArray(attachmentUuids)
      ? attachmentUuids.map((u) => String(u || '').trim()).filter(Boolean)
      : [];
    if (cleanUuids.length === 0) {
      const msg = tSafe('ai_img_extract_no_images_error', {}, 'Please attach at least one image first.');
      imageExtractionError.value = msg;
      return { ok: false, message: msg };
    }

    imageExtractionAnalyzing.value = true;
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;
    try {
      const payload = {
        attachment_uuids: cleanUuids,
        ...(targetModule ? { target_module: targetModule } : {}),
        ...(prompt ? { prompt: String(prompt) } : {}),
        model: model || selectedModel.value || defaultModel.value || undefined,
        conversation_id: conversationId !== null && conversationId !== undefined
          ? conversationId
          : (incognito.value ? null : activeConversationId.value),
        ...(aiMessageId ? { ai_message_id: aiMessageId } : {}),
      };
      const { data } = await axios.post('/api/ai/image-extract/analyze', payload, { timeout: 180000 });
      if (!data?.ok || !data?.draft) {
        const errMsg = data?.message || tSafe('ai_img_extract_analyze_failed', {}, 'Failed to analyze image.');
        imageExtractionError.value = errMsg;
        return { ok: false, message: errMsg };
      }

      const draft = { ...data.draft, kind: 'image_extraction_draft' };
      if (data.options && typeof data.options === 'object' && draft.module) {
        imageExtractionOptions.value = {
          ...imageExtractionOptions.value,
          [draft.module]: data.options,
        };
      }
      prefetchDraftAttachments(draft);
      fetchImageExtractionModules();
      if (aiMessageId || draft.draft_uuid) {
        syncImageExtractionDraftAcrossMessages(draft.draft_uuid, aiMessageId, draft);
      }
      if (openDialog) {
        activeImageExtractionDraft.value = draft;
        activeImageExtractionMessageId.value = aiMessageId ?? activeImageExtractionMessageId.value ?? null;
      }
      return { ok: true, draft, options: data.options || null };
    } catch (err) {
      const errData = err?.response?.data || {};
      const errMsg = errData.message || err?.message || tSafe('ai_img_extract_analyze_failed', {}, 'Failed to analyze image.');
      imageExtractionError.value = errMsg;
      showSummarySnackbar({
        title: tSafe('ai_img_extract_analyze_failed_title', {}, 'Image Extraction Failed'),
        subtitle: errMsg,
        icon: 'mdi-alert-circle-outline',
        color: 'error',
        progressColor: '#EF5350',
      });
      return { ok: false, message: errMsg, status: err?.response?.status };
    } finally {
      imageExtractionAnalyzing.value = false;
    }
  }

  async function saveImageExtractionForm({
    draftUuid = null,
    aiMessageId = null,
    module,
    attachmentUuids = [],
    formData,
  } = {}) {
    if (imageExtractionSaving.value) {
      return {
        ok: false,
        in_flight: true,
        message: tSafe('ai_img_extract_save_in_flight', {}, 'A save request is already in progress.'),
      };
    }

    const cleanMod = String(module || '').trim();
    if (!cleanMod || !formData || typeof formData !== 'object') {
      return { ok: false, message: tSafe('ai_img_extract_save_failed', {}, 'Invalid form payload.') };
    }

    const resolvedDraftUuid = String(draftUuid ?? activeImageExtractionDraft.value?.draft_uuid ?? '').trim();

    imageExtractionSaving.value = true;
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;

    try {
      const socketId = typeof window !== 'undefined' && window.Echo?.socketId ? window.Echo.socketId() : null;
      const headers = socketId ? { 'X-Socket-Id': socketId } : {};
      const reqBody = {
        draft_uuid: resolvedDraftUuid,
        ...(aiMessageId ? { ai_message_id: aiMessageId } : {}),
        module: cleanMod,
        attachment_uuids: Array.isArray(attachmentUuids) ? attachmentUuids.filter(Boolean) : [],
        form_data: formData,
      };
      const { data } = await axios.post('/api/ai/image-extract/save', reqBody, { headers });
      const accentHex = data?.accent_color || IMAGE_EXTRACTION_MODULE_ACCENTS[cleanMod] || '#42A5F5';
      const resolvedModel = data?.model || AI_MODULE_KEY_TO_MODEL[cleanMod] || '';
      const savedRecords = Array.isArray(data?.saved_records) ? data.saved_records : [];
      const createdCount = Number(data?.created_count ?? savedRecords.length ?? 1);

      const updatedPayload = data?.action_payload && typeof data.action_payload === 'object'
        ? {
            ...data.action_payload,
            kind: 'image_extraction_draft',
            draft_uuid: data.action_payload.draft_uuid || resolvedDraftUuid || activeImageExtractionDraft.value?.draft_uuid || null,
          }
        : {
            ...(activeImageExtractionDraft.value && typeof activeImageExtractionDraft.value === 'object'
              ? activeImageExtractionDraft.value
              : {}),
            kind: 'image_extraction_draft',
            draft_uuid: resolvedDraftUuid || activeImageExtractionDraft.value?.draft_uuid || null,
            module: cleanMod,
            model: resolvedModel,
            accent_color: accentHex,
            route_name: data?.route_name || activeImageExtractionDraft.value?.route_name || '',
            status: 'saved',
            saved_records: savedRecords,
            saved_at: new Date().toISOString(),
            saved_by: auth().user?.name || '',
            form_data: formData,
          };

      activeImageExtractionDraft.value = updatedPayload;
      syncImageExtractionDraftAcrossMessages(
        resolvedDraftUuid || updatedPayload.draft_uuid,
        aiMessageId ?? activeImageExtractionMessageId.value,
        updatedPayload
      );

      // Invalidate module options cache so uninvoiced/unpaid dropdowns stay fresh
      if (imageExtractionOptions.value[cleanMod]) {
        const nextOpts = { ...imageExtractionOptions.value };
        delete nextOpts[cleanMod];
        imageExtractionOptions.value = nextOpts;
      }

      // Rule 3: Real-time local Pinia cache & keep-alive page sync (deduplicated against Reverb WS)
      if (resolvedModel) {
        const detailsList = Array.isArray(formData?.details) ? formData.details : [];
        const warehouseTouched = Boolean(
          ['charges', 'shippings', 'production'].includes(cleanMod)
          && detailsList.some((d) => Boolean(d?.warehouse_id || d?.selected_balance_id))
        );

        if (savedRecords.length === 1) {
          const firstRec = savedRecords[0];
          const primaryId = Number(data?.primary_record_id ?? firstRec?.id ?? 0);
          const recData = (firstRec?.record_data && typeof firstRec.record_data === 'object')
            ? { ...firstRec.record_data }
            : {};
          emitAiDomainModelSync({
            model: resolvedModel,
            action: 'created',
            recordId: primaryId,
            recordData: {
              ...recData,
              id: primaryId || recData.id,
              ...(warehouseTouched ? { warehouse_touched: true } : {}),
            },
            responseData: data,
            source: 'ai_image_extraction',
          });
        } else {
          const affectedDates = new Set();
          const workforceIds = new Set();
          for (const rec of savedRecords) {
            const rd = rec?.record_data || {};
            const dYmd = normalizeYmd(rd.date);
            if (dYmd) affectedDates.add(dYmd);
            const wfId = Number(rd.workforce_id || 0);
            if (wfId > 0) workforceIds.add(wfId);
          }
          if (Array.isArray(formData?.rows)) {
            for (const row of formData.rows) {
              const dYmd = normalizeYmd(row?.date);
              if (dYmd) affectedDates.add(dYmd);
              const wfId = Number(row?.workforce_id || 0);
              if (wfId > 0) workforceIds.add(wfId);
            }
          }
          emitAiDomainModelSync({
            model: resolvedModel,
            action: 'created',
            recordId: 0,
            recordData: {
              is_bulk_summary: true,
              inserted_count: createdCount,
              affected_count: createdCount,
              ...(affectedDates.size > 0 ? { affected_dates: Array.from(affectedDates).sort() } : {}),
              ...(workforceIds.size > 0 ? { workforce_ids: Array.from(workforceIds) } : {}),
              ...(warehouseTouched ? { warehouse_touched: true } : {}),
            },
            responseData: data,
            source: 'ai_image_extraction',
          });
        }

        if (warehouseTouched) {
          if (savedRecords.length === 1) {
            mitt.emit('model-changed', {
              model: 'WarehouseBalance',
              action: 'updated',
              record_id: 0,
              record_data: {
                warehouse_touched: true,
                requires_refresh: true,
                source: 'ai_image_extraction',
              },
              actor_id: auth().user?.id ?? null,
              user_name: auth().user?.name || '',
              timestamp: new Date().toISOString(),
              _local: true,
            });
          }
          try {
            const whStore = useWarehouse();
            if (typeof whStore.bumpLotVersion === 'function') {
              whStore.bumpLotVersion();
            } else if (typeof whStore.lotVersion === 'number') {
              whStore.lotVersion += 1;
            }
          } catch {
            // ignore if warehouse store unavailable in isolated tests
          }
        }
      }

      // Rule 5: Summary Snackbar with exact CLAUDE.md module hex color & countdown bar
      const sb = data?.snackbar && typeof data.snackbar === 'object' ? data.snackbar : {};
      const sbColor = sb.color || accentHex;
      showSummarySnackbar({
        title: sb.title || tSafe('ai_img_extract_saved_snackbar_title', {}, 'Record Saved Successfully'),
        subtitle: sb.subtitle || updatedPayload.summary || '',
        icon: sb.icon || 'mdi-check-decagram-outline',
        color: sbColor,
        progressColor: sbColor,
        actor: sb.actor_name || auth().user?.name || '',
        realtime: true,
        details: Array.isArray(sb.details) ? sb.details : [],
      });

      return { ok: true, data, action_payload: updatedPayload };
    } catch (err) {
      const status = err?.response?.status ?? null;
      const errData = err?.response?.data || {};
      const fieldErrors = (errData.errors && typeof errData.errors === 'object') ? errData.errors : {};
      const draftUuidError = Array.isArray(fieldErrors.draft_uuid)
        ? fieldErrors.draft_uuid[0]
        : (fieldErrors.draft_uuid || '');
      const firstFieldError = Object.values(fieldErrors).flat().find(Boolean) || '';

      let errMsg = errData.message || firstFieldError || err?.message || tSafe('ai_img_extract_save_failed', {}, 'Failed to save record.');
      if (status === 422 && draftUuidError && !errData.message) {
        errMsg = tSafe(
          'ai_img_extract_missing_draft_uuid',
          {},
          'Draft identifier is missing or invalid. Please re-extract the image before saving.'
        );
      }

      imageExtractionLastStatus.value = status;
      imageExtractionError.value = errMsg;
      if (Object.keys(fieldErrors).length > 0) {
        imageExtractionFieldErrors.value = fieldErrors;
      }

      let syncedPayload = null;
      if (status === 409 && errData?.action_payload && typeof errData.action_payload === 'object') {
        syncedPayload = {
          ...errData.action_payload,
          kind: 'image_extraction_draft',
          draft_uuid: errData.action_payload.draft_uuid || resolvedDraftUuid || activeImageExtractionDraft.value?.draft_uuid || null,
        };
        activeImageExtractionDraft.value = syncedPayload;
        syncImageExtractionDraftAcrossMessages(
          resolvedDraftUuid || syncedPayload.draft_uuid,
          aiMessageId ?? activeImageExtractionMessageId.value,
          syncedPayload
        );
      }

      const isConflict = status === 409;
      const isForbidden = status === 403;
      const isValidation = status === 422;

      const snackbarTitle = isConflict
        ? tSafe('ai_img_extract_conflict_title', {}, 'Draft Already Saved / Conflict')
        : (isForbidden
            ? tSafe('permission_denied', {}, 'Permission Denied')
            : (isValidation
                ? tSafe('validation_error', {}, 'Validation Error')
                : tSafe('ai_img_extract_save_failed_title', {}, 'Save Failed')));

      const snackbarSubtitle = isConflict
        ? (errData.message || tSafe('ai_img_extract_conflict_desc', {}, 'This extraction draft has already been saved or is currently being processed.'))
        : (draftUuidError || errMsg);

      showSummarySnackbar({
        title: snackbarTitle,
        subtitle: snackbarSubtitle,
        icon: isConflict
          ? 'mdi-source-branch-sync'
          : (isForbidden ? 'mdi-shield-lock-outline' : 'mdi-alert-circle-outline'),
        color: isConflict ? 'warning' : 'error',
        progressColor: isConflict ? '#FB8C00' : '#EF5350',
      });

      return {
        ok: false,
        status,
        conflict: isConflict,
        message: errMsg,
        errors: fieldErrors,
        ...(syncedPayload ? { action_payload: syncedPayload } : {}),
      };
    } finally {
      imageExtractionSaving.value = false;
    }
  }

  /* ── Stage 8A AI Charge Reminders ─────────────────── */
  function resolveChargeReminderMetricLabel(metric, fallbackLabel = '') {
    if (metric === 'total_weight') return tSafe('charge_reminder_metric_total_weight', {}, 'Total Weight (Kg)');
    if (metric === 'total_price') return tSafe('charge_reminder_metric_total_price', {}, 'Total Price HT');
    if (metric === 'total_ttc') return tSafe('charge_reminder_metric_total_ttc', {}, 'Total TTC');
    return fallbackLabel || metric || '—';
  }

  function resolveChargeReminderUnit(unit, metric) {
    if (unit === 'kg' || unit === 'Kg' || metric === 'total_weight') return 'Kg';
    return unit || 'MAD';
  }

  function resolveChargeReminderScopeLabel(source) {
    if (!source || typeof source !== 'object') return '—';
    if (source.charge_label) return String(source.charge_label);
    const chargeId = source.charge_id;
    if (source.scope === 'specific' && chargeId) {
      return `${tSafe('charge', {}, 'Charge')} #${chargeId}`;
    }
    return tSafe('charge_reminder_scope_global', {}, 'Any Charge (Global)');
  }

  function buildChargeReminderDetails(source, statusLabel = '') {
    if (!source || typeof source !== 'object') return [];
    const metric = source.metric || 'total_weight';
    const unit = resolveChargeReminderUnit(source.unit, metric);
    const threshold = source.threshold_value !== undefined && source.threshold_value !== null
      ? `${source.operator || '>='} ${source.threshold_value} ${unit}`
      : '—';
    return [
      { label: tSafe('scope', {}, 'Scope'), value: resolveChargeReminderScopeLabel(source), icon: 'mdi-truck-delivery-outline' },
      { label: tSafe('charge_reminder_metric_label', {}, 'Metric'), value: resolveChargeReminderMetricLabel(metric, source.metric_label), icon: 'mdi-tune-variant' },
      { label: tSafe('charge_reminder_threshold', {}, 'Threshold'), value: threshold, icon: 'mdi-gauge' },
      statusLabel ? { label: tSafe('status', {}, 'Status'), value: statusLabel, icon: 'mdi-tag-outline' } : null,
    ].filter(Boolean);
  }

  function syncChargeReminderProposalAcrossMessages(proposalUuid, patch = {}) {
    if (!proposalUuid) return;
    const applyPatch = (list) => {
      for (const msg of list) {
        if (
          msg?.action_payload?.kind === 'charge_reminder_proposal' &&
          String(msg.action_payload.proposal_uuid) === String(proposalUuid)
        ) {
          msg.action_payload = {
            ...msg.action_payload,
            ...patch,
            kind: 'charge_reminder_proposal',
          };
        }
      }
    };
    applyPatch(messages.value);
    applyPatch(incognitoMessages.value);
  }

  function notifyChargeReminderEvent(evtPayload) {
    if (!evtPayload || typeof evtPayload !== 'object') return;
    const reminder = evtPayload.reminder || {};
    const sb = evtPayload.snackbar || {};
    const op = String(evtPayload.operation || (reminder.status === 'cancelled' ? 'cancelled' : 'created')).toLowerCase();

    if (evtPayload.proposal?.proposal_uuid) {
      syncChargeReminderProposalAcrossMessages(evtPayload.proposal.proposal_uuid, {
        ...evtPayload.proposal,
        ...(reminder.id ? { created_reminder_id: reminder.id } : {}),
      });
    } else if (op === 'cancelled' && reminder.id) {
      for (const list of [messages.value, incognitoMessages.value]) {
        for (const m of list) {
          if (
            m?.action_payload?.kind === 'charge_reminder_proposal' &&
            Number(m.action_payload.created_reminder_id || 0) === Number(reminder.id) &&
            m.action_payload.status !== 'cancelled'
          ) {
            m.action_payload = { ...m.action_payload, status: 'cancelled' };
          }
        }
      }
    }

    const dedupKey = `${op}:${reminder.id || ''}:${reminder.status || ''}:${sb.title || ''}`;
    if (_handledChargeReminderEvents.has(dedupKey)) return;
    _handledChargeReminderEvents.add(dedupKey);
    if (_handledChargeReminderEvents.size > 100) {
      const firstKey = _handledChargeReminderEvents.values().next().value;
      if (firstKey) _handledChargeReminderEvents.delete(firstKey);
    }

    const isCancelled = op === 'cancelled';
    const statusLabel = isCancelled
      ? tSafe('charge_reminder_status_cancelled', {}, 'Cancelled')
      : tSafe('charge_reminder_status_active', {}, 'Active');

    showSummarySnackbar({
      title: sb.title || (isCancelled
        ? tSafe('charge_reminder_snackbar_cancelled_title', {}, 'Charge Reminder Cancelled')
        : tSafe('charge_reminder_snackbar_created_title', {}, 'Charge Reminder Created')),
      subtitle: sb.subtitle || '',
      icon: isCancelled ? 'mdi-bell-cancel-outline' : 'mdi-bell-check-outline',
      color: '#42A5F5',
      actor: sb.actor_name || auth().user?.name || '',
      details: Array.isArray(sb.details) && sb.details.length > 0
        ? sb.details
        : buildChargeReminderDetails(reminder, statusLabel),
    });

    if (reminder.id) {
      mitt.emit('model-changed', {
        model: 'ChargeReminder',
        action: isCancelled ? 'cancelled' : 'created',
        record_id: Number(reminder.id),
        record_data: reminder,
        _local: true,
      });
    }
  }

  async function confirmChargeReminderProposal(messageOrUuid, maybeUuid) {
    const isStringArg = typeof messageOrUuid === 'string';
    const msg = isStringArg ? null : messageOrUuid;
    const proposalUuid = String(
      maybeUuid ||
      (isStringArg ? messageOrUuid : msg?.action_payload?.proposal_uuid) ||
      ''
    ).trim();
    if (!proposalUuid || chargeReminderActionUuid.value) return { ok: false };

    chargeReminderActionUuid.value = proposalUuid;
    try {
      const { data } = await axios.post(`/api/charge-reminders/proposals/${encodeURIComponent(proposalUuid)}/confirm`);
      const reminder = data?.reminder || {};
      const proposal = data?.proposal || {};
      const sb = data?.snackbar || {};
      const patch = {
        ...proposal,
        status: proposal.status || 'confirmed',
        ...(reminder.id ? { created_reminder_id: reminder.id } : {}),
      };

      syncChargeReminderProposalAcrossMessages(proposalUuid, patch);
      if (msg?.action_payload) {
        msg.action_payload = { ...msg.action_payload, ...patch, kind: 'charge_reminder_proposal' };
      }

      const source = { ...(msg?.action_payload || {}), ...proposal, ...reminder };
      showSummarySnackbar({
        title: sb.title || tSafe('charge_reminder_snackbar_created_title', {}, 'Charge Reminder Created'),
        subtitle: sb.subtitle || data?.message || '',
        icon: 'mdi-bell-check-outline',
        color: '#42A5F5',
        actor: sb.actor_name || auth().user?.name || '',
        details: Array.isArray(sb.details) && sb.details.length > 0
          ? sb.details
          : buildChargeReminderDetails(source, tSafe('charge_reminder_status_active', {}, 'Active')),
      });

      mitt.emit('model-changed', {
        model: 'ChargeReminder',
        action: 'created',
        record_id: Number(reminder.id || 0),
        record_data: reminder,
        _local: true,
      });

      return data;
    } catch (err) {
      const serverProposal = err?.response?.data?.proposal;
      if (serverProposal) {
        syncChargeReminderProposalAcrossMessages(proposalUuid, serverProposal);
      }
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('charge_reminder_confirm_failed', {}, 'Failed to confirm charge reminder proposal'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return { ok: false, error: err };
    } finally {
      chargeReminderActionUuid.value = '';
    }
  }

  async function cancelChargeReminderProposal(messageOrUuid, maybeUuid) {
    const isStringArg = typeof messageOrUuid === 'string';
    const msg = isStringArg ? null : messageOrUuid;
    const proposalUuid = String(
      maybeUuid ||
      (isStringArg ? messageOrUuid : msg?.action_payload?.proposal_uuid) ||
      ''
    ).trim();
    if (!proposalUuid || chargeReminderActionUuid.value) return { ok: false };

    chargeReminderActionUuid.value = proposalUuid;
    try {
      const { data } = await axios.post(`/api/charge-reminders/proposals/${encodeURIComponent(proposalUuid)}/cancel`);
      const proposal = data?.proposal || {};
      const sb = data?.snackbar || {};
      const patch = {
        ...proposal,
        status: proposal.status || 'cancelled',
      };

      syncChargeReminderProposalAcrossMessages(proposalUuid, patch);
      if (msg?.action_payload) {
        msg.action_payload = { ...msg.action_payload, ...patch, kind: 'charge_reminder_proposal' };
      }

      const source = { ...(msg?.action_payload || {}), ...proposal };
      showSummarySnackbar({
        title: sb.title || tSafe('charge_reminder_snackbar_proposal_cancelled_title', {}, 'Proposal Cancelled'),
        subtitle: sb.subtitle || data?.message || '',
        icon: 'mdi-bell-cancel-outline',
        color: '#42A5F5',
        actor: sb.actor_name || auth().user?.name || '',
        details: Array.isArray(sb.details) && sb.details.length > 0
          ? sb.details
          : buildChargeReminderDetails(source, tSafe('charge_reminder_status_cancelled', {}, 'Cancelled')),
      });

      mitt.emit('model-changed', {
        model: 'ChargeReminder',
        action: 'cancelled',
        record_id: Number(proposal?.created_reminder_id || 0),
        record_data: proposal,
        _local: true,
      });

      return data;
    } catch (err) {
      const serverProposal = err?.response?.data?.proposal;
      if (serverProposal) {
        syncChargeReminderProposalAcrossMessages(proposalUuid, serverProposal);
      }
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('charge_reminder_cancel_failed', {}, 'Failed to cancel charge reminder'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return { ok: false, error: err };
    } finally {
      chargeReminderActionUuid.value = '';
    }
  }

  /* ── Stage 4B Mutation Safety & Execution Actions ── */
  function extractDataEntryBatchKey(batch) {
    if (!batch || typeof batch !== 'object') return '';
    if (batch.uuid) return String(batch.uuid);
    if (batch.id !== undefined && batch.id !== null) return String(batch.id);
    return '';
  }

  function resolveDataEntryBatchKey(batchOrId) {
    if (!batchOrId) return '';
    if (typeof batchOrId === 'object') {
      const k = extractDataEntryBatchKey(batchOrId);
      return dataEntryKeyAlias[k] || k;
    }
    const raw = String(batchOrId).trim();
    return dataEntryKeyAlias[raw] || raw;
  }

  function getDataEntryBatch(batchOrId) {
    const key = resolveDataEntryBatchKey(batchOrId);
    return key ? (dataEntryBatches.value[key] || null) : null;
  }

  function extractDataEntryBatchFromPayload(payload) {
    if (!payload || typeof payload !== 'object') return null;
    const candidate = payload.batch
      ?? payload.data_entry_batch
      ?? payload.execution_result?.data_entry_batch
      ?? payload.execution_result?.batch
      ?? payload.result?.data_entry_batch
      ?? payload.result?.batch
      ?? payload.proposal?.data_entry_batch
      ?? payload.proposal?.preview_summary?.data_entry_batch
      ?? payload.preview_summary?.data_entry_batch
      ?? null;
    if (candidate && typeof candidate === 'object') return candidate;
    if (payload.target_table && (payload.uuid || payload.id) && payload.total_rows !== undefined) {
      return payload;
    }
    return null;
  }

  function isDataEntryBatchActive(batch) {
    if (!batch || typeof batch !== 'object') return false;
    const st = String(batch.status || '').toLowerCase();
    if (['queued', 'running', 'validating'].includes(st)) return true;
    const totalChunks = Number(batch.total_chunks || 0);
    const processedChunks = Number(batch.processed_chunks || 0);
    return ['queued', 'running'].includes(st) && totalChunks > 0 && processedChunks < totalChunks;
  }

  function normalizeDataEntryBatch(raw, prev = null) {
    if (!raw || typeof raw !== 'object') return prev;
    const merged = { ...(prev || {}), ...raw };
    const totalChunks = Number(merged.total_chunks ?? 0);
    const processedChunks = Number(merged.processed_chunks ?? 0);
    let progressPct = Number(merged.progress_percentage);
    if (!Number.isFinite(progressPct)) {
      if (totalChunks > 0) {
        progressPct = Math.min(100, Math.round((processedChunks / totalChunks) * 10000) / 100);
      } else {
        const st = String(merged.status || '').toLowerCase();
        progressPct = ['completed', 'partial_completed', 'rolled_back'].includes(st) ? 100 : 0;
      }
    }
    return {
      ...merged,
      total_rows: Number(merged.total_rows ?? 0),
      valid_rows: Number(merged.valid_rows ?? 0),
      invalid_rows: Number(merged.invalid_rows ?? 0),
      total_chunks: totalChunks,
      processed_chunks: processedChunks,
      progress_percentage: progressPct,
      inserted_count: Number(merged.inserted_count ?? 0),
      updated_count: Number(merged.updated_count ?? 0),
      skipped_count: Number(merged.skipped_count ?? 0),
      failed_count: Number(merged.failed_count ?? 0),
      rolled_back_count: Number(merged.rolled_back_count ?? 0),
      is_synthetic: Boolean(merged.is_synthetic),
      warnings: Array.isArray(merged.warnings)
        ? merged.warnings
        : (Array.isArray(merged.warnings_json) ? merged.warnings_json : []),
      validation_summary: merged.validation_summary ?? merged.validation_summary_json ?? [],
      preview_sample: Array.isArray(merged.preview_sample)
        ? merged.preview_sample
        : (Array.isArray(merged.preview_sample_json) ? merged.preview_sample_json : []),
      chunk_errors: Array.isArray(merged.chunk_errors) ? merged.chunk_errors : [],
    };
  }

  function batchMatchesProposal(proposal, batch) {
    if (!proposal || typeof proposal !== 'object' || !batch) return false;
    if (batch.proposal_id && proposal.id && Number(proposal.id) === Number(batch.proposal_id)) return true;
    const pb = proposal.data_entry_batch || proposal.preview_summary?.data_entry_batch;
    if (pb) {
      if (batch.uuid && pb.uuid && String(pb.uuid) === String(batch.uuid)) return true;
      if (batch.id && pb.id && Number(pb.id) === Number(batch.id)) return true;
    }
    return false;
  }

  function syncDataEntryBatchAcrossProposals(batch) {
    if (!batch) return;
    const applyToProposal = (prop) => {
      if (!batchMatchesProposal(prop, batch)) return prop;
      const next = {
        ...prop,
        data_entry_batch: batch,
      };
      if (next.preview_summary && typeof next.preview_summary === 'object' && next.preview_summary.data_entry_batch) {
        next.preview_summary = {
          ...next.preview_summary,
          data_entry_batch: batch,
        };
      }
      if (next.execution_result && typeof next.execution_result === 'object' && next.execution_result.data_entry_batch) {
        next.execution_result = {
          ...next.execution_result,
          data_entry_batch: batch,
        };
      }
      return next;
    };

    if (activeMutationProposal.value && batchMatchesProposal(activeMutationProposal.value, batch)) {
      activeMutationProposal.value = applyToProposal(activeMutationProposal.value);
    }

    const syncList = (list) => {
      if (!Array.isArray(list)) return;
      for (const msg of list) {
        if (!msg) continue;
        if (msg.mutation_proposal && batchMatchesProposal(msg.mutation_proposal, batch)) {
          msg.mutation_proposal = applyToProposal(msg.mutation_proposal);
        }
        if (msg.action_payload?.kind === 'mutation_proposal' && batchMatchesProposal(msg.action_payload, batch)) {
          msg.action_payload = { ...applyToProposal(msg.action_payload), kind: 'mutation_proposal' };
        }
      }
    };
    syncList(messages.value);
    syncList(incognitoMessages.value);
  }

  function upsertDataEntryBatch(rawBatch, { syncProposals = true } = {}) {
    if (!rawBatch || typeof rawBatch !== 'object') return null;
    const rawKey = extractDataEntryBatchKey(rawBatch);
    if (!rawKey) return null;
    if (rawBatch.uuid && rawBatch.id !== undefined && rawBatch.id !== null) {
      dataEntryKeyAlias[String(rawBatch.id)] = String(rawBatch.uuid);
      const idOnlyKey = String(rawBatch.id);
      if (idOnlyKey !== String(rawBatch.uuid) && dataEntryBatches.value[idOnlyKey] && !dataEntryBatches.value[String(rawBatch.uuid)]) {
        dataEntryBatches.value[String(rawBatch.uuid)] = dataEntryBatches.value[idOnlyKey];
        delete dataEntryBatches.value[idOnlyKey];
      }
    }
    const key = resolveDataEntryBatchKey(rawBatch);
    const normalized = normalizeDataEntryBatch(rawBatch, dataEntryBatches.value[key] || null);
    dataEntryBatches.value = {
      ...dataEntryBatches.value,
      [key]: normalized,
    };
    if (syncProposals) {
      syncDataEntryBatchAcrossProposals(normalized);
    }
    return normalized;
  }

  function stopDataEntryPolling(batchId) {
    const key = resolveDataEntryBatchKey(batchId);
    if (key && dataEntryPollers[key]) {
      clearInterval(dataEntryPollers[key]);
      delete dataEntryPollers[key];
    }
    const raw = batchId ? String(batchId) : '';
    if (raw && dataEntryPollers[raw]) {
      clearInterval(dataEntryPollers[raw]);
      delete dataEntryPollers[raw];
    }
  }

  function stopAllDataEntryPolling() {
    for (const k of Object.keys(dataEntryPollers)) {
      clearInterval(dataEntryPollers[k]);
      delete dataEntryPollers[k];
    }
  }

  function startDataEntryPolling(batchId, intervalMs = 2000) {
    const key = resolveDataEntryBatchKey(batchId);
    if (!key || dataEntryPollers[key]) return;
    dataEntryPollers[key] = setInterval(async () => {
      if (dataEntryBatchLoading.value[key]) return;
      const res = await fetchDataEntryBatchStatus(key, { silent: true });
      const latest = res?.batch || dataEntryBatches.value[key];
      if (!res?.ok || !isDataEntryBatchActive(latest)) {
        stopDataEntryPolling(key);
      }
    }, intervalMs);
  }

  function dataEntryStatusColor(status) {
    const st = String(status || '').toLowerCase();
    if (st === 'completed') return '#22c55e';
    if (st === 'partial_completed') return '#f59e0b';
    if (st === 'failed' || st === 'rolled_back') return '#ef4444';
    return '#42A5F5';
  }

  function dataEntryStatusIcon(status) {
    const st = String(status || '').toLowerCase();
    if (st === 'completed') return 'mdi-check-decagram-outline';
    if (st === 'partial_completed') return 'mdi-alert-outline';
    if (st === 'rolled_back') return 'mdi-undo-variant';
    if (st === 'failed') return 'mdi-alert-circle-outline';
    if (st === 'queued' || st === 'running') return 'mdi-progress-clock';
    return 'mdi-database-import-outline';
  }

  function notifyDataEntryBatchStateChange(batch, { force = false, actor = '', realtime = false, subtitle = '' } = {}) {
    if (!batch || typeof batch !== 'object') return;
    const key = extractDataEntryBatchKey(batch) || 'batch';
    const st = String(batch.status || '').toLowerCase();
    const sig = `${key}:${st}:${batch.processed_chunks ?? 0}:${batch.rolled_back_count ?? 0}`;
    if (!force && dataEntryNotified[key] === sig) return;
    dataEntryNotified[key] = sig;

    const statusText = tSafe(`ai_mutation_data_entry_status_${st}`, {}, st || 'updated');
    const shortHash = batch.canonical_hash
      ? `${String(batch.canonical_hash).slice(0, 10)}…`
      : '';

    showSummarySnackbar({
      title: tSafe('ai_mutation_data_entry_snackbar_summary', {}, 'AI Data Entry Batch Updated'),
      subtitle: subtitle
        || batch.error_summary
        || (st === 'partial_completed'
          ? tSafe('ai_mutation_data_entry_partial_warning', {}, 'Partial completion: committed chunks are persisted while remaining or failed chunks require resume or review.')
          : `${batch.target_table || ''} · ${statusText}`),
      icon: dataEntryStatusIcon(st),
      color: dataEntryStatusColor(st),
      actor: actor || auth().user?.name || '',
      realtime: Boolean(realtime),
      details: [
        batch.target_table
          ? { label: tSafe('ai_mutation_data_entry_target_table', {}, 'Target Table'), value: String(batch.target_table), icon: 'mdi-table' }
          : null,
        { label: tSafe('ai_mutation_data_entry_status_label', {}, 'Batch Status'), value: statusText, icon: dataEntryStatusIcon(st) },
        {
          label: tSafe('ai_mutation_data_entry_progress_chunks', {}, 'Chunks Processed'),
          value: `${batch.processed_chunks ?? 0} / ${batch.total_chunks ?? 0}`,
          icon: 'mdi-view-grid-plus-outline',
        },
        { label: tSafe('ai_mutation_data_entry_inserted', {}, 'Inserted'), value: String(batch.inserted_count ?? 0), icon: 'mdi-plus-circle-outline' },
        Number(batch.updated_count ?? 0) > 0
          ? { label: tSafe('ai_mutation_data_entry_updated', {}, 'Updated'), value: String(batch.updated_count), icon: 'mdi-pencil-outline' }
          : null,
        Number(batch.skipped_count ?? 0) > 0
          ? { label: tSafe('ai_mutation_data_entry_skipped', {}, 'Skipped'), value: String(batch.skipped_count), icon: 'mdi-debug-step-over' }
          : null,
        Number(batch.failed_count ?? 0) > 0
          ? { label: tSafe('ai_mutation_data_entry_failed', {}, 'Failed'), value: String(batch.failed_count), icon: 'mdi-alert-circle-outline' }
          : null,
        Number(batch.rolled_back_count ?? 0) > 0
          ? { label: tSafe('ai_mutation_data_entry_rolled_back_count', {}, 'Compensated Rows'), value: String(batch.rolled_back_count), icon: 'mdi-undo-variant' }
          : null,
        shortHash
          ? { label: tSafe('ai_mutation_data_entry_hash_label', {}, 'Batch Hash'), value: shortHash, icon: 'mdi-fingerprint' }
          : null,
      ].filter(Boolean),
    });
  }

  async function fetchDataEntryBatchStatus(batchId, { silent = true } = {}) {
    const key = resolveDataEntryBatchKey(batchId);
    if (!key) return { ok: false };
    const prevStatus = String(dataEntryBatches.value[key]?.status || '').toLowerCase();
    dataEntryBatchLoading.value = { ...dataEntryBatchLoading.value, [key]: true };
    if (!silent) mutationActionError.value = '';
    try {
      const { data } = await axios.get(`/api/ai/data-entry/batches/${encodeURIComponent(key)}`);
      const rawBatch = extractDataEntryBatchFromPayload(data);
      const batch = rawBatch ? upsertDataEntryBatch(rawBatch) : null;
      if (data?.proposal && typeof data.proposal === 'object') {
        syncMutationProposalAcrossMessages(data.proposal, batch ? { data_entry_batch: batch } : {}, false);
      }
      if (batch) {
        const nextStatus = String(batch.status || '').toLowerCase();
        if (
          ['queued', 'running', 'validating'].includes(prevStatus)
          && ['completed', 'partial_completed', 'failed', 'rolled_back'].includes(nextStatus)
        ) {
          notifyDataEntryBatchStateChange(batch, { realtime: true });
          const committedRows = Number(batch.inserted_count || 0) + Number(batch.updated_count || 0);
          const revertedRows = Number(batch.rolled_back_count || 0);
          if (
            nextStatus === 'completed'
            || nextStatus === 'partial_completed'
            || nextStatus === 'rolled_back'
            || committedRows > 0
            || revertedRows > 0
          ) {
            emitAiDomainModelSync({
              batch,
              proposal: data?.proposal || null,
              responseData: data,
              isRollback: nextStatus === 'rolled_back',
              source: 'ai_data_entry',
            });
          }
        }
        if (!isDataEntryBatchActive(batch)) {
          stopDataEntryPolling(key);
        }
      }
      return { ok: true, batch, data };
    } catch (err) {
      if (!silent) {
        return handleStage4bError(err, null, {
          fallbackMsgKey: 'an_error_occurred',
          fallbackMsg: 'An error occurred',
        });
      }
      return { ok: false, message: err?.response?.data?.message || err?.message || '' };
    } finally {
      const nextLoading = { ...dataEntryBatchLoading.value };
      delete nextLoading[key];
      dataEntryBatchLoading.value = nextLoading;
    }
  }

  async function resumeDataEntryBatch(batchId) {
    const key = resolveDataEntryBatchKey(batchId);
    if (!key) return { ok: false };
    dataEntryActionLoading.value = true;
    dataEntryActionBatchId.value = key;
    dataEntryActionKind.value = 'resume';
    mutationActionError.value = '';
    try {
      const { data } = await axios.post(`/api/ai/data-entry/batches/${encodeURIComponent(key)}/resume`);
      const rawBatch = extractDataEntryBatchFromPayload(data);
      const batch = rawBatch ? upsertDataEntryBatch(rawBatch) : (await fetchDataEntryBatchStatus(key, { silent: true }))?.batch;
      if (data?.proposal && typeof data.proposal === 'object') {
        syncMutationProposalAcrossMessages(data.proposal, batch ? { data_entry_batch: batch } : {}, true);
      }
      if (batch) {
        notifyDataEntryBatchStateChange(batch, {
          force: true,
          actor: auth().user?.name || '',
          realtime: true,
          subtitle: data?.message || '',
        });
        mitt.emit('model-changed', {
          model: 'AiDataEntryBatch',
          action: 'updated',
          record_id: Number(batch.id || 0),
          record_data: batch,
          _local: true,
        });
        const resumedStatus = String(batch.status || '').toLowerCase();
        const resumedCommitted = Number(batch.inserted_count || 0) + Number(batch.updated_count || 0);
        if (
          data?.executed
          || resumedStatus === 'completed'
          || (resumedStatus === 'partial_completed' && resumedCommitted > 0)
          || (!isDataEntryBatchActive(batch) && resumedCommitted > 0)
        ) {
          emitAiDomainModelSync({
            batch,
            proposal: data?.proposal || null,
            responseData: data,
            source: 'ai_data_entry',
          });
        }
        if (isDataEntryBatchActive(batch)) {
          startDataEntryPolling(extractDataEntryBatchKey(batch) || key);
        }
      }
      return { ok: true, batch, data };
    } catch (err) {
      return handleStage4bError(err, null, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'Failed to resume data entry batch',
      });
    } finally {
      dataEntryActionLoading.value = false;
      dataEntryActionBatchId.value = null;
      dataEntryActionKind.value = '';
    }
  }

  async function rollbackDataEntryBatch(batchId) {
    const key = resolveDataEntryBatchKey(batchId);
    if (!key) return { ok: false };
    dataEntryActionLoading.value = true;
    dataEntryActionBatchId.value = key;
    dataEntryActionKind.value = 'rollback';
    mutationActionError.value = '';
    try {
      const { data } = await axios.post(`/api/ai/data-entry/batches/${encodeURIComponent(key)}/rollback`);
      const rawBatch = extractDataEntryBatchFromPayload(data);
      const batch = rawBatch ? upsertDataEntryBatch(rawBatch) : (await fetchDataEntryBatchStatus(key, { silent: true }))?.batch;
      if (data?.proposal && typeof data.proposal === 'object') {
        syncMutationProposalAcrossMessages(data.proposal, batch ? { data_entry_batch: batch } : {}, true);
      }
      stopDataEntryPolling(key);
      if (batch) {
        notifyDataEntryBatchStateChange(batch, {
          force: true,
          actor: auth().user?.name || '',
          realtime: true,
          subtitle: data?.message || '',
        });
        mitt.emit('model-changed', {
          model: 'AiDataEntryBatch',
          action: 'updated',
          record_id: Number(batch.id || 0),
          record_data: batch,
          _local: true,
        });
        const revertedCount = Number(data?.reverted_count ?? batch.rolled_back_count ?? 0);
        if (data?.rolled_back || String(batch.status || '').toLowerCase() === 'rolled_back' || revertedCount > 0) {
          emitAiDomainModelSync({
            batch,
            proposal: data?.proposal || null,
            responseData: data,
            action: 'deleted',
            recordData: {
              operation: 'rollback',
              rolled_back_count: revertedCount,
              affected_count: revertedCount,
            },
            isRollback: true,
            source: 'ai_data_entry',
          });
        }
      }
      return { ok: true, batch, data };
    } catch (err) {
      return handleStage4bError(err, null, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'Failed to rollback data entry batch',
      });
    } finally {
      dataEntryActionLoading.value = false;
      dataEntryActionBatchId.value = null;
      dataEntryActionKind.value = '';
    }
  }

  function syncMutationProposalAcrossMessages(proposal, extra = {}, setActive = false) {
    if (!proposal || typeof proposal !== 'object' || !proposal.uuid) return;
    const rawBatch = extra.data_entry_batch
      || proposal.data_entry_batch
      || proposal.preview_summary?.data_entry_batch
      || proposal.execution_result?.data_entry_batch
      || null;
    const cachedBatch = rawBatch ? upsertDataEntryBatch(rawBatch, { syncProposals: false }) : null;
    const merged = {
      ...proposal,
      ...extra,
      ...(cachedBatch ? { data_entry_batch: cachedBatch } : {}),
    };
    if (cachedBatch && isDataEntryBatchActive(cachedBatch)) {
      startDataEntryPolling(extractDataEntryBatchKey(cachedBatch));
    }
    if (setActive || activeMutationProposal.value?.uuid === proposal.uuid) {
      activeMutationProposal.value = {
        ...(activeMutationProposal.value?.uuid === proposal.uuid ? activeMutationProposal.value : {}),
        ...merged,
      };
    }

    const syncList = (list) => {
      if (!Array.isArray(list)) return;
      for (const msg of list) {
        if (!msg) continue;
        if (msg.mutation_proposal?.uuid === proposal.uuid) {
          msg.mutation_proposal = { ...msg.mutation_proposal, ...merged };
        }
        if (msg.action_payload?.kind === 'mutation_proposal' && msg.action_payload?.uuid === proposal.uuid) {
          msg.action_payload = { ...msg.action_payload, ...merged, kind: 'mutation_proposal' };
        }
        if (
          proposal.ai_message_id
          && Number(msg.id) === Number(proposal.ai_message_id)
          && !msg.mutation_proposal
        ) {
          msg.mutation_proposal = { ...merged };
          if (!msg.action_payload) {
            msg.action_payload = { ...merged, kind: 'mutation_proposal' };
          }
        }
      }
    };

    syncList(messages.value);
    syncList(incognitoMessages.value);
  }

  function handleStage4bError(err, uuid, {
    fallbackMsgKey = 'an_error_occurred',
    fallbackMsg = 'An error occurred',
    fallbackTitleKey = 'ai_mutation_snackbar_error_title',
    fallbackTitle = 'Safety Preview Blocked',
    setExecutionResult = false,
    showSnackbar = true,
  } = {}) {
    const status = err?.response?.status;
    const errData = err?.response?.data || {};
    const code = String(errData?.code || '');
    const firstValidationErr = errData?.errors && typeof errData.errors === 'object'
      ? Object.values(errData.errors).flat().find(Boolean)
      : '';
    const errMsg = errData.message || firstValidationErr || err?.message || tSafe(fallbackMsgKey, {}, fallbackMsg);

    mutationActionError.value = errMsg;
    if (setExecutionResult) {
      lastMutationExecutionResult.value = { ok: false, status, ...errData };
    }

    if (status === 423) {
      if (code === 'kill_switch_blocked' || code === 'kill_switch_disabled') {
        mutationStatus.value = {
          ...mutationStatus.value,
          enabled: false,
          execution_allowed: false,
        };
      } else if (code === 'execution_disabled') {
        mutationStatus.value = {
          ...mutationStatus.value,
          execution_allowed: false,
        };
      }
    }

    const errBatchRaw = extractDataEntryBatchFromPayload(errData);
    const errBatch = errBatchRaw ? upsertDataEntryBatch(errBatchRaw, { syncProposals: false }) : null;

    const extraSync = {
      ...(errData.audit_ref ? { audit_ref: errData.audit_ref } : {}),
      ...(errBatch ? { data_entry_batch: errBatch } : {}),
      ...(setExecutionResult ? { execution_result: lastMutationExecutionResult.value } : {}),
    };

    if (errBatch) {
      const committedPartial = Number(errBatch.inserted_count || 0) + Number(errBatch.updated_count || 0);
      const revertedPartial = Number(errData.reverted_count ?? errBatch.rolled_back_count ?? 0);
      if (errData.partial_rollback && revertedPartial > 0) {
        emitAiDomainModelSync({
          batch: errBatch,
          proposal: errData.proposal || null,
          responseData: errData,
          action: 'deleted',
          recordData: {
            operation: 'rollback',
            rolled_back_count: revertedPartial,
            affected_count: revertedPartial,
          },
          isRollback: true,
          source: 'ai_data_entry',
        });
      } else if (
        (errData.partial_completed || String(errBatch.status || '').toLowerCase() === 'partial_completed')
        && committedPartial > 0
      ) {
        emitAiDomainModelSync({
          batch: errBatch,
          proposal: errData.proposal || null,
          responseData: errData,
          source: 'ai_data_entry',
        });
      }
    }

    if (errData.proposal && typeof errData.proposal === 'object') {
      syncMutationProposalAcrossMessages(errData.proposal, extraSync, true);
    } else if (status === 409 && uuid && activeMutationProposal.value?.uuid === uuid) {
      const nextStatus = code === 'proposal_expired'
        ? 'expired'
        : (code === 'proposal_cancelled' ? 'cancelled' : 'conflict');
      syncMutationProposalAcrossMessages(
        activeMutationProposal.value,
        {
          status: nextStatus,
          error_message: errMsg,
          ...extraSync,
        },
        true
      );
    }

    if (showSnackbar) {
      let title = tSafe(fallbackTitleKey, {}, fallbackTitle);
      let icon = 'mdi-shield-alert-outline';
      let color = 'error';

      if (status === 423) {
        if (code === 'execution_disabled') {
          title = tSafe('ai_mutation_snackbar_execute_blocked_title', {}, 'Execution Blocked');
          icon = 'mdi-shield-lock-outline';
          color = 'warning';
        } else {
          title = tSafe('ai_mutation_kill_switch_title', {}, 'AI Mutations Disabled');
          icon = 'mdi-power-plug-off-outline';
          color = 'warning';
        }
      } else if (status === 409) {
        if (code === 'proposal_expired') {
          title = tSafe('ai_mutation_expired_label', {}, 'Expired');
          icon = 'mdi-timer-off-outline';
        } else {
          title = tSafe('ai_mutation_snackbar_conflict_title', {}, 'Concurrency Conflict (409)');
          icon = 'mdi-source-branch-sync';
        }
        color = 'warning';
      } else if (status === 422 && code === 'challenge_failed') {
        title = tSafe('ai_mutation_challenge_failed_title', {}, 'Challenge Verification Failed');
        icon = 'mdi-shield-key-outline';
        color = 'error';
      }

      showSummarySnackbar({
        title,
        subtitle: errMsg,
        icon,
        color,
        details: errData.audit_ref
          ? [{ label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(errData.audit_ref), icon: 'mdi-file-document-check-outline' }]
          : [],
      });
    }

    return { ok: false, message: errMsg, status, code, data: errData };
  }

  async function fetchMutationStatus() {
    if (!canAccessAiChat()) {
      return mutationStatus.value;
    }
    try {
      const { data } = await axios.get('/api/ai/mutations/status');
      mutationStatus.value = {
        enabled: Boolean(data?.enabled),
        stage: String(data?.stage || '4f_shipping_pilot'),
        execution_allowed: Boolean(data?.execution_allowed),
        allowed_modules: Array.isArray(data?.allowed_modules) ? data.allowed_modules : ['spare_parts'],
        permissions: (data?.permissions && typeof data.permissions === 'object') ? data.permissions : {},
      };
      return mutationStatus.value;
    } catch (err) {
      const status = err?.response?.status;
      const errData = err?.response?.data || {};
      if (status === 423) {
        mutationStatus.value = {
          ...mutationStatus.value,
          enabled: (errData?.code === 'kill_switch_blocked' || errData?.code === 'kill_switch_disabled')
            ? false
            : mutationStatus.value.enabled,
          execution_allowed: false,
        };
      }
      console.warn('[aiChat] fetchMutationStatus failed:', err);
      return mutationStatus.value;
    }
  }

  function openMutationPreview(proposal) {
    mutationActionError.value = '';
    lastMutationExecutionResult.value = proposal?.execution_result || null;
    const rawBatch = extractDataEntryBatchFromPayload(proposal);
    const cachedBatch = rawBatch ? upsertDataEntryBatch(rawBatch, { syncProposals: false }) : null;
    activeMutationProposal.value = proposal
      ? {
          ...proposal,
          ...(cachedBatch ? { data_entry_batch: cachedBatch } : {}),
        }
      : null;
    const batchKey = extractDataEntryBatchKey(cachedBatch);
    if (batchKey && isDataEntryBatchActive(cachedBatch)) {
      fetchDataEntryBatchStatus(batchKey, { silent: true });
      startDataEntryPolling(batchKey);
    }
  }

  function closeMutationPreview() {
    activeMutationProposal.value = null;
    mutationActionLoading.value = false;
    mutationExecuting.value = false;
    mutationActionError.value = '';
    lastMutationExecutionResult.value = null;
    activeImageExtractionDraft.value = null;
    activeImageExtractionMessageId.value = null;
    imageExtractionModules.value = [];
    imageExtractionOptions.value = {};
    imageExtractionAnalyzing.value = false;
    imageExtractionOptionsLoading.value = false;
    imageExtractionSaving.value = false;
    imageExtractionError.value = '';
    imageExtractionFieldErrors.value = {};
    imageExtractionLastStatus.value = null;
  }

  async function proposeChargeMutation({
    action_name,
    payload,
    duplicate_policy = 'reject',
    conversation_id = null,
    ai_message_id = null,
    agent_run_id = null,
    idempotency_key = null,
    summary = '',
  } = {}) {
    mutationActionLoading.value = true;
    mutationActionError.value = '';
    try {
      const requestBody = {
        module_key: 'charges',
        action_name,
        payload: payload ?? {},
        duplicate_policy: duplicate_policy || 'reject',
      };
      if (conversation_id !== null && conversation_id !== undefined) {
        requestBody.conversation_id = conversation_id;
      }
      if (ai_message_id !== null && ai_message_id !== undefined) {
        requestBody.ai_message_id = ai_message_id;
      }
      if (agent_run_id !== null && agent_run_id !== undefined) {
        requestBody.agent_run_id = agent_run_id;
      }
      if (idempotency_key !== null && idempotency_key !== undefined && String(idempotency_key).trim() !== '') {
        requestBody.idempotency_key = String(idempotency_key).trim();
      }
      if (summary !== null && summary !== undefined && String(summary).trim() !== '') {
        requestBody.summary = String(summary).trim();
      }

      const { data } = await axios.post('/api/ai/mutations/charges/proposals', requestBody);
      let proposal = data?.proposal || (data?.uuid ? data : null);

      if (proposal?.uuid) {
        syncMutationProposalAcrossMessages(proposal, {}, true);
        if (!proposal.preview_summary) {
          const refreshed = await fetchMutationProposal(proposal.uuid);
          if (refreshed?.proposal) {
            proposal = refreshed.proposal;
          }
        }
        openMutationPreview(proposal);
      }

      const fin = proposal?.preview_summary?.financial_summary;
      const totalTtc = fin?.total_ttc;
      const currency = fin?.currency || 'MAD';
      const actionLabel = proposal?.action_name || action_name || '';

      showSummarySnackbar({
        title: tSafe(
          'ai_mutation_charges_snackbar_staged',
          {},
          'Charges financial proposal staged for human confirmation'
        ),
        subtitle: proposal?.preview_summary?.summary_text || summary || actionLabel,
        icon: 'mdi-shield-check-outline',
        color: '#42A5F5',
        actor: auth().user?.name || '',
        details: [
          { label: tSafe('ai_mutation_module', {}, 'Module'), value: proposal?.module_key || 'charges', icon: 'mdi-view-grid-outline' },
          actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
          totalTtc !== undefined && totalTtc !== null
            ? {
                label: tSafe('ai_mutation_charges_total_ttc', {}, 'Total (TTC)'),
                value: `${Number(totalTtc).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`,
                icon: 'mdi-cash-multiple',
              }
            : null,
        ].filter(Boolean),
      });

      return data;
    } catch (err) {
      return handleStage4bError(err, null, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'An error occurred',
        fallbackTitleKey: 'ai_mutation_snackbar_error_title',
        fallbackTitle: 'Safety Preview Blocked',
      });
    } finally {
      mutationActionLoading.value = false;
    }
  }

  async function proposeProductionMutation({
    action_name,
    payload,
    duplicate_policy = 'reject',
    conversation_id = null,
    ai_message_id = null,
    agent_run_id = null,
    idempotency_key = null,
    summary = '',
  } = {}) {
    mutationActionLoading.value = true;
    mutationActionError.value = '';
    try {
      const requestBody = {
        module_key: 'production',
        action_name,
        payload: payload ?? {},
        duplicate_policy: duplicate_policy || 'reject',
      };
      if (conversation_id !== null && conversation_id !== undefined) {
        requestBody.conversation_id = conversation_id;
      }
      if (ai_message_id !== null && ai_message_id !== undefined) {
        requestBody.ai_message_id = ai_message_id;
      }
      if (agent_run_id !== null && agent_run_id !== undefined) {
        requestBody.agent_run_id = agent_run_id;
      }
      if (idempotency_key !== null && idempotency_key !== undefined && String(idempotency_key).trim() !== '') {
        requestBody.idempotency_key = String(idempotency_key).trim();
      }
      if (summary !== null && summary !== undefined && String(summary).trim() !== '') {
        requestBody.summary = String(summary).trim();
      }

      const { data } = await axios.post('/api/ai/mutations/production/proposals', requestBody);
      let proposal = data?.proposal || (data?.uuid ? data : null);

      if (proposal?.uuid) {
        syncMutationProposalAcrossMessages(proposal, {}, true);
        if (!proposal.preview_summary) {
          const refreshed = await fetchMutationProposal(proposal.uuid);
          if (refreshed?.proposal) {
            proposal = refreshed.proposal;
          }
        }
        openMutationPreview(proposal);
      }

      const prodSum = proposal?.preview_summary?.production_summary;
      const totalWeight = prodSum?.total_weight_kg ?? prodSum?.total_weight;
      const totalPrice = prodSum?.total_price_mad ?? prodSum?.total_price;
      const currency = prodSum?.currency || 'MAD';
      const actionLabel = proposal?.action_name || action_name || '';

      showSummarySnackbar({
        title: tSafe(
          'ai_mutation_production_snackbar_staged',
          {},
          'Production proposal staged for human confirmation'
        ),
        subtitle: proposal?.preview_summary?.summary_text || summary || actionLabel,
        icon: 'mdi-factory',
        color: '#00897B',
        actor: auth().user?.name || '',
        details: [
          { label: tSafe('ai_mutation_module', {}, 'Module'), value: proposal?.module_key || 'production', icon: 'mdi-view-grid-outline' },
          actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
          totalWeight !== undefined && totalWeight !== null
            ? {
                label: tSafe('ai_mutation_production_total_weight', {}, 'Total Output Weight'),
                value: `${Number(totalWeight).toLocaleString()} Kg`,
                icon: 'mdi-scale',
              }
            : null,
          totalPrice !== undefined && totalPrice !== null
            ? {
                label: tSafe('ai_mutation_production_total_value', {}, 'Total Value (MAD)'),
                value: `${Number(totalPrice).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`,
                icon: 'mdi-cash-multiple',
              }
            : null,
        ].filter(Boolean),
      });

      return data;
    } catch (err) {
      return handleStage4bError(err, null, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'An error occurred',
        fallbackTitleKey: 'ai_mutation_snackbar_error_title',
        fallbackTitle: 'Safety Preview Blocked',
      });
    } finally {
      mutationActionLoading.value = false;
    }
  }

  async function proposeShippingMutation({
    action_name,
    payload,
    duplicate_policy = 'reject',
    conversation_id = null,
    ai_message_id = null,
    agent_run_id = null,
    idempotency_key = null,
    summary = '',
  } = {}) {
    mutationActionLoading.value = true;
    mutationActionError.value = '';
    try {
      const requestBody = {
        module_key: 'shippings',
        action_name,
        payload: payload ?? {},
        duplicate_policy: duplicate_policy || 'reject',
      };
      if (conversation_id !== null && conversation_id !== undefined) {
        requestBody.conversation_id = conversation_id;
      }
      if (ai_message_id !== null && ai_message_id !== undefined) {
        requestBody.ai_message_id = ai_message_id;
      }
      if (agent_run_id !== null && agent_run_id !== undefined) {
        requestBody.agent_run_id = agent_run_id;
      }
      if (idempotency_key !== null && idempotency_key !== undefined && String(idempotency_key).trim() !== '') {
        requestBody.idempotency_key = String(idempotency_key).trim();
      }
      if (summary !== null && summary !== undefined && String(summary).trim() !== '') {
        requestBody.summary = String(summary).trim();
      }

      const { data } = await axios.post('/api/ai/mutations/shippings/proposals', requestBody);
      let proposal = data?.proposal || (data?.uuid ? data : null);

      if (proposal?.uuid) {
        syncMutationProposalAcrossMessages(proposal, {}, true);
        if (!proposal.preview_summary) {
          const refreshed = await fetchMutationProposal(proposal.uuid);
          if (refreshed?.proposal) {
            proposal = refreshed.proposal;
          }
        }
        openMutationPreview(proposal);
      }

      const shipSum = proposal?.preview_summary?.shipping_summary;
      const fin = proposal?.preview_summary?.financial_summary;
      const totalTtc = shipSum?.total_ttc ?? fin?.total_ttc;
      const totalWeight = shipSum?.total_weight_kg ?? fin?.total_weight_kg;
      const currency = shipSum?.currency || fin?.currency || 'MAD';
      const actionLabel = proposal?.action_name || action_name || '';

      showSummarySnackbar({
        title: tSafe(
          'ai_mutation_shipping_snackbar_staged',
          {},
          'Shipping financial proposal staged for human confirmation'
        ),
        subtitle: proposal?.preview_summary?.summary_text || summary || actionLabel,
        icon: 'mdi-truck-fast-outline',
        color: '#4643a0',
        actor: auth().user?.name || '',
        details: [
          { label: tSafe('ai_mutation_module', {}, 'Module'), value: proposal?.module_key || 'shippings', icon: 'mdi-view-grid-outline' },
          actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
          totalWeight !== undefined && totalWeight !== null
            ? {
                label: tSafe('ai_mutation_shipping_total_weight', {}, 'Total Shipped Weight'),
                value: `${Number(totalWeight).toLocaleString()} Kg`,
                icon: 'mdi-scale',
              }
            : null,
          totalTtc !== undefined && totalTtc !== null
            ? {
                label: tSafe('ai_mutation_shipping_total_ttc', {}, 'Total (TTC)'),
                value: `${Number(totalTtc).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`,
                icon: 'mdi-cash-multiple',
              }
            : null,
        ].filter(Boolean),
      });

      return data;
    } catch (err) {
      return handleStage4bError(err, null, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'An error occurred',
        fallbackTitleKey: 'ai_mutation_snackbar_error_title',
        fallbackTitle: 'Safety Preview Blocked',
      });
    } finally {
      mutationActionLoading.value = false;
    }
  }

  async function fetchMutationProposal(uuid) {
    if (!uuid) return { ok: false };
    mutationActionLoading.value = true;
    mutationActionError.value = '';
    try {
      const { data } = await axios.get(`/api/ai/mutations/proposals/${encodeURIComponent(uuid)}`);
      const proposal = data?.proposal || (data?.uuid ? data : null);
      const batchObj = extractDataEntryBatchFromPayload(data) || extractDataEntryBatchFromPayload(proposal);
      if (proposal) {
        if (data?.execution_result || proposal.execution_result) {
          lastMutationExecutionResult.value = data?.execution_result || proposal.execution_result;
        }
        syncMutationProposalAcrossMessages(
          proposal,
          {
            ...(data?.audit_ref ? { audit_ref: data.audit_ref } : {}),
            ...(batchObj ? { data_entry_batch: batchObj } : {}),
          },
          true
        );
      } else if (batchObj) {
        upsertDataEntryBatch(batchObj);
      }
      return data;
    } catch (err) {
      return handleStage4bError(err, uuid, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'An error occurred',
        showSnackbar: false,
      });
    } finally {
      mutationActionLoading.value = false;
    }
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
        ? { ...activeMutationProposal.value, status: 'confirmed' }
        : null);
      const batchObj = extractDataEntryBatchFromPayload(data) || extractDataEntryBatchFromPayload(updatedProposal);
      if (updatedProposal) {
        syncMutationProposalAcrossMessages(
          updatedProposal,
          {
            ...(data?.audit_ref ? { audit_ref: data.audit_ref } : {}),
            ...(batchObj ? { data_entry_batch: batchObj } : {}),
          },
          true
        );
      }

      const sb = data?.snackbar || {};
      const modLabel = updatedProposal?.module_key || sb.module_key || '';
      const modLower = String(modLabel).toLowerCase();
      const isCharges = modLower === 'charges';
      const isProduction = modLower === 'production';
      const isShipping = modLower === 'shippings';
      const isDataEntry = modLower === 'data_entry';
      const opTypeLower = String(updatedProposal?.operation_type || '').toLowerCase();
      const isTrash = modLower === 'trash' || ['soft_delete', 'restore'].includes(opTypeLower);
      const isTrashRestore = isTrash && (opTypeLower === 'restore' || String(updatedProposal?.action_name || '').toLowerCase().includes('restore'));
      const actionLabel = updatedProposal?.action_name || sb.action_name || '';
      const targetCount = updatedProposal?.target_count ?? sb.target_count;
      const isExecutable = Boolean(updatedProposal?.executable ?? sb.executable);
      showSummarySnackbar({
        title: sb.title || tSafe('ai_mutation_snackbar_confirmed_title', {}, 'Proposal Confirmed'),
        subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_snackbar_confirmed_desc', {}, 'Confirmation recorded in audit log.'),
        icon: sb.icon || (isTrash ? (isTrashRestore ? 'mdi-restore' : 'mdi-trash-can-outline') : (isProduction ? 'mdi-factory' : (isShipping ? 'mdi-truck-fast-outline' : (isDataEntry ? 'mdi-database-import-outline' : 'mdi-shield-check-outline')))),
        color: sb.color || (isTrash ? (isTrashRestore ? '#10B981' : '#D97706') : (isProduction ? '#00897B' : (isShipping ? '#4643a0' : ((isCharges || isDataEntry) ? '#42A5F5' : (isExecutable ? '#2563EB' : '#42A5F5'))))),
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
      return handleStage4bError(err, uuid, {
        fallbackMsgKey: 'ai_mutation_confirm_failed',
        fallbackMsg: 'Failed to confirm mutation preview',
        fallbackTitleKey: 'ai_mutation_snackbar_error_title',
        fallbackTitle: 'Safety Preview Blocked',
      });
    } finally {
      mutationActionLoading.value = false;
    }
  }

  async function executeMutationProposal(uuid, { proposal_hash } = {}) {
    if (!uuid) return { ok: false };
    mutationExecuting.value = true;
    mutationActionError.value = '';
    try {
      const payload = {
        proposal_hash: proposal_hash ?? activeMutationProposal.value?.proposal_hash ?? '',
      };
      const { data } = await axios.post(`/api/ai/mutations/proposals/${encodeURIComponent(uuid)}/execute`, payload);
      lastMutationExecutionResult.value = data || null;

      const updatedProposal = data?.proposal || (activeMutationProposal.value
        ? {
            ...activeMutationProposal.value,
            status: data?.queued ? 'queued' : (data?.executed ? 'executed' : activeMutationProposal.value.status),
          }
        : null);

      const batchObj = extractDataEntryBatchFromPayload(data) || extractDataEntryBatchFromPayload(updatedProposal);
      const cachedBatch = batchObj ? upsertDataEntryBatch(batchObj, { syncProposals: false }) : null;

      if (updatedProposal) {
        syncMutationProposalAcrossMessages(
          updatedProposal,
          {
            ...(data?.audit_ref ? { audit_ref: data.audit_ref } : {}),
            ...(cachedBatch ? { data_entry_batch: cachedBatch } : {}),
            execution_result: data,
          },
          true
        );
      }

      const sb = data?.snackbar || {};
      const modLabel = updatedProposal?.module_key || sb.module_key || 'spare_parts';
      const modLower = String(modLabel).toLowerCase();
      const isCharges = modLower === 'charges';
      const isProduction = modLower === 'production';
      const isShipping = modLower === 'shippings';
      const isDataEntry = modLower === 'data_entry' || Boolean(cachedBatch);
      const opTypeLower = String(updatedProposal?.operation_type || data?.realtime_sync?.operation_type || '').toLowerCase();
      const isTrash = modLower === 'trash' || ['soft_delete', 'restore'].includes(opTypeLower);
      const realtimeSync = (data?.realtime_sync && typeof data.realtime_sync === 'object')
        ? data.realtime_sync
        : ((data?.execution_result?.realtime_sync && typeof data.execution_result.realtime_sync === 'object')
            ? data.execution_result.realtime_sync
            : ((data?.result?.realtime_sync && typeof data.result.realtime_sync === 'object') ? data.result.realtime_sync : null));
      const actionLabel = updatedProposal?.action_name || sb.action_name || '';
      const affectedCount = data?.affected_count ?? updatedProposal?.target_count ?? sb.affected_count;
      const auditRef = data?.audit_ref || updatedProposal?.audit_ref || sb.audit_ref || '';
      const execRes = (data?.execution_result && typeof data.execution_result === 'object') ? data.execution_result : null;
      const movementObj = data?.movement || data?.spare_part_movement || data?.result?.movement || execRes?.movement || execRes?.opening_movement || null;
      const partObj = data?.spare_part || data?.result?.spare_part || execRes?.spare_part || null;
      const chargeObj = data?.charge || data?.result?.charge || execRes?.charge || null;
      const productionObj = data?.production || data?.result?.production || execRes?.production || null;
      const shippingObj = data?.shipping || data?.result?.shipping || execRes?.shipping || null;
      const resolvedProductionId = Number(productionObj?.id || data?.production_id || data?.result?.production_id || execRes?.production_id || 0) || 0;
      const resolvedShippingId = Number(shippingObj?.id || data?.shipping_id || data?.result?.shipping_id || execRes?.shipping_id || 0) || 0;
      const resolvedChargeId = Number(chargeObj?.id || data?.charge_id || data?.result?.charge_id || execRes?.charge_id || 0) || 0;
      const resolvedPartId = Number(partObj?.id || data?.spare_part_id || data?.result?.spare_part_id || execRes?.spare_part_id || 0) || 0;
      const resolvedMovementId = Number(
        movementObj?.id
        || data?.movement_id
        || data?.opening_movement_id
        || execRes?.movement_id
        || execRes?.opening_movement_id
        || 0
      ) || 0;
      const movementRef = movementObj?.reference || data?.movement_reference || execRes?.movement_reference || '';
      const partRef = partObj?.reference || data?.spare_part_reference || execRes?.spare_part_reference || '';

      if (cachedBatch && (data?.queued || isDataEntryBatchActive(cachedBatch))) {
        const bKey = extractDataEntryBatchKey(cachedBatch);
        if (bKey) startDataEntryPolling(bKey);
      }

      const wasExecuted = Boolean(data?.executed || String(updatedProposal?.status || '').toLowerCase() === 'executed');
      if (wasExecuted && !data?.idempotent_replay) {
        if (isDataEntry) {
          if (cachedBatch) {
            notifyDataEntryBatchStateChange(cachedBatch, {
              force: true,
              actor: sb.actor_name || sb.actor || auth().user?.name || '',
              realtime: true,
              subtitle: sb.subtitle || data?.message || '',
            });
            mitt.emit('model-changed', {
              model: 'AiDataEntryBatch',
              action: 'updated',
              record_id: Number(cachedBatch.id || 0),
              record_data: cachedBatch,
              _local: true,
            });
            const committedRows = Number(cachedBatch.inserted_count || 0) + Number(cachedBatch.updated_count || 0);
            const batchSt = String(cachedBatch.status || '').toLowerCase();
            if (batchSt === 'completed' || batchSt === 'partial_completed' || committedRows > 0) {
              emitAiDomainModelSync({
                batch: cachedBatch,
                proposal: updatedProposal,
                responseData: data,
                source: 'ai_data_entry',
              });
            }
          } else {
            const fallbackTable =
              updatedProposal?.normalized_payload?.target_table
              || updatedProposal?.preview_summary?.target_table
              || data?.target_table
              || '';
            if (fallbackTable) {
              emitAiDomainModelSync({
                batch: {
                  uuid: updatedProposal?.normalized_payload?.batch_uuid || data?.batch_uuid || '',
                  target_table: fallbackTable,
                  status: 'completed',
                  inserted_count: Number(affectedCount || 0),
                },
                proposal: updatedProposal,
                responseData: data,
                source: 'ai_data_entry',
              });
            }
            showSummarySnackbar({
              title: sb.title || tSafe('ai_mutation_data_entry_snackbar_summary', {}, 'AI Data Entry Batch Updated'),
              subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_data_entry_subtitle', {}, 'Server-validated, chunked, and auditable batch data entry'),
              icon: sb.icon || 'mdi-database-import-outline',
              color: sb.color || '#22c55e',
              actor: sb.actor_name || sb.actor || auth().user?.name || '',
              realtime: true,
              details: [
                modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
                actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
                affectedCount !== undefined ? { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(affectedCount), icon: 'mdi-layers-triple-outline' } : null,
                auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
              ].filter(Boolean),
            });
          }
        } else if (isTrash) {
          const isRestoreExec = Boolean(
            realtimeSync?.restored
            || opTypeLower === 'restore'
            || String(actionLabel || '').toLowerCase().includes('restore')
            || Number(realtimeSync?.restored_count ?? data?.restored_count ?? 0) > 0
          );
          const syncModel = resolveTrashModelName(updatedProposal, data);
          const syncAction = realtimeSync?.action || (isRestoreExec ? 'created' : 'deleted');
          const trashCount = Number(
            (isRestoreExec
              ? (realtimeSync?.restored_count ?? data?.restored_count ?? realtimeSync?.inserted_count)
              : (realtimeSync?.deleted_count ?? data?.deleted_count))
            ?? affectedCount
            ?? 0
          );
          const trashEntityLabel =
            updatedProposal?.preview_summary?.entity_label
            || realtimeSync?.entity
            || updatedProposal?.preview_summary?.entity
            || syncModel
            || 'records';

          if (syncModel) {
            emitAiDomainModelSync({
              model: syncModel,
              action: syncAction,
              recordId: Number(realtimeSync?.record_id ?? 0) || 0,
              recordData: {
                ...(realtimeSync || {}),
                is_bulk_summary: true,
                requires_refresh: true,
                source: 'ai_mutation',
                ai_mutation: true,
                affected_count: trashCount,
                ...(isRestoreExec
                  ? { restored: true, restored_count: trashCount, inserted_count: trashCount }
                  : { restored: false, deleted_count: trashCount }),
              },
              responseData: data,
              proposal: updatedProposal,
              source: 'ai_mutation',
            });
          }

          const syncedDates = Array.isArray(realtimeSync?.affected_dates)
            ? realtimeSync.affected_dates
            : (Array.isArray(updatedProposal?.preview_summary?.affected_dates) ? updatedProposal.preview_summary.affected_dates : []);
          const dateDetail = syncedDates.length
            ? (syncedDates.length <= 3 ? syncedDates.join(', ') : `${syncedDates[0]} → ${syncedDates[syncedDates.length - 1]}`)
            : '';

          showSummarySnackbar({
            title: sb.title || (isRestoreExec
              ? tSafe('ai_mutation_trash_snackbar_restored_title', {}, 'Restored from Trash')
              : tSafe('ai_mutation_trash_snackbar_deleted_title', {}, 'Moved to Trash')),
            subtitle: sb.subtitle || data?.message || (isRestoreExec
              ? tSafe('ai_mutation_trash_snackbar_restored_desc', { count: trashCount, entity: trashEntityLabel }, `Restored ${trashCount} ${trashEntityLabel} record(s) from trash.`)
              : tSafe('ai_mutation_trash_snackbar_deleted_desc', { count: trashCount, entity: trashEntityLabel }, `Moved ${trashCount} ${trashEntityLabel} record(s) to trash (recoverable).`)),
            icon: sb.icon || (isRestoreExec ? 'mdi-restore' : 'mdi-trash-can-outline'),
            color: sb.color || (isRestoreExec ? '#10B981' : '#D97706'),
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: true,
            details: Array.isArray(sb.details) && sb.details.length > 0
              ? sb.details
              : [
                  { label: tSafe('ai_mutation_trash_entity_label', {}, 'Entity'), value: String(trashEntityLabel), icon: 'mdi-table' },
                  { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(trashCount), icon: 'mdi-layers-triple-outline' },
                  dateDetail ? { label: tSafe('ai_mutation_trash_dates_label', {}, 'Affected Dates'), value: dateDetail, icon: 'mdi-calendar-range' } : null,
                  auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
                ].filter(Boolean),
          });
        } else if (isProduction) {
          const prodAction = updatedProposal?.action_name === 'cancel_draft_production'
            ? 'deleted'
            : (['create_draft_production', 'bulk_create_draft_productions'].includes(updatedProposal?.action_name)
                ? 'created'
                : 'updated');
          emitAiDomainModelSync({
            model: 'Production',
            action: prodAction,
            recordId: resolvedProductionId,
            recordData: productionObj || execRes || data?.result || { affected_count: affectedCount },
            proposal: updatedProposal,
            source: 'ai_mutation',
          });

          const prodSum = updatedProposal?.preview_summary?.production_summary;
          const resultWeight = productionObj?.total_weight ?? data?.result?.total_weight ?? prodSum?.total_weight_kg;
          const resultPrice = productionObj?.total_price ?? data?.result?.total_price ?? prodSum?.total_price_mad;
          const currency = prodSum?.currency || 'MAD';

          showSummarySnackbar({
            title: sb.title || tSafe(
              'ai_mutation_production_snackbar_executed',
              { action: actionLabel || 'production' },
              `Production proposal executed safely (${actionLabel || 'production'})`
            ),
            subtitle: sb.subtitle || data?.message || tSafe(
              'ai_mutation_production_no_ledger_notice',
              {},
              'All weights, secondary packaging costs, equilibrium metrics, and warehouse stock effects are recomputed server-side. No invoice, payment, or ledger entry is posted automatically.'
            ),
            icon: sb.icon || 'mdi-factory',
            color: '#00897B',
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: true,
            details: Array.isArray(sb.details) && sb.details.length > 0
              ? sb.details
              : [
                  modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
                  actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
                  resultWeight !== undefined && resultWeight !== null
                    ? {
                        label: tSafe('ai_mutation_production_total_weight', {}, 'Total Output Weight'),
                        value: `${Number(resultWeight).toLocaleString()} Kg`,
                        icon: 'mdi-scale',
                      }
                    : null,
                  resultPrice !== undefined && resultPrice !== null
                    ? {
                        label: tSafe('ai_mutation_production_total_value', {}, 'Total Value (MAD)'),
                        value: `${Number(resultPrice).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`,
                        icon: 'mdi-cash-multiple',
                      }
                    : null,
                  affectedCount !== undefined ? { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(affectedCount), icon: 'mdi-layers-triple-outline' } : null,
                  auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
                ].filter(Boolean),
          });
        } else if (isShipping) {
          const shippingAction = updatedProposal?.action_name === 'cancel_draft_shipping'
            ? 'deleted'
            : (['create_draft_shipping', 'bulk_create_draft_shippings'].includes(updatedProposal?.action_name)
                ? 'created'
                : 'updated');
          emitAiDomainModelSync({
            model: 'Shipping',
            action: shippingAction,
            recordId: resolvedShippingId,
            recordData: shippingObj || execRes || data?.result || { affected_count: affectedCount },
            proposal: updatedProposal,
            source: 'ai_mutation',
          });

          const shipSum = updatedProposal?.preview_summary?.shipping_summary;
          const fin = updatedProposal?.preview_summary?.financial_summary;
          const resultWeight = shippingObj?.total_weight ?? data?.result?.total_weight ?? shipSum?.total_weight_kg ?? fin?.total_weight_kg;
          const resultTtc = shippingObj?.total_ttc ?? data?.result?.total_ttc ?? shipSum?.total_ttc ?? fin?.total_ttc;
          const currency = shipSum?.currency || fin?.currency || 'MAD';

          showSummarySnackbar({
            title: sb.title || tSafe(
              'ai_mutation_shipping_snackbar_executed',
              { action: actionLabel || 'shippings' },
              `Shipping proposal executed safely (${actionLabel || 'shippings'})`
            ),
            subtitle: sb.subtitle || data?.message || tSafe(
              'ai_mutation_shipping_no_ledger_notice',
              {},
              'All weights, MAD/TVA totals, client credit plafond checks, and warehouse stock-out effects are recomputed server-side. No client invoice, payment, or ledger entry is posted automatically.'
            ),
            icon: sb.icon || 'mdi-truck-fast-outline',
            color: '#4643a0',
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: true,
            details: Array.isArray(sb.details) && sb.details.length > 0
              ? sb.details
              : [
                  modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
                  actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
                  resultWeight !== undefined && resultWeight !== null
                    ? {
                        label: tSafe('ai_mutation_shipping_total_weight', {}, 'Total Shipped Weight'),
                        value: `${Number(resultWeight).toLocaleString()} Kg`,
                        icon: 'mdi-scale',
                      }
                    : null,
                  resultTtc !== undefined && resultTtc !== null
                    ? {
                        label: tSafe('ai_mutation_shipping_total_ttc', {}, 'Total (TTC)'),
                        value: `${Number(resultTtc).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`,
                        icon: 'mdi-cash-multiple',
                      }
                    : null,
                  affectedCount !== undefined ? { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(affectedCount), icon: 'mdi-layers-triple-outline' } : null,
                  auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
                ].filter(Boolean),
          });
        } else if (isCharges) {
          const chargeAction = updatedProposal?.action_name === 'cancel_draft_charge'
            ? 'deleted'
            : (['create_draft_charge', 'bulk_create_draft_charges'].includes(updatedProposal?.action_name)
                ? 'created'
                : 'updated');
          emitAiDomainModelSync({
            model: 'Charge',
            action: chargeAction,
            recordId: resolvedChargeId,
            recordData: chargeObj || execRes || data?.result || { affected_count: affectedCount },
            proposal: updatedProposal,
            source: 'ai_mutation',
          });

          const fin = updatedProposal?.preview_summary?.financial_summary;
          const resultTtc = chargeObj?.total_ttc ?? data?.result?.total_ttc ?? fin?.total_ttc;
          const currency = fin?.currency || 'MAD';

          showSummarySnackbar({
            title: sb.title || tSafe(
              'ai_mutation_charges_snackbar_executed',
              { action: actionLabel || 'charges' },
              `Charges proposal executed safely (${actionLabel || 'charges'})`
            ),
            subtitle: sb.subtitle || data?.message || tSafe(
              'ai_mutation_charges_no_ledger_notice',
              {},
              'Financial totals are recomputed server-side in MAD. No supplier invoice, payment, or ledger entry is posted automatically.'
            ),
            icon: sb.icon || 'mdi-check-decagram',
            color: '#42A5F5',
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: true,
            details: Array.isArray(sb.details) && sb.details.length > 0
              ? sb.details
              : [
                  modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
                  actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
                  resultTtc !== undefined && resultTtc !== null
                    ? {
                        label: tSafe('ai_mutation_charges_total_ttc', {}, 'Total (TTC)'),
                        value: `${Number(resultTtc).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`,
                        icon: 'mdi-cash-multiple',
                      }
                    : null,
                  affectedCount !== undefined ? { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(affectedCount), icon: 'mdi-layers-triple-outline' } : null,
                  auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
                ].filter(Boolean),
          });
        } else {
          const isBulkMovementAction = String(updatedProposal?.action_name || '').toLowerCase() === 'bulk_spare_part_movements';
          const partAction = ['create_spare_part', 'bulk_create_spare_parts'].includes(updatedProposal?.action_name)
            ? 'created'
            : 'updated';
          emitAiDomainModelSync({
            model: isBulkMovementAction ? 'SparePartMovement' : 'SparePart',
            action: isBulkMovementAction ? 'created' : partAction,
            recordId: isBulkMovementAction ? 0 : resolvedPartId,
            recordData: partObj || execRes || data?.result || { affected_count: affectedCount },
            proposal: updatedProposal,
            source: 'ai_mutation',
          });

          if (!isBulkMovementAction && (movementObj || resolvedMovementId > 0)) {
            emitAiDomainModelSync({
              model: 'SparePartMovement',
              action: 'created',
              recordId: resolvedMovementId,
              recordData: movementObj || { reference: movementRef, spare_part: partObj || undefined },
              proposal: updatedProposal,
              source: 'ai_mutation',
            });
          }

          showSummarySnackbar({
            title: sb.title || tSafe('ai_mutation_snackbar_executed_title', {}, 'Spare Parts Action Executed'),
            subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_snackbar_executed_desc', {}, 'Changes committed atomically via Spare Parts Domain Service.'),
            icon: sb.icon || 'mdi-check-decagram',
            color: '#2563EB',
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: true,
            details: Array.isArray(sb.details) && sb.details.length > 0
              ? sb.details
              : [
                  modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
                  actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
                  partRef ? { label: tSafe('ai_mutation_part_ref', {}, 'Part Reference'), value: String(partRef), icon: 'mdi-barcode' } : null,
                  movementRef ? { label: tSafe('movement', {}, 'Movement'), value: String(movementRef), icon: 'mdi-swap-horizontal' } : null,
                  affectedCount !== undefined ? { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(affectedCount), icon: 'mdi-layers-triple-outline' } : null,
                  auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
                ].filter(Boolean),
          });
        }
      } else if (!data?.idempotent_replay && !data?.already_in_flight && (data?.queued || updatedProposal?.status === 'queued')) {
        if (isDataEntry && cachedBatch) {
          notifyDataEntryBatchStateChange(cachedBatch, {
            force: true,
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: true,
            subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_snackbar_queued_desc', {}, 'The confirmed proposal has been queued for background execution.'),
          });
        } else {
          showSummarySnackbar({
            title: sb.title || (isDataEntry
              ? tSafe('ai_mutation_data_entry_snackbar_summary', {}, 'AI Data Entry Batch Updated')
              : tSafe('ai_mutation_snackbar_queued_title', {}, 'Spare Parts Action Queued')),
            subtitle: sb.subtitle || data?.message || tSafe('ai_mutation_snackbar_queued_desc', {}, 'The confirmed proposal has been queued for background execution.'),
            icon: sb.icon || (isDataEntry ? 'mdi-database-import-outline' : 'mdi-clock-fast'),
            color: isProduction ? '#00897B' : (isShipping ? '#4643a0' : ((isCharges || isDataEntry) ? '#42A5F5' : '#2563EB')),
            actor: sb.actor_name || sb.actor || auth().user?.name || '',
            realtime: Boolean(sb.realtime),
            details: [
              modLabel ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: modLabel, icon: 'mdi-view-grid-outline' } : null,
              actionLabel ? { label: tSafe('ai_mutation_action', {}, 'Action'), value: actionLabel, icon: 'mdi-lightning-bolt-outline' } : null,
              auditRef ? { label: tSafe('ai_mutation_audit_ref', {}, 'Audit Ref'), value: String(auditRef), icon: 'mdi-file-document-check-outline' } : null,
            ].filter(Boolean),
          });
        }
      }

      return data;
    } catch (err) {
      return handleStage4bError(err, uuid, {
        fallbackMsgKey: 'ai_mutation_execute_failed',
        fallbackMsg: 'Failed to execute mutation proposal',
        fallbackTitleKey: 'ai_mutation_snackbar_execute_blocked_title',
        fallbackTitle: 'Execution Blocked',
        setExecutionResult: true,
      });
    } finally {
      mutationExecuting.value = false;
    }
  }

  async function rollbackMutationProposal(uuid) {
    if (!uuid) return { ok: false };
    mutationExecuting.value = true;
    mutationActionError.value = '';
    try {
      const { data } = await axios.post(`/api/ai/mutations/proposals/${encodeURIComponent(uuid)}/rollback`);
      lastMutationExecutionResult.value = data || null;

      const updatedProposal = data?.proposal || activeMutationProposal.value;
      if (updatedProposal) {
        syncMutationProposalAcrossMessages(
          updatedProposal,
          {
            ...(data?.audit_ref ? { audit_ref: data.audit_ref } : {}),
            execution_result: data,
          },
          true
        );
      }

      const rs = (data?.realtime_sync && typeof data.realtime_sync === 'object') ? data.realtime_sync : null;
      const syncModel = resolveTrashModelName(updatedProposal, data);
      const isRestoredNow = Boolean(rs?.restored || Number(rs?.restored_count ?? data?.restored_count ?? 0) > 0 || rs?.action === 'created');
      const count = Number(
        (isRestoredNow ? (rs?.restored_count ?? data?.restored_count ?? rs?.inserted_count) : (rs?.deleted_count ?? data?.deleted_count))
        ?? data?.affected_count
        ?? updatedProposal?.target_count
        ?? 0
      );
      const entityLabel =
        updatedProposal?.preview_summary?.entity_label
        || rs?.entity
        || updatedProposal?.preview_summary?.entity
        || syncModel
        || 'records';

      if (syncModel) {
        emitAiDomainModelSync({
          model: syncModel,
          action: rs?.action || (isRestoredNow ? 'created' : 'deleted'),
          recordId: Number(rs?.record_id ?? 0) || 0,
          recordData: {
            ...(rs || {}),
            is_bulk_summary: true,
            requires_refresh: true,
            source: 'ai_mutation',
            ai_mutation: true,
            affected_count: count,
            ...(isRestoredNow
              ? { restored: true, restored_count: count, inserted_count: count }
              : { restored: false, deleted_count: count }),
          },
          responseData: data,
          proposal: updatedProposal,
          source: 'ai_mutation',
        });
      }

      const sb = data?.snackbar || {};
      const syncedDates = Array.isArray(rs?.affected_dates) ? rs.affected_dates : [];
      const dateDetail = syncedDates.length
        ? (syncedDates.length <= 3 ? syncedDates.join(', ') : `${syncedDates[0]} → ${syncedDates[syncedDates.length - 1]}`)
        : '';

      showSummarySnackbar({
        title: sb.title || (isRestoredNow
          ? tSafe('ai_mutation_trash_snackbar_restored_title', {}, 'Restored from Trash')
          : tSafe('ai_mutation_trash_snackbar_deleted_title', {}, 'Moved to Trash')),
        subtitle: sb.subtitle || data?.message || (isRestoredNow
          ? tSafe('ai_mutation_trash_snackbar_restored_desc', { count, entity: entityLabel }, `Restored ${count} ${entityLabel} record(s) from trash.`)
          : tSafe('ai_mutation_trash_snackbar_deleted_desc', { count, entity: entityLabel }, `Moved ${count} ${entityLabel} record(s) to trash (recoverable).`)),
        icon: sb.icon || (isRestoredNow ? 'mdi-restore' : 'mdi-trash-can-outline'),
        color: sb.color || (isRestoredNow ? '#10B981' : '#D97706'),
        actor: sb.actor_name || sb.actor || auth().user?.name || '',
        realtime: true,
        details: [
          { label: tSafe('ai_mutation_trash_entity_label', {}, 'Entity'), value: String(entityLabel), icon: 'mdi-table' },
          { label: tSafe('ai_mutation_affected_count', {}, 'Affected Records'), value: String(count), icon: 'mdi-layers-triple-outline' },
          dateDetail ? { label: tSafe('ai_mutation_trash_dates_label', {}, 'Affected Dates'), value: dateDetail, icon: 'mdi-calendar-range' } : null,
        ].filter(Boolean),
      });

      return { ok: true, data };
    } catch (err) {
      return handleStage4bError(err, uuid, {
        fallbackMsgKey: 'an_error_occurred',
        fallbackMsg: 'Failed to undo mutation action',
        setExecutionResult: true,
      });
    } finally {
      mutationExecuting.value = false;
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
        syncMutationProposalAcrossMessages(
          updatedProposal,
          data?.audit_ref ? { audit_ref: data.audit_ref } : {},
          true
        );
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
      return handleStage4bError(err, uuid, {
        fallbackMsgKey: 'ai_mutation_cancel_failed',
        fallbackMsg: 'Failed to cancel mutation proposal',
        fallbackTitleKey: 'error',
        fallbackTitle: 'Error',
      });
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
    if (!canViewAiTriggers()) {
      return [];
    }
    loadingTriggers.value = true;
    try {
      const { data } = await axios.get('/api/ai/triggers');
      const list = Array.isArray(data?.triggers) ? data.triggers : (Array.isArray(data) ? data : []);
      triggers.value = list;
      triggersLoadedOnce.value = true;
      return list;
    } catch (err) {
      console.warn('[aiChat] fetchTriggers failed:', err);
      return [];
    } finally {
      loadingTriggers.value = false;
    }
  }

  async function createTrigger(payload) {
    if (!canCreateAiTriggers()) {
      notifySegmentPermissionDenied();
      return null;
    }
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

  async function updateTrigger(triggerId, payload) {
    if (!triggerId) return null;
    if (!canEditAiTriggers()) {
      notifySegmentPermissionDenied();
      return null;
    }
    try {
      const { data } = await axios.patch(`/api/ai/triggers/${triggerId}`, payload);
      const updated = data?.trigger || null;
      if (updated?.id) {
        upsertLocalTrigger(updated);
      } else {
        await fetchTriggers();
      }
      showSummarySnackbar({
        title: tSafe('ai_trigger_updated_title', {}, 'Trigger Updated'),
        subtitle: updated?.title || payload?.title || '',
        icon: 'mdi-pencil-outline',
        color: '#42A5F5',
        progressColor: '#42A5F5',
        realtime: true,
        details: [
          payload?.scope ? { label: tSafe('ai_trigger_scope', {}, 'Scope'), value: payload.scope, icon: 'mdi-calendar-clock' } : null,
          payload?.threshold !== undefined
            ? { label: tSafe('ai_trigger_threshold', {}, 'Threshold'), value: `${payload.operator || '>='} ${payload.threshold}`, icon: 'mdi-gauge' }
            : null,
        ].filter(Boolean),
      });
      return updated || { id: triggerId, ...payload };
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
    if (!canEditAiTriggers()) {
      notifySegmentPermissionDenied();
      return;
    }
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
    if (!canEditAiTriggers()) {
      notifySegmentPermissionDenied();
      return;
    }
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
    if (!trigger?.id) return false;
    if (!canDeleteAiTriggers()) {
      notifySegmentPermissionDenied();
      return false;
    }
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
      return true;
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('error', {}, 'Error'),
        subtitle: err?.response?.data?.message || tSafe('an_error_occurred', {}, 'An error occurred'),
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return false;
    } finally {
      deletingTriggerId.value = null;
    }
  }

  async function fetchTriggerLogs(triggerId) {
    if (!triggerId || !canViewAiTriggers()) return [];
    loadingTriggerLogs.value = { ...loadingTriggerLogs.value, [triggerId]: true };
    try {
      const { data } = await axios.get(`/api/ai/triggers/${triggerId}/logs`);
      const logs = Array.isArray(data?.logs) ? data.logs : (Array.isArray(data) ? data : []);
      triggerLogs.value = { ...triggerLogs.value, [triggerId]: logs };
      return logs;
    } catch (err) {
      console.warn('[aiChat] fetchTriggerLogs failed:', err);
      return [];
    } finally {
      loadingTriggerLogs.value = { ...loadingTriggerLogs.value, [triggerId]: false };
    }
  }

  /* ── Proactive AI Agent Actions ──────────────────── */
  function resolveProactiveAlertTitle(alert) {
    if (!alert || typeof alert !== 'object') return '';
    if (alert.title_i18n_key) {
      const translated = tSafe(alert.title_i18n_key, alert.i18n_params || {}, '');
      if (translated && translated !== alert.title_i18n_key) return translated;
    }
    return alert.title || '';
  }

  function resolveProactiveAlertSummary(alert) {
    if (!alert || typeof alert !== 'object') return '';
    if (alert.summary_i18n_key) {
      const translated = tSafe(alert.summary_i18n_key, alert.i18n_params || {}, '');
      if (translated && translated !== alert.summary_i18n_key) return translated;
    }
    return alert.summary || '';
  }

  async function fetchProactiveAlerts(overrideFilters = null, { silent = false } = {}) {
    if (!canViewAiProactive()) {
      return null;
    }
    const f = overrideFilters && typeof overrideFilters === 'object'
      ? { ...proactiveFilters.value, ...overrideFilters }
      : proactiveFilters.value;
    if (overrideFilters && typeof overrideFilters === 'object') {
      proactiveFilters.value = f;
    }

    const params = {
      unread_only: f.unreadOnly ? 1 : 0,
      include_dismissed: f.includeDismissed ? 1 : 0,
    };
    if (f.severity && f.severity !== 'all') {
      params.severity = f.severity;
    }
    if (f.category && f.category !== 'all') {
      params.category = f.category;
    }

    proactiveLoading.value = true;
    try {
      const { data } = await axios.get('/api/ai/proactive/alerts', { params });
      if (data?.status && typeof data.status === 'object') {
        mergeProactiveStatus(data.status);
      }
      if (data?.counts && typeof data.counts === 'object') {
        proactiveCounts.value = { ...proactiveCounts.value, ...data.counts };
      }
      proactiveAlerts.value = Array.isArray(data?.alerts) ? data.alerts : [];
      if (Array.isArray(data?.latest_runs)) {
        proactiveLatestRuns.value = data.latest_runs;
      }
      proactiveLoadedOnce.value = true;
      return data;
    } catch (err) {
      const statusCode = err?.response?.status;
      const errData = err?.response?.data || {};
      if (errData?.status && typeof errData.status === 'object') {
        mergeProactiveStatus(errData.status);
      }
      if (!silent) {
        showSummarySnackbar({
          title: statusCode === 403
            ? tSafe('ai_proactive_permission_required', {}, 'Permission required')
            : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
          subtitle: errData?.message || err?.message || '',
          icon: statusCode === 403 ? 'mdi-shield-lock-outline' : 'mdi-alert-circle-outline',
          color: statusCode === 403 ? 'warning' : 'error',
        });
      }
      return null;
    } finally {
      proactiveLoading.value = false;
    }
  }

  async function runProactiveMonitors() {
    if (!canRunAiProactive()) {
      notifySegmentPermissionDenied();
      return null;
    }
    if (proactiveRunning.value) return null;
    proactiveRunning.value = true;
    try {
      const { data } = await axios.post('/api/ai/proactive/run');
      if (data?.status && typeof data.status === 'object') {
        mergeProactiveStatus(data.status);
      }
      await fetchProactiveAlerts(null, { silent: true });

      const detected = Number(data?.alerts_detected ?? 0);
      const created = Number(data?.alerts_created ?? 0);
      const deduplicated = Number(data?.alerts_deduplicated ?? 0);
      showSummarySnackbar({
        title: tSafe('ai_proactive_tab', {}, 'Proactive Agent'),
        subtitle: tSafe(
          'ai_proactive_snackbar_scan_done',
          { detected, created, deduplicated },
          `Monitor scan complete: ${detected} detected, ${created} new, ${deduplicated} deduplicated`
        ),
        icon: 'mdi-radar',
        color: '#42A5F5',
        details: [
          { label: tSafe('ai_proactive_alerts_section', {}, 'Proactive Alerts'), value: `${detected} (${created} new)`, icon: 'mdi-bell-ring-outline' },
        ],
      });
      return data;
    } catch (err) {
      const statusCode = err?.response?.status;
      const errData = err?.response?.data || {};
      const errCode = String(errData?.code || errData?.error || '');

      if (errData?.status && typeof errData.status === 'object') {
        mergeProactiveStatus(errData.status);
      }

      if (statusCode === 403 && (errCode === 'proactive_disabled' || /disabled/i.test(String(errData?.message || '')))) {
        proactiveStatus.value = {
          ...proactiveStatus.value,
          enabled: false,
          effective_enabled: false,
        };
        showSummarySnackbar({
          title: tSafe('ai_proactive_kill_switch_off', {}, 'Proactive Monitoring Disabled'),
          subtitle: errData?.message || tSafe('ai_proactive_kill_switch_hint', {}, 'Proactive AI monitoring is currently disabled.'),
          icon: 'mdi-power-plug-off-outline',
          color: 'warning',
        });
        return null;
      }

      showSummarySnackbar({
        title: statusCode === 403
          ? tSafe('ai_proactive_permission_required', {}, 'Permission required')
          : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: errData?.message || err?.message || '',
        icon: statusCode === 403 ? 'mdi-shield-lock-outline' : 'mdi-alert-circle-outline',
        color: statusCode === 403 ? 'warning' : 'error',
      });
      return null;
    } finally {
      proactiveRunning.value = false;
    }
  }

  async function markProactiveAlertRead(alertOrId, read = true) {
    if (!canViewAiProactive()) return null;
    const id = typeof alertOrId === 'object' ? alertOrId?.id : alertOrId;
    if (!id) return null;
    const alertObj = typeof alertOrId === 'object'
      ? alertOrId
      : proactiveAlerts.value.find((a) => Number(a.id) === Number(id));
    proactiveAlertActionId.value = id;
    try {
      const { data } = await axios.post(`/api/ai/proactive/alerts/${id}/read`, { read: Boolean(read) });
      await fetchProactiveAlerts(null, { silent: true });
      showSummarySnackbar({
        title: tSafe('ai_proactive_snackbar_read', {}, 'Alert read state updated'),
        subtitle: resolveProactiveAlertTitle(alertObj),
        icon: read ? 'mdi-email-open-outline' : 'mdi-email-mark-as-unread',
        color: '#42A5F5',
      });
      return data;
    } catch (err) {
      const errData = err?.response?.data || {};
      showSummarySnackbar({
        title: err?.response?.status === 403
          ? tSafe('ai_proactive_permission_required', {}, 'Permission required')
          : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: errData?.message || err?.message || '',
        icon: 'mdi-alert-circle-outline',
        color: err?.response?.status === 403 ? 'warning' : 'error',
      });
      return null;
    } finally {
      proactiveAlertActionId.value = null;
    }
  }

  async function dismissProactiveAlert(alertOrId, snoozeHours = null) {
    if (!canViewAiProactive()) return null;
    const id = typeof alertOrId === 'object' ? alertOrId?.id : alertOrId;
    if (!id) return null;
    const alertObj = typeof alertOrId === 'object'
      ? alertOrId
      : proactiveAlerts.value.find((a) => Number(a.id) === Number(id));
    proactiveAlertActionId.value = id;
    try {
      const payload = snoozeHours ? { snooze_hours: Number(snoozeHours) } : {};
      const { data } = await axios.post(`/api/ai/proactive/alerts/${id}/dismiss`, payload);
      await fetchProactiveAlerts(null, { silent: true });
      showSummarySnackbar({
        title: snoozeHours
          ? tSafe('ai_proactive_snooze_4h', {}, 'Snooze 4h')
          : tSafe('ai_proactive_snackbar_dismissed', {}, 'Alert dismissed'),
        subtitle: resolveProactiveAlertTitle(alertObj),
        icon: snoozeHours ? 'mdi-clock-outline' : 'mdi-check-circle-outline',
        color: '#42A5F5',
      });
      return data;
    } catch (err) {
      const errData = err?.response?.data || {};
      showSummarySnackbar({
        title: err?.response?.status === 403
          ? tSafe('ai_proactive_permission_required', {}, 'Permission required')
          : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: errData?.message || err?.message || '',
        icon: 'mdi-alert-circle-outline',
        color: err?.response?.status === 403 ? 'warning' : 'error',
      });
      return null;
    } finally {
      proactiveAlertActionId.value = null;
    }
  }

  async function prepareProactiveProposal(alertOrId) {
    if (!canViewAiProactive()) return null;
    const id = typeof alertOrId === 'object' ? alertOrId?.id : alertOrId;
    if (!id) return null;
    proactivePreparingProposalId.value = id;
    try {
      const { data } = await axios.post(`/api/ai/proactive/alerts/${id}/prepare-proposal`);
      if (data?.success && data?.proposal) {
        await fetchProactiveAlerts(null, { silent: true });
        openMutationPreview(data.proposal);
        showSummarySnackbar({
          title: tSafe('ai_proactive_snackbar_proposal_ready', {}, 'Mutation proposal staged for human confirmation'),
          subtitle: data.proposal?.title || data.proposal?.action_name || '',
          icon: 'mdi-shield-check-outline',
          color: '#42A5F5',
          details: data.proposal?.module_key
            ? [{ label: tSafe('ai_mutation_module', {}, 'Module'), value: data.proposal.module_key, icon: 'mdi-view-grid-outline' }]
            : [],
        });
      }
      return data;
    } catch (err) {
      const statusCode = err?.response?.status;
      const errData = err?.response?.data || {};
      const errCode = String(errData?.code || errData?.error || '');
      const isForbidden = statusCode === 403 || statusCode === 423 || ['mutations_disabled', 'permission_denied'].includes(errCode);
      showSummarySnackbar({
        title: isForbidden
          ? tSafe('ai_proactive_permission_required', {}, 'Permission or guardrail blocked proposal')
          : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: errData?.message || err?.message || '',
        icon: isForbidden ? 'mdi-shield-lock-outline' : 'mdi-alert-circle-outline',
        color: isForbidden ? 'warning' : 'error',
      });
      return null;
    } finally {
      proactivePreparingProposalId.value = null;
    }
  }

  async function fetchProactiveReports({ silent = false } = {}) {
    if (!canViewAiProactive()) return null;
    proactiveReportsLoading.value = true;
    try {
      const { data } = await axios.get('/api/ai/proactive/reports');
      if (data?.status && typeof data.status === 'object') {
        mergeProactiveStatus(data.status);
      }
      proactiveReports.value = Array.isArray(data?.reports) ? data.reports : [];
      return data;
    } catch (err) {
      const statusCode = err?.response?.status;
      const errData = err?.response?.data || {};
      if (!silent) {
        showSummarySnackbar({
          title: statusCode === 403
            ? tSafe('ai_proactive_permission_required', {}, 'Permission required')
            : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
          subtitle: errData?.message || err?.message || '',
          icon: 'mdi-alert-circle-outline',
          color: statusCode === 403 ? 'warning' : 'error',
        });
      }
      return null;
    } finally {
      proactiveReportsLoading.value = false;
    }
  }

  async function generateProactiveDailyReport() {
    if (!canRunAiProactive()) {
      notifySegmentPermissionDenied();
      return null;
    }
    if (proactiveGeneratingReport.value) return null;
    proactiveGeneratingReport.value = true;
    try {
      const { data } = await axios.post('/api/ai/proactive/reports/daily');
      await fetchProactiveReports({ silent: true });
      showSummarySnackbar({
        title: tSafe('ai_proactive_snackbar_report_ready', {}, 'Daily operations digest generated'),
        subtitle: data?.report?.title || data?.report?.report_date || '',
        icon: 'mdi-file-chart-outline',
        color: '#42A5F5',
      });
      return data;
    } catch (err) {
      const statusCode = err?.response?.status;
      const errData = err?.response?.data || {};
      showSummarySnackbar({
        title: statusCode === 403
          ? tSafe('ai_proactive_permission_required', {}, 'Permission required')
          : tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: errData?.message || err?.message || '',
        icon: statusCode === 403 ? 'mdi-shield-lock-outline' : 'mdi-alert-circle-outline',
        color: statusCode === 403 ? 'warning' : 'error',
      });
      return null;
    } finally {
      proactiveGeneratingReport.value = false;
    }
  }

  async function exportProactiveReport(reportOrId, format = 'json') {
    if (!canViewAiProactive()) return false;
    const id = typeof reportOrId === 'object' ? reportOrId?.id : reportOrId;
    if (!id) return false;
    const reportObj = typeof reportOrId === 'object'
      ? reportOrId
      : proactiveReports.value.find((r) => Number(r.id) === Number(id));
    const safeFormat = ['json', 'markdown', 'csv'].includes(format) ? format : 'json';
    const ext = safeFormat === 'markdown' ? 'md' : safeFormat;

    proactiveExportingReportId.value = `${id}:${safeFormat}`;
    try {
      const res = await axios.get(`/api/ai/proactive/reports/${id}/export`, {
        params: { format: safeFormat },
        responseType: 'blob',
      });
      const disposition = String(res?.headers?.['content-disposition'] || '');
      const nameMatch = disposition.match(/filename\*?=(?:UTF-8'')?["']?([^"';]+)["']?/i);
      const fallbackDate = reportObj?.report_date ? String(reportObj.report_date).slice(0, 10) : String(id);
      const filename = nameMatch?.[1]
        ? decodeURIComponent(nameMatch[1])
        : `jupiter-proactive-report-${fallbackDate}.${ext}`;

      const blobUrl = URL.createObjectURL(res.data);
      const link = document.createElement('a');
      link.href = blobUrl;
      link.download = filename;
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
      return true;
    } catch (err) {
      let errMsg = err?.message || '';
      if (err?.response?.data instanceof Blob) {
        try {
          const txt = await err.response.data.text();
          const parsed = JSON.parse(txt);
          if (parsed?.message) errMsg = parsed.message;
        } catch {
          // ignore blob parse error
        }
      } else if (err?.response?.data?.message) {
        errMsg = err.response.data.message;
      }
      showSummarySnackbar({
        title: tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: errMsg,
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return false;
    } finally {
      proactiveExportingReportId.value = null;
    }
  }

  function buildProactiveAlertPrompt(alert) {
    if (!alert) return '';
    const title = resolveProactiveAlertTitle(alert);
    const summary = resolveProactiveAlertSummary(alert);
    const parts = [
      `Analyze this proactive ERP alert and recommend safe read-only checks or next steps:`,
      title ? `- Alert: ${title}` : '',
      summary ? `- Summary: ${summary}` : '',
      alert.severity ? `- Severity: ${alert.severity}` : '',
      alert.category ? `- Category: ${alert.category}` : '',
      alert.module_key ? `- Module: ${alert.module_key}` : '',
      alert.metrics ? `- Metrics: ${JSON.stringify(alert.metrics)}` : '',
    ].filter(Boolean);
    return parts.join('\n');
  }

  async function askAiAboutProactiveAlert(alert) {
    if (!canAccessAiChat()) return;
    const prompt = buildProactiveAlertPrompt(alert);
    if (!prompt) return;
    setActiveTab('chat');
    await sendMessage({ text: prompt });
  }

  /* ── Stage 6 Change Intelligence, Push Preferences & Deep-Link Actions ── */
  function normalizePushPreferences(raw) {
    const defaults = defaultPushPreferences();
    if (!raw || typeof raw !== 'object') return defaults;
    const sev = String(raw.min_push_severity || defaults.min_push_severity).toLowerCase();
    return {
      in_app_enabled: raw.in_app_enabled !== undefined ? Boolean(raw.in_app_enabled) : defaults.in_app_enabled,
      push_enabled: raw.push_enabled !== undefined ? Boolean(raw.push_enabled) : defaults.push_enabled,
      min_push_severity: ['info', 'warning', 'critical'].includes(sev) ? sev : defaults.min_push_severity,
      quiet_hours_enabled: Boolean(raw.quiet_hours_enabled),
      quiet_hours_start: raw.quiet_hours_start || defaults.quiet_hours_start,
      quiet_hours_end: raw.quiet_hours_end || defaults.quiet_hours_end,
      quiet_hours_timezone: raw.quiet_hours_timezone || defaults.quiet_hours_timezone,
      muted_modules: Array.isArray(raw.muted_modules) ? raw.muted_modules.map(String) : [],
      muted_tables: Array.isArray(raw.muted_tables) ? raw.muted_tables.map(String) : [],
    };
  }

  async function fetchPushPreferences({ silent = true } = {}) {
    if (!canViewAiProactive()) {
      return pushPreferences.value;
    }
    pushPreferencesLoading.value = true;
    try {
      const { data } = await axios.get('/api/ai/proactive/preferences');
      const prefs = data?.preferences || data?.data || data;
      pushPreferences.value = normalizePushPreferences(prefs);
      pushPreferencesLoadedOnce.value = true;
      return pushPreferences.value;
    } catch (err) {
      if (!silent) {
        showSummarySnackbar({
          title: tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
          subtitle: err?.response?.data?.message || err?.message || '',
          icon: 'mdi-alert-circle-outline',
          color: 'error',
        });
      }
      return pushPreferences.value;
    } finally {
      pushPreferencesLoading.value = false;
    }
  }

  async function savePushPreferences(payload = null) {
    if (!canViewAiProactive()) {
      notifySegmentPermissionDenied();
      return { ok: false, forbidden: true };
    }
    pushPreferencesSaving.value = true;
    try {
      const normalized = normalizePushPreferences(payload || pushPreferences.value);
      const requestBody = {
        ...normalized,
        quiet_hours_start: normalized.quiet_hours_enabled ? normalized.quiet_hours_start : (normalized.quiet_hours_start || null),
        quiet_hours_end: normalized.quiet_hours_enabled ? normalized.quiet_hours_end : (normalized.quiet_hours_end || null),
      };
      const { data } = await axios.put('/api/ai/proactive/preferences', requestBody);
      const updated = data?.preferences || data?.data || requestBody;
      pushPreferences.value = normalizePushPreferences(updated);
      pushPreferencesLoadedOnce.value = true;
      showSummarySnackbar({
        title: tSafe('ai.proactive.pushSettings.preferencesSaved', {}, 'Alert and push preferences saved.'),
        subtitle: '',
        icon: 'mdi-bell-check-outline',
        color: '#42A5F5',
      });
      return { ok: true, preferences: pushPreferences.value };
    } catch (err) {
      showSummarySnackbar({
        title: tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: err?.response?.data?.message || err?.message || '',
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return { ok: false, error: err?.response?.data?.message || err?.message || '' };
    } finally {
      pushPreferencesSaving.value = false;
    }
  }

  async function fetchProactiveObservability({ silent = true } = {}) {
    if (!canViewAiProactive()) {
      return null;
    }
    proactiveObservabilityLoading.value = true;
    try {
      const { data } = await axios.get('/api/ai/proactive/observability');
      const obs = data?.observability || data;
      proactiveObservability.value = obs || null;
      if (data?.status && typeof data.status === 'object') {
        mergeProactiveStatus(data.status);
      }
      return proactiveObservability.value;
    } catch (err) {
      if (!silent) {
        showSummarySnackbar({
          title: tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
          subtitle: err?.response?.data?.message || err?.message || '',
          icon: 'mdi-alert-circle-outline',
          color: 'error',
        });
      }
      return null;
    } finally {
      proactiveObservabilityLoading.value = false;
    }
  }

  function clearDeepLinkAccessDenied() {
    deepLinkAccessDenied.value = false;
    deepLinkAccessDeniedMessage.value = '';
  }

  function clearActiveAlertDetail() {
    activeAlertDetail.value = null;
  }

  function dismissLastSnackbarAlert() {
    if (lastSnackbarAlert.value) {
      lastSnackbarAlert.value = { ...lastSnackbarAlert.value, show: false };
    }
  }

  async function openAlertByUuid(alertUuid) {
    if (!canViewAiProactive()) {
      return { ok: false, status: 403, accessDenied: true };
    }
    const cleanUuid = String(alertUuid || '').trim();
    if (!cleanUuid) return { ok: false };

    clearDeepLinkAccessDenied();
    activeAlertDetailLoading.value = true;

    if (!isOpen.value) {
      openWidget('proactive');
    } else {
      setActiveTab('proactive');
      if (!proactiveLoadedOnce.value) {
        fetchProactiveAlerts(null, { silent: true });
      }
    }

    try {
      const { data } = await axios.get(`/api/ai/proactive/alerts/${encodeURIComponent(cleanUuid)}`);
      const alert = data?.alert || data?.data || (data && typeof data === 'object' && (data.id || data.alert_uuid) ? data : null);
      if (alert && typeof alert === 'object') {
        const verifiedRoute = data?.target_route ?? alert?.target_route ?? alert?.route_path ?? null;
        const detailedAlert = {
          ...alert,
          evaluation: data?.evaluation ?? alert?.evaluation ?? null,
          deliveries: Array.isArray(data?.deliveries) ? data.deliveries : (alert?.deliveries ?? []),
          target_route: verifiedRoute,
        };
        activeAlertDetail.value = detailedAlert;
        const idx = proactiveAlerts.value.findIndex(
          (a) => (a.alert_uuid && a.alert_uuid === detailedAlert.alert_uuid) || (a.id && Number(a.id) === Number(detailedAlert.id))
        );
        if (idx >= 0) {
          proactiveAlerts.value.splice(idx, 1, { ...proactiveAlerts.value[idx], ...detailedAlert });
        } else {
          proactiveAlerts.value.unshift(detailedAlert);
        }
        return { ok: true, alert: activeAlertDetail.value, target_route: verifiedRoute };
      }
      return { ok: false };
    } catch (err) {
      const status = err?.response?.status;
      activeAlertDetail.value = null;
      if (status === 403) {
        deepLinkAccessDenied.value = true;
        deepLinkAccessDeniedMessage.value = err?.response?.data?.message
          || tSafe(
            'ai.proactive.changeIntelligence.accessDeniedBody',
            {},
            'You no longer have permission or warehouse scope access to view this record or alert details.'
          );

        const removedAlerts = proactiveAlerts.value.filter(
          (a) => String(a?.alert_uuid || '').trim() === cleanUuid
        );
        if (removedAlerts.length > 0) {
          proactiveAlerts.value = proactiveAlerts.value.filter(
            (a) => String(a?.alert_uuid || '').trim() !== cleanUuid
          );
          const nextCounts = { ...proactiveCounts.value };
          for (const removed of removedAlerts) {
            if (typeof nextCounts.total === 'number') {
              nextCounts.total = Math.max(0, nextCounts.total - 1);
            }
            const isUnread = !isProactiveAlertRead(removed) && !isProactiveAlertDismissed(removed);
            if (isUnread && typeof nextCounts.unread === 'number') {
              nextCounts.unread = Math.max(0, nextCounts.unread - 1);
            }
            const sev = String(removed?.severity || '').toLowerCase();
            if (sev === 'critical') {
              if (typeof nextCounts.critical === 'number') {
                nextCounts.critical = Math.max(0, nextCounts.critical - 1);
              }
              if (isUnread && typeof nextCounts.unread_critical === 'number') {
                nextCounts.unread_critical = Math.max(0, nextCounts.unread_critical - 1);
              }
            } else if (sev === 'warning' && typeof nextCounts.warning === 'number') {
              nextCounts.warning = Math.max(0, nextCounts.warning - 1);
            } else if (sev === 'info' && typeof nextCounts.info === 'number') {
              nextCounts.info = Math.max(0, nextCounts.info - 1);
            }
          }
          proactiveCounts.value = nextCounts;
        }

        if (String(lastSnackbarAlert.value?.alert_uuid || '').trim() === cleanUuid) {
          dismissLastSnackbarAlert();
        }

        return { ok: false, status: 403, accessDenied: true };
      }

      showSummarySnackbar({
        title: tSafe('ai_proactive_snackbar_error', {}, 'Proactive agent request failed'),
        subtitle: err?.response?.data?.message || err?.message || '',
        icon: 'mdi-alert-circle-outline',
        color: 'error',
      });
      return { ok: false, status, accessDenied: false };
    } finally {
      activeAlertDetailLoading.value = false;
    }
  }

  async function handleAlertDeepLinkFromQuery() {
    if (typeof window === 'undefined') return false;
    if (!canViewAiProactive()) return false;
    try {
      const url = new URL(window.location.href);
      const alertUuid = url.searchParams.get('ai_alert');
      if (!alertUuid || !alertUuid.trim()) return false;

      const cleanUuid = alertUuid.trim();
      url.searchParams.delete('ai_alert');
      const nextUrl = `${url.pathname}${url.search}${url.hash}`;
      window.history.replaceState({}, '', nextUrl || '/');

      await openAlertByUuid(cleanUuid);
      return true;
    } catch (err) {
      console.warn('[aiChat] Failed to process ?ai_alert deep-link:', err);
      return false;
    }
  }

  async function fetchProactiveStatus({ silent = true } = {}) {
    if (!canViewAiProactive()) return proactiveStatus.value;
    await fetchProactiveAlerts(null, { silent });
    return proactiveStatus.value;
  }

  async function fetchSegmentCapabilities() {
    try {
      const { data } = await axios.get('/api/ai/segments/capabilities');
      return data;
    } catch {
      return {
        ok: false,
        segments: {
          chat: canAccessAiChat(),
          triggers: canViewAiTriggers(),
          proactive: canViewAiProactive(),
          knowledge: canViewBusinessKnowledge(),
        },
      };
    }
  }

  function handleRealtimeEvent(wsData) {
    if (!wsData) return;
    const rawModel = String(wsData.model || wsData.model_class || wsData.type || '');
    const model = rawModel.split(/[\\/]/).pop();
    const rd = (wsData.record_data && typeof wsData.record_data === 'object') ? wsData.record_data : {};

    if (model === 'AiTriggerAlert') {
      if (!canViewAiTriggers()) return;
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
      if (!canViewAiTriggers()) return;
      if (wsData.action === 'deleted') {
        triggers.value = triggers.value.filter((t) => Number(t.id) !== Number(wsData.record_id));
      } else if (rd && rd.id) {
        upsertLocalTrigger(rd);
      } else if (triggersLoadedOnce.value) {
        fetchTriggers();
      }
    } else if (model === 'AiProactiveAlert') {
      if (!canViewAiProactive()) return;
      fetchProactiveAlerts(null, { silent: true });
      if (isOpen.value && activeTab.value === 'proactive') {
        fetchProactiveObservability({ silent: true });
      }

      if (!wsData._local && wsData.action !== 'deleted') {
        const prefs = pushPreferences.value || {};
        const inAppEnabled = prefs.in_app_enabled !== false;
        const alertModule = String(rd.module_key || rd.module || '').toLowerCase();
        const mutedModules = Array.isArray(prefs.muted_modules)
          ? prefs.muted_modules.map((m) => String(m).toLowerCase())
          : [];
        const isMutedModule = alertModule && mutedModules.includes(alertModule);

        if (inAppEnabled && !isMutedModule) {
          const alertTitle = resolveProactiveAlertTitle(rd)
            || tSafe('ai_proactive_alerts_section', {}, 'Proactive Alerts');
          const alertSummary = resolveProactiveAlertSummary(rd);
          const sev = String(rd.severity || '').toLowerCase();
          const alertUuid = rd.alert_uuid || null;
          const isAlertCenterVisible = isOpen.value && activeTab.value === 'proactive';

          lastSnackbarAlert.value = {
            show: !isAlertCenterVisible,
            id: rd.id || wsData.record_id || null,
            alert_uuid: alertUuid,
            title: alertTitle,
            subtitle: alertSummary,
            severity: sev || 'info',
            category: rd.category || '',
            module_key: rd.module_key || rd.module || '',
            operation: rd.operation || '',
            target_route: rd.target_route || rd.route_path || '',
            actor: wsData.user_name || tSafe('ai_assistant', {}, 'AI Assistant'),
            timestamp: Date.now(),
          };

          showSummarySnackbar({
            title: tSafe(
              'ai_proactive_snackbar_realtime_alert',
              { title: alertTitle },
              `New proactive alert: ${alertTitle}`
            ),
            subtitle: alertSummary,
            icon: sev === 'critical' ? 'mdi-alert-octagon-outline' : 'mdi-bell-alert-outline',
            color: sev === 'critical' ? 'error' : (sev === 'warning' || sev === 'high' || sev === 'medium' ? 'warning' : '#42A5F5'),
            actor: wsData.user_name || tSafe('ai_assistant', {}, 'AI Assistant'),
            realtime: true,
            actionType: isAlertCenterVisible ? null : 'open_proactive_alert',
            alertUuid,
            details: [
              (rd.module_key || rd.module)
                ? { label: tSafe('ai_mutation_module', {}, 'Module'), value: rd.module_key || rd.module, icon: 'mdi-view-grid-outline' }
                : null,
              rd.operation
                ? { label: tSafe('ai.proactive.changeIntelligence.filterOperation', {}, 'Operation'), value: rd.operation, icon: 'mdi-swap-horizontal' }
                : null,
              rd.severity
                ? { label: tSafe(`ai_proactive_sev_${sev}`, {}, rd.severity), value: String(rd.severity).toUpperCase(), icon: 'mdi-alert-outline' }
                : null,
            ].filter(Boolean),
          });
        }
      }
    } else if (model === 'AiProactiveAlertState') {
      if (!canViewAiProactive()) return;
      fetchProactiveAlerts(null, { silent: true });
    } else if (model === 'AiProactiveReport') {
      if (!canViewAiProactive()) return;
      fetchProactiveReports({ silent: true });
      if (!wsData._local && wsData.action === 'created') {
        showSummarySnackbar({
          title: tSafe('ai_proactive_snackbar_report_ready', {}, 'Daily operations digest generated'),
          subtitle: rd.title || rd.report_date || '',
          icon: 'mdi-file-chart-outline',
          color: '#42A5F5',
          actor: wsData.user_name || tSafe('ai_assistant', {}, 'AI Assistant'),
          realtime: true,
        });
      }
    } else if (model === 'AiMutationProposal') {
      if (rd?.uuid) {
        syncMutationProposalAcrossMessages(rd, {}, false);
      }
      if (!wsData._local) {
        const propStatus = String(rd?.status || wsData.action || '').toLowerCase();
        const propMod = String(rd?.module_key || '').toLowerCase();
        const isTrashRolledBack = propMod === 'trash' && (propStatus === 'rolled_back' || String(wsData.action || '').toLowerCase() === 'rolled_back');
        if ((propStatus === 'executed' || isTrashRolledBack) && propMod && propMod !== 'data_entry') {
          const actionNameLower = String(rd?.action_name || '').toLowerCase();
          const isBulkProp = Boolean(rd?.is_bulk) || actionNameLower.startsWith('bulk_');
          const propExecRes = rd?.execution_result || rd?.preview_summary?.execution_result || {};
          const propRtSync = propExecRes?.realtime_sync || rd?.realtime_sync || null;
          const firstTarget = Array.isArray(rd?.target_identifiers) && rd.target_identifiers.length > 0
            ? rd.target_identifiers[0]
            : null;
          const targetFallbackId =
            (firstTarget && typeof firstTarget === 'object')
              ? (firstTarget.id ?? firstTarget.charge_id ?? firstTarget.production_id ?? firstTarget.shipping_id ?? firstTarget.spare_part_id ?? 0)
              : (Number(firstTarget) || 0);

          let propModel = propMod === 'trash'
            ? resolveTrashModelName(rd, propExecRes)
            : (AI_MODULE_KEY_TO_MODEL[propMod] || '');
          let propRecordId = 0;
          if (propMod === 'trash') {
            propRecordId = Number(propRtSync?.record_id ?? 0) || 0;
          } else if (actionNameLower === 'bulk_spare_part_movements') {
            propModel = 'SparePartMovement';
            propRecordId = 0;
          } else if (!isBulkProp) {
            const rawSingleId =
              propMod === 'charges'
                ? (propExecRes?.charge_id ?? propExecRes?.charge?.id ?? targetFallbackId)
                : (propMod === 'production'
                    ? (propExecRes?.production_id ?? propExecRes?.production?.id ?? targetFallbackId)
                    : (propMod === 'shippings'
                        ? (propExecRes?.shipping_id ?? propExecRes?.shipping?.id ?? targetFallbackId)
                        : (propExecRes?.spare_part_id ?? propExecRes?.spare_part?.id ?? targetFallbackId)));
            propRecordId = Number(rawSingleId || 0) || 0;
          }

          if (propModel) {
            const trashMergedRd = propMod === 'trash'
              ? {
                  ...(rd && typeof rd === 'object' ? rd : {}),
                  ...(propExecRes && typeof propExecRes === 'object' ? propExecRes : {}),
                  ...(propRtSync && typeof propRtSync === 'object' ? propRtSync : {}),
                  is_bulk_summary: true,
                  requires_refresh: true,
                }
              : (propRtSync && typeof propRtSync === 'object' ? propRtSync : {});
            const trashActionOverride = propMod === 'trash'
              ? (propRtSync?.action || (isTrashRolledBack
                  ? (actionNameLower.includes('restore') ? 'deleted' : 'created')
                  : (actionNameLower.includes('restore') ? 'created' : 'deleted')))
              : (propRtSync?.action || undefined);
            emitAiDomainModelSync({
              model: propModel,
              action: trashActionOverride,
              recordId: propRecordId,
              recordData: trashMergedRd,
              responseData: propExecRes,
              proposal: rd,
              source: 'ai_mutation',
              isRollback: isTrashRolledBack,
            });
          }

          const propMovId = Number(propExecRes?.movement_id ?? propExecRes?.opening_movement_id ?? 0) || 0;
          if (propMod === 'spare_parts' && actionNameLower !== 'bulk_spare_part_movements' && propMovId > 0) {
            emitAiDomainModelSync({
              model: 'SparePartMovement',
              action: 'created',
              recordId: propMovId,
              proposal: rd,
              source: 'ai_mutation',
            });
          }
        }
        if (wsData.snackbar) {
          showSummarySnackbar({
            ...wsData.snackbar,
            actor: wsData.user_name || wsData.snackbar.actor || '',
            realtime: true,
          });
        }
      }
    } else if (model === 'AiDataEntryBatch') {
      const batchPayload = extractDataEntryBatchFromPayload(rd) || (rd && (rd.uuid || rd.id) ? rd : null);
      const cachedBatch = batchPayload ? upsertDataEntryBatch(batchPayload) : null;
      if (cachedBatch && !isDataEntryBatchActive(cachedBatch)) {
        stopDataEntryPolling(extractDataEntryBatchKey(cachedBatch));
      }
      if (!wsData._local) {
        const batchStatus = String(cachedBatch?.status || wsData.action || '').toLowerCase();
        const committedCount = Number(cachedBatch?.inserted_count || 0) + Number(cachedBatch?.updated_count || 0);
        const revertedCount = Number(cachedBatch?.rolled_back_count || 0);
        if (
          cachedBatch
          && (
            batchStatus === 'completed'
            || batchStatus === 'rolled_back'
            || (batchStatus === 'partial_completed' && committedCount > 0)
            || (batchStatus === 'failed' && committedCount > 0)
            || revertedCount > 0
          )
        ) {
          emitAiDomainModelSync({
            batch: cachedBatch,
            responseData: rd,
            isRollback: batchStatus === 'rolled_back',
            source: 'ai_data_entry',
          });
        }
        if (wsData.snackbar) {
          showSummarySnackbar({
            ...wsData.snackbar,
            actor: wsData.user_name || wsData.snackbar.actor || '',
            realtime: true,
          });
        } else if (cachedBatch && ['completed', 'partial_completed', 'failed', 'rolled_back'].includes(batchStatus)) {
          notifyDataEntryBatchStateChange(cachedBatch, {
            actor: wsData.user_name || '',
            realtime: true,
          });
        }
      }
    } else if (model === 'AiBusinessRule' || model === 'AiBusinessKnowledgeNote') {
      if (!canViewBusinessKnowledge()) return;
      try {
        useAiBusinessKnowledge().handleRealtimeEvent(wsData);
      } catch (e) {
        console.warn('[aiChat] Failed to route Business Knowledge realtime event:', e);
      }
    } else if ((model === 'Role' || model === 'User') && !wsData._local) {
      if (!hasAnyAllowedSegment()) {
        closeWidget();
      } else if (!canAccessSegment(activeTab.value)) {
        setActiveTab(resolveFirstAllowedTab(), { triggerScroll: false });
      }
      if (canAccessAiChat()) {
        fetchModels(false);
        fetchAvailableTools();
        fetchMutationStatus();
      }
      if (canViewAiTriggers() && triggersLoadedOnce.value) {
        fetchTriggers();
      }
      if (canViewAiProactive()) {
        fetchProactiveAlerts(null, { silent: true });
      }
      if (canViewBusinessKnowledge()) {
        try {
          const bkStore = useAiBusinessKnowledge();
          if (bkStore.capabilitiesLoaded) {
            bkStore.fetchCapabilities(true).catch(() => {});
          }
        } catch {
          // ignore
        }
      }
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
    scrollToBottomNonce,
    conversationOpenScrollNonce,
    replyToMessage,
    // Multimodal Attachments
    pendingAttachments,
    uploadingAttachments,
    attachmentError,
    attachmentBlobCache,
    // AI Tabular File Exports
    exportingDownloads,
    // Private LAN Voice-to-Text
    voiceCapabilities,
    voiceCapabilitiesLoaded,
    voiceCapabilitiesLoading,
    voiceTranscribing,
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
    // Proactive AI Agent
    proactiveAlerts,
    proactiveReports,
    proactiveLatestRuns,
    proactiveCounts,
    proactiveStatus,
    proactiveLoading,
    proactiveReportsLoading,
    proactiveRunning,
    proactiveGeneratingReport,
    proactivePanelOpen,
    proactiveLoadedOnce,
    proactiveAlertActionId,
    proactivePreparingProposalId,
    proactiveExportingReportId,
    proactiveFilters,
    proactiveUnreadCount,
    proactiveCriticalUnreadCount,
    proactiveEffectiveEnabled,
    // Stage 6 Change Intelligence, Push Preferences & Deep-Link State
    pushPreferences,
    pushPreferencesLoading,
    pushPreferencesSaving,
    pushPreferencesLoadedOnce,
    pushDevices,
    proactiveObservability,
    proactiveObservabilityLoading,
    activeAlertDetail,
    activeAlertDetailLoading,
    deepLinkAccessDenied,
    deepLinkAccessDeniedMessage,
    lastSnackbarAlert,
    // Stage 4B Mutation Safety & Execution
    mutationStatus,
    activeMutationProposal,
    mutationActionLoading,
    mutationExecuting,
    mutationActionError,
    lastMutationExecutionResult,
    // AI Data Entry Batch Engine
    dataEntryBatches,
    dataEntryBatchLoading,
    dataEntryActionLoading,
    dataEntryActionBatchId,
    dataEntryActionKind,
    // AI Image Analysis & Extraction-to-Form
    activeImageExtractionDraft,
    activeImageExtractionMessageId,
    imageExtractionModules,
    imageExtractionOptions,
    imageExtractionAnalyzing,
    imageExtractionOptionsLoading,
    imageExtractionSaving,
    imageExtractionError,
    imageExtractionFieldErrors,
    imageExtractionLastStatus,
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
    availableThinkingModeOptions,
    supportsThinking,
    filteredConversations,
    // Actions
    canAccessSegment,
    resolveFirstAllowedTab,
    fetchSegmentCapabilities,
    saveWindowRect,
    saveFabPosition,
    toggleSidebar,
    setActiveTab,
    openWidget,
    closeWidget,
    toggleWidget,
    setThinkingMode,
    reconcileThinkingModeForModel,
    toggleIncognito,
    showSummarySnackbar,
    closeSummarySnackbar,
    fetchModels,
    fetchAvailableTools,
    fetchToolHistory,
    selectModel: selectAndLoadModel,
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
    downloadAiExport,
    fetchVoiceCapabilities,
    transcribeVoiceAudio,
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
    openImageExtractionDialog,
    closeImageExtractionDialog,
    switchImageExtractionModule,
    fetchImageExtractionModules,
    fetchImageExtractionOptions,
    analyzeImageForForm,
    saveImageExtractionForm,
    syncImageExtractionDraftAcrossMessages,
    emitAiDomainModelSync,
    chargeReminderActionUuid,
    confirmChargeReminderProposal,
    cancelChargeReminderProposal,
    fetchMutationStatus,
    openMutationPreview,
    closeMutationPreview,
    proposeChargeMutation,
    proposeProductionMutation,
    proposeShippingMutation,
    fetchMutationProposal,
    confirmMutationProposal,
    executeMutationProposal,
    rollbackMutationProposal,
    cancelMutationProposal,
    getDataEntryBatch,
    fetchDataEntryBatchStatus,
    resumeDataEntryBatch,
    rollbackDataEntryBatch,
    fetchTriggers,
    createTrigger,
    updateTrigger,
    toggleTrigger,
    evaluateTrigger,
    deleteTrigger,
    fetchTriggerLogs,
    isProactiveAlertRead,
    isProactiveAlertDismissed,
    resolveProactiveAlertTitle,
    resolveProactiveAlertSummary,
    buildProactiveAlertPrompt,
    fetchProactiveAlerts,
    fetchProactiveStatus,
    runProactiveMonitors,
    markProactiveAlertRead,
    dismissProactiveAlert,
    prepareProactiveProposal,
    fetchProactiveReports,
    generateProactiveDailyReport,
    generateDailyReport: generateProactiveDailyReport,
    exportProactiveReport,
    askAiAboutProactiveAlert,
    fetchPushPreferences,
    savePushPreferences,
    fetchProactiveObservability,
    openAlertByUuid,
    handleAlertDeepLinkFromQuery,
    clearDeepLinkAccessDenied,
    clearActiveAlertDetail,
    dismissLastSnackbarAlert,
    handleRealtimeEvent,
  };
});
