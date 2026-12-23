<template>
  <div
    ref="rootEl"
    class="pa-8 text-center d-flex flex-column align-center justify-center app-table-empty-state"
    :style="containerStyle"
  >
    <v-icon size="42" :color="color" class="mb-2">{{ icon }}</v-icon>
    <div
      class="text-subtitle-1 font-weight-bold text-high-emphasis"
      :class="{ 'mb-2': !description }"
    >
      {{ title }}
    </div>
    <div
      v-if="description"
      class="text-caption text-medium-emphasis mb-3"
      style="max-width: 460px;"
    >
      {{ description }}
    </div>
    <v-btn
      v-if="hasFilters"
      type="button"
      variant="tonal"
      color="warning"
      rounded="lg"
      size="small"
      class="mt-1"
      prepend-icon="mdi-filter-off"
      @click="$emit('clear-filters')"
    >
      {{ clearFiltersLabel || $t('clear_filters') }}
    </v-btn>
    <v-btn
      v-else-if="canCreate && createLabel"
      type="button"
      variant="flat"
      :color="color"
      rounded="lg"
      size="small"
      class="mt-1 font-weight-bold"
      :style="ctaTextStyle"
      @click="$emit('create')"
    >
      <template #prepend>
        <v-icon :style="ctaTextStyle">{{ createIcon }}</v-icon>
      </template>
      <span :style="ctaTextStyle">{{ createLabel }}</span>
    </v-btn>
  </div>
</template>

<script>
/**
 * Determine whether a hex color has high relative luminance so flat CTA buttons
 * pick dark readable foreground text instead of white.
 */
