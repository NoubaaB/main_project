const SW_VERSION = 'jupiter-pwa-9a-v1';
const STATIC_CACHE_NAME = 'jupiter-static-shell-9a-v1';

const PRECACHE_ASSETS = [
  '/offline.html',
  '/favicon.ico',
  '/js/manifest.json',
  '/css/main.css',
  '/css/vuetify.min.css',
  '/css/materialdesignicons.min.css',
  '/images/jupiter-logo.png',
  '/images/white-jupiter-logo.png',
  '/pwa-192x192.png',
  '/storage/icons/icon-72x72.png',
  '/storage/icons/icon-96x96.png',
  '/storage/icons/icon-128x128.png',
  '/storage/icons/icon-144x144.png',
  '/storage/icons/icon-152x152.png',
  '/storage/icons/icon-192x192.png',
  '/storage/icons/icon-384x384.png',
  '/storage/icons/icon-512x512.png',
];

const PRECACHE_ASSET_SET = new Set(PRECACHE_ASSETS);
const VITE_ASSET_PATTERN = /^\/build\/assets\/.+\.(js|css|woff2?|ttf|eot|svg|png|webp|ico)$/i;
const STATIC_FONT_PATTERN = /^(?:\/fonts?\/|\/css\/materialdesignicons).+\.(woff2?|ttf|eot)$/i;

function resolveUrl(inputUrl) {
  if (inputUrl instanceof URL) {
    return inputUrl;
  }
  const baseOrigin = (typeof self !== 'undefined' && self.location && self.location.origin)
    ? self.location.origin
    : 'https://localhost';
  return new URL(String(inputUrl), baseOrigin);
}

function requestHasAuthorizationHeader(request) {
  if (!request || !request.headers) {
    return false;
  }
  if (typeof request.headers.has === 'function') {
    return request.headers.has('Authorization') || request.headers.has('authorization');
  }
  if (typeof request.headers === 'object') {
    return Boolean(request.headers.Authorization || request.headers.authorization);
  }
  return false;
}

function hasUnsafeRawUrlEncoding(rawUrl) {
  if (typeof rawUrl !== 'string' || !rawUrl) {
    return false;
  }
  const lower = rawUrl.toLowerCase();
  if (
    lower.includes('..') ||
    lower.includes('\\') ||
    lower.includes('%2e') ||
    lower.includes('%2f') ||
    lower.includes('%5c') ||
    lower.includes('%00') ||
    lower.includes('%252e') ||
    lower.includes('%252f') ||
    lower.includes('%255c')
  ) {
    return true;
  }
  return false;
}

function hasUnsafePathTraversal(parsedUrl, rawUrl) {
  if (hasUnsafeRawUrlEncoding(rawUrl)) {
    return true;
  }
  if (!parsedUrl || typeof parsedUrl.pathname !== 'string') {
    return true;
  }

  const rawPath = parsedUrl.pathname;
  const lowerRawPath = rawPath.toLowerCase();

  if (
    lowerRawPath.includes('..') ||
    lowerRawPath.includes('\\') ||
    lowerRawPath.includes('%2e') ||
    lowerRawPath.includes('%2f') ||
    lowerRawPath.includes('%5c') ||
    lowerRawPath.includes('%00')
  ) {
    return true;
  }

  let decodedPath;
  try {
    decodedPath = decodeURIComponent(rawPath);
    if (/%[0-9a-f]{2}/i.test(decodedPath)) {
      decodedPath = decodeURIComponent(decodedPath);
    }
  } catch (e) {
    return true;
  }

  const lowerDecoded = decodedPath.toLowerCase();
  if (
    lowerDecoded.includes('..') ||
    lowerDecoded.includes('\\') ||
    lowerDecoded.includes('\0')
  ) {
    return true;
  }

  const segments = decodedPath.split('/');
  for (let i = 0; i < segments.length; i++) {
    if (segments[i] === '.' || segments[i] === '..') {
      return true;
    }
  }

  return false;
}

