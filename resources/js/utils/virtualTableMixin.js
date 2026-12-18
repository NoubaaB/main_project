/**
 * Mixin providing high-performance virtual windowing for standard HTML tables
 * without pagination. Renders only visible rows + buffer, with zero DOM lag.
 */
export default {
  data() {
    return {
      tableScrollTop: 0,
      tableContainerHeight: 600,
      rowHeight: 44, // standard row height in px
      virtualBuffer: 8, // buffer rows above and below viewport (reduced for ultra-fast DOM rendering)
      _scrollRaf: null,
      _resizeRaf: null,
      _resizeObserver: null,
    };
  },
  computed: {
    virtualTotalCount() {
      return this.colFilteredItems ? this.colFilteredItems.length : 0;
    },
    virtualStartIndex() {
      if (this.virtualTotalCount <= 40) return 0;
      const idx = Math.floor(this.tableScrollTop / this.rowHeight) - this.virtualBuffer;
      return Math.max(0, idx);
    },
    virtualEndIndex() {
      if (this.virtualTotalCount <= 40) return this.virtualTotalCount;
      const inView = Math.ceil(this.tableContainerHeight / this.rowHeight);
      const idx = Math.floor(this.tableScrollTop / this.rowHeight) + inView + this.virtualBuffer;
      return Math.min(this.virtualTotalCount, idx);
    },
    virtualTopHeight() {
      if (this.virtualTotalCount <= 40) return 0;
      return this.virtualStartIndex * this.rowHeight;
    },
    virtualBottomHeight() {
      if (this.virtualTotalCount <= 40) return 0;
      return Math.max(0, (this.virtualTotalCount - this.virtualEndIndex) * this.rowHeight);
    },
    visibleItems() {
      if (this.virtualTotalCount <= 40) return this.colFilteredItems || [];
      return (this.colFilteredItems || []).slice(this.virtualStartIndex, this.virtualEndIndex);
    },
  },
  methods: {
    cancelVirtualTableRafs() {
      if (this._scrollRaf != null) {
        cancelAnimationFrame(this._scrollRaf);
        this._scrollRaf = null;
      }
      if (this._resizeRaf != null) {
        cancelAnimationFrame(this._resizeRaf);
        this._resizeRaf = null;
      }
    },
    onTableScroll(e) {
      if (this._scrollRaf != null) cancelAnimationFrame(this._scrollRaf);
      const target = e && e.target;
      if (!target) return;
      const st = target.scrollTop;
      this._scrollRaf = requestAnimationFrame(() => {
        this._scrollRaf = null;
        this.tableScrollTop = st;
      });
    },
    resetTableScroll() {
      this.tableScrollTop = 0;
      if (this.$refs.tableWrap) {
        this.$refs.tableWrap.scrollTop = 0;
      }
    },
  },
  mounted() {
    this.$nextTick(() => {
      if (this.$refs.tableWrap) {
        this.tableContainerHeight = this.$refs.tableWrap.clientHeight || 600;
        if (typeof window !== 'undefined' && window.ResizeObserver) {
          this._resizeObserver = new ResizeObserver((entries) => {
            let nextHeight = null;
            for (const entry of entries) {
              if (entry.target === this.$refs.tableWrap) {
                const candidate = Math.round(entry.contentRect.height);
                // Only update when vertical height actually changes (ignores sidebar width animations)
                if (candidate > 0 && Math.abs(candidate - this.tableContainerHeight) >= 2) {
                  nextHeight = candidate;
                }
              }
            }
            if (nextHeight !== null) {
              if (this._resizeRaf != null) cancelAnimationFrame(this._resizeRaf);
              this._resizeRaf = requestAnimationFrame(() => {
                this._resizeRaf = null;
                if (this.$refs.tableWrap && this.$refs.tableWrap.isConnected) {
                  this.tableContainerHeight = nextHeight;
                }
              });
            }
          });
          this._resizeObserver.observe(this.$refs.tableWrap);
        }
      }
    });
  },
  deactivated() {
    this.cancelVirtualTableRafs();
  },
  beforeUnmount() {
    this.cancelVirtualTableRafs();
    if (this._resizeObserver) {
      this._resizeObserver.disconnect();
      this._resizeObserver = null;
    }
  },
};
