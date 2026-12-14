---
name: vuetify-navigation-drawer-motion
description: Engineer buttery, 60/120fps motion for Vuetify 3 persistent/rail navigation drawers, lockstep v-main layout synchronization, zero-snap layered crossfades, and CSS Grid parent-to-subnav accordions. Use whenever building, auditing, refactoring, or fixing motion in v-navigation-drawer, rail-to-expanded sidebars, v-main padding transitions, or nested sidebar accordion groups in Vue 3 + Vuetify 3 applications.
---

# Vuetify 3 Navigation Drawer Motion

Craft-grade motion architecture for persistent/rail Vuetify 3 navigation drawers (`NavigationDrawer.vue`), synchronized `v-main` application shells (`default.vue`), and parent-to-subnav accordions. Grounded in Emil Kowalski's animation engineering principles (compositor-first properties, zero `transition: all`, zero `scale(0)` entrances, asymmetric timing, pointer-gated hovers, reduced-motion dignity) and BluePrintFish's module accent system (`CLAUDE.md`).

> **Scope & Design Posture:** A persistent navigation drawer is opened and collapsed dozens of times per session. Motion here serves **spatial consistency** and **state indication**—fast, crisp, interruptible CSS transitions that keep the user anchored without ever delaying navigation.

---

## 1. Motion Token System

Define drawer motion tokens once on `:root` (in `resources/js/layouts/default.vue` or global app styles) and reference them with fallbacks inside scoped component styles. Never scatter ad-hoc `cubic-bezier(0.4, 0, 0.2, 1)` or `ease-in` curves.

```css
:root {
  /* Apple / Ionic-grade drawer slide curve: fast launch, long frictionless settle */
  --nav-ease-drawer: cubic-bezier(0.32, 0.72, 0, 1);

  /* Strong ease-out for entering labels, accordion expansion, and press release */
  --nav-ease-out: cubic-bezier(0.23, 1, 0.32, 1);

  /* Balanced ease-in-out for collapsing accordions and symmetrical pivots (chevron) */
  --nav-ease-in-out: cubic-bezier(0.65, 0, 0.35, 1);

  /* Asymmetric drawer timing: deliberate expand, snappier collapse */
  --nav-drawer-open-ms: 300ms;
  --nav-drawer-close-ms: 260ms;
}
```

### Why These Curves & Timings

| Token | Value | Role |
| --- | --- | --- |
| `--nav-ease-drawer` | `cubic-bezier(0.32, 0.72, 0, 1)` | Drawer width & `v-main` `padding-left` travel; eliminates dead linear middle and hard stops |
| `--nav-ease-out` | `cubic-bezier(0.23, 1, 0.32, 1)` | Accordion open (`0fr -> 1fr`), label reveal, search/stage entrances, `:active` release |
| `--nav-ease-in-out` | `cubic-bezier(0.65, 0, 0.35, 1)` | Accordion collapse (`1fr -> 0fr`), chevron rotation (`180deg`), symmetrical reversals |
| `--nav-drawer-open-ms` | `300ms` | Opening gives staggered labels (`65ms` delay) room to resolve cleanly |
| `--nav-drawer-close-ms` | `260ms` | Closing exits slightly faster after labels vanish (`0ms` delay) so dismissal feels crisp |

---

## 2. Vuetify 3 `v-navigation-drawer` + `v-main` Lockstep Synchronization

By default, Vuetify 3 animates `v-main`'s `padding-left` (via `--v-layout-left`) with `0.2s cubic-bezier(0.4, 0, 0.2, 1)`. When `.pro-nav-drawer` uses a custom curve and duration (`300ms` / `260ms` with `--nav-ease-drawer`), the drawer edge and main content desync—producing a visible gap on expand or temporary overlap on collapse.

### Required Shell Rule (`default.vue`)

Override `.v-application .v-main` in unscoped layout styles so `padding-left` tracks the exact drawer curve:

```css
/* resources/js/layouts/default.vue */
.v-application .v-main {
  transition: padding-left var(--nav-drawer-open-ms) var(--nav-ease-drawer) !important;
}

@media (prefers-reduced-motion: reduce) {
  .v-application .v-main {
    transition: padding-left 140ms ease !important;
  }
}
```

### Drawer Root Rules (`NavigationDrawer.vue`)

