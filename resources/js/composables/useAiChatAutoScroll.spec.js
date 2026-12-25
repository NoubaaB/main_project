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
});
