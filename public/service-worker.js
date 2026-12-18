const CACHE_NAME = 'jupiter-shell-cache-v26';
const DYNAMIC_CACHE_NAME = 'jupiter-dynamic-cache-v26';

const PRECACHE_ASSETS = [
  '/js/manifest.json',
  '/css/main.css',
  '/css/vuetify.min.css',
  '/css/materialdesignicons.min.css',
  '/js/vue.global.js',
  '/js/vuetify.min.js',
  '/js/apexcharts.js',
  '/js/vue.esm-browser.js',
  '/js/vuetify.esm.js',
  '/images/jupiter-logo.png',
  '/images/white-jupiter-logo.png'
];

// Install Event
self.addEventListener('install', (event) => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      console.log('[Service Worker] Pre-caching offline shell');
      return cache.addAll(PRECACHE_ASSETS).catch((err) => {
        console.error('[Service Worker] Pre-cache failed', err);
      });
    })
  );
});

// Activate Event
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.map((key) => {
          if (key !== CACHE_NAME && key !== DYNAMIC_CACHE_NAME) {
            console.log('[Service Worker] Removing old cache', key);
            return caches.delete(key);
          }
        })
      );
    }).then(() => self.clients.claim())
  );
});

// Fetch Event
self.addEventListener('fetch', (event) => {
  const request = event.request;
  const url = new URL(request.url);

  // Bypass non-http/https schemes (e.g. chrome-extension, ws/wss)
  if (!request.url.startsWith('http')) {
    return;
  }

  // Rule 3 Bypass: WebSockets, Echo/Pusher, dynamic manifest, and API requests must always go to network (real-time sync)
  if (
    url.pathname.includes('/api/') ||
    url.pathname.includes('/broadcasting/') ||
    url.pathname.includes('/manifest.json') ||
    request.url.includes('pusher') ||
    request.url.includes('sockjs') ||
    request.method !== 'GET'
  ) {
    event.respondWith(fetch(request));
    return;
  }

  // Handle SPA routing: serve the index shell for navigation requests (HTML pages)
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(() => {
        return caches.match('/');
      })
    );
    return;
  }

  // Cache-First for Vite hashed assets, fonts, and static libraries
  const isViteAsset = url.pathname.includes('/build/assets/');
  const isFont = url.pathname.includes('/font/') || url.pathname.includes('/materialdesignicons') || url.pathname.endsWith('.woff2') || url.pathname.endsWith('.woff') || url.pathname.endsWith('.ttf');
  const isStaticLib = PRECACHE_ASSETS.includes(url.pathname);

  if (isViteAsset || isFont || isStaticLib) {
    event.respondWith(
      caches.match(request).then((cachedResponse) => {
        if (cachedResponse) {
          return cachedResponse;
        }
        return fetch(request).then((networkResponse) => {
          if (networkResponse && networkResponse.status === 200) {
            const cacheName = isStaticLib ? CACHE_NAME : DYNAMIC_CACHE_NAME;
            return caches.open(cacheName).then((cache) => {
              cache.put(request, networkResponse.clone());
              return networkResponse;
            });
          }
          return networkResponse;
        });
      })
    );
    return;
  }

  // Stale-While-Revalidate for other GET requests
  event.respondWith(
    caches.match(request).then((cachedResponse) => {
      const fetchPromise = fetch(request).then((networkResponse) => {
        if (networkResponse && networkResponse.status === 200) {
          return caches.open(DYNAMIC_CACHE_NAME).then((cache) => {
            cache.put(request, networkResponse.clone());
            return networkResponse;
          });
        }
        return networkResponse;
      }).catch(() => {
        // Suppress network errors for fetch requests when offline
      });

      return cachedResponse || fetchPromise;
    })
  );
});

// ─── Web Push Event Listener ───────────────────────────────────────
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

// ─── Notification Click Event Listener ─────────────────────────────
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

// ─── Push Subscription Change Listener ─────────────────────────────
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

