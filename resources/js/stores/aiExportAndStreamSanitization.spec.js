import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const { authMock } = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }
  if (typeof globalThis.window.addEventListener !== 'function') {
    globalThis.window.addEventListener = () => {};
    globalThis.window.removeEventListener = () => {};
  }
  if (typeof globalThis.localStorage === 'undefined') {
    const store = new Map();
    globalThis.localStorage = {
      getItem: (k) => (store.has(k) ? store.get(k) : null),
      setItem: (k, v) => store.set(k, String(v)),
      removeItem: (k) => store.delete(k),
      clear: () => store.clear(),
    };
  }
  return {
    authMock: {
      user: {
        id: 15,
        name: 'Finance Operator',
        is_active: true,
        role: {
          name: 'Finance',
          permissions: ['ai_prompt.view', 'ai.chat.view', 'charges.view'],
        },
      },
      token: 'test-sanctum-token',
      isSuperAdmin: false,
      canSelectAIModel: false,
      canViewAIThinking: true,
      canViewAISql: true,
      canExecuteAiMutations: false,
      canAccessAiChat: true,
      canViewAiTriggers: false,
      canCreateAiTriggers: false,
      canEditAiTriggers: false,
      canDeleteAiTriggers: false,
      canViewAiProactive: false,
      canRunAiProactive: false,
      canViewBusinessKnowledge: false,
      canAccessAnyAiSegment: true,
      allowedAiSegments: ['chat'],
      hasPermission: vi.fn((perm) => ['ai_prompt.view', 'ai.chat.view', 'charges.view'].includes(perm)),
    },
  };
});

vi.mock('annyang', () => ({ default: {} }));

vi.mock('@/stores/Auth', () => ({
  useAuth: () => authMock,
}));

vi.mock('./Auth', () => ({
  useAuth: () => authMock,
}));

vi.mock('@/stores/Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('./Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('@/router', () => ({
  default: { push: vi.fn(() => Promise.resolve()) },
}));

vi.mock('@/echo.js', () => ({
  initSocket: vi.fn(),
  disconnectSocket: vi.fn(),
}));

vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      locale: { value: 'en' },
      t: (key) => key,
    },
  },
}));

import { stripLeakedToolCallXml } from '@/utils/aiContentSanitizer.js';
import {
  normalizeFileExport,
  normalizeUiComponent,
  normalizeUiComponentsList,
  resolveSafeExportUrl,
} from '@/utils/aiComponentCompiler.js';
import { useAiChat } from '@/stores/aiChat.js';

