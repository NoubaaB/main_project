import { ref, reactive, computed, watch, provide, inject, onMounted, onActivated, onDeactivated, onBeforeUnmount, getCurrentInstance } from 'vue';
import mitt from '@/plugins/mitt.js';
import { useWarehouse } from '@/stores/Warehouse';
import { useClient } from '@/stores/Client';
import { useSupplier } from '@/stores/Supplier';
import { useAuth } from '@/stores/Auth';
import { useI18n } from '@/plugins/i18n';
import { getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

const WAREHOUSE_SYNC_KEY = Symbol('WarehouseSync');

const MODEL_WORKSPACE_MAP = {
  Warehouse: ['company', 'clients', 'explorers', 'intelligence'],
  WarehouseCategory: ['company', 'clients', 'explorers', 'intelligence'],
  WarehouseBalance: ['company', 'clients', 'explorers', 'intelligence'],
  WarehouseBalanceOperation: ['company', 'clients', 'explorers', 'intelligence'],
  StockLot: ['company', 'clients', 'explorers', 'intelligence'],
  StockLotMovement: ['company', 'clients', 'explorers', 'intelligence'],
  Inventory: ['company', 'clients', 'explorers', 'intelligence'],
  WarehouseTransfer: ['company', 'clients', 'explorers', 'intelligence'],
  WarehouseStockReset: ['company', 'clients', 'explorers', 'intelligence'],
  Charge: ['company', 'clients', 'explorers', 'intelligence'],
  Production: ['company', 'clients', 'explorers', 'intelligence'],
  Shipping: ['company', 'clients', 'explorers', 'intelligence'],
  DetailCharge: ['company', 'clients', 'explorers', 'intelligence'],
  DetailProduction: ['company', 'clients', 'explorers', 'intelligence'],
  DetailShipping: ['company', 'clients', 'explorers', 'intelligence'],
  FishTypeWap: ['company', 'explorers', 'intelligence'],
  Client: ['clients', 'company', 'explorers'],
  Supplier: ['clients', 'company', 'explorers'],
  SejourRate: ['clients', 'company', 'explorers'],
};

const ALL_RELEVANT_MODELS = new Set(Object.keys(MODEL_WORKSPACE_MAP));

function createWarehouseSyncState(initialWorkspace = 'company') {
  const warehouseStore = useWarehouse();
  const clientStore = useClient();
  const supplierStore = useSupplier();
  const authStore = useAuth();
  const { t, te } = useI18n();

  const safeT = (key, fallback) => {
    try {
      return te && te(key) ? t(key) : (fallback || key);
    } catch {
      return fallback || key;
    }
  };

  const activeWorkspace = ref(initialWorkspace);
  const isActive = ref(true);
  const staleWorkspaces = ref(new Set());
  const lastSyncAt = ref(null);
  const syncLoading = ref(false);
  const refreshCallbacks = new Map();
  let lastWsSeq = getWsReconnectSeq();

  // Rule 5 Summary Snackbar state
  const summarySnackbar = reactive({
    show: false,
    title: '',
    message: '',
    color: '#a21ee5',
    icon: 'mdi-check-circle',
    details: null,
  });
  const snackbarProgress = ref(100);
  let snackbarInterval = null;

  // Coalescing buffer for WS events (1000ms window)
  let coalesceTimer = null;
  const bufferedEvents = new Map();
  const bufferedRemoteEvents = new Map();
  let bufferedPartnerModels = new Set();
  let listenerBound = false;

  const mapWarehouseItem = (w) => ({
    ...w,
    title: w.name,
    value: w.id,
  });

  const allWarehouses = computed(() =>
    (warehouseStore.merchandiseWarehouses || []).map(mapWarehouseItem)
  );
  const merchandiseWarehouses = computed(() =>
    (warehouseStore.merchandiseWarehouses || []).map(mapWarehouseItem)
  );
  const companyWarehouses = computed(() =>
    (warehouseStore.companyWarehouses || []).map(mapWarehouseItem)
  );
  const thirdPartyWarehouses = computed(() =>
    (warehouseStore.thirdPartyWarehouses || []).map(mapWarehouseItem)
  );
  const sparePartsWarehouses = computed(() =>
    (warehouseStore.sparePartsWarehouses || []).map(mapWarehouseItem)
  );

  function closeSummarySnackbar() {
    if (snackbarInterval) {
      clearInterval(snackbarInterval);
      snackbarInterval = null;
    }
    summarySnackbar.show = false;
  }

  function triggerSummarySnackbar({
    title,
    message,
    color = '#a21ee5',
    icon = 'mdi-check-circle',
    details = null,
  }) {
    if (snackbarInterval) {
      clearInterval(snackbarInterval);
      snackbarInterval = null;
    }
    summarySnackbar.title = title || '';
    summarySnackbar.message = message || '';
    summarySnackbar.color = color || '#a21ee5';
    summarySnackbar.icon = icon || 'mdi-check-circle';
    summarySnackbar.details = details;
    summarySnackbar.show = true;
    snackbarProgress.value = 100;

    const step = 100 / 80; // 8000ms countdown at 100ms tick
    snackbarInterval = setInterval(() => {
      snackbarProgress.value = Math.max(0, snackbarProgress.value - step);
      if (snackbarProgress.value <= 0) {
        closeSummarySnackbar();
      }
    }, 100);
  }

  function isWorkspaceStale(workspaceKey) {
    return staleWorkspaces.value.has(workspaceKey);
  }

  function markWorkspaceStale(workspaceKey) {
    if (!workspaceKey || staleWorkspaces.value.has(workspaceKey)) return;
    const next = new Set(staleWorkspaces.value);
    next.add(workspaceKey);
    staleWorkspaces.value = next;
  }

  function clearWorkspaceStale(workspaceKey) {
    if (!workspaceKey || !staleWorkspaces.value.has(workspaceKey)) return;
    const next = new Set(staleWorkspaces.value);
    next.delete(workspaceKey);
    staleWorkspaces.value = next;
  }

  function markAllOtherWorkspacesStale(currentKey = activeWorkspace.value) {
    const next = new Set(staleWorkspaces.value);
    ['company', 'clients', 'explorers', 'intelligence'].forEach((k) => {
      if (k !== currentKey) next.add(k);
    });
    staleWorkspaces.value = next;
  }

  let pendingWarehousesPromise = null;

  async function ensureWarehousesLoaded(force = false) {
    warehouseStore.initSync();
    if (!force && Array.isArray(warehouseStore.list) && warehouseStore.list.length > 0) {
      return warehouseStore.list;
    }
    if (!force && pendingWarehousesPromise) {
      return pendingWarehousesPromise;
    }
    pendingWarehousesPromise = warehouseStore.fetchWarehouses().finally(() => {
      pendingWarehousesPromise = null;
    });
    return pendingWarehousesPromise;
  }

  async function runWorkspaceRefresh(workspaceKey, opts = {}) {
    const fn = refreshCallbacks.get(workspaceKey);
    if (typeof fn !== 'function') return;
    clearWorkspaceStale(workspaceKey);
    syncLoading.value = true;
    try {
      await fn(opts);
      lastSyncAt.value = new Date().toISOString();
    } finally {
      syncLoading.value = false;
    }
  }

  async function refreshActiveWorkspace(force = true) {
    if (force) {
      markAllOtherWorkspacesStale(activeWorkspace.value);
    }
    await runWorkspaceRefresh(activeWorkspace.value, { force });
  }

  function registerWorkspaceRefresh(workspaceKey, fn) {
    if (!workspaceKey || typeof fn !== 'function') return () => {};
    refreshCallbacks.set(workspaceKey, fn);

    // If this workspace was already marked stale before mounting/activating, run immediately if active
    if (activeWorkspace.value === workspaceKey && isWorkspaceStale(workspaceKey)) {
      runWorkspaceRefresh(workspaceKey, { silent: true });
    }

    const unregister = () => {
      if (refreshCallbacks.get(workspaceKey) === fn) {
        refreshCallbacks.delete(workspaceKey);
      }
    };

    if (getCurrentInstance()) {
      onBeforeUnmount(unregister);
    }
    return unregister;
  }

  watch(activeWorkspace, (nextTab) => {
    if (isWorkspaceStale(nextTab)) {
      runWorkspaceRefresh(nextTab, { silent: true });
    }
  });

  function markWorkspacesStale(workspaceKeys = []) {
    if (!workspaceKeys || !workspaceKeys.length) return;
    const next = new Set(staleWorkspaces.value);
    let changed = false;
    workspaceKeys.forEach((k) => {
      if (k && !next.has(k)) {
        next.add(k);
        changed = true;
      }
    });
    if (changed) {
      staleWorkspaces.value = next;
    }
  }

  function flushCoalescedEvents() {
    coalesceTimer = null;
    if (bufferedEvents.size === 0) return;

    const affected = new Set();
    bufferedEvents.forEach((_, model) => {
      (MODEL_WORKSPACE_MAP[model] || []).forEach((ws) => affected.add(ws));
    });
    const remoteParts = [];
    bufferedRemoteEvents.forEach((count, model) => {
      remoteParts.push(count > 1 ? `${model} ×${count}` : model);
    });
    const partnerModels = new Set(bufferedPartnerModels);
    bufferedEvents.clear();
    bufferedRemoteEvents.clear();
    bufferedPartnerModels.clear();

    // If hub is deactivated in <keep-alive>, mark ALL affected workspaces stale
    // (including activeWorkspace) so onActivated() flushes cleanly when the user returns.
    if (!isActive.value) {
      markWorkspacesStale([...affected]);
      partnerModels.forEach((m) => bufferedPartnerModels.add(m));
      return;
    }

    // Mark inactive workspaces stale instead of background refetching them
    const nextStale = new Set(staleWorkspaces.value);
    let shouldRefreshActive = false;
    affected.forEach((ws) => {
      if (ws === activeWorkspace.value) {
        shouldRefreshActive = true;
      } else {
        nextStale.add(ws);
      }
    });
    staleWorkspaces.value = nextStale;

    if (partnerModels.has('Client') && typeof clientStore.fetchClients === 'function') {
      clientStore.fetchClients();
    }
    if (partnerModels.has('Supplier') && typeof supplierStore.fetchSuppliers === 'function') {
      supplierStore.fetchSuppliers();
    }

    if (shouldRefreshActive) {
      runWorkspaceRefresh(activeWorkspace.value, { silent: true });
    }

    lastWsSeq = getWsReconnectSeq();
    lastSyncAt.value = new Date().toISOString();
    if (remoteParts.length > 0) {
      triggerSummarySnackbar({
        title: safeT('stock_updated_notification', 'Real-Time Stock Sync'),
        message: remoteParts.join(', '),
        color: '#a21ee5',
        icon: 'mdi-sync',
      });
    }
  }

  function onModelChanged(d) {
    if (!d || !d.model || !ALL_RELEVANT_MODELS.has(d.model)) return;

    if (!isActive.value) {
      // Keep-alive tab is currently inactive: mark affected workspaces stale without
      // firing background fetches or hidden snackbars; flushed on onActivated().
      markWorkspacesStale(MODEL_WORKSPACE_MAP[d.model] || []);
      if (d.model === 'Client' || d.model === 'Supplier') {
        bufferedPartnerModels.add(d.model);
      }
      return;
    }

    const isOwnActor = Boolean(
      d?._local ||
      d?._isOwnAction ||
      (d?.actor_id && Number(d.actor_id) === Number(authStore.user?.id || 0))
    );

    bufferedEvents.set(d.model, (bufferedEvents.get(d.model) || 0) + 1);
    if (!isOwnActor) {
      bufferedRemoteEvents.set(d.model, (bufferedRemoteEvents.get(d.model) || 0) + 1);
    }
    if (d.model === 'Client' || d.model === 'Supplier') {
      bufferedPartnerModels.add(d.model);
    }

    if (coalesceTimer) {
      clearTimeout(coalesceTimer);
    }
    coalesceTimer = setTimeout(flushCoalescedEvents, 1000);
  }

  function setActive(active) {
    const nextActive = Boolean(active);
    if (!nextActive) {
      isActive.value = false;
      if (coalesceTimer) {
        clearTimeout(coalesceTimer);
        coalesceTimer = null;
      }
      if (bufferedEvents.size > 0) {
        const pendingAffected = new Set();
        bufferedEvents.forEach((_, model) => {
          (MODEL_WORKSPACE_MAP[model] || []).forEach((ws) => pendingAffected.add(ws));
        });
        bufferedEvents.clear();
        bufferedRemoteEvents.clear();
        markWorkspacesStale([...pendingAffected]);
      }
      return;
    }

    isActive.value = true;
    if (hasMissedWsSince(lastWsSeq)) {
      markWorkspacesStale(['company', 'clients', 'explorers', 'intelligence']);
      lastWsSeq = getWsReconnectSeq();
    }

    if (bufferedPartnerModels.size > 0) {
      const partnersToRefresh = new Set(bufferedPartnerModels);
      bufferedPartnerModels.clear();
      if (partnersToRefresh.has('Client') && typeof clientStore.fetchClients === 'function') {
        clientStore.fetchClients();
      }
      if (partnersToRefresh.has('Supplier') && typeof supplierStore.fetchSuppliers === 'function') {
        supplierStore.fetchSuppliers();
      }
    }

    if (isWorkspaceStale(activeWorkspace.value)) {
      runWorkspaceRefresh(activeWorkspace.value, { silent: true });
    }
  }

  function bindSyncListeners() {
    warehouseStore.initSync();
    if (listenerBound) return;
    listenerBound = true;
    mitt.on('model-changed', onModelChanged);
  }

  function unbindSyncListeners() {
    if (!listenerBound) return;
    listenerBound = false;
    mitt.off('model-changed', onModelChanged);
  }

  function cleanup() {
    unbindSyncListeners();
    if (coalesceTimer) {
      clearTimeout(coalesceTimer);
      coalesceTimer = null;
    }
    closeSummarySnackbar();
  }

  return {
    activeWorkspace,
    isActive,
    setActive,
    staleWorkspaces,
    isWorkspaceStale,
    markWorkspaceStale,
    clearWorkspaceStale,
    markAllOtherWorkspacesStale,
    registerWorkspaceRefresh,
    refreshActiveWorkspace,
    lastSyncAt,
    syncLoading,
    warehouseStore,
    allWarehouses,
    merchandiseWarehouses,
    companyWarehouses,
    thirdPartyWarehouses,
    sparePartsWarehouses,
    ensureWarehousesLoaded,
    summarySnackbar,
    snackbarProgress,
    triggerSummarySnackbar,
    closeSummarySnackbar,
    bindSyncListeners,
    unbindSyncListeners,
    cleanup,
  };
}

export function provideWarehouseSync(initialWorkspace = 'company') {
  const state = createWarehouseSyncState(initialWorkspace);
  provide(WAREHOUSE_SYNC_KEY, state);

  onMounted(() => {
    state.setActive(true);
    state.bindSyncListeners();
    state.ensureWarehousesLoaded(false);
  });
  onActivated(() => {
    state.bindSyncListeners();
    state.setActive(true);
  });
  onDeactivated(() => {
    state.setActive(false);
  });
  onBeforeUnmount(() => {
    state.cleanup();
  });

  return state;
}

export function useWarehouseSync() {
  const injected = inject(WAREHOUSE_SYNC_KEY, null);
  if (injected) return injected;

  const localState = createWarehouseSyncState('company');
  if (getCurrentInstance()) {
    onMounted(() => {
      localState.setActive(true);
      localState.bindSyncListeners();
      localState.ensureWarehousesLoaded(false);
    });
    onActivated(() => {
      localState.bindSyncListeners();
      localState.setActive(true);
    });
    onDeactivated(() => {
      localState.setActive(false);
    });
    onBeforeUnmount(() => {
      localState.cleanup();
    });
  }
  return localState;
}
