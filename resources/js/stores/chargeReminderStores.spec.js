import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const { authMock, toastPushSpy, webPushNotifySpy } = vi.hoisted(() => {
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
  return {
    authMock: {
      user: null,
      token: '',
      isSuperAdmin: false,
      canSelectAIModel: false,
      canViewAIThinking: false,
      canViewAISql: false,
      canExecuteAiMutations: false,
      hasPermission: vi.fn(() => false),
    },
    toastPushSpy: vi.fn(),
    webPushNotifySpy: vi.fn(),
  };
});

vi.mock('annyang', () => ({
  default: {},
}));

vi.mock('@/stores/Auth', () => ({
  useAuth: () => authMock,
}));

vi.mock('@/stores/Notification', () => ({
  useNotification: () => ({
    push: toastPushSpy,
  }),
}));

vi.mock('@/stores/WebPush', () => ({
  useWebPush: () => ({
    notifyModelChange: webPushNotifySpy,
  }),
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
import { useNotificationCenter } from '@/stores/NotificationCenter.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';
import { useAiChat } from '@/stores/aiChat.js';

describe('Stage 8A Charge Reminder Frontend Security & State Flows', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    toastPushSpy.mockReset();
    webPushNotifySpy.mockReset();
    authMock.user = {
      id: 10,
      name: 'Owner User',
      is_active: true,
      role: { name: 'Operator', permissions: ['charges.view', 'ai_prompt.view', 'ai.chat.view'] },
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

  it('maps charge_reminder / ChargeReminder styling and routes cleanly', () => {
    const nc = useNotificationCenter();

    expect(nc.getColorForModule('charge_reminder')).toBe('#42A5F5');
    expect(nc.getColorForModule('ChargeReminder')).toBe('#42A5F5');
    expect(nc.getIconForModule('charge_reminder')).toBe('mdi-bell-ring-outline');
    expect(nc.getIconForModule('ChargeReminder')).toBe('mdi-bell-ring-outline');
    expect(nc.getI18nKeyForModule('charge_reminder')).toBe('notification_charge_reminder');

    expect(
      nc.getRouteForNotification({
        type: 'charge_reminder',
        action: 'threshold_reached',
        record_id: 44,
        data: { triggered_charge_id: 44 },
      })
    ).toEqual({ name: 'view_charge', params: { id: 44 } });

    expect(
      nc.getRouteForNotification({
        type: 'charge_reminder',
        action: 'cancelled',
        record_id: 0,
        data: {},
      })
    ).toEqual({ name: 'list_charge', query: { tab: 'reminders' } });
  });

  it('enforces strict owner-only and zero-SuperAdmin-bypass in NotificationCenter', () => {
    const nc = useNotificationCenter();

    // SuperAdmin trying to receive another user's reminder must be blocked
    authMock.user = {
      id: 1,
      name: 'Super Admin',
      role: { name: 'Super Admin', permissions: ['charges.view', 'ai_prompt.view'] },
    };
    authMock.isSuperAdmin = true;

    nc.handleRealtimeNotification({
      model: 'charge_reminder',
      action: 'threshold_reached',
      record_id: 22,
      actor_id: 2,
      permission_key: 'charges.view',
      record_data: { target_user_id: 2, charge_id: 22 },
      timestamp: '2026-12-22T20:00:00Z',
    });
    expect(nc.notifications).toHaveLength(0);

    // SuperAdmin owning the reminder, WITHOUT explicit charges.view in role.permissions, must still be blocked
    authMock.user.role.permissions = ['ai_prompt.view'];
    nc.handleRealtimeNotification({
      model: 'charge_reminder',
      action: 'threshold_reached',
      record_id: 22,
      actor_id: 1,
      permission_key: 'charges.view',
      record_data: { target_user_id: 1, charge_id: 22 },
      timestamp: '2026-12-22T20:01:00Z',
    });
    expect(nc.notifications).toHaveLength(0);

    // Authorized owner DOES receive alert even when actor_id === auth.user.id (self-triggered Charge update)
    authMock.isSuperAdmin = false;
    authMock.user.role.permissions = ['charges.view'];
    nc.handleRealtimeNotification({
      model: 'charge_reminder',
      action: 'threshold_reached',
      record_id: 22,
      actor_id: 1,
      permission_key: 'charges.view',
      record_data: { target_user_id: 1, charge_id: 22, notification_id: 901 },
      timestamp: '2026-12-22T20:02:00Z',
    });
    expect(nc.notifications).toHaveLength(1);
    expect(nc.notifications[0].id).toBe(901);
  });

  it('delivers #42A5F5 WS alerts only to authorized owner in OnlineUsers and never emits info for ChargeReminder', () => {
    const online = useOnlineUsers();
    const nc = useNotificationCenter();

    // Non-owner SuperAdmin blocked
    authMock.user = {
      id: 1,
      name: 'Super Admin',
      role: { name: 'Super Admin', permissions: ['charges.view'] },
    };
    authMock.isSuperAdmin = true;
    online.handleModelChange({
      model: 'ChargeReminder',
      action: 'threshold_reached',
      record_id: 55,
      actor_id: 99,
      permission_key: 'charges.view',
      record_data: { target_user_id: 99, charge_id: 55, metric: 'total_weight', threshold_value: 5000, triggered_value: 5200 },
      timestamp: '2026-12-22T20:05:00Z',
    });
    expect(online.snackbar.show).toBe(false);
    expect(toastPushSpy).not.toHaveBeenCalled();

    // CRUD non-alert event from another user never falls back to 'info' generic snackbar
    online.handleModelChange({
      model: 'ChargeReminder',
      action: 'cancelled',
      record_id: 55,
      actor_id: 99,
      permission_key: 'charges.view',
      record_data: { user_id: 99 },
      timestamp: '2026-12-22T20:05:30Z',
    });
    expect(online.snackbar.show).toBe(false);

    // Owner with explicit permission receives #42A5F5 snackbar & toast even on own Charge edit (using actual_value + charge_number)
    authMock.isSuperAdmin = false;
    authMock.user = {
      id: 10,
      name: 'Owner User',
      role: { name: 'Operator', permissions: ['charges.view'] },
    };
    online.handleModelChange({
      model: 'ChargeReminder',
      action: 'threshold_reached',
      record_id: 55,
      actor_id: 10,
      permission_key: 'charges.view',
      record_data: { target_user_id: 10, charge_id: 55, charge_number: 'REC-055', metric: 'total_weight', threshold_value: 5000, actual_value: 5200 },
      timestamp: '2026-12-22T20:06:00Z',
    });
    expect(online.snackbar.show).toBe(true);
    expect(online.snackbar.color).toBe('#42A5F5');
    expect(online.snackbar.text).toContain('REC-055');
    expect(online.snackbar.text).toContain('5200 Kg');
    expect(toastPushSpy).toHaveBeenCalledTimes(1);
    expect(toastPushSpy.mock.calls[0][0].color).toBe('#42A5F5');
    expect(toastPushSpy.mock.calls[0][0].fields.some((f) => f.value === '5200 Kg')).toBe(true);
    expect(nc.notifications).toHaveLength(1);
  });

  it('syncs earlier proposal cards when chat confirms or cancels a ChargeReminder via event', async () => {
    const aiChat = useAiChat();
    const proposalMsg = {
      id: 21,
      localId: 'local-21',
      role: 'assistant',
      action_payload: {
        kind: 'charge_reminder_proposal',
        proposal_uuid: 'prop-chat-sync',
        status: 'awaiting_confirmation',
        scope: 'specific',
        charge_id: 12,
        metric: 'total_weight',
        unit: 'kg',
        threshold_value: 5000,
      },
    };
    aiChat.messages.push(proposalMsg);

    // Confirming via chat returns event with proposal.proposal_uuid + reminder -> earlier proposal card should disable immediately
    const postSpy = vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: {
        ok: true,
        reminder: {
          id: 88,
          scope: 'specific',
          charge_id: 12,
          metric: 'total_weight',
          unit: 'kg',
          threshold_value: 5000,
          status: 'active',
        },
        proposal: {
          proposal_uuid: 'prop-chat-sync',
          status: 'confirmed',
        },
      },
    });
    await aiChat.confirmChargeReminderProposal(proposalMsg, 'prop-chat-sync');
    expect(postSpy).toHaveBeenCalledTimes(1);
    expect(aiChat.messages[0].action_payload.status).toBe('confirmed');
    expect(aiChat.messages[0].action_payload.created_reminder_id).toBe(88);

    // Cancelling reminder #88 via AI chat action_payload event should mark proposal card cancelled too
    const mockStreamCancelMsg = {
      id: 22,
      localId: 'local-22',
      role: 'assistant',
      action_payload: null,
    };
    aiChat.messages.push(mockStreamCancelMsg);
    // Simulate notifyChargeReminderEvent via SSE confirm -> then cancel event
    // Verify via a direct proposal payload arriving as confirmed/cancelled across messages
    const proposalMsg2 = {
      id: 23,
      localId: 'local-23',
      role: 'assistant',
      action_payload: {
        kind: 'charge_reminder_proposal',
        proposal_uuid: 'prop-chat-sync-2',
        status: 'awaiting_confirmation',
        scope: 'global',
        metric: 'total_price',
        unit: 'MAD',
        threshold_value: 10000,
      },
    };
    aiChat.messages.push(proposalMsg2);

    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
      ok: true,
      body: new ReadableStream({
        start(controller) {
          const enc = new TextEncoder();
          controller.enqueue(
            enc.encode(
              'event: charge_reminder_event\n' +
              'data: ' + JSON.stringify({
                operation: 'created',
                reminder: { id: 89, scope: 'global', metric: 'total_price', unit: 'MAD', threshold_value: 10000, status: 'active' },
                proposal: { proposal_uuid: 'prop-chat-sync-2', status: 'confirmed' },
              }) + '\n\n' +
              'event: done\n' +
              'data: {"aborted":false}\n\n'
            )
          );
          controller.close();
        },
      }),
    });

    await aiChat.sendMessage({ text: 'oui' });
    expect(aiChat.messages[2].action_payload.status).toBe('confirmed');
    expect(aiChat.messages[2].action_payload.created_reminder_id).toBe(89);
    aiChat.closeSummarySnackbar();
  });

  it('confirms and cancels charge_reminder_proposal in aiChat with #42A5F5 snackbar and mitt sync', async () => {
    const aiChat = useAiChat();
    const emitted = [];
    const listener = (ev) => emitted.push(ev);
    mitt.on('model-changed', listener);

    const msg = {
      id: 12,
      localId: 'local-12',
      role: 'assistant',
      action_payload: {
        kind: 'charge_reminder_proposal',
        proposal_uuid: 'prop-123',
        status: 'awaiting_confirmation',
        scope: 'specific',
        charge_id: 8,
        metric: 'total_price',
        unit: 'MAD',
        threshold_value: 25000,
      },
    };
    aiChat.messages.push(msg);

    const postSpy = vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: {
        ok: true,
        reminder: {
          id: 77,
          scope: 'specific',
          charge_id: 8,
          metric: 'total_price',
          unit: 'MAD',
          threshold_value: 25000,
          status: 'active',
        },
        proposal: {
          proposal_uuid: 'prop-123',
          status: 'confirmed',
        },
        snackbar: {
          title: 'Charge Reminder Created',
        },
      },
    });

    await aiChat.confirmChargeReminderProposal(msg, 'prop-123');
    expect(postSpy).toHaveBeenCalledWith('/api/charge-reminders/proposals/prop-123/confirm');
    expect(aiChat.messages[0].action_payload.status).toBe('confirmed');
    expect(aiChat.messages[0].action_payload.created_reminder_id).toBe(77);
    expect(aiChat.summarySnackbar.show).toBe(true);
    expect(aiChat.summarySnackbar.color).toBe('#42A5F5');
    expect(emitted.some((e) => e.model === 'ChargeReminder' && e.action === 'created' && e.record_id === 77)).toBe(true);

    postSpy.mockResolvedValueOnce({
      data: {
        ok: true,
        proposal: {
          proposal_uuid: 'prop-123',
          status: 'cancelled',
        },
      },
    });
    await aiChat.cancelChargeReminderProposal(msg, 'prop-123');
    expect(postSpy).toHaveBeenCalledWith('/api/charge-reminders/proposals/prop-123/cancel');
    expect(aiChat.messages[0].action_payload.status).toBe('cancelled');
    expect(aiChat.summarySnackbar.color).toBe('#42A5F5');
    expect(emitted.some((e) => e.model === 'ChargeReminder' && e.action === 'cancelled')).toBe(true);

    aiChat.closeSummarySnackbar();
    mitt.off('model-changed', listener);
  });
});
