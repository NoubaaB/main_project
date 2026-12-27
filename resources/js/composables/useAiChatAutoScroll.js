import { ref, nextTick } from 'vue';

/**
 * Determine whether a scrollable container is within `threshold` pixels of its bottom edge.
 * Safe in Node/Vitest environments where elements may be plain mock objects.
 *
 * @param {object|null|undefined} el
 * @param {number} [threshold=120]
 * @returns {boolean}
 */
export function isNearBottom(el, threshold = 120) {
  if (!el) return true;
  const scrollHeight = Number(el.scrollHeight) || 0;
  const scrollTop = Number(el.scrollTop) || 0;
  const clientHeight = Number(el.clientHeight) || 0;
  const distFromBottom = scrollHeight - scrollTop - clientHeight;
  return distFromBottom <= threshold;
}

/**
 * Safely check the user's `prefers-reduced-motion: reduce` OS/browser preference.
 *
 * @returns {boolean}
 */
export function defaultPrefersReducedMotion() {
  try {
    if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
      return Boolean(window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }
  } catch {
    // Ignore in non-browser or restricted environments
  }
  return false;
}

/**
 * Resolve the scrollTo behavior ('smooth' | 'auto'), honoring `prefers-reduced-motion: reduce`.
 *
 * @param {boolean} smooth
 * @param {(() => boolean)|boolean} [prefersReducedMotionFn=defaultPrefersReducedMotion]
 * @returns {'smooth'|'auto'}
 */
export function resolveScrollBehavior(smooth, prefersReducedMotionFn = defaultPrefersReducedMotion) {
  if (!smooth) return 'auto';
  try {
    const reduced = typeof prefersReducedMotionFn === 'function'
      ? Boolean(prefersReducedMotionFn())
      : Boolean(prefersReducedMotionFn);
    return reduced ? 'auto' : 'smooth';
  } catch {
    return 'smooth';
  }
}

const UPWARD_SCROLL_KEYS = new Set(['PageUp', 'ArrowUp', 'Home']);

/**
 * Composable managing smooth, interruptible, reduced-motion-aware auto-scroll
 * for the AI Assistant message viewport.
 *
 * 100% Node-testable in Vitest (no unguarded DOM/window globals).
 */
