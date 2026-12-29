import {
  ref,
  watch,
  nextTick,
  onMounted,
  onActivated,
  onDeactivated,
  onBeforeUnmount,
  getCurrentInstance,
} from 'vue';
import { useRoute, useRouter } from 'vue-router';

/**
 * Checks whether a route name matches a single route name or a list of route names.
 *
 * @param {string|symbol|null|undefined} currentName
 * @param {string|string[]|null|undefined} routeNames
 * @returns {boolean}
 */
export function matchesRouteName(currentName, routeNames) {
  if (!currentName || !routeNames) return false;
  if (Array.isArray(routeNames)) {
    return routeNames.includes(currentName);
  }
  if (typeof routeNames === 'string') {
    return currentName === routeNames;
  }
  return false;
}

/**
 * Extracts a normalized single query string value (or undefined if absent/empty).
 *
 * @param {unknown} raw
 * @returns {string|undefined}
 */
function normalizeQueryValue(raw) {
  const value = Array.isArray(raw) ? raw[0] : raw;
  if (value === undefined || value === null || value === '') {
    return undefined;
  }
  return String(value);
}

/**
 * Builds the next query object by cloning current query params (preserving all
 * unrelated params like year, supplier_id, client_id, invoice_id, edit, etc.)
 * and setting or deleting the target tab param.
 *
 * @param {Record<string, any>|null|undefined} currentQuery
 * @param {string} param
 * @param {string|number|null|undefined} serializedValue
 * @returns {Record<string, any>}
 */
export function buildSegmentedTabQuery(currentQuery, param, serializedValue) {
  const nextQuery = { ...(currentQuery || {}) };
  if (serializedValue === null || serializedValue === undefined || serializedValue === '') {
    delete nextQuery[param];
  } else {
    nextQuery[param] = String(serializedValue);
  }
  return nextQuery;
}

/**
 * Order-independent equality comparison for Vue Router query objects.
 *
 * @param {Record<string, any>|null|undefined} a
 * @param {Record<string, any>|null|undefined} b
 * @returns {boolean}
 */
export function areQueriesEqual(a, b) {
  const qa = a || {};
  const qb = b || {};
  const keysA = Object.keys(qa).filter((k) => qa[k] !== undefined);
  const keysB = Object.keys(qb).filter((k) => qb[k] !== undefined);
  if (keysA.length !== keysB.length) return false;

  for (const key of keysA) {
    if (!Object.prototype.hasOwnProperty.call(qb, key) || qb[key] === undefined) {
      return false;
    }
    const va = qa[key];
    const vb = qb[key];
    if (Array.isArray(va) || Array.isArray(vb)) {
      if (!Array.isArray(va) || !Array.isArray(vb) || va.length !== vb.length) {
        return false;
      }
      for (let i = 0; i < va.length; i++) {
        if (String(va[i]) !== String(vb[i])) return false;
      }
    } else if (String(va) !== String(vb)) {
      return false;
    }
  }
  return true;
}

/**
 * Creates a Vue 3 Options API mixin that synchronizes a SegmentedPillToggle tab
 * with a URL query parameter using `router.push(...)` while strictly isolating
 * deactivated `<keep-alive>` instances from foreign routes.
 *
 * @param {Object} options
 * @param {string|string[]} options.routeNames
 * @param {string|null|false} [options.prop='activeTab']
 * @param {string} [options.param='tab']
 * @param {any} [options.defaultTab=0]
 * @param {(val: any, vm: any) => (string|null|undefined)} [options.toQuery]
 * @param {(q: string|undefined, vm: any) => any} [options.fromQuery]
 * @param {(val: any, vm: any) => boolean} [options.isAllowed]
 * @param {(vm: any) => any} [options.getTab]
 * @param {(vm: any, val: any) => void} [options.setTab]
 * @param {(val: any, vm: any, meta: { source: string, changed?: boolean }) => void} [options.onTabSynced]
 * @param {string|((val: any, vm: any, currentRoute: any) => string)|null} [options.targetRouteName]
 */
