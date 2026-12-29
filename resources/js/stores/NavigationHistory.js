import { defineStore } from 'pinia';
import { getRouteMetadata } from '@/utils/routeMetadata';
import i18n from '@/plugins/i18n';

const STORAGE_KEY_RECENTS = 'jupiter_nav_recents';
const STORAGE_KEY_PINNED = 'jupiter_nav_pinned';
const IGNORE_ROUTES = ['login', 'register', 'error', 'error404', 'NotFound'];

function getStorage() {
  return typeof localStorage !== 'undefined' ? localStorage : null;
}

function getHistoryPosition() {
  if (typeof window === 'undefined') return null;
  const pos = window.history?.state?.position;
  return typeof pos === 'number' && Number.isFinite(pos) ? pos : null;
}

function normalizeStoredEntry(entry) {
  if (!entry || typeof entry !== 'object') return null;
  const fallbackPath = entry.path || (entry.name ? `/${String(entry.name)}` : '');
  const fullPath = entry.fullPath || fallbackPath;
  if (!fullPath) return null;

  return {
    ...entry,
    path: entry.path || fullPath.split('?')[0],
    fullPath,
  };
}

function loadNormalizedPages(storageKey) {
  const storage = getStorage();
  if (!storage) return [];
  try {
    const parsed = JSON.parse(storage.getItem(storageKey) || '[]');
    if (!Array.isArray(parsed)) return [];
    const seen = new Set();
    const out = [];
    for (const raw of parsed) {
      const normalized = normalizeStoredEntry(raw);
      if (!normalized || seen.has(normalized.fullPath)) continue;
      seen.add(normalized.fullPath);
      out.push(normalized);
    }
    return out;
  } catch (_) {
    return [];
  }
}

function persistPages(storageKey, list) {
  const storage = getStorage();
  if (!storage) return;
  try {
    storage.setItem(storageKey, JSON.stringify(list));
  } catch (_) {}
}

function extractQueryFromFullPath(fullPath) {
  if (!fullPath || typeof fullPath !== 'string') return {};
  const qIdx = fullPath.indexOf('?');
  if (qIdx === -1) return {};
  const query = {};
  try {
    const params = new URLSearchParams(fullPath.slice(qIdx + 1));
    for (const [key, value] of params.entries()) {
      query[key] = value;
    }
  } catch (_) {}
  return query;
}