export function useAiChatAutoScroll({
  getScrollEl,
  getContentEl = () => null,
  isContentReady = () => true,
  threshold = 120,
  settleMs = 450,
  maxProgrammaticMs = 4000,
  openSettleMs = 1200,
  prefersReducedMotionFn = defaultPrefersReducedMotion,
} = {}) {
  const autoFollowEnabled = ref(true);
  const showScrollToBottom = ref(false);
  const pendingSubmitScroll = ref(false);

  let isProgrammaticScrolling = false;
  let programmaticTimer = null;
  let programmaticStartedAt = 0;
  let lastProgrammaticScrollTop = null;
  let isOpenSettling = false;
  let openSettleTimer = null;
  let pendingOpenSettle = false;
  let raf1 = null;
  let raf2 = null;
  let pendingRunToken = 0;
  let contentObserver = null;
  let observedContentEl = null;
  let lastContentHeight = 0;
  let lastTouchY = null;
  let disposed = false;

  function resolveScrollEl() {
    try {
      return typeof getScrollEl === 'function' ? getScrollEl() : null;
    } catch {
      return null;
    }
  }

  function resolveContentEl() {
    try {
      return typeof getContentEl === 'function' ? getContentEl() : null;
    } catch {
      return null;
    }
  }

  function resolveContentReady() {
    try {
      return typeof isContentReady === 'function' ? Boolean(isContentReady()) : true;
    } catch {
      return true;
    }
  }

  function scheduleFrame(cb) {
    if (typeof requestAnimationFrame === 'function') {
      return { type: 'raf', id: requestAnimationFrame(cb) };
    }
    return { type: 'timeout', id: setTimeout(cb, 0) };
  }

  function cancelFrame(handle) {
    if (!handle) return;
    if (handle.type === 'raf' && typeof cancelAnimationFrame === 'function') {
      cancelAnimationFrame(handle.id);
    } else {
      clearTimeout(handle.id);
    }
  }

  function cancelPendingFrames() {
    pendingRunToken += 1;
    cancelFrame(raf1);
    cancelFrame(raf2);
    raf1 = null;
    raf2 = null;
  }

  function clearOpenSettleWindow() {
    isOpenSettling = false;
    if (openSettleTimer !== null) {
      clearTimeout(openSettleTimer);
      openSettleTimer = null;
    }
  }

  function armOpenSettleWindow(durationMs = openSettleMs) {
    clearOpenSettleWindow();
    if (disposed || !(durationMs > 0)) return;
    isOpenSettling = true;
    openSettleTimer = setTimeout(() => {
      openSettleTimer = null;
      isOpenSettling = false;
    }, durationMs);
  }

  function clearProgrammaticLock() {
    isProgrammaticScrolling = false;
    programmaticStartedAt = 0;
    lastProgrammaticScrollTop = null;
    if (programmaticTimer !== null) {
      clearTimeout(programmaticTimer);
      programmaticTimer = null;
    }
  }

  function armProgrammaticLock(durationMs = settleMs, { preserveStart = false } = {}) {
    const now = Date.now();
    if (!preserveStart || !isProgrammaticScrolling || programmaticStartedAt === 0) {
      programmaticStartedAt = now;
      const el = resolveScrollEl();
      lastProgrammaticScrollTop = el ? (Number(el.scrollTop) || 0) : null;
    }

    isProgrammaticScrolling = true;
    if (programmaticTimer !== null) {
      clearTimeout(programmaticTimer);
      programmaticTimer = null;
    }

    const elapsed = Math.max(0, now - programmaticStartedAt);
    const remainingCap = Math.max(0, maxProgrammaticMs - elapsed);
    const effectiveDelay = preserveStart
      ? Math.min(durationMs, remainingCap)
      : Math.min(durationMs, maxProgrammaticMs);

    if (effectiveDelay <= 0) {
      clearProgrammaticLock();
      const el = resolveScrollEl();
      if (el && isNearBottom(el, threshold)) {
        showScrollToBottom.value = false;
      }
      return;
    }

    programmaticTimer = setTimeout(() => {
      programmaticTimer = null;
      isProgrammaticScrolling = false;
      programmaticStartedAt = 0;
      lastProgrammaticScrollTop = null;
      const el = resolveScrollEl();
      if (!el) return;
      if (isNearBottom(el, threshold)) {
        showScrollToBottom.value = false;
      }
    }, effectiveDelay);
  }

  function performScroll(el, behavior) {
    const targetTop = Math.max(0, Number(el.scrollHeight) || 0);
    if (typeof el.scrollTo === 'function') {
      el.scrollTo({ top: targetTop, behavior });
    } else {
      el.scrollTop = targetTop;
    }
  }

  function scrollToBottom({ smooth = true, force = false } = {}) {
    if (disposed) return false;
    const el = resolveScrollEl();
    if (!el) return false;
    if (!force && !autoFollowEnabled.value) return false;

    if (force) {
      autoFollowEnabled.value = true;
      showScrollToBottom.value = false;
    }

    const behavior = resolveScrollBehavior(smooth, prefersReducedMotionFn);
    if (behavior === 'smooth') {
      armProgrammaticLock(settleMs);
    }

    performScroll(el, behavior);

    if (behavior !== 'smooth' && isNearBottom(el, threshold)) {
      showScrollToBottom.value = false;
    }

    return true;
  }

  function checkTouchMoveUpwardIntent(event) {
    const currentY = event?.touches?.[0]?.clientY;
    if (typeof currentY !== 'number') return false;
    if (lastTouchY === null) {
      lastTouchY = currentY;
      return false;
    }
    const delta = currentY - lastTouchY;
    if (delta < 0) {
      lastTouchY = currentY;
      return false;
    }
    // Finger moving downward scrolls viewport upward toward older history;
    // preserve anchor across small high-refresh-rate (120Hz) increments until > 4px.
    if (delta > 4) {
      lastTouchY = currentY;
      return true;
    }
    return false;
  }

  function onUserScrollIntent(event = null) {
    if (disposed) return false;

    if (event && typeof event === 'object') {
      if (event.type === 'wheel' && !(Number(event.deltaY) < 0)) {
        return false;
      }
      if (event.type === 'keydown' && !UPWARD_SCROLL_KEYS.has(event.key)) {
        return false;
      }
      if (event.type === 'touchmove') {
        if (!checkTouchMoveUpwardIntent(event)) return false;
      }
    }

    cancelPendingFrames();
    clearProgrammaticLock();
    clearOpenSettleWindow();
    pendingOpenSettle = false;
    pendingSubmitScroll.value = false;
    autoFollowEnabled.value = false;

    const el = resolveScrollEl();
    if (el && !isNearBottom(el, threshold)) {
      showScrollToBottom.value = true;
    }
    return true;
  }

  function onWheel(event) {
    if (!event || !(Number(event.deltaY) < 0)) return false;
    return onUserScrollIntent();
  }

  function onTouchStart(event) {
    const y = event?.touches?.[0]?.clientY;
    lastTouchY = typeof y === 'number' ? y : null;
  }

  function onTouchMove(event) {
    if (checkTouchMoveUpwardIntent(event)) {
      return onUserScrollIntent();
    }
    return false;
  }

  function onTouchEnd() {
    lastTouchY = null;
  }

  function onPointerDown(event) {
    const el = resolveScrollEl();
    if (!el || !event || typeof event.clientX !== 'number') return false;
    if (typeof el.getBoundingClientRect !== 'function') return false;
    const hasVerticalScroll = (Number(el.scrollHeight) || 0) > (Number(el.clientHeight) || 0) + 2;
    if (!hasVerticalScroll) return false;

    const rect = el.getBoundingClientRect();
    const scrollbarWidth = Math.max(0, Number(rect.width || 0) - Number(el.clientWidth || 0));
    const gutterStart = scrollbarWidth > 0
      ? rect.left + Number(el.clientWidth || 0)
      : rect.right - 14;

    if (event.clientX >= gutterStart && event.clientX <= rect.right) {
      return onUserScrollIntent();
    }
    return false;
  }

  function onKeyDown(event) {
    if (!event || !UPWARD_SCROLL_KEYS.has(event.key)) return false;
    return onUserScrollIntent();
  }

  function onScroll() {
    if (disposed) return;
    const el = resolveScrollEl();
    if (!el) return;

    const scrollHeight = Number(el.scrollHeight) || 0;
    const scrollTop = Number(el.scrollTop) || 0;
    const clientHeight = Number(el.clientHeight) || 0;
    const distFromBottom = scrollHeight - scrollTop - clientHeight;

    if (distFromBottom <= threshold) {
      showScrollToBottom.value = false;
      autoFollowEnabled.value = true;
      if (isProgrammaticScrolling) {
        if (distFromBottom <= 2) {
          clearProgrammaticLock();
        } else {
          lastProgrammaticScrollTop = scrollTop;
        }
      }
      return;
    }

    if (isProgrammaticScrolling) {
      // Meaningful upward movement while still away from bottom indicates genuine
      // upward user scroll (e.g. slow touch drag, middle-click autoscroll, or
      // PageUp outside focus) — immediately yield control to the user.
      if (lastProgrammaticScrollTop !== null && scrollTop < lastProgrammaticScrollTop - 2) {
        onUserScrollIntent();
        return;
      }
      // Intermediate scroll events during smooth programmatic glide must not
      // prematurely show the pill or disable auto-follow. While scrollTop is
      // monotonically advancing downward toward scrollHeight (e.g. long 5,000px+
      // conversations taking longer than settleMs), refresh the idle lock up
      // to maxProgrammaticMs.
      if (lastProgrammaticScrollTop === null || scrollTop > lastProgrammaticScrollTop + 0.5) {
        lastProgrammaticScrollTop = scrollTop;
        armProgrammaticLock(settleMs, { preserveStart: true });
      }
      return;
    }

    autoFollowEnabled.value = false;
    showScrollToBottom.value = true;
  }

  function scheduleDoubleRafSmoothScroll() {
    cancelPendingFrames();
    const runToken = pendingRunToken;

    nextTick(() => {
      if (disposed || runToken !== pendingRunToken) return;
      if (!autoFollowEnabled.value || !pendingSubmitScroll.value) return;

      raf1 = scheduleFrame(() => {
        raf1 = null;
        if (disposed || runToken !== pendingRunToken) return;
        if (!autoFollowEnabled.value || !pendingSubmitScroll.value) return;

        raf2 = scheduleFrame(() => {
          raf2 = null;
          if (disposed || runToken !== pendingRunToken) return;
          if (!autoFollowEnabled.value || !pendingSubmitScroll.value) return;

          const el = resolveScrollEl();
          if (!el || !resolveContentReady()) {
            // Still unmounted or showing loading skeleton — keep pending armed until ready
            return;
          }
          const shouldOpenSettle = pendingOpenSettle;
          pendingOpenSettle = false;
          pendingSubmitScroll.value = false;
          if (shouldOpenSettle) {
            armOpenSettleWindow(openSettleMs);
          }
          scrollToBottom({ smooth: true, force: true });
        });
      });
    });
  }

  function requestSmoothScrollToLatest({ openSettle = false } = {}) {
    if (disposed) return false;
    autoFollowEnabled.value = true;
    showScrollToBottom.value = false;
    pendingSubmitScroll.value = true;
    pendingOpenSettle = Boolean(openSettle);
    if (!openSettle) {
      clearOpenSettleWindow();
    }

    const el = resolveScrollEl();
    if (!el || !resolveContentReady()) {
      return false;
    }

    scheduleDoubleRafSmoothScroll();
    return true;
  }

  function requestConversationOpenScroll() {
    return requestSmoothScrollToLatest({ openSettle: true });
  }

  function flushPendingSubmitScroll() {
    if (disposed || !pendingSubmitScroll.value) return false;
    const el = resolveScrollEl();
    if (!el || !resolveContentReady()) return false;
    scheduleDoubleRafSmoothScroll();
    return true;
  }

  function resetScrollState() {
    if (disposed) return;
    cancelPendingFrames();
    clearProgrammaticLock();
    clearOpenSettleWindow();
    pendingOpenSettle = false;
    pendingSubmitScroll.value = false;
    autoFollowEnabled.value = true;
    showScrollToBottom.value = false;
  }

  function snapToBottom() {
    if (disposed) return false;
    cancelPendingFrames();
    clearProgrammaticLock();
    clearOpenSettleWindow();
    pendingOpenSettle = false;
    pendingSubmitScroll.value = false;
    autoFollowEnabled.value = true;
    showScrollToBottom.value = false;

    const scrolledNow = scrollToBottom({ smooth: false, force: true });
    const runToken = pendingRunToken;
    nextTick(() => {
      if (disposed || runToken !== pendingRunToken || !autoFollowEnabled.value) return;
      if (resolveScrollEl()) {
        scrollToBottom({ smooth: false, force: true });
      }
    });
    return scrolledNow;
  }

  function followOnContentChange() {
    if (disposed || !autoFollowEnabled.value) return false;
    if (!resolveContentReady()) return false;
    // Let a pending smooth scroll run uninterrupted instead of snapping early
    if (pendingSubmitScroll.value) return false;
    return scrollToBottom({ smooth: isProgrammaticScrolling || isOpenSettling, force: false });
  }

  function detachContentObserver() {
    if (contentObserver) {
      contentObserver.disconnect();
      contentObserver = null;
    }
    observedContentEl = null;
    lastContentHeight = 0;
  }

  function attachContentObserver(targetEl = null) {
    if (disposed) return false;
    const contentEl = targetEl || resolveContentEl();
    if (!contentEl) {
      detachContentObserver();
      return false;
    }
    if (contentObserver && observedContentEl === contentEl) {
      return true;
    }
    detachContentObserver();
    if (typeof ResizeObserver === 'undefined') {
      return false;
    }

    observedContentEl = contentEl;
    lastContentHeight = Number(contentEl.offsetHeight || contentEl.scrollHeight || 0);

    contentObserver = new ResizeObserver((entries) => {
      if (disposed) return;
      const entry = Array.isArray(entries) ? entries[0] : null;
      const measuredHeight = entry?.contentRect?.height;
      const nextHeight = typeof measuredHeight === 'number'
        ? measuredHeight
        : Number(contentEl.offsetHeight || contentEl.scrollHeight || 0);
      const grew = nextHeight > lastContentHeight + 0.5;
      lastContentHeight = nextHeight;

      if (!grew) return;
      if (!autoFollowEnabled.value) return;
      if (pendingSubmitScroll.value) return;

      scrollToBottom({ smooth: isProgrammaticScrolling || isOpenSettling, force: false });
    });

    contentObserver.observe(contentEl);
    return true;
  }

  function cleanup() {
    disposed = true;
    cancelPendingFrames();
    clearProgrammaticLock();
    clearOpenSettleWindow();
    detachContentObserver();
    pendingOpenSettle = false;
    lastTouchY = null;
  }

  return {
    autoFollowEnabled,
    showScrollToBottom,
    pendingSubmitScroll,
    onUserScrollIntent,
    onWheel,
    onTouchStart,
    onTouchMove,
    onTouchEnd,
    onPointerDown,
    onKeyDown,
    onScroll,
    scrollToBottom,
    requestSmoothScrollToLatest,
    requestConversationOpenScroll,
    flushPendingSubmitScroll,
    resetScrollState,
    snapToBottom,
    followOnContentChange,
    attachContentObserver,
    detachContentObserver,
    cleanup,
  };
}
