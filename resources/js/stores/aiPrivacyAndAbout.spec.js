import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '../../..');

const { authMock } = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }
  if (typeof globalThis.window.addEventListener !== 'function') {
    globalThis.window.addEventListener = () => {};
    globalThis.window.removeEventListener = () => {};
  }
  if (typeof globalThis.localStorage === 'undefined') {
    const map = new Map();
    globalThis.localStorage = {
      getItem: (k) => (map.has(k) ? map.get(k) : null),
      setItem: (k, v) => map.set(k, String(v)),
      removeItem: (k) => map.delete(k),
      clear: () => map.clear(),
    };
  }
  return {
    authMock: {
      user: {
        id: 1,
        name: 'Test Operator',
        is_active: true,
        role: {
          name: 'Operator',
          permissions: ['ai_prompt.view', 'ai.chat.view', 'ai.triggers.view', 'ai.proactive.view'],
        },
      },
      token: 'test-token',
      isSuperAdmin: false,
      canSelectAIModel: false,
      canViewAIThinking: false,
      canViewAISql: false,
      canExecuteAiMutations: false,
      canAccessAiChat: true,
      canViewAiTriggers: true,
      canCreateAiTriggers: false,
      canEditAiTriggers: false,
      canDeleteAiTriggers: false,
      canViewAiProactive: true,
      canRunAiProactive: false,
      canViewBusinessKnowledge: false,
      canAccessAnyAiSegment: true,
      allowedAiSegments: ['chat', 'triggers', 'proactive'],
      hasPermission: vi.fn((p) => ['ai_prompt.view', 'ai.chat.view', 'ai.triggers.view', 'ai.proactive.view'].includes(p)),
    },
  };
});

vi.mock('annyang', () => ({ default: {} }));
vi.mock('@/stores/Auth', () => ({ useAuth: () => authMock }));
vi.mock('./Auth', () => ({ useAuth: () => authMock }));
vi.mock('@/stores/Main', () => ({ useMain: () => ({ snackbar: {} }) }));
vi.mock('./Main', () => ({ useMain: () => ({ snackbar: {} }) }));
vi.mock('@/router', () => ({ default: { push: vi.fn(() => Promise.resolve()) } }));
vi.mock('@/echo.js', () => ({ initSocket: vi.fn(), disconnectSocket: vi.fn() }));
vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      locale: { value: 'en' },
      t: (key) => key,
    },
  },
}));

import { useAiChat } from '@/stores/aiChat.js';

function readProjectFile(relPath) {
  return fs.readFileSync(path.join(ROOT_DIR, relPath), 'utf8');
}

