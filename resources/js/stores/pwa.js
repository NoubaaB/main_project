import { defineStore } from 'pinia';
import { useMain } from './Main';
import { useAuth } from './Auth';
import { useOnlineUsers } from './OnlineUsers';
import i18n from '@/plugins/i18n';

const INSTALL_DISMISSED_STORAGE_KEY = 'jupiter_pwa_install_dismissed_at';
const UPDATE_CHECK_THROTTLE_MS = 5 * 60 * 1000;

// ─── Early capture: beforeinstallprompt fires BEFORE Pinia initializes ───
let _earlyInstallPrompt = null;

if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    _earlyInstallPrompt = e;
  });
}

function readInstallDismissedFlag() {
  try {
    if (typeof localStorage === 'undefined') return false;
    return Boolean(localStorage.getItem(INSTALL_DISMISSED_STORAGE_KEY));
  } catch (_) {
    return false;
  }
}

function detectStandaloneMode() {
  if (typeof window === 'undefined') return false;
  try {
    return Boolean(
      window.matchMedia?.('(display-mode: standalone)')?.matches ||
      window.navigator?.standalone === true
    );
  } catch (_) {
    return false;
  }
}

function detectIosSafari() {
  if (typeof navigator === 'undefined') return false;
  const ua = navigator.userAgent || '';
  const isIos = /iPad|iPhone|iPod/i.test(ua) || (navigator.platform === 'MacIntel' && Number(navigator.maxTouchPoints || 0) > 1);
  const isSafari = /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|DuckDuckGo/i.test(ua);
  return isIos && isSafari;
}

function tSafe(key, fallback) {
  try {
    const val = i18n?.global?.t?.(key);
    if (val && val !== key) return val;
  } catch (_) {}
  return fallback || key;
}

