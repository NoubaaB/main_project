import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const ROOT_DIR = process.cwd();

const {
  routerMock,
  i18nT,
  localStorageMap,
  sessionStorageMap,
} = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }

  const windowListeners = new Map();
  globalThis.window.addEventListener = (type, fn) => {
    if (!windowListeners.has(type)) windowListeners.set(type, new Set());
    windowListeners.get(type).add(fn);
  };
  globalThis.window.removeEventListener = (type, fn) => {
    windowListeners.get(type)?.delete(fn);
  };
  globalThis.window.__dispatchWindowEvent = (type, payload = {}) => {
    for (const fn of windowListeners.get(type) || []) {
      fn(payload);
    }
  };
  if (!globalThis.window.location || typeof globalThis.window.location.reload !== 'function') {
    globalThis.window.location = {
      origin: 'https://villamar.jupiter.local',
      pathname: '/',
      reload: vi.fn(),
    };
  }
  globalThis.window.matchMedia = vi.fn(() => ({ matches: false }));

  if (typeof globalThis.document === 'undefined') {
    globalThis.document = {
      visibilityState: 'visible',
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      createElement: () => ({ style: {}, content: {} }),
    };
  }

  const lMap = new Map();
  globalThis.localStorage = {
    getItem: (k) => (lMap.has(k) ? lMap.get(k) : null),
    setItem: (k, v) => lMap.set(k, String(v)),
    removeItem: (k) => lMap.delete(k),
    clear: () => lMap.clear(),
  };

  const sMap = new Map();
  globalThis.sessionStorage = {
    getItem: (k) => (sMap.has(k) ? sMap.get(k) : null),
    setItem: (k, v) => sMap.set(k, String(v)),
    removeItem: (k) => sMap.delete(k),
    clear: () => sMap.clear(),
    get length() {
      return sMap.size;
    },
  };

  if (typeof globalThis.navigator === 'undefined') {
    Object.defineProperty(globalThis, 'navigator', {
      value: {},
      writable: true,
      configurable: true,
    });
  }
  for (const [prop, val] of [
    ['onLine', true],
    ['userAgent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'],
    ['platform', 'Win32'],
    ['maxTouchPoints', 0],
    ['serviceWorker', undefined],
  ]) {
    Object.defineProperty(globalThis.navigator, prop, {
      value: val,
      writable: true,
      configurable: true,
    });
  }

  return {
    routerMock: {
      currentRoute: { value: { name: 'home' } },
      push: vi.fn(() => Promise.resolve()),
    },
    i18nT: (key) => key,
    localStorageMap: lMap,
    sessionStorageMap: sMap,
  };
});

vi.mock('@/router', () => ({
  default: routerMock,
}));

vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      locale: { value: 'en' },
      t: i18nT,
    },
  },
}));

vi.mock('@/echo.js', () => ({
  initSocket: vi.fn(),
  disconnectSocket: vi.fn(),
}));

import '@/bootstrap.js';
import { usePwa } from '@/stores/pwa.js';
import { useAuth } from '@/stores/Auth.js';
import { useMain } from '@/stores/Main.js';
import { useArchive } from '@/stores/Archive.js';
import { useAccountingFec } from '@/stores/AccountingFec.js';
import { useAiChat } from '@/stores/aiChat.js';
import { useNotificationCenter } from '@/stores/NotificationCenter.js';
import { useRecordIssues } from '@/stores/RecordIssues.js';
import { useDueInvoices } from '@/stores/DueInvoices.js';
import { useWebPush } from '@/stores/WebPush.js';
import { useOnlineUsers } from '@/stores/OnlineUsers.js';
import { clearAppCachesOnAuthBoundary } from '@/services/pwaCacheCleanup.js';

