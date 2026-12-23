import axios from 'axios';
import { getActivePinia } from 'pinia';
import { useAuth } from '@/stores/Auth';
import { useArchive } from '@/stores/Archive';
import { useAccountingFec } from '@/stores/AccountingFec';
import { useAiChat } from '@/stores/aiChat';
import { useNotificationCenter } from '@/stores/NotificationCenter';
import { useRecordIssues } from '@/stores/RecordIssues';
import { useDueInvoices } from '@/stores/DueInvoices';
import { useWebPush } from '@/stores/WebPush';
import { useOnlineUsers } from '@/stores/OnlineUsers';
import { useKpiDashboard } from '@/stores/KpiDashboard';
import { useAuditLogs } from '@/stores/AuditLogs';

export const STATIC_CACHE_ALLOWLIST = Object.freeze([
  'jupiter-static-shell-9a-v1',
]);

const AUTH_REFERENCE_LIST_KEYS = [
  'supplier',
  'ship',
  'fish_type',
  'fish_family',
  'package_type',
  'guano_type',
  'warehouse',
  'fishery',
  'origin',
  'charge_category',
  'sell_category',
  'client',
  'formula',
  'truck',
  'fish_process_type',
  'production_category',
  'detail_charge_category',
  'detail_sell_category',
  'detail_production_category',
  'detail_inventory_category',
  'warehouse_transfer_category',
];

function resetAuthStoreState(auth) {
  if (!auth) return;
  auth.user = null;
  auth.token = null;

  for (const key of AUTH_REFERENCE_LIST_KEYS) {
    if (auth[key] && Array.isArray(auth[key].list)) {
      auth[key].list = [];
    }
  }

  if (auth.role_store && Array.isArray(auth.role_store.list)) {
    auth.role_store.list = [];
  }

  if (auth.custom_chart) {
    if (Array.isArray(auth.custom_chart.list)) {
      auth.custom_chart.list = [];
    }
    if ('chartDataCache' in auth.custom_chart) {
      auth.custom_chart.chartDataCache = {};
    }
  }

  if (auth.static_charge && Array.isArray(auth.static_charge.list)) {
    auth.static_charge.list = [];
  }

  if (auth.company_settings) {
    if ('settings' in auth.company_settings) {
      auth.company_settings.settings = {};
    }
    if ('fiscalContextData' in auth.company_settings) {
      auth.company_settings.fiscalContextData = null;
    }
    if ('moroccanCitiesList' in auth.company_settings) {
      auth.company_settings.moroccanCitiesList = [];
    }
  }
}

function resetArchiveStoreState(archive) {
  if (!archive) return;
  archive.charges = [];
  archive.shippings = [];
  archive.productions = [];
  archive._userId = null;
}

function resetAccountingFecState(accountingFec) {
  if (!accountingFec) return;
  if (typeof accountingFec.invalidateYearCache === 'function') {
    accountingFec.invalidateYearCache();
  } else {
    accountingFec.overviewByYear = {};
    accountingFec.entriesCache = {};
    accountingFec.mappingsByYear = {};
  }
  accountingFec.overview = null;
  accountingFec.entries = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 0,
  };
  accountingFec.journals = [];
  accountingFec.accounts = [];
  accountingFec.accountsLoaded = false;
  accountingFec.accountsSeq = null;
  accountingFec.mappings = [];
  accountingFec.allRequiredConfirmed = false;
  accountingFec.settings = null;
  accountingFec.settingsLoaded = false;
  accountingFec.settingsSeq = null;
  accountingFec.lastExportError = null;
  accountingFec.lastBackfillReport = null;
  accountingFec.lastOpeningReport = null;
}

function resetNotificationCenterState(notifCenter) {
  if (!notifCenter) return;
  notifCenter.notifications = [];
  notifCenter.unreadCount = 0;
  notifCenter.hasMore = true;
  notifCenter.currentPage = 1;
}

function resetRecordIssuesState(recordIssues) {
  if (!recordIssues) return;
  if (recordIssues.summarySnackbar?.timer) {
    try {
      clearInterval(recordIssues.summarySnackbar.timer);
    } catch (_) {}
    recordIssues.summarySnackbar.timer = null;
  }
  recordIssues.unresolvedIssues = [];
  recordIssues.unresolvedCount = 0;
  recordIssues.myBonsCount = 0;
  recordIssues.reportedCount = 0;
  recordIssues.totalOpen = 0;
  recordIssues.byModule = { Charge: 0, Production: 0, Shipping: 0 };
  recordIssues.dialogOpen = false;
  if (recordIssues.bannerSnackbar) {
    recordIssues.bannerSnackbar.show = false;
  }
  if (recordIssues.summarySnackbar) {
    recordIssues.summarySnackbar.show = false;
  }
}

