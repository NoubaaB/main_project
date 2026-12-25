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
        role: { name: 'Operator', permissions: ['ai_prompt.view'] },
      },
      token: 'test-token',
      isSuperAdmin: false,
      canSelectAIModel: false,
      canViewAIThinking: false,
      canViewAISql: false,
      canExecuteAiMutations: false,
      hasPermission: vi.fn((p) => p === 'ai_prompt.view'),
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
});
