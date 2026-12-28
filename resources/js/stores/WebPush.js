import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import axios from 'axios';
import { useAuth } from './Auth';
import { useMain } from './Main';
import i18n from '@/plugins/i18n';
import router from '@/router';
import { isChefAccountingUser } from '@/utils/chefAccounting.js';

/**
 * Utility to convert URL-safe base64 string to Uint8Array for PushManager
 */
function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding)
    .replace(/-/g, '+')
    .replace(/_/g, '/');

  const rawData = window.atob(base64);
  const outputArray = new Uint8Array(rawData.length);

  for (let i = 0; i < rawData.length; ++i) {
    outputArray[i] = rawData.charCodeAt(i);
  }
  return outputArray;
}

export const useWebPush = defineStore('webPush', () => {
  /* ── State ────────────────────────────────────── */
  const isSupported        = ref(false);
  const permission         = ref('default'); // 'default' | 'granted' | 'denied'
  const isSubscribed       = ref(false);
  const deviceCount        = ref(0);
  const devices            = ref([]);
  const devicesLoading     = ref(false);
  const revokingDeviceId   = ref(null);
  const loading            = ref(false);
  const vapidPublicKey     = ref(null);
  const registration       = ref(null);
  const currentSub         = ref(null);
  const pendingAiAlertUuid = ref(null);

  let swBridgeRegistered = false;
  let openAiAlertHandler = null;

  /* ── Getters ──────────────────────────────────── */
  const isEnabled = computed(() => permission.value === 'granted' && isSubscribed.value);
  const isBlocked = computed(() => permission.value === 'denied');
  const needsPermission = computed(() => permission.value === 'default');
  const isSecureOrigin = computed(() => {
    if (typeof window === 'undefined') return true;
    const host = window.location.hostname || '';
    return Boolean(
      window.isSecureContext ||
      window.location.protocol === 'https:' ||
      host === 'localhost' ||
      host === '127.0.0.1' ||
      host === '[::1]'
    );
  });
  const isIosSafari = computed(() => {
    if (typeof navigator === 'undefined') return false;
    const ua = navigator.userAgent || '';
    const isIos = /iPad|iPhone|iPod/i.test(ua) || (navigator.platform === 'MacIntel' && Number(navigator.maxTouchPoints || 0) > 1);
    const isSafari = /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|DuckDuckGo/i.test(ua);
    return isIos && isSafari;
  });
  const isStandalonePwa = computed(() => {
    if (typeof window === 'undefined') return false;
    return Boolean(
      window.matchMedia?.('(display-mode: standalone)')?.matches ||
      window.navigator?.standalone === true
    );
  });
  const needsIosHomeScreenPwa = computed(() => isIosSafari.value && !isStandalonePwa.value);

  /* ── Actions ─────────────────────────────────── */

  function extractAlertUuidFromMessage(msg) {
    if (!msg || typeof msg !== 'object') return null;
    if (msg.alert_uuid) return String(msg.alert_uuid);
    if (msg.notificationData?.alert_uuid) return String(msg.notificationData.alert_uuid);
    if (msg.url) {
      try {
        const parsed = new URL(msg.url, window.location.origin);
        const param = parsed.searchParams.get('ai_alert');
        if (param) return param;
      } catch {
        // ignore invalid url
      }
    }
    return null;
  }

  /**
   * Register a single Service Worker postMessage bridge for deep-links and push rotation.
   */
  function registerServiceWorkerMessageBridge(onOpenAiAlert = null) {
    if (typeof onOpenAiAlert === 'function') {
      openAiAlertHandler = onOpenAiAlert;
      if (pendingAiAlertUuid.value) {
        const queuedUuid = pendingAiAlertUuid.value;
        pendingAiAlertUuid.value = null;
        try {
          openAiAlertHandler(queuedUuid);
        } catch (err) {
          console.warn('[WebPush] Failed to flush pending AI alert deep-link:', err);
        }
      }
    }

    if (typeof navigator === 'undefined' || !navigator.serviceWorker || swBridgeRegistered) {
      return;
    }

    swBridgeRegistered = true;
    navigator.serviceWorker.addEventListener('message', async (event) => {
      const msg = event?.data;
      if (!msg || typeof msg !== 'object') return;

      if (msg.type === 'OPEN_AI_ALERT') {
        const alertUuid = extractAlertUuidFromMessage(msg);
        if (typeof openAiAlertHandler === 'function') {
          try {
            openAiAlertHandler(alertUuid, msg);
          } catch (err) {
            console.warn('[WebPush] openAiAlertHandler error:', err);
          }
        } else if (alertUuid) {
          pendingAiAlertUuid.value = alertUuid;
          if (msg.url) {
            router.push(msg.url).catch(() => {});
          }
        }
        return;
      }

      if (msg.type === 'RESUBSCRIBE_PUSH') {
        try {
          const auth = useAuth();
          if (!auth.is_auth) return;
          const reg = registration.value || (await navigator.serviceWorker.ready);
          registration.value = reg;
          const sub = await reg.pushManager.getSubscription();
          if (sub) {
            currentSub.value = sub;
            isSubscribed.value = true;
            await registerSubWithBackend(sub);
            await fetchDevices();
          } else if (Notification.permission === 'granted') {
            await subscribe();
          }
        } catch (err) {
          console.warn('[WebPush] Failed to re-subscribe after pushsubscriptionchange:', err);
        }
        return;
      }

      if (msg.type === 'NAVIGATE_TO' && msg.url) {
        try {
          const parsed = new URL(msg.url, window.location.origin);
          if (parsed.origin === window.location.origin) {
            router.push(`${parsed.pathname}${parsed.search}${parsed.hash}`).catch(() => {});
          }
        } catch (e) {
          console.warn('[WebPush] Failed to navigate from notification message:', e);
        }
      }
    });
  }

  /**
   * Initialize Web Push detection and current subscription state.
   */
  async function init() {
    if (typeof window === 'undefined') return;

    isSupported.value = Boolean(
      isSecureOrigin.value &&
      'serviceWorker' in navigator &&
      'PushManager' in window &&
      'Notification' in window
    );

    if ('Notification' in window) {
      permission.value = Notification.permission;
    }

    registerServiceWorkerMessageBridge();

    if (!isSupported.value) {
      console.log('[WebPush] Web push notifications not supported in this browser/origin.');
      return;
    }

    try {
      registration.value = await navigator.serviceWorker.ready;
      const sub = await registration.value.pushManager.getSubscription();

      if (sub) {
        currentSub.value = sub;
        isSubscribed.value = true;
      } else {
        currentSub.value = null;
        isSubscribed.value = false;
      }

      // Check backend status if user is authenticated
      const auth = useAuth();
      if (auth.is_auth) {
        await checkBackendStatus();
        if (sub && deviceCount.value === 0) {
          await registerSubWithBackend(sub);
        }
        await fetchDevices();
      }
    } catch (err) {
      console.warn('[WebPush] Error during init:', err);
    }
  }

  /**
   * Register push subscription details with backend API.
   */
  async function registerSubWithBackend(sub) {
    try {
      const p256dh = sub.getKey('p256dh')
        ? btoa(String.fromCharCode.apply(null, new Uint8Array(sub.getKey('p256dh'))))
        : '';
      const authSecret = sub.getKey('auth')
        ? btoa(String.fromCharCode.apply(null, new Uint8Array(sub.getKey('auth'))))
        : '';

      await axios.post('/api/webpush/subscribe', {
        endpoint: sub.endpoint,
        keys: {
          p256dh: p256dh,
          auth: authSecret,
        },
        content_encoding: (PushManager.supportedContentEncodings || ['aes128gcm'])[0] || 'aes128gcm',
      });
      deviceCount.value = Math.max(1, deviceCount.value);
    } catch (e) {
      console.warn('[WebPush] Failed to register subscription with backend:', e);
    }
  }

  /**
   * Check push subscription status from backend.
   */
  async function checkBackendStatus() {
    try {
      const { data } = await axios.get('/api/webpush/status', {
        params: currentSub.value?.endpoint ? { endpoint: currentSub.value.endpoint } : {},
      });
      if (data && data.status) {
        deviceCount.value = data.device_count || 0;
        if (Array.isArray(data.devices)) {
          devices.value = data.devices;
        }
      }
    } catch (err) {
      console.warn('[WebPush] checkBackendStatus failed:', err);
    }
  }

  /**
   * Update local browser permission/subscription state and refresh backend status.
   */
  async function updateStatus() {
    if (typeof window === 'undefined') return;
    if ('Notification' in window) {
      permission.value = Notification.permission;
    }
    if ('serviceWorker' in navigator && 'PushManager' in window) {
      try {
        const reg = registration.value || (await navigator.serviceWorker.ready);
        registration.value = reg;
        const sub = await reg.pushManager.getSubscription();
        currentSub.value = sub;
        isSubscribed.value = Boolean(sub);
      } catch {
        // ignore service worker inspection failures
      }
    }
    await checkBackendStatus();
  }

  /**
   * Fetch authenticated user's registered Web Push devices.
   */
  async function fetchDevices() {
    const auth = useAuth();
    if (!auth.is_auth) return [];
    devicesLoading.value = true;
    try {
      const params = currentSub.value?.endpoint ? { endpoint: currentSub.value.endpoint } : {};
      const { data } = await axios.get('/api/webpush/devices', { params });
      const list = Array.isArray(data?.devices)
        ? data.devices
        : (Array.isArray(data?.data) ? data.data : []);
      devices.value = list;
      deviceCount.value = list.length;
      return list;
    } catch (err) {
      console.warn('[WebPush] fetchDevices failed:', err);
      return devices.value;
    } finally {
      devicesLoading.value = false;
    }
  }

  /**
   * Revoke a specific Web Push device subscription owned by the current user.
   */
  async function revokeDevice(id) {
    if (!id) return false;
    revokingDeviceId.value = id;
    try {
      const target = devices.value.find((d) => Number(d.id) === Number(id));
      await axios.delete(`/api/webpush/devices/${encodeURIComponent(id)}`);

      if (target?.is_current && currentSub.value) {
        try {
          await currentSub.value.unsubscribe();
        } catch {
          // ignore browser unsubscribe error if already removed
        }
        currentSub.value = null;
        isSubscribed.value = false;
      }

      devices.value = devices.value.filter((d) => Number(d.id) !== Number(id));
      deviceCount.value = Math.max(0, devices.value.length);

      const main = useMain();
      const translated = i18n.global.t('ai.proactive.pushSettings.deviceRevoked');
      main.snackbar = {
        action_command: true,
        action_command_icon: 'mdi-bell-off-outline',
        action_command_icon_color: '#42A5F5',
        action_command_text: (translated && translated !== 'ai.proactive.pushSettings.deviceRevoked')
          ? translated
          : 'Device push subscription revoked.',
      };
      return true;
    } catch (err) {
      console.error('[WebPush] revokeDevice error:', err);
      return false;
    } finally {
      revokingDeviceId.value = null;
    }
  }

  /**
   * Fetch application VAPID public key.
   */
  async function fetchVapidKey() {
    if (vapidPublicKey.value) return vapidPublicKey.value;
    try {
      const { data } = await axios.get('/api/webpush/vapid-public-key');
      if (data && data.publicKey) {
        vapidPublicKey.value = data.publicKey;
        return data.publicKey;
      }
    } catch (err) {
      console.error('[WebPush] Failed to fetch VAPID key:', err);
    }
    return null;
  }

  /**
   * Request notification permission from user and subscribe to PushManager.
   */
  async function subscribe() {
    if (!isSupported.value) return false;
    loading.value = true;

    try {
      // Request permission
      const result = await Notification.requestPermission();
      permission.value = result;

      if (result !== 'granted') {
        const main = useMain();
        main.snackbar = {
          action_command: true,
          action_command_icon: 'mdi-bell-cancel-outline',
          action_command_icon_color: '#EF5350',
          action_command_text: i18n.global.t('push_notifications_denied') || 'Push notifications were blocked or not allowed.'
        };
        loading.value = false;
        return false;
      }

      // Get service worker ready
      const reg = registration.value || (await navigator.serviceWorker.ready);
      registration.value = reg;

      // Fetch VAPID key
      const key = await fetchVapidKey();
      if (!key) {
        throw new Error('Unable to retrieve VAPID public key from server');
      }

      const convertedKey = urlBase64ToUint8Array(key);

      // Subscribe to PushManager
      let sub = await reg.pushManager.getSubscription();
      if (!sub) {
        sub = await reg.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: convertedKey,
        });
      }

      currentSub.value = sub;

      // Extract keys
      const p256dh = sub.getKey('p256dh')
        ? btoa(String.fromCharCode.apply(null, new Uint8Array(sub.getKey('p256dh'))))
        : '';
      const authSecret = sub.getKey('auth')
        ? btoa(String.fromCharCode.apply(null, new Uint8Array(sub.getKey('auth'))))
        : '';

      // Register with backend
      await axios.post('/api/webpush/subscribe', {
        endpoint: sub.endpoint,
        keys: {
          p256dh: p256dh,
          auth: authSecret,
        },
        content_encoding: (PushManager.supportedContentEncodings || ['aes128gcm'])[0] || 'aes128gcm',
      });

      isSubscribed.value = true;
      await fetchDevices();
      if (deviceCount.value === 0) {
        deviceCount.value = 1;
      }

      const main = useMain();
      main.snackbar = {
        action_command: true,
        action_command_icon: 'mdi-bell-check-outline',
        action_command_icon_color: '#4CAF50',
        action_command_text: i18n.global.t('push_notifications_enabled') || 'Web Push Notifications successfully enabled!'
      };

      return true;
    } catch (err) {
      console.error('[WebPush] Subscription error:', err);
      const main = useMain();
      main.snackbar = {
        action_command: true,
        action_command_icon: 'mdi-alert-circle-outline',
        action_command_icon_color: '#F44336',
        action_command_text: (i18n.global.t('push_notifications_error') || 'Failed to enable push notifications: ') + err.message
      };
      return false;
    } finally {
      loading.value = false;
    }
  }

  /**
   * Unsubscribe from push notifications.
   */
  async function unsubscribe() {
    if (!isSupported.value) return false;
    loading.value = true;

    try {
      const reg = registration.value || (await navigator.serviceWorker.ready);
      const sub = await reg.pushManager.getSubscription();

      if (sub) {
        // Notify backend first
        try {
          await axios.post('/api/webpush/unsubscribe', {
            endpoint: sub.endpoint,
          });
        } catch (e) {
          console.warn('[WebPush] Unsubscribe backend call warning:', e);
        }

        // Unsubscribe from browser push manager
        await sub.unsubscribe();
      }

      isSubscribed.value = false;
      currentSub.value = null;
      await fetchDevices();

      const main = useMain();
      main.snackbar = {
        action_command: true,
        action_command_icon: 'mdi-bell-off-outline',
        action_command_icon_color: '#FF9800',
        action_command_text: i18n.global.t('push_notifications_disabled') || 'Web Push Notifications disabled.'
      };

      return true;
    } catch (err) {
      console.error('[WebPush] Unsubscribe error:', err);
      return false;
    } finally {
      loading.value = false;
    }
  }

  /**
   * Trigger an instant test Web Push notification.
   */
  async function sendTestNotification() {
    loading.value = true;
    try {
      const { data } = await axios.post('/api/webpush/test');
      const main = useMain();
      main.snackbar = {
        action_command: true,
        action_command_icon: 'mdi-bell-ring-outline',
        action_command_icon_color: '#42A5F5',
        action_command_text: data.message || 'Test push notification sent!'
      };
      return true;
    } catch (err) {
      console.error('[WebPush] Test notification error:', err);
      const main = useMain();
      main.snackbar = {
        action_command: true,
        action_command_icon: 'mdi-alert-circle-outline',
        action_command_icon_color: '#F44336',
        action_command_text: i18n.global.t('push_test_failed') || 'Failed to dispatch test notification'
      };
      return false;
    } finally {
      loading.value = false;
    }
  }

  /**
   * Display a local desktop notification (used when WebSocket event arrives in active browser session).
   */
  async function showDesktopNotification(title, options = {}) {
    if (typeof window === 'undefined' || !('Notification' in window)) return;
    if (Notification.permission !== 'granted') return;

    const defaultOptions = {
      icon: '/images/jupiter-logo.png',
      badge: '/favicon.ico',
      vibrate: [100, 50, 100],
      tag: 'jupiter-notification-' + Date.now(),
      renotify: true,
      ...options,
    };

    // Use ServiceWorkerRegistration.showNotification if available
    try {
      const reg = registration.value || (await navigator.serviceWorker.ready);
      if (reg && reg.showNotification) {
        await reg.showNotification(title, defaultOptions);
        return;
      }
    } catch (e) {
      // Fall back to standard Notification constructor
    }

    try {
      const n = new Notification(title, defaultOptions);
      n.onclick = (e) => {
        e.preventDefault();
        window.focus();
        if (defaultOptions.data && defaultOptions.data.url) {
          router.push(defaultOptions.data.url).catch(() => {});
        }
        n.close();
      };
    } catch (e) {
      console.warn('[WebPush] Could not create local notification:', e);
    }
  }

  /**
   * Convenience helper to notify a model change event from WebSocket.
   */
  function notifyModelChange(eventData) {
    if (!eventData || permission.value !== 'granted') return;

    const auth = useAuth();
    const isChargeReminder = eventData.model === 'charge_reminder' || eventData.model === 'ChargeReminder';
    if (isChargeReminder) {
      const actionLower = String(eventData.action || '');
      if (actionLower !== 'threshold_reached' && actionLower !== 'triggered') {
        return;
      }
      const rd = (eventData.record_data && typeof eventData.record_data === 'object') ? eventData.record_data : {};
      const targetUserId = rd.target_user_id ?? rd.user_id ?? eventData.user_id ?? null;
      // Strict owner-only enforcement with ZERO isSuperAdmin bypass
      if (!auth.user?.id || targetUserId === null || targetUserId === undefined || Number(targetUserId) !== Number(auth.user.id)) {
        return;
      }
      const perms = Array.isArray(auth.user?.role?.permissions) ? auth.user.role.permissions : [];
      if (!perms.includes('charges.view')) {
        return;
      }
      if (eventData.permission_key && !perms.includes(eventData.permission_key)) {
        return;
      }
      if (Array.isArray(rd.required_permissions) && !rd.required_permissions.every((p) => perms.includes(p))) {
        return;
      }
      const recId = Number(rd.triggered_charge_id || rd.charge_id || eventData.record_id || 0);
      const targetUrl = recId > 0 ? `/charges/view_charge/${recId}` : '/charges/list_charge?tab=reminders';
      showDesktopNotification('Jupiter ERP • Charge Reminder', {
        body: 'A monitored charge threshold has been reached. Open Jupiter ERP to review.',
        tag: `jupiter-charge-reminder-${recId}-${Date.now()}`,
        data: {
          url: targetUrl,
          model: eventData.model,
          action: eventData.action || 'threshold_reached',
          record_id: recId,
        },
      });
      return;
    }

    if (eventData.actor_id && auth.user && Number(eventData.actor_id) === Number(auth.user.id)) {
      return; // Never notify actor
    }

    if (eventData.model === 'RapportANouveau') {
      if (eventData.action === 'deleted') return;
      if (!isChefAccountingUser(auth, eventData)) return;
    } else if (eventData.model === 'AiTriggerAlert' || eventData.model === 'AiTrigger') {
      const perms = Array.isArray(auth.user?.role?.permissions) ? auth.user.role.permissions : [];
      const hasTriggersPerm = typeof auth.canViewAiTriggers === 'boolean'
        ? auth.canViewAiTriggers
        : (auth.user?.is_active !== false && perms.includes('ai.triggers.view'));
      if (!hasTriggersPerm) return;
      const rd = (eventData.record_data && typeof eventData.record_data === 'object') ? eventData.record_data : {};
      const targetUserId = rd.target_user_id ?? rd.user_id;
      if (targetUserId && (!auth.user?.id || Number(targetUserId) !== Number(auth.user.id))) return;
      if (eventData.permission_key && !perms.includes(eventData.permission_key)) return;
    } else if (
      eventData.model === 'AiProactiveAlert' ||
      eventData.model === 'AiProactiveAlertState' ||
      eventData.model === 'AiProactiveReport'
    ) {
      const perms = Array.isArray(auth.user?.role?.permissions) ? auth.user.role.permissions : [];
      const hasProactivePerm = typeof auth.canViewAiProactive === 'boolean'
        ? auth.canViewAiProactive
        : (auth.user?.is_active !== false && perms.includes('ai.proactive.view'));
      if (!hasProactivePerm) return;
      const rd = (eventData.record_data && typeof eventData.record_data === 'object') ? eventData.record_data : {};
      const targetUserId = rd.target_user_id ?? rd.user_id;
      if (targetUserId && (!auth.user?.id || Number(targetUserId) !== Number(auth.user.id))) return;
    } else if (eventData.permission_key && !auth.hasPermission(eventData.permission_key)) {
      return; // No permission for this module
    }

    const data = (eventData.record_data && typeof eventData.record_data === 'object') ? eventData.record_data : {};
    if (data._is_bulk_part || eventData._is_bulk_part) {
      return; // Consolidated alert comes from is_bulk_summary
    }

    const action = eventData.action || 'created';
    const model = eventData.model || 'Record';
    const actor = eventData.user_name || i18n.global.t('system');
    const isBulkSummary = Boolean(
      data.is_bulk_summary ||
      eventData.is_bulk_summary ||
      ((model === 'Charge' || model === 'Production' || model === 'Shipping') && Number(eventData.record_id || 0) === 0 && action === 'updated')
    );

    const listUrlMap = {
      Charge: '/charges/list_charge',
      Production: '/production/list',
      Shipping: '/shippings/list_shipping',
    };

    const urlMap = {
      Charge: `/view_charge/${eventData.record_id}`,
      Production: `/view_production/${eventData.record_id}`,
      Shipping: `/view_shipping/${eventData.record_id}`,
      Inventory: `/edit_inventory/${eventData.record_id}`,
      WarehouseTransfer: `/edit_warehouse_transfer/${eventData.record_id}`,
      SupplierInvoice: '/supplier_invoice/list_supplier_invoice',
      SupplierInvoiceDue: '/supplier_invoice/list_supplier_invoice',
      SupplierPayment: '/supplier_invoice/supplier_settlement',
      SupplierPaymentOrder: '/supplier_invoice/payment_orders',
      ClientInvoice: '/client_invoice/list_client_invoice',
      ClientInvoiceDue: '/client_invoice/list_client_invoice',
      ClientPayment: '/client_invoice/client_settlement',
      StorageInvoice: '/storage_invoices',
      OrderTransfer: '/order_transfers_page',
      FortnightActivity: '/fortnight_management',
      CostConfiguration: '/cost_configuration_management',
      SparePart: '/spare-parts',
      SparePartCategory: '/spare-parts?tab=categories',
      SparePartMovement: '/spare-parts?tab=movements',
      RapportANouveau: `${data.partner_type === 'client' ? '/client_invoice/list_client_invoice' : '/supplier_invoice/list_supplier_invoice'}?tab=rapport_a_nouveau${data.year ? `&year=${data.year}` : ''}`,
    };

    if (isBulkSummary) {
      const updatedCount = Number(data.updated_count ?? (Array.isArray(data.updated_ids) ? data.updated_ids.length : 0));
      const detailUpdated = Number(data.detail_updated_count ?? 0);
      const detailAdded = Number(data.detail_added_count ?? 0);
      const changedFields = Array.isArray(data.changed_fields) ? data.changed_fields : [];
      const summaryParts = [
        i18n.global.t('bulk_ws_summary_records', { count: updatedCount, module: model }),
      ];
      if (detailUpdated > 0) {
        summaryParts.push(i18n.global.t('bulk_ws_summary_details_updated', { count: detailUpdated }));
      }
      if (detailAdded > 0) {
        summaryParts.push(i18n.global.t('bulk_ws_summary_details_added', { count: detailAdded }));
      }
      if (changedFields.length > 0) {
        const preview = changedFields.slice(0, 4).join(', ') + (changedFields.length > 4 ? ` +${changedFields.length - 4}` : '');
        summaryParts.push(`${i18n.global.t('bulk_changed_fields')}: ${preview}`);
      }
      if (data.warehouse_touched) {
        summaryParts.push(i18n.global.t('bulk_warehouse_synced'));
      }

      if (model === 'RapportANouveau') {
        const ranBase = data.partner_type === 'client'
          ? '/client_invoice/list_client_invoice'
          : '/supplier_invoice/list_supplier_invoice';
        const ranUrl = `${ranBase}?tab=rapport_a_nouveau${data.year ? `&year=${data.year}` : ''}`;
        const modeTag = data.label || (data.mode === 'manual' ? 'Manuel' : 'Automatique');
        showDesktopNotification(`Jupiter ERP • Chef Accounting: Rapport à Nouveau (${modeTag})`, {
          body: i18n.global.t('rapport_a_nouveau_chef_recalc_alert', {
            actor,
            count: Number(data.updated_count || 0),
            year: data.year || '',
          }),
          tag: `jupiter-RapportANouveau-bulk-${eventData.timestamp || Date.now()}`,
          data: {
            url: ranUrl,
            model,
            action,
            record_id: 0,
            is_bulk_summary: true,
          },
        });
        return;
      }

      const targetUrl = listUrlMap[model] || urlMap[model] || '/';
      showDesktopNotification(`Jupiter ERP • ${model} ${i18n.global.t('bulk_update')}`, {
        body: `${actor} — ${summaryParts.join(' • ')}`,
        tag: `jupiter-${model}-bulk-${eventData.timestamp || Date.now()}`,
        data: {
          url: targetUrl,
          model,
          action,
          record_id: eventData.record_id ?? 0,
          is_bulk_summary: true,
        },
      });
      return;
    }

    const detailParts = [];
    if (data.order_number) {
      detailParts.push(`Ref: ${data.order_number}`);
    } else if (data.invoice_number) {
      detailParts.push(`Ref: ${data.invoice_number}`);
    } else if (data.tracking) {
      detailParts.push(`Ref: ${data.tracking}`);
    } else if (data.reception_tracking_number) {
      const trk = Array.isArray(data.reception_tracking_number) ? data.reception_tracking_number.join(', ') : data.reception_tracking_number;
      detailParts.push(`Ref: ${trk}`);
    } else if (Array.isArray(data.tracking_numbers) && data.tracking_numbers.length) {
      detailParts.push(`Ref: ${data.tracking_numbers.join(', ')}`);
    } else if (data.tracking_number) {
      detailParts.push(`Ref: ${data.tracking_number}`);
    } else if (data.reference) {
      detailParts.push(`Ref: ${data.reference}`);
    }

    if (data.weight || data.total_weight) {
      detailParts.push(`${data.weight || data.total_weight} kg`);
    }

    const currency = data.currency || 'MAD';
    if (data.remaining_amount !== undefined && data.remaining_amount !== null && Number(data.remaining_amount) > 0) {
      detailParts.push(`${Number(data.remaining_amount).toFixed(2)} ${currency}`);
    } else if (data.total_amount) {
      detailParts.push(`${Number(data.total_amount).toFixed(2)} ${currency}`);
    } else if (data.total_ttc && Number(data.total_ttc) > 0) {
      detailParts.push(`${Number(data.total_ttc).toFixed(2)} ${currency}`);
    } else if (data.amount !== undefined && data.amount !== null && Number(data.amount) > 0) {
      detailParts.push(`${Number(data.amount).toFixed(2)} ${currency}`);
    } else if (data.price || data.total_price) {
      detailParts.push(`${Number(data.price ?? data.total_price).toFixed(2)} ${currency}`);
    } else if (data.total_cost !== undefined && data.total_cost !== null && Number(data.total_cost) > 0) {
      detailParts.push(`${Number(data.total_cost).toFixed(2)} ${currency}`);
    } else if (data.unit_price !== undefined && data.unit_price !== null && Number(data.unit_price) > 0) {
      detailParts.push(`${Number(data.unit_price).toFixed(2)} ${currency}`);
    }

    const partnerName =
      data.beneficiary_name ||
      data.partner_name ||
      (typeof data.supplier === 'object' ? data.supplier?.name : data.supplier) ||
      (typeof data.client === 'object' ? data.client?.name : data.client);
    if (partnerName) {
      detailParts.push(partnerName);
    }

    const detailStr = detailParts.length ? ` (${detailParts.join(' • ')})` : '';

    let title;
    let body;
    if (model === 'SupplierInvoiceDue' || model === 'ClientInvoiceDue') {
      const daysOverdue = Number(data.days_overdue ?? 0);
      const statusLabel = daysOverdue > 0 ? `Overdue +${daysOverdue}d` : 'Due Today';
      const kindLabel = model === 'SupplierInvoiceDue' ? 'Supplier Invoice Due' : 'Client Invoice Due';
      title = `Jupiter ERP • ${kindLabel} (${statusLabel})`;
      body = `Settlement required${detailStr}`;
    } else if (model === 'RapportANouveau') {
      const modeTag = data.label || (data.mode === 'manual' ? 'Manuel' : 'Automatique');
      const effStr = data.effective_amount !== undefined ? ` • ${Number(data.effective_amount).toFixed(2)} ${currency}` : '';
      title = `Jupiter ERP • Chef Accounting: Rapport à Nouveau (${modeTag})`;
      body = `${actor} → ${data.partner_name || ''} (${data.year || ''}) [${modeTag}]${effStr}`;
    } else {
      title = `Jupiter ERP • ${model} ${action}`;
      body = `${actor} ${action} a ${model} record${detailStr}`.trim();
    }

    const targetUrl = urlMap[model] || '/';

    showDesktopNotification(title, {
      body,
      tag: `jupiter-${model}-${eventData.record_id}`,
      data: {
        url: targetUrl,
        model,
        action,
        record_id: eventData.record_id
      }
    });
  }

  return {
    // State
    isSupported,
    permission,
    isSubscribed,
    deviceCount,
    devices,
    devicesLoading,
    revokingDeviceId,
    loading,
    vapidPublicKey,
    registration,
    currentSub,
    // Getters
    isEnabled,
    isBlocked,
    needsPermission,
    isSecureOrigin,
    isIosSafari,
    isStandalonePwa,
    needsIosHomeScreenPwa,
    // Actions
    init,
    registerServiceWorkerMessageBridge,
    checkBackendStatus,
    refreshStatus: checkBackendStatus,
    updateStatus,
    fetchDevices,
    revokeDevice,
    fetchVapidKey,
    subscribe,
    unsubscribe,
    sendTestNotification,
    sendTest: sendTestNotification,
    showDesktopNotification,
    notifyModelChange,
  };
});