function isNeverCachePath(pathname, href) {
  const lowerPath = String(pathname || '').toLowerCase();
  const lowerHref = String(href || '').toLowerCase();

  if (
    lowerPath === '/api' ||
    lowerPath.startsWith('/api/') ||
    lowerPath === '/graphql' ||
    lowerPath.startsWith('/graphql/') ||
    lowerPath === '/sanctum' ||
    lowerPath.startsWith('/sanctum/') ||
    lowerPath === '/broadcasting' ||
    lowerPath.startsWith('/broadcasting/') ||
    lowerPath === '/up' ||
    lowerPath === '/version' ||
    lowerPath === '/manifest.json' ||
    lowerPath === '/service-worker.js' ||
    lowerPath === '/sw.js' ||
    lowerPath === '/build/manifest.json' ||
    lowerPath === '/sad_spa' ||
    lowerHref.includes('pusher') ||
    lowerHref.includes('sockjs')
  ) {
    return true;
  }

  if (lowerPath.startsWith('/storage/') && !PRECACHE_ASSET_SET.has(pathname)) {
    return true;
  }

  return false;
}

function isNeverCacheRequest(request, url) {
  const rawInputUrl = typeof url === 'string'
    ? url
    : (url && typeof url.href === 'string' ? url.href : (request && typeof request.url === 'string' ? request.url : ''));

  if (hasUnsafeRawUrlEncoding(request && request.url) || hasUnsafeRawUrlEncoding(rawInputUrl)) {
    return true;
  }

  let parsedUrl;
  try {
    parsedUrl = resolveUrl(url || (request && request.url));
  } catch (e) {
    return true;
  }

  if (parsedUrl.protocol !== 'http:' && parsedUrl.protocol !== 'https:') {
    return true;
  }

  if (request && request.method && String(request.method).toUpperCase() !== 'GET') {
    return true;
  }

  if (typeof self !== 'undefined' && self.location && self.location.origin && parsedUrl.origin !== self.location.origin) {
    return true;
  }

  if (request && request.mode === 'navigate') {
    return true;
  }

  if (requestHasAuthorizationHeader(request)) {
    return true;
  }

  if (hasUnsafePathTraversal(parsedUrl, rawInputUrl)) {
    return true;
  }

  const pathname = parsedUrl.pathname;
  if (isNeverCachePath(pathname, parsedUrl.href)) {
    return true;
  }

  try {
    const decodedPath = decodeURIComponent(pathname);
    if (isNeverCachePath(decodedPath, parsedUrl.href)) {
      return true;
    }
  } catch (e) {
    return true;
  }

  return false;
}

function isAllowlistedStaticAsset(url) {
  const rawInputUrl = typeof url === 'string'
    ? url
    : (url && typeof url.href === 'string' ? url.href : '');

  if (hasUnsafeRawUrlEncoding(rawInputUrl)) {
    return false;
  }

  let parsedUrl;
  try {
    parsedUrl = resolveUrl(url);
  } catch (e) {
    return false;
  }

  if (hasUnsafePathTraversal(parsedUrl, rawInputUrl) || isNeverCacheRequest(null, parsedUrl)) {
    return false;
  }

  const pathname = parsedUrl.pathname;
  let decodedPath;
  try {
    decodedPath = decodeURIComponent(pathname);
  } catch (e) {
    return false;
  }

  if (PRECACHE_ASSET_SET.has(pathname) && PRECACHE_ASSET_SET.has(decodedPath)) {
    return true;
  }

  if (
    VITE_ASSET_PATTERN.test(pathname) &&
    VITE_ASSET_PATTERN.test(decodedPath) &&
    decodedPath.startsWith('/build/assets/')
  ) {
    return true;
  }

  if (
    STATIC_FONT_PATTERN.test(pathname) &&
    STATIC_FONT_PATTERN.test(decodedPath) &&
    (decodedPath.startsWith('/font/') || decodedPath.startsWith('/fonts/') || decodedPath.startsWith('/css/materialdesignicons'))
  ) {
    return true;
  }

  return false;
}