export function createSegmentedTabMixin(options = {}) {
  const {
    routeNames,
    prop = 'activeTab',
    param = 'tab',
    defaultTab = 0,
    toQuery = null,
    fromQuery = null,
    isAllowed = null,
    getTab = null,
    setTab = null,
    onTabSynced = null,
    targetRouteName = null,
  } = options;

  const propName = prop && typeof prop === 'string' ? prop : null;

  const resolveDefault = (vm) => (typeof defaultTab === 'function' ? defaultTab(vm) : defaultTab);

  const resolveAllowed = (candidate, vm) => {
    if (typeof isAllowed === 'function') {
      try {
        if (!isAllowed(candidate, vm)) {
          return resolveDefault(vm);
        }
      } catch (_) {
        return resolveDefault(vm);
      }
    }
    return candidate;
  };

  const serializeTab = (val, vm) => {
    if (typeof toQuery === 'function') {
      return toQuery(val, vm);
    }
    const def = resolveDefault(vm);
    if (val === def || val === null || val === undefined || val === '') {
      return null;
    }
    return String(val);
  };

  const deserializeTab = (rawQueryVal, vm) => {
    const candidate = typeof fromQuery === 'function'
      ? fromQuery(rawQueryVal, vm)
      : (rawQueryVal === undefined ? resolveDefault(vm) : rawQueryVal);
    return resolveAllowed(candidate, vm);
  };

  const readCurrentTab = (vm) => {
    if (typeof getTab === 'function') return getTab(vm);
    if (propName) return vm[propName];
    return undefined;
  };

  const writeCurrentTab = (vm, val) => {
    if (typeof setTab === 'function') {
      setTab(vm, val);
    } else if (propName) {
      vm[propName] = val;
    }
  };

  const scheduleSyncUnlock = (vm) => {
    const unlock = () => {
      vm._segTabSyncDepth = Math.max(0, (vm._segTabSyncDepth || 1) - 1);
      vm._segTabSyncing = vm._segTabSyncDepth > 0;
    };
    if (typeof vm.$nextTick === 'function') {
      vm.$nextTick(unlock);
    } else {
      nextTick(unlock);
    }
  };

  const watchDef = {
    '$route.fullPath'() {
      if (!this._segTabActive || !matchesRouteName(this.$route?.name, routeNames)) {
        return;
      }
      this.syncSegmentedTabFromRoute('route');
    },
  };

  if (propName) {
    watchDef[propName] = function segmentedTabPropWatcher(newVal, oldVal) {
      if (!this._segTabActive || this._segTabSyncing || (this._segTabSyncDepth || 0) > 0) {
        return;
      }
      if (!matchesRouteName(this.$route?.name, routeNames)) {
        return;
      }

      const resolvedVal = resolveAllowed(newVal, this);
      if (resolvedVal !== newVal) {
        this._segTabSyncDepth = (this._segTabSyncDepth || 0) + 1;
        this._segTabSyncing = true;
        writeCurrentTab(this, resolvedVal);
        scheduleSyncUnlock(this);
      }

      this._pushSegmentedTabQuery(resolvedVal);

      if (typeof onTabSynced === 'function' && resolvedVal !== oldVal) {
        onTabSynced(resolvedVal, this, { source: 'user', changed: true });
      }
    };
  }

  return {
    data() {
      if (!propName) return {};
      const computedOpts = this.$options?.computed;
      if (computedOpts && Object.prototype.hasOwnProperty.call(computedOpts, propName)) {
        return {};
      }
      return {
        [propName]: resolveDefault(this),
      };
    },

    created() {
      this._segTabActive = false;
      this._segTabSyncing = false;
      this._segTabSyncDepth = 0;
      this._segTabLastSyncedPath = null;
    },

    mounted() {
      this._segTabActive = true;
      this.syncSegmentedTabFromRoute('mounted');
    },

    activated() {
      const wasInactive = !this._segTabActive;
      this._segTabActive = true;
      const curFullPath = this.$route?.fullPath || this.$route?.path || null;
      if (wasInactive || this._segTabLastSyncedPath !== curFullPath) {
        this.syncSegmentedTabFromRoute('activated');
      }
    },

    deactivated() {
      this._segTabActive = false;
      this._segTabLastSyncedPath = null;
    },

    beforeUnmount() {
      this._segTabActive = false;
      this._segTabLastSyncedPath = null;
    },

    watch: watchDef,

    methods: {
      syncSegmentedTabFromRoute(source = 'route') {
        if (!this._segTabActive || !this.$route || !matchesRouteName(this.$route.name, routeNames)) {
          return undefined;
        }

        const rawQueryVal = normalizeQueryValue(this.$route.query?.[param]);
        const targetVal = deserializeTab(rawQueryVal, this);
        const currentVal = readCurrentTab(this);
        const changed = currentVal !== targetVal;

        this._segTabLastSyncedPath = this.$route.fullPath || this.$route.path || null;

        if (changed) {
          this._segTabSyncDepth = (this._segTabSyncDepth || 0) + 1;
          this._segTabSyncing = true;
          writeCurrentTab(this, targetVal);
          scheduleSyncUnlock(this);
        }

        if (typeof onTabSynced === 'function' && (changed || source === 'mounted' || source === 'activated')) {
          onTabSynced(targetVal, this, { source, changed });
        }

        return targetVal;
      },

      _pushSegmentedTabQuery(val) {
        if (!this._segTabActive || !this.$route || !this.$router) {
          return Promise.resolve(false);
        }
        if (!matchesRouteName(this.$route.name, routeNames)) {
          return Promise.resolve(false);
        }

        const resolvedVal = resolveAllowed(val, this);
        const serialized = serializeTab(resolvedVal, this);
        const nextQuery = buildSegmentedTabQuery(this.$route.query, param, serialized);

        const resolvedRouteName = typeof targetRouteName === 'function'
          ? (targetRouteName(resolvedVal, this, this.$route) || this.$route.name)
          : (targetRouteName || this.$route.name);

        const sameRouteName = resolvedRouteName === this.$route.name;
        if (sameRouteName && areQueriesEqual(this.$route.query, nextQuery)) {
          return Promise.resolve(false);
        }

        const location = {
          name: resolvedRouteName,
          query: nextQuery,
        };
        if (sameRouteName && this.$route.params && Object.keys(this.$route.params).length > 0) {
          location.params = { ...this.$route.params };
        }

        try {
          return Promise.resolve(this.$router.push(location)).catch(() => {});
        } catch (_) {
          return Promise.resolve(false);
        }
      },

      pushSegmentedTab(val) {
        if (!this._segTabActive || !this.$route || !matchesRouteName(this.$route.name, routeNames)) {
          return Promise.resolve(false);
        }

        const resolvedVal = resolveAllowed(val, this);
        const prevVal = readCurrentTab(this);
        const changed = prevVal !== resolvedVal;

        if (changed) {
          this._segTabSyncDepth = (this._segTabSyncDepth || 0) + 1;
          this._segTabSyncing = true;
          writeCurrentTab(this, resolvedVal);
          scheduleSyncUnlock(this);
        }

        const navResult = this._pushSegmentedTabQuery(resolvedVal);

        if (typeof onTabSynced === 'function' && changed) {
          onTabSynced(resolvedVal, this, { source: 'user', changed: true });
        }

        return navResult;
      },

      setSegmentedTab(val) {
        return this.pushSegmentedTab(val);
      },
    },
  };
}

