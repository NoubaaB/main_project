import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';

const { authMock, showNotificationSpy } = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }
  if (typeof globalThis.Notification === 'undefined') {
    globalThis.Notification = function Notification() {};
  }
  globalThis.Notification.permission = 'granted';

  const spy = vi.fn().mockResolvedValue(undefined);
  if (typeof globalThis.navigator === 'undefined') {
    globalThis.navigator = {};
  }
  globalThis.navigator.serviceWorker = {
    ready: Promise.resolve({ showNotification: spy }),
  };

  return {
    authMock: {
      user: null,
      isSuperAdmin: false,
      hasPermission: vi.fn(() => false),
    },
    showNotificationSpy: spy,
  };
});

vi.mock('./Auth', () => ({
  useAuth: () => authMock,
}));

vi.mock('./Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('@/router', () => ({
  default: { push: vi.fn(() => Promise.resolve()) },
}));

vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      t: (k) => k,
    },
  },
}));

import { useWebPush } from '@/stores/WebPush.js';

describe('Stage 8A WebPush lock-screen-safe & zero-bypass enforcement', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    showNotificationSpy.mockClear();
    globalThis.Notification.permission = 'granted';
    authMock.user = {
      id: 10,
      name: 'Owner',
      role: { name: 'Operator', permissions: ['charges.view'] },
    };
    authMock.isSuperAdmin = false;
    authMock.hasPermission = vi.fn((p) => authMock.isSuperAdmin || authMock.user.role.permissions.includes(p));
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('blocks non-owner and SuperAdmin without explicit charges.view on charge_reminder', async () => {
    const webPush = useWebPush();
    webPush.permission = 'granted';

    // Non-owner SuperAdmin must NOT trigger desktop notification
    authMock.user = {
      id: 1,
      name: 'Super Admin',
      role: { name: 'Super Admin', permissions: ['charges.view'] },
    };
    authMock.isSuperAdmin = true;
    webPush.notifyModelChange({
      model: 'charge_reminder',
      action: 'threshold_reached',
      record_id: 42,
      actor_id: 99,
      permission_key: 'charges.view',
      record_data: { target_user_id: 10, charge_id: 42, actual_value: 99000, threshold_value: 50000, charge_number: 'CHG-SECRET-42' },
    });
    await Promise.resolve();
    expect(showNotificationSpy).not.toHaveBeenCalled();

    // SuperAdmin owner WITHOUT explicit charges.view must NOT trigger desktop notification
    authMock.user = {
      id: 10,
      name: 'Super Admin',
      role: { name: 'Super Admin', permissions: ['ai_prompt.view'] },
    };
    webPush.notifyModelChange({
      model: 'ChargeReminder',
      action: 'threshold_reached',
      record_id: 42,
      actor_id: 10,
      permission_key: 'charges.view',
      record_data: { target_user_id: 10, charge_id: 42, actual_value: 99000, threshold_value: 50000 },
    });
    await Promise.resolve();
    expect(showNotificationSpy).not.toHaveBeenCalled();
  });

  it('emits strictly lock-screen-safe payload with no sensitive charge values for authorized owner', async () => {
    const webPush = useWebPush();
    webPush.permission = 'granted';

    // Non-alert CRUD action must not push
    webPush.notifyModelChange({
      model: 'ChargeReminder',
      action: 'cancelled',
      record_id: 42,
      actor_id: 10,
      permission_key: 'charges.view',
      record_data: { target_user_id: 10, charge_id: 42 },
    });
    await Promise.resolve();
    expect(showNotificationSpy).not.toHaveBeenCalled();

    // Authorized owner threshold_reached alert (even self-triggered actor_id === 10)
    webPush.notifyModelChange({
      model: 'charge_reminder',
      action: 'threshold_reached',
      record_id: 42,
      actor_id: 10,
      permission_key: 'charges.view',
      record_data: {
        target_user_id: 10,
        charge_id: 42,
        triggered_charge_id: 42,
        charge_number: 'REC-SECRET-999',
        supplier: 'Atlas Confidential Fish',
        actual_value: 75432.10,
        threshold_value: 50000,
      },
    });
    await Promise.resolve();
    await Promise.resolve();

    expect(showNotificationSpy).toHaveBeenCalledTimes(1);
    const [title, opts] = showNotificationSpy.mock.calls[0];
    expect(title).toBe('Jupiter ERP • Charge Reminder');
    expect(opts.body).toBe('A monitored charge threshold has been reached. Open Jupiter ERP to review.');
    expect(opts.body).not.toContain('REC-SECRET-999');
    expect(opts.body).not.toContain('75432');
    expect(opts.body).not.toContain('50000');
    expect(opts.body).not.toContain('Atlas');
    expect(opts.data.url).toBe('/charges/view_charge/42');

    // Global fallback when recordId/chargeId === 0 routes to reminders tab
    showNotificationSpy.mockClear();
    webPush.notifyModelChange({
      model: 'charge_reminder',
      action: 'threshold_reached',
      record_id: 0,
      actor_id: 10,
      permission_key: 'charges.view',
      record_data: { target_user_id: 10 },
    });
    await Promise.resolve();
    await Promise.resolve();
    expect(showNotificationSpy).toHaveBeenCalledTimes(1);
    expect(showNotificationSpy.mock.calls[0][1].data.url).toBe('/charges/list_charge?tab=reminders');
  });
});