Apply state-specific asymmetric transitions on `.pro-nav-drawer` (keeping `overflow-x: hidden !important` and `will-change: width`):

```css
.pro-nav-drawer {
  user-select: none;
  z-index: 1001 !important;
  will-change: width;
  transform: translateZ(0);
  backface-visibility: hidden;
  overflow-x: hidden !important;
}

.pro-nav-drawer.drawer-is-expanded {
  transition:
    width var(--nav-drawer-open-ms, 300ms) var(--nav-ease-drawer, cubic-bezier(0.32, 0.72, 0, 1)),
    box-shadow 240ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    border-color 200ms ease !important;
}

.pro-nav-drawer.drawer-is-rail {
  transition:
    width var(--nav-drawer-close-ms, 260ms) var(--nav-ease-drawer, cubic-bezier(0.32, 0.72, 0, 1)),
    box-shadow 240ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    border-color 200ms ease !important;
}
```

**Interruptibility check:** Because both `.pro-nav-drawer` and `.v-main` use CSS transitions (never `@keyframes`), clicking the toggle mid-flight smoothly retargets `width` and `padding-left` from their current presentation values.

---

## 3. Fixed `35px` Rail Icon Axis Alignment

When a `70px` rail expands to `272px`, **every primary anchor icon must remain stationary on the `35px` vertical center axis (`70px / 2`)**. Even a `2px` horizontal shift when toggling makes the whole column visibly twitch.

### Exact Geometry Formula

$$\text{Center}_X = \text{ContainerPadLeft} + \text{RowPadLeft} + \frac{\text{IconBoxWidth}}{2} = 35\text{px}$$

| Region | Container (`padding-inline`) | Row (`padding-inline`) | Icon Box Width | Left Edge | Center X |
| --- | --- | --- | --- | --- | --- |
| **Header Brand Orb** | `.pro-header-area`: `11px` | `.pro-brand-row`: `4px` | `.pro-brand-orb-box`: `40px` | `11 + 4 = 15px` | `15 + 20 = 35px` |
| **Nav Item Icons** | `.pro-nav-scroll-area`: `11px` | `.pro-nav-item`: `8px` | `.pro-icon-box`: `32px` | `11 + 8 = 19px` | `19 + 16 = 35px` |
| **Footer Avatar** | `.pro-footer-area`: `11px` | `.pro-user-row`: `7px` | `.pro-user-avatar`: `34px` | `11 + 7 = 18px` | `18 + 17 = 35px` |

### Invariants to Preserve Across States

1. **Identical horizontal padding in both states:** Never override `padding-left` or switch `justify-content: center` on `.drawer-is-rail` rows; keeping the exact `11px` + row-padding math locks every icon at `35px` automatically.
2. **Prevent flex-wrap or compression:** Set `flex-wrap: nowrap; white-space: nowrap;` on `.pro-brand-row`, `.pro-nav-item`, and `.pro-user-row`, and `flex-shrink: 0;` on `.pro-brand-orb-box`, `.pro-icon-box`, and `.pro-user-avatar`.
3. **Never change `padding-inline` on `.pro-nav-item` to `0 2px`:** In `NavigationDrawer.vue`, `padding: 0 2px` shifts the `32px` icon box to `11 + 2 + 16 = 29px` (off-axis by `6px`). Always use `padding: 0 8px`.

---

## 4. Zero-Snap Layered Crossfades Replacing `v-show` & `max-width: 0`

### Anti-Patterns That Cause Visual Snaps

1. **`v-show` (`display: none`):** Instantly removes elements from layout on close and pops them in without interpolation on open (e.g., `.pro-collapse-btn`, `.pro-search-input-wrap`, `.pro-rail-search-box`, `.pro-footer-actions`).
2. **`max-width: 0 !important; margin: 0 !important; padding: 0 !important; visibility: hidden;`:** Collapsing `max-width` to `0` triggers layout recalculation on every frame, fights flex sizing (`gap` collapses abruptly when `margin: 0` or `display: none` kicks in), and causes text truncation jitter during the drawer slide.
3. **Putting `.pro-subnav-accordion` inside the label-hiding rule:** Setting `max-width: 0` / `visibility: hidden` on `.pro-subnav-accordion` snaps open sub-menus away instantaneously instead of collapsing cleanly when entering rail mode.