function createMockCacheStorage(initialEntries = {}) {
  const buckets = new Map();
  for (const [name, entries] of Object.entries(initialEntries)) {
    buckets.set(name, new Map(Object.entries(entries)));
  }

  const getBucket = (name) => {
    if (!buckets.has(name)) buckets.set(name, new Map());
    return buckets.get(name);
  };

  const api = {
    buckets,
    putCalls: [],
    addAllCalls: [],
    deletedKeys: [],
    open: vi.fn(async (name) => {
      const bucket = getBucket(name);
      return {
        addAll: vi.fn(async (reqs) => {
          api.addAllCalls.push({ name, reqs });
          for (const r of reqs) {
            const key = typeof r === 'string' ? r : new URL(r.url).pathname;
            bucket.set(key, { status: 200, ok: true, type: 'basic', url: key });
          }
        }),
        put: vi.fn(async (req, res) => {
          const key = typeof req === 'string' ? req : new URL(req.url).pathname;
          api.putCalls.push({ name, key, res });
          bucket.set(key, res);
        }),
      };
    }),
    keys: vi.fn(async () => Array.from(buckets.keys())),
    delete: vi.fn(async (name) => {
      api.deletedKeys.push(name);
      return buckets.delete(name);
    }),
    match: vi.fn(async (req) => {
      const rawKey = typeof req === 'string' ? req : req.url;
      let pathKey = rawKey;
      try {
        pathKey = new URL(rawKey, 'https://villamar.jupiter.local').pathname;
      } catch (_) {}
      for (const bucket of buckets.values()) {
        if (bucket.has(rawKey)) return bucket.get(rawKey);
        if (bucket.has(pathKey)) return bucket.get(pathKey);
      }
      return undefined;
    }),
  };

  return api;
}

function makeSwRequest(url, { method = 'GET', mode = 'cors', headers = {} } = {}) {
  const headerMap = new Map(
    Object.entries(headers).map(([k, v]) => [k.toLowerCase(), v])
  );
  return {
    url: url.startsWith('http') ? url : `https://villamar.jupiter.local${url}`,
    method,
    mode,
    headers: {
      has: (k) => headerMap.has(String(k).toLowerCase()),
      get: (k) => headerMap.get(String(k).toLowerCase()) ?? null,
    },
  };
}

function makeSwResponse({ status = 200, ok = status >= 200 && status < 300, type = 'basic', headers = {}, body = 'ok' } = {}) {
  const headerMap = new Map(
    Object.entries(headers).map(([k, v]) => [k.toLowerCase(), v])
  );
  const res = {
    status,
    ok,
    type,
    body,
    headers: {
      get: (k) => headerMap.get(String(k).toLowerCase()) ?? null,
      has: (k) => headerMap.has(String(k).toLowerCase()),
    },
    clone: () => makeSwResponse({ status, ok, type, headers, body }),
  };
  return res;
}

function loadServiceWorkerHarness({ initialCaches = {}, fetchImpl, windowClients = [] } = {}) {
  const swSource = fs.readFileSync(path.join(ROOT_DIR, 'public/service-worker.js'), 'utf8');
  const listeners = new Map();
  const mockCaches = createMockCacheStorage(initialCaches);
  const showNotificationSpy = vi.fn(async () => {});
  const openWindowSpy = vi.fn(async () => {});
  const skipWaitingSpy = vi.fn();
  const claimSpy = vi.fn(async () => {});
  const mockFetch = fetchImpl || vi.fn(async () => makeSwResponse());

  const selfObj = {
    location: { origin: 'https://villamar.jupiter.local' },
    addEventListener: (type, fn) => {
      if (!listeners.has(type)) listeners.set(type, []);
      listeners.get(type).push(fn);
    },
    skipWaiting: skipWaitingSpy,
    registration: {
      showNotification: showNotificationSpy,
      pushManager: {
        subscribe: vi.fn(async () => ({ toJSON: () => ({ endpoint: 'https://push.example/new' }) })),
      },
    },
    clients: {
      claim: claimSpy,
      matchAll: vi.fn(async () => windowClients),
      openWindow: openWindowSpy,
    },
  };

  const sandbox = {
    self: selfObj,
    caches: mockCaches,
    clients: selfObj.clients,
    fetch: mockFetch,
    Request: class MockRequest {
      constructor(url, opts = {}) {
        this.url = String(url);
        this.method = opts.method || 'GET';
        this.cache = opts.cache || 'default';
      }
    },
    URL,
    Set,
    Promise,
    Error,
    Object,
    String,
    Boolean,
    Array,
    Date,
    encodeURIComponent,
    console,
  };

  vm.runInNewContext(swSource, sandbox, { filename: 'public/service-worker.js' });

  async function dispatchLifecycle(type, extra = {}) {
    const fns = listeners.get(type) || [];
    const promises = [];
    const event = {
      ...extra,
      waitUntil: (p) => promises.push(Promise.resolve(p)),
    };
    for (const fn of fns) {
      fn(event);
    }
    await Promise.all(promises);
    return event;
  }

  async function dispatchFetch(request) {
    const fns = listeners.get('fetch') || [];
    let responded = false;
    let responsePromise = null;
    const event = {
      request,
      respondWith: (p) => {
        responded = true;
        responsePromise = Promise.resolve(p);
      },
    };
    for (const fn of fns) {
      fn(event);
    }
    return {
      responded,
      response: responded ? await responsePromise : undefined,
    };
  }

  return {
    self: selfObj,
    caches: mockCaches,
    fetch: mockFetch,
    skipWaitingSpy,
    claimSpy,
    showNotificationSpy,
    openWindowSpy,
    dispatchLifecycle,
    dispatchFetch,
  };
}