describe('AI Export Card, Stream Sanitization & Tool-Call XML Stripping', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  /* ── 1. stripLeakedToolCallXml ────────────────────────────────────── */
  describe('stripLeakedToolCallXml', () => {
    it('strips complete Qwen <tool_call><function=query_erp_database><parameter=...> blocks', () => {
      const leaked =
        'I have all 307 records ready for download.\n' +
        '<tool_call>\n' +
        '<function=query_erp_database>\n' +
        '<parameter=filters>[{"column":"date","operator":">=","value":"2026-11-01"}]</parameter>\n' +
        '<parameter=select>["charges.id as charge_id","suppliers.name as supplier_name"]</parameter>\n' +
        '<parameter=table>charges</parameter>\n' +
        '</function>\n' +
        '</tool_call>';

      expect(stripLeakedToolCallXml(leaked)).toBe('I have all 307 records ready for download.');
    });

    it('strips unclosed tool_call, standalone function/parameter blocks, pipe tags, and orphan closing tags', () => {
      expect(
        stripLeakedToolCallXml('Summary ready.\n<tool_call>\n<function=query_erp_database>\n<parameter=table>charges')
      ).toBe('Summary ready.');

      expect(
        stripLeakedToolCallXml('Before <function=run_query><parameter=a>1</parameter></function> After')
      ).toBe('Before  After');

      expect(
        stripLeakedToolCallXml('Clean text </tool_call></function></parameter>')
      ).toBe('Clean text');

      expect(
        stripLeakedToolCallXml('Export ready <|tool_call|>{"name":"query_erp_database"}<|/tool_call|>')
      ).toBe('Export ready');

      expect(
        stripLeakedToolCallXml('Partial <|tool_call|>{"name":"query_erp_database"')
      ).toBe('Partial');
    });

    it('strips trailing incomplete opening/closing fragments during live streaming without corrupting trailing spaces', () => {
      expect(stripLeakedToolCallXml('Here are the charges: <tool_call', { streaming: true })).toBe(
        'Here are the charges: '
      );
      expect(stripLeakedToolCallXml('Here are the charges: <tool_c', { streaming: true })).toBe(
        'Here are the charges: '
      );
      expect(stripLeakedToolCallXml('Here are the charges: <function=query_erp', { streaming: true })).toBe(
        'Here are the charges: '
      );
      expect(stripLeakedToolCallXml('Here are the charges: <parameter=filters', { streaming: true })).toBe(
        'Here are the charges: '
      );
      expect(stripLeakedToolCallXml('Done </tool_call', { streaming: true })).toBe('Done ');
      expect(stripLeakedToolCallXml('Done <|tool_call', { streaming: true })).toBe('Done ');
      // Preserve normal trailing space between streamed tokens!
      expect(stripLeakedToolCallXml('Total charges for November ', { streaming: true })).toBe(
        'Total charges for November '
      );
    });

    it('preserves normal prose, markdown tables, SQL code blocks, and mathematical < comparisons', () => {
      const clean = [
        '### Charges Summary (x < 100 kg threshold)',
        '',
        'Records where `weight < 100` and `price < 5000` (a < b && c > d):',
        '',
        '| Bucket | Weight | Count |',
        '| --- | --- | --- |',
        '| Small | < 100 kg | 14 |',
        '| Large | >= 100 kg | 293 |',
        '',
        '```sql',
        'SELECT id, total_price FROM charges WHERE total_weight < 100 AND deleted_at IS NULL;',
        '```',
      ].join('\n');

      expect(stripLeakedToolCallXml(clean, { streaming: false })).toBe(clean);
      expect(stripLeakedToolCallXml(clean, { streaming: true })).toBe(clean);
    });
  });

  /* ── 2. aiComponentCompiler file_export normalization ─────────────── */
  describe('aiComponentCompiler file_export normalization', () => {
    it('normalizes canonical file_export payload and aliases cleanly', () => {
      const raw = {
        type: 'file_export',
        export_uuid: 'exp-uuid-2026-11',
        title: 'Charges — 2026-11',
        subtitle: '307 records ready for download',
        filename_base: 'charges_2026_11',
        row_count: 307,
        truncated: true,
        columns: ['charge_id', 'date', 'supplier_name', 'category_name', 'amount_ht'],
        formats: ['xlsx', 'csv', 'exe'],
        xlsx_url: '/api/ai/exports/exp-uuid-2026-11/download?format=xlsx',
        csv_url: '/api/ai/exports/exp-uuid-2026-11/download?format=csv',
        xlsx_size_bytes: 42180,
        csv_size_bytes: 28410,
        expires_at: '2026-12-26T11:55:00Z',
      };

      const comp = normalizeUiComponent(raw, 0, false);
      expect(comp).not.toBeNull();
      expect(comp.type).toBe('file_export');
      expect(comp.export_uuid).toBe('exp-uuid-2026-11');
      expect(comp.title).toBe('Charges — 2026-11');
      expect(comp.filename_base).toBe('charges_2026_11');
      expect(comp.row_count).toBe(307);
      expect(comp.truncated).toBe(true);
      expect(comp.columns).toEqual(['charge_id', 'date', 'supplier_name', 'category_name', 'amount_ht']);
      expect(comp.formats).toEqual(['xlsx', 'csv']);
      expect(comp.xlsx_url).toBe('/api/ai/exports/exp-uuid-2026-11/download?format=xlsx');
      expect(comp.csv_url).toBe('/api/ai/exports/exp-uuid-2026-11/download?format=csv');
      expect(comp.xlsx_size_bytes).toBe(42180);
      expect(comp.csv_size_bytes).toBe(28410);
      expect(comp.expires_at).toBe('2026-12-26T11:55:00Z');

      // Aliases: data_export, export_card, download_export + export_id/uuid synthesis
      for (const alias of ['data_export', 'export_card', 'download_export']) {
        const normalized = normalizeUiComponent({
          type: alias,
          export_id: 'alias-uuid-42',
          title: 'Alias Export',
          row_count: 12,
        });
        expect(normalized?.type).toBe('file_export');
        expect(normalized?.export_uuid).toBe('alias-uuid-42');
        expect(normalized?.xlsx_url).toBe('/api/ai/exports/alias-uuid-42/download?format=xlsx');
        expect(normalized?.csv_url).toBe('/api/ai/exports/alias-uuid-42/download?format=csv');
      }
    });

    it('rejects external, javascript:, data:, protocol-relative, and path-traversal export URLs', () => {
      expect(resolveSafeExportUrl('https://evil.com/steal.xlsx')).toBe('');
      expect(resolveSafeExportUrl('http://evil.com/api/ai/exports/1/download')).toBe('');
      expect(resolveSafeExportUrl('javascript:alert(1)')).toBe('');
      expect(resolveSafeExportUrl('data:text/html,<script>alert(1)</script>')).toBe('');
      expect(resolveSafeExportUrl('//evil.com/api/ai/exports/1/download')).toBe('');
      expect(resolveSafeExportUrl('/api/ai/exports/../secrets/download')).toBe('');
      expect(resolveSafeExportUrl('/api/ai/exports/valid-123/download?format=xlsx')).toBe(
        '/api/ai/exports/valid-123/download?format=xlsx'
      );

      // Completely malicious export card is dropped
      const dropped = normalizeUiComponent({
        type: 'file_export',
        export_uuid: 'evil-1',
        xlsx_url: 'https://evil.com/steal.xlsx',
        csv_url: 'javascript:alert(1)',
      });
      expect(dropped).toBeNull();

      // Partial: one malicious URL is stripped while valid sibling URL survives
      const partial = normalizeFileExport({
        type: 'file_export',
        export_uuid: 'mix-1',
        xlsx_url: 'https://evil.com/steal.xlsx',
        csv_url: '/api/ai/exports/mix-1/download?format=csv',
        formats: ['xlsx', 'csv'],
      });
      expect(partial.xlsx_url).toBe('');
      expect(partial.csv_url).toBe('/api/ai/exports/mix-1/download?format=csv');
      expect(partial.formats).toEqual(['csv']);

      const list = normalizeUiComponentsList([
        { type: 'file_export', export_uuid: 'bad', xlsx_url: 'javascript:void(0)', csv_url: 'https://evil.com/a.csv' },
        { type: 'file_export', uuid: 'good-99', title: 'Valid Export', row_count: 5 },
      ]);
      expect(list).toHaveLength(1);
      expect(list[0].export_uuid).toBe('good-99');
    });
  });

  /* ── 3. aiChat SSE Streaming, answer_reset, tool_start & done ─────── */
  describe('aiChat streaming sanitization & authoritative done replacement', () => {
    function mockSseResponse(frames) {
      vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
        ok: true,
        body: new ReadableStream({
          start(controller) {
            const enc = new TextEncoder();
            for (const frame of frames) {
              controller.enqueue(enc.encode(frame));
            }
            controller.close();
          },
        }),
      });
    }

    it('clears pre-tool prose on answer_reset and tool_start, strips split streaming tool_call XML, and authoritatively replaces content + ui_components on done', async () => {
      const store = useAiChat();
      vi.spyOn(axios, 'get').mockResolvedValue({ data: { conversations: [] } });

      const exportBlock = {
        type: 'file_export',
        export_uuid: 'exp-nov-2026',
        title: 'Charges — 2026-11',
        subtitle: '307 records ready for download',
        filename_base: 'charges_2026_11',
        row_count: 307,
        truncated: false,
        columns: ['charge_id', 'date', 'supplier_name', 'category_name', 'amount_ht'],
        formats: ['xlsx', 'csv'],
        xlsx_url: '/api/ai/exports/exp-nov-2026/download?format=xlsx',
        csv_url: '/api/ai/exports/exp-nov-2026/download?format=csv',
        xlsx_size_bytes: 42180,
        csv_size_bytes: 28410,
        expires_at: '2026-12-26T11:55:00Z',
      };

      mockSseResponse([
        'event: meta\ndata: {"conversation_id":64,"user_message_id":258,"assistant_message_id":259}\n\n',
        // Round 1 intermediate narration before tool_start (no answer_reset sent -> tool_start clears it)
        'event: answer_delta\ndata: {"delta":"Let me pull the November 2026 charges..."}\n\n',
        'event: tool_start\ndata: {"tool_call_id":"tc-1","tool_name":"query_erp_database","round_number":1}\n\n',
        'event: tool_result\ndata: {"tool_call_id":"tc-1","tool_name":"query_erp_database","status":"success","row_count":307}\n\n',
        // Round 2 narration cleared explicitly by answer_reset
        'event: answer_delta\ndata: {"delta":"Let me build your spreadsheet..."}\n\n',
        'event: answer_reset\ndata: {}\n\n',
        // Preliminary UI block before done
        'event: ui\ndata: {"ui_components":[{"type":"kpi_cards","cards":[{"label":"Rows","value":307}]}]}\n\n',
        // Streamed final answer with a split leaked <tool_call> tag across two deltas
        'event: answer_delta\ndata: {"delta":"Your November 2026 charges export is ready. <tool"}\n\n',
        'event: answer_delta\ndata: {"delta":"_call><function=query_erp_database><parameter=table>charges</parameter></function></tool_call>"}\n\n',
        // Authoritative done payload replaces both content and ui_components (even though both are already non-empty!)
        `event: done\ndata: ${JSON.stringify({
          aborted: false,
          message: {
            id: 259,
            conversation_id: 64,
            role: 'assistant',
            content: 'Here is your November 2026 charges export (307 records).<tool_call><function=ignored></function></tool_call>',
            ui_components: [
              { type: 'kpi_cards', cards: [{ label: 'Records', value: 307 }] },
              exportBlock,
            ],
          },
        })}\n\n`,
      ]);

      await store.sendMessage({ text: 'Export November 2026 charges as Excel or CSV' });

      const assistantMsg = store.messages[store.messages.length - 1];
      expect(assistantMsg.content).toBe('Here is your November 2026 charges export (307 records).');
      expect(assistantMsg.content).not.toContain('Let me pull');
      expect(assistantMsg.content).not.toContain('Let me build');
      expect(assistantMsg.content).not.toContain('<tool_call');
      expect(assistantMsg.content).not.toContain('_call>');
      expect(assistantMsg.ui_components).toHaveLength(2);
      expect(assistantMsg.ui_components[1].type).toBe('file_export');
      expect(assistantMsg.ui_components[1].export_uuid).toBe('exp-nov-2026');
    });

    it('sanitizes persisted messages with leaked <tool_call> XML when loading historical conversations', async () => {
      const store = useAiChat();
      vi.spyOn(axios, 'get').mockResolvedValueOnce({
        data: {
          conversation: { id: 64, thinking_mode: 'xhigh' },
          messages: [
            {
              id: 259,
              conversation_id: 64,
              role: 'assistant',
              content:
                'I have all 307 records.\n<tool_call>\n<function=query_erp_database>\n<parameter=table>charges</parameter>\n</function>\n</tool_call>',
            },
          ],
        },
      });

      await store.selectConversation(64);
      expect(store.messages).toHaveLength(1);
      expect(store.messages[0].content).toBe('I have all 307 records.');
      expect(store.messages[0].content).not.toContain('<tool_call');
      expect(store.messages[0].content).not.toContain('query_erp_database');
    });

    it('resets content on tool_start even when done payload omits server message', async () => {
      const store = useAiChat();
      vi.spyOn(axios, 'get').mockResolvedValue({ data: { conversations: [] } });

      mockSseResponse([
        'event: meta\ndata: {"conversation_id":70,"user_message_id":301,"assistant_message_id":302}\n\n',
        'event: answer_delta\ndata: {"delta":"Let me fetch the data first..."}\n\n',
        'event: tool_start\ndata: {"tool_call_id":"tc-99","tool_name":"query_erp_database"}\n\n',
        'event: tool_result\ndata: {"tool_call_id":"tc-99","tool_name":"query_erp_database","status":"success"}\n\n',
        'event: answer_delta\ndata: {"delta":"Final clean answer with x < 100."}\n\n',
        'event: done\ndata: {"aborted":false}\n\n',
      ]);

      await store.sendMessage({ text: 'Show charges' });
      const assistantMsg = store.messages[store.messages.length - 1];
      expect(assistantMsg.content).toBe('Final clean answer with x < 100.');
    });
  });

  /* ── 4. downloadAiExport Blob Download & Rule 5 Summary Snackbar ──── */
  describe('aiChat downloadAiExport', () => {
    const sampleExport = {
      type: 'file_export',
      export_uuid: 'exp-uuid-777',
      title: 'Charges — 2026-11',
      filename_base: 'charges_2026_11',
      row_count: 307,
      xlsx_url: '/api/ai/exports/exp-uuid-777/download?format=xlsx',
      csv_url: '/api/ai/exports/exp-uuid-777/download?format=csv',
    };

    it('downloads Excel Blob with RFC 5987 filename parsing and triggers Rule 5 Summary Snackbar', async () => {
      const store = useAiChat();
      const createdAnchor = {
        href: '',
        download: '',
        click: vi.fn(),
      };
      const origDoc = globalThis.document;
      const origCreateObjUrl = URL.createObjectURL;
      const origRevokeObjUrl = URL.revokeObjectURL;

      globalThis.document = {
        createElement: vi.fn(() => createdAnchor),
        body: {
          appendChild: vi.fn(),
          removeChild: vi.fn(),
        },
      };
      URL.createObjectURL = vi.fn(() => 'blob:mock-export-xlsx');
      URL.revokeObjectURL = vi.fn();

      try {
        let inFlightDuringRequest = false;
        const getSpy = vi.spyOn(axios, 'get').mockImplementationOnce(async () => {
          inFlightDuringRequest = Boolean(store.exportingDownloads['exp-uuid-777:xlsx']);
          return {
            status: 200,
            data: new Blob(['PK-mock-xlsx'], {
              type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            }),
            headers: {
              'content-type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
              'content-disposition': "attachment; filename=\"fallback.xlsx\"; filename*=UTF-8''charges_2026_11_novembre.xlsx",
            },
          };
        });

        const result = await store.downloadAiExport(sampleExport, 'xlsx');

        expect(inFlightDuringRequest).toBe(true);
        expect(store.exportingDownloads['exp-uuid-777:xlsx']).toBeUndefined();
        expect(getSpy).toHaveBeenCalledWith('/api/ai/exports/exp-uuid-777/download?format=xlsx', {
          responseType: 'blob',
        });
        expect(result).toEqual({
          ok: true,
          filename: 'charges_2026_11_novembre.xlsx',
          format: 'xlsx',
          row_count: 307,
        });
        expect(createdAnchor.download).toBe('charges_2026_11_novembre.xlsx');
        expect(createdAnchor.click).toHaveBeenCalledTimes(1);

        // Rule 5 Summary Snackbar assertions
        expect(store.summarySnackbar.show).toBe(true);
        expect(store.summarySnackbar.color).toBe('success');
        expect(store.summarySnackbar.progressColor).toBe('#42A5F5');
        expect(store.summarySnackbar.subtitle).toBe('Charges — 2026-11');
        expect(store.summarySnackbar.details.some((d) => d.value === 'charges_2026_11_novembre.xlsx')).toBe(true);
        expect(store.summarySnackbar.details.some((d) => String(d.value).includes('307'))).toBe(true);
      } finally {
        globalThis.document = origDoc;
        URL.createObjectURL = origCreateObjUrl;
        URL.revokeObjectURL = origRevokeObjUrl;
      }
    });

    it('decodes Blob JSON error payload on 403 RBAC denial and triggers warning Summary Snackbar', async () => {
      const store = useAiChat();
      const errBlob = new Blob(
        [JSON.stringify({ message: 'You no longer have permission to export charges.' })],
        { type: 'application/json' }
      );
      vi.spyOn(axios, 'get').mockRejectedValueOnce({
        response: { status: 403, data: errBlob },
      });

      const result = await store.downloadAiExport(sampleExport, 'csv');

      expect(result.ok).toBe(false);
      expect(result.status).toBe(403);
      expect(result.message).toBe('You no longer have permission to export charges.');
      expect(store.summarySnackbar.show).toBe(true);
      expect(store.summarySnackbar.color).toBe('warning');
      expect(store.summarySnackbar.progressColor).toBe('#42A5F5');
      expect(store.summarySnackbar.icon).toBe('mdi-shield-lock-outline');
      expect(store.summarySnackbar.subtitle).toBe('You no longer have permission to export charges.');
      expect(store.exportingDownloads['exp-uuid-777:csv']).toBeUndefined();
    });

    it('decodes Blob JSON error payload on 410 expired export and triggers expired Summary Snackbar', async () => {
      const store = useAiChat();
      const errBlob = new Blob(
        [JSON.stringify({ message: 'This export link has expired. Please run the query again.' })],
        { type: 'application/json' }
      );
      vi.spyOn(axios, 'get').mockRejectedValueOnce({
        response: { status: 410, data: errBlob },
      });

      const result = await store.downloadAiExport(sampleExport, 'xlsx');

      expect(result.ok).toBe(false);
      expect(result.status).toBe(410);
      expect(result.message).toBe('This export link has expired. Please run the query again.');
      expect(store.summarySnackbar.show).toBe(true);
      expect(store.summarySnackbar.color).toBe('warning');
      expect(store.summarySnackbar.progressColor).toBe('#42A5F5');
      expect(store.summarySnackbar.icon).toBe('mdi-clock-alert-outline');
      expect(store.summarySnackbar.title).toBe('Export Link Expired');
      expect(store.summarySnackbar.subtitle).toBe('This export link has expired. Please run the query again.');
    });

    it('handles HTTP 200 JSON error body masquerading as Blob and clears in-flight state', async () => {
      const store = useAiChat();
      const jsonBlob = new Blob(
        [JSON.stringify({ message: 'Export file is no longer available on disk.' })],
        { type: 'application/json' }
      );
      vi.spyOn(axios, 'get').mockResolvedValueOnce({
        status: 200,
        data: jsonBlob,
        headers: { 'content-type': 'application/json' },
      });

      const result = await store.downloadAiExport(sampleExport, 'csv');

      expect(result.ok).toBe(false);
      expect(result.message).toBe('Export file is no longer available on disk.');
      expect(store.summarySnackbar.show).toBe(true);
      expect(store.summarySnackbar.color).toBe('error');
      expect(store.summarySnackbar.progressColor).toBe('#42A5F5');
      expect(store.exportingDownloads['exp-uuid-777:csv']).toBeUndefined();
    });

    it('blocks unsafe external export URLs without issuing an HTTP request and triggers error Snackbar', async () => {
      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get');

      const result = await store.downloadAiExport(
        {
          export_uuid: 'bad-1',
          xlsx_url: 'https://evil.example.com/steal.xlsx',
        },
        'xlsx'
      );

      expect(getSpy).not.toHaveBeenCalled();
      expect(result.ok).toBe(false);
      expect(result.status).toBe(400);
      expect(store.summarySnackbar.show).toBe(true);
      expect(store.summarySnackbar.color).toBe('error');
      expect(store.summarySnackbar.progressColor).toBe('#42A5F5');
    });
  });
});
