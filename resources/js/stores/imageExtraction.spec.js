import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const { authMock, showNotificationSpy } = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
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
  if (typeof globalThis.Notification === 'undefined') {
    globalThis.Notification = function Notification() {};
  }
  globalThis.Notification.permission = 'granted';

  const notifSpy = vi.fn().mockResolvedValue(undefined);
  if (typeof globalThis.navigator === 'undefined') {
    globalThis.navigator = {};
  }
  globalThis.navigator.serviceWorker = {
    ready: Promise.resolve({ showNotification: notifSpy }),
  };

  return {
    authMock: {
      user: null,
      token: 'test-token',
      isSuperAdmin: false,
      canSelectAIModel: false,
      canViewAIThinking: false,
      canViewAISql: false,
      canExecuteAiMutations: false,
      hasPermission: vi.fn(() => false),
    },
    showNotificationSpy: notifSpy,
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

import mitt from '@/plugins/mitt.js';
import { useAiChat } from '@/stores/aiChat.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';
import { useNotificationCenter } from '@/stores/NotificationCenter.js';
import { useWebPush } from '@/stores/WebPush.js';

describe('AI Image Analysis & Extraction-to-Save + Permission-Scoped WS/Notifications', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    showNotificationSpy.mockClear();
    globalThis.Notification.permission = 'granted';
    authMock.user = {
      id: 10,
      name: 'Operator A',
      is_active: true,
      role: {
        name: 'Operator',
        permissions: [
          'ai_prompt.view',
          'ai.chat.view',
          'charges.view',
          'charges.create',
          'shippings.view',
          'shippings.create',
          'supplier_invoices.settlement',
          'client_invoices.settlement',
        ],
      },
    };
    authMock.isSuperAdmin = false;
    authMock.canAccessAiChat = true;
    authMock.hasPermission = vi.fn((perm) =>
      authMock.isSuperAdmin || authMock.user.role.permissions.includes(perm)
    );
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('hydrates image_extraction SSE events and persisted conversation messages on reload', async () => {
    const aiChat = useAiChat();
    vi.spyOn(axios, 'get').mockResolvedValue({ data: { conversations: [] } });

    const draftPayload = {
      kind: 'image_extraction_draft',
      draft_uuid: 'draft-sse-1',
      status: 'draft',
      module: 'charges',
      model: 'Charge',
      accent_color: '#42A5F5',
      hero_gradient: 'linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%)',
      route_name: 'list_charge',
      confidence: 0.92,
      summary: 'Extracted reception slip',
      warnings: [],
      can_save: true,
      attachment_uuids: ['img-uuid-1'],
      attachments: [{ uuid: 'img-uuid-1', original_name: 'slip.jpg', preview_url: '/api/ai/attachments/img-uuid-1/preview' }],
      form_data: { date: '2026-12-24', charge_category_id: 2, details: [{ detail_charge_category_id: 5, weight: 1200 }] },
      saved_records: [],
    };

    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
      ok: true,
      body: new ReadableStream({
        start(controller) {
          const enc = new TextEncoder();
          controller.enqueue(
            enc.encode(
              'event: meta\n' +
              'data: {"conversation_id":7,"user_message_id":101,"assistant_message_id":102}\n\n' +
              'event: image_extraction\n' +
              'data: ' + JSON.stringify({ draft: draftPayload }) + '\n\n' +
              'event: done\n' +
              'data: {"aborted":false}\n\n'
            )
          );
          controller.close();
        },
      }),
    });

    await aiChat.sendMessage({ text: 'Extract this charge slip' });
    const assistantMsg = aiChat.messages[aiChat.messages.length - 1];
    expect(assistantMsg.action_payload?.kind).toBe('image_extraction_draft');
    expect(assistantMsg.action_payload?.draft_uuid).toBe('draft-sse-1');
    expect(assistantMsg.action_payload?.module).toBe('charges');

    // Conversation reload hydration preserves persisted saved draft
    const savedPayload = {
      ...draftPayload,
      status: 'saved',
      saved_records: [{ id: 55, label: 'CHG-55' }],
    };
    vi.spyOn(axios, 'get').mockResolvedValueOnce({
      data: {
        conversation: { id: 7, thinking_mode: 'medium' },
        messages: [
          {
            id: 102,
            conversation_id: 7,
            role: 'assistant',
            content: 'Extracted slip ready.',
            action_payload: savedPayload,
          },
        ],
      },
    });

    await aiChat.selectConversation(7);
    expect(aiChat.messages).toHaveLength(1);
    expect(aiChat.messages[0].action_payload?.kind).toBe('image_extraction_draft');
    expect(aiChat.messages[0].action_payload?.status).toBe('saved');
    expect(aiChat.messages[0].action_payload?.saved_records).toEqual([{ id: 55, label: 'CHG-55' }]);
  });

  it('analyzes image, fetches module options, saves shipping draft with #4643a0 Rule 5 snackbar and mitt WS sync', async () => {
    const aiChat = useAiChat();
    const emitted = [];
    const listener = (ev) => emitted.push(ev);
    mitt.on('model-changed', listener);

    const draft = {
      kind: 'image_extraction_draft',
      draft_uuid: 'draft-ship-9',
      status: 'draft',
      module: 'shippings',
      model: 'Shipping',
      accent_color: '#4643a0',
      route_name: 'list_shipping',
      confidence: 0.88,
      summary: 'Delivery note for Client Atlantic',
      can_save: true,
      attachment_uuids: ['att-ship-1'],
      form_data: {
        date: '2026-12-24',
        shipping_category_id: 1,
        client_id: 4,
        details: [{ detail_shipping_category_id: 3, stockable_type: 'FishType', stockable_id: 7, warehouse_id: 2, selected_balance_id: 18, weight: 500 }],
      },
    };

    aiChat.messages.push({
      id: 205,
      localId: 'msg-205',
      role: 'assistant',
      action_payload: draft,
    });

    const getSpy = vi.spyOn(axios, 'get')
      .mockResolvedValueOnce({
        data: { ok: true, module: 'shippings', options: { clients: [{ id: 4, name: 'Client Atlantic' }] } },
      })
      .mockResolvedValueOnce({
        data: {
          ok: true,
          modules: [
            { module_key: 'charges', can_save: true, can_view: true },
            { module_key: 'shippings', can_save: true, can_view: true },
          ],
        },
      });
    const opts = await aiChat.fetchImageExtractionOptions('shippings');
    expect(getSpy).toHaveBeenCalledWith('/api/ai/image-extract/options/shippings');
    expect(opts.clients).toHaveLength(1);

    const mods = await aiChat.fetchImageExtractionModules();
    expect(getSpy).toHaveBeenCalledWith('/api/ai/image-extract/modules');
    expect(mods).toHaveLength(2);
    expect(aiChat.imageExtractionModules).toHaveLength(2);

    const postSpy = vi.spyOn(axios, 'post')
      .mockResolvedValueOnce({
        data: {
          ok: true,
          draft,
          options: { clients: [{ id: 4, name: 'Client Atlantic' }] },
        },
      })
      .mockResolvedValueOnce({
        data: {
          ok: true,
          module: 'shippings',
          model: 'Shipping',
          accent_color: '#4643a0',
          route_name: 'list_shipping',
          created_count: 1,
          primary_record_id: 310,
          saved_records: [{ id: 310, label: 'SHIP-310', record_data: { id: 310, date: '2026-12-24' } }],
          action_payload: {
            ...draft,
            status: 'saved',
            saved_records: [{ id: 310, label: 'SHIP-310' }],
          },
          snackbar: {
            title: 'Shipping Saved',
            subtitle: 'SHIP-310',
            icon: 'mdi-truck-fast-outline',
            color: '#4643a0',
            actor_name: 'Operator A',
            details: [{ label: 'Weight', value: '500 Kg', icon: 'mdi-weight-kilogram' }],
          },
        },
      });

    const analyzeRes = await aiChat.analyzeImageForForm({
      attachmentUuids: ['att-ship-1'],
      targetModule: 'shippings',
      aiMessageId: 205,
    });
    expect(analyzeRes.ok).toBe(true);
    expect(aiChat.activeImageExtractionDraft?.draft_uuid).toBe('draft-ship-9');

    const saveRes = await aiChat.saveImageExtractionForm({
      draftUuid: 'draft-ship-9',
      aiMessageId: 205,
      module: 'shippings',
      attachmentUuids: ['att-ship-1'],
      formData: draft.form_data,
    });
    expect(postSpy).toHaveBeenCalledTimes(2);
    expect(saveRes.ok).toBe(true);
    expect(aiChat.messages[0].action_payload.status).toBe('saved');
    expect(aiChat.summarySnackbar.show).toBe(true);
    expect(aiChat.summarySnackbar.color).toBe('#4643a0');
    expect(aiChat.summarySnackbar.progressColor).toBe('#4643a0');
    expect(aiChat.summarySnackbar.realtime).toBe(true);

    // Local Pinia/mitt sync emits both Shipping created and companion WarehouseBalance refresh
    expect(emitted.some((e) => e.model === 'Shipping' && e.action === 'created' && e.record_id === 310 && e._local === true)).toBe(true);
    expect(emitted.some((e) => e.model === 'WarehouseBalance' && e.action === 'updated' && e._local === true)).toBe(true);

    aiChat.closeSummarySnackbar();
    mitt.off('model-changed', listener);
  });

  it('emits positional affected_dates and workforce_ids on multi-row fortnight save', async () => {
    const aiChat = useAiChat();
    const emitted = [];
    const listener = (ev) => emitted.push(ev);
    mitt.on('model-changed', listener);

    vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: {
        ok: true,
        module: 'fortnight',
        model: 'FortnightActivity',
        accent_color: '#42A5F5',
        route_name: 'fortnight_management',
        created_count: 2,
        saved_records: [
          { id: 901, label: 'Worker 1', record_data: { id: 901, date: '2026-12-20', workforce_id: 11 } },
          { id: 902, label: 'Worker 2', record_data: { id: 902, date: '2026-12-21', workforce_id: 12 } },
        ],
        snackbar: { title: 'Fortnight Saved', color: '#42A5F5' },
      },
    });

    const res = await aiChat.saveImageExtractionForm({
      draftUuid: 'draft-fn-1',
      module: 'fortnight',
      formData: {
        rows: [
          { workforce_id: 11, date: '2026-12-20', price: 150, assignment_type: 'section', section_id: 1 },
          { workforce_id: 12, date: '2026-12-21', price: 150, assignment_type: 'section', section_id: 1 },
        ],
      },
    });

    expect(res.ok).toBe(true);
    const fnEv = emitted.find((e) => e.model === 'FortnightActivity' && e.action === 'created');
    expect(fnEv).toBeTruthy();
    expect(fnEv.record_data.is_bulk_summary).toBe(true);
    expect(fnEv.record_data.affected_dates).toEqual(['2026-12-20', '2026-12-21']);
    expect(fnEv.record_data.workforce_ids).toEqual([11, 12]);

    aiChat.closeSummarySnackbar();
    mitt.off('model-changed', listener);
  });

  it('strictly gates OnlineUsers single-record snackbar on permission and uses exact CLAUDE.md module hex colors', () => {
    const online = useOnlineUsers();
    const nc = useNotificationCenter();

    // Unauthorized user (lacks supplier_invoices.settlement) MUST NOT get toast or notification
    authMock.user = {
      id: 20,
      name: 'Charges Only User',
      role: { name: 'ChargesOp', permissions: ['charges.view'] },
    };
    authMock.isSuperAdmin = false;

    online.handleModelChange({
      model: 'SupplierPayment',
      action: 'created',
      record_id: 401,
      actor_id: 99,
      user_name: 'Accountant',
      permission_key: 'supplier_invoices.settlement',
      record_data: { id: 401, amount: 15000, date: '2026-12-24' },
      timestamp: '2026-12-24T12:00:00Z',
    });

    expect(online.snackbar.show).toBe(false);
    expect(nc.notifications).toHaveLength(0);
    expect(showNotificationSpy).not.toHaveBeenCalled();

    // Authorized user (has supplier_invoices.settlement) DOES receive #E65100 snackbar & notification
    authMock.user = {
      id: 21,
      name: 'Settlement Accountant',
      role: { name: 'Accounting', permissions: ['supplier_invoices.settlement', 'client_invoices.settlement'] },
    };

    online.handleModelChange({
      model: 'SupplierPayment',
      action: 'created',
      record_id: 402,
      actor_id: 99,
      user_name: 'Accountant',
      permission_key: 'supplier_invoices.settlement',
      record_data: { id: 402, amount: 15000, date: '2026-12-24' },
      timestamp: '2026-12-24T12:01:00Z',
    });

    expect(online.snackbar.show).toBe(true);
    expect(online.snackbar.color).toBe('#E65100');
    expect(nc.notifications).toHaveLength(1);
    expect(nc.notifications[0].type).toBe('SupplierPayment');

    // Authorized user receives #00838F snackbar for ClientPayment
    online.handleModelChange({
      model: 'ClientPayment',
      action: 'created',
      record_id: 501,
      actor_id: 99,
      user_name: 'Accountant',
      permission_key: 'client_invoices.settlement',
      record_data: { id: 501, amount: 22500, date: '2026-12-24' },
      timestamp: '2026-12-24T12:02:00Z',
    });

    expect(online.snackbar.show).toBe(true);
    expect(online.snackbar.color).toBe('#00838F');
  });

  it('routes, colors, and pushes SupplierPayment, ClientPayment, and FortnightActivity accurately in NotificationCenter & WebPush', async () => {
    const nc = useNotificationCenter();
    const webPush = useWebPush();
    webPush.permission = 'granted';

    // NotificationCenter mappings
    expect(nc.getColorForModule('SupplierPayment')).toBe('#E65100');
    expect(nc.getColorForModule('ClientPayment')).toBe('#00838F');
    expect(nc.getColorForModule('FortnightActivity')).toBe('#42A5F5');
    expect(nc.getIconForModule('SupplierPayment')).toBe('mdi-cash-minus');
    expect(nc.getIconForModule('ClientPayment')).toBe('mdi-cash-plus');
    expect(nc.getI18nKeyForModule('SupplierPayment')).toBe('notification_supplier_payment');
    expect(nc.getI18nKeyForModule('ClientPayment')).toBe('notification_client_payment');

    expect(nc.getRouteForNotification({ type: 'SupplierPayment', record_id: 12, data: {} })).toEqual({ name: 'supplier_settlement' });
    expect(nc.getRouteForNotification({ type: 'ClientPayment', record_id: 19, data: {} })).toEqual({ name: 'client_settlement' });
    expect(nc.getRouteForNotification({ type: 'SupplierPayment', record_id: 0, data: { is_bulk_summary: true } })).toEqual({ name: 'supplier_settlement' });
    expect(nc.getRouteForNotification({ type: 'ClientPayment', record_id: 0, data: { is_bulk_summary: true } })).toEqual({ name: 'client_settlement' });
    expect(nc.getRouteForNotification({ type: 'FortnightActivity', record_id: 0, data: { is_bulk_summary: true } })).toEqual({ name: 'fortnight_management' });

    // WebPush URL & amount formatting for SupplierPayment & ClientPayment
    webPush.notifyModelChange({
      model: 'SupplierPayment',
      action: 'created',
      record_id: 601,
      actor_id: 99,
      user_name: 'Accountant',
      permission_key: 'supplier_invoices.settlement',
      record_data: { amount: 8400, reference: 'CHQ-88', supplier: { name: 'Atlas Fish' } },
    });
    await Promise.resolve();
    await Promise.resolve();

    expect(showNotificationSpy).toHaveBeenCalledTimes(1);
    expect(showNotificationSpy.mock.calls[0][1].data.url).toBe('/supplier_invoice/supplier_settlement');
    expect(showNotificationSpy.mock.calls[0][1].body).toContain('8400.00 MAD');

    showNotificationSpy.mockClear();
    webPush.notifyModelChange({
      model: 'ClientPayment',
      action: 'created',
      record_id: 602,
      actor_id: 99,
      user_name: 'Accountant',
      permission_key: 'client_invoices.settlement',
      record_data: { amount: 12300, reference: 'VIR-42', client: { name: 'Ocean Trade' } },
    });
    await Promise.resolve();
    await Promise.resolve();

    expect(showNotificationSpy).toHaveBeenCalledTimes(1);
    expect(showNotificationSpy.mock.calls[0][1].data.url).toBe('/client_invoice/client_settlement');
    expect(showNotificationSpy.mock.calls[0][1].body).toContain('12300.00 MAD');
  });

  it('always forwards draft_uuid (including explicit empty string when missing), blocks concurrent double-submit, syncs 409 action_payload, and preserves draft_uuid across module switches', async () => {
    const aiChat = useAiChat();

    // 1. Always forwards draft_uuid explicitly (even when missing -> '') so backend enforces 422
    aiChat.activeImageExtractionDraft = {
      kind: 'image_extraction_draft',
      status: 'draft',
      module: 'charges',
      form_data: { date: '2026-12-24' },
    };

    const postSpy = vi.spyOn(axios, 'post').mockRejectedValueOnce({
      response: {
        status: 422,
        data: {
          ok: false,
          message: 'The draft uuid field is required.',
          errors: { draft_uuid: ['The draft uuid field is required.'] },
        },
      },
    });

    const missingUuidRes = await aiChat.saveImageExtractionForm({
      module: 'charges',
      formData: { date: '2026-12-24' },
    });

    expect(postSpy).toHaveBeenCalledTimes(1);
    const [, sentPayload] = postSpy.mock.calls[0];
    expect(Object.prototype.hasOwnProperty.call(sentPayload, 'draft_uuid')).toBe(true);
    expect(sentPayload.draft_uuid).toBe('');
    expect(missingUuidRes.ok).toBe(false);
    expect(missingUuidRes.status).toBe(422);
    expect(aiChat.imageExtractionLastStatus).toBe(422);
    aiChat.closeSummarySnackbar();

    // 2. switchImageExtractionModule() preserves activeImageExtractionDraft.draft_uuid
    aiChat.activeImageExtractionDraft = {
      kind: 'image_extraction_draft',
      draft_uuid: 'draft-keep-uuid-77',
      status: 'draft',
      module: 'charges',
      form_data: { date: '2026-12-24' },
    };
    vi.spyOn(axios, 'get').mockResolvedValueOnce({
      data: { ok: true, module: 'shippings', options: { clients: [{ id: 1, name: 'Client A' }] } },
    });

    await aiChat.switchImageExtractionModule('shippings');
    expect(aiChat.activeImageExtractionDraft?.draft_uuid).toBe('draft-keep-uuid-77');
    expect(aiChat.imageExtractionOptions.shippings?.clients).toHaveLength(1);

    // 3. Double-submit in-flight guard blocks concurrent second POST and returns { ok: false, in_flight: true }
    let resolveInFlight;
    const pendingPromise = new Promise((resolve) => {
      resolveInFlight = resolve;
    });
    postSpy.mockReset();
    postSpy.mockReturnValueOnce(pendingPromise);

    const firstCall = aiChat.saveImageExtractionForm({
      draftUuid: 'draft-keep-uuid-77',
      module: 'charges',
      formData: { date: '2026-12-24' },
    });
    expect(aiChat.imageExtractionSaving).toBe(true);

    const concurrentSecondCall = await aiChat.saveImageExtractionForm({
      draftUuid: 'draft-keep-uuid-77',
      module: 'charges',
      formData: { date: '2026-12-24' },
    });
    expect(concurrentSecondCall.ok).toBe(false);
    expect(concurrentSecondCall.in_flight).toBe(true);
    expect(postSpy).toHaveBeenCalledTimes(1);

    resolveInFlight({
      data: {
        ok: true,
        module: 'charges',
        model: 'Charge',
        created_count: 1,
        primary_record_id: 700,
        saved_records: [{ id: 700, label: 'Charge #700', record_data: { id: 700 } }],
        action_payload: {
          kind: 'image_extraction_draft',
          draft_uuid: 'draft-keep-uuid-77',
          status: 'saved',
          module: 'charges',
          saved_records: [{ id: 700, label: 'Charge #700' }],
        },
        snackbar: { title: 'Charges Saved', color: '#42A5F5' },
      },
    });
    const resolvedFirst = await firstCall;
    expect(resolvedFirst.ok).toBe(true);
    expect(aiChat.imageExtractionSaving).toBe(false);
    aiChat.closeSummarySnackbar();

    // 4. 409 conflict with action_payload syncs activeImageExtractionDraft & message state to 'saved'
    const conflictDraftUuid = 'draft-conflict-409';
    aiChat.messages = [{
      id: 888,
      localId: 'msg-888',
      role: 'assistant',
      action_payload: {
        kind: 'image_extraction_draft',
        draft_uuid: conflictDraftUuid,
        status: 'draft',
        module: 'charges',
      },
    }];
    aiChat.activeImageExtractionDraft = {
      kind: 'image_extraction_draft',
      draft_uuid: conflictDraftUuid,
      status: 'draft',
      module: 'charges',
    };
    aiChat.activeImageExtractionMessageId = 888;

    const syncedSavedPayload = {
      kind: 'image_extraction_draft',
      draft_uuid: conflictDraftUuid,
      status: 'saved',
      module: 'charges',
      saved_records: [{ id: 701, label: 'Charge #701' }],
    };

    postSpy.mockReset();
    postSpy.mockRejectedValueOnce({
      response: {
        status: 409,
        data: {
          ok: false,
          duplicate: true,
          message: 'This extracted form draft has already been saved.',
          action_payload: syncedSavedPayload,
        },
      },
    });

    const conflictRes = await aiChat.saveImageExtractionForm({
      draftUuid: conflictDraftUuid,
      aiMessageId: 888,
      module: 'charges',
      formData: { date: '2026-12-24' },
    });

    expect(conflictRes.ok).toBe(false);
    expect(conflictRes.status).toBe(409);
    expect(conflictRes.conflict).toBe(true);
    expect(aiChat.imageExtractionLastStatus).toBe(409);
    expect(aiChat.activeImageExtractionDraft?.status).toBe('saved');
    expect(aiChat.activeImageExtractionDraft?.saved_records).toEqual([{ id: 701, label: 'Charge #701' }]);
    expect(aiChat.messages[0].action_payload?.status).toBe('saved');
    expect(aiChat.messages[0].action_payload?.saved_records).toEqual([{ id: 701, label: 'Charge #701' }]);
    expect(aiChat.summarySnackbar.show).toBe(true);
    expect(aiChat.summarySnackbar.color).toBe('warning');
    aiChat.closeSummarySnackbar();
  });
});
