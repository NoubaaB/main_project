import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import axios from 'axios';
import { useAuth } from './Auth';
import { isChefAccountingUser } from '@/utils/chefAccounting.js';

export const useNotificationCenter = defineStore('notificationCenter', () => {
  /* ── State ────────────────────────────────────── */
  const notifications = ref([]);
  const unreadCount   = ref(0);
  const loading       = ref(false);
  const hasMore       = ref(true);
  const currentPage   = ref(1);

  /* ── Module → Route mapping for clickable notifications ── */
  const routeMap = {
    Charge:               { name: 'view_charge',              paramKey: 'id' },
    Production:           { name: 'view_production',          paramKey: 'id' },
    Shipping:             { name: 'view_shipping',            paramKey: 'id' },
    Inventory:            { name: 'edit_inventory',           paramKey: 'id' },
    WarehouseTransfer:    { name: 'edit_warehouse_transfer',  paramKey: 'id' },
    SupplierInvoice:      { name: 'list_supplier_invoice',    paramKey: null },
    ClientInvoice:        { name: 'list_client_invoice',      paramKey: null },
    SupplierPayment:      { name: 'supplier_settlement',      paramKey: null },
    ClientPayment:        { name: 'client_settlement',        paramKey: null },
    SupplierInvoiceDue:   { name: 'list_supplier_invoice',    paramKey: null },
    ClientInvoiceDue:     { name: 'list_client_invoice',      paramKey: null },
    SupplierPaymentOrder: { name: 'supplier_payment_orders',  paramKey: null, query: { tab: 'payment_orders' } },
    StorageInvoice:       { name: 'storage_invoices',         paramKey: null },
    OrderTransfer:        { name: 'order_transfers_page',     paramKey: null },
    FortnightActivity:    { name: 'fortnight_management',     paramKey: null },
    RapportANouveau:      { name: 'list_supplier_invoice',    paramKey: null },
    AiTriggerAlert:       { name: 'home',                     paramKey: null },
    charge_reminder:      { name: 'view_charge',              paramKey: 'id' },
    ChargeReminder:       { name: 'view_charge',              paramKey: 'id' },
    CustomChart:          { name: 'chart_management',         paramKey: null },
    SparePart:            { name: 'spare_parts_management',   paramKey: null },
    SparePartCategory:    { name: 'spare_parts_management',   paramKey: null, query: { tab: 'categories' } },
    SparePartMovement:    { name: 'spare_parts_management',   paramKey: null, query: { tab: 'movements' } },
  };

  /* ── Module → List route mapping for bulk summary notifications ── */
  const listRouteMap = {
    Charge:            { name: 'list_charge' },
    charge_reminder:   { name: 'list_charge', query: { tab: 'reminders' } },
    ChargeReminder:    { name: 'list_charge', query: { tab: 'reminders' } },
    Production:        { name: 'production_list' },
    Shipping:          { name: 'list_shipping' },
    FortnightActivity: { name: 'fortnight_management' },
    SupplierInvoice:   { name: 'list_supplier_invoice' },
    ClientInvoice:     { name: 'list_client_invoice' },
    SupplierPayment:   { name: 'supplier_settlement' },
    ClientPayment:     { name: 'client_settlement' },
    SparePart:         { name: 'spare_parts_management' },
    SparePartCategory: { name: 'spare_parts_management', query: { tab: 'categories' } },
    SparePartMovement: { name: 'spare_parts_management', query: { tab: 'movements' } },
  };

  /* ── Module → Color mapping from claude.md design system ── */
  const colorMap = {
    Charge:               '#42A5F5',
    Production:           '#00897B',
    Shipping:             '#4643a0',
    Inventory:            '#8D6E63',
    WarehouseTransfer:    '#78909C',
    SupplierInvoice:      '#E65100',
    ClientInvoice:        '#00838F',
    SupplierPayment:      '#E65100',
    ClientPayment:        '#00838F',
    SupplierInvoiceDue:   '#E65100',
    ClientInvoiceDue:     '#00838F',
    SupplierPaymentOrder: '#F57C00',
    StorageInvoice:       '#7E57C2',
    OrderTransfer:        '#EF5350',
    FortnightActivity:    '#42A5F5',
    RapportANouveau:      '#7B1FA2',
    AiTriggerAlert:       '#42A5F5',
    charge_reminder:      '#42A5F5',
    ChargeReminder:       '#42A5F5',
    CustomChart:          '#00BCD4',
    SparePart:            '#2563EB',
    SparePartCategory:    '#2563EB',
    SparePartMovement:    '#2563EB',
  };

  /* ── Module → Icon mapping ── */
  const iconMap = {
    Charge:               'mdi-truck-delivery-outline',
    Production:           'mdi-factory',
    Shipping:             'mdi-package-variant-closed',
    Inventory:            'mdi-clipboard-check-outline',
    WarehouseTransfer:    'mdi-swap-horizontal',
    SupplierInvoice:      'mdi-file-document-outline',
    ClientInvoice:        'mdi-receipt-text-outline',
    SupplierPayment:      'mdi-cash-minus',
    ClientPayment:        'mdi-cash-plus',
    SupplierInvoiceDue:   'mdi-calendar-alert',
    ClientInvoiceDue:     'mdi-calendar-clock',
    SupplierPaymentOrder: 'mdi-bank-transfer-out',
    StorageInvoice:       'mdi-warehouse',
    OrderTransfer:        'mdi-transfer',
    FortnightActivity:    'mdi-account-hard-hat',
    RapportANouveau:      'mdi-book-open-page-variant-outline',
    AiTriggerAlert:       'mdi-robot-excited-outline',
    charge_reminder:      'mdi-bell-ring-outline',
    ChargeReminder:       'mdi-bell-ring-outline',
    CustomChart:          'mdi-chart-areaspline',
    SparePart:            'mdi-tools',
    SparePartCategory:    'mdi-shape-outline',
    SparePartMovement:    'mdi-swap-vertical-bold',
  };

  /* ── Module → i18n key mapping ── */
  const i18nKeyMap = {
    Charge:               'notification_charge',
    Production:           'notification_production',
    Shipping:             'notification_shipping',
    Inventory:            'notification_inventory',
    WarehouseTransfer:    'notification_warehouse_transfer',
    SupplierInvoice:      'notification_supplier_invoice',
    ClientInvoice:        'notification_client_invoice',
    SupplierPayment:      'notification_supplier_payment',
    ClientPayment:        'notification_client_payment',
    SupplierInvoiceDue:   'notification_supplier_invoice_due',
    ClientInvoiceDue:     'notification_client_invoice_due',
    SupplierPaymentOrder: 'notification_supplier_payment_order',
    StorageInvoice:       'notification_storage_invoice',
    OrderTransfer:        'notification_order_transfer',
    FortnightActivity:    'notification_fortnight_activity',
    RapportANouveau:      'notification_rapport_a_nouveau',
    AiTriggerAlert:       'notification_ai_trigger_alert',
    charge_reminder:      'notification_charge_reminder',
    ChargeReminder:       'notification_charge_reminder',
    CustomChart:          'notification_custom_chart',
    SparePart:            'notification_spare_part',
    SparePartCategory:    'notification_spare_part_category',
    SparePartMovement:    'notification_spare_part_movement',
  };

  /* ── Actions ─────────────────────────────────── */

  async function fetchNotifications(page = 1) {
    loading.value = true;
    try {
      const { data } = await axios.get('/api/notifications', {
        params: { per_page: 50, page }
      });
      if (page === 1) {
        notifications.value = data.data || [];
      } else {
        notifications.value.push(...(data.data || []));
      }
      currentPage.value = data.current_page || page;
      hasMore.value = data.current_page < data.last_page;
    } catch (err) {
      console.warn('[NotificationCenter] fetchNotifications failed:', err);
    } finally {
      loading.value = false;
    }
  }

  async function fetchUnreadCount() {
    try {
      const { data } = await axios.get('/api/notifications/unread-count');
      unreadCount.value = data.count || 0;
    } catch (err) {
      console.warn('[NotificationCenter] fetchUnreadCount failed:', err);
    }
  }

  async function markAsRead(id) {
    if (String(id).startsWith('rt_')) {
      const n = notifications.value.find(item => item.id === id);
      if (n && !n.read_at) {
        n.read_at = new Date().toISOString();
        unreadCount.value = Math.max(0, unreadCount.value - 1);
      }
      return;
    }
    try {
      await axios.put(`/api/notifications/${id}/read`);
      const n = notifications.value.find(item => item.id === id);
      if (n && !n.read_at) {
        n.read_at = new Date().toISOString();
        unreadCount.value = Math.max(0, unreadCount.value - 1);
      } else if (n) {
        n.read_at = new Date().toISOString();
      }
    } catch (err) {
      console.warn('[NotificationCenter] markAsRead failed:', err);
    }
  }

  async function markAllAsRead() {
    try {
      await axios.put('/api/notifications/read-all');
      notifications.value.forEach(n => {
        if (!n.read_at) n.read_at = new Date().toISOString();
      });
      unreadCount.value = 0;
    } catch (err) {
      console.warn('[NotificationCenter] markAllAsRead failed:', err);
    }
  }

  function hasExplicitRolePermission(auth, permissionKey) {
    if (!auth?.user) return false;
    if (!permissionKey) return true;
    const perms = Array.isArray(auth.user?.role?.permissions) ? auth.user.role.permissions : [];
    return perms.includes(permissionKey);
  }

  /**
   * Handle a real-time WebSocket notification.
   * Called from OnlineUsers store when a model change event arrives.
   */
  function handleRealtimeNotification(eventData) {
    if (!eventData) return;
    const auth = useAuth();
    const isChargeReminder = eventData.model === 'charge_reminder' || eventData.model === 'ChargeReminder';

    // Don't notify the actor (except user-scoped ChargeReminder trigger alerts owned by this user)
    if (!isChargeReminder && eventData.actor_id && auth.user?.id && Number(eventData.actor_id) === Number(auth.user.id)) return;

    const rd = (eventData.record_data && typeof eventData.record_data === 'object') ? eventData.record_data : {};
    // Suppress noisy per-record bulk part broadcasts; wait for single is_bulk_summary
    if (rd._is_bulk_part || eventData._is_bulk_part) return;

    // Check if user has permission (Chef Accounting special routing for RapportANouveau)
    if (eventData.model === 'RapportANouveau') {
      if (eventData.action === 'deleted') return;
      if (!isChefAccountingUser(auth, eventData)) return;
    } else if (isChargeReminder) {
      if (eventData.action && eventData.action !== 'threshold_reached' && eventData.action !== 'triggered') {
        return;
      }
      const targetUserId = rd.target_user_id ?? rd.user_id ?? eventData.user_id ?? null;
      // Strict owner-only enforcement with ZERO isSuperAdmin bypass
      if (!auth.user?.id || targetUserId === null || targetUserId === undefined || Number(targetUserId) !== Number(auth.user.id)) {
        return;
      }
      const reqPerms = Array.isArray(rd.required_permissions) ? rd.required_permissions : [];
      if (eventData.permission_key && !hasExplicitRolePermission(auth, eventData.permission_key)) {
        return;
      }
      if (reqPerms.length > 0 && !reqPerms.every(p => hasExplicitRolePermission(auth, p))) {
        return;
      }
      if (!hasExplicitRolePermission(auth, 'charges.view')) {
        return;
      }
    } else if (eventData.model === 'AiTriggerAlert' || eventData.model === 'AiTrigger') {
      const hasTriggersPerm = typeof auth.canViewAiTriggers === 'boolean'
        ? auth.canViewAiTriggers
        : hasExplicitRolePermission(auth, 'ai.triggers.view');
      if (!hasTriggersPerm) {
        return;
      }
      const targetUserId = rd.target_user_id ?? rd.user_id;
      if (targetUserId && (!auth.user?.id || Number(targetUserId) !== Number(auth.user.id))) {
        return;
      }
      if (eventData.permission_key && !hasExplicitRolePermission(auth, eventData.permission_key)) {
        return;
      }
    } else if (
      eventData.model === 'AiProactiveAlert' ||
      eventData.model === 'AiProactiveAlertState' ||
      eventData.model === 'AiProactiveReport'
    ) {
      const hasProactivePerm = typeof auth.canViewAiProactive === 'boolean'
        ? auth.canViewAiProactive
        : hasExplicitRolePermission(auth, 'ai.proactive.view');
      if (!hasProactivePerm) {
        return;
      }
      const targetUserId = rd.target_user_id ?? rd.user_id;
      if (targetUserId && (!auth.user?.id || Number(targetUserId) !== Number(auth.user.id))) {
        return;
      }
      if (eventData.permission_key && !hasExplicitRolePermission(auth, eventData.permission_key)) {
        return;
      }
    } else if (eventData.permission_key && !auth.hasPermission(eventData.permission_key)) {
      return;
    }

    const createdAt = eventData.timestamp || new Date().toISOString();
    const isDuplicate = notifications.value.slice(0, 15).some(n =>
      n.type === eventData.model &&
      n.action === eventData.action &&
      Number(n.record_id || 0) === Number(eventData.record_id || 0) &&
      Number(n.actor_id || 0) === Number(eventData.actor_id || 0) &&
      Boolean(n.data?.is_bulk_summary) === Boolean(rd.is_bulk_summary) &&
      n.created_at === createdAt
    );
    if (isDuplicate) return;

    let notifData = rd;
    if (eventData.model === 'SparePart' || eventData.model === 'SparePartCategory' || eventData.model === 'SparePartMovement') {
      const supplierName = typeof rd.supplier === 'object' ? rd.supplier?.name : rd.supplier;
      const catName = typeof rd.category === 'object'
        ? (rd.category?.name_fr || rd.category?.name || rd.category?.name_en || rd.category?.name_es)
        : rd.category;
      notifData = {
        ...rd,
        tracking: rd.tracking || rd.reference || rd.code || rd.name || '',
        partner_name: rd.partner_name || rd.recipient_name || rd.machine_name || supplierName || '',
        supplier: supplierName || '',
        category: catName || '',
        price: rd.price ?? (eventData.model === 'SparePartMovement' ? rd.total_cost : rd.unit_price),
      };
    }

    // Build a notification object matching the DB format
    const resolvedNotifId = rd.notification_id || eventData.notification_id || `rt_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`;
    const notification = {
      id: resolvedNotifId,
      user_id: auth.user?.id,
      type: eventData.model,
      action: eventData.action,
      record_id: eventData.record_id ?? 0,
      data: notifData,
      actor_name: eventData.user_name,
      actor_id: eventData.actor_id,
      permission_key: eventData.permission_key,
      read_at: null,
      created_at: createdAt,
    };

    // Prepend to the list
    notifications.value.unshift(notification);

    // Cap at 100 in memory
    if (notifications.value.length > 100) {
      notifications.value = notifications.value.slice(0, 100);
    }

    // Increment unread count
    unreadCount.value++;
  }

  /**
   * Get the router location for a notification click.
   */
  function getRouteForNotification(notification) {
    if (!notification) return null;
    const rd = notification.data || {};
    if (notification.type === 'RapportANouveau') {
      const routeName = rd.partner_type === 'client' ? 'list_client_invoice' : 'list_supplier_invoice';
      const q = { tab: 'rapport_a_nouveau' };
      if (rd.year) q.year = rd.year;
      return { name: routeName, query: q };
    }
    if (notification.type === 'AiTriggerAlert') {
      if (typeof rd.route_path === 'string' && rd.route_path.trim() !== '') {
        return rd.route_path.trim();
      }
      if (typeof rd.route_name === 'string' && rd.route_name.trim() !== '') {
        return { name: rd.route_name.trim() };
      }
      return null;
    }
    if (notification.type === 'charge_reminder' || notification.type === 'ChargeReminder') {
      if (typeof rd.route_path === 'string' && rd.route_path.trim() !== '') {
        return rd.route_path.trim();
      }
      const isTriggerAlert = !notification.action || notification.action === 'threshold_reached' || notification.action === 'triggered';
      const targetChargeId = Number(rd.triggered_charge_id || rd.charge_id || (isTriggerAlert ? notification.record_id : 0) || 0);
      if (targetChargeId > 0) {
        return { name: 'view_charge', params: { id: targetChargeId } };
      }
      return { name: 'list_charge', query: { tab: 'reminders' } };
    }
    if (typeof rd.route_path === 'string' && rd.route_path.trim() !== '') {
      return rd.route_path.trim();
    }
    const isBulkSummary = Boolean(rd.is_bulk_summary || notification.action === 'bulk_updated');
    const recId = Number(notification.record_id || 0);
    if ((isBulkSummary || !recId) && listRouteMap[notification.type]) {
      return { ...listRouteMap[notification.type] };
    }

    const route = routeMap[notification.type];
    if (!route) return null;
    if (route.paramKey && recId) {
      return {
        name: route.name,
        params: { [route.paramKey]: notification.record_id },
        ...(route.query ? { query: route.query } : {}),
      };
    }
    if (route.query) {
      return { name: route.name, query: route.query };
    }
    return { name: route.name };
  }

  function getColorForModule(type) {
    return colorMap[type] || '#78909C';
  }

  function getIconForModule(type) {
    return iconMap[type] || 'mdi-bell-outline';
  }

  function getI18nKeyForModule(type) {
    return i18nKeyMap[type] || type;
  }

  /**
   * Get a relative time string from an ISO date.
   */
  function getRelativeTime(dateStr, t) {
    const now = new Date();
    const date = new Date(dateStr);
    const diffMs = now - date;
    const diffMin = Math.floor(diffMs / 60000);
    const diffHrs = Math.floor(diffMs / 3600000);
    const diffDays = Math.floor(diffMs / 86400000);

    if (diffMin < 1)  return t('just_now');
    if (diffMin < 60) return t('minutes_ago', { count: diffMin });
    if (diffHrs < 24) return t('hours_ago',   { count: diffHrs });
    return t('days_ago', { count: diffDays });
  }

  /* ── Init ────────────────────────────────────── */
  function init() {
    fetchNotifications(1);
    fetchUnreadCount();
  }

  return {
    // State
    notifications,
    unreadCount,
    loading,
    hasMore,
    currentPage,
    // Actions
    init,
    fetchNotifications,
    fetchUnreadCount,
    markAsRead,
    markAllAsRead,
    handleRealtimeNotification,
    getRouteForNotification,
    getColorForModule,
    getIconForModule,
    getI18nKeyForModule,
    getRelativeTime,
  };
});