### Pattern A: Fixed-Height Overlay Stages (Search & Section Headers)

When two representations occupy the same slot in rail vs. expanded mode, stack them inside a fixed-height `position: relative` stage and crossfade with `opacity` + `transform` + `pointer-events` gating. Zero vertical layout jump.

#### Search Stage (`40px` Fixed Height)

```css
.pro-search-stage {
  position: relative;
  height: 40px;
  width: 100%;
}

.pro-rail-search-box {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  transition:
    opacity 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    transform 180ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.pro-search-input-wrap {
  position: absolute;
  inset: 0;
  width: 250px; /* 272px drawer - 22px horizontal padding */
  display: flex;
  align-items: center;
  transition:
    opacity 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) 65ms,
    transform 220ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) 65ms;
}

/* Rail state: button visible, input tucked cleanly */
.drawer-is-rail .pro-rail-search-box {
  opacity: 1;
  transform: scale(1);
  pointer-events: auto;
  transition-delay: 65ms;
}
.drawer-is-rail .pro-search-input-wrap {
  opacity: 0;
  transform: translateX(-6px) scale(0.97);
  pointer-events: none;
  transition-duration: 120ms;
  transition-delay: 0ms;
}

/* Expanded state: input visible, button tucked cleanly */
.drawer-is-expanded .pro-rail-search-box {
  opacity: 0;
  transform: scale(0.95);
  pointer-events: none;
  transition-duration: 110ms;
  transition-delay: 0ms;
}
.drawer-is-expanded .pro-search-input-wrap {
  opacity: 1;
  transform: translateX(0) scale(1);
  pointer-events: auto;
}
```

When clicking the rail search button (`openSearchFromRail()`), set `main.sidebar_mini = false`, wait for `$nextTick` plus ~`80ms` (past the `65ms` reveal delay), and focus with `{ preventScroll: true }` so the browser never scrolls the drawer horizontally into view mid-slide.

#### Section Header Stage (`24px` Fixed Height)

```css
.pro-section-header {
  position: relative;
  height: 24px;
  padding: 0 8px;
  display: flex;
  align-items: center;
}

.pro-section-title {
  position: absolute;
  left: 8px;
  white-space: nowrap;
  pointer-events: none;
}

.pro-rail-micro-separator {
  position: absolute;
  left: 50%;
  top: 50%;
  width: 24px;
  height: 1px;
  transform: translate(-50%, -50%) scaleX(0.4);
  opacity: 0;
  transition:
    opacity 160ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    transform 180ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.drawer-is-rail .pro-rail-micro-separator {
  opacity: 1;
  transform: translate(-50%, -50%) scaleX(1);
  transition-delay: 60ms;
}
```

### Pattern B: Asymmetric Staggered Label Crossfade

Because the drawer clips horizontally (`overflow-x: hidden`), labels must **enter late** (once width clears the `70px` rail) and **exit early** (before the shrinking edge clips them):

```css
.pro-brand-text-block,
.pro-collapse-btn,
.pro-item-label-wrap,
.pro-user-info-wrap,
.pro-footer-actions,
.pro-section-title {
  white-space: nowrap;
  min-width: 0;
}

/* Expanding: wait 65-70ms so drawer clears rail width, then glide in */
.drawer-is-expanded .pro-brand-text-block,
.drawer-is-expanded .pro-collapse-btn,
.drawer-is-expanded .pro-item-label-wrap,
.drawer-is-expanded .pro-user-info-wrap,
.drawer-is-expanded .pro-footer-actions,
.drawer-is-expanded .pro-section-title {
  opacity: 1;
  transform: translateX(0);
  pointer-events: auto;
  transition:
    opacity 210ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) 65ms,
    transform 230ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) 65ms;
}

/* Collapsing: vanish immediately (0ms delay) before drawer edge hits text */
.drawer-is-rail .pro-brand-text-block,
.drawer-is-rail .pro-collapse-btn,
.drawer-is-rail .pro-item-label-wrap,
.drawer-is-rail .pro-user-info-wrap,
.drawer-is-rail .pro-footer-actions,
.drawer-is-rail .pro-section-title {
  opacity: 0;
  transform: translateX(-6px);
  pointer-events: none;
  transition:
    opacity 130ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) 0ms,
    transform 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) 0ms;
}
```