describe('Scope A Privacy Non-Disclosure & Scope B aiChat Store Scroll Nonce', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('AboutAppDialog.vue discloses zero tech stack, commit, environment, or info colors', () => {
    const src = readProjectFile('resources/js/components/schema/AboutAppDialog.vue');

    for (const forbidden of [
      'Vue 3.5',
      'Vuetify 3',
      'Laravel 12',
      'PHP 8.2',
      'Pusher / Echo',
      'app_commit',
      'app_env',
      'git_commit',
      'text-info',
    ]) {
      expect(src, `AboutAppDialog.vue must not contain "${forbidden}"`).not.toContain(forbidden);
    }

    expect(src).not.toMatch(/color\s*=\s*["']info["']/);
    expect(src).not.toMatch(/type\s*=\s*["']info["']/);
    expect(src).not.toMatch(/color\s*:\s*["']info["']/);

    // Core clean branding & version elements remain intact
    expect(src).toContain('Jupiter ERP');
    expect(src).toContain('main.app_version');
    expect(src).toContain('main.app_build');
    expect(src).toContain('last_updated');
    expect(src).toContain('realtime_sync');
  });

  it('AiProactivePanel.vue, Main.js, resources/js/version.json, vite.config.js, and service-worker.js leak zero internal stack/env/commit metadata', () => {
    const proactiveSrc = readProjectFile('resources/js/components/ai/AiProactivePanel.vue');
    expect(proactiveSrc).not.toContain('proactiveStatus.environment');
    expect(proactiveSrc).not.toContain('proactiveStatus?.environment');
    expect(proactiveSrc).not.toContain('ai_proactive_env_label');

    const mainStoreSrc = readProjectFile('resources/js/stores/Main.js');
    expect(mainStoreSrc).not.toContain('app_commit');
    expect(mainStoreSrc).not.toContain('app_env');

    const jsVersionJson = JSON.parse(readProjectFile('resources/js/version.json'));
    expect(Object.keys(jsVersionJson).sort()).toEqual(['build', 'build_time', 'name', 'version']);
    expect(jsVersionJson).not.toHaveProperty('commit');
    expect(jsVersionJson).not.toHaveProperty('env');

    const viteConfigSrc = readProjectFile('vite.config.js');
    expect(viteConfigSrc).not.toContain('__APP_COMMIT__');

    const swSrc = readProjectFile('public/service-worker.js');
    expect(swSrc).not.toContain('/sad_spa');
  });

  it('all 6 locale files neutralize ai_model_label without vendor names and stay byte-identical per language', () => {
    const expectedLabels = {
      en: 'Jupiter Intelligence',
      fr: 'Intelligence Jupiter',
      es: 'Inteligencia Jupiter',
    };

    for (const lang of ['en', 'fr', 'es']) {
      const appRaw = readProjectFile(`resources/js/locales/${lang}/app.json`);
      const mirrorRaw = readProjectFile(`locals/${lang}.json`);
      expect(appRaw, `${lang} app.json and locals/${lang}.json must be byte-identical`).toBe(mirrorRaw);

      const parsed = JSON.parse(appRaw);
      expect(parsed.ai_model_label).toBe(expectedLabels[lang]);
      expect(parsed.ai_model_label).not.toMatch(/gemini/i);
    }
  });

  it('aiChat store increments scrollToBottomNonce synchronously in sendMessage() and strips environment from proactiveStatus', async () => {
    const store = useAiChat();

    expect(store.scrollToBottomNonce).toBe(0);
    expect(store.proactiveStatus).not.toHaveProperty('environment');

    // Verify merging server proactive status strips any environment field
    vi.spyOn(axios, 'get').mockResolvedValueOnce({
      data: {
        status: { enabled: true, effective_enabled: true, environment: 'production' },
        counts: { total: 0, unread: 0, critical: 0, warning: 0, info: 0 },
        alerts: [],
      },
    });
    await store.fetchProactiveAlerts(null, { silent: true });
    expect(store.proactiveStatus.enabled).toBe(true);
    expect(store.proactiveStatus).not.toHaveProperty('environment');

    // Mock fetch to hang briefly so we can verify synchronous nonce increment right after push
    let resolveFetch;
    const fetchPromise = new Promise((resolve) => {
      resolveFetch = resolve;
    });
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => fetchPromise);

    const sendPromise = store.sendMessage({ text: 'Show today production totals' });

    // Synchronous check BEFORE fetch resolves: userMsg + optimistic assistantMsg pushed & nonce incremented
    expect(store.currentMessages).toHaveLength(2);
    expect(store.currentMessages[0].role).toBe('user');
    expect(store.currentMessages[1].role).toBe('assistant');
    expect(store.currentMessages[1].isStreaming).toBe(true);
    expect(store.scrollToBottomNonce).toBe(1);
    expect(fetchSpy).toHaveBeenCalledTimes(1);

    // Resolve stream cleanly so sendPromise settles without error
    resolveFetch({
      ok: true,
      status: 200,
      headers: { get: () => 'text/event-stream' },
      body: {
        getReader: () => ({
          read: vi.fn().mockResolvedValueOnce({ done: true, value: undefined }),
        }),
      },
    });
    await sendPromise;

    // Second submit increments nonce again
    let resolveFetch2;
    const fetchPromise2 = new Promise((resolve) => {
      resolveFetch2 = resolve;
    });
    fetchSpy.mockImplementationOnce(() => fetchPromise2);

    const sendPromise2 = store.sendMessage({ text: 'Compare with yesterday' });
    expect(store.scrollToBottomNonce).toBe(2);

    resolveFetch2({
      ok: true,
      status: 200,
      headers: { get: () => 'text/event-stream' },
      body: {
        getReader: () => ({
          read: vi.fn().mockResolvedValueOnce({ done: true, value: undefined }),
        }),
      },
    });
    await sendPromise2;
  });

  it('aiChat store increments conversationOpenScrollNonce across uncached, already-loaded, widget-open, tab-return, and incognito-exit paths', async () => {
    const store = useAiChat();
    expect(store.conversationOpenScrollNonce).toBe(0);

    const axiosGetSpy = vi.spyOn(axios, 'get').mockImplementation((url) => {
      if (url === '/api/ai/conversations/10/messages') {
        return Promise.resolve({
          data: {
            conversation: { id: 10, thinking_mode: 'medium' },
            messages: [
              { id: 1, conversation_id: 10, role: 'user', content: 'First question' },
              { id: 2, conversation_id: 10, role: 'assistant', content: 'Latest answer' },
            ],
          },
        });
      }
      if (url === '/api/ai/conversations/11/messages') {
        return Promise.resolve({
          data: {
            conversation: { id: 11, thinking_mode: 'medium' },
            messages: [],
          },
        });
      }
      return Promise.resolve({ data: {} });
    });

    // 1. Uncached conversation open -> fetches messages and increments conversationOpenScrollNonce
    store.isOpen = true;
    await store.selectConversation(10);
    expect(store.activeConversationId).toBe(10);
    expect(store.loadingMessages).toBe(false);
    expect(store.messages).toHaveLength(2);
    expect(store.conversationOpenScrollNonce).toBe(1);
    const getCountAfterFirstSelect = axiosGetSpy.mock.calls.filter((c) => c[0] === '/api/ai/conversations/10/messages').length;
    expect(getCountAfterFirstSelect).toBe(1);

    // 2. Re-selecting already-loaded active conversation -> keeps loadingMessages=false (no skeleton flash), still refreshes & increments nonce!
    let sawLoadingTrueOnReopen = false;
    const stopWatch = (await import('vue')).watch(
      () => store.loadingMessages,
      (v) => { if (v) sawLoadingTrueOnReopen = true; },
      { flush: 'sync' }
    );
    await store.selectConversation(10);
    stopWatch();
    expect(sawLoadingTrueOnReopen).toBe(false);
    expect(store.loadingMessages).toBe(false);
    expect(store.conversationOpenScrollNonce).toBe(2);
    expect(axiosGetSpy.mock.calls.filter((c) => c[0] === '/api/ai/conversations/10/messages')).toHaveLength(2);

    // 3. Closing and reopening widget with active messages -> increments conversationOpenScrollNonce
    store.closeWidget();
    expect(store.isOpen).toBe(false);
    store.openWidget('chat');
    expect(store.isOpen).toBe(true);
    expect(store.conversationOpenScrollNonce).toBe(3);

    // Calling openWidget('chat') while ALREADY open on 'chat' does NOT yank scroll
    store.openWidget('chat');
    expect(store.conversationOpenScrollNonce).toBe(3);

    // 4. Switching away to triggers / proactive tab and returning to chat -> increments conversationOpenScrollNonce
    store.setActiveTab('triggers');
    expect(store.conversationOpenScrollNonce).toBe(3);
    store.setActiveTab('chat');
    expect(store.conversationOpenScrollNonce).toBe(4);

    store.setActiveTab('proactive');
    expect(store.conversationOpenScrollNonce).toBe(4);
    store.setActiveTab('chat');
    expect(store.conversationOpenScrollNonce).toBe(5);

    // 5. Entering and exiting incognito back to saved conversation -> increments conversationOpenScrollNonce on exit
    store.toggleIncognito();
    expect(store.incognito).toBe(true);
    expect(store.conversationOpenScrollNonce).toBe(5);
    store.toggleIncognito();
    expect(store.incognito).toBe(false);
    expect(store.conversationOpenScrollNonce).toBe(6);

    // 6. Opening an empty conversation does NOT increment conversationOpenScrollNonce
    await store.selectConversation(11);
    expect(store.messages).toHaveLength(0);
    expect(store.conversationOpenScrollNonce).toBe(6);

    // 7. Out-of-order concurrent selectConversation calls ignore stale response
    let resolveSlow;
    let resolveFast;
    axiosGetSpy.mockImplementation((url) => {
      if (url === '/api/ai/conversations/20/messages') {
        return new Promise((r) => { resolveSlow = r; });
      }
      if (url === '/api/ai/conversations/21/messages') {
        return new Promise((r) => { resolveFast = r; });
      }
      return Promise.resolve({ data: {} });
    });

    const pSlow = store.selectConversation(20);
    const pFast = store.selectConversation(21);
    resolveFast({
      data: {
        conversation: { id: 21 },
        messages: [{ id: 210, conversation_id: 21, role: 'assistant', content: 'Conv 21' }],
      },
    });
    await pFast;
    expect(store.activeConversationId).toBe(21);
    expect(store.messages[0].content).toBe('Conv 21');
    expect(store.conversationOpenScrollNonce).toBe(7);

    // Stale Conv 20 resolves later -> must be ignored without clobbering messages or incrementing nonce
    resolveSlow({
      data: {
        conversation: { id: 20 },
        messages: [{ id: 200, conversation_id: 20, role: 'assistant', content: 'Stale Conv 20' }],
      },
    });
    await pSlow;
    expect(store.activeConversationId).toBe(21);
    expect(store.messages[0].content).toBe('Conv 21');
    expect(store.conversationOpenScrollNonce).toBe(7);

    // 8. Session reset clears conversationOpenScrollNonce
    store.resetUserSessionState();
    expect(store.conversationOpenScrollNonce).toBe(0);
  });

  it('sendMessage invalidates in-flight selectConversation fetches and switches tab before incrementing scrollToBottomNonce without bumping conversationOpenScrollNonce', async () => {
    const store = useAiChat();
    store.isOpen = true;
    store.messages = [
      { id: 1, conversation_id: 5, role: 'user', content: 'Old message' },
    ];
    store.activeConversationId = 5;
    store.setActiveTab('triggers');
    const openNonceBeforeSend = store.conversationOpenScrollNonce;

    // Start a slow selectConversation(99) fetch so loadingMessages=true is in-flight
    let resolveSlowSelect;
    vi.spyOn(axios, 'get').mockImplementation((url) => {
      if (url === '/api/ai/conversations/99/messages') {
        return new Promise((resolve) => { resolveSlowSelect = resolve; });
      }
      return Promise.resolve({ data: { conversations: [] } });
    });
    const pendingSelect = store.selectConversation(99);
    expect(store.loadingMessages).toBe(true);

    // Move back to triggers tab while slow select is still in-flight, then submit a prompt
    store.setActiveTab('triggers');
    let resolveStream;
    vi.spyOn(globalThis, 'fetch').mockImplementationOnce(
      () => new Promise((resolve) => { resolveStream = resolve; })
    );

    const sendPromise = store.sendMessage({ text: 'Fresh streaming question' });

    // Synchronously: loadingMessages cleared, activeTab switched to 'chat', submit nonce bumped, open nonce untouched!
    expect(store.loadingMessages).toBe(false);
    expect(store.activeTab).toBe('chat');
    expect(store.scrollToBottomNonce).toBe(1);
    expect(store.conversationOpenScrollNonce).toBe(openNonceBeforeSend);
    expect(store.currentMessages.some((m) => m.content === 'Fresh streaming question')).toBe(true);

    // Stale slow selectConversation(99) resolves mid-stream -> must be discarded without wiping active stream!
    resolveSlowSelect({
      data: {
        conversation: { id: 99 },
        messages: [{ id: 990, conversation_id: 99, role: 'assistant', content: 'Stale conv 99' }],
      },
    });
    await pendingSelect;

    expect(store.currentMessages.some((m) => m.content === 'Fresh streaming question')).toBe(true);
    expect(store.currentMessages.some((m) => m.content === 'Stale conv 99')).toBe(false);
    expect(store.conversationOpenScrollNonce).toBe(openNonceBeforeSend);

    resolveStream({
      ok: true,
      status: 200,
      headers: { get: () => 'text/event-stream' },
      body: {
        getReader: () => ({
          read: vi.fn().mockResolvedValueOnce({ done: true, value: undefined }),
        }),
      },
    });
    await sendPromise;
  });

  it('AiAssistantWidget.vue wires smooth conversation-open scroll across loadingMessages, nonce, widget open, and tab switch without abrupt snapToBottom()', () => {
    const widgetSrc = readProjectFile('resources/js/components/ai/AiAssistantWidget.vue');
    expect(widgetSrc).toContain('requestConversationOpenScroll');
    expect(widgetSrc).toContain('store.conversationOpenScrollNonce');
    expect(widgetSrc).toMatch(/if\s*\(\s*loading\s*&&\s*!prevLoading\s*\)\s*\{\s*resetScrollState\(\);/);
    expect(widgetSrc).not.toContain('snapToBottom(');
  });
});
