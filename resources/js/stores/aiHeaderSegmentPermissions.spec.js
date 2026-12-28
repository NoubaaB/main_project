import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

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

const toastPushSpy = vi.fn();

vi.mock('annyang', () => ({ default: {} }));

vi.mock('@/stores/Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('@/stores/Notification', () => ({
  useNotification: () => ({ push: toastPushSpy }),
}));

vi.mock('@/stores/WebPush', () => ({
  useWebPush: () => ({
    devices: [],
    notifyModelChange: vi.fn(),
  }),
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

import {
  useAuth,
  AI_CHAT_PERMISSIONS,
  AI_TRIGGER_PERMISSIONS,
  AI_PROACTIVE_PERMISSIONS,
  AI_MUTATION_PERMISSIONS,
  AI_BUSINESS_KNOWLEDGE_PERMISSIONS,
  ACCOUNTING_FEC_PERMISSIONS,
  EXPLICIT_OPT_IN_PERMISSIONS,
} from '@/stores/Auth.js';
import { useAiChat } from '@/stores/aiChat.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';
import { useNotificationCenter } from '@/stores/NotificationCenter.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '..', '..', '..');

function readProjectFile(relPath) {
  return fs.readFileSync(path.join(REPO_ROOT, relPath), 'utf8');
}

function setUserRole({ id = 10, name = 'Test User', is_active = true, is_super_admin = false, permissions = [] } = {}) {
  const auth = useAuth();
  auth.user = {
    id,
    name,
    is_active,
    role: {
      id: 1,
      name: is_super_admin ? 'Super Admin' : 'Custom Role',
      is_super_admin,
      permissions,
    },
  };
  return auth;
}

describe('Per-Segment .ai-header-segmented RBAC — Explicit Opt-In, Zero Admin Bypass & Zero-403 Isolation', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    toastPushSpy.mockReset();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  /* ── 1. Auth Store Explicit Opt-In Contract ──────────────────────── */
  describe('Auth store explicit opt-in segment getters (Zero Super Admin bypass)', () => {
    it('denies bare Super Admin (is_super_admin: true, permissions: []) on ALL 4 segments and explicit permissions', () => {
      const auth = setUserRole({
        id: 1,
        name: 'Bare Super Admin',
        is_super_admin: true,
        permissions: [],
      });

      expect(auth.isSuperAdmin).toBe(true);
      expect(auth.hasPermission('charges.view')).toBe(true); // standard non-explicit still inherits

      // ALL 4 segment getters MUST be false (ZERO Super Admin bypass!)
      expect(auth.canAccessAiChat).toBe(false);
      expect(auth.canViewAiTriggers).toBe(false);
      expect(auth.canCreateAiTriggers).toBe(false);
      expect(auth.canEditAiTriggers).toBe(false);
      expect(auth.canDeleteAiTriggers).toBe(false);
      expect(auth.canViewAiProactive).toBe(false);
      expect(auth.canRunAiProactive).toBe(false);
      expect(auth.canViewBusinessKnowledge).toBe(false);
      expect(auth.canAccessAnyAiSegment).toBe(false);
      expect(auth.allowedAiSegments).toEqual([]);

      for (const perm of [
        ...AI_CHAT_PERMISSIONS,
        ...AI_TRIGGER_PERMISSIONS,
        ...AI_PROACTIVE_PERMISSIONS,
        ...AI_MUTATION_PERMISSIONS,
        ...AI_BUSINESS_KNOWLEDGE_PERMISSIONS,
        ...ACCOUNTING_FEC_PERMISSIONS,
      ]) {
        expect(EXPLICIT_OPT_IN_PERMISSIONS).toContain(perm);
        expect(auth.hasPermission(perm), `hasPermission(${perm}) must be false for bare Super Admin`).toBe(false);
        expect(auth.hasExplicitPermission(perm), `hasExplicitPermission(${perm}) must be false`).toBe(false);
      }
    });

    it('rejects wildcard shortcuts (*.manage) and inactive users even when role.permissions contains segment keys', () => {
      const wildcardAuth = setUserRole({
        id: 2,
        is_super_admin: true,
        permissions: ['ai.manage', 'ai.chat.manage', 'ai.triggers.manage', 'ai.proactive.manage'],
      });
      expect(wildcardAuth.canAccessAnyAiSegment).toBe(false);
      expect(wildcardAuth.allowedAiSegments).toEqual([]);

      const inactiveAuth = setUserRole({
        id: 3,
        is_active: false,
        permissions: ['ai.chat.view', 'ai.triggers.view', 'ai.proactive.view', 'ai.proactive.run', 'ai.business_knowledge.view'],
      });
      expect(inactiveAuth.canAccessAiChat).toBe(false);
      expect(inactiveAuth.canViewAiTriggers).toBe(false);
      expect(inactiveAuth.canViewAiProactive).toBe(false);
      expect(inactiveAuth.canRunAiProactive).toBe(false);
      expect(inactiveAuth.canViewBusinessKnowledge).toBe(false);
      expect(inactiveAuth.canAccessAnyAiSegment).toBe(false);
      expect(inactiveAuth.allowedAiSegments).toEqual([]);
    });

    it('accepts explicit ai_prompt.view for chat segment ONLY without unlocking triggers, proactive, or knowledge', () => {
      const auth = setUserRole({
        id: 4,
        is_super_admin: true,
        permissions: ['ai_prompt.view'],
      });

      expect(auth.canAccessAiChat).toBe(true);
      expect(auth.canViewAiTriggers).toBe(false);
      expect(auth.canViewAiProactive).toBe(false);
      expect(auth.canViewBusinessKnowledge).toBe(false);
      expect(auth.canAccessAnyAiSegment).toBe(true);
      expect(auth.allowedAiSegments).toEqual(['chat']);
    });

    it('requires BOTH ai.proactive.view and ai.proactive.run for canRunAiProactive', () => {
      const runWithoutView = setUserRole({
        id: 5,
        permissions: ['ai.proactive.run'],
      });
      expect(runWithoutView.canViewAiProactive).toBe(false);
      expect(runWithoutView.canRunAiProactive).toBe(false);
      expect(runWithoutView.allowedAiSegments).toEqual([]);

      const viewOnly = setUserRole({
        id: 6,
        permissions: ['ai.proactive.view'],
      });
      expect(viewOnly.canViewAiProactive).toBe(true);
      expect(viewOnly.canRunAiProactive).toBe(false);
      expect(viewOnly.allowedAiSegments).toEqual(['proactive']);

      const viewAndRun = setUserRole({
        id: 7,
        permissions: ['ai.proactive.view', 'ai.proactive.run'],
      });
      expect(viewAndRun.canViewAiProactive).toBe(true);
      expect(viewAndRun.canRunAiProactive).toBe(true);
      expect(viewAndRun.allowedAiSegments).toEqual(['proactive']);
    });
  });

  /* ── 2. Per-Segment Isolation & Zero-403-Noise in aiChat Store ───── */
  describe('aiChat store segment isolation & zero-403 network guards', () => {
    it('User with ONLY ai.chat.view + ai.triggers.view: refuses proactive/knowledge tabs and fires ZERO unauthorized requests', async () => {
      const auth = setUserRole({
        id: 11,
        permissions: ['ai.chat.view', 'ai.triggers.view'],
      });

      expect(auth.allowedAiSegments).toEqual(['chat', 'triggers']);
      expect(auth.canViewAiProactive).toBe(false);
      expect(auth.canViewBusinessKnowledge).toBe(false);

      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({ data: {} });
      const postSpy = vi.spyOn(axios, 'post').mockResolvedValue({ data: {} });
      const patchSpy = vi.spyOn(axios, 'patch').mockResolvedValue({ data: {} });
      const putSpy = vi.spyOn(axios, 'put').mockResolvedValue({ data: {} });
      const deleteSpy = vi.spyOn(axios, 'delete').mockResolvedValue({ data: {} });

      expect(store.canAccessSegment('chat')).toBe(true);
      expect(store.canAccessSegment('triggers')).toBe(true);
      expect(store.canAccessSegment('proactive')).toBe(false);
      expect(store.canAccessSegment('knowledge')).toBe(false);

      // Refuses switching to unauthorized tabs and falls back to 'chat'
      store.setActiveTab('proactive');
      expect(store.activeTab).toBe('chat');
      store.setActiveTab('knowledge');
      expect(store.activeTab).toBe('chat');

      // Permitted tab switch works
      store.setActiveTab('triggers');
      expect(store.activeTab).toBe('triggers');

      // Unauthorized proactive & trigger mutation fetches MUST make ZERO axios calls
      await store.fetchProactiveAlerts();
      await store.fetchProactiveStatus();
      await store.fetchProactiveReports();
      await store.fetchPushPreferences();
      await store.savePushPreferences({ in_app_enabled: false });
      await store.fetchProactiveObservability();
      await store.runProactiveMonitors();
      await store.generateProactiveDailyReport();
      await store.generateDailyReport();
      await store.openAlertByUuid('alert-uuid-123');
      await store.createTrigger({ title: 'Blocked' });
      await store.updateTrigger(1, { title: 'Blocked' });
      await store.toggleTrigger({ id: 1, is_active: true });
      await store.evaluateTrigger({ id: 1, operator: '>=', threshold: 10 });
      await store.deleteTrigger({ id: 1 });

      expect(getSpy).not.toHaveBeenCalled();
      expect(postSpy).not.toHaveBeenCalled();
      expect(patchSpy).not.toHaveBeenCalled();
      expect(putSpy).not.toHaveBeenCalled();
      expect(deleteSpy).not.toHaveBeenCalled();

      // Unauthorized proactive WS events fire ZERO fetches
      store.handleRealtimeEvent({ model: 'AiProactiveAlert', action: 'created', record_data: { title: 'Secret' } });
      store.handleRealtimeEvent({ model: 'AiProactiveAlertState', action: 'updated', record_data: {} });
      store.handleRealtimeEvent({ model: 'AiProactiveReport', action: 'created', record_data: {} });
      expect(getSpy).not.toHaveBeenCalled();
    });

    it('User with ONLY ai.triggers.view: redirects openWidget("chat") -> "triggers" and skips Chat/Proactive/Knowledge fetches', async () => {
      const auth = setUserRole({
        id: 12,
        permissions: ['ai.triggers.view'],
      });

      expect(auth.allowedAiSegments).toEqual(['triggers']);
      expect(auth.canAccessAnyAiSegment).toBe(true);

      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({ data: { triggers: [] } });
      const fetchSpy = vi.spyOn(globalThis, 'fetch');

      expect(store.resolveFirstAllowedTab()).toBe('triggers');
      store.openWidget('chat');
      await Promise.resolve();
      await Promise.resolve();

      expect(store.isOpen).toBe(true);
      expect(store.activeTab).toBe('triggers');

      // ONLY /api/ai/triggers was requested; ZERO chat/proactive/knowledge endpoints hit!
      const calledUrls = getSpy.mock.calls.map((c) => c[0]);
      expect(calledUrls).toEqual(['/api/ai/triggers']);

      // Direct chat/proactive calls make ZERO network calls
      getSpy.mockClear();
      await store.fetchModels();
      await store.fetchConversations();
      await store.fetchAvailableTools();
      await store.fetchMutationStatus();
      await store.fetchVoiceCapabilities();
      await store.fetchProactiveAlerts();
      const sendRes = await store.sendMessage({ text: 'Unauthorized chat message' });

      expect(sendRes).toMatchObject({ ok: false, forbidden: true });
      expect(getSpy).not.toHaveBeenCalled();
      expect(fetchSpy).not.toHaveBeenCalled();
    });

    it('User with ONLY ai.proactive.view: redirects openWidget("chat") -> "proactive", canRunAiProactive=false, blocks scan/report', async () => {
      const auth = setUserRole({
        id: 13,
        permissions: ['ai.proactive.view'],
      });

      expect(auth.allowedAiSegments).toEqual(['proactive']);
      expect(auth.canRunAiProactive).toBe(false);
      expect(auth.canAccessAnyAiSegment).toBe(true);

      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({
        data: { alerts: [], reports: [], counts: { total: 0, unread: 0, critical: 0, warning: 0, info: 0 } },
      });
      const postSpy = vi.spyOn(axios, 'post').mockResolvedValue({ data: {} });

      store.openWidget('chat');
      await Promise.resolve();
      await Promise.resolve();

      expect(store.isOpen).toBe(true);
      expect(store.activeTab).toBe('proactive');

      const calledUrls = getSpy.mock.calls.map((c) => c[0]);
      expect(calledUrls).toEqual(['/api/ai/proactive/alerts', '/api/ai/proactive/reports']);

      // Manual scan & daily report blocked without ai.proactive.run -> Rule 5 snackbar (#42A5F5 progress bar), ZERO POST
      await store.runProactiveMonitors();
      await store.generateDailyReport();
      expect(postSpy).not.toHaveBeenCalled();
      expect(store.summarySnackbar.show).toBe(true);
      expect(store.summarySnackbar.progressColor).toBe('#42A5F5');
      store.closeSummarySnackbar();
    });

    it('User with ONLY ai.business_knowledge.view: allowedAiSegments=["knowledge"], canAccessAnyAiSegment=true, ZERO chat/trigger/proactive fetches', async () => {
      const auth = setUserRole({
        id: 14,
        permissions: ['ai.business_knowledge.view'],
      });

      expect(auth.allowedAiSegments).toEqual(['knowledge']);
      expect(auth.canAccessAnyAiSegment).toBe(true);

      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({ data: { ok: true, permissions: { view: true } } });

      store.openWidget('chat');
      await Promise.resolve();
      await Promise.resolve();

      expect(store.isOpen).toBe(true);
      expect(store.activeTab).toBe('knowledge');

      const calledUrls = getSpy.mock.calls.map((c) => c[0]);
      expect(calledUrls.every((u) => String(u).startsWith('/api/ai/business-knowledge/'))).toBe(true);
    });

    it('Bare Super Admin (permissions: []) cannot open widget and triggers ZERO network calls', async () => {
      const auth = setUserRole({
        id: 1,
        is_super_admin: true,
        permissions: [],
      });

      expect(auth.canAccessAnyAiSegment).toBe(false);
      expect(auth.allowedAiSegments).toEqual([]);

      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({ data: {} });

      store.openWidget('chat');
      expect(store.isOpen).toBe(false);
      expect(getSpy).not.toHaveBeenCalled();
    });

    it('Role WS revocation immediately falls back activeTab or closes widget without unauthorized fetches', async () => {
      const auth = setUserRole({
        id: 15,
        permissions: ['ai.triggers.view', 'ai.proactive.view'],
      });
      const store = useAiChat();
      const getSpy = vi.spyOn(axios, 'get').mockResolvedValue({ data: {} });

      store.openWidget('proactive');
      expect(store.activeTab).toBe('proactive');
      getSpy.mockClear();

      // Revoke ai.proactive.view live via WS Role update
      auth.user.role.permissions = ['ai.triggers.view'];
      store.handleRealtimeEvent({ model: 'Role', action: 'updated', record_id: 1 });
      expect(store.activeTab).toBe('triggers');
      expect(getSpy.mock.calls.some((c) => String(c[0]).includes('/proactive'))).toBe(false);
      expect(getSpy.mock.calls.some((c) => String(c[0]).includes('/models'))).toBe(false);

      // Revoke ALL remaining AI permissions -> widget closes cleanly
      auth.user.role.permissions = [];
      store.handleRealtimeEvent({ model: 'Role', action: 'updated', record_id: 1 });
      expect(store.isOpen).toBe(false);
    });
  });

  /* ── 3. OnlineUsers & NotificationCenter Zero Super Admin Bypass ─── */
  describe('OnlineUsers & NotificationCenter zero-bypass WS gating for AiTriggerAlert & AiProactive*', () => {
    it('blocks bare Super Admin from receiving AiTriggerAlert & AiProactiveAlert snackbars/notifications and uses #42A5F5 for authorized owner', () => {
      const auth = setUserRole({
        id: 1,
        name: 'Bare Super Admin',
        is_super_admin: true,
        permissions: [],
      });
      const online = useOnlineUsers();
      const nc = useNotificationCenter();

      // Bare Super Admin MUST NOT receive AiTriggerAlert (own OR another user's)
      online.handleModelChange({
        model: 'AiTriggerAlert',
        action: 'triggered',
        record_id: 101,
        actor_id: 99,
        user_name: 'AI System',
        permission_key: 'ai.triggers.view',
        record_data: { target_user_id: 2, title: 'Secret Trigger', message: 'Threshold exceeded' },
        timestamp: '2026-12-27T18:00:00Z',
      });
      expect(online.snackbar.show).toBe(false);
      expect(toastPushSpy).not.toHaveBeenCalled();
      expect(nc.notifications).toHaveLength(0);

      // Bare Super Admin MUST NOT receive AiProactiveAlert in NotificationCenter
      nc.handleRealtimeNotification({
        model: 'AiProactiveAlert',
        action: 'created',
        record_id: 202,
        actor_id: 99,
        permission_key: 'ai.proactive.view',
        record_data: { target_user_id: 1, title: 'Proactive Secret' },
        timestamp: '2026-12-27T18:01:00Z',
      });
      expect(nc.notifications).toHaveLength(0);

      // Authorized owner with explicit ai.triggers.view receives #42A5F5 snackbar & toast (zero 'info')
      auth.user = {
        id: 25,
        name: 'Triggers Operator',
        is_active: true,
        role: { id: 2, name: 'TriggersOp', is_super_admin: false, permissions: ['ai.triggers.view'] },
      };

      online.handleModelChange({
        model: 'AiTriggerAlert',
        action: 'triggered',
        record_id: 102,
        actor_id: 99,
        user_name: 'AI System',
        permission_key: 'ai.triggers.view',
        record_data: { target_user_id: 25, title: 'Daily Weight Alert', message: 'Reached 50t', current_value: 50000, threshold: 50000, unit: 'kg' },
        timestamp: '2026-12-27T18:02:00Z',
      });
      expect(online.snackbar.show).toBe(true);
      expect(online.snackbar.color).toBe('#42A5F5');
      expect(toastPushSpy).toHaveBeenCalledTimes(1);
      expect(toastPushSpy.mock.calls[0][0].color).toBe('#42A5F5');
      expect(nc.notifications).toHaveLength(1);
      expect(nc.notifications[0].type).toBe('AiTriggerAlert');
    });
  });

  /* ── 4. Static Template & CLAUDE.md Compliance Audits ────────────── */
  describe('Static template RBAC gates & CLAUDE.md #42A5F5 compliance', () => {
    it('AiAssistantWidget.vue gates every .ai-header-segmented tab, body panel, reactive watcher, and has ZERO color="info"/text-info', () => {
      const src = readProjectFile('resources/js/components/ai/AiAssistantWidget.vue');

      // Every .ai-header-segmented tab gated individually
      expect(src).toContain('v-if="auth.canAccessAiChat"');
      expect(src).toContain('v-if="auth.canViewAiTriggers"');
      expect(src).toContain('v-if="auth.canViewAiProactive"');
      expect(src).toContain('v-if="auth.canViewBusinessKnowledge"');

      // Dynamic visibleWorkspaceTabs + reactive allowedAiSegments watcher
      expect(src).toContain('const visibleWorkspaceTabs = computed(');
      expect(src).toContain('() => auth.allowedAiSegments');

      // Guarded body panels (zero unguarded chat fallback)
      expect(src).toContain("store.activeTab === 'triggers' && auth.canViewAiTriggers");
      expect(src).toContain("store.activeTab === 'proactive' && auth.canViewAiProactive");
      expect(src).toContain("store.activeTab === 'knowledge' && auth.canViewBusinessKnowledge");
      expect(src).toContain("store.activeTab === 'chat' && auth.canAccessAiChat");

      // Trigger quick prompt & voice shortcut & snackbar button gated
      expect(src).toContain('if (auth.canCreateAiTriggers)');
      expect(src).toContain('&& auth.canAccessAiChat');
      expect(src).toContain("v-if=\"auth.canViewAiProactive && store.summarySnackbar.actionType === 'open_proactive_alert'");

      // CLAUDE.md: zero forbidden Vuetify info colors
      expect(src).not.toMatch(/color\s*=\s*["']info["']/);
      expect(src).not.toMatch(/type\s*=\s*["']info["']/);
      expect(src).not.toContain('text-info');
    });

    it('layouts/default.vue mounts AiAssistantWidget strictly on auth.is_auth && auth.canAccessAnyAiSegment', () => {
      const src = readProjectFile('resources/js/layouts/default.vue');
      expect(src).toContain('<AiAssistantWidget v-if="auth.is_auth && auth.canAccessAnyAiSegment" />');
      expect(src).not.toContain("auth.hasPermission('ai_prompt.view')");
    });

    it('AiTriggersPanel.vue gates create, edit/toggle/evaluate, delete, and ask-ai controls with zero info colors', () => {
      const src = readProjectFile('resources/js/components/ai/AiTriggersPanel.vue');
      expect(src).toContain('v-if="auth.canCreateAiTriggers"');
      expect(src).toContain('v-if="auth.canEditAiTriggers"');
      expect(src).toContain('v-if="auth.canDeleteAiTriggers"');
      expect(src).toContain('v-if="auth.canAccessAiChat"');
      expect(src).toContain('store.updateTrigger(');
      expect(src).not.toMatch(/color\s*=\s*["']info["']/);
      expect(src).not.toMatch(/type\s*=\s*["']info["']/);
      expect(src).not.toContain('text-info');
    });

    it('AiProactivePanel.vue gates run scan, daily report, ask-ai, and onMounted fetches with zero info colors', () => {
      const src = readProjectFile('resources/js/components/ai/AiProactivePanel.vue');
      expect(src).toContain('v-if="auth.canRunAiProactive"');
      expect(src).toContain('v-if="auth.canAccessAiChat"');
      expect(src).toContain('if (!auth.canViewAiProactive) return;');
      expect(src).not.toMatch(/color\s*=\s*["']info["']/);
      expect(src).not.toMatch(/type\s*=\s*["']info["']/);
      expect(src).not.toContain('text-info');
    });

    it('AiChatMessage.vue and dashboard/index.vue enforce segment getters cleanly', () => {
      const msgSrc = readProjectFile('resources/js/components/ai/AiChatMessage.vue');
      expect(msgSrc).toContain('v-if="auth.canViewAiTriggers"');

      const dashSrc = readProjectFile('resources/js/components/dashboard/index.vue');
      expect(dashSrc).toContain('this.auth.canAccessAnyAiSegment');
      expect(dashSrc).toContain('this.auth.canAccessAiChat');
      expect(dashSrc).not.toContain('this.auth.hasPermission("ai_prompt.view")');
    });

    it('UserRoleManagement/index.vue renders Super Admin explicit opt-in cards for ALL 5 explicit AI groups with #42A5F5 accent and zero info colors', () => {
      const src = readProjectFile('resources/js/components/admin/UserRoleManagement/index.vue');
      for (const groupKey of ['ai_chat', 'ai_triggers', 'ai_proactive', 'ai_mutations', 'ai_business_knowledge']) {
        expect(src, `Expected group "${groupKey}" in UserRoleManagement/index.vue`).toContain(`'${groupKey}'`);
      }
      expect(src).toContain('superAdminExplicitAiGroups');
      expect(src).toContain("key.startsWith('ai.chat.')");
      expect(src).toContain("key.startsWith('ai.triggers.')");
      expect(src).toContain("key.startsWith('ai.proactive.')");
      expect(src).toContain("key.startsWith('ai.mutations.')");
      expect(src).toContain("key.startsWith('ai.business_knowledge.')");
      expect(src).not.toMatch(/color\s*=\s*["']info["']/);
      expect(src).not.toMatch(/type\s*=\s*["']info["']/);
      expect(src).not.toContain('text-info');
    });

    it('all 6 locale files contain every new segment RBAC key non-empty and stay byte-identical per language pair', () => {
      const requiredKeys = [
        'perm_group_ai_chat',
        'perm_group_ai_triggers',
        'perm_group_ai_proactive',
        'perm_group_ai_mutations',
        'perm_group_ai_business_knowledge',
        'perm_ai_chat_view',
        'perm_ai_triggers_view',
        'perm_ai_triggers_create',
        'perm_ai_triggers_edit',
        'perm_ai_triggers_delete',
        'perm_ai_proactive_view',
        'perm_ai_proactive_run',
        'ai_chat_explicit_opt_in_hint',
        'ai_triggers_explicit_opt_in_hint',
        'ai_proactive_explicit_opt_in_hint',
        'ai_mutations_explicit_opt_in_hint',
        'ai_bk_explicit_opt_in_hint',
        'ai_segment_permission_denied',
      ];

      for (const lang of ['en', 'fr', 'es']) {
        const appRaw = readProjectFile(`resources/js/locales/${lang}/app.json`);
        const mirrorRaw = readProjectFile(`locals/${lang}.json`);
        expect(appRaw, `${lang} app.json and locals/${lang}.json must be byte-identical`).toBe(mirrorRaw);

        const parsed = JSON.parse(appRaw);
        for (const key of requiredKeys) {
          expect(typeof parsed[key], `Missing key "${key}" in ${lang}`).toBe('string');
          expect(parsed[key].trim().length, `Empty value for "${key}" in ${lang}`).toBeGreaterThan(0);
        }
      }
    });
  });
});