describe('Stage 9A Direct public/service-worker.js Execution Tests', () => {
  it('precaches only static PRECACHE_ASSETS on install and NEVER calls skipWaiting()', async () => {
    const sw = loadServiceWorkerHarness();
    await sw.dispatchLifecycle('install');

    expect(sw.skipWaitingSpy).not.toHaveBeenCalled();
    expect(sw.caches.addAllCalls).toHaveLength(1);
    const precachedPaths = sw.caches.addAllCalls[0].reqs.map((r) => new URL(r.url).pathname);

    expect(precachedPaths).toEqual(sw.self.PRECACHE_ASSETS);
    expect(precachedPaths).toContain('/offline.html');
    expect(precachedPaths).toContain('/favicon.ico');
    expect(precachedPaths).toContain('/pwa-192x192.png');
    expect(precachedPaths).toContain('/css/main.css');
    expect(precachedPaths).not.toContain('/');
    expect(precachedPaths).not.toContain('/api/me');
  });

  it('deletes legacy caches on activate while keeping jupiter-static-shell-9a-v1 and claims clients', async () => {
    const sw = loadServiceWorkerHarness({
      initialCaches: {
        'jupiter-dynamic-cache-v26': { '/api/charges': {} },
        'jupiter-shell-cache-v26': { '/': {} },
        'jupiter-static-shell-9a-v1': { '/offline.html': { status: 200 } },
      },
    });

    await sw.dispatchLifecycle('activate');

    expect(sw.caches.deletedKeys).toContain('jupiter-dynamic-cache-v26');
    expect(sw.caches.deletedKeys).toContain('jupiter-shell-cache-v26');
    expect(sw.caches.deletedKeys).not.toContain('jupiter-static-shell-9a-v1');
    expect(sw.caches.buckets.has('jupiter-static-shell-9a-v1')).toBe(true);
    expect(sw.claimSpy).toHaveBeenCalledTimes(1);
  });

  it('returns early without respondWith for mutating methods and cross-origin URLs', async () => {
    const sw = loadServiceWorkerHarness();

    for (const method of ['POST', 'PUT', 'PATCH', 'DELETE']) {
      const res = await sw.dispatchFetch(makeSwRequest('/api/charges', { method }));
      expect(res.responded).toBe(false);
    }

    const crossOrigin = await sw.dispatchFetch(
      makeSwRequest('https://fonts.googleapis.com/css2?family=Roboto', { method: 'GET' })
    );
    expect(crossOrigin.responded).toBe(false);
    expect(sw.fetch).not.toHaveBeenCalled();
  });

  it('NEVER caches protected API/auth/storage endpoints or non-cacheable responses', async () => {
    const neverCachedPaths = [
      '/api/me',
      '/api/login',
      '/api/logout',
      '/api/charges',
      '/api/accounting/fec/overview',
      '/api/audit-logs',
      '/api/ai-agent/chat',
      '/api/notifications',
      '/api/permissions',
      '/graphql',
      '/sanctum/csrf-cookie',
      '/broadcasting/auth',
      '/storage/chat_excels/secret.xlsx',
      '/storage/images/company/logo.png',
    ];

    const sw = loadServiceWorkerHarness();

    for (const p of neverCachedPaths) {
      const req = makeSwRequest(p);
      expect(sw.self.isNeverCacheRequest(req, req.url)).toBe(true);
      expect(sw.self.isAllowlistedStaticAsset(req.url)).toBe(false);

      const result = await sw.dispatchFetch(req);
      expect(result.responded).toBe(false);
    }

    // Response-level cacheability rejections on allowlisted static paths
    const sw2 = loadServiceWorkerHarness({
      fetchImpl: vi.fn()
        .mockResolvedValueOnce(makeSwResponse({ status: 200, headers: { 'Set-Cookie': 'sid=abc' } }))
        .mockResolvedValueOnce(makeSwResponse({ status: 200, headers: { 'Cache-Control': 'no-store' } }))
        .mockResolvedValueOnce(makeSwResponse({ status: 200, headers: { 'Cache-Control': 'private, max-age=60' } }))
        .mockResolvedValueOnce(makeSwResponse({ status: 500, ok: false }))
        .mockResolvedValueOnce(makeSwResponse({ status: 200, type: 'opaque' })),
    });

    for (let i = 0; i < 5; i++) {
      await sw2.dispatchFetch(makeSwRequest(`/build/assets/chunk-${i}.js`));
    }
    expect(sw2.caches.putCalls).toHaveLength(0);
  });

  it('never caches navigation requests and falls back exclusively to /offline.html on network failure', async () => {
    const offlineShell = { status: 200, body: '<html>Offline</html>' };
    const sw = loadServiceWorkerHarness({
      initialCaches: {
        'jupiter-static-shell-9a-v1': {
          '/offline.html': offlineShell,
        },
      },
      fetchImpl: vi.fn(async () => {
        throw new Error('Network unreachable');
      }),
    });

    for (const navPath of ['/', '/charges/list']) {
      const res = await sw.dispatchFetch(makeSwRequest(navPath, { mode: 'navigate' }));
      expect(res.responded).toBe(true);
      expect(res.response).toBe(offlineShell);
    }
    expect(sw.caches.putCalls).toHaveLength(0);
  });

  it('caches allowlisted Vite build assets on 200 basic response and passes through non-allowlisted GETs', async () => {
    const sw = loadServiceWorkerHarness({
      fetchImpl: vi.fn(async () => makeSwResponse({ status: 200, type: 'basic' })),
    });

    const assetRes = await sw.dispatchFetch(makeSwRequest('/build/assets/app-abc123.js'));
    expect(assetRes.responded).toBe(true);
    expect(assetRes.response.status).toBe(200);
    expect(sw.caches.putCalls).toHaveLength(1);
    expect(sw.caches.putCalls[0].key).toBe('/build/assets/app-abc123.js');

    // Non-allowlisted same-origin GET passes through without cache.put
    const otherRes = await sw.dispatchFetch(makeSwRequest('/custom-unlisted-endpoint'));
    expect(otherRes.responded).toBe(true);
    expect(sw.caches.putCalls).toHaveLength(1);
  });

  it('blocks and NEVER caches percent-encoded, double-encoded, backslash, null-byte, and malformed path traversal URLs while allowing valid build/font assets', async () => {
    const sw = loadServiceWorkerHarness({
      fetchImpl: vi.fn(async () => makeSwResponse({ status: 200, type: 'basic' })),
    });

    const traversalPaths = [
      '/build/assets/..%2f..%2fapi/me.js',
      '/build/assets/..%5c..%5capi/me.js',
      '/fonts/..%2f..%2fapi/me.woff2',
      '/build/assets/%2e%2e/api/me.js',
      '/build/assets/%252e%252e%252fapi/me.js',
      '/build/assets/%E0%A4%A.js',
      '/build/assets/..%00/api/me.js',
    ];

    for (const badPath of traversalPaths) {
      const req = makeSwRequest(badPath);
      expect(sw.self.isNeverCacheRequest(req, req.url), `Expected isNeverCacheRequest=true for ${badPath}`).toBe(true);
      expect(sw.self.isAllowlistedStaticAsset(req.url), `Expected isAllowlistedStaticAsset=false for ${badPath}`).toBe(false);

      const res = await sw.dispatchFetch(req);
      expect(res.responded, `Expected SW fetch bypass for ${badPath}`).toBe(false);
    }
    expect(sw.caches.putCalls).toHaveLength(0);

    for (const validAsset of ['/build/assets/app-BCfpkx_u.js', '/font/Poppins.woff2']) {
      const req = makeSwRequest(validAsset);
      expect(sw.self.isNeverCacheRequest(req, req.url), `Expected isNeverCacheRequest=false for ${validAsset}`).toBe(false);
      expect(sw.self.isAllowlistedStaticAsset(req.url), `Expected isAllowlistedStaticAsset=true for ${validAsset}`).toBe(true);

      const res = await sw.dispatchFetch(req);
      expect(res.responded).toBe(true);
      expect(res.response.status).toBe(200);
    }
    expect(sw.caches.putCalls.map((c) => c.key)).toEqual([
      '/build/assets/app-BCfpkx_u.js',
      '/font/Poppins.woff2',
    ]);
  });

  it('handles SKIP_WAITING and CLEAR_USER_CACHES messages properly', async () => {
    const sw = loadServiceWorkerHarness({
      initialCaches: {
        'jupiter-static-shell-9a-v1': { '/offline.html': {} },
        'legacy-user-cache': { '/secret': {} },
      },
    });

    await sw.dispatchLifecycle('message', { data: { type: 'SKIP_WAITING' } });
    expect(sw.skipWaitingSpy).toHaveBeenCalledTimes(1);

    const portReplySpy = vi.fn();
    await sw.dispatchLifecycle('message', {
      data: { type: 'CLEAR_USER_CACHES' },
      ports: [{ postMessage: portReplySpy }],
    });

    expect(sw.caches.buckets.has('legacy-user-cache')).toBe(false);
    expect(sw.caches.buckets.has('jupiter-static-shell-9a-v1')).toBe(true);
    expect(portReplySpy).toHaveBeenCalledWith(
      expect.objectContaining({
        type: 'USER_CACHES_CLEARED',
        preservedStaticShell: true,
      })
    );
  });

  it('preserves Stage 6 Web Push push & notificationclick behavior with /pwa-192x192.png & /favicon.ico fallbacks', async () => {
    const postMessageSpy = vi.fn();
    const focusSpy = vi.fn(async () => {});
    const sw = loadServiceWorkerHarness({
      windowClients: [
        {
          url: 'https://villamar.jupiter.local/dashboard',
          focus: focusSpy,
          postMessage: postMessageSpy,
        },
      ],
    });

    await sw.dispatchLifecycle('push', {
      data: {
        json: () => ({
          title: 'Alert Title',
          body: 'Safe generic body',
          data: { alert_uuid: 'uuid-123', severity: 'critical' },
        }),
      },
    });

    expect(sw.showNotificationSpy).toHaveBeenCalledWith(
      'Alert Title',
      expect.objectContaining({
        icon: '/pwa-192x192.png',
        badge: '/favicon.ico',
        requireInteraction: true,
      })
    );

    const closeSpy = vi.fn();
    await sw.dispatchLifecycle('notificationclick', {
      action: 'open',
      notification: {
        close: closeSpy,
        data: { alert_uuid: 'uuid-123', type: 'ai_change_alert', url: '/?ai_alert=uuid-123' },
      },
    });

    expect(closeSpy).toHaveBeenCalledTimes(1);
    expect(postMessageSpy).toHaveBeenCalledWith(
      expect.objectContaining({
        type: 'OPEN_AI_ALERT',
        alert_uuid: 'uuid-123',
      })
    );

    postMessageSpy.mockClear();
    await sw.dispatchLifecycle('notificationclick', {
      action: 'open',
      notification: {
        close: closeSpy,
        data: { type: 'erp_notification', url: '/charges/view_charge/42' },
      },
    });

    expect(postMessageSpy).toHaveBeenCalledWith(
      expect.objectContaining({
        type: 'NAVIGATE_TO',
        url: '/charges/view_charge/42',
      })
    );
  });
});