function isCacheableStaticResponse(response) {
  if (!response || !response.ok || response.status !== 200) {
    return false;
  }

  if (response.type !== 'basic') {
    return false;
  }

  if (response.headers && typeof response.headers.get === 'function') {
    if (response.headers.get('Set-Cookie')) {
      return false;
    }
    const cacheControl = String(response.headers.get('Cache-Control') || '').toLowerCase();
    if (cacheControl.includes('no-store') || cacheControl.includes('private')) {
      return false;
    }
  }

  return true;
}

const swExportTarget = typeof self !== 'undefined'
  ? self
  : (typeof globalThis !== 'undefined' ? globalThis : null);

if (swExportTarget) {
  swExportTarget.SW_VERSION = SW_VERSION;
  swExportTarget.STATIC_CACHE_NAME = STATIC_CACHE_NAME;
  swExportTarget.PRECACHE_ASSETS = PRECACHE_ASSETS;
  swExportTarget.isNeverCacheRequest = isNeverCacheRequest;
  swExportTarget.isAllowlistedStaticAsset = isAllowlistedStaticAsset;
  swExportTarget.isCacheableStaticResponse = isCacheableStaticResponse;
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    SW_VERSION,
    STATIC_CACHE_NAME,
    PRECACHE_ASSETS,
    isNeverCacheRequest,
    isAllowlistedStaticAsset,
    isCacheableStaticResponse,
  };
}