*(Keep `pointer-events: none` on `.pro-section-title` in both states since section titles are non-interactive.)*

---

## 5. Parent Nav -> Sub-Navs CSS Grid Accordion (`0fr <-> 1fr`)

Never animate `height: auto`, never use `v-scroll-y-transition` (`v-show`) for inline sub-nav stacks, and **never apply `translateY` to both `.pro-subnav-inner` and `.pro-subnav-row`** (a nested `-15px` + `-15px` double shift creates an exaggerated `30px` drop and blurry overshoot).

### Core Mechanics

1. **Asymmetric Grid Track Curve:**
   - **Expand (`.accordion-expanded`):** `290ms var(--nav-ease-out)` — snappy immediate opening when the user clicks a parent group.
   - **Collapse (`:not(.accordion-expanded)`):** `270ms var(--nav-ease-in-out)` — smooth, unhurried closing without snapping shut.
2. **Single-Layer Row Motion:** `.pro-subnav-inner` carries `min-height: 0; overflow: hidden;` and animates **only `opacity`**. `.pro-subnav-row` handles the subtle single-layer `translateY(-6px) -> 0` cascade.
3. **Capped Stagger Index:** Long menus (like the 17-item `Parameters` group) would overflow a `290ms` expand window if delayed linearly (`16 * 32ms = 512ms`). Cap the stagger index in `getChildAccentStyle(child, parentItem, index = 0)`:

```js
'--subnav-delay-idx': Math.min(index, 7)
```

With `calc(var(--subnav-delay-idx, 0) * 22ms + 18ms)`, item `0` starts at `18ms` and items `7..16` start at `172ms`—resolving smoothly inside the expand choreography. Collapse resets `transition-delay: 0ms !important;` so items fold away together.

### Accordion CSS (`NavigationDrawer.vue`)

```css
.pro-subnav-accordion {
  display: grid;
  grid-template-rows: 0fr;
  overflow: hidden;
  contain: paint;
  transition: grid-template-rows 270ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1));
}
.pro-subnav-accordion.accordion-expanded {
  grid-template-rows: 1fr;
  transition: grid-template-rows 290ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

/* Collapse cleanly when drawer enters rail mode without snapping visibility */
.drawer-is-rail .pro-subnav-accordion {
  grid-template-rows: 0fr;
  opacity: 0;
  pointer-events: none;
}

.pro-subnav-inner {
  min-height: 0;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 4px 0 4px 18px;
  opacity: 0;
  transition: opacity 210ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1));
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-inner {
  opacity: 1;
  transition: opacity 230ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.pro-subnav-row {
  display: flex;
  align-items: center;
  height: 32px;
  border-radius: 8px;
  padding: 0 8px;
  gap: 8px;
  position: relative;
  opacity: 0;
  transform: translateY(-6px);
  transition:
    transform 200ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1)),
    opacity 180ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1)),
    background-color 150ms ease;
  transition-delay: 0ms !important;
  user-select: none;
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-row {
  opacity: 1;
  transform: translateY(0);
  transition:
    transform 240ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    opacity 220ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    background-color 150ms ease;
  transition-delay: calc(var(--subnav-delay-idx, 0) * 22ms + 18ms);
}
```

### Tree Line & Chevron Sync

```css
.pro-subnav-tree-line {
  position: absolute;
  left: -8px;
  top: 0;
  bottom: 0;
  width: 1.5px;
  background: rgba(var(--v-border-color), 0.14);
  transform-origin: top;
  transform: scaleY(0);
  opacity: 0;
  transition:
    transform 240ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1)),
    opacity 200ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1));
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-tree-line {
  transform: scaleY(1);
  opacity: 1;
  transition:
    transform 280ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    opacity 240ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.pro-group-chevron {
  opacity: 0.5;
  transform-origin: center center;
  transition:
    transform 260ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1)),
    opacity 200ms ease;
}
.chevron-rotated {
  transform: rotate(180deg);
  opacity: 0.95;
}
```

### Matching Rail-Mode Mini Sub-Nav CSS Grid Accordion

Replace `<v-scroll-y-transition>` + `v-show` on `.pro-rail-subnavs-col` with a matching CSS Grid wrapper (`.pro-rail-subnavs-accordion`) so rail sub-items expand and collapse smoothly with zero `transition: all`:

