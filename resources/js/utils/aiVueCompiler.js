import {
  compile,
  computed,
  defineComponent,
  getCurrentInstance,
  h,
  reactive,
  ref,
  toRefs,
  watch,
} from 'vue';

// ============================================================================
// RUNTIME REGISTRY (populated synchronously by AiVueRenderer.vue in Vite)
// Keeps top-level imports pure Vue so Node/unit tests can import without CSS/DOM.
// ============================================================================
const runtimeRegistry = {
  components: null,
  directives: null,
  apexchart: null,
  useMain: null,
  useCompanySettings: null,
  useRouter: null,
};

/**
 * Registers browser/Vite dependencies (Vuetify components/directives, VueApexCharts, stores, router)
 * for compiled AI Vue components.
 */
export function registerAiVueRuntime(deps = {}) {
  if (deps.components) runtimeRegistry.components = deps.components;
  if (deps.directives) runtimeRegistry.directives = deps.directives;
  if (deps.apexchart) runtimeRegistry.apexchart = deps.apexchart;
  if (deps.useMain) runtimeRegistry.useMain = deps.useMain;
  if (deps.useCompanySettings) runtimeRegistry.useCompanySettings = deps.useCompanySettings;
  if (deps.useRouter) runtimeRegistry.useRouter = deps.useRouter;
}

// ============================================================================
// CONSTANTS & SECURITY RULES
// ============================================================================
const AI_CHART_PALETTE = [
  '#42A5F5',
  '#1565C0',
  '#00897B',
  '#E65100',
  '#7E57C2',
  '#00838F',
  '#F9A825',
  '#388E3C',
  '#EC407A',
  '#5C6BC0',
  '#26C6DA',
  '#8D6E63',
];

const DANGEROUS_TAGS = new Set([
  'script',
  'iframe',
  'object',
  'embed',
  'link',
  'base',
  'meta',
  'applet',
  'frame',
  'frameset',
  'foreignobject',
  'noscript',
  'style',
]);

const VOID_HTML_TAGS = new Set([
  'area',
  'base',
  'br',
  'col',
  'embed',
  'hr',
  'img',
  'input',
  'link',
  'meta',
  'param',
  'source',
  'track',
  'wbr',
]);

const RESERVED_STATE_KEYS = new Set([
  '__proto__',
  'constructor',
  'prototype',
  'state',
  'charts',
  'chartOptions',
  'isDark',
  'locale',
  'isRtl',
  'currency',
  'fiscalBadge',
  'dakhlaZeroTva',
  'formatCurrency',
  'formatNumber',
  'formatWeight',
  'formatPercent',
  'formatInt',
  'formatDate',
  'setTab',
  'setState',
  'toggleState',
  'navigateTo',
  'askFollowUp',
  'copyText',
  'exportCsv',
  '$t',
  't',
]);

const UNSAFE_EXPR_ALWAYS_RE = /\b(?:eval|Function|AsyncFunction|GeneratorFunction|constructor|__proto__|prototype|globalThis|document|XMLHttpRequest|localStorage|sessionStorage|indexedDB|cookie|innerHTML|outerHTML|inner-html|outer-html|srcdoc|appContext)\b/i;
const UNSAFE_EXPR_STANDALONE_RE = /(?:^|[^\w$.])\s*(?:window|self|top|parent|frames|navigator|location|history|Reflect|Proxy|process|require|fetch|execScript|alert|confirm|prompt|open|setTimeout|setInterval|setImmediate|WebSocket|EventSource)\b/;
const UNSAFE_EXPR_CALL_RE = /\b(?:fetch|import|eval|Function|require|setTimeout|setInterval|execScript)\s*\(/;
const UNSAFE_VUE_INTERNAL_RE = /(?:^|[^\w$])\$(?:el|root|parent|refs|options|slots|attrs|emit|forceUpdate)\b|\bthis\s*\.\s*\$|(?:^|[^\w$])\$\s*[.\[]|\b_ctx\b/;
const UNSAFE_BRACKET_PROP_RE = /\[[^\]]*(?:__proto__|constructor|prototype|cookie|localStorage|sessionStorage|eval|Function|innerHTML|outerHTML|appContext)[^\]]*\]/i;
const DANGEROUS_PROTOCOL_RE = /(?:javascript|vbscript|data\s*:\s*text\/html|data\s*:\s*application\/xhtml)/i;

// ============================================================================
// SAFE HELPER UTILITIES
// ============================================================================
function decodeHtmlEntities(input) {
  return String(input || '')
    .replace(/&#x([0-9a-f]+);?/gi, (_, hex) => {
      const code = parseInt(hex, 16);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : '';
    })
    .replace(/&#(\d+);?/g, (_, dec) => {
      const code = parseInt(dec, 10);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : '';
    })
    .replace(/&colon;/gi, ':')
    .replace(/&quot;/gi, '"')
    .replace(/&apos;|&#39;/gi, "'")
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&amp;/gi, '&');
}

function normalizeForProtocolCheck(raw) {
  return decodeHtmlEntities(raw).replace(/[\s\u0000-\u001f\u200b-\u200f\ufeff]+/g, '');
}

function isDangerousUri(raw) {
  const normalized = normalizeForProtocolCheck(raw);
  return DANGEROUS_PROTOCOL_RE.test(normalized);
}

/**
 * Checks whether a Vue template expression inside {{ ... }}, v-*, :prop, or @event
 * references forbidden globals, prototype-chain properties, or network/eval primitives.
 */