if (typeof self !== 'undefined' && typeof self.addEventListener === 'function') {
  // Install Event: precache static shell only (NO automatic skipWaiting)
  self.addEventListener('install', (event) => {
    event.waitUntil(
      caches.open(STATIC_CACHE_NAME).then((cache) => {
        const baseOrigin = self.location && self.location.origin ? self.location.origin : '';
        const requests = PRECACHE_ASSETS.map((assetPath) => {
          if (typeof Request === 'function' && baseOrigin) {
            return new Request(new URL(assetPath, baseOrigin).href, { cache: 'reload' });
          }
          return assetPath;
        });
        return cache.addAll(requests);
      })
    );
  });

  // Activate Event: delete all obsolete/non-static caches and claim clients
  self.addEventListener('activate', (event) => {
    event.waitUntil(
      caches.keys().then((keys) => {
        return Promise.all(
          keys
            .filter((key) => key !== STATIC_CACHE_NAME)
            .map((key) => caches.delete(key))
        );
      }).then(() => {
        if (self.clients && typeof self.clients.claim === 'function') {
          return self.clients.claim();
        }
      })
    );
  });

  // Message Event: controlled SKIP_WAITING and CLEAR_USER_CACHES
  self.addEventListener('message', (event) => {
    const data = event && event.data;
    if (!data || typeof data !== 'object') {
      return;
    }

    if (data.type === 'SKIP_WAITING') {
      if (typeof self.skipWaiting === 'function') {
        self.skipWaiting();
      }
      return;
    }

    if (data.type === 'CLEAR_USER_CACHES') {
      const includeAll = Boolean(data.includeAll);
      const reply = (payload) => {
        if (event.ports && event.ports[0] && typeof event.ports[0].postMessage === 'function') {
          event.ports[0].postMessage(payload);
        } else if (event.source && typeof event.source.postMessage === 'function') {
          event.source.postMessage(payload);
        }
      };

      const cleanupPromise = caches.keys().then((keys) => {
        const targets = keys.filter((key) => includeAll || key !== STATIC_CACHE_NAME);
        return Promise.all(targets.map((key) => caches.delete(key))).then(() => {
          reply({
            type: 'USER_CACHES_CLEARED',
            cleared: targets,
            preservedStaticShell: !includeAll,
          });
        });
      }).catch((err) => {
        reply({
          type: 'USER_CACHES_CLEARED',
          cleared: [],
          error: err && err.message ? err.message : 'Cache cleanup failed',
        });
      });

      if (typeof event.waitUntil === 'function') {
        event.waitUntil(cleanupPromise);
      }
    }
  });

  // Fetch Event: strict allowlist-only caching, network-only APIs/HTML, generic offline shell fallback
  self.addEventListener('fetch', (event) => {
    const request = event && event.request;
    if (!request || !request.url) {
      return;
    }

    let url;
    try {
      url = resolveUrl(request.url);
    } catch (e) {
      return;
    }

    // Bypass non-http/https schemes (e.g. chrome-extension, ws/wss)
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
      return;
    }

    // Bypass non-GET requests completely (no SW wrapper on mutations/uploads)
    if (String(request.method || 'GET').toUpperCase() !== 'GET') {
      return;
    }

    // Bypass cross-origin requests completely
    if (self.location && self.location.origin && url.origin !== self.location.origin) {
      return;
    }

    // Navigation requests: network-only, falling back ONLY to generic unauthenticated /offline.html
    if (request.mode === 'navigate') {
      event.respondWith(
        fetch(request).catch(() => caches.match('/offline.html'))
      );
      return;
    }

    // Explicit never-cache endpoints/headers: bypass straight to network with zero caching
    if (isNeverCacheRequest(request, url)) {
      return;
    }

    // Explicit static allowlist only: cache-first with strict response validation
    if (isAllowlistedStaticAsset(url)) {
      event.respondWith(
        caches.match(request).then((cachedResponse) => {
          if (cachedResponse) {
            return cachedResponse;
          }
          return fetch(request).then((networkResponse) => {
            if (isCacheableStaticResponse(networkResponse)) {
              const cloned = networkResponse.clone();
              return caches.open(STATIC_CACHE_NAME).then((cache) => {
                return Promise.resolve(cache.put(request, cloned)).then(() => networkResponse);
              });
            }
            return networkResponse;
          });
        })
      );
      return;
    }

    // Any other same-origin GET: network-only WITHOUT caching (zero SWR / catch-all GET caching)
    event.respondWith(fetch(request));
  });

  // ─── Stage 6 Web Push Event Listener ───────────────────────────────
  self.addEventListener('push', (event) => {
    let payload = {};
    if (event.data) {
      try {
        payload = event.data.json();
      } catch (e) {
        const rawText = typeof event.data.text === 'function' ? event.data.text() : '';
        try {
          payload = rawText ? JSON.parse(rawText) : {};
        } catch (parseErr) {
          payload = {
            title: 'Jupiter Operations Alert',
            body: rawText || 'A new operational update is available in Jupiter ERP.',
          };
        }
      }
    }

    if (!payload || typeof payload !== 'object') {
      payload = {};
    }

    const rawData = (payload.data && typeof payload.data === 'object') ? payload.data : {};
    const alertUuid = rawData.alert_uuid || payload.alert_uuid || null;
    const severity = String(rawData.severity || payload.severity || 'info').toLowerCase();
    const type = rawData.type || payload.type || (alertUuid ? 'ai_change_alert' : 'erp_notification');
    const resolvedUrl = rawData.url || payload.url || (alertUuid ? `/?ai_alert=${encodeURIComponent(alertUuid)}` : '/');

    const title = payload.title || 'Jupiter Operations Alert';
    const isCritical = severity === 'critical';

    const options = {
      body: payload.body || 'A new operational update is available in your Alert Center. Open Jupiter ERP to view.',
      icon: payload.icon || '/pwa-192x192.png',
      badge: payload.badge || '/favicon.ico',
      tag: payload.tag || (alertUuid ? `ai-alert-${alertUuid}` : `jupiter-${Date.now()}`),
      renotify: payload.renotify !== undefined ? Boolean(payload.renotify) : true,
      requireInteraction: payload.requireInteraction !== undefined ? Boolean(payload.requireInteraction) : isCritical,
      vibrate: Array.isArray(payload.vibrate) ? payload.vibrate : [100, 50, 100],
      data: {
        ...rawData,
        url: resolvedUrl,
        alert_uuid: alertUuid,
        severity,
        type,
      },
      actions: Array.isArray(payload.actions) && payload.actions.length > 0
        ? payload.actions
        : [
            { action: 'open', title: 'Open' },
            { action: 'dismiss', title: 'Dismiss' },
          ],
    };

    event.waitUntil(
      self.registration.showNotification(title, options)
    );
  });

  // ─── Stage 6 Notification Click Event Listener ─────────────────────
  self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    if (event.action === 'dismiss') {
      return;
    }

    const notifData = (event.notification.data && typeof event.notification.data === 'object')
      ? event.notification.data
      : {};

    let resolvedUrl = new URL('/', self.location.origin);
    try {
      const candidate = notifData.url
        ? notifData.url
        : (notifData.alert_uuid ? `/?ai_alert=${encodeURIComponent(notifData.alert_uuid)}` : '/');
      const parsed = new URL(candidate, self.location.origin);
      if (parsed.origin === self.location.origin) {
        resolvedUrl = parsed;
      }
    } catch (e) {
      resolvedUrl = new URL('/', self.location.origin);
    }

    const alertUuid = notifData.alert_uuid || resolvedUrl.searchParams.get('ai_alert') || null;
    if (alertUuid && !resolvedUrl.searchParams.has('ai_alert')) {
      resolvedUrl.searchParams.set('ai_alert', alertUuid);
    }

    const targetHref = resolvedUrl.href;
    const targetRelative = `${resolvedUrl.pathname}${resolvedUrl.search}${resolvedUrl.hash}`;
    const isAiAlert = Boolean(alertUuid) || notifData.type === 'ai_change_alert' || notifData.type === 'ai_proactive_alert';

    event.waitUntil(
      clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
        for (let i = 0; i < windowClients.length; i++) {
          const client = windowClients[i];
          try {
            const clientOrigin = new URL(client.url).origin;
            if (clientOrigin !== self.location.origin) {
              continue;
            }
          } catch (e) {
            continue;
          }

          if ('focus' in client) {
            if (isAiAlert) {
              client.postMessage({
                type: 'OPEN_AI_ALERT',
                alert_uuid: alertUuid,
                url: targetRelative,
                notificationData: notifData,
              });
            } else {
              client.postMessage({
                type: 'NAVIGATE_TO',
                url: targetRelative,
                notificationData: notifData,
              });
            }
            return client.focus();
          }
        }

        if (clients.openWindow) {
          return clients.openWindow(targetHref);
        }
      })
    );
  });

  // ─── Stage 6 Push Subscription Change Listener ─────────────────────
  self.addEventListener('pushsubscriptionchange', (event) => {
    event.waitUntil(
      (async () => {
        let newSubscriptionJson = null;
        try {
          const appServerKey = event.oldSubscription?.options?.applicationServerKey || null;
          if (appServerKey && self.registration?.pushManager) {
            const resub = await self.registration.pushManager.subscribe({
              userVisibleOnly: true,
              applicationServerKey: appServerKey,
            });
            newSubscriptionJson = typeof resub.toJSON === 'function' ? resub.toJSON() : null;
          }
        } catch (e) {
          // Fallback: open client bridge will re-subscribe via WebPush store
        }

        const windowClients = await clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (let i = 0; i < windowClients.length; i++) {
          const client = windowClients[i];
          try {
            if (new URL(client.url).origin !== self.location.origin) {
              continue;
            }
            client.postMessage({
              type: 'RESUBSCRIBE_PUSH',
              subscription: newSubscriptionJson,
            });
          } catch (e) {
            // ignore invalid client URL
          }
        }
      })()
    );
  });
}