```html
<div
  class="pro-rail-subnavs-accordion"
  :class="{ 'rail-subnavs-expanded': main.sidebar_mini && isGroupExpanded(item.id) }"
>
  <div class="pro-rail-subnavs-col">
    <!-- mini icon items -->
  </div>
</div>
```

```css
.pro-rail-subnavs-accordion {
  display: grid;
  grid-template-rows: 0fr;
  overflow: hidden;
  contain: paint;
  transition: grid-template-rows 240ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1));
}
.pro-rail-subnavs-accordion.rail-subnavs-expanded {
  grid-template-rows: 1fr;
  transition: grid-template-rows 260ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.pro-rail-subnavs-col {
  min-height: 0;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 0;
  margin: 0;
  opacity: 0;
  transform: translateY(-4px);
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid transparent;
  transition:
    opacity 180ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1)),
    transform 200ms var(--nav-ease-in-out, cubic-bezier(0.65, 0, 0.35, 1)),
    background-color 200ms ease,
    border-color 200ms ease;
}
.pro-rail-subnavs-accordion.rail-subnavs-expanded .pro-rail-subnavs-col {
  padding: 6px 0;
  margin: 4px 0 6px;
  opacity: 1;
  transform: translateY(0);
  border-style: dashed;
  border-color: rgba(255, 255, 255, 0.12);
  transition:
    opacity 220ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    transform 240ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
    background-color 200ms ease,
    border-color 200ms ease;
}
```

---

## 6. Performance, Pointer Gating, Accessibility & Theme Rules

### Hard Motion Bans

| Never | Always Instead |
| --- | --- |
| `transition: all` | Explicit property list (`transform`, `opacity`, `background-color`, `border-color`, `box-shadow`) |
| `scale(0)` on tooltips, buttons, search stage | Start at `scale(0.95)`–`scale(0.97)` with `opacity: 0` (`scaleY(0)` / `scaleX(0.4)` reserved for 1D indicator bars/lines) |
| `ease-in` on UI entrances | `--nav-ease-out` or `--nav-ease-drawer` |
| Ungated `:hover` transform rules | Wrap all hover `translate` / `scale` in `@media (hover: hover) and (pointer: fine)` |
| Silent zero-feedback presses | `:active` scale feedback (`0.94–0.98`) at `90–120ms` |

### Pointer Gating & Tactile Press (`0.94–0.98`)

```css
@media (hover: hover) and (pointer: fine) {
  .pro-nav-item:hover .pro-icon-box {
    transform: scale(1.05);
  }
  .pro-subnav-accordion.accordion-expanded .pro-subnav-row:hover {
    transform: translateY(0) translateX(3px);
    transition-delay: 0ms !important;
  }
  .pro-subnav-row:hover .pro-subnav-icon-pill {
    transform: scale(1.12);
  }
  .pro-rail-sub-item:hover {
    transform: scale(1.08);
  }
  .pro-footer-action-btn:hover {
    transform: scale(1.08);
  }
  .systembar-nav-toggle-btn:hover {
    transform: scale(1.04);
  }
}

/* Tactile press feedback applies on both mouse and touch */
.pro-nav-item:active {
  transform: scale(0.98);
  transition-duration: 90ms;
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-row:active {
  transform: translateY(0) translateX(2px) scale(0.98);
  transition-duration: 90ms;
  transition-delay: 0ms !important;
}
.pro-collapse-btn:active,
.pro-rail-search-btn:active,
.pro-footer-action-btn:active {
  transform: scale(0.95);
  transition-duration: 90ms;
}
.systembar-nav-toggle-btn:active {
  transform: scale(0.94);
  transition: transform 120ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
```

### Reduced Motion (`prefers-reduced-motion: reduce`)

Keep comprehension-aiding opacity fades (`140ms–160ms ease`) while eliminating vestibular slide, scale, and stagger motion:

```css
@media (prefers-reduced-motion: reduce) {
  .pro-nav-drawer,
  .pro-nav-drawer.drawer-is-expanded,
  .pro-nav-drawer.drawer-is-rail {
    transition: width 140ms ease, border-color 140ms ease !important;
  }

  .pro-brand-text-block,
  .pro-collapse-btn,
  .pro-item-label-wrap,
  .pro-user-info-wrap,
  .pro-footer-actions,
  .pro-section-title,
  .pro-rail-search-box,
  .pro-search-input-wrap,
  .pro-rail-micro-separator {
    transition: opacity 140ms ease !important;
    transition-delay: 0ms !important;
  }

  .pro-subnav-accordion,
  .pro-rail-subnavs-accordion {
    transition: none !important;
  }

  .pro-subnav-inner,
  .pro-subnav-row,
  .pro-subnav-tree-line,
  .pro-rail-subnavs-col {
    transition: opacity 150ms ease !important;
    transition-delay: 0ms !important;
    transform: none !important;
  }

  .pro-group-chevron {
    transition: opacity 140ms ease !important;
  }
  .chevron-rotated {
    transform: rotate(180deg);
  }
}
```

### Theme Polarity & `CLAUDE.md` Module Accent Preservation

- **Dark Surface Polarity (`#0B0F19`):** `.drawer-theme-dark` and `.drawer-theme-dark .pro-footer-area` use `#0B0F19` with `border: 1px solid rgba(255, 255, 255, 0.08)` and `#F8FAFC` / `#CBD5E1` text.
- **Light Surface Polarity (`#FFFFFF`):** `.drawer-theme-light` and `.drawer-theme-light .pro-footer-area` use `#FFFFFF` with `border: 1px solid rgba(0, 0, 0, 0.08)` and `#0F172A` / `#334155` text.
- **Module Accents (`CLAUDE.md`):** Never replace per-module hex accents with generic Vuetify colors (`info`, `teal`, `purple`). Always inject `--accent-color` / `--accent-bg-active` on parent rows and `--child-color` / `--child-bg-active` on sub-nav rows, using `getAccessibleThemeColor(hex, main.is_dark)` for WCAG AA label and tooltip contrast across both themes.

---

## 7. Chrome DevTools Verification Checklist

Run these checks in Chrome DevTools after editing drawer or shell motion:

1. **Fixed `35px` Center-Axis Alignment (`getBoundingClientRect`):**
   Toggle between rail (`70px`) and expanded (`272px`), then run in the DevTools Console and confirm every anchor stays within `±0.5px` of `35px` in **both** states:
   ```js
   ['.pro-brand-orb-box', '.pro-icon-box', '.pro-user-avatar'].map((sel) => {
     const r = document.querySelector(sel)?.getBoundingClientRect();
     return { sel, centerX: r ? +(r.left + r.width / 2).toFixed(2) : null };
   });
   ```
2. **Lockstep Curve & Duration (`getComputedStyle`):**
   Verify `.pro-nav-drawer` and `.v-application .v-main` share `--nav-ease-drawer` (`cubic-bezier(0.32, 0.72, 0, 1)`), `.pro-subnav-accordion.accordion-expanded` resolves to `0.29s` `cubic-bezier(0.23, 1, 0.32, 1)`, collapsed accordion resolves to `0.27s` `cubic-bezier(0.65, 0, 0.35, 1)`, and `.pro-subnav-inner` has `transform: none` (no double `translateY`).
   ```js
   ['.pro-nav-drawer', '.v-application .v-main', '.pro-subnav-accordion', '.pro-subnav-inner', '.pro-group-chevron']
     .map((sel) => {
       const el = document.querySelector(sel);
       if (!el) return { sel, missing: true };
       const cs = getComputedStyle(el);
       return { sel, prop: cs.transitionProperty, dur: cs.transitionDuration, timing: cs.transitionTimingFunction, transform: cs.transform };
     });
   ```
3. **Slow-Motion Frame Inspection:**
   Open DevTools **Animations** panel, set playback speed to `25%` (`4x` slow-mo), and verify:
   - Drawer edge and `v-main` content edge move in lockstep with zero gap or overlap.
   - Labels fade in cleanly after `65ms` on expand and disappear before clipping on collapse.
   - Search input / rail button and section title / rail separator crossfade in place with `0px` vertical jump.
   - 17-item `Parameters` accordion finishes cascading within the `290ms` expand window and folds smoothly on collapse.
   - Rail mini sub-navs expand/collapse smoothly without popping.
4. **Light/Dark, Reduced Motion & Console Check:**
   Toggle Dark (`#0B0F19`) and Light (`#FFFFFF`) themes, emulate `prefers-reduced-motion: reduce` in DevTools **Rendering**, and confirm `0` console errors and `0` runtime warnings.
