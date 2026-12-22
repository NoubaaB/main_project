import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const { echoPrivateSpy, echoJoinSpy, toastPushSpy, webPushNotifySpy } = vi.hoisted(() => {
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
    echoPrivateSpy: vi.fn(),
    echoJoinSpy: vi.fn(),
    toastPushSpy: vi.fn(),
    webPushNotifySpy: vi.fn(),
  };
});

vi.mock('@/stores/Notification', () => ({
  useNotification: () => ({ push: toastPushSpy }),
}));

vi.mock('@/stores/WebPush', () => ({
  useWebPush: () => ({ notifyModelChange: webPushNotifySpy }),
}));

vi.mock('@/echo.js', () => ({
  initSocket: vi.fn(),
  disconnectSocket: vi.fn(),
}));

vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      locale: { value: 'fr' },
      t: (key) => key,
    },
  },
}));

import mitt from '@/plugins/mitt.js';
import { useAuth, ACCOUNTING_FEC_PERMISSIONS } from '@/stores/Auth.js';
import {
  useAccountingFec,
  parseContentDispositionFilename,
  parseBlobErrorPayload,
} from '@/stores/AccountingFec.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';

describe('Stage 8B FEC Frontend Security, Blob Download & WS Gating', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    echoPrivateSpy.mockReset();
    echoJoinSpy.mockReset();
    toastPushSpy.mockReset();
    webPushNotifySpy.mockReset();

    const makeChannel = () => ({
      listen: vi.fn().mockReturnThis(),
      here: vi.fn().mockReturnThis(),
      joining: vi.fn().mockReturnThis(),
      leaving: vi.fn().mockReturnThis(),
      error: vi.fn().mockReturnThis(),
    });
    echoPrivateSpy.mockImplementation(() => makeChannel());
    echoJoinSpy.mockImplementation(() => makeChannel());
    globalThis.window.Echo = {
      private: echoPrivateSpy,
      join: echoJoinSpy,
      leave: vi.fn(),
    };
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('enforces ZERO Super Admin or wildcard bypass for all accounting.fec.* permissions in Auth store', () => {
    const auth = useAuth();

    // Super Admin with wildcard accounting.manage + accounting.chef but WITHOUT explicit accounting.fec.*
    auth.user = {
      id: 1,
      name: 'Super Admin',
      is_active: true,
      role: {
        name: 'Super Admin',
        is_super_admin: true,
        permissions: ['accounting.manage', 'accounting.chef', 'supplier_invoices.view'],
      },
    };

    for (const key of ACCOUNTING_FEC_PERMISSIONS) {
      expect(auth.hasPermission(key)).toBe(false);
    }
    expect(auth.canViewAccountingFec).toBe(false);
    expect(auth.canValidateAccountingFec).toBe(false);
    expect(auth.canBackfillAccountingFec).toBe(false);
    expect(auth.canManageAccountingFecMappings).toBe(false);
    expect(auth.canExportAccountingFec).toBe(false);
    // Non-FEC standard permissions still work for Super Admin
    expect(auth.hasPermission('supplier_invoices.view')).toBe(true);

    // Inactive user WITH explicit accounting.fec.* MUST still be blocked
    auth.user = {
      id: 2,
      name: 'Disabled Accountant',
      is_active: false,
      role: {
        name: 'Accountant',
        is_super_admin: false,
        permissions: [...ACCOUNTING_FEC_PERMISSIONS],
      },
    };
    expect(auth.hasPermission('accounting.fec.view')).toBe(false);
    expect(auth.hasPermission('accounting.fec.export')).toBe(false);

    // Active user with explicit subset gets ONLY granted FEC keys
    auth.user = {
      id: 3,
      name: 'Active Accountant',
      is_active: true,
      role: {
        name: 'Accountant',
        is_super_admin: false,
        permissions: ['accounting.fec.view', 'accounting.fec.export'],
      },
    };
    expect(auth.hasPermission('accounting.fec.view')).toBe(true);
    expect(auth.hasPermission('accounting.fec.export')).toBe(true);
    expect(auth.hasPermission('accounting.fec.validate')).toBe(false);
    expect(auth.hasPermission('accounting.fec.backfill')).toBe(false);
    expect(auth.hasPermission('accounting.fec.manage_mappings')).toBe(false);
    expect(auth.canViewAccountingFec).toBe(true);
    expect(auth.canExportAccountingFec).toBe(true);
    expect(auth.canValidateAccountingFec).toBe(false);
  });

  it('parses RFC 5987 filename*= and plain filename= Content-Disposition headers accurately', () => {
    expect(
      parseContentDispositionFilename(
        `attachment; filename="fallback.csv"; filename*=UTF-8''FEC-001921101000053-2026.csv`
      )
    ).toBe('FEC-001921101000053-2026.csv');

    expect(
      parseContentDispositionFilename(
        `attachment; filename*=UTF-8''PARTIAL-FEC-Soci%C3%A9t%C3%A9-2026.csv`
      )
    ).toBe('PARTIAL-FEC-Société-2026.csv');

    expect(
      parseContentDispositionFilename('attachment; filename="FEC-2026.csv"')
    ).toBe('FEC-2026.csv');

    expect(parseContentDispositionFilename('', 'FEC-2026.csv')).toBe('FEC-2026.csv');
  });

  it('parses 422/403 Blob JSON error payloads and handles FEC export download & blockers', async () => {
    const fec = useAccountingFec();

    // 1) 422 Blob JSON blocker response
    const blockerBody = JSON.stringify({
      ok: false,
      message: 'Export FEC bloqué : écritures brouillon présentes.',
      blockers: [
        { code: 'unvalidated_drafts', severity: 'error', message_fr: '3 écritures brouillon non validées.' },
      ],
    });
    const mockBlob = {
      text: vi.fn().mockResolvedValue(blockerBody),
    };
    const parsedErr = await parseBlobErrorPayload({
      response: { status: 422, data: mockBlob },
    });
    expect(parsedErr.status).toBe(422);
    expect(parsedErr.message).toContain('Export FEC bloqué');
    expect(parsedErr.blockers).toHaveLength(1);
    expect(parsedErr.blockers[0].code).toBe('unvalidated_drafts');

    // 2) Store exportFec on 422 Blob error returns structured blockers without throwing
    vi.spyOn(axios, 'get').mockRejectedValueOnce({
      response: { status: 422, data: mockBlob },
    });
    const failedRes = await fec.exportFec(2026, 'complete');
    expect(failedRes.ok).toBe(false);
    expect(failedRes.status).toBe(422);
    expect(failedRes.blockers[0].code).toBe('unvalidated_drafts');
    expect(fec.lastExportError?.blockers).toHaveLength(1);

    // 3) Store exportFec on 200 Blob success parses filename and clears export error
    const csvBlob = new Blob(['JournalCode;JournalLib\nVT;Ventes\n'], { type: 'text/csv' });
    vi.spyOn(axios, 'get').mockResolvedValueOnce({
      status: 200,
      data: csvBlob,
      headers: {
        'content-type': 'text/csv; charset=UTF-8',
        'content-disposition': `attachment; filename="FEC-001921101000053-2026.csv"; filename*=UTF-8''FEC-001921101000053-2026.csv`,
        'x-fec-file-sha256': 'abc123def456',
        'x-fec-export-mode': 'complete',
        'x-fec-entry-count': '12',
        'x-fec-line-count': '36',
      },
    });
    const okRes = await fec.exportFec(2026, 'complete');
    expect(okRes.ok).toBe(true);
    expect(okRes.filename).toBe('FEC-001921101000053-2026.csv');
    expect(okRes.sha256).toBe('abc123def456');
    expect(okRes.entry_count).toBe(12);
    expect(okRes.line_count).toBe(36);
    expect(fec.lastExportError).toBeNull();

    // 4) saveMappings & confirmMappings prefer server all_required_confirmed and guard inactive accounts in fallback
    vi.spyOn(axios, 'put').mockResolvedValueOnce({
      data: {
        ok: true,
        fiscal_year: 2026,
        mappings: [
          { mapping_key: 'sales_general', required: true, is_confirmed: true, account_is_active: true },
        ],
        all_required_confirmed: false,
      },
    });
    await fec.saveMappings({ fiscal_year: 2026, mappings: [] });
    expect(fec.allRequiredConfirmed).toBe(false);

    vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: {
        ok: true,
        fiscal_year: 2026,
        mappings: [
          { mapping_key: 'sales_general', required: true, is_confirmed: true, account_is_active: false },
        ],
      },
    });
    await fec.confirmMappings({ fiscal_year: 2026, confirm_all: true });
    expect(fec.allRequiredConfirmed).toBe(false);
  });

  it('gates accounting-fec private channel and #7B1FA2 WS events strictly without Super Admin bypass', () => {
    const auth = useAuth();
    const online = useOnlineUsers();
    const fec = useAccountingFec();

    // Super Admin WITHOUT explicit accounting.fec.view MUST NOT subscribe to accounting-fec or receive FEC snackbars/mitt
    auth.user = {
      id: 1,
      name: 'Super Admin',
      is_active: true,
      role: {
        name: 'Super Admin',
        is_super_admin: true,
        permissions: ['supplier_invoices.view'],
      },
    };
    online.connect();
    const subscribedNames = echoPrivateSpy.mock.calls.map((c) => c[0]);
    expect(subscribedNames).not.toContain('accounting-fec');

    const emitted = [];
    const listener = (ev) => emitted.push(ev);
    mitt.on('model-changed', listener);

    online.handleModelChange({
      model: 'AccountingEntry',
      action: 'validated',
      record_id: 101,
      actor_id: 22,
      user_name: 'Accountant',
      permission_key: 'accounting.fec.view',
      record_data: { fiscal_year: 2026, entry_number: 12 },
      timestamp: '2026-12-22T22:00:00Z',
    });
    expect(online.snackbar.show).toBe(false);
    expect(emitted).toHaveLength(0);

    // Authorized user WITH explicit accounting.fec.view subscribes to accounting-fec, gets #7B1FA2 snackbar & store invalidation
    online.disconnect();
    echoPrivateSpy.mockClear();
    auth.user = {
      id: 7,
      name: 'FEC Viewer',
      is_active: true,
      role: {
        name: 'Accountant',
        is_super_admin: false,
        permissions: ['accounting.fec.view'],
      },
    };
    online.connect();
    const nextSubscribedNames = echoPrivateSpy.mock.calls.map((c) => c[0]);
    expect(nextSubscribedNames).toContain('accounting-fec');

    fec.overviewByYear = { 2026: { data: { ok: true }, seq: 0 } };
    online.handleModelChange({
      model: 'AccountingFecExport',
      action: 'exported',
      record_id: 5,
      actor_id: 22,
      user_name: 'Chief Accountant',
      permission_key: 'accounting.fec.view',
      record_data: { fiscal_year: 2026, filename: 'FEC-001921101000053-2026.csv' },
      timestamp: '2026-12-22T22:01:00Z',
    });

    expect(online.snackbar.show).toBe(true);
    expect(online.snackbar.color).toBe('#7B1FA2');
    expect(online.snackbar.text).toContain('FEC-001921101000053-2026.csv');
    expect(fec.overviewByYear[2026]).toBeUndefined();
    expect(emitted.some((e) => e.model === 'AccountingFecExport')).toBe(true);

    mitt.off('model-changed', listener);
  });
});
