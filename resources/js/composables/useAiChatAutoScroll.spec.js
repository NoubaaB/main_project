import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { nextTick } from 'vue';
import {
  isNearBottom,
  resolveScrollBehavior,
  useAiChatAutoScroll,
} from './useAiChatAutoScroll.js';

function createMockScrollEl({
  scrollHeight = 2000,
  clientHeight = 500,
  scrollTop = 1500,
  withScrollTo = true,
  rect = { left: 0, right: 516, width: 516, top: 0, bottom: 500, height: 500 },
  clientWidth = 500,
} = {}) {
  const el = {
    scrollHeight,
    clientHeight,
    scrollTop,
    clientWidth,
    getBoundingClientRect: vi.fn(() => rect),
  };
  if (withScrollTo) {
    el.scrollTo = vi.fn();
  }
  return el;
}

async function flushDoubleRaf() {
  await nextTick();
  vi.advanceTimersByTime(16);
  await nextTick();
  vi.advanceTimersByTime(16);
  await nextTick();
}

describe('useAiChatAutoScroll composable & pure helpers', () => {
  let originalRaf;
  let originalCancelRaf;
  let originalResizeObserver;

  beforeEach(() => {
    vi.useFakeTimers();
    originalRaf = globalThis.requestAnimationFrame;
    originalCancelRaf = globalThis.cancelAnimationFrame;
    originalResizeObserver = globalThis.ResizeObserver;

    globalThis.requestAnimationFrame = (cb) => setTimeout(() => cb(Date.now()), 16);
    globalThis.cancelAnimationFrame = (id) => clearTimeout(id);
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    if (originalRaf === undefined) delete globalThis.requestAnimationFrame;
    else globalThis.requestAnimationFrame = originalRaf;
    if (originalCancelRaf === undefined) delete globalThis.cancelAnimationFrame;
    else globalThis.cancelAnimationFrame = originalCancelRaf;
    if (originalResizeObserver === undefined) delete globalThis.ResizeObserver;
    else globalThis.ResizeObserver = originalResizeObserver;
  });

  describe('isNearBottom', () => {
    it('returns true for null/undefined elements and elements within threshold', () => {
      expect(isNearBottom(null)).toBe(true);
      expect(isNearBottom(undefined)).toBe(true);
      expect(isNearBottom({ scrollHeight: 1000, clientHeight: 500, scrollTop: 500 })).toBe(true);
      expect(isNearBottom({ scrollHeight: 1000, clientHeight: 500, scrollTop: 380 }, 120)).toBe(true);
      expect(isNearBottom({ scrollHeight: 400, clientHeight: 500, scrollTop: 0 }, 120)).toBe(true);
    });

    it('returns false when scrolled above the bottom threshold', () => {
      expect(isNearBottom({ scrollHeight: 1000, clientHeight: 500, scrollTop: 379 }, 120)).toBe(false);
      expect(isNearBottom({ scrollHeight: 2000, clientHeight: 500, scrollTop: 0 }, 120)).toBe(false);
      expect(isNearBottom({ scrollHeight: 1000, clientHeight: 500, scrollTop: 430 }, 50)).toBe(false);
    });
  });

  describe('resolveScrollBehavior', () => {
    it('returns smooth when smooth=true and reduced motion is false, and auto otherwise', () => {
      expect(resolveScrollBehavior(true, () => false)).toBe('smooth');
      expect(resolveScrollBehavior(true, () => true)).toBe('auto');
      expect(resolveScrollBehavior(false, () => false)).toBe('auto');
      expect(resolveScrollBehavior(false, () => true)).toBe('auto');
    });
  });

  describe('submit auto-scroll, programmatic lock & user intent interruption', () => {
    it('overrides showScrollToBottom when user submits while scrolled up and smoothly scrolls to bottom', async () => {
      const el = createMockScrollEl({ scrollHeight: 2400, clientHeight: 500, scrollTop: 100 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // User initially scrolled up into history
      ctrl.onScroll();
      expect(ctrl.showScrollToBottom.value).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      // User submits a new question -> optimistic user + thinking bubbles appended
      el.scrollHeight = 2750;
      const started = ctrl.requestSmoothScrollToLatest();
      expect(started).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);
      expect(ctrl.pendingSubmitScroll.value).toBe(true);

      // Content change watcher while pending submit scroll is armed must NOT prematurely snap with 'auto'
      expect(ctrl.followOnContentChange()).toBe(false);
      expect(el.scrollTo).not.toHaveBeenCalled();

      await flushDoubleRaf();

      expect(ctrl.pendingSubmitScroll.value).toBe(false);
      expect(el.scrollTo).toHaveBeenCalledTimes(1);
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 2750, behavior: 'smooth' });

      ctrl.cleanup();
    });

    it('keeps showScrollToBottom=false and autoFollowEnabled=true during intermediate smooth scroll events', async () => {
      const el = createMockScrollEl({ scrollHeight: 2600, clientHeight: 500, scrollTop: 100 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        settleMs: 450,
        prefersReducedMotionFn: () => false,
      });

      ctrl.requestSmoothScrollToLatest();
      await flushDoubleRaf();

      expect(el.scrollTo).toHaveBeenCalledWith({ top: 2600, behavior: 'smooth' });

      // Simulate browser intermediate scroll ticks mid-animation (still > 120px away from bottom)
      el.scrollTop = 600;
      ctrl.onScroll();
      expect(ctrl.showScrollToBottom.value).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);

      el.scrollTop = 1400;
      ctrl.onScroll();
      expect(ctrl.showScrollToBottom.value).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);

      // Arrives at bottom before settle timer expires
      el.scrollTop = 2100;
      ctrl.onScroll();
      vi.advanceTimersByTime(500);
      expect(ctrl.showScrollToBottom.value).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);

      ctrl.cleanup();
    });

    it('immediately breaks out of programmatic scroll on genuine upward wheel intent so user can read history', async () => {
      const el = createMockScrollEl({ scrollHeight: 2600, clientHeight: 500, scrollTop: 300 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      ctrl.requestSmoothScrollToLatest();
      await flushDoubleRaf();
      expect(el.scrollTo).toHaveBeenCalledTimes(1);

      // Downward wheel must NOT break auto-follow
      expect(ctrl.onWheel({ deltaY: 40 })).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);

      // Upward wheel during programmatic glide immediately cancels auto-follow
      el.scrollTop = 700;
      expect(ctrl.onWheel({ deltaY: -60 })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      // Subsequent streaming tokens must NOT yank viewport back down
      el.scrollHeight = 2900;
      expect(ctrl.followOnContentChange()).toBe(false);
      expect(el.scrollTo).toHaveBeenCalledTimes(1);

      ctrl.cleanup();
    });

    it('supports touchmove upward drag, scrollbar pointerdown, and PageUp/ArrowUp/Home keydown user intent', () => {
      const el = createMockScrollEl({ scrollHeight: 2200, clientHeight: 500, scrollTop: 200 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // Touch drag (finger moves down -> viewport scrolls up into history)
      ctrl.onTouchStart({ touches: [{ clientY: 300 }] });
      expect(ctrl.onTouchMove({ touches: [{ clientY: 340 }] })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);
      ctrl.onTouchEnd();

      // Re-enable and test scrollbar gutter pointerdown
      ctrl.autoFollowEnabled.value = true;
      ctrl.showScrollToBottom.value = false;
      // Clicking inside content area does NOT trigger scrollbar intent
      expect(ctrl.onPointerDown({ clientX: 200 })).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      // Clicking inside right scrollbar gutter (clientX >= 500 && <= 516) DOES trigger
      expect(ctrl.onPointerDown({ clientX: 508 })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      // Re-enable and test keyboard navigation
      ctrl.autoFollowEnabled.value = true;
      expect(ctrl.onKeyDown({ key: 'ArrowDown' })).toBe(false);
      expect(ctrl.onKeyDown({ key: 'PageUp' })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      ctrl.cleanup();
    });

    it('re-enables autoFollowEnabled and hides pill when user manually scrolls back near bottom', () => {
      const el = createMockScrollEl({ scrollHeight: 2000, clientHeight: 500, scrollTop: 200 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
      });

      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      // User scrolls back down within 120px of bottom
      el.scrollTop = 1420;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      ctrl.cleanup();
    });

    it('downgrades smooth scroll to auto when prefers-reduced-motion: reduce is active', async () => {
      const el = createMockScrollEl({ scrollHeight: 1800, clientHeight: 500, scrollTop: 0 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        prefersReducedMotionFn: () => true,
      });

      ctrl.requestSmoothScrollToLatest();
      await flushDoubleRaf();

      expect(el.scrollTo).toHaveBeenCalledWith({ top: 1800, behavior: 'auto' });

      el.scrollTo.mockClear();
      ctrl.scrollToBottom({ smooth: true, force: true });
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 1800, behavior: 'auto' });

      ctrl.cleanup();
    });

    it('defers pendingSubmitScroll when scroll container is unmounted and flushes smoothly once mounted', async () => {
      let mountedEl = null;
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => mountedEl,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // Simulate submit from Dashboard while widget is closed (or while on Proactive/Triggers tab)
      const ranImmediately = ctrl.requestSmoothScrollToLatest();
      expect(ranImmediately).toBe(false);
      expect(ctrl.pendingSubmitScroll.value).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      // Flushing before mount still keeps pendingSubmitScroll armed
      expect(ctrl.flushPendingSubmitScroll()).toBe(false);
      expect(ctrl.pendingSubmitScroll.value).toBe(true);

      // Widget opens & messagesScrollRef mounts
      mountedEl = createMockScrollEl({ scrollHeight: 1650, clientHeight: 500, scrollTop: 0 });
      expect(ctrl.flushPendingSubmitScroll()).toBe(true);

      await flushDoubleRaf();

      expect(ctrl.pendingSubmitScroll.value).toBe(false);
      expect(mountedEl.scrollTo).toHaveBeenCalledTimes(1);
      expect(mountedEl.scrollTo).toHaveBeenCalledWith({ top: 1650, behavior: 'smooth' });

      ctrl.cleanup();
    });

    it('follows ResizeObserver height growth only when autoFollowEnabled is true', () => {
      const observerInstances = [];
      class FakeResizeObserver {
        constructor(callback) {
          this.callback = callback;
          this.observe = vi.fn();
          this.disconnect = vi.fn();
          observerInstances.push(this);
        }
        trigger(height) {
          this.callback([{ contentRect: { height } }]);
        }
      }
      globalThis.ResizeObserver = FakeResizeObserver;

      const scrollEl = createMockScrollEl({ scrollHeight: 1200, clientHeight: 500, scrollTop: 700 });
      const contentEl = { offsetHeight: 1200, scrollHeight: 1200 };

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => scrollEl,
        getContentEl: () => contentEl,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      expect(ctrl.attachContentObserver()).toBe(true);
      expect(observerInstances).toHaveLength(1);
      expect(observerInstances[0].observe).toHaveBeenCalledWith(contentEl);

      // Initial height observation (no growth) should not scroll unnecessarily
      observerInstances[0].trigger(1200);
      expect(scrollEl.scrollTo).not.toHaveBeenCalled();

      // Streaming / thinking placeholder expands -> follows bottom while autoFollowEnabled is true
      scrollEl.scrollHeight = 1480;
      contentEl.offsetHeight = 1480;
      observerInstances[0].trigger(1480);
      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(1);
      expect(scrollEl.scrollTo).toHaveBeenCalledWith({ top: 1480, behavior: 'auto' });

      // User scrolls up -> autoFollowEnabled becomes false -> further growth must NOT jump
      scrollEl.scrollTop = 200;
      ctrl.onWheel({ deltaY: -100 });
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      scrollEl.scrollHeight = 1900;
      contentEl.offsetHeight = 1900;
      observerInstances[0].trigger(1900);
      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(1);

      // Cleanup disconnects ResizeObserver
      ctrl.cleanup();
      expect(observerInstances[0].disconnect).toHaveBeenCalledTimes(1);
    });

    it('supports snapToBottom and safe scrollTop fallback when el.scrollTo is absent', async () => {
      const el = createMockScrollEl({
        scrollHeight: 1500,
        clientHeight: 500,
        scrollTop: 50,
        withScrollTo: false,
      });

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
      });

      ctrl.onScroll();
      expect(ctrl.showScrollToBottom.value).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      ctrl.snapToBottom();
      await nextTick();

      expect(el.scrollTop).toBe(1500);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      ctrl.cleanup();
    });
  });

  describe('conversation-open smooth scroll, long-thread lock & open-settle ResizeObserver', () => {
    it('smoothly scrolls to bottom when opening an uncached conversation (defers while loading skeleton is shown, flushes on ready)', async () => {
      const el = createMockScrollEl({ scrollHeight: 350, clientHeight: 500, scrollTop: 0 });
      let loading = true;
      let hasMessages = false;

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        isContentReady: () => !loading && hasMessages,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // Conversation fetch starts: request armed before messages finish loading must NOT consume on skeleton
      expect(ctrl.requestConversationOpenScroll()).toBe(false);
      expect(ctrl.pendingSubmitScroll.value).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      await flushDoubleRaf();
      expect(el.scrollTo).not.toHaveBeenCalled();
      expect(ctrl.pendingSubmitScroll.value).toBe(true);

      // Messages arrive & render: followOnContentChange must NOT snap abruptly before double-rAF runs
      loading = false;
      hasMessages = true;
      el.scrollHeight = 4200;
      expect(ctrl.followOnContentChange()).toBe(false);
      expect(el.scrollTo).not.toHaveBeenCalled();

      // Post-flush watcher flushes the pending smooth scroll once content is ready
      expect(ctrl.flushPendingSubmitScroll()).toBe(true);
      await flushDoubleRaf();

      expect(ctrl.pendingSubmitScroll.value).toBe(false);
      expect(el.scrollTo).toHaveBeenCalledTimes(1);
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 4200, behavior: 'smooth' });

      ctrl.cleanup();
    });

    it('smoothly scrolls to bottom when opening a cached / already-loaded conversation (no loadingMessages transition)', async () => {
      const el = createMockScrollEl({ scrollHeight: 3200, clientHeight: 500, scrollTop: 150 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        isContentReady: () => true,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // User was scrolled up before re-selecting / switching to a cached conversation
      ctrl.onScroll();
      expect(ctrl.showScrollToBottom.value).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      // Cached conversation open runs immediately without any loading state transition
      const scheduled = ctrl.requestConversationOpenScroll();
      expect(scheduled).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      await flushDoubleRaf();

      expect(ctrl.pendingSubmitScroll.value).toBe(false);
      expect(el.scrollTo).toHaveBeenCalledTimes(1);
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 3200, behavior: 'smooth' });

      ctrl.cleanup();
    });

    it('defers smooth scroll when opening the widget or switching back to chat tab and flushes smoothly on mount', async () => {
      let mountedEl = null;
      let widgetOpen = false;
      let activeTab = 'triggers';

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => mountedEl,
        isContentReady: () => widgetOpen && activeTab === 'chat' && Boolean(mountedEl),
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // 1. Re-opening widget from closed state with an active conversation
      expect(ctrl.requestConversationOpenScroll()).toBe(false);
      expect(ctrl.pendingSubmitScroll.value).toBe(true);

      widgetOpen = true;
      activeTab = 'chat';
      mountedEl = createMockScrollEl({ scrollHeight: 2800, clientHeight: 500, scrollTop: 0 });
      expect(ctrl.flushPendingSubmitScroll()).toBe(true);

      await flushDoubleRaf();
      expect(mountedEl.scrollTo).toHaveBeenCalledTimes(1);
      expect(mountedEl.scrollTo).toHaveBeenCalledWith({ top: 2800, behavior: 'smooth' });

      // 2. Switching away to triggers tab (unmounts scroll container), then returning to chat tab
      activeTab = 'triggers';
      mountedEl = null;

      expect(ctrl.requestConversationOpenScroll()).toBe(false);
      expect(ctrl.pendingSubmitScroll.value).toBe(true);

      activeTab = 'chat';
      mountedEl = createMockScrollEl({ scrollHeight: 2800, clientHeight: 500, scrollTop: 0 });
      expect(ctrl.flushPendingSubmitScroll()).toBe(true);

      await flushDoubleRaf();
      expect(mountedEl.scrollTo).toHaveBeenCalledTimes(1);
      expect(mountedEl.scrollTo).toHaveBeenCalledWith({ top: 2800, behavior: 'smooth' });

      ctrl.cleanup();
    });

    it('keeps programmatic lock active past 450ms during a long 5,500px downward smooth scroll and releases cleanly on arrival', async () => {
      const el = createMockScrollEl({ scrollHeight: 5500, clientHeight: 500, scrollTop: 0 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        settleMs: 450,
        maxProgrammaticMs: 4000,
        prefersReducedMotionFn: () => false,
      });

      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 5500, behavior: 'smooth' });

      // Simulate browser smoothly gliding downward over 1,200ms (well past 450ms settleMs!)
      const progressSteps = [
        { dt: 200, top: 900 },
        { dt: 200, top: 2000 },
        { dt: 250, top: 3200 }, // t = 650ms > 450ms!
        { dt: 250, top: 4300 }, // t = 900ms > 450ms!
        { dt: 200, top: 4800 }, // t = 1100ms, dist = 200 > 120
      ];

      for (const step of progressSteps) {
        vi.advanceTimersByTime(step.dt);
        el.scrollTop = step.top;
        ctrl.onScroll();
        expect(ctrl.autoFollowEnabled.value).toBe(true);
        expect(ctrl.showScrollToBottom.value).toBe(false);
      }

      // Reaches the very bottom -> clears programmatic lock immediately
      vi.advanceTimersByTime(100);
      el.scrollTop = 5000;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      // Immediately after reaching bottom, genuine scroll away detects user is above bottom
      el.scrollTop = 2000;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      ctrl.cleanup();
    });

    it('cancels long-conversation smooth scroll immediately past 450ms on genuine upward user intent', async () => {
      const el = createMockScrollEl({ scrollHeight: 6000, clientHeight: 500, scrollTop: 0 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        settleMs: 450,
        maxProgrammaticMs: 4000,
        prefersReducedMotionFn: () => false,
      });

      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();

      // Advance past 450ms with downward progress
      vi.advanceTimersByTime(250);
      el.scrollTop = 1400;
      ctrl.onScroll();
      vi.advanceTimersByTime(300);
      el.scrollTop = 2900;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      // User scrolls up via wheel at t = 600ms -> immediately yields control!
      vi.advanceTimersByTime(50);
      expect(ctrl.onWheel({ deltaY: -80 })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      // Even if a subsequent scroll event fires while still away from bottom, auto-follow stays off
      el.scrollTop = 2600;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      ctrl.cleanup();
    });

    it('bounds programmatic lock by settleMs if scroll stalls and by maxProgrammaticMs upper cap', async () => {
      const el = createMockScrollEl({ scrollHeight: 8000, clientHeight: 500, scrollTop: 0 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        settleMs: 450,
        maxProgrammaticMs: 1200,
        prefersReducedMotionFn: () => false,
      });

      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();

      // Downward progress keeps extending up to maxProgrammaticMs (1200ms)
      for (let i = 1; i <= 5; i += 1) {
        vi.advanceTimersByTime(300);
        el.scrollTop = i * 500;
        ctrl.onScroll();
      }
      // Total elapsed is 1500ms > maxProgrammaticMs (1200ms), so lock has expired
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      ctrl.cleanup();
    });

    it('downgrades conversation-open smooth scroll and open-settle ResizeObserver growth to auto under prefers-reduced-motion: reduce', async () => {
      const observerInstances = [];
      class FakeResizeObserver {
        constructor(callback) {
          this.callback = callback;
          this.observe = vi.fn();
          this.disconnect = vi.fn();
          observerInstances.push(this);
        }
        trigger(height) {
          this.callback([{ contentRect: { height } }]);
        }
      }
      globalThis.ResizeObserver = FakeResizeObserver;

      const scrollEl = createMockScrollEl({ scrollHeight: 2400, clientHeight: 500, scrollTop: 0 });
      const contentEl = { offsetHeight: 2400, scrollHeight: 2400 };

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => scrollEl,
        getContentEl: () => contentEl,
        threshold: 120,
        openSettleMs: 1200,
        prefersReducedMotionFn: () => true,
      });

      ctrl.attachContentObserver();
      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();

      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(1);
      expect(scrollEl.scrollTo).toHaveBeenCalledWith({ top: 2400, behavior: 'auto' });

      // Async image/chart expands during open-settle window -> still uses 'auto' under reduced motion
      scrollEl.scrollHeight = 2950;
      contentEl.offsetHeight = 2950;
      observerInstances[0].trigger(2950);

      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(2);
      expect(scrollEl.scrollTo).toHaveBeenLastCalledWith({ top: 2950, behavior: 'auto' });

      ctrl.cleanup();
    });

    it('smoothly follows async height growth from images/charts/tables during open-settle window and stops immediately on manual upward scroll', async () => {
      const observerInstances = [];
      class FakeResizeObserver {
        constructor(callback) {
          this.callback = callback;
          this.observe = vi.fn();
          this.disconnect = vi.fn();
          observerInstances.push(this);
        }
        trigger(height) {
          this.callback([{ contentRect: { height } }]);
        }
      }
      globalThis.ResizeObserver = FakeResizeObserver;

      const scrollEl = createMockScrollEl({ scrollHeight: 1800, clientHeight: 500, scrollTop: 0 });
      const contentEl = { offsetHeight: 1800, scrollHeight: 1800 };

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => scrollEl,
        getContentEl: () => contentEl,
        threshold: 120,
        settleMs: 450,
        openSettleMs: 1200,
        prefersReducedMotionFn: () => false,
      });

      ctrl.attachContentObserver();
      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();

      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(1);
      expect(scrollEl.scrollTo).toHaveBeenCalledWith({ top: 1800, behavior: 'smooth' });

      // Simulate landing at bottom after 250ms (clears programmatic lock)
      vi.advanceTimersByTime(250);
      scrollEl.scrollTop = 1300;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(true);

      // At t = 600ms (inside 1200ms openSettleMs), an attached image / ApexChart finishes rendering (+450px)
      vi.advanceTimersByTime(350);
      scrollEl.scrollHeight = 2250;
      contentEl.offsetHeight = 2250;
      observerInstances[0].trigger(2250);

      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(2);
      expect(scrollEl.scrollTo).toHaveBeenLastCalledWith({ top: 2250, behavior: 'smooth' });

      // User now scrolls upward with PageUp -> immediately cancels auto-follow & open-settle
      scrollEl.scrollTop = 400;
      expect(ctrl.onKeyDown({ key: 'PageUp' })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      // Another late table/image expands (+300px) -> MUST NOT yank user back down
      scrollEl.scrollHeight = 2550;
      contentEl.offsetHeight = 2550;
      observerInstances[0].trigger(2550);
      expect(scrollEl.scrollTo).toHaveBeenCalledTimes(2);

      ctrl.cleanup();
    });

    it('resetScrollState clears pending open scroll and resets follow & pill state cleanly', async () => {
      const el = createMockScrollEl({ scrollHeight: 2000, clientHeight: 500, scrollTop: 0 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
      });

      ctrl.requestConversationOpenScroll();
      expect(ctrl.pendingSubmitScroll.value).toBe(true);

      ctrl.resetScrollState();
      expect(ctrl.pendingSubmitScroll.value).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      await flushDoubleRaf();
      expect(el.scrollTo).not.toHaveBeenCalled();

      ctrl.cleanup();
    });

    it('clears stale showScrollToBottom pill and active openSettle timers via resetScrollState when loading next uncached conversation', async () => {
      const observerInstances = [];
      class FakeResizeObserver {
        constructor(callback) {
          this.callback = callback;
          this.observe = vi.fn();
          this.disconnect = vi.fn();
          observerInstances.push(this);
        }
        trigger(height) {
          this.callback([{ contentRect: { height } }]);
        }
      }
      globalThis.ResizeObserver = FakeResizeObserver;

      const el = createMockScrollEl({ scrollHeight: 3000, clientHeight: 500, scrollTop: 0 });
      const contentEl = { offsetHeight: 3000, scrollHeight: 3000 };
      let loading = false;
      let hasMessages = true;

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        getContentEl: () => contentEl,
        isContentReady: () => !loading && hasMessages,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      ctrl.attachContentObserver();
      // User is scrolled at top of Conv A -> pill is visible
      ctrl.onScroll();
      expect(ctrl.showScrollToBottom.value).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);

      // User clicks uncached Conv B -> loadingMessages becomes true -> widget calls resetScrollState()
      loading = true;
      hasMessages = false;
      ctrl.resetScrollState();
      expect(ctrl.showScrollToBottom.value).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.pendingSubmitScroll.value).toBe(false);

      // Conv B finishes loading -> smoothly scrolls to bottom
      loading = false;
      hasMessages = true;
      el.scrollHeight = 4500;
      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();
      expect(el.scrollTo).toHaveBeenCalledTimes(1);
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 4500, behavior: 'smooth' });

      ctrl.cleanup();
    });

    it('accumulates small 120Hz upward touchmove deltas (>4px cumulative) and resets anchor on downward swipe', () => {
      const el = createMockScrollEl({ scrollHeight: 2400, clientHeight: 500, scrollTop: 400 });
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // Continuous slow finger drag downward (viewport scrolls up): +2px per 120Hz frame
      ctrl.onTouchStart({ touches: [{ clientY: 300 }] });
      expect(ctrl.onTouchMove({ touches: [{ clientY: 302 }] })).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.onTouchMove({ touches: [{ clientY: 304 }] })).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      // 3rd frame reaches +6px cumulative > 4 -> immediately cancels auto-follow
      expect(ctrl.onTouchMove({ touches: [{ clientY: 306 }] })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);
      ctrl.onTouchEnd();

      // Re-enable and verify downward swipe (finger moves up -> delta < 0) resets anchor without cancelling
      ctrl.autoFollowEnabled.value = true;
      ctrl.showScrollToBottom.value = false;
      ctrl.onTouchStart({ touches: [{ clientY: 300 }] });
      expect(ctrl.onTouchMove({ touches: [{ clientY: 290 }] })).toBe(false);
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      // Reversing upward by +2px, +3px (+5px from new anchor 290) triggers intent via onUserScrollIntent too
      expect(ctrl.onUserScrollIntent({ type: 'touchmove', touches: [{ clientY: 292 }] })).toBe(false);
      expect(ctrl.onUserScrollIntent({ type: 'touchmove', touches: [{ clientY: 295 }] })).toBe(true);
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      ctrl.onTouchEnd();

      ctrl.cleanup();
    });

    it('treats upward scrollTop movement during programmatic smooth scroll as immediate user override', async () => {
      const observerInstances = [];
      class FakeResizeObserver {
        constructor(callback) {
          this.callback = callback;
          this.observe = vi.fn();
          this.disconnect = vi.fn();
          observerInstances.push(this);
        }
        trigger(height) {
          this.callback([{ contentRect: { height } }]);
        }
      }
      globalThis.ResizeObserver = FakeResizeObserver;

      const el = createMockScrollEl({ scrollHeight: 5000, clientHeight: 500, scrollTop: 0 });
      const contentEl = { offsetHeight: 5000, scrollHeight: 5000 };
      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        getContentEl: () => contentEl,
        threshold: 120,
        settleMs: 450,
        openSettleMs: 1200,
        prefersReducedMotionFn: () => false,
      });

      ctrl.attachContentObserver();
      ctrl.requestConversationOpenScroll();
      await flushDoubleRaf();
      expect(el.scrollTo).toHaveBeenCalledTimes(1);

      // Programmatic glide advances downward
      vi.advanceTimersByTime(150);
      el.scrollTop = 1600;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(true);
      expect(ctrl.showScrollToBottom.value).toBe(false);

      // Viewport moves upward without wheel/key event (e.g. middle-click autoscroll or unfocused PageUp)
      vi.advanceTimersByTime(50);
      el.scrollTop = 1400;
      ctrl.onScroll();
      expect(ctrl.autoFollowEnabled.value).toBe(false);
      expect(ctrl.showScrollToBottom.value).toBe(true);

      // Subsequent ResizeObserver growth must NOT yank the viewport back down
      el.scrollHeight = 5600;
      contentEl.offsetHeight = 5600;
      observerInstances[0].trigger(5600);
      expect(el.scrollTo).toHaveBeenCalledTimes(1);

      ctrl.cleanup();
    });

    it('followOnContentChange does not snap empty Welcome Screen to bottom when isContentReady is false', () => {
      const el = createMockScrollEl({ scrollHeight: 900, clientHeight: 420, scrollTop: 0 });
      let ready = false;

      const ctrl = useAiChatAutoScroll({
        getScrollEl: () => el,
        isContentReady: () => ready,
        threshold: 120,
        prefersReducedMotionFn: () => false,
      });

      // Switching to New Chat resets autoFollowEnabled = true while Welcome Screen overflows compact viewport
      ctrl.resetScrollState();
      expect(ctrl.autoFollowEnabled.value).toBe(true);

      // currentMessages watcher fires followOnContentChange() -> must NOT snap Welcome Screen to bottom
      expect(ctrl.followOnContentChange()).toBe(false);
      expect(el.scrollTo).not.toHaveBeenCalled();

      // Once messages are mounted & ready, followOnContentChange resumes normally
      ready = true;
      expect(ctrl.followOnContentChange()).toBe(true);
      expect(el.scrollTo).toHaveBeenCalledTimes(1);
      expect(el.scrollTo).toHaveBeenCalledWith({ top: 900, behavior: 'auto' });

      ctrl.cleanup();
    });
  });
});