describe('Stage 9A Frontend PWA, Offline Mutation Guard & Auth Cache Cleanup', () => {
  const defaultAdapter = axios.defaults.adapter;

  beforeEach(() => {
    setActivePinia(createPinia());
    localStorageMap.clear();
    sessionStorageMap.clear();
    Object.defineProperty(globalThis.navigator, 'onLine', {
      value: true,
      writable: true,
      configurable: true,
    });
    routerMock.currentRoute.value = { name: 'home' };
    routerMock.push.mockClear();
    globalThis.window.location.reload = vi.fn();
    axios.defaults.adapter = defaultAdapter;
    delete globalThis.window.Echo;
    Object.defineProperty(globalThis.navigator, 'serviceWorker', {
      value: undefined,
      writable: true,
      configurable: true,
    });
    delete globalThis.caches;
  });

  afterEach(() => {
    axios.defaults.adapter = defaultAdapter;
    vi.restoreAllMocks();
  });

  it('tracks online/offline timestamps, reconnects Echo/Reverb on offline->online when authenticated, and checks offline updates safely', async () => {
    const pwa = usePwa();
    const auth = useAuth();
    const onlineUsers = useOnlineUsers();
    const pusherConnectSpy = vi.fn();
    const onlineConnectSpy = vi.spyOn(onlineUsers, 'connect').mockImplementation(() => {});

    globalThis.window.Echo = {
      connector: {
        pusher: {
          connection: { state: 'disconnected' },
          connect: pusherConnectSpy,
        },
      },
    };
    auth.user = { id: 10, name: 'Test User' };

    pwa.handleConnectionChange(false);
    expect(pwa.is_online).toBe(false);
    expect(pwa.is_offline).toBe(true);
    expect(pwa.offline_since).toBeTruthy();

    // Offline checkForUpdates returns offline: true without pretending up-to-date
    const offlineCheck = await pwa.checkForUpdates();
    expect(offlineCheck).toEqual(expect.objectContaining({ ok: false, offline: true }));

    pwa.handleConnectionChange(true);
    expect(pwa.is_online).toBe(true);
    expect(pwa.offline_since).toBeNull();
    expect(pwa.last_online_at).toBeTruthy();
    expect(pusherConnectSpy).toHaveBeenCalledTimes(1);
    expect(onlineConnectSpy).toHaveBeenCalledTimes(1);
  });

  it('manages controlled SW updates with dismissUpdate, null waiting guard, and _applyingUpdate multi-tab protection', async () => {
    const swListeners = new Map();
    const regListeners = new Map();
    const waitingWorker = { postMessage: vi.fn() };
    const installingWorker = {
      state: 'installing',
      addEventListener: vi.fn((ev, cb) => {
        if (ev === 'statechange') installingWorker._cb = cb;
      }),
    };

    const mockReg = {
      waiting: null,
      installing: null,
      update: vi.fn(async () => {}),
      addEventListener: vi.fn((ev, cb) => {
        regListeners.set(ev, cb);
      }),
    };

    Object.defineProperty(globalThis.navigator, 'serviceWorker', {
      value: {
        controller: { postMessage: vi.fn() },
        register: vi.fn(async () => mockReg),
        addEventListener: vi.fn((ev, cb) => {
          swListeners.set(ev, cb);
        }),
      },
      writable: true,
      configurable: true,
    });

    const pwa = usePwa();
    await pwa.registerServiceWorker();

    // Simulate updatefound -> installing -> installed while controller exists
    mockReg.installing = installingWorker;
    mockReg.waiting = waitingWorker;
    regListeners.get('updatefound')();
    installingWorker.state = 'installed';
    installingWorker._cb();

    expect(pwa.update_available).toBe(true);
    expect(pwa.update_detected_at).toBeTruthy();
    expect(pwa.waiting_worker).toStrictEqual(waitingWorker);

    // Dismissing preserves update_available so SystemBar/About indicator stays visible
    pwa.dismissUpdate();
    expect(pwa.update_dismissed).toBe(true);
    expect(pwa.update_available).toBe(true);

    // Multi-tab guard: controllerchange from another tab while _applyingUpdate === false MUST NOT reload
    swListeners.get('controllerchange')();
    expect(globalThis.window.location.reload).not.toHaveBeenCalled();

    // applyUpdate sets _applyingUpdate, posts SKIP_WAITING, and reloads on controllerchange
    const applied = await pwa.applyUpdate();
    expect(applied).toBe(true);
    expect(waitingWorker.postMessage).toHaveBeenCalledWith({ type: 'SKIP_WAITING' });
    swListeners.get('controllerchange')();
    expect(globalThis.window.location.reload).toHaveBeenCalledTimes(1);

    // reg.waiting === null case clears stale state and returns false without reloading
    globalThis.window.location.reload.mockClear();
    mockReg.waiting = null;
    pwa.waiting_worker = null;
    pwa.update_available = true;
    const appliedWhenNull = await pwa.applyUpdate();
    expect(appliedWhenNull).toBe(false);
    expect(pwa.update_available).toBe(false);
    expect(globalThis.window.location.reload).not.toHaveBeenCalled();
  });

  it('blocks offline POST/PUT/PATCH/DELETE with ERR_OFFLINE_READ_ONLY without queuing while allowing /api/logout', async () => {
    const adapterSpy = vi.fn(async (config) => ({ status: 200, data: { ok: true }, config }));
    axios.defaults.adapter = adapterSpy;

    Object.defineProperty(globalThis.navigator, 'onLine', {
      value: false,
      writable: true,
      configurable: true,
    });

    const pwa = usePwa();
    for (const method of ['post', 'put', 'patch', 'delete']) {
      await expect(axios[method]('/api/charges', { amount: 100 })).rejects.toMatchObject({
        isOfflineMutationBlocked: true,
        code: 'ERR_OFFLINE_READ_ONLY',
      });
    }
    expect(adapterSpy).not.toHaveBeenCalled();
    expect(pwa.offlineMutationSnackbar.show).toBe(true);

    // /api/logout MUST NOT be blocked offline
    const logoutRes = await axios.post('/api/logout');
    expect(logoutRes.status).toBe(200);
    expect(adapterSpy).toHaveBeenCalledTimes(1);
  });

  it('handles HTTP 401 and 419 once (deduplicated), clears caches, and excludes /api/login & /api/logout', async () => {
    const auth = useAuth();
    const sessionSpy = vi.spyOn(auth, 'handleSessionExpired').mockResolvedValue();

    // Concurrent 401s deduplicate into a single handleSessionExpired call
    axios.defaults.adapter = vi.fn(async (config) => {
      const err = new Error('Unauthorized');
      err.config = config;
      err.response = { status: 401, data: { message: 'Unauthenticated' } };
      throw err;
    });

    await Promise.allSettled([
      axios.get('/api/charges'),
      axios.get('/api/me'),
    ]);
    expect(sessionSpy).toHaveBeenCalledTimes(1);
    expect(routerMock.push).toHaveBeenCalledWith({ name: 'login' });

    // 419 also triggers session expiry
    sessionSpy.mockClear();
    routerMock.push.mockClear();
    axios.defaults.adapter = vi.fn(async (config) => {
      const err = new Error('CSRF token mismatch');
      err.config = config;
      err.response = { status: 419, data: {} };
      throw err;
    });
    await expect(axios.get('/api/shippings')).rejects.toBeDefined();
    expect(sessionSpy).toHaveBeenCalledTimes(1);

    // /api/login and /api/logout 401s must NOT trigger session expiry loop
    sessionSpy.mockClear();
    await expect(axios.post('/api/login', {})).rejects.toBeDefined();
    await expect(axios.post('/api/logout', {})).rejects.toBeDefined();
    expect(sessionSpy).not.toHaveBeenCalled();
  });

  it('clears tokens, sessionStorage drafts, sensitive Pinia stores, SW user caches on logout, account switch, and 401/419', async () => {
    const swPostMessage = vi.fn();
    Object.defineProperty(globalThis.navigator, 'serviceWorker', {
      value: {
        controller: { postMessage: swPostMessage },
        getRegistration: vi.fn(async () => ({ active: { postMessage: swPostMessage } })),
      },
      writable: true,
      configurable: true,
    });
    const mockCaches = createMockCacheStorage({
      'jupiter-static-shell-9a-v1': { '/offline.html': {} },
      'jupiter-dynamic-cache-v26': { '/api/charges': {} },
    });
    globalThis.caches = mockCaches;

    const auth = useAuth();
    const archive = useArchive();
    const fec = useAccountingFec();
    const aiChat = useAiChat();
    const notifCenter = useNotificationCenter();
    const recordIssues = useRecordIssues();
    const dueInvoices = useDueInvoices();
    const webPush = useWebPush();

    const seedSensitiveState = () => {
      localStorage.setItem('token', 'secret-bearer-token');
      localStorage.setItem('theme', 'dark'); // non-PII UI preference preserved
      sessionStorage.setItem('villamar_home_overview_v2', JSON.stringify({ revenue: 99999 }));
      sessionStorage.setItem('pinia_charge_draft', JSON.stringify({ total_price: 5000 }));
      axios.defaults.headers.common.Authorization = 'Bearer secret-bearer-token';

      auth.user = { id: 10, name: 'User A' };
      auth.token = 'secret-bearer-token';
      auth.supplier.list = [{ id: 1, name: 'Supplier Secret' }];
      archive.charges = [{ id: 1, total_price: 1200 }];
      fec.overview = { total: 500 };
      fec.overviewByYear = { 2026: { data: {} } };
      aiChat.resetUserSessionState = vi.fn();
      notifCenter.notifications = [{ id: 99 }];
      notifCenter.unreadCount = 3;
      recordIssues.unresolvedIssues = [{ id: 5 }];
      recordIssues.unresolvedCount = 1;
      dueInvoices.resetOnLogout = vi.fn();
      webPush.devices = [{ id: 1 }];
      webPush.isSubscribed = true;
    };

    // 1. Direct clearAppCachesOnAuthBoundary / Auth.logout()
    seedSensitiveState();
    axios.defaults.adapter = vi.fn(async (config) => ({ status: 200, data: {}, config }));
    await auth.logout();

    expect(localStorage.getItem('token')).toBeNull();
    expect(localStorage.getItem('theme')).toBe('dark');
    expect(sessionStorage.getItem('villamar_home_overview_v2')).toBeNull();
    expect(sessionStorage.getItem('pinia_charge_draft')).toBeNull();
    expect(axios.defaults.headers.common.Authorization).toBeUndefined();
    expect(auth.user).toBeNull();
    expect(auth.supplier.list).toEqual([]);
    expect(archive.charges).toEqual([]);
    expect(fec.overview).toBeNull();
    expect(fec.overviewByYear).toEqual({});
    expect(aiChat.resetUserSessionState).toHaveBeenCalledTimes(1);
    expect(notifCenter.notifications).toEqual([]);
    expect(notifCenter.unreadCount).toBe(0);
    expect(recordIssues.unresolvedIssues).toEqual([]);
    expect(dueInvoices.resetOnLogout).toHaveBeenCalledTimes(1);
    expect(webPush.devices).toEqual([]);
    expect(webPush.isSubscribed).toBe(false);
    expect(swPostMessage).toHaveBeenCalledWith(expect.objectContaining({ type: 'CLEAR_USER_CACHES' }));
    expect(mockCaches.buckets.has('jupiter-dynamic-cache-v26')).toBe(false);
    expect(mockCaches.buckets.has('jupiter-static-shell-9a-v1')).toBe(true);

    // 2. Account switch in Auth.login() clears User A state before User B
    seedSensitiveState();
    axios.defaults.adapter = vi.fn(async (config) => ({
      status: 201,
      config,
      data: {
        token: 'user-b-token',
        user: { id: 20, name: 'User B' },
        suppliers: [{ id: 2, name: 'User B Supplier' }],
        ships: [], fish_types: [], fish_families: [], package_types: [], guano_types: [],
        warehouses: [], charge_categories: [], shipping_categories: [], clients: [],
        fisheries: [], origins: [], formulas: [], trucks: [],
      },
    }));

    await auth.login({ email: 'userb@test.com', password: 'password' });
    expect(auth.user.id).toBe(20);
    expect(auth.token).toBe('user-b-token');
    expect(sessionStorage.getItem('villamar_home_overview_v2')).toBeNull();
    expect(sessionStorage.getItem('pinia_charge_draft')).toBeNull();
    expect(fec.overview).toBeNull();

    // 3. handleSessionExpired() (401/419) runs full boundary cleanup
    sessionStorage.setItem('pinia_charge_draft', 'stale-draft');
    await auth.handleSessionExpired();
    expect(auth.user).toBeNull();
    expect(localStorage.getItem('token')).toBeNull();
    expect(sessionStorage.getItem('pinia_charge_draft')).toBeNull();

    // Ensure clearAppCachesOnAuthBoundary export works standalone
    await expect(clearAppCachesOnAuthBoundary()).resolves.toBeUndefined();
  });

  it('passes static source inspection: zero info colors in Stage 9A Vue components and zero BackgroundSync queues', () => {
    const vueFiles = [
      'resources/js/components/pwa/PwaStatusBanner.vue',
      'resources/js/components/schema/SystemBar.vue',
      'resources/js/components/schema/AboutAppDialog.vue',
      'resources/js/components/schema/NavigationDrawer.vue',
    ];

    for (const relPath of vueFiles) {
      const content = fs.readFileSync(path.join(ROOT_DIR, relPath), 'utf8');
      expect(content, `${relPath} must not contain color="info"`).not.toMatch(/color\s*=\s*["']info["']/);
      expect(content, `${relPath} must not contain text-info`).not.toContain('text-info');
      expect(content, `${relPath} must not contain type="info"`).not.toMatch(/type\s*=\s*["']info["']/);
      expect(content, `${relPath} must not contain color: 'info'`).not.toMatch(/color\s*:\s*["']info["']/);
    }

    const swContent = fs.readFileSync(path.join(ROOT_DIR, 'public/service-worker.js'), 'utf8');
    const pwaStoreContent = fs.readFileSync(path.join(ROOT_DIR, 'resources/js/stores/pwa.js'), 'utf8');

    for (const [label, content] of [
      ['public/service-worker.js', swContent],
      ['resources/js/stores/pwa.js', pwaStoreContent],
    ]) {
      expect(content, `${label} must not use BackgroundSync`).not.toMatch(/BackgroundSync/i);
      expect(content, `${label} must not register sync listener`).not.toMatch(/addEventListener\(\s*['"]sync['"]/);
      expect(content, `${label} must not use SyncManager`).not.toContain('SyncManager');
    }
  });
});
