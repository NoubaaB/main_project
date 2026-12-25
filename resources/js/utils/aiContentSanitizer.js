/**
 * Shared frontend defense-in-depth sanitizer that strips leaked LLM tool-call XML
 * and protocol tags (Qwen `<tool_call>`, `<function=...>`, `<parameter=...>`,
 * `<|tool_call|>`) from live SSE streams, persisted conversation histories,
 * rendered markdown, copy-to-clipboard payloads, and folded previews.
 *
 * Strictly preserves normal prose, markdown tables, SQL code blocks, and
 * mathematical `<` comparisons such as `x < 100` or `price < 50`.
 */

const PIPE_TOOL_CALL_RE = /<\|tool_call\|>[\s\S]*?(?:<\|\/tool_call\|>|$)/gi;
const ORPHAN_PIPE_TAG_RE = /<\|\/?tool_call\|>/gi;
const TOOL_CALL_BLOCK_RE = /<tool_call\b[^>]*>[\s\S]*?(?:<\/tool_call\s*>|$)/gi;
const FUNCTION_BLOCK_RE = /<function(?:=|\s+name=)[^>]*>[\s\S]*?(?:<\/function\s*>|$)/gi;
const PARAMETER_BLOCK_RE = /<parameter(?:=|\s+name=)[^>]*>[\s\S]*?(?:<\/parameter\s*>|$)/gi;
const ORPHAN_CLOSING_TAG_RE = /<\/\s*(?:tool_call|function|parameter)\s*>/gi;

// Unclosed opening tag cut off at end-of-string (e.g. token limit mid-tag).
const TRUNCATED_OPEN_TAG_RE = /<(?:\/?\s*(?:tool_call(?:\b[^>]*)?|function(?:=|\s+name=)[^>]*|parameter(?:=|\s+name=)[^>]*)|\|\/?tool_call\|?)$/i;

// Trailing partial/incomplete opening or closing fragments during live token streaming.
// Never matches bare `<` or math comparisons like `x < 100`.
const STREAMING_TRAILING_FRAGMENT_RE = /<(?:\/?\s*(?:tool_call(?:\b[^>]*)?|tool_cal|tool_ca|tool_c|tool_|tool|too|to|function(?:(?:=|\s+name=)[^>]*)?|functio|functi|funct|func|parameter(?:(?:=|\s+name=)[^>]*)?|paramete|paramet|parame|param)|\|\/?(?:tool_call\|?|tool_cal|tool_ca|tool_c|tool_|tool|too|to|t)?)$/i;

/**
 * Strip leaked tool-call XML tags from assistant content.
 *
 * @param {string} text
 * @param {{ streaming?: boolean }} [options]
 * @returns {string}
 */
export function stripLeakedToolCallXml(text, { streaming = false } = {}) {
  if (text === null || text === undefined) return '';
  const input = String(text);
  if (!input || !input.includes('<')) return input;

  let cleaned = input
    .replace(PIPE_TOOL_CALL_RE, '')
    .replace(ORPHAN_PIPE_TAG_RE, '')
    .replace(TOOL_CALL_BLOCK_RE, '')
    .replace(FUNCTION_BLOCK_RE, '')
    .replace(PARAMETER_BLOCK_RE, '')
    .replace(ORPHAN_CLOSING_TAG_RE, '')
    .replace(TRUNCATED_OPEN_TAG_RE, '');

  if (streaming) {
    cleaned = cleaned.replace(STREAMING_TRAILING_FRAGMENT_RE, '');
  }

  if (cleaned === input) {
    return input;
  }

  cleaned = cleaned.replace(/\n{3,}/g, '\n\n');
  if (!streaming) {
    cleaned = cleaned.replace(/^\n+/, '').trimEnd();
  }
  return cleaned;
}