function resetWebPushState(webPush) {
  if (!webPush) return;
  webPush.devices = [];
  webPush.deviceCount = 0;
  webPush.isSubscribed = false;
  webPush.currentSub = null;
}

async function notifyServiceWorkerClearCaches(includeStatic = false) {
  if (typeof navigator === 'undefined' || !navigator.serviceWorker) {
    return;
  }

  const payload = {
    type: 'CLEAR_USER_CACHES',
    includeAll: Boolean(includeStatic),
  };

  try {
    if (navigator.serviceWorker.controller && typeof navigator.serviceWorker.controller.postMessage === 'function') {
      navigator.serviceWorker.controller.postMessage(payload);
    }
  } catch (_) {}

  try {
    if (typeof navigator.serviceWorker.getRegistration === 'function') {
      const reg = await navigator.serviceWorker.getRegistration();
      if (reg?.active && reg.active !== navigator.serviceWorker.controller && typeof reg.active.postMessage === 'function') {
        reg.active.postMessage(payload);
      }
      if (reg?.waiting && typeof reg.waiting.postMessage === 'function') {
        reg.waiting.postMessage(payload);
      }
    }
  } catch (_) {}
}

async function pruneCacheStorage(includeStatic = false) {
  const cacheStorage =
    (typeof window !== 'undefined' && window.caches) ||
    (typeof globalThis !== 'undefined' && globalThis.caches) ||
    null;

  if (!cacheStorage || typeof cacheStorage.keys !== 'function') {
    return;
  }

  try {
    const keys = await cacheStorage.keys();
    await Promise.all(
      (keys || []).map((key) => {
        if (includeStatic || !STATIC_CACHE_ALLOWLIST.includes(key)) {
          return cacheStorage.delete(key);
        }
        return Promise.resolve(false);
      })
    );
  } catch (_) {}
}

/**
 * Clears all user/session/business caches on auth boundaries (logout, account switch, 401/419 expiry, auth failure).
 * Keeps static shell assets intact unless options.includeStatic === true.
 */
export async function clearAppCachesOnAuthBoundary(options = {}) {
  const includeStatic = Boolean(options?.includeStatic);
  const piniaInstance = options?.pinia || getActivePinia();

  // 1. Remove bearer token & auth header immediately
  try {
    if (typeof localStorage !== 'undefined') {
      localStorage.removeItem('token');
    }
  } catch (_) {}

  try {
    if (axios?.defaults?.headers?.common) {
      delete axios.defaults.headers.common['Authorization'];
    }
  } catch (_) {}

  // 2. Clear sessionStorage (drafts, overview snapshots, etc.)
  try {
    if (typeof sessionStorage !== 'undefined' && typeof sessionStorage.clear === 'function') {
      sessionStorage.clear();
    }
  } catch (_) {}

  // 3. Reset all sensitive Pinia stores (guarded for partial boots and unit tests)
  if (piniaInstance) {
    try {
      resetAuthStoreState(useAuth(piniaInstance));
    } catch (_) {}

    try {
      resetArchiveStoreState(useArchive(piniaInstance));
    } catch (_) {}

    try {
      resetAccountingFecState(useAccountingFec(piniaInstance));
    } catch (_) {}

    try {
      const aiChat = useAiChat(piniaInstance);
      if (typeof aiChat?.resetUserSessionState === 'function') {
        aiChat.resetUserSessionState();
      }
    } catch (_) {}

    try {
      resetNotificationCenterState(useNotificationCenter(piniaInstance));
    } catch (_) {}

    try {
      resetRecordIssuesState(useRecordIssues(piniaInstance));
    } catch (_) {}

    try {
      const dueInvoices = useDueInvoices(piniaInstance);
      if (typeof dueInvoices?.resetOnLogout === 'function') {
        dueInvoices.resetOnLogout();
      }
    } catch (_) {}

    try {
      const kpiDashboard = useKpiDashboard(piniaInstance);
      if (typeof kpiDashboard?.resetState === 'function') {
        kpiDashboard.resetState();
      }
    } catch (_) {}

    try {
      const auditLogs = useAuditLogs(piniaInstance);
      if (typeof auditLogs?.resetState === 'function') {
        auditLogs.resetState();
      }
    } catch (_) {}

    try {
      resetWebPushState(useWebPush(piniaInstance));
    } catch (_) {}

    try {
      const onlineUsers = useOnlineUsers(piniaInstance);
      if (typeof onlineUsers?.disconnect === 'function') {
        onlineUsers.disconnect();
      }
    } catch (_) {}
  }

  // 4. Ask active/controlling Service Worker to clear any user/dynamic caches + prune Cache Storage directly
  await Promise.allSettled([
    notifyServiceWorkerClearCaches(includeStatic),
    pruneCacheStorage(includeStatic),
  ]);
}