export function isUnsafeVueExpression(rawExpr) {
  if (!rawExpr || typeof rawExpr !== 'string') return false;
  const decoded = decodeHtmlEntities(rawExpr).replace(/[\u200b-\u200f\ufeff]/g, '');
  if (
    UNSAFE_EXPR_ALWAYS_RE.test(decoded) ||
    UNSAFE_EXPR_STANDALONE_RE.test(decoded) ||
    UNSAFE_EXPR_CALL_RE.test(decoded) ||
    UNSAFE_VUE_INTERNAL_RE.test(decoded) ||
    UNSAFE_BRACKET_PROP_RE.test(decoded) ||
    DANGEROUS_PROTOCOL_RE.test(decoded.replace(/\s+/g, ''))
  ) {
    return true;
  }
  // Catch string concatenation & template-literal splice bypasses:
  // e.g. ['con' + 'structor'], 'java' + 'script:void(0)', `__pro${''}to__`, `${'__pro'}${'to__'}`
  const collapsedConcat = decoded
    .replace(/['"`]\s*\+\s*['"`]/g, '')
    .replace(/\$\{\s*(?:['"`]\s*['"`])?\s*\}/g, '')
    .replace(/['"`]\s*\}\s*\$\{\s*['"`]/g, '');
  const collapsedBracketTemplates = decoded.replace(/\$\{[^}]*\}/g, '');
  if (
    (collapsedConcat !== decoded &&
      (UNSAFE_EXPR_ALWAYS_RE.test(collapsedConcat) ||
        UNSAFE_BRACKET_PROP_RE.test(collapsedConcat) ||
        DANGEROUS_PROTOCOL_RE.test(collapsedConcat.replace(/\s+/g, '')))) ||
    (collapsedBracketTemplates !== decoded && UNSAFE_BRACKET_PROP_RE.test(collapsedBracketTemplates))
  ) {
    return true;
  }
  if (/<\/?script\b/i.test(decoded)) return true;
  return false;
}

function sanitizePlainObject(value, depth = 0) {
  if (depth > 16) return null;
  if (value === null || value === undefined) return value === undefined ? null : null;
  if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
    return value;
  }
  if (Array.isArray(value)) {
    return value.map((item) => sanitizePlainObject(item, depth + 1));
  }
  if (typeof value === 'object') {
    const out = {};
    for (const [k, v] of Object.entries(value)) {
      if (k === '__proto__' || k === 'constructor' || k === 'prototype') continue;
      out[k] = sanitizePlainObject(v, depth + 1);
    }
    return out;
  }
  return null;
}

function hashUid(str) {
  let hVal = 2166136261;
  const s = String(str || 'ai-vue');
  for (let i = 0; i < s.length; i++) {
    hVal ^= s.charCodeAt(i);
    hVal = Math.imul(hVal, 16777619);
  }
  return (hVal >>> 0).toString(36).slice(0, 7);
}

// ============================================================================
// SAFE JS-LITERAL PARSER (NO eval() / NO new Function())
// Supports JSON + JS objects/arrays/single-quoted strings/comments/trailing commas
// + Vue ref(...)/reactive(...) unwrapping for safe fallback script parsing.
// ============================================================================
function stripJsCommentsOutsideStrings(src) {
  let out = '';
  let i = 0;
  const len = src.length;
  while (i < len) {
    const ch = src[i];
    if (ch === '"' || ch === "'" || ch === '`') {
      const quote = ch;
      out += ch;
      i++;
      while (i < len) {
        const c = src[i];
        out += c;
        if (c === '\\' && i + 1 < len) {
          out += src[i + 1];
          i += 2;
          continue;
        }
        if (c === quote) {
          i++;
          break;
        }
        i++;
      }
      continue;
    }
    if (ch === '/' && src[i + 1] === '/') {
      i += 2;
      while (i < len && src[i] !== '\n' && src[i] !== '\r') i++;
      continue;
    }
    if (ch === '/' && src[i + 1] === '*') {
      i += 2;
      while (i < len && !(src[i] === '*' && src[i + 1] === '/')) i++;
      i += 2;
      continue;
    }
    out += ch;
    i++;
  }
  return out;
}

const SENTINEL_INVALID = Symbol('invalid_literal');

function parseSafeJsLiteral(rawText) {
  const cleaned = stripJsCommentsOutsideStrings(String(rawText || ''));
  let pos = 0;
  const len = cleaned.length;

  const skipWs = () => {
    while (pos < len && /\s/.test(cleaned[pos])) pos++;
  };

  const parseString = (quote) => {
    pos++; // skip opening quote
    let result = '';
    while (pos < len) {
      const ch = cleaned[pos];
      if (ch === '\\') {
        pos++;
        if (pos >= len) return SENTINEL_INVALID;
        const esc = cleaned[pos++];
        if (esc === 'n') result += '\n';
        else if (esc === 'r') result += '\r';
        else if (esc === 't') result += '\t';
        else if (esc === 'b') result += '\b';
        else if (esc === 'f') result += '\f';
        else if (esc === 'u') {
          const hex = cleaned.slice(pos, pos + 4);
          if (/^[0-9a-fA-F]{4}$/.test(hex)) {
            result += String.fromCharCode(parseInt(hex, 16));
            pos += 4;
          } else {
            return SENTINEL_INVALID;
          }
        } else if (esc === 'x') {
          const hex = cleaned.slice(pos, pos + 2);
          if (/^[0-9a-fA-F]{2}$/.test(hex)) {
            result += String.fromCharCode(parseInt(hex, 16));
            pos += 2;
          } else {
            return SENTINEL_INVALID;
          }
        } else {
          result += esc;
        }
        continue;
      }
      if (quote === '`' && ch === '$' && cleaned[pos + 1] === '{') {
        // Dynamic interpolation in backtick strings is rejected for safety
        return SENTINEL_INVALID;
      }
      if (ch === quote) {
        pos++;
        return result;
      }
      result += ch;
      pos++;
    }
    return SENTINEL_INVALID;
  };

  const parseNumber = () => {
    const slice = cleaned.slice(pos);
    const m = slice.match(/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/);
    if (!m) return SENTINEL_INVALID;
    pos += m[0].length;
    const num = Number(m[0]);
    return Number.isFinite(num) ? num : 0;
  };

  const parseArray = () => {
    pos++; // skip [
    const arr = [];
    skipWs();
    while (pos < len) {
      if (cleaned[pos] === ']') {
        pos++;
        return arr;
      }
      const val = parseValue();
      if (val === SENTINEL_INVALID) return SENTINEL_INVALID;
      arr.push(val);
      skipWs();
      if (cleaned[pos] === ',') {
        pos++;
        skipWs();
        if (cleaned[pos] === ']') {
          pos++;
          return arr;
        }
      } else if (cleaned[pos] === ']') {
        pos++;
        return arr;
      } else {
        return SENTINEL_INVALID;
      }
    }
    return SENTINEL_INVALID;
  };

  const parseObject = () => {
    pos++; // skip {
    const obj = {};
    skipWs();
    while (pos < len) {
      if (cleaned[pos] === '}') {
        pos++;
        return obj;
      }
      let key;
      const ch = cleaned[pos];
      if (ch === '"' || ch === "'") {
        key = parseString(ch);
      } else {
        const idMatch = cleaned.slice(pos).match(/^[A-Za-z_$][A-Za-z0-9_$-]*/);
        if (!idMatch) return SENTINEL_INVALID;
        key = idMatch[0];
        pos += key.length;
      }
      if (key === SENTINEL_INVALID) return SENTINEL_INVALID;
      skipWs();
      if (cleaned[pos] !== ':') return SENTINEL_INVALID;
      pos++; // skip :
      const val = parseValue();
      if (val === SENTINEL_INVALID) return SENTINEL_INVALID;
      if (key !== '__proto__' && key !== 'constructor' && key !== 'prototype') {
        obj[key] = val;
      }
      skipWs();
      if (cleaned[pos] === ',') {
        pos++;
        skipWs();
        if (cleaned[pos] === '}') {
          pos++;
          return obj;
        }
      } else if (cleaned[pos] === '}') {
        pos++;
        return obj;
      } else {
        return SENTINEL_INVALID;
      }
    }
    return SENTINEL_INVALID;
  };

  const parseValue = () => {
    skipWs();
    if (pos >= len) return SENTINEL_INVALID;
    const ch = cleaned[pos];
    if (ch === '"' || ch === "'" || ch === '`') return parseString(ch);
    if (ch === '{') return parseObject();
    if (ch === '[') return parseArray();
    if (ch === '+' || ch === '-' || (ch >= '0' && ch <= '9') || ch === '.') return parseNumber();

    // Unwrap safe ref(...) / reactive(...) / shallowRef(...) / markRaw(...)
    const wrapperMatch = cleaned.slice(pos).match(/^(?:ref|reactive|shallowRef|shallowReactive|readonly|markRaw)\s*\(/);
    if (wrapperMatch) {
      pos += wrapperMatch[0].length;
      const inner = parseValue();
      skipWs();
      if (cleaned[pos] !== ')') return SENTINEL_INVALID;
      pos++;
      return inner;
    }

    const kwMatch = cleaned.slice(pos).match(/^(true|false|null|undefined)\b/);
    if (kwMatch) {
      pos += kwMatch[0].length;
      if (kwMatch[1] === 'true') return true;
      if (kwMatch[1] === 'false') return false;
      return null;
    }

    return SENTINEL_INVALID;
  };

  const parsed = parseValue();
  if (parsed === SENTINEL_INVALID) return { ok: false, value: null };
  skipWs();
  if (pos < len && cleaned[pos] === ';') {
    pos++;
    skipWs();
  }
  if (pos !== len) return { ok: false, value: null };
  return { ok: true, value: sanitizePlainObject(parsed) };
}

function findBalancedSegment(str, openIdx, openChar, closeChar) {
  let depth = 0;
  let i = openIdx;
  const len = str.length;
  while (i < len) {
    const ch = str[i];
    if (ch === '"' || ch === "'" || ch === '`') {
      const q = ch;
      i++;
      while (i < len) {
        if (str[i] === '\\') {
          i += 2;
          continue;
        }
        if (str[i] === q) {
          i++;
          break;
        }
        i++;
      }
      continue;
    }
    if (ch === '/' && str[i + 1] === '/') {
      while (i < len && str[i] !== '\n') i++;
      continue;
    }
    if (ch === '/' && str[i + 1] === '*') {
      i += 2;
      while (i < len && !(str[i] === '*' && str[i + 1] === '/')) i++;
      i += 2;
      continue;
    }
    if (ch === openChar) depth++;
    else if (ch === closeChar) {
      depth--;
      if (depth === 0) {
        return { text: str.slice(openIdx, i + 1), endIdx: i + 1 };
      }
    }
    i++;
  }
  return null;
}

/**
 * Safely extracts JSON or reactive state/charts/metadata from <script type="application/json">,
 * <script setup>, or <script>Options API blocks WITHOUT eval() or new Function().
 */
export function extractSafeScriptState(scriptTagAttrs = '', scriptBody = '') {
  const out = {
    state: {},
    charts: {},
    title: '',
    subtitle: '',
    icon: '',
    warnings: [],
  };

  const body = String(scriptBody || '').trim();
  if (!body) return out;

  const isJsonScript =
    /type\s*=\s*["']?application\/json["']?/i.test(scriptTagAttrs) ||
    /^\s*\{[\s\S]*\}\s*$/.test(body);

  if (isJsonScript) {
    let parsedObj = null;
    try {
      parsedObj = sanitizePlainObject(JSON.parse(body));
    } catch (_) {
      const literalRes = parseSafeJsLiteral(body);
      if (literalRes.ok && literalRes.value && typeof literalRes.value === 'object' && !Array.isArray(literalRes.value)) {
        parsedObj = literalRes.value;
      }
    }

    if (parsedObj && typeof parsedObj === 'object') {
      if (typeof parsedObj.title === 'string') out.title = parsedObj.title;
      if (typeof parsedObj.subtitle === 'string') out.subtitle = parsedObj.subtitle;
      if (typeof parsedObj.icon === 'string') out.icon = parsedObj.icon;
      if (parsedObj.charts && typeof parsedObj.charts === 'object' && !Array.isArray(parsedObj.charts)) {
        out.charts = { ...parsedObj.charts };
      }
      if (parsedObj.state && typeof parsedObj.state === 'object' && !Array.isArray(parsedObj.state)) {
        Object.assign(out.state, parsedObj.state);
      }
      const reservedMeta = new Set(['title', 'subtitle', 'icon', 'state', 'charts', 'styles', 'css', 'id', 'synthesized']);
      for (const [k, v] of Object.entries(parsedObj)) {
        if (!reservedMeta.has(k) && !(k in out.state)) {
          out.state[k] = v;
        }
      }
      return out;
    }
    out.warnings.push('invalid_json_script_block');
  }

  // Fallback path: safe AST-like literal extraction from <script> / <script setup>
  const stripped = stripJsCommentsOutsideStrings(body);

  // 1) Options API data() { return { ... } } or data: () => ({ ... })
  const dataReturnMatch = stripped.match(/\bdata\s*(?:\(\s*\)|:\s*(?:function\s*\(\s*\)|\(\s*\)\s*=>))\s*(?:\{\s*return\s*\(?|\(\s*)(\{)/);
  if (dataReturnMatch) {
    const braceIdx = dataReturnMatch.index + dataReturnMatch[0].length - 1;
    const seg = findBalancedSegment(stripped, braceIdx, '{', '}');
    if (seg) {
      const lit = parseSafeJsLiteral(seg.text);
      if (lit.ok && lit.value && typeof lit.value === 'object') {
        if (lit.value.charts && typeof lit.value.charts === 'object' && !Array.isArray(lit.value.charts)) {
          out.charts = { ...lit.value.charts };
        }
        const { charts: _charts, ...rest } = lit.value;
        Object.assign(out.state, rest);
      }
    }
  }

  // 2) Composition API declarations: const/let/var foo = ref(...)/reactive(...)/literal
  const declRe = /(?:^|[;\r\n])\s*(?:const|let|var)\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*=\s*/g;
  let match;
  while ((match = declRe.exec(stripped)) !== null) {
    const varName = match[1];
    if (varName === '__proto__' || varName === 'constructor' || varName === 'prototype') continue;

    let rhsStart = match.index + match[0].length;
    while (rhsStart < stripped.length && /\s/.test(stripped[rhsStart])) rhsStart++;
    if (rhsStart >= stripped.length) continue;

    let rhsText = '';
    const wrapperMatch = stripped.slice(rhsStart).match(/^(?:ref|reactive|shallowRef|shallowReactive|readonly|markRaw)\s*\(/);
    if (wrapperMatch) {
      const openParen = rhsStart + wrapperMatch[0].length - 1;
      const seg = findBalancedSegment(stripped, openParen, '(', ')');
      if (!seg) continue;
      rhsText = stripped.slice(rhsStart, seg.endIdx);
      declRe.lastIndex = seg.endIdx;
    } else if (stripped[rhsStart] === '{' || stripped[rhsStart] === '[') {
      const openCh = stripped[rhsStart];
      const closeCh = openCh === '{' ? '}' : ']';
      const seg = findBalancedSegment(stripped, rhsStart, openCh, closeCh);
      if (!seg) continue;
      rhsText = seg.text;
      declRe.lastIndex = seg.endIdx;
    } else {
      // Primitive literal up to ; or newline
      let end = rhsStart;
      while (end < stripped.length) {
        const c = stripped[end];
        if (c === '"' || c === "'" || c === '`') {
          const q = c;
          end++;
          while (end < stripped.length) {
            if (stripped[end] === '\\') {
              end += 2;
              continue;
            }
            if (stripped[end] === q) {
              end++;
              break;
            }
            end++;
          }
          continue;
        }
        if (c === ';' || c === '\n' || c === '\r') break;
        end++;
      }
      rhsText = stripped.slice(rhsStart, end).trim();
      declRe.lastIndex = end;
    }

    if (!rhsText) continue;
    const parsedVal = parseSafeJsLiteral(rhsText);
    if (!parsedVal.ok) {
      out.warnings.push(`skipped_unsafe_declaration:${varName}`);
      continue;
    }

    if (varName === 'charts' && parsedVal.value && typeof parsedVal.value === 'object' && !Array.isArray(parsedVal.value)) {
      out.charts = { ...out.charts, ...parsedVal.value };
    } else if (varName === 'state' && parsedVal.value && typeof parsedVal.value === 'object' && !Array.isArray(parsedVal.value)) {
      Object.assign(out.state, parsedVal.value);
    } else if (varName === 'title' && typeof parsedVal.value === 'string') {
      out.title = parsedVal.value;
    } else if (varName === 'subtitle' && typeof parsedVal.value === 'string') {
      out.subtitle = parsedVal.value;
    } else if (varName === 'icon' && typeof parsedVal.value === 'string') {
      out.icon = parsedVal.value;
    } else {
      out.state[varName] = parsedVal.value;
    }
  }

  return out;
}

// ============================================================================
// SFC / MARKDOWN BLOCK PARSER
// ============================================================================
function stripOuterMarkdownFences(raw) {
  let s = String(raw || '').trim();
  const openFenceMatch = s.match(/^```(?:vue-ui|vue|ui-layout|vuetify|html)?\s*\r?\n?/i);
  if (openFenceMatch) {
    s = s.slice(openFenceMatch[0].length);
    s = s.replace(/\r?\n?```\s*$/, '');
  }
  return s.trim();
}

function extractRootTemplateSection(source) {
  // Strip leading <script>/<style>/comments to check whether a top-level SFC <template> exists
  // (avoids confusing Vuetify inner <template #activator> slots for the SFC root block).
  const withoutPreBlocks = source.replace(/^(?:\s|<!--[\s\S]*?-->|<script\b[\s\S]*?<\/script\s*>|<style\b[\s\S]*?<\/style\s*>)+/i, '');
  if (!/^<template(?:\s+(?!#|v-)[^>]*)?>/i.test(withoutPreBlocks)) {
    return { found: false, template: '' };
  }

  // Match outermost <template>...</template> while counting nested <template> slot tags
  const tokenRe = /<\/?template(?:\s[^>]*)?>/gi;
  let firstOpenEnd = -1;
  let depth = 0;
  let match;
  while ((match = tokenRe.exec(source)) !== null) {
    const tag = match[0];
    const isClose = tag.startsWith('</');
    if (!isClose) {
      if (depth === 0) {
        if (/^<template\s+(?:#|v-)/i.test(tag)) {
          return { found: false, template: '' };
        }
        firstOpenEnd = match.index + tag.length;
      }
      depth++;
    } else if (depth > 0) {
      depth--;
      if (depth === 0 && firstOpenEnd !== -1) {
        return {
          found: true,
          template: source.slice(firstOpenEnd, match.index).trim(),
        };
      }
    }
  }
  if (firstOpenEnd !== -1) {
    return {
      found: true,
      template: source
        .slice(firstOpenEnd)
        .replace(/<script\b[\s\S]*$/i, '')
        .replace(/<style\b[\s\S]*$/i, '')
        .trim(),
    };
  }
  return { found: false, template: '' };
}

/**
 * Parses either a structured UI block object or raw SFC/markdown string into a normalized descriptor.
 */
export function parseVueUiBlock(block) {
  const result = {
    id: '',
    title: '',
    subtitle: '',
    icon: 'mdi-vuejs',
    fiscalBadge: '',
    synthesized: false,
    template: '',
    state: {},
    charts: {},
    styles: '',
    sourceCode: '',
    warnings: [],
  };

  if (!block) return result;

  if (typeof block === 'string') {
    const rawSfc = stripOuterMarkdownFences(block);
    result.sourceCode = rawSfc;

    // Extract all <script ...>...</script> blocks
    const scriptRe = /<script\b([^>]*)>([\s\S]*?)(?:<\/script\s*>|$)/gi;
    let sMatch;
    while ((sMatch = scriptRe.exec(rawSfc)) !== null) {
      const attrs = sMatch[1] || '';
      if (/\bsrc\s*=/i.test(attrs)) {
        result.warnings.push('stripped_external_script_src');
        continue;
      }
      const extracted = extractSafeScriptState(attrs, sMatch[2] || '');
      if (extracted.title && !result.title) result.title = extracted.title;
      if (extracted.subtitle && !result.subtitle) result.subtitle = extracted.subtitle;
      if (extracted.icon && result.icon === 'mdi-vuejs') result.icon = extracted.icon;
      Object.assign(result.state, extracted.state);
      Object.assign(result.charts, extracted.charts);
      result.warnings.push(...extracted.warnings);
    }

    // Extract all <style ...>...</style> blocks
    const styleParts = [];
    const styleRe = /<style\b[^>]*>([\s\S]*?)(?:<\/style\s*>|$)/gi;
    let stMatch;
    while ((stMatch = styleRe.exec(rawSfc)) !== null) {
      if (stMatch[1]?.trim()) styleParts.push(stMatch[1].trim());
    }
    result.styles = styleParts.join('\n\n');

    // Extract <template>...</template>
    const tplExtracted = extractRootTemplateSection(rawSfc);
    if (tplExtracted.found) {
      result.template = tplExtracted.template;
    } else {
      result.template = rawSfc
        .replace(/<script\b[\s\S]*?(?:<\/script\s*>|$)/gi, '')
        .replace(/<style\b[\s\S]*?(?:<\/style\s*>|$)/gi, '')
        .trim();
    }

    return result;
  }

  if (typeof block === 'object') {
    result.id = block.id ? String(block.id) : '';
    result.title = typeof block.title === 'string' ? block.title : '';
    result.subtitle = typeof block.subtitle === 'string' ? block.subtitle : '';
    result.icon = typeof block.icon === 'string' && block.icon.trim() ? block.icon.trim() : 'mdi-vuejs';
    result.fiscalBadge = typeof block.fiscalBadge === 'string'
      ? block.fiscalBadge
      : (typeof block.fiscal_badge === 'string' ? block.fiscal_badge : '');
    result.synthesized = Boolean(block.synthesized);

    const rawTemplateInput =
      typeof block.template === 'string'
        ? block.template
        : (typeof block.raw === 'string'
            ? block.raw
            : (typeof block.raw_code === 'string'
                ? block.raw_code
                : (typeof block.code === 'string'
                    ? block.code
                    : (typeof block.sourceCode === 'string' ? block.sourceCode : ''))));

    const looksLikeFullSfc =
      /^(?:\s|<!--[\s\S]*?-->|<script\b[\s\S]*?<\/script\s*>|<style\b[\s\S]*?<\/style\s*>)*<template(?:\s+(?!#|v-)[^>]*)?>/i.test(rawTemplateInput) ||
      /<script\b/i.test(rawTemplateInput) ||
      /<style\b/i.test(rawTemplateInput) ||
      /^\s*```/i.test(rawTemplateInput);

    if (looksLikeFullSfc) {
      const sub = parseVueUiBlock(rawTemplateInput);
      result.template = sub.template;
      result.state = { ...sub.state };
      result.charts = { ...sub.charts };
      result.styles = sub.styles;
      result.warnings.push(...sub.warnings);
      if (!result.title && sub.title) result.title = sub.title;
      if (!result.subtitle && sub.subtitle) result.subtitle = sub.subtitle;
      if (result.icon === 'mdi-vuejs' && sub.icon) result.icon = sub.icon;
    } else {
      result.template = rawTemplateInput.trim();
    }

    if (block.state && typeof block.state === 'object' && !Array.isArray(block.state)) {
      Object.assign(result.state, sanitizePlainObject(block.state) || {});
    }
    if (block.charts && typeof block.charts === 'object' && !Array.isArray(block.charts)) {
      Object.assign(result.charts, sanitizePlainObject(block.charts) || {});
    }
    if (typeof block.styles === 'string' && block.styles.trim()) {
      result.styles = block.styles.trim();
    } else if (typeof block.css === 'string' && block.css.trim()) {
      result.styles = block.css.trim();
    }

    if (typeof block.sourceCode === 'string' && block.sourceCode.trim()) {
      result.sourceCode = block.sourceCode.trim();
    } else if (typeof block.raw_code === 'string' && block.raw_code.trim()) {
      result.sourceCode = block.raw_code.trim();
    } else {
      const jsonMeta = {
        ...(result.title ? { title: result.title } : {}),
        ...(result.subtitle ? { subtitle: result.subtitle } : {}),
        ...(result.icon ? { icon: result.icon } : {}),
        state: result.state,
        charts: result.charts,
      };
      const parts = [
        `<template>\n${result.template}\n</template>`,
        `<script type="application/json">\n${JSON.stringify(jsonMeta, null, 2)}\n</script>`,
      ];
      if (result.styles) {
        parts.push(`<style scoped>\n${result.styles}\n</style>`);
      }
      result.sourceCode = parts.join('\n\n');
    }
  }

  return result;
}

// ============================================================================
// TEMPLATE SANITIZER & TAG AUTO-BALANCER
// ============================================================================
function parseTagAttributes(attrSlice) {
  const attrs = [];
  let i = 0;
  const len = attrSlice.length;

  while (i < len) {
    while (i < len && /\s/.test(attrSlice[i])) i++;
    if (i >= len) break;
    if (attrSlice[i] === '/' && i + 1 >= len) break;

    const nameStart = i;
    while (i < len && !/[\s=/>]/.test(attrSlice[i])) i++;
    const name = attrSlice.slice(nameStart, i);
    if (!name) {
      i++;
      continue;
    }

    while (i < len && /\s/.test(attrSlice[i])) i++;
    if (attrSlice[i] !== '=') {
      attrs.push({ name, hasValue: false, quote: '', value: '' });
      continue;
    }

    i++; // skip =
    while (i < len && /\s/.test(attrSlice[i])) i++;
    if (i >= len) {
      attrs.push({ name, hasValue: true, quote: '"', value: '' });
      break;
    }

    const ch = attrSlice[i];
    if (ch === '"' || ch === "'") {
      const quote = ch;
      i++;
      const valStart = i;
      while (i < len && attrSlice[i] !== quote) i++;
      const value = attrSlice.slice(valStart, i);
      if (i < len && attrSlice[i] === quote) i++;
      attrs.push({ name, hasValue: true, quote, value });
    } else {
      const valStart = i;
      while (i < len && !/\s/.test(attrSlice[i])) i++;
      attrs.push({ name, hasValue: true, quote: '"', value: attrSlice.slice(valStart, i) });
    }
  }

  return attrs;
}

function escapeAttrValue(val, quote = '"') {
  const s = String(val ?? '');
  if (quote === "'") return s.replace(/'/g, '&#39;');
  return s.replace(/"/g, '&quot;');
}

function isDynamicVueAttr(attrName) {
  const lower = attrName.toLowerCase();
  return (
    lower.startsWith(':') ||
    lower.startsWith('@') ||
    lower.startsWith('#') ||
    lower.startsWith('.') ||
    lower.startsWith('v-')
  );
}

function sanitizeTagAttributes(tagName, attrSlice, warnings) {
  const parsed = parseTagAttributes(attrSlice);
  const kept = [];
  let hasTargetBlank = false;
  let hasRel = false;

  for (const attr of parsed) {
    const nameLower = attr.name.toLowerCase();

    // 1. Block native DOM on* handlers (while preserving Vue @click / v-on:click)
    if (/^on[a-z0-9_:-]+$/i.test(nameLower)) {
      warnings.push(`stripped_dom_handler:${attr.name}`);
      continue;
    }
    // Block bound :on* / v-bind:on* / .on* native event attrs (including hyphenated :on-error & modifiers)
    if (/^(?::|v-bind:|\.)on[a-z0-9_.:-]+$/i.test(nameLower)) {
      warnings.push(`stripped_bound_dom_handler:${attr.name}`);
      continue;
    }

    // 2. Block dynamic argument names like :[attr] or @[evt] (could target innerHTML/on*)
    if (/^(?::|@|#|\.|v-(?:bind|on):)\[/i.test(nameLower)) {
      warnings.push(`stripped_dynamic_arg:${attr.name}`);
      continue;
    }

    // 3. Block v-html, v-is, srcdoc, and bound innerHTML/outerHTML (.prop or v-bind) sinks
    if (
      nameLower === 'v-html' ||
      nameLower.startsWith('v-html:') ||
      nameLower === 'v-is' ||
      nameLower === 'srcdoc' ||
      /^(?::|v-bind:|\.)(?:innerhtml|outerhtml|inner-html|outer-html|srcdoc)(?:\.[a-z0-9_-]+)*$/i.test(nameLower)
    ) {
      warnings.push(`stripped_${nameLower}`);
      continue;
    }

    // 3. Block dangerous :is / is values targeting script/iframe/etc.
    if (nameLower === 'is' || nameLower === ':is' || nameLower === 'v-bind:is') {
      const cleanIs = String(attr.value || '').replace(/['"\s]/g, '').toLowerCase();
      if (DANGEROUS_TAGS.has(cleanIs) || isUnsafeVueExpression(attr.value)) {
        warnings.push(`stripped_dangerous_is:${cleanIs}`);
        continue;
      }
    }

    // 4. Block dangerous URI schemes (javascript:, vbscript:, data:text/html) and CSS expression()
    if (attr.hasValue && isDangerousUri(attr.value)) {
      warnings.push(`stripped_dangerous_uri:${attr.name}`);
      continue;
    }
    if (
      nameLower === 'style' &&
      attr.hasValue &&
      /expression\s*\(|-moz-binding|behavior\s*:/i.test(normalizeForProtocolCheck(attr.value))
    ) {
      warnings.push('stripped_unsafe_inline_style');
      continue;
    }

    // 5. Block unsafe JS expressions in Vue dynamic attrs (:prop, @event, v-*)
    if (attr.hasValue && isDynamicVueAttr(nameLower) && isUnsafeVueExpression(attr.value)) {
      warnings.push(`blocked_unsafe_attr_expr:${attr.name}`);
      if (nameLower === 'v-if' || nameLower === 'v-else-if' || nameLower === 'v-show') {
        kept.push({ ...attr, value: 'false' });
      } else if (nameLower === 'v-for') {
        const inMatch = attr.value.match(/^([\s\S]+?\s+(?:in|of)\s+)/);
        kept.push({ ...attr, value: inMatch ? `${inMatch[1]}[]` : 'item in []' });
      }
      continue;
    }

    if (nameLower === 'target' && attr.value.trim().toLowerCase() === '_blank') {
      hasTargetBlank = true;
    }
    if (nameLower === 'rel') {
      hasRel = true;
    }

    kept.push(attr);
  }

  if (tagName === 'a' && hasTargetBlank && !hasRel) {
    kept.push({ name: 'rel', hasValue: true, quote: '"', value: 'noopener noreferrer' });
  }

  if (!kept.length) return '';
  return (
    ' ' +
    kept
      .map((a) => (a.hasValue ? `${a.name}=${a.quote}${escapeAttrValue(a.value, a.quote)}${a.quote}` : a.name))
      .join(' ')
  );
}

function sanitizeTextMustaches(textChunk, warnings) {
  return textChunk.replace(/\{\{([\s\S]*?)\}\}/g, (full, expr) => {
    if (isUnsafeVueExpression(expr)) {
      warnings.push('blocked_unsafe_mustache');
      return '';
    }
    return full;
  });
}

function scanTagEnd(str, startIdx) {
  let i = startIdx + 1;
  const len = str.length;
  let quote = null;
  while (i < len) {
    const ch = str[i];
    if (quote) {
      if (ch === quote) quote = null;
      i++;
      continue;
    }
    if (ch === '"' || ch === "'") {
      quote = ch;
      i++;
      continue;
    }
    if (ch === '>') return i;
    i++;
  }
  return -1;
}

/**
 * Sanitizes a Vue template (removing dangerous tags/attrs/URIs/unsafe expressions)
 * and balances unclosed/mismatched HTML/Vuetify tags.
 */
export function sanitizeVueTemplate(rawTemplate) {
  const warnings = [];
  if (!rawTemplate || typeof rawTemplate !== 'string') {
    return { template: '', warnings };
  }

  let src = rawTemplate.trim();
  // Strip HTML comments first
  src = src.replace(/<!--[\s\S]*?-->/g, '');

  // Strip dangerous void tags (single tag only) & container tags (along with their bodies),
  // looping until fixed point to defeat nested tag smuggling like <scr<script></script>ipt>.
  const DANGEROUS_VOID = new Set(['embed', 'link', 'base', 'meta']);
  let pass = 0;
  let prevSrc;
  do {
    prevSrc = src;
    for (const tag of DANGEROUS_TAGS) {
      if (DANGEROUS_VOID.has(tag)) {
        const voidTagRe = new RegExp(`<${tag}\\b(?:"[^"]*"|'[^']*'|[^'">])*>`, 'gi');
        src = src.replace(voidTagRe, () => {
          warnings.push(`stripped_tag:${tag}`);
          return '';
        });
      } else {
        const selfCloseRe = new RegExp(`<${tag}\\b(?:"[^"]*"|'[^']*'|[^'">])*\\/\\s*>`, 'gi');
        src = src.replace(selfCloseRe, () => {
          warnings.push(`stripped_tag:${tag}`);
          return '';
        });
        const pairedRe = new RegExp(`<${tag}\\b[^>]*>[\\s\\S]*?(?:<\\/${tag}\\s*>|$)`, 'gi');
        src = src.replace(pairedRe, () => {
          warnings.push(`stripped_tag:${tag}`);
          return '';
        });
      }
    }
    pass++;
  } while (src !== prevSrc && pass < 10);

  // Remove any remaining orphan closing tags after nested container stripping completes
  for (const tag of DANGEROUS_TAGS) {
    const strayCloseRe = new RegExp(`<\\/${tag}\\s*>`, 'gi');
    src = src.replace(strayCloseRe, '');
  }

  const outTokens = [];
  const openStack = [];
  let i = 0;
  const len = src.length;

  while (i < len) {
    const ltIdx = src.indexOf('<', i);
    const mustIdx = src.indexOf('{{', i);

    // Handle {{ ... }} mustaches before scanning HTML tags so expressions like {{ a<b ? 1 : 2 }} never parse as tags
    if (mustIdx !== -1 && (ltIdx === -1 || mustIdx < ltIdx)) {
      if (mustIdx > i) {
        outTokens.push(src.slice(i, mustIdx));
      }
      const closeMustIdx = src.indexOf('}}', mustIdx + 2);
      if (closeMustIdx === -1) {
        outTokens.push(sanitizeTextMustaches(src.slice(mustIdx), warnings));
        break;
      }
      const rawExpr = src.slice(mustIdx + 2, closeMustIdx);
      if (isUnsafeVueExpression(rawExpr)) {
        warnings.push('blocked_unsafe_mustache');
      } else {
        outTokens.push(`{{${rawExpr.replace(/</g, '&lt;')}}}`);
      }
      i = closeMustIdx + 2;
      continue;
    }

    if (ltIdx === -1) {
      outTokens.push(sanitizeTextMustaches(src.slice(i), warnings));
      break;
    }

    if (ltIdx > i) {
      outTokens.push(sanitizeTextMustaches(src.slice(i, ltIdx), warnings));
    }

    const nextCh = src[ltIdx + 1];
    // Not a tag start (e.g. "a < b" in text) -> escape safely or keep literal
    if (!nextCh || !/[a-zA-Z/!]/.test(nextCh)) {
      outTokens.push('&lt;');
      i = ltIdx + 1;
      continue;
    }

    const gtIdx = scanTagEnd(src, ltIdx);
    if (gtIdx === -1) {
      // Truncated trailing open tag at EOF: drop cleanly so compiler doesn't fail
      warnings.push('dropped_truncated_trailing_tag');
      break;
    }

    const rawTagInner = src.slice(ltIdx + 1, gtIdx).trim();
    i = gtIdx + 1;

    if (!rawTagInner || rawTagInner.startsWith('!')) {
      continue;
    }

    // Closing tag </tag>
    if (rawTagInner.startsWith('/')) {
      const closeName = rawTagInner.slice(1).trim().split(/[\s/>]/)[0].toLowerCase();
      if (!closeName || DANGEROUS_TAGS.has(closeName) || VOID_HTML_TAGS.has(closeName)) {
        continue;
      }
      const stackIdx = openStack.lastIndexOf(closeName);
      if (stackIdx === -1) {
        // Drop unmatched stray closing tag
        warnings.push(`dropped_stray_closing_tag:${closeName}`);
        continue;
      }
      while (openStack.length - 1 > stackIdx) {
        const unclosed = openStack.pop();
        warnings.push(`auto_closed_tag:${unclosed}`);
        outTokens.push(`</${unclosed}>`);
      }
      openStack.pop();
      outTokens.push(`</${closeName}>`);
      continue;
    }

    // Opening or self-closing tag
    const tagMatch = rawTagInner.match(/^([A-Za-z][A-Za-z0-9_:-]*)([\s\S]*)$/);
    if (!tagMatch) continue;

    const rawTagName = tagMatch[1];
    const tagLower = rawTagName.toLowerCase();
    let restSlice = tagMatch[2] || '';

    const selfClosing = /\/\s*$/.test(restSlice);
    if (selfClosing) {
      restSlice = restSlice.replace(/\/\s*$/, '');
    }

    if (DANGEROUS_TAGS.has(tagLower)) {
      warnings.push(`stripped_tag:${tagLower}`);
      continue;
    }

    const cleanAttrs = sanitizeTagAttributes(tagLower, restSlice, warnings);
    const isVoid = selfClosing || VOID_HTML_TAGS.has(tagLower);

    if (isVoid) {
      outTokens.push(`<${rawTagName}${cleanAttrs}${selfClosing ? ' /' : ''}>`);
    } else {
      openStack.push(tagLower);
      outTokens.push(`<${rawTagName}${cleanAttrs}>`);
    }
  }

  // Balance any remaining unclosed tags at EOF
  while (openStack.length > 0) {
    const unclosed = openStack.pop();
    warnings.push(`auto_closed_tag:${unclosed}`);
    outTokens.push(`</${unclosed}>`);
  }

  return {
    template: outTokens.join('').trim(),
    warnings,
  };
}

// ============================================================================
// SCOPED CSS SANITIZER
// ============================================================================
function scopeSelectorList(selectorText, scopeClass) {
  const scopeSel = `.${scopeClass}`;
  return selectorText
    .split(',')
    .map((part) => {
      let s = part.trim();
      if (!s) return '';
      // Replace root-level selectors cleanly
      s = s.replace(/\b(?:html|body)\b|:root|:host/gi, scopeSel);
      // Handle :deep(...)
      s = s.replace(/:deep\(\s*([^)]+)\s*\)/g, '$1');
      if (s.startsWith(scopeSel)) return s;
      return `${scopeSel} ${s}`;
    })
    .filter(Boolean)
    .join(', ');
}

function sanitizeDeclarationBlock(decls, warnings) {
  return decls
    .split(';')
    .map((line) => line.trim())
    .filter((line) => {
      if (!line) return false;
      const normalized = normalizeForProtocolCheck(line);
      if (
        /expression\s*\(/i.test(normalized) ||
        DANGEROUS_PROTOCOL_RE.test(normalized) ||
        /-moz-binding|behavior\s*:/i.test(normalized)
      ) {
        warnings.push('stripped_unsafe_css_declaration');
        return false;
      }
      return true;
    })
    .join('; ');
}

function scopeCssBlocks(css, scopeClass, warnings, insideKeyframes = false) {
  let out = '';
  let i = 0;
  const len = css.length;

  while (i < len) {
    while (i < len && /\s/.test(css[i])) i++;
    if (i >= len) break;

    const braceIdx = css.indexOf('{', i);
    const semiIdx = css.indexOf(';', i);

    if (semiIdx !== -1 && (braceIdx === -1 || semiIdx < braceIdx)) {
      const atLine = css.slice(i, semiIdx + 1).trim();
      if (/^@(?:import|charset|namespace)\b/i.test(atLine)) {
        warnings.push('stripped_css_at_rule');
      } else if (atLine && !DANGEROUS_PROTOCOL_RE.test(normalizeForProtocolCheck(atLine))) {
        out += atLine + '\n';
      }
      i = semiIdx + 1;
      continue;
    }

    if (braceIdx === -1) break;

    const header = css.slice(i, braceIdx).trim();
    const seg = findBalancedSegment(css, braceIdx, '{', '}');
    if (!seg) break;

    const inner = seg.text.slice(1, -1).trim();
    i = seg.endIdx;

    if (!header) continue;

    if (/^@(?:import|charset|namespace)\b/i.test(header)) {
      warnings.push('stripped_css_at_rule');
      continue;
    }

    if (/^@(?:-webkit-)?keyframes\b/i.test(header)) {
      const innerKeyframes = scopeCssBlocks(inner, scopeClass, warnings, true);
      out += `${header} {\n${innerKeyframes}}\n`;
      continue;
    }

    if (header.startsWith('@')) {
      const innerMedia = scopeCssBlocks(inner, scopeClass, warnings, false);
      if (innerMedia.trim()) {
        out += `${header} {\n${innerMedia}}\n`;
      }
      continue;
    }

    if (insideKeyframes) {
      const cleanDecls = sanitizeDeclarationBlock(inner, warnings);
      if (cleanDecls) out += `  ${header} { ${cleanDecls}; }\n`;
    } else {
      const scopedSel = scopeSelectorList(header, scopeClass);
      const cleanDecls = sanitizeDeclarationBlock(inner, warnings);
      if (scopedSel && cleanDecls) {
        out += `${scopedSel} { ${cleanDecls}; }\n`;
      }
    }
  }

  return out;
}

/**
 * Strips @import, expression(), javascript:, HTML tags and scopes selectors under .<scopeClass>.
 */
export function sanitizeScopedCss(rawCss, scopeClass = 'ai-vue-scope') {
  const warnings = [];
  if (!rawCss || typeof rawCss !== 'string') {
    return { css: '', warnings };
  }
  const clean = rawCss
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/[<>]/g, '')
    .replace(/<!--|-->/g, '')
    .replace(/@(?:import|charset|namespace)\b[^;\n]*(?:;|$)/gi, () => {
      warnings.push('stripped_css_at_rule');
      return '';
    });

  const scoped = scopeCssBlocks(clean, scopeClass, warnings, false).trim();
  return { css: scoped, warnings };
}

// ============================================================================
// RUNTIME FORMATTERS & APEXCHARTS CONFIG BUILDER
// ============================================================================
function getIntlLocale(localeCode) {
  if (localeCode === 'fr') return 'fr-FR';
  if (localeCode === 'es') return 'es-ES';
  return 'en-US';
}

function roundNum(val) {
  const n = Number(val);
  return Number.isFinite(n) ? Math.round((n + Number.EPSILON) * 100) / 100 : 0;
}

function formatNumLocale(val, localeCode, decimals = 2) {
  const n = Number(val);
  if (!Number.isFinite(n)) return '0';
  const factor = Math.pow(10, decimals);
  const cleaned = Math.round((n + Number.EPSILON) * factor) / factor;
  return new Intl.NumberFormat(getIntlLocale(localeCode), {
    minimumFractionDigits: cleaned % 1 === 0 ? 0 : Math.min(decimals, 2),
    maximumFractionDigits: decimals,
  }).format(cleaned);
}

function formatCompactLocale(val, localeCode) {
  const n = Number(val);
  if (!Number.isFinite(n)) return '0';
  if (Math.abs(n) >= 1_000_000) {
    return new Intl.NumberFormat(getIntlLocale(localeCode), {
      notation: 'compact',
      maximumFractionDigits: 1,
    }).format(n);
  }
  return formatNumLocale(n, localeCode, 2);
}

function deepMergeObjects(base, extra) {
  if (!extra || typeof extra !== 'object' || Array.isArray(extra)) return base;
  const out = { ...base };
  for (const [k, v] of Object.entries(extra)) {
    if (k === '__proto__' || k === 'constructor' || k === 'prototype') continue;
    if (v && typeof v === 'object' && !Array.isArray(v) && out[k] && typeof out[k] === 'object' && !Array.isArray(out[k])) {
      out[k] = deepMergeObjects(out[k], v);
    } else {
      out[k] = v;
    }
  }
  return out;
}

function resolveChartValueFormat(chartObj) {
  const vf = String(chartObj?.value_format || '').toLowerCase();
  if (['currency', 'weight', 'percent', 'number'].includes(vf)) return vf;
  const unit = String(chartObj?.unit || '').toLowerCase();
  const title = String(chartObj?.title || '').toLowerCase();
  if (unit === '%' || /\b(percent|pourcentage|taux|rate|%)\b/i.test(title)) return 'percent';
  if (unit === 'kg' || /\b(kg|ton|tonne|weight|poids)\b/i.test(`${unit} ${title}`)) return 'weight';
  if (unit === 'dh' || unit === 'mad' || chartObj?.is_currency || /(dh|mad|price|prix|montant|revenue|charge|invoice|facture|ca|solde)/i.test(title)) {
    return 'currency';
  }
  return 'number';
}

function normalizeChartTypeString(rawType, chartObj) {
  const lower = String(rawType || chartObj?.type || 'bar').trim().toLowerCase();
  const map = {
    bar: 'bar',
    column: 'bar',
    horizontalbar: 'horizontalBar',
    horizontal_bar: 'horizontalBar',
    'horizontal-bar': 'horizontalBar',
    stackedbar: 'stackedBar',
    stacked_bar: 'stackedBar',
    'stacked-bar': 'stackedBar',
    line: 'line',
    area: 'area',
    donut: 'donut',
    doughnut: 'donut',
    pie: 'pie',
    radialbar: 'radialBar',
    radial_bar: 'radialBar',
    'radial-bar': 'radialBar',
    radial: 'radialBar',
    radar: 'radar',
    treemap: 'treemap',
    scatter: 'scatter',
    mixed: 'mixed',
  };
  let resolved = map[lower] || 'bar';
  if (resolved === 'bar' && chartObj?.horizontal) resolved = 'horizontalBar';
  else if (resolved === 'bar' && chartObj?.stacked) resolved = 'stackedBar';
  return resolved;
}

/**
 * Generates sleek Light/Dark adaptive ApexCharts options for a chart descriptor.
 */
export function buildAdaptiveChartOptions(chartObj = {}, ctx = {}) {
  const isDark = Boolean(ctx.isDark);
  const localeCode = ctx.locale || 'en';
  const defaultCurrency = ctx.currency || 'DH';
  const textColor = isDark ? '#CBD5E1' : '#334155';
  const gridColor = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(15,23,42,0.08)';
  const chartType = normalizeChartTypeString(chartObj?.type, chartObj);
  const isHorizontal = chartType === 'horizontalBar';
  const isStacked = chartType === 'stackedBar' || (!isHorizontal && Boolean(chartObj?.stacked));

  const valueFormat = resolveChartValueFormat(chartObj);
  const unit = chartObj?.unit || (valueFormat === 'currency' ? defaultCurrency : valueFormat === 'weight' ? 'Kg' : valueFormat === 'percent' ? '%' : '');
  const suffix = unit ? (unit === '%' ? '%' : ` ${unit}`) : '';

  const categories = Array.isArray(chartObj?.categories)
    ? chartObj.categories.map((c) => (c === null || c === undefined ? '—' : String(c)))
    : [];
  const colors = Array.isArray(chartObj?.colors) && chartObj.colors.length
    ? chartObj.colors.filter((c) => typeof c === 'string' && c.trim())
    : AI_CHART_PALETTE;

  const formatMetric = (val) => `${formatNumLocale(val, localeCode, valueFormat === 'percent' ? 1 : 2)}${suffix}`;

  const base = {
    chart: {
      type: chartType === 'horizontalBar' || chartType === 'stackedBar' ? 'bar' : chartType === 'mixed' ? 'line' : chartType,
      height: Number(chartObj?.height) || 260,
      background: 'transparent',
      foreColor: textColor,
      fontFamily: 'Inter, Roboto, sans-serif',
      stacked: isStacked,
      toolbar: {
        show: true,
        tools: { download: true, selection: false, zoom: false, zoomin: false, zoomout: false, pan: false, reset: false },
      },
      animations: {
        enabled: categories.length <= 40,
        speed: 320,
      },
    },
    theme: {
      mode: isDark ? 'dark' : 'light',
    },
    colors,
    legend: {
      position: 'bottom',
      fontSize: '11px',
      labels: { colors: textColor },
      itemMargin: { horizontal: 8, vertical: 4 },
    },
    dataLabels: {
      enabled: Boolean(chartObj?.show_data_labels ?? ['donut', 'pie', 'treemap'].includes(chartType)),
    },
    tooltip: {
      theme: isDark ? 'dark' : 'light',
      y: {
        formatter: (val) => formatMetric(val),
      },
    },
  };

  let built = base;

  if (chartType === 'donut' || chartType === 'pie') {
    built = {
      ...base,
      labels: categories,
      stroke: { width: 1.5, colors: [isDark ? '#131B2E' : '#FFFFFF'] },
      plotOptions: {
        pie: {
          donut: chartType === 'donut'
            ? {
                size: '64%',
                labels: {
                  show: true,
                  name: { show: true, fontSize: '12px', color: textColor },
                  value: {
                    show: true,
                    fontSize: '14px',
                    fontWeight: 700,
                    color: textColor,
                    formatter: (val) => formatMetric(val),
                  },
                  total: {
                    show: true,
                    color: textColor,
                    formatter: (w) => {
                      const totals = w?.globals?.seriesTotals || [];
                      const sum = totals.reduce((a, b) => a + Number(b || 0), 0);
                      return formatMetric(sum);
                    },
                  },
                },
              }
            : undefined,
        },
      },
    };
  } else if (chartType === 'radialBar') {
    built = {
      ...base,
      labels: categories,
      plotOptions: {
        radialBar: {
          hollow: { size: '36%' },
          track: { background: gridColor },
          dataLabels: {
            name: { fontSize: '12px', color: textColor },
            value: {
              fontSize: '13px',
              fontWeight: 700,
              color: textColor,
              formatter: (val) => `${formatNumLocale(val, localeCode, 1)}%`,
            },
          },
        },
      },
    };
  } else if (isHorizontal) {
    built = {
      ...base,
      stroke: { width: 0 },
      plotOptions: {
        bar: {
          horizontal: true,
          borderRadius: 6,
          borderRadiusApplication: 'end',
          barHeight: categories.length > 8 ? '68%' : '54%',
        },
      },
      grid: { borderColor: gridColor, strokeDashArray: 4 },
      xaxis: {
        categories,
        labels: {
          style: { colors: textColor, fontSize: '11px' },
          formatter: (val) => formatCompactLocale(val, localeCode),
        },
        axisBorder: { color: gridColor },
        axisTicks: { color: gridColor },
      },
      yaxis: {
        labels: {
          maxWidth: 160,
          style: { colors: textColor, fontSize: '11px' },
        },
      },
    };
  } else {
    built = {
      ...base,
      stroke: {
        curve: 'smooth',
        width: chartType === 'bar' || chartType === 'stackedBar' ? 0 : 2.5,
      },
      markers: {
        size: chartType === 'line' && categories.length <= 16 ? 4 : 0,
      },
      plotOptions: {
        bar: {
          borderRadius: chartType === 'stackedBar' ? 4 : 6,
          borderRadiusApplication: 'end',
          columnWidth: categories.length > 10 ? '66%' : '48%',
        },
      },
      fill: chartType === 'area'
        ? {
            type: 'gradient',
            gradient: {
              shadeIntensity: 1,
              opacityFrom: 0.4,
              opacityTo: 0.05,
              stops: [0, 95, 100],
            },
          }
        : { opacity: 1 },
      grid: { borderColor: gridColor, strokeDashArray: 4 },
      xaxis: {
        categories,
        labels: {
          rotate: categories.length > 8 ? -30 : 0,
          trim: true,
          maxHeight: 64,
          style: { colors: textColor, fontSize: '11px' },
        },
        axisBorder: { color: gridColor },
        axisTicks: { color: gridColor },
      },
      yaxis: {
        labels: {
          style: { colors: textColor, fontSize: '11px' },
          formatter: (val) => formatCompactLocale(val, localeCode),
        },
      },
    };
  }

  if (chartObj?.options && typeof chartObj.options === 'object') {
    return deepMergeObjects(built, sanitizePlainObject(chartObj.options) || {});
  }
  return built;
}

// ============================================================================
// SAFE APEXCHART WRAPPER & COMPONENT / DIRECTIVE NORMALIZERS
// ============================================================================
function createSafeApexChartWrapper(ApexComponent) {
  if (!ApexComponent) {
    return defineComponent({
      name: 'SafeApexChartPlaceholder',
      props: ['type', 'height', 'width', 'options', 'series'],
      render() {
        return h('div', { class: 'ai-apex-unavailable text-caption text-medium-emphasis pa-4 text-center' }, 'Chart');
      },
    });
  }

  return defineComponent({
    name: 'SafeAiApexChart',
    props: {
      type: { type: String, default: '' },
      height: { type: [Number, String], default: '' },
      width: { type: [Number, String], default: '100%' },
      options: { type: Object, default: () => ({}) },
      series: { type: Array, default: () => [] },
    },
    setup(props, { attrs }) {
      const normalizedOptions = computed(() => {
        const opt = props.options && typeof props.options === 'object' ? props.options : {};
        return {
          ...opt,
          chart: {
            type: props.type || opt?.chart?.type || 'bar',
            background: 'transparent',
            ...(opt.chart || {}),
          },
        };
      });

      const normalizedSeries = computed(() => {
        if (!Array.isArray(props.series)) return [];
        const resolvedType = normalizeChartTypeString(props.type || normalizedOptions.value?.chart?.type, normalizedOptions.value);
        if (resolvedType === 'donut' || resolvedType === 'pie' || resolvedType === 'radialBar') {
          if (
            props.series.length > 0 &&
            typeof props.series[0] === 'object' &&
            Array.isArray(props.series[0]?.data)
          ) {
            return props.series[0].data.map((v) => Math.abs(Number(v) || 0));
          }
          return props.series;
        }
        if (props.series.length > 0 && typeof props.series[0] === 'number') {
          return [{ name: normalizedOptions.value?.title?.text || 'Series', data: props.series }];
        }
        return props.series;
      });

      const resolvedPropType = computed(() => {
        const raw = String(props.type || normalizedOptions.value?.chart?.type || 'bar');
        if (raw === 'horizontalBar' || raw === 'stackedBar') return 'bar';
        if (raw === 'mixed') return 'line';
        return raw;
      });

      const resolvedHeight = computed(() => props.height || normalizedOptions.value?.chart?.height || 260);

      return () =>
        h(ApexComponent, {
          ...attrs,
          type: resolvedPropType.value,
          height: resolvedHeight.value,
          width: props.width,
          options: normalizedOptions.value,
          series: normalizedSeries.value,
        });
    },
  });
}

function normalizeComponentsMap(rawComponents, apexComponent) {
  const out = {};
  if (rawComponents && typeof rawComponents === 'object') {
    for (const [name, comp] of Object.entries(rawComponents)) {
      if (comp && (typeof comp === 'object' || typeof comp === 'function')) {
        out[name] = comp;
      }
    }
  }
  const safeApex = createSafeApexChartWrapper(apexComponent);
  out.apexchart = safeApex;
  out.Apexchart = safeApex;
  out.ApexChart = safeApex;
  out.VueApexCharts = safeApex;
  return out;
}

function normalizeDirectivesMap(rawDirectives) {
  const out = {};
  if (rawDirectives && typeof rawDirectives === 'object') {
    for (const [name, dir] of Object.entries(rawDirectives)) {
      if (!dir) continue;
      out[name] = dir;
      // Convert PascalCase (ClickOutside -> click-outside, Ripple -> ripple)
      const kebab = name
        .replace(/([a-z0-9])([A-Z])/g, '$1-$2')
        .toLowerCase();
      out[kebab] = dir;
    }
  }
  return out;
}

// ============================================================================
// NAVIGATION & CSV SAFETY HELPERS
// ============================================================================
function resolveSafeRouteTarget(target, router) {
  const raw = String(target || '').trim();
  if (!raw || isDangerousUri(raw)) return null;
  if (/^(?:https?:)?\/\//i.test(raw)) return null;

  if (router && typeof router.resolve === 'function') {
    try {
      if (raw.startsWith('/')) {
        const resolved = router.resolve(raw);
        if (resolved && resolved.name !== 'NotFound') return resolved.fullPath || raw;
        return raw;
      }
      const byName = router.resolve({ name: raw });
      if (byName && byName.fullPath && byName.name !== 'NotFound') {
        return byName.fullPath;
      }
    } catch (_) {
      // Fallback to path normalization if route name doesn't exist
    }
  }
  return raw.startsWith('/') ? raw : `/${raw}`;
}

function buildCsvBlobContent(headers = [], rows = []) {
  const escapeCell = (val) => {
    let s = String(val ?? '');
    // Guard spreadsheet CSV formula injection
    if (/^[=+\-@\t\r]/.test(s)) s = `'${s}`;
    if (/[",\n\r]/.test(s)) return `"${s.replaceAll('"', '""')}"`;
    return s;
  };
  const hdrLine = (Array.isArray(headers) ? headers : []).map(escapeCell).join(',');
  const rowLines = (Array.isArray(rows) ? rows : []).map((r) =>
    (Array.isArray(r) ? r : Object.values(r || {})).map(escapeCell).join(',')
  );
  return '\uFEFF' + [hdrLine, ...rowLines].filter(Boolean).join('\n');
}

// ============================================================================
// MAIN COMPILER ENTRYPOINT
// ============================================================================
/**
 * Parses, sanitizes, repairs, and compiles an AI-generated Vue UI block into a
 * live, reactive Vue 3 component with Vuetify 3, ApexCharts, MDI Icons, and ERP helpers.
 */
export function compileAiVueComponent(block, options = {}) {
  const parsed = parseVueUiBlock(block);
  const { template: sanitizedTemplate, warnings: templateWarnings } = sanitizeVueTemplate(parsed.template);

  const scopeUid = hashUid(`${parsed.id || ''}:${parsed.title || ''}:${sanitizedTemplate.slice(0, 120)}`);
  const scopeClass = `ai-vue-scope-${scopeUid}`;
  const { css: scopedCss, warnings: cssWarnings } = sanitizeScopedCss(parsed.styles, scopeClass);
  const warnings = [...parsed.warnings, ...templateWarnings, ...cssWarnings];

  if (!sanitizedTemplate) {
    return {
      component: null,
      compileError: options.t?.('ai_vue_empty_template') || 'No Vue template content to render.',
      sanitizedTemplate: '',
      scopedCss,
      scopeClass,
      sourceCode: parsed.sourceCode,
      parsed,
      warnings,
    };
  }

  // Wrap inside a scoped single root container so multi-root templates & scoped CSS work reliably
  const wrappedTemplate = `<div class="ai-vue-compiled-root ${scopeClass}">${sanitizedTemplate}</div>`;

  const compilerErrors = [];
  let renderFn = null;
  try {
    renderFn = compile(wrappedTemplate, {
      onError(err) {
        compilerErrors.push(err?.message || String(err));
      },
    });
  } catch (err) {
    compilerErrors.push(err?.message || String(err));
  }

  if (!renderFn || compilerErrors.length > 0) {
    return {
      component: null,
      compileError: compilerErrors[0] || 'Template compilation failed.',
      sanitizedTemplate,
      scopedCss,
      scopeClass,
      sourceCode: parsed.sourceCode,
      parsed,
      warnings,
    };
  }

  const compMap = normalizeComponentsMap(
    options.components || runtimeRegistry.components,
    options.apexchart || runtimeRegistry.apexchart
  );
  const dirMap = normalizeDirectivesMap(options.directives || runtimeRegistry.directives);

  const useMainStore = options.useMain || runtimeRegistry.useMain;
  const useCompanySettingsStore = options.useCompanySettings || runtimeRegistry.useCompanySettings;
  const useRouterFn = options.useRouter || runtimeRegistry.useRouter;

  const tFn = typeof options.t === 'function' ? options.t : (key, params) => {
    if (key === 'ai_vue_csv_exported') return 'CSV file exported';
    if (key === 'ai_vue_csv_export_detail') return `Downloaded ${params?.filename || 'export.csv'} (${params?.count ?? 0} rows)`;
    if (key === 'ai_vue_copied_title') return 'Copied to clipboard';
    if (key === 'copied_to_clipboard') return 'Copied to clipboard';
    if (key === 'ai_vue_navigation_blocked') return 'Navigation target is not allowed';
    return key;
  };

  const compiledComponent = defineComponent({
    name: `AiGeneratedUi_${scopeUid}`,
    components: compMap,
    directives: dirMap,
    setup() {
      const instance = getCurrentInstance();
      // Inherit app-level components/directives automatically when mounted inside app
      if (instance?.appContext?.components && !options.components && !runtimeRegistry.components) {
        Object.assign(compMap, normalizeComponentsMap(instance.appContext.components, instance.appContext.components.apexchart));
      }

      let mainStore = null;
      let companyStore = null;
      let router = null;
      try { if (typeof useMainStore === 'function') mainStore = useMainStore(); } catch (_) {}
      try { if (typeof useCompanySettingsStore === 'function') companyStore = useCompanySettingsStore(); } catch (_) {}
      try { if (typeof useRouterFn === 'function') router = useRouterFn(); } catch (_) {}

      const isDark = computed(() => Boolean(mainStore?.is_dark ?? options.isDark ?? false));
      const locale = computed(() => {
        const code = mainStore?.lang?.code || options.locale || 'en';
        return ['en', 'fr', 'es', 'ar'].includes(code) ? code : 'en';
      });
      const isRtl = computed(() => {
        if (typeof document !== 'undefined' && document.documentElement?.dir === 'rtl') return true;
        return locale.value === 'ar';
      });
      const currency = computed(() => mainStore?.currency || options.currency || 'DH');
      const fiscalBadge = computed(() => (
        options.fiscalBadge ||
        parsed.fiscalBadge ||
        companyStore?.tvaBadgeLabel ||
        companyStore?.fiscalContext?.badge_label ||
        'Dakhla • 0% TVA'
      ));
      const dakhlaZeroTva = computed(() => (companyStore ? !companyStore.appliesTva : true));

      const initialState = sanitizePlainObject(parsed.state) || {};
      const state = reactive({ ...initialState });

      // Ensure common activeTab / tab convenience sync when either exists
      const rawCharts = sanitizePlainObject(parsed.charts) || {};
      const charts = computed(() => {
        const out = {};
        const ctx = {
          isDark: isDark.value,
          locale: locale.value,
          currency: currency.value,
        };
        for (const [key, cfg] of Object.entries(rawCharts)) {
          if (!cfg || typeof cfg !== 'object') continue;
          const series = Array.isArray(cfg.series) ? cfg.series : [];
          out[key] = {
            ...cfg,
            type: normalizeChartTypeString(cfg.type, cfg),
            height: Number(cfg.height) || 260,
            series,
            options: buildAdaptiveChartOptions(cfg, ctx),
          };
        }
        return out;
      });

      const chartOptions = (chartKeyOrObj) => {
        const ctx = {
          isDark: isDark.value,
          locale: locale.value,
          currency: currency.value,
        };
        if (typeof chartKeyOrObj === 'string') {
          const found = rawCharts[chartKeyOrObj];
          return buildAdaptiveChartOptions(found || { type: 'bar' }, ctx);
        }
        if (chartKeyOrObj && typeof chartKeyOrObj === 'object') {
          return buildAdaptiveChartOptions(chartKeyOrObj, ctx);
        }
        return buildAdaptiveChartOptions({ type: 'bar' }, ctx);
      };

      const formatCurrency = (val, unit) => {
        const u = unit || currency.value || 'DH';
        return `${formatNumLocale(val, locale.value, 2)} ${u}`;
      };
      const formatNumber = (val, decimals = 2) => formatNumLocale(val, locale.value, decimals);
      const formatWeight = (val, unit = 'Kg') => `${formatNumLocale(val, locale.value, 2)} ${unit}`;
      const formatPercent = (val, decimals = 1) => `${formatNumLocale(val, locale.value, decimals)}%`;
      const formatInt = (val) => {
        const n = Number(val);
        if (!Number.isFinite(n)) return '0';
        return new Intl.NumberFormat(getIntlLocale(locale.value), { maximumFractionDigits: 0 }).format(Math.round(n));
      };
      const formatDate = (val) => {
        if (!val) return '—';
        const d = val instanceof Date ? val : new Date(val);
        if (Number.isNaN(d.getTime())) return String(val);
        return new Intl.DateTimeFormat(getIntlLocale(locale.value), {
          day: '2-digit',
          month: 'short',
          year: 'numeric',
        }).format(d);
      };

      const setTab = (val) => {
        if ('activeTab' in state || !('tab' in state)) {
          state.activeTab = val;
        }
        if ('tab' in state || !('activeTab' in state)) {
          state.tab = val;
        }
      };

      const setState = (key, val) => {
        if (typeof key !== 'string' || RESERVED_STATE_KEYS.has(key)) return;
        state[key] = val;
      };

      const toggleState = (key) => {
        if (typeof key !== 'string' || RESERVED_STATE_KEYS.has(key)) return;
        state[key] = !state[key];
      };

      const notifyHost = (payload) => {
        if (typeof options.onNotify === 'function') {
          options.onNotify(payload);
        }
      };

      const navigateTo = (target) => {
        const safePath = resolveSafeRouteTarget(target, router);
        if (!safePath) {
          notifyHost({
            title: tFn('ai_vue_navigation_blocked'),
            detail: String(target || ''),
            color: 'warning',
          });
          return;
        }
        if (typeof options.onNavigate === 'function') {
          options.onNavigate(safePath);
        } else if (router && typeof router.push === 'function') {
          router.push(safePath).catch(() => {});
        }
      };

      const askFollowUp = (prompt) => {
        const text = String(prompt || '').trim();
        if (!text) return;
        if (typeof options.onFollowUp === 'function') {
          options.onFollowUp(text);
        }
      };

      const copyText = async (text, label = '') => {
        const str = String(text ?? '');
        if (!str) return;
        let copied = false;
        try {
          if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(str);
            copied = true;
          }
        } catch (_) {}

        if (!copied && typeof document !== 'undefined') {
          try {
            const ta = document.createElement('textarea');
            ta.value = str;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            copied = document.execCommand('copy');
            document.body.removeChild(ta);
          } catch (_) {}
        }

        if (copied) {
          notifyHost({
            title: tFn('ai_vue_copied_title'),
            detail: label ? `${label}: ${str.slice(0, 64)}` : tFn('copied_to_clipboard'),
            color: '#42A5F5',
          });
        }
      };

      const exportCsv = (headers = [], rows = [], filename = 'jupiter_ai_export.csv') => {
        const safeName = String(filename || 'jupiter_ai_export.csv')
          .replace(/[^a-zA-Z0-9._-]+/g, '_')
          .replace(/^_+|_+$/g, '');
        const finalName = safeName.toLowerCase().endsWith('.csv') ? safeName : `${safeName || 'export'}.csv`;
        const csvContent = buildCsvBlobContent(headers, rows);

        if (typeof document !== 'undefined' && typeof Blob !== 'undefined' && typeof URL !== 'undefined') {
          const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = finalName;
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          URL.revokeObjectURL(url);
        }

        notifyHost({
          title: tFn('ai_vue_csv_exported'),
          detail: tFn('ai_vue_csv_export_detail', {
            filename: finalName,
            count: Array.isArray(rows) ? rows.length : 0,
          }),
          color: '#42A5F5',
        });
      };

      // Spread top-level reactive refs from `state` so templates can write either `state.tab` or `tab`
      const stateRefs = toRefs(state);
      const exposedTopLevel = {};
      for (const [k, r] of Object.entries(stateRefs)) {
        if (!RESERVED_STATE_KEYS.has(k)) {
          exposedTopLevel[k] = r;
        }
      }

      return {
        ...exposedTopLevel,
        state,
        charts,
        chartOptions,
        isDark,
        locale,
        isRtl,
        currency,
        fiscalBadge,
        dakhlaZeroTva,
        formatCurrency,
        formatNumber,
        formatWeight,
        formatPercent,
        formatInt,
        formatDate,
        setTab,
        setState,
        toggleState,
        navigateTo,
        askFollowUp,
        copyText,
        exportCsv,
        t: tFn,
      };
    },
    render: renderFn,
  });

  return {
    component: compiledComponent,
    compileError: null,
    sanitizedTemplate,
    scopedCss,
    scopeClass,
    sourceCode: parsed.sourceCode,
    parsed,
    warnings,
    renderKey: `ai-vue-${scopeUid}`,
  };
}
