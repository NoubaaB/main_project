import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

vi.hoisted(() => {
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
});

vi.mock('annyang', () => ({ default: {} }));

vi.mock('@/stores/Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('@/stores/Notification', () => ({
  useNotification: () => ({ push: vi.fn() }),
}));

vi.mock('@/stores/WebPush', () => ({
  useWebPush: () => ({ notifyModelChange: vi.fn() }),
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

import { useAuth, AI_BUSINESS_KNOWLEDGE_PERMISSIONS } from '@/stores/Auth.js';
import { useAiChat } from '@/stores/aiChat.js';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '..', '..', '..');

describe('Stage 3 Business Knowledge Frontend Store, Auth Explicit Opt-In & 6-File i18n Parity', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
  });

  /* ── 1. Auth Store Explicit Opt-In (Zero Super Admin Bypass) ──────── */
  describe('Auth store explicit opt-in for ai.business_knowledge.*', () => {
    it('denies Super Admin without explicit ai.business_knowledge.* and returns false for all capability getters', () => {
      const auth = useAuth();
      auth.user = {
        id: 1,
        name: 'Super Admin',
        is_active: true,
        role: {
          name: 'Super Admin',
          is_super_admin: true,
          permissions: ['ai_prompt.view', 'ai.manage', 'production.view', 'charges.view'],
        },
      };

      expect(auth.isSuperAdmin).toBe(true);
      expect(auth.hasPermission('production.view')).toBe(true);

      for (const perm of AI_BUSINESS_KNOWLEDGE_PERMISSIONS) {
        expect(auth.hasPermission(perm)).toBe(false);
        expect(auth.hasExplicitPermission(perm)).toBe(false);
      }

      expect(auth.canViewBusinessKnowledge).toBe(false);
      expect(auth.canUseBusinessKnowledge).toBe(false);
      expect(auth.canCreateBusinessKnowledge).toBe(false);
      expect(auth.canEditBusinessKnowledge).toBe(false);
      expect(auth.canTestBusinessKnowledge).toBe(false);
      expect(auth.canApproveBusinessKnowledge).toBe(false);
      expect(auth.canArchiveBusinessKnowledge).toBe(false);
    });

    it('denies inactive user even when role.permissions explicitly includes ai.business_knowledge.*', () => {
      const auth = useAuth();
      auth.user = {
        id: 2,
        name: 'Inactive Analyst',
        is_active: false,
        role: {
          name: 'Knowledge Analyst',
          is_super_admin: false,
          permissions: [...AI_BUSINESS_KNOWLEDGE_PERMISSIONS],
        },
      };

      expect(auth.hasExplicitPermission('ai.business_knowledge.view')).toBe(false);
      expect(auth.canViewBusinessKnowledge).toBe(false);
      expect(auth.canApproveBusinessKnowledge).toBe(false);
    });

    it('grants ONLY explicitly assigned ai.business_knowledge.* permissions in role.permissions', () => {
      const auth = useAuth();
      auth.user = {
        id: 3,
        name: 'Knowledge Author',
        is_active: true,
        role: {
          name: 'Knowledge Author',
          is_super_admin: false,
          permissions: [
            'ai.business_knowledge.view',
            'ai.business_knowledge.create',
            'ai.business_knowledge.test',
          ],
        },
      };

      expect(auth.hasPermission('ai.business_knowledge.view')).toBe(true);
      expect(auth.hasPermission('ai.business_knowledge.create')).toBe(true);
      expect(auth.hasPermission('ai.business_knowledge.test')).toBe(true);
      expect(auth.hasPermission('ai.business_knowledge.use')).toBe(false);
      expect(auth.hasPermission('ai.business_knowledge.edit')).toBe(false);
      expect(auth.hasPermission('ai.business_knowledge.approve')).toBe(false);
      expect(auth.hasPermission('ai.business_knowledge.archive')).toBe(false);

      expect(auth.canViewBusinessKnowledge).toBe(true);
      expect(auth.canCreateBusinessKnowledge).toBe(true);
      expect(auth.canTestBusinessKnowledge).toBe(true);
      expect(auth.canUseBusinessKnowledge).toBe(false);
      expect(auth.canEditBusinessKnowledge).toBe(false);
      expect(auth.canApproveBusinessKnowledge).toBe(false);
      expect(auth.canArchiveBusinessKnowledge).toBe(false);
    });
  });

  /* ── 2. aiBusinessKnowledge Store Realtime Sync, Snackbar & Dedup ─── */
  describe('aiBusinessKnowledge store handleRealtimeEvent & Summary Snackbar', () => {
    function setupAuthorizedViewer(userId = 10) {
      const auth = useAuth();
      auth.user = {
        id: userId,
        name: 'Knowledge Viewer',
        is_active: true,
        role: {
          name: 'Reviewer',
          is_super_admin: false,
          permissions: [
            'ai.business_knowledge.view',
            'ai.business_knowledge.create',
            'ai.business_knowledge.approve',
          ],
        },
      };
      return auth;
    }

    it('updates cached rules & notes on remote realtime events and triggers showSummarySnackbar with #42A5F5 progressColor', () => {
      setupAuthorizedViewer(10);
      const bkStore = useAiBusinessKnowledge();
      const aiChat = useAiChat();
      const snackbarSpy = vi.spyOn(aiChat, 'showSummarySnackbar');
      vi.spyOn(axios, 'get').mockResolvedValue({ data: { ok: true, rules: [], notes: [] } });

      bkStore.rules = [
        {
          id: 42,
          code: 'HGT_YIELD',
          category: 'production_yield',
          scope: 'production',
          latest_version_number: 1,
          is_archived: false,
          latest_version: { id: 101, version_number: 1, status: 'pending', name_en: 'HGT Yield' },
        },
      ];
      bkStore.notes = [
        {
          id: 77,
          code: 'NOTE_HGT',
          category: 'terminology',
          status: 'pending',
          title_en: 'HGT Definition',
        },
      ];

      // 1) Remote AiBusinessRule approval event from actor 99
      bkStore.handleRealtimeEvent({
        model: 'AiBusinessRule',
        action: 'updated',
        record_id: 42,
        actor_id: 99,
        user_name: 'Approver Jane',
        record_data: {
          id: 42,
          code: 'HGT_YIELD',
          category: 'production_yield',
          scope: 'production',
          status: 'active',
          version_number: 2,
          name_en: 'HGT Yield V2',
          is_archived: false,
          action: 'approved',
          updated_at: '2026-12-27T14:00:00Z',
        },
      });

      expect(bkStore.rules[0].latest_version_number).toBe(2);
      expect(snackbarSpy).toHaveBeenCalledTimes(1);
      expect(snackbarSpy).toHaveBeenLastCalledWith(
        expect.objectContaining({
          progressColor: '#42A5F5',
          actor: 'Approver Jane',
          realtime: true,
        })
      );
      expect(aiChat.summarySnackbar.show).toBe(true);
      expect(aiChat.summarySnackbar.progressColor).toBe('#42A5F5');

      // 2) Remote AiBusinessKnowledgeNote event from actor 99
      bkStore.handleRealtimeEvent({
        model: 'AiBusinessKnowledgeNote',
        action: 'updated',
        record_id: 77,
        actor_id: 99,
        user_name: 'Approver Jane',
        record_data: {
          id: 77,
          code: 'NOTE_HGT',
          category: 'terminology',
          status: 'active',
          title_en: 'HGT Official Definition',
          action: 'approved',
        },
      });

      expect(bkStore.notes[0].status).toBe('active');
      expect(bkStore.notes[0].title_en).toBe('HGT Official Definition');
      expect(snackbarSpy).toHaveBeenCalledTimes(2);
      expect(snackbarSpy).toHaveBeenLastCalledWith(
        expect.objectContaining({
          progressColor: '#42A5F5',
          realtime: true,
        })
      );
    });

    it('deduplicates _local events, own-actor events, and recent local mutations without firing duplicate snackbars', async () => {
      setupAuthorizedViewer(10);
      const bkStore = useAiBusinessKnowledge();
      const aiChat = useAiChat();
      const snackbarSpy = vi.spyOn(aiChat, 'showSummarySnackbar');
      vi.spyOn(axios, 'get').mockResolvedValue({ data: { ok: true, rules: [], notes: [] } });

      bkStore.rules = [
        {
          id: 55,
          code: 'RULE_DEDUP',
          latest_version_number: 1,
          is_archived: false,
        },
      ];

      // 1) _local event updates cached rule state WITHOUT triggering another snackbar
      bkStore.handleRealtimeEvent({
        model: 'AiBusinessRule',
        action: 'updated',
        record_id: 55,
        actor_id: 99,
        _local: true,
        record_data: {
          id: 55,
          code: 'RULE_DEDUP',
          version_number: 3,
          status: 'active',
          action: 'approved',
        },
      });
      expect(bkStore.rules[0].latest_version_number).toBe(3);
      expect(snackbarSpy).not.toHaveBeenCalled();

      // 2) Same-actor Echo event (actor_id === auth.user.id) does not fire duplicate remote snackbar
      bkStore.handleRealtimeEvent({
        model: 'AiBusinessRule',
        action: 'updated',
        record_id: 55,
        actor_id: 10,
        user_name: 'Knowledge Viewer',
        record_data: {
          id: 55,
          code: 'RULE_DEDUP',
          version_number: 4,
          status: 'pending',
          action: 'submitted',
        },
      });
      expect(bkStore.rules[0].latest_version_number).toBe(4);
      expect(snackbarSpy).not.toHaveBeenCalled();

      // 3) Local createRule mutation records local dedup key -> subsequent matching WS frame does not double-notify
      vi.spyOn(axios, 'post').mockResolvedValueOnce({
        data: {
          ok: true,
          rule: {
            id: 88,
            code: 'NEW_LOCAL_RULE',
            latest_version_number: 1,
            latest_version: { id: 880, version_number: 1, status: 'draft', name_en: 'Local Rule' },
          },
          snackbar: {
            rule_id: 88,
            code: 'NEW_LOCAL_RULE',
            version_number: 1,
            status: 'draft',
            name_en: 'Local Rule',
            actor_name: 'Knowledge Viewer',
          },
        },
      });

      await bkStore.createRule({ code: 'NEW_LOCAL_RULE' });
      expect(snackbarSpy).toHaveBeenCalledTimes(1);
      expect(snackbarSpy).toHaveBeenLastCalledWith(
        expect.objectContaining({
          progressColor: '#42A5F5',
          realtime: false,
        })
      );

      // Matching WS event arriving right after createRule is deduplicated
      bkStore.handleRealtimeEvent({
        model: 'AiBusinessRule',
        action: 'created',
        record_id: 88,
        actor_id: 99,
        user_name: 'Knowledge Viewer',
        record_data: {
          id: 88,
          code: 'NEW_LOCAL_RULE',
          version_number: 1,
          status: 'draft',
          action: 'created',
        },
      });
      expect(snackbarSpy).toHaveBeenCalledTimes(1);
    });

    it('ignores realtime events when user lacks ai.business_knowledge.view permission', () => {
      const auth = useAuth();
      auth.user = {
        id: 20,
        name: 'Bare Super Admin',
        is_active: true,
        role: {
          name: 'Super Admin',
          is_super_admin: true,
          permissions: ['ai_prompt.view'],
        },
      };

      const bkStore = useAiBusinessKnowledge();
      const aiChat = useAiChat();
      const snackbarSpy = vi.spyOn(aiChat, 'showSummarySnackbar');

      bkStore.rules = [{ id: 1, code: 'ORIGINAL', latest_version_number: 1 }];
      bkStore.handleRealtimeEvent({
        model: 'AiBusinessRule',
        action: 'updated',
        record_id: 1,
        actor_id: 99,
        record_data: { id: 1, code: 'TAMPERED', version_number: 9, action: 'approved' },
      });

      expect(bkStore.rules[0].code).toBe('ORIGINAL');
      expect(snackbarSpy).not.toHaveBeenCalled();
    });
  });

  /* ── 3. 6-File i18n Key Parity & Non-Empty Values ────────────────── */
  describe('6-file i18n key parity for Business Knowledge keys', () => {
    const localeFiles = [
      'resources/js/locales/en/app.json',
      'resources/js/locales/fr/app.json',
      'resources/js/locales/es/app.json',
      'locals/en.json',
      'locals/fr.json',
      'locals/es.json',
    ];

    const isBkKey = (k) =>
      k.startsWith('ai_bk_') || (k.startsWith('perm_') && k.includes('business_knowledge'));

    it('has 100% identical key sets and zero empty values for all ai_bk_* and perm_*business_knowledge* keys across all 6 locale files', () => {
      const loaded = {};
      for (const relPath of localeFiles) {
        const fullPath = path.join(REPO_ROOT, relPath);
        expect(fs.existsSync(fullPath), `Expected locale file to exist: ${relPath}`).toBe(true);
        const parsed = JSON.parse(fs.readFileSync(fullPath, 'utf8'));
        const bkKeys = Object.keys(parsed).filter(isBkKey).sort();
        loaded[relPath] = { parsed, bkKeys };
      }

      const baselineFile = localeFiles[0];
      const baselineKeys = loaded[baselineFile].bkKeys;

      // Sanity checks on expected permission & UI keys
      expect(baselineKeys.length).toBeGreaterThan(50);
      expect(baselineKeys).toContain('perm_group_ai_business_knowledge');
      for (const permSuffix of ['view', 'use', 'create', 'edit', 'test', 'approve', 'archive']) {
        expect(baselineKeys).toContain(`perm_ai_business_knowledge_${permSuffix}`);
      }
      expect(baselineKeys).toContain('ai_bk_tab_label');
      expect(baselineKeys).toContain('ai_bk_explicit_opt_in_hint');

      for (const relPath of localeFiles) {
        const { parsed, bkKeys } = loaded[relPath];
        expect(bkKeys, `Key parity mismatch in ${relPath}`).toEqual(baselineKeys);

        for (const key of bkKeys) {
          const val = parsed[key];
          expect(typeof val, `Expected string value for ${key} in ${relPath}`).toBe('string');
          expect(val.trim().length, `Empty translation for ${key} in ${relPath}`).toBeGreaterThan(0);
        }
      }
    });
  });
});