export const useNavigationHistory = defineStore('navigationHistory', {
  state: () => ({
    stack: [],
    currentIndex: -1,
    pendingTargetIndex: null,
    _popstateDirection: 0,
    _popstateDelta: null,
    _lastHistoryPosition: null,
    _removeAfterEach: null,
    _popstateHandler: null,
    _keydownHandler: null,
    recentPages: loadNormalizedPages(STORAGE_KEY_RECENTS),
    pinnedPages: loadNormalizedPages(STORAGE_KEY_PINNED),
    historyMenuOpen: false,
    initialized: false,
  }),

  getters: {
    canGoBack: (state) => state.currentIndex > 0,
    canGoForward: (state) => state.currentIndex >= 0 && state.currentIndex < state.stack.length - 1,

    currentPage: (state) => (state.currentIndex >= 0 ? state.stack[state.currentIndex] : null),
    previousPage: (state) => (state.currentIndex > 0 ? state.stack[state.currentIndex - 1] : null),
    nextPage: (state) =>
      state.currentIndex >= 0 && state.currentIndex < state.stack.length - 1
        ? state.stack[state.currentIndex + 1]
        : null,

    // Entries before current page (newest previous first)
    backStack: (state) =>
      state.currentIndex > 0
        ? state.stack.slice(0, state.currentIndex).reverse()
        : [],

    // Entries after current page (next immediate first)
    forwardStack: (state) =>
      state.currentIndex >= 0 && state.currentIndex < state.stack.length - 1
        ? state.stack.slice(state.currentIndex + 1)
        : [],
  },

  actions: {
    init(router) {
      if (this.initialized || !router) return;
      this.initialized = true;
      this._lastHistoryPosition = getHistoryPosition();

      // Handle router navigation (respecting Vue Router 4's 3rd `failure` argument)
      const removeAfterEach = router.afterEach((to, from, failure) => {
        if (failure) {
          this.pendingTargetIndex = null;
          this._popstateDirection = 0;
          this._popstateDelta = null;
          const pos = getHistoryPosition();
          if (pos !== null) this._lastHistoryPosition = pos;
          return;
        }
        this.recordRoute(to);
        const pos = getHistoryPosition();
        if (pos !== null) this._lastHistoryPosition = pos;
      });
      this._removeAfterEach = typeof removeAfterEach === 'function' ? removeAfterEach : null;

      // Record current initial route if already active
      if (router.currentRoute?.value?.name) {
        this.recordRoute(router.currentRoute.value);
      }

      if (typeof window !== 'undefined') {
        // Track native browser Back / Forward (popstate) so currentIndex stays synced
        // without destroying forwardStack.
        this._popstateHandler = () => {
          const newPos = getHistoryPosition();
          if (newPos !== null && this._lastHistoryPosition !== null) {
            const delta = newPos - this._lastHistoryPosition;
            this._popstateDelta = delta;
            this._popstateDirection = delta < 0 ? -1 : (delta > 0 ? 1 : 'unknown');
          } else {
            this._popstateDelta = null;
            this._popstateDirection = 'unknown';
          }
        };
        window.addEventListener('popstate', this._popstateHandler);

        // Setup keyboard shortcuts: Alt+Left (Back), Alt+Right (Forward), Ctrl+H (History menu)
        this._keydownHandler = (e) => {
          if (e.altKey && e.key === 'ArrowLeft') {
            e.preventDefault();
            this.goBack(router);
          } else if (e.altKey && e.key === 'ArrowRight') {
            e.preventDefault();
            this.goForward(router);
          } else if ((e.ctrlKey || e.metaKey) && e.key?.toLowerCase() === 'h' && !e.shiftKey) {
            e.preventDefault();
            this.historyMenuOpen = !this.historyMenuOpen;
          }
        };
        window.addEventListener('keydown', this._keydownHandler);
      }
    },

    teardown() {
      if (typeof this._removeAfterEach === 'function') {
        this._removeAfterEach();
      }
      this._removeAfterEach = null;
      if (typeof window !== 'undefined') {
        if (this._popstateHandler) {
          window.removeEventListener('popstate', this._popstateHandler);
        }
        if (this._keydownHandler) {
          window.removeEventListener('keydown', this._keydownHandler);
        }
      }
      this._popstateHandler = null;
      this._keydownHandler = null;
      this.pendingTargetIndex = null;
      this._popstateDirection = 0;
      this._popstateDelta = null;
      this._lastHistoryPosition = null;
      this.initialized = false;
    },

    _refreshStackEntry(index, route, meta) {
      const entry = this.stack[index];
      if (!entry) return;
      entry.title = meta.title;
      entry.section = meta.section;
      entry.icon = meta.icon;
      entry.color = meta.color;
      entry.moduleKey = meta.moduleKey;
      entry.siblings = meta.siblings || [];
      entry.query = { ...(route.query || {}) };
      entry.params = { ...(route.params || {}) };
      entry.visitedAt = Date.now();
    },

    _resolvePopstateIndex(fullPath, direction, delta) {
      if (this.currentIndex < 0 || this.stack.length === 0) return -1;

      // 1. Exact delta match via window.history.state.position (supports multi-step history.go(-k))
      if (typeof delta === 'number' && delta !== 0) {
        const exactIdx = this.currentIndex + delta;
        if (exactIdx >= 0 && exactIdx < this.stack.length && this.stack[exactIdx]?.fullPath === fullPath) {
          return exactIdx;
        }
      }

      // 2. Immediate neighbor in the popstate direction
      if (direction === -1) {
        if (this.currentIndex > 0 && this.stack[this.currentIndex - 1]?.fullPath === fullPath) {
          return this.currentIndex - 1;
        }
        // Mixed SystemBar goBack() followed by Browser Back may revisit forward neighbor
        if (this.currentIndex + 1 < this.stack.length && this.stack[this.currentIndex + 1]?.fullPath === fullPath) {
          return this.currentIndex + 1;
        }
        // Closest match searching backwards (never findIndex from 0!)
        for (let i = this.currentIndex - 2; i >= 0; i--) {
          if (this.stack[i]?.fullPath === fullPath) return i;
        }
        return -1;
      }

      if (direction === 1) {
        if (this.currentIndex + 1 < this.stack.length && this.stack[this.currentIndex + 1]?.fullPath === fullPath) {
          return this.currentIndex + 1;
        }
        if (this.currentIndex > 0 && this.stack[this.currentIndex - 1]?.fullPath === fullPath) {
          return this.currentIndex - 1;
        }
        // Closest match searching forwards
        for (let i = this.currentIndex + 2; i < this.stack.length; i++) {
          if (this.stack[i]?.fullPath === fullPath) return i;
        }
        return -1;
      }

      // 3. Unknown direction popstate: check immediate neighbors (back first, then forward)
      if (direction === 'unknown') {
        if (this.currentIndex > 0 && this.stack[this.currentIndex - 1]?.fullPath === fullPath) {
          return this.currentIndex - 1;
        }
        if (this.currentIndex + 1 < this.stack.length && this.stack[this.currentIndex + 1]?.fullPath === fullPath) {
          return this.currentIndex + 1;
        }
      }

      return -1;
    },

    recordRoute(route) {
      const popDir = this._popstateDirection;
      const popDelta = this._popstateDelta;
      this._popstateDirection = 0;
      this._popstateDelta = null;

      if (!route || !route.name) {
        this.pendingTargetIndex = null;
        return;
      }
      if (IGNORE_ROUTES.includes(route.name)) {
        this.pendingTargetIndex = null;
        return;
      }

      const meta = getRouteMetadata(route);
      const fullPath = route.fullPath || route.path;

      // 1. Explicit SystemBar history navigation (goBack / goForward / jumpTo)
      if (this.pendingTargetIndex !== null) {
        const targetIdx = this.pendingTargetIndex;
        this.pendingTargetIndex = null;

        if (
          targetIdx >= 0 &&
          targetIdx < this.stack.length &&
          this.stack[targetIdx]?.fullPath === fullPath
        ) {
          this.currentIndex = targetIdx;
          this._refreshStackEntry(targetIdx, route, meta);
          this.addToRecents(route, meta);
          return;
        }
        // If a route guard redirected away from the expected target, fall through to normal push
      }

      // 2. Native Browser Back / Forward (popstate) — move pointer cleanly without wiping forwardStack
      if (popDir !== 0) {
        const matchedIdx = this._resolvePopstateIndex(fullPath, popDir, popDelta);
        if (matchedIdx !== -1) {
          this.currentIndex = matchedIdx;
          this._refreshStackEntry(matchedIdx, route, meta);
          this.addToRecents(route, meta);
          return;
        }
      }

      // 3. Navigating to the exact same fullPath as current: avoid duplicate entry
      if (this.currentPage && this.currentPage.fullPath === fullPath) {
        this._refreshStackEntry(this.currentIndex, route, meta);
        this.addToRecents(route, meta);
        return;
      }

      // 4. Truncate forward history stack when pushing a new route
      if (this.currentIndex >= 0 && this.currentIndex < this.stack.length - 1) {
        this.stack = this.stack.slice(0, this.currentIndex + 1);
      }

      const entry = {
        id: `${String(route.name)}_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
        name: route.name,
        path: route.path,
        fullPath,
        title: meta.title,
        section: meta.section,
        icon: meta.icon,
        color: meta.color,
        moduleKey: meta.moduleKey,
        siblings: meta.siblings || [],
        query: { ...(route.query || {}) },
        params: { ...(route.params || {}) },
        visitedAt: Date.now(),
      };

      this.stack.push(entry);

      if (this.stack.length > 50) {
        this.stack.shift();
      }

      this.currentIndex = this.stack.length - 1;
      this.addToRecents(route, meta);
    },

    addToRecents(route, meta) {
      const fullPath = route.fullPath || route.path;
      // Deduplicate strictly by fullPath so segmented-pill sub-views remain distinct
      this.recentPages = this.recentPages.filter((p) => p.fullPath !== fullPath);

      const recentEntry = {
        name: route.name,
        path: route.path,
        fullPath,
        title: meta.title,
        section: meta.section,
        icon: meta.icon,
        color: meta.color,
        moduleKey: meta.moduleKey,
        visitedAt: Date.now(),
      };

      this.recentPages.unshift(recentEntry);

      if (this.recentPages.length > 25) {
        this.recentPages.pop();
      }

      persistPages(STORAGE_KEY_RECENTS, this.recentPages);
    },

    _navigateToStackIndex(targetIdx, router) {
      if (!router || targetIdx < 0 || targetIdx >= this.stack.length) {
        return Promise.resolve(null);
      }
      const target = this.stack[targetIdx];
      if (!target) return Promise.resolve(null);

      this.pendingTargetIndex = targetIdx;
      this._popstateDirection = 0;
      this._popstateDelta = null;

      let pushResult;
      try {
        pushResult = router.push(target.fullPath);
      } catch (err) {
        if (this.pendingTargetIndex === targetIdx) {
          this.pendingTargetIndex = null;
        }
        return Promise.resolve(err);
      }

      return Promise.resolve(pushResult).then(
        (failure) => {
          if (failure) {
            if (this.pendingTargetIndex === targetIdx) {
              this.pendingTargetIndex = null;
            }
          } else if (this.pendingTargetIndex === targetIdx) {
            // Resolved cleanly without firing afterEach (e.g. redundant current fullPath)
            const curFull = router.currentRoute?.value?.fullPath || router.currentRoute?.value?.path;
            if (curFull === target.fullPath) {
              this.currentIndex = targetIdx;
            }
            this.pendingTargetIndex = null;
          }
          return failure;
        },
        (err) => {
          if (this.pendingTargetIndex === targetIdx) {
            this.pendingTargetIndex = null;
          }
          return err;
        }
      );
    },

    goBack(router) {
      if (!this.canGoBack || !router) return Promise.resolve(null);
      return this._navigateToStackIndex(this.currentIndex - 1, router);
    },

    goForward(router) {
      if (!this.canGoForward || !router) return Promise.resolve(null);
      return this._navigateToStackIndex(this.currentIndex + 1, router);
    },

    jumpTo(index, router) {
      if (index < 0 || index >= this.stack.length || !router) {
        return Promise.resolve(null);
      }
      this.historyMenuOpen = false;
      if (index === this.currentIndex) {
        return Promise.resolve(null);
      }
      return this._navigateToStackIndex(index, router);
    },

    navigateTo(page, router) {
      if (!page || !router) return Promise.resolve(null);
      this.historyMenuOpen = false;
      const target = page.fullPath || page.path || { name: page.name };
      return Promise.resolve(router.push(target)).catch(() => {});
    },

    togglePin(page) {
      if (!page) return;
      const fullPath = page.fullPath || page.path;
      if (!fullPath) return;

      // Deduplicate strictly by fullPath so segmented-pill sub-views stay distinct
      const existingIdx = this.pinnedPages.findIndex((p) => p.fullPath === fullPath);

      if (existingIdx !== -1) {
        this.pinnedPages.splice(existingIdx, 1);
      } else {
        this.pinnedPages.push({
          name: page.name,
          path: page.path || fullPath.split('?')[0],
          fullPath,
          title: page.title,
          section: page.section,
          icon: page.icon,
          color: page.color,
          pinnedAt: Date.now(),
        });
      }

      persistPages(STORAGE_KEY_PINNED, this.pinnedPages);
    },

    isPinned(fullPathOrPage) {
      const targetFullPath = typeof fullPathOrPage === 'string'
        ? fullPathOrPage
        : (fullPathOrPage?.fullPath || fullPathOrPage?.path);
      if (!targetFullPath) return false;
      return this.pinnedPages.some((p) => p.fullPath === targetFullPath);
    },

    refreshMetadata() {
      const updateList = (list) => {
        for (const item of list) {
          if (!item || !item.name) continue;
          const query = item.query && Object.keys(item.query).length
            ? item.query
            : extractQueryFromFullPath(item.fullPath);
          const meta = getRouteMetadata({ name: item.name, query });
          item.title = meta.title;
          item.section = meta.section;
          item.icon = meta.icon;
          item.color = meta.color;
          if (Array.isArray(item.siblings)) {
            item.siblings = meta.siblings || [];
          }
        }
      };
      updateList(this.stack);
      updateList(this.recentPages);
      updateList(this.pinnedPages);
      persistPages(STORAGE_KEY_RECENTS, this.recentPages);
      persistPages(STORAGE_KEY_PINNED, this.pinnedPages);
    },

    clearHistory() {
      if (this.currentPage) {
        this.stack = [this.currentPage];
        this.currentIndex = 0;
      } else {
        this.stack = [];
        this.currentIndex = -1;
      }
      this.pendingTargetIndex = null;
      this.recentPages = this.currentPage ? [{ ...this.currentPage }] : [];
      const storage = getStorage();
      if (storage) {
        try {
          storage.removeItem(STORAGE_KEY_RECENTS);
        } catch (_) {}
      }
    },

    getRelativeTime(timestamp) {
      if (!timestamp) return '';
      const now = Date.now();
      const diffSec = Math.floor((now - timestamp) / 1000);
      if (diffSec < 30) return i18n?.global?.t('just_now') || 'Just now';
      if (diffSec < 60) return `${diffSec}s`;
      const diffMin = Math.floor(diffSec / 60);
      if (diffMin < 60) return `${diffMin}m`;
      const diffHour = Math.floor(diffMin / 60);
      if (diffHour < 24) return `${diffHour}h`;
      return `${Math.floor(diffHour / 24)}d`;
    },
  },
});