export const usePwa = defineStore('pwa', {
  state: () => {
    const initiallyOnline = typeof navigator !== 'undefined' ? navigator.onLine !== false : true;
    const nowIso = new Date().toISOString();
    return {
      is_online: initiallyOnline,
      last_online_at: initiallyOnline ? nowIso : null,
      offline_since: initiallyOnline ? null : nowIso,

      install_prompt: null,
      is_installed: detectStandaloneMode(),
      install_dismissed: readInstallDismissedFlag(),

      sw_registration: null,
      waiting_worker: null,
      update_available: false,
      update_detected_at: null,
      update_dismissed: false,
      _applyingUpdate: false,
      _initialized: false,
      _swListenersBound: false,
      _controllerChangeBound: false,
      _lastUpdateCheckAt: 0,

      offlineMutationSnackbar: {
        show: false,
        title: '',
        message: '',
        method: '',
        url: '',
        timestamp: null,
        progress: 100,
        timer: null,
      },
    };
  },

  getters: {
    isInstallable: (state) => Boolean(state.install_prompt),
    deferred_prompt: (state) => state.install_prompt,
    is_offline: (state) => !state.is_online,
    needsIosHomeScreenPwa: () => detectIosSafari() && !detectStandaloneMode(),
    shouldShowInstallBanner(state) {
      if (state.is_installed || state.install_dismissed) return false;
      return Boolean(state.install_prompt) || (detectIosSafari() && !detectStandaloneMode());
    },
  },

  actions: {
    async init() {
      if (this._initialized) return;
      this._initialized = true;

      if (_earlyInstallPrompt) {
        this.install_prompt = _earlyInstallPrompt;
        _earlyInstallPrompt = null;
      }

      if (detectStandaloneMode()) {
        this.is_installed = true;
      }

      if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('online', () => this.handleConnectionChange(true));
        window.addEventListener('offline', () => this.handleConnectionChange(false));

        window.addEventListener('beforeinstallprompt', (e) => {
          e.preventDefault();
          this.install_prompt = e;
        });

        window.addEventListener('appinstalled', () => {
          this.is_installed = true;
          this.install_prompt = null;
        });
      }

      if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
        document.addEventListener('visibilitychange', () => {
          if (document.visibilityState === 'visible' && this.is_online) {
            const now = Date.now();
            if (now - this._lastUpdateCheckAt >= UPDATE_CHECK_THROTTLE_MS) {
              this.checkForUpdates().catch(() => {});
            }
          }
        });
      }

      await this.registerServiceWorker();
    },

    async registerServiceWorker() {
      if (typeof navigator === 'undefined' || !navigator.serviceWorker) {
        return null;
      }

      this._bindControllerChangeListener();

      if (typeof navigator.serviceWorker.register !== 'function') {
        return null;
      }

      try {
        const reg = await navigator.serviceWorker.register('/service-worker.js', {
          scope: '/',
          updateViaCache: 'none',
        });
        this._attachRegistrationListeners(reg);
        return reg;
      } catch (err) {
        console.warn('[PWA] Service Worker registration failed:', err);
        return null;
      }
    },

    _bindControllerChangeListener() {
      if (
        this._controllerChangeBound ||
        typeof navigator === 'undefined' ||
        !navigator.serviceWorker ||
        typeof navigator.serviceWorker.addEventListener !== 'function'
      ) {
        return;
      }

      this._controllerChangeBound = true;
      navigator.serviceWorker.addEventListener('controllerchange', () => {
        if (!this._applyingUpdate) {
          return;
        }
        this._applyingUpdate = false;
        this.update_available = false;
        this.waiting_worker = null;
        if (typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
          window.location.reload();
        }
      });
    },

    _attachRegistrationListeners(reg) {
      if (!reg) return;
      this.sw_registration = reg;

      if (reg.waiting) {
        this._markUpdateAvailable(reg.waiting);
      }

      if (this._swListenersBound || typeof reg.addEventListener !== 'function') {
        return;
      }
      this._swListenersBound = true;

      const watchInstalling = (worker) => {
        if (!worker || typeof worker.addEventListener !== 'function') return;
        worker.addEventListener('statechange', () => {
          const hasController = Boolean(typeof navigator !== 'undefined' && navigator.serviceWorker?.controller);
          if (worker.state === 'installed' && hasController) {
            this._markUpdateAvailable(reg.waiting || worker);
          }
        });
      };

      if (reg.installing) {
        watchInstalling(reg.installing);
      }

      reg.addEventListener('updatefound', () => {
        watchInstalling(reg.installing);
      });
    },

    _markUpdateAvailable(worker) {
      if (!worker) return;
      this.waiting_worker = worker;
      this.update_available = true;
      if (!this.update_detected_at) {
        this.update_detected_at = new Date().toISOString();
      }
      this.update_dismissed = false;
    },

    handleConnectionChange(isOnline) {
      const nextOnline = Boolean(isOnline);
      const wasOnline = this.is_online;
      this.is_online = nextOnline;

      const nowIso = new Date().toISOString();
      if (nextOnline) {
        this.last_online_at = nowIso;
        this.offline_since = null;
      } else {
        this.offline_since = this.offline_since || nowIso;
      }

      try {
        const main = useMain();
        main.snackbar = {
          show: true,
          message: nextOnline
            ? tSafe('pwa_online_desc', 'Connected to Jupiter server. Real-time sync resumed.')
            : tSafe('pwa_offline_desc', 'Offline mode is read-only. Changes cannot be saved until connectivity returns.'),
          color: nextOnline ? 'success' : 'warning',
          action_command: true,
          action_command_icon: nextOnline ? 'mdi-wifi' : 'mdi-wifi-off',
          action_command_icon_color: nextOnline ? '#4CAF50' : '#FF9800',
          action_command_text: nextOnline
            ? tSafe('pwa_online_desc', 'Connected to Jupiter server. Real-time sync resumed.')
            : tSafe('pwa_offline_desc', 'Offline mode is read-only. Changes cannot be saved until connectivity returns.'),
        };
      } catch (_) {}

      if (nextOnline && !wasOnline) {
        this._reconnectRealtimeIfAuthenticated();
        this.checkForUpdates().catch(() => {});
      }
    },

    _reconnectRealtimeIfAuthenticated() {
      try {
        const auth = useAuth();
        if (!auth?.is_auth) return;

        const pusher = typeof window !== 'undefined' ? window.Echo?.connector?.pusher : null;
        const connState = pusher?.connection?.state;
        if (pusher && connState !== 'connected' && connState !== 'connecting') {
          if (typeof pusher.connect === 'function') {
            pusher.connect();
          } else if (typeof pusher.connection?.connect === 'function') {
            pusher.connection.connect();
          }
        }

        const onlineUsers = useOnlineUsers();
        if (onlineUsers && !onlineUsers.isConnected && typeof onlineUsers.connect === 'function') {
          onlineUsers.connect();
        }
      } catch (err) {
        console.warn('[PWA] Safe Echo/Reverb reconnect failed:', err);
      }
    },

    recordApiConnectivitySuccess() {
      this.last_online_at = new Date().toISOString();
      if (!this.is_online && (typeof navigator === 'undefined' || navigator.onLine !== false)) {
        this.handleConnectionChange(true);
      }
    },

    async checkForUpdates() {
      const online = this.is_online && (typeof navigator === 'undefined' || navigator.onLine !== false);
      if (!online) {
        return { ok: false, offline: true, updateAvailable: this.update_available };
      }

      this._lastUpdateCheckAt = Date.now();
      try {
        if (this.sw_registration && typeof this.sw_registration.update === 'function') {
          await this.sw_registration.update();
          if (this.sw_registration.waiting) {
            this._markUpdateAvailable(this.sw_registration.waiting);
          }
        }
        return { ok: true, offline: false, updateAvailable: this.update_available };
      } catch (err) {
        return { ok: false, offline: false, error: err, updateAvailable: this.update_available };
      }
    },

    async applyUpdate() {
      this._bindControllerChangeListener();

      let waiting = this.waiting_worker || this.sw_registration?.waiting || null;
      if (!waiting && this.is_online && typeof this.sw_registration?.update === 'function') {
        try {
          await this.sw_registration.update();
          waiting = this.sw_registration?.waiting || null;
        } catch (_) {}
      }

      if (!waiting) {
        this.update_available = false;
        this.waiting_worker = null;
        this._applyingUpdate = false;
        return false;
      }

      this._applyingUpdate = true;
      if (typeof waiting.postMessage === 'function') {
        waiting.postMessage({ type: 'SKIP_WAITING' });
      }
      return true;
    },

    dismissUpdate() {
      this.update_dismissed = true;
    },

    dismissInstallBanner() {
      this.install_dismissed = true;
      try {
        if (typeof localStorage !== 'undefined') {
          localStorage.setItem(INSTALL_DISMISSED_STORAGE_KEY, new Date().toISOString());
        }
      } catch (_) {}
    },

    notifyOfflineMutationBlocked({ method = 'POST', url = '' } = {}) {
      if (this.offlineMutationSnackbar.timer) {
        try {
          clearInterval(this.offlineMutationSnackbar.timer);
        } catch (_) {}
        this.offlineMutationSnackbar.timer = null;
      }

      this.offlineMutationSnackbar.title = tSafe(
        'pwa_offline_mutation_blocked_title',
        'Action Blocked (Offline Read-Only Mode)'
      );
      this.offlineMutationSnackbar.message = tSafe(
        'pwa_offline_mutation_blocked',
        'Cannot save or modify data while offline. No offline write queue is used; reconnect and try again.'
      );
      this.offlineMutationSnackbar.method = String(method || 'POST').toUpperCase();
      this.offlineMutationSnackbar.url = String(url || '');
      this.offlineMutationSnackbar.timestamp = new Date().toISOString();
      this.offlineMutationSnackbar.progress = 100;
      this.offlineMutationSnackbar.show = true;

      if (typeof setInterval === 'function') {
        const start = Date.now();
        const duration = 7000;
        this.offlineMutationSnackbar.timer = setInterval(() => {
          const elapsed = Date.now() - start;
          const pct = Math.max(0, 100 - (elapsed / duration) * 100);
          this.offlineMutationSnackbar.progress = pct;
          if (pct <= 0) {
            this.closeOfflineMutationSnackbar();
          }
        }, 100);
      }
    },

    closeOfflineMutationSnackbar() {
      if (this.offlineMutationSnackbar.timer) {
        try {
          clearInterval(this.offlineMutationSnackbar.timer);
        } catch (_) {}
        this.offlineMutationSnackbar.timer = null;
      }
      this.offlineMutationSnackbar.show = false;
    },

    async triggerInstall() {
      if (!this.install_prompt) return null;

      this.install_prompt.prompt();
      const result = await this.install_prompt.userChoice;
      const outcome = result?.outcome;
      if (outcome === 'accepted') {
        this.is_installed = true;
      }
      this.install_prompt = null;
      return outcome || null;
    },
  },
});
