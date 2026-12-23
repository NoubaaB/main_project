import axios from 'axios';
import moment from 'moment';
import _ from 'lodash';
import { getActivePinia } from 'pinia';
import router from '@/router';
import i18n from '@/plugins/i18n';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { usePwa } from '@/stores/pwa';

if (typeof window !== 'undefined') {
  window.axios = axios;
  window.moment = moment;
  window._ = _;
}

axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

const MUTATING_HTTP_METHODS = new Set(['post', 'put', 'patch', 'delete']);
const AUTH_EXCLUDED_PATHS = ['/api/login', '/api/logout', '/api/register', '/api/auth/'];

let _interceptorsRegistered = false;
let _sessionExpiryHandlingPromise = null;

function tSafe(key, fallback) {
  try {
    const val = i18n?.global?.t?.(key);
    if (val && val !== key) return val;
  } catch (_) {}
  return fallback || key;
}

function extractRequestPathname(url) {
  const raw = String(url || '').trim();
  if (!raw) return '';
  try {
    const base = typeof window !== 'undefined' && window.location?.origin
      ? window.location.origin
      : 'http://localhost';
    return new URL(raw, base).pathname.toLowerCase();
  } catch (_) {
    return raw.split('?')[0].toLowerCase();
  }
}

function isLogoutUrl(url) {
  const path = extractRequestPathname(url);
  return path === '/api/logout' || path.endsWith('/api/logout');
}

function isAuthExcludedUrl(url) {
  const path = extractRequestPathname(url);
  if (!path) return false;
  return AUTH_EXCLUDED_PATHS.some((prefix) => path === prefix || path.startsWith(prefix));
}

async function handleUnauthorizedOrExpiredSession() {
  if (_sessionExpiryHandlingPromise) {
    return _sessionExpiryHandlingPromise;
  }

  _sessionExpiryHandlingPromise = (async () => {
    const piniaInstance = getActivePinia();
    if (piniaInstance) {
      try {
        const auth = useAuth(piniaInstance);
        if (typeof auth.handleSessionExpired === 'function') {
          await auth.handleSessionExpired();
        } else if (typeof auth.clearLocalAuth === 'function') {
          await auth.clearLocalAuth();
        }
      } catch (_) {}

      try {
        const main = useMain(piniaInstance);
        if (typeof main.add_snackbar === 'function') {
          main.add_snackbar({
            show: true,
            message: tSafe('pwa_session_expired_desc', 'Your session has expired. Please sign in again.'),
            color: 'warning',
          });
        }
      } catch (_) {}
    }

    try {
      const currentName = router?.currentRoute?.value?.name;
      if (currentName !== 'login' && currentName !== 'reset_password') {
        await router.push({ name: 'login' }).catch(() => {});
      }
    } catch (_) {}
  })().finally(() => {
    _sessionExpiryHandlingPromise = null;
  });

  return _sessionExpiryHandlingPromise;
}

export function setupAxiosInterceptors() {
  if (_interceptorsRegistered) return;
  _interceptorsRegistered = true;

  axios.interceptors.request.use(
    (config) => {
      const isOffline = typeof navigator !== 'undefined' && navigator.onLine === false;
      const method = String(config?.method || 'get').toLowerCase();
      const url = String(config?.url || '');

      if (isOffline && MUTATING_HTTP_METHODS.has(method) && !isLogoutUrl(url)) {
        const err = new Error(
          tSafe(
            'pwa_offline_mutation_blocked',
            'Cannot save or modify data while offline. No offline write queue is used; reconnect and try again.'
          )
        );
        err.isOfflineMutationBlocked = true;
        err.code = 'ERR_OFFLINE_READ_ONLY';
        err.config = config;

        try {
          const piniaInstance = getActivePinia();
          if (piniaInstance) {
            const pwa = usePwa(piniaInstance);
            if (typeof pwa?.notifyOfflineMutationBlocked === 'function') {
              pwa.notifyOfflineMutationBlocked({ method, url });
            }
          }
        } catch (_) {}

        return Promise.reject(err);
      }

      return config;
    },
    (error) => Promise.reject(error)
  );

  axios.interceptors.response.use(
    (response) => {
      try {
        const piniaInstance = getActivePinia();
        if (piniaInstance) {
          const pwa = usePwa(piniaInstance);
          if (typeof pwa?.recordApiConnectivitySuccess === 'function') {
            pwa.recordApiConnectivitySuccess();
          }
        }
      } catch (_) {}
      return response;
    },
    async (error) => {
      const status = Number(error?.response?.status || 0);
      const reqUrl = String(error?.config?.url || '');

      if ((status === 401 || status === 419) && !isAuthExcludedUrl(reqUrl)) {
        await handleUnauthorizedOrExpiredSession();
      }

      return Promise.reject(error);
    }
  );
}

setupAxiosInterceptors();