/**
 * Vue 3 Composition API composable for `<script setup>` components with identical
 * `<keep-alive>` isolation, route-name guarding, `router.push(...)` history recording,
 * permission checks, and unrelated query parameter preservation.
 *
 * @param {Object} options
 * @param {string|string[]} options.routeNames
 * @param {string} [options.param='tab']
 * @param {any} [options.defaultTab=0]
 * @param {(val: any) => (string|null|undefined)} [options.toQuery]
 * @param {(q: string|undefined) => any} [options.fromQuery]
 * @param {(val: any) => boolean} [options.isAllowed]
 * @param {() => any} [options.getTab]
 * @param {(val: any) => void} [options.setTab]
 * @param {(val: any, meta: { source: string, changed?: boolean }) => void} [options.onTabSynced]
 * @param {string|((val: any, currentRoute: any) => string)|null} [options.targetRouteName]
 * @param {any} [options.route]  Optional injected route (defaults to useRoute())
 * @param {any} [options.router] Optional injected router (defaults to useRouter())
 */
export function useSegmentedTabRoute(options = {}) {
  const {
    routeNames,
    param = 'tab',
    defaultTab = 0,
    toQuery = null,
    fromQuery = null,
    isAllowed = null,
    getTab = null,
    setTab = null,
    onTabSynced = null,
    targetRouteName = null,
  } = options;

  const route = options.route || useRoute();
  const router = options.router || useRouter();

  const resolveDefault = () => (typeof defaultTab === 'function' ? defaultTab() : defaultTab);

  const resolveAllowed = (candidate) => {
    if (typeof isAllowed === 'function') {
      try {
        if (!isAllowed(candidate)) {
          return resolveDefault();
        }
      } catch (_) {
        return resolveDefault();
      }
    }
    return candidate;
  };

  const serializeTab = (val) => {
    if (typeof toQuery === 'function') {
      return toQuery(val);
    }
    const def = resolveDefault();
    if (val === def || val === null || val === undefined || val === '') {
      return null;
    }
    return String(val);
  };

  const deserializeTab = (rawQueryVal) => {
    const candidate = typeof fromQuery === 'function'
      ? fromQuery(rawQueryVal)
      : (rawQueryVal === undefined ? resolveDefault() : rawQueryVal);
    return resolveAllowed(candidate);
  };

  const activeTab = ref(
    typeof getTab === 'function' ? getTab() : resolveDefault()
  );

  const isActive = ref(false);
  let syncDepth = 0;
  let lastSyncedPath = null;

  const readCurrentTab = () => (typeof getTab === 'function' ? getTab() : activeTab.value);

  const writeCurrentTab = (val) => {
    activeTab.value = val;
    if (typeof setTab === 'function') {
      setTab(val);
    }
  };

  const unlockSync = () => {
    nextTick(() => {
      syncDepth = Math.max(0, syncDepth - 1);
    });
  };

  const syncFromRoute = (source = 'route') => {
    if (!isActive.value || !route || !matchesRouteName(route.name, routeNames)) {
      return undefined;
    }

    const rawQueryVal = normalizeQueryValue(route.query?.[param]);
    const targetVal = deserializeTab(rawQueryVal);
    const currentVal = readCurrentTab();
    const changed = currentVal !== targetVal || activeTab.value !== targetVal;

    lastSyncedPath = route.fullPath || route.path || null;

    if (changed) {
      syncDepth += 1;
      writeCurrentTab(targetVal);
      unlockSync();
    }

    if (typeof onTabSynced === 'function' && (changed || source === 'mounted' || source === 'activated')) {
      onTabSynced(targetVal, { source, changed });
    }

    return targetVal;
  };

  const pushTabQuery = (val) => {
    if (!isActive.value || !route || !router || !matchesRouteName(route.name, routeNames)) {
      return Promise.resolve(false);
    }

    const resolvedVal = resolveAllowed(val);
    const serialized = serializeTab(resolvedVal);
    const nextQuery = buildSegmentedTabQuery(route.query, param, serialized);

    const resolvedRouteName = typeof targetRouteName === 'function'
      ? (targetRouteName(resolvedVal, route) || route.name)
      : (targetRouteName || route.name);

    const sameRouteName = resolvedRouteName === route.name;
    if (sameRouteName && areQueriesEqual(route.query, nextQuery)) {
      return Promise.resolve(false);
    }

    const location = {
      name: resolvedRouteName,
      query: nextQuery,
    };
    if (sameRouteName && route.params && Object.keys(route.params).length > 0) {
      location.params = { ...route.params };
    }

    try {
      return Promise.resolve(router.push(location)).catch(() => {});
    } catch (_) {
      return Promise.resolve(false);
    }
  };

  const setSegmentedTab = (val) => {
    if (!isActive.value || !route || !matchesRouteName(route.name, routeNames)) {
      return Promise.resolve(false);
    }

    const resolvedVal = resolveAllowed(val);
    const prevVal = readCurrentTab();
    const changed = prevVal !== resolvedVal || activeTab.value !== resolvedVal;

    if (changed) {
      syncDepth += 1;
      writeCurrentTab(resolvedVal);
      unlockSync();
    }

    const navResult = pushTabQuery(resolvedVal);

    if (typeof onTabSynced === 'function' && changed) {
      onTabSynced(resolvedVal, { source: 'user', changed: true });
    }

    return navResult;
  };

  // Watch route.fullPath only while active and on owned route(s)
  watch(
    () => route?.fullPath,
    () => {
      if (!isActive.value || !matchesRouteName(route?.name, routeNames)) {
        return;
      }
      syncFromRoute('route');
    }
  );

  // Allow v-model="activeTab" bindings directly on SegmentedPillToggle
  watch(activeTab, (newVal, oldVal) => {
    if (!isActive.value || syncDepth > 0 || !matchesRouteName(route?.name, routeNames)) {
      return;
    }

    const resolvedVal = resolveAllowed(newVal);
    if (resolvedVal !== newVal || typeof setTab === 'function') {
      syncDepth += 1;
      writeCurrentTab(resolvedVal);
      unlockSync();
    }

    pushTabQuery(resolvedVal);

    if (typeof onTabSynced === 'function' && resolvedVal !== oldVal) {
      onTabSynced(resolvedVal, { source: 'user', changed: true });
    }
  });

  const handleMount = () => {
    isActive.value = true;
    syncFromRoute('mounted');
  };

  const handleActivate = () => {
    const wasInactive = !isActive.value;
    isActive.value = true;
    const curFullPath = route?.fullPath || route?.path || null;
    if (wasInactive || lastSyncedPath !== curFullPath) {
      syncFromRoute('activated');
    }
  };

  const handleDeactivate = () => {
    isActive.value = false;
    lastSyncedPath = null;
  };

  if (getCurrentInstance()) {
    onMounted(handleMount);
    onActivated(handleActivate);
    onDeactivated(handleDeactivate);
    onBeforeUnmount(handleDeactivate);
  }

  return {
    activeTab,
    isActive,
    setSegmentedTab,
    pushSegmentedTab: setSegmentedTab,
    syncFromRoute,
    // Internal lifecycle hooks exposed for direct unit testing outside a DOM mount
    _lifecycle: {
      mount: handleMount,
      activate: handleActivate,
      deactivate: handleDeactivate,
    },
  };
}