function isLightHexColor(color) {
  if (!color || typeof color !== 'string') return false;
  const trimmed = color.trim();
  if (!trimmed.startsWith('#')) return false;

  let hex = trimmed.slice(1);
  if (hex.length === 3 || hex.length === 4) {
    hex = hex
      .slice(0, 3)
      .split('')
      .map((c) => c + c)
      .join('');
  } else if (hex.length === 8) {
    hex = hex.slice(0, 6);
  }
  if (!/^[0-9a-fA-F]{6}$/.test(hex)) return false;

  const r = parseInt(hex.slice(0, 2), 16) / 255;
  const g = parseInt(hex.slice(2, 4), 16) / 255;
  const b = parseInt(hex.slice(4, 6), 16) / 255;
  const toLinear = (c) => (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
  const luminance = 0.2126 * toLinear(r) + 0.7152 * toLinear(g) + 0.0722 * toLinear(b);
  return luminance > 0.42;
}

/**
 * Find the nearest horizontally scrollable ancestor container (overflow-x auto/scroll).
 */
function findHorizontalScrollContainer(el) {
  let cur = el ? el.parentElement : null;
  while (cur && cur !== document.body && cur !== document.documentElement) {
    const overflowX = window.getComputedStyle(cur).overflowX;
    if (overflowX === 'auto' || overflowX === 'scroll') {
      return cur;
    }
    cur = cur.parentElement;
  }
  return null;
}

export default {
  name: 'TableEmptyState',
  props: {
    icon: {
      type: String,
      required: true,
    },
    color: {
      type: String,
      default: '#42A5F5',
    },
    title: {
      type: String,
      required: true,
    },
    description: {
      type: String,
      default: '',
    },
    hasFilters: {
      type: Boolean,
      default: false,
    },
    clearFiltersLabel: {
      type: String,
      default: '',
    },
    canCreate: {
      type: Boolean,
      default: false,
    },
    createLabel: {
      type: String,
      default: '',
    },
    createIcon: {
      type: String,
      default: 'mdi-plus',
    },
  },
  emits: ['clear-filters', 'create'],
  data() {
    return {
      stickyWidth: null,
    };
  },
  computed: {
    ctaTextColor() {
      if (!this.color || !String(this.color).trim().startsWith('#')) {
        return null;
      }
      return isLightHexColor(this.color) ? '#1E293B' : '#FFFFFF';
    },
    ctaTextStyle() {
      return this.ctaTextColor ? { color: this.ctaTextColor } : undefined;
    },
    containerStyle() {
      if (!this.stickyWidth) return undefined;
      return {
        position: 'sticky',
        left: '0px',
        width: `${this.stickyWidth}px`,
        maxWidth: '100%',
        boxSizing: 'border-box',
      };
    },
  },
  mounted() {
    this.$nextTick(() => {
      this.setupStickyObserver();
      this.updateStickyLayout();
    });
  },
  activated() {
    this.$nextTick(() => {
      this.scheduleStickyLayout();
    });
  },
  deactivated() {
    this.cancelStickyLayoutRaf();
  },
  beforeUnmount() {
    this.teardownStickyObserver();
  },
  methods: {
    cancelStickyLayoutRaf() {
      if (this._stickyRaf !== null && this._stickyRaf !== undefined && typeof window !== 'undefined') {
        window.cancelAnimationFrame(this._stickyRaf);
        this._stickyRaf = null;
      }
    },
    scheduleStickyLayout() {
      if (typeof window === 'undefined') return;
      this.cancelStickyLayoutRaf();
      this._stickyRaf = window.requestAnimationFrame(() => {
        this._stickyRaf = null;
        this.updateStickyLayout();
      });
    },
    setupStickyObserver() {
      this.teardownStickyObserver();
      const el = this.$refs.rootEl;
      if (!el || typeof window === 'undefined') return;

      this._scrollEl = findHorizontalScrollContainer(el);
      this._tableEl = el.closest('table');
      this._tdEl = el.closest('td, th');

      if (typeof ResizeObserver !== 'undefined') {
        this._resizeObserver = new ResizeObserver(() => {
          this.scheduleStickyLayout();
        });
        if (this._scrollEl) this._resizeObserver.observe(this._scrollEl);
        if (this._tableEl) this._resizeObserver.observe(this._tableEl);
        if (this._tdEl) this._resizeObserver.observe(this._tdEl);
      }

      this._onWindowResize = () => this.scheduleStickyLayout();
      window.addEventListener('resize', this._onWindowResize, { passive: true });
    },
    teardownStickyObserver() {
      this.cancelStickyLayoutRaf();
      if (this._resizeObserver) {
        this._resizeObserver.disconnect();
        this._resizeObserver = null;
      }
      if (this._onWindowResize) {
        window.removeEventListener('resize', this._onWindowResize);
        this._onWindowResize = null;
      }
      this._scrollEl = null;
      this._tableEl = null;
      this._tdEl = null;
    },
    updateStickyLayout() {
      const el = this.$refs.rootEl;
      if (!el || !el.isConnected || typeof window === 'undefined') return;

      const scrollEl = this._scrollEl || findHorizontalScrollContainer(el);
      const tableEl = this._tableEl || el.closest('table');
      const tdEl = this._tdEl || el.closest('td, th');
      this._scrollEl = scrollEl;
      this._tableEl = tableEl;
      this._tdEl = tdEl;

      if (!scrollEl || !tableEl || !scrollEl.contains(tableEl)) {
        if (this.stickyWidth !== null) {
          this.stickyWidth = null;
        }
        return;
      }

      const cs = window.getComputedStyle(scrollEl);
      const padX = (parseFloat(cs.paddingLeft) || 0) + (parseFloat(cs.paddingRight) || 0);
      const wrapWidth = Math.max(0, Math.floor(scrollEl.clientWidth - padX));
      const tableWidth = Math.max(
        tdEl ? tdEl.clientWidth : 0,
        tableEl.scrollWidth || 0,
        tableEl.clientWidth || 0
      );

      const nextStickyWidth = wrapWidth > 0 && tableWidth > wrapWidth + 2 ? wrapWidth : null;
      if (this.stickyWidth !== nextStickyWidth) {
        this.stickyWidth = nextStickyWidth;
      }
    },
  },
};
</script>

<style scoped>
.app-table-empty-state {
  width: 100%;
}
</style>
