<template>
  <v-navigation-drawer
    ref="drawerRoot"
    :model-value="isMobileViewport ? !main.sidebar_mini : true"
    @update:model-value="onDrawerModelUpdate"
    :permanent="!isMobileViewport"
    :temporary="isMobileViewport"
    :scrim="isMobileViewport"
    :touchless="true"
    :disable-resize-watcher="true"
    :mobile-breakpoint="960"
    :rail="isRailMode"
    :rail-width="70"
    :width="272"
    class="pro-nav-drawer"
    :class="[
      main.is_dark ? 'drawer-theme-dark' : 'drawer-theme-light',
      isRailMode ? 'drawer-is-rail' : 'drawer-is-expanded',
      isRailMode && isRailSettled ? 'drawer-rail-settled' : '',
      isMobileViewport ? 'drawer-is-mobile' : 'drawer-is-desktop'
    ]"
    @click="handleDrawerClick"
  >
    <!-- ============================================================
         1. BRAND & SYSTEM HEADER
         ============================================================ -->
    <div class="pro-header-area">
      <div class="pro-brand-row">
        <div
          class="pro-brand-main cursor-pointer"
          role="button"
          tabindex="0"
          :aria-label="isRailMode ? t('expand_sidebar') : t('home')"
          @click="handleBrandClick"
          @keydown.enter.prevent="handleBrandClick"
          @keydown.space.prevent="handleBrandClick"
          @mouseenter="onRailBrandEnter($event)"
          @mouseleave="onRailTriggerLeave('single')"
          @focus="onRailFocusEnter($event, 'brand')"
          @blur="onRailTriggerLeave('single')"
        >
          <!-- Orbit Logo Avatar -->
          <div class="pro-brand-orb-box">
            <img
              :src="displayAvatarUrl"
              alt="Jupiter"
              class="pro-brand-logo-img"
              @error="onAvatarError"
            />
            <span
              class="pro-brand-status-dot"
              :class="isServerConnected ? 'status-connected' : 'status-cut'"
              :title="!isRailMode ? (isServerConnected ? t('server_connected') : t('connection_cut')) : undefined"
            ></span>
          </div>

          <!-- Brand Details (Expanded Mode) -->
          <div class="pro-brand-text-block">
            <div class="pro-brand-name-line">
              <span class="pro-brand-title">Jupiter</span>
              <span class="pro-brand-edition-chip">ERP</span>
              <span class="pro-brand-version-chip">v{{ main.app_version }}</span>
            </div>
            <div class="pro-brand-meta-line">
              <span
                class="pro-meta-pulse-dot"
                :class="isServerConnected ? 'pulse-live' : 'pulse-cut'"
              ></span>
              <span class="pro-meta-label">
                {{ isServerConnected ? (t('active') + ' • ' + t('cloud')) : t('connection_cut') }}
              </span>
            </div>
          </div>
        </div>

        <!-- In-Drawer Toggle Button (Visible when expanded) -->
        <button
          type="button"
          class="pro-collapse-btn"
          :tabindex="isRailMode ? -1 : 0"
          @click.stop="toggleSidebar"
          :title="!isRailMode ? t('collapse_sidebar') : undefined"
          :aria-label="t('collapse_sidebar')"
        >
          <v-icon size="16">mdi-chevron-left</v-icon>
        </button>
      </div>
    </div>

    <!-- ============================================================
         2. NAVIGATION SEARCH FILTER
         ============================================================ -->
    <div class="pro-search-area">
      <div class="pro-search-stage">
        <!-- Expanded Search Input -->
        <div class="pro-search-input-wrap" :aria-hidden="isRailMode ? 'true' : undefined">
          <v-text-field
            ref="searchInput"
            v-model="filterQuery"
            :tabindex="isRailMode ? -1 : 0"
            :placeholder="t('filter_menu')"
            prepend-inner-icon="mdi-magnify"
            density="compact"
            variant="outlined"
            rounded="lg"
            hide-details
            clearable
            color="#42A5F5"
            class="pro-search-text-field"
          ></v-text-field>
        </div>

        <!-- Rail Search Icon Button -->
        <div class="pro-rail-search-box" :aria-hidden="!isRailMode ? 'true' : undefined">
          <button
            type="button"
            class="pro-rail-search-btn"
            :tabindex="isRailMode ? 0 : -1"
            :aria-label="t('filter_menu')"
            @click="openSearchFromRail"
            @mouseenter="onRailSearchEnter($event)"
            @mouseleave="onRailTriggerLeave('single')"
            @focus="onRailFocusEnter($event, 'search')"
            @blur="onRailTriggerLeave('single')"
          >
            <v-icon size="17">mdi-magnify</v-icon>
          </button>
        </div>
      </div>
    </div>

    <!-- Micro Section Divider -->
    <div class="pro-nav-divider mx-3 my-1"></div>

    <!-- ============================================================
         3. UNIFIED NAVIGATION LIST (Zero Destroy/Mount Lag)
         ============================================================ -->
    <div class="pro-nav-scroll-area" @scroll.passive="onNavScroll">
      <div
        v-for="(section, sIdx) in filteredSections"
        :key="'sec-' + sIdx"
        class="pro-section-group"
      >
        <!-- Section Header Label or Rail Micro Separator -->
        <div class="pro-section-header">
          <span class="pro-section-title">{{ section.title }}</span>
          <div v-if="sIdx > 0" class="pro-rail-micro-separator"></div>
        </div>

        <!-- Section Items -->
        <div class="pro-section-items-col">
          <template v-for="item in section.items" :key="'item-' + item.id">
            <!-- ── 3B. SINGLE LEAF NAV LINK (No Children) ── -->
            <div
              v-if="!item.children || item.children.length === 0"
              class="pro-nav-item cursor-pointer"
              :class="{ 'is-active': isRouteActive(item.url) }"
              :style="getItemAccentStyle(item)"
              role="link"
              tabindex="0"
              :aria-label="item.title"
              :aria-current="isRouteActive(item.url) ? 'page' : undefined"
              @click.stop="handleLeafNavClick(item)"
              @keydown.enter.prevent="handleLeafNavClick(item)"
              @keydown.space.prevent="handleLeafNavClick(item)"
              @mouseenter="onRailLeafEnter($event, item, section)"
              @mouseleave="onRailTriggerLeave('single')"
              @focus="onRailFocusEnter($event, 'leaf', item, section)"
              @blur="onRailTriggerLeave('single')"
            >
              <div class="pro-item-active-bar" :style="{ backgroundColor: item.color }"></div>
              <div
                class="pro-icon-box"
                :style="getItemIconBoxStyle(item, isRouteActive(item.url))"
              >
                <v-icon size="17" :color="item.color">{{ item.icon }}</v-icon>
              </div>
              <div class="pro-item-label-wrap">
                <span class="pro-item-title">{{ item.title }}</span>
              </div>
            </div>

            <!-- ── 3C. ACCORDION GROUP WITH SUB-ITEMS ── -->
            <div
              v-else
              class="pro-nav-group-root"
              :class="{
                'group-open': isGroupExpanded(item.id) && !isRailMode,
                'has-active-child': isAnyChildActive(item)
              }"
              :style="getItemAccentStyle(item)"
            >
              <!-- Group Trigger Row -->
              <div
                class="pro-nav-item pro-group-header cursor-pointer"
                :class="{ 'is-active': isAnyChildActive(item) }"
                role="button"
                tabindex="0"
                :aria-label="item.title"
                :aria-expanded="isGroupExpanded(item.id)"
                @click="handleGroupClick(item.id)"
                @keydown.enter.prevent="handleGroupClick(item.id)"
                @keydown.space.prevent="handleGroupClick(item.id)"
                @mouseenter="onRailGroupEnter($event, item)"
                @mouseleave="onRailTriggerLeave('group')"
                @focus="onRailFocusEnter($event, 'group', item)"
                @blur="onRailTriggerLeave('group')"
              >
                <div class="pro-item-active-bar" :style="{ backgroundColor: item.color }"></div>
                <div
                  class="pro-icon-box"
                  :style="getItemIconBoxStyle(item, isAnyChildActive(item))"
                >
                  <v-icon size="17" :color="item.color">{{ item.icon }}</v-icon>
                </div>
                <div class="pro-item-label-wrap">
                  <span class="pro-item-title">{{ item.title }}</span>
                  <span
                    class="pro-group-count-pill ml-auto mr-1"
                    :style="getGroupCountPillStyle(item)"
                  >
                    {{ item.children.length }}
                  </span>
                  <v-icon
                    size="15"
                    class="pro-group-chevron"
                    :class="{ 'chevron-rotated': isGroupExpanded(item.id) }"
                  >
                    mdi-chevron-down
                  </v-icon>
                </div>
              </div>

              <!-- Rail Mode Mini Sub-navs Column (Unfolds cleanly only after width settles at 70px) -->
              <div
                class="pro-rail-subnavs-accordion"
                :class="{ 'rail-subnavs-expanded': isRailMode && isRailSettled && isGroupExpanded(item.id) }"
              >
                <div class="pro-rail-subnavs-inner">
                  <div class="pro-rail-subnavs-col">
                    <div
                      v-for="(child, msIdx) in item.children"
                      :key="'rail-sub-' + msIdx"
                      class="pro-rail-sub-item cursor-pointer"
                      :class="{ 'is-active': isRouteActive(child[2]) }"
                      role="link"
                      :tabindex="isRailMode && isRailSettled && isGroupExpanded(item.id) ? 0 : -1"
                      :aria-label="child[1]"
                      :aria-current="isRouteActive(child[2]) ? 'page' : undefined"
                      @click.stop="handleRailSubItemClick(child[2])"
                      @keydown.enter.prevent="handleRailSubItemClick(child[2])"
                      @keydown.space.prevent="handleRailSubItemClick(child[2])"
                      @mouseenter="onRailSubItemEnter($event, child, item)"
                      @mouseleave="onRailTriggerLeave('single')"
                      @focus="onRailFocusEnter($event, 'sub', child, item)"
                      @blur="onRailTriggerLeave('single')"
                    >
                      <div
                        class="pro-rail-sub-icon-box"
                        :style="getRailSubIconStyle(child, item, msIdx, isRouteActive(child[2]))"
                      >
                        <v-icon size="14" :color="getChildColor(child, item)">
                          {{ child[0] || 'mdi-circle-small' }}
                        </v-icon>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Sub-items List (Smooth 60fps CSS Grid Accordion for Expanded Mode) -->
              <div
                class="pro-subnav-accordion"
                :class="{ 'accordion-expanded': isGroupExpanded(item.id) && !isRailMode }"
              >
                <div class="pro-subnav-inner">
                  <div
                    v-for="(child, cIdx) in item.children"
                    :key="'sub-' + cIdx"
                    class="pro-subnav-row cursor-pointer"
                    :class="{ 'is-active': isRouteActive(child[2]) }"
                    :style="getChildAccentStyle(child, item, cIdx)"
                    role="link"
                    :tabindex="!isRailMode && isGroupExpanded(item.id) ? 0 : -1"
                    :aria-label="child[1]"
                    :aria-current="isRouteActive(child[2]) ? 'page' : undefined"
                    @click.stop="navigateTo(child[2])"
                    @keydown.enter.prevent="navigateTo(child[2])"
                    @keydown.space.prevent="navigateTo(child[2])"
                  >
                    <div class="pro-subnav-tree-line"></div>
                    <div
                      class="pro-subnav-icon-pill"
                      :style="getSubIconPillStyle(child, item, cIdx)"
                    >
                      <v-icon size="13" :color="getChildColor(child, item)">
                        {{ child[0] || 'mdi-circle-small' }}
                      </v-icon>
                    </div>
                    <span
                      class="pro-subnav-title"
                      :style="getSubTitleStyle(child, item, cIdx, isRouteActive(child[2]))"
                    >
                      {{ child[1] }}
                    </span>
                  </div>
                </div>
              </div>
            </div>
          </template>
        </div>
      </div>
    </div>

    <!-- ============================================================
         4. USER PROFILE & FOOTER AREA
         ============================================================ -->
    <div class="pro-footer-area">
      <div class="pro-user-row">
        <div
          class="pro-user-main cursor-pointer"
          role="button"
          tabindex="0"
          :aria-label="isRailMode ? t('expand_sidebar') : t('my_profile')"
          @click="handleProfileClick"
          @keydown.enter.prevent="handleProfileClick"
          @keydown.space.prevent="handleProfileClick"
          @mouseenter="onRailProfileEnter($event)"
          @mouseleave="onRailTriggerLeave('single')"
          @focus="onRailFocusEnter($event, 'profile')"
          @blur="onRailTriggerLeave('single')"
        >
          <v-avatar size="34" class="pro-user-avatar">
            <span class="pro-avatar-initials">{{ userInitials }}</span>
          </v-avatar>

          <div class="pro-user-info-wrap">
            <span class="pro-user-name">{{ userName }}</span>
            <span class="pro-user-role">{{ userRole }} • <strong class="pro-footer-version">v{{ main.app_version }}</strong></span>
          </div>
        </div>

        <div class="pro-footer-actions" :aria-hidden="isRailMode ? 'true' : undefined">
          <button
            type="button"
            class="pro-footer-action-btn"
            :tabindex="isRailMode ? -1 : 0"
            @click.stop="handleFooterProfileSettingsClick"
            :title="!isRailMode ? t('my_profile') : undefined"
            :aria-label="t('my_profile')"
          >
            <v-icon size="16">mdi-cog-outline</v-icon>
          </button>
          <button
            type="button"
            class="pro-footer-action-btn logout-action-btn"
            :tabindex="isRailMode ? -1 : 0"
            @click.stop="handleLogoutClick"
            :title="!isRailMode ? t('logout') : undefined"
            :aria-label="t('logout')"
          >
            <v-icon size="16">mdi-power</v-icon>
          </button>
        </div>
      </div>
    </div>

    <!-- ============================================================
         5. SINGLE SHARED FLOATING RAIL TOOLTIP / INTERACTIVE POPOVER
         ============================================================ -->
    <Teleport to="body">
      <div
        v-if="isRailMode && railTooltip.visible && railTooltip.data"
        ref="floatingTooltipEl"
        :role="railTooltip.kind === 'group' ? 'menu' : 'tooltip'"
        :aria-label="railTooltip.kind === 'group' ? railTooltip.data.title : undefined"
        class="pro-nav-tooltip pro-nav-tooltip-floating"
        :class="[
          railTooltip.kind === 'group' ? 'pro-nav-group-tooltip pro-nav-tooltip--interactive' : 'pro-nav-single-tooltip pro-nav-tooltip--passive',
          main.is_dark ? 'pro-nav-tooltip--dark v-theme--dark' : 'pro-nav-tooltip--light v-theme--light',
          { 'is-positioned': railTooltip.positioned }
        ]"
        :style="{
          top: railTooltip.top + 'px',
          left: railTooltip.left + 'px',
          pointerEvents: railTooltip.kind === 'group' ? 'auto' : 'none'
        }"
        @mouseenter="onFloatingTooltipEnter"
        @mouseleave="onFloatingTooltipLeave"
      >
        <!-- Single Tooltip Card -->
        <div v-if="railTooltip.kind === 'single'" class="pro-single-tooltip-card">
          <div
            class="pro-single-tooltip-icon-box"
            :style="{
              backgroundColor: hexToRgba(railTooltip.data.color, main.is_dark ? 0.22 : 0.12),
              borderColor: hexToRgba(railTooltip.data.color, 0.35)
            }"
          >
            <v-icon size="16" :color="railTooltip.data.color">{{ railTooltip.data.icon }}</v-icon>
          </div>
          <div class="pro-tooltip-text-col">
            <span
              class="pro-tooltip-theme-title font-weight-bold"
              :style="{ color: getAccessibleThemeColor(railTooltip.data.color, main.is_dark) }"
            >
              {{ railTooltip.data.title }}
            </span>
            <span
              v-if="railTooltip.data.subtitle"
              class="pro-tooltip-parent-tag"
              :style="{ color: main.is_dark ? '#94A3B8' : '#64748B' }"
            >
              {{ railTooltip.data.subtitle }}
            </span>
          </div>
          <span
            v-if="railTooltip.data.isActive"
            class="pro-subnav-tooltip-badge"
            :style="{
              color: getAccessibleThemeColor(railTooltip.data.color, main.is_dark),
              backgroundColor: hexToRgba(railTooltip.data.color, main.is_dark ? 0.25 : 0.12),
              borderColor: hexToRgba(railTooltip.data.color, 0.35)
            }"
          >
            {{ t('active') }}
          </span>
        </div>

        <!-- Interactive Group Popover Card -->
        <div v-else class="pro-group-tooltip-card">
          <div class="pro-group-tooltip-header">
            <div
              class="pro-group-tooltip-header-icon-box"
              :style="{
                backgroundColor: hexToRgba(railTooltip.data.color, main.is_dark ? 0.22 : 0.12),
                borderColor: hexToRgba(railTooltip.data.color, 0.35)
              }"
            >
              <v-icon size="17" :color="railTooltip.data.color">{{ railTooltip.data.icon }}</v-icon>
            </div>
            <div class="pro-tooltip-text-col">
              <span
                class="pro-group-tooltip-title font-weight-bold"
                :style="{ color: getAccessibleThemeColor(railTooltip.data.color, main.is_dark) }"
              >
                {{ railTooltip.data.title }}
              </span>
              <span
                class="pro-group-tooltip-subtitle"
                :style="{ color: main.is_dark ? '#94A3B8' : '#64748B' }"
              >
                {{ railTooltip.data.children.length }} {{ railTooltip.data.children.length === 1 ? t('item') : t('items') }}
              </span>
            </div>
            <span
              class="pro-group-tooltip-badge"
              :style="{
                color: getAccessibleThemeColor(railTooltip.data.color, main.is_dark),
                backgroundColor: hexToRgba(railTooltip.data.color, main.is_dark ? 0.22 : 0.1),
                borderColor: hexToRgba(railTooltip.data.color, 0.3)
              }"
            >
              {{ railTooltip.data.children.length }}
            </span>
          </div>

          <div
            class="pro-group-tooltip-divider"
            :style="{ borderColor: main.is_dark ? 'rgba(255, 255, 255, 0.1)' : 'rgba(0, 0, 0, 0.08)' }"
          ></div>

          <div class="pro-group-tooltip-list">
            <div
              v-for="(child, cIdx) in railTooltip.data.children"
              :key="'floating-child-' + cIdx"
              class="pro-group-tooltip-item cursor-pointer"
              :class="{ 'is-active': isRouteActive(child[2]) }"
              role="menuitem"
              tabindex="0"
              :aria-current="isRouteActive(child[2]) ? 'page' : undefined"
              :style="{
                '--child-hover-bg': hexToRgba(getChildColor(child, railTooltip.data), main.is_dark ? 0.18 : 0.1),
                '--child-active-bg': hexToRgba(getChildColor(child, railTooltip.data), main.is_dark ? 0.25 : 0.15)
              }"
              @click.stop="handleTooltipChildClick(child[2])"
              @keydown.enter.prevent="handleTooltipChildClick(child[2])"
              @keydown.space.prevent="handleTooltipChildClick(child[2])"
            >
              <div
                class="pro-group-tooltip-child-icon"
                :style="{
                  backgroundColor: hexToRgba(getChildColor(child, railTooltip.data), main.is_dark ? 0.22 : 0.12),
                  borderColor: isRouteActive(child[2])
                    ? getChildColor(child, railTooltip.data)
                    : hexToRgba(getChildColor(child, railTooltip.data), 0.25)
                }"
              >
                <v-icon size="14" :color="getChildColor(child, railTooltip.data)">
                  {{ child[0] || 'mdi-circle-small' }}
                </v-icon>
              </div>

              <span
                class="pro-group-tooltip-child-title font-weight-medium"
                :style="{
                  color: isRouteActive(child[2])
                    ? getAccessibleThemeColor(getChildColor(child, railTooltip.data), main.is_dark)
                    : (main.is_dark ? '#E2E8F0' : '#1E293B')
                }"
              >
                {{ child[1] }}
              </span>

              <span
                v-if="isRouteActive(child[2])"
                class="pro-group-tooltip-active-dot"
                :style="{
                  backgroundColor: getAccessibleThemeColor(getChildColor(child, railTooltip.data), main.is_dark),
                  boxShadow: '0 0 8px ' + hexToRgba(getChildColor(child, railTooltip.data), 0.85)
                }"
              ></span>
              <v-icon
                v-else
                size="13"
                class="pro-group-tooltip-arrow opacity-40"
                :style="{ color: getAccessibleThemeColor(getChildColor(child, railTooltip.data), main.is_dark) }"
              >
                mdi-chevron-right
              </v-icon>
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </v-navigation-drawer>
</template>

<script>
import { markRaw } from 'vue';
import { useWebWorkerFn } from '@vueuse/core';
import { useDashboardWaiter } from '@/stores/DashboardWaiter';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useCompanySettings } from '@/stores/CompanySettings';
import { useOnlineUsers } from '@/stores/OnlineUsers';

// ============================================================================
// Pure, self-contained Web Worker functions (no external closures, no Proxies,
// no localDependencies so Vite production minification cannot break fn.toString())
// ============================================================================

function processLogoPixelsWorker(pixels, w, h) {
  if (!pixels || !w || !h || pixels.length < 4) {
    return { changed: false, pixels: null };
  }

  const corners = [
    0,
    (w - 1) * 4,
    (h - 1) * w * 4,
    ((h - 1) * w + (w - 1)) * 4,
  ];

  let whiteCount = 0;
  for (let c = 0; c < corners.length; c++) {
    const idx = corners[c];
    if (idx + 3 >= pixels.length) continue;
    const r = pixels[idx];
    const g = pixels[idx + 1];
    const b = pixels[idx + 2];
    const a = pixels[idx + 3];
    if (a > 200 && r > 235 && g > 235 && b > 235) {
      whiteCount++;
    }
  }

  if (whiteCount < 3) {
    return { changed: false, pixels: null };
  }

  for (let i = 0; i < pixels.length; i += 4) {
    const r = pixels[i];
    const g = pixels[i + 1];
    const b = pixels[i + 2];
    const minC = r < g ? (r < b ? r : b) : (g < b ? g : b);
    if (minC >= 248) {
      pixels[i + 3] = 0;
    } else if (minC >= 220) {
      const factor = (minC - 220) / 28;
      const nextAlpha = Math.round((1 - factor) * 255);
      if (nextAlpha < pixels[i + 3]) {
        pixels[i + 3] = nextAlpha;
      }
    }
  }

  return { changed: true, pixels };
}

function filterNavigationSectionsWorker(sections, rawQuery) {
  const q = (rawQuery || '').trim().toLowerCase();
  if (!Array.isArray(sections) || !q) {
    return { sections: Array.isArray(sections) ? sections : [], expandedIds: [] };
  }

  const expandedIds = [];
  const filtered = [];

  for (let s = 0; s < sections.length; s++) {
    const section = sections[s];
    const items = section && Array.isArray(section.items) ? section.items : [];
    const matchingItems = [];

    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      if (!item) continue;
      const itemMatches = String(item.title || '').toLowerCase().includes(q);
      if (Array.isArray(item.children)) {
        const matchingChildren = [];
        for (let c = 0; c < item.children.length; c++) {
          const child = item.children[c];
          if (child && String(child[1] || '').toLowerCase().includes(q)) {
            matchingChildren.push(child);
          }
        }
        if (matchingChildren.length > 0 || itemMatches) {
          const nextChildren = matchingChildren.length > 0 ? matchingChildren : item.children;
          matchingItems.push({
            id: item.id,
            icon: item.icon,
            title: item.title,
            color: item.color,
            url: item.url,
            perm: item.perm,
            children: nextChildren,
          });
          if (nextChildren.length > 0 && item.id) {
            expandedIds.push(item.id);
          }
        }
      } else if (itemMatches) {
        matchingItems.push(item);
      }
    }

    if (matchingItems.length > 0) {
      filtered.push({
        id: section.id,
        title: section.title,
        items: matchingItems,
      });
    }
  }

  return { sections: filtered, expandedIds };
}

function computeNavStyleCacheWorker(descriptors, isDark) {
  const normalizedIsDark = Boolean(isDark);

  const hexToRgba = (hex, alpha) => {
    if (!hex || typeof hex !== 'string') return `rgba(66, 165, 245, ${alpha})`;
    if (hex.startsWith('rgb')) return hex;
    let clean = hex.replace('#', '');
    if (clean.length === 3) clean = clean.split('').map((x) => x + x).join('');
    if (clean.length !== 6) return `rgba(66, 165, 245, ${alpha})`;
    const num = parseInt(clean, 16);
    const r = (num >> 16) & 255;
    const g = (num >> 8) & 255;
    const b = num & 255;
    return `rgba(${r}, ${g}, ${b}, ${alpha})`;
  };

  const darkMap = {
    '#4643a0': '#818CF8',
    '#372e7d': '#818CF8',
    '#6c66bb': '#9B98E8',
    '#6d4c41': '#D7CCC8',
    '#8d6e63': '#D7CCC8',
    '#4e342e': '#BCAAA4',
    '#00897b': '#2DD4BF',
    '#00695c': '#2DD4BF',
    '#26a69a': '#2DD4BF',
    '#a21ee5': '#C084FC',
    '#9742f5': '#C084FC',
    '#7c3aed': '#A78BFA',
    '#c015b4': '#E879F9',
    '#8e24aa': '#D8B4FE',
    '#7b1fa2': '#CE93D8',
    '#d81b60': '#F472B6',
    '#e65100': '#FB923C',
    '#f57c00': '#FB923C',
    '#00838f': '#22D3EE',
    '#006064': '#22D3EE',
    '#00acc1': '#22D3EE',
    '#0e7490': '#22D3EE',
    '#164e63': '#22D3EE',
    '#f9a825': '#FDE047',
    '#f57f17': '#FDE047',
    '#388e3c': '#4ADE80',
    '#2e7d32': '#4ADE80',
    '#546e7a': '#94A3B8',
    '#42a5f5': '#38BDF8',
    '#2196f3': '#60A5FA',
    '#1e88e5': '#60A5FA',
    '#1565c0': '#60A5FA',
    '#2563eb': '#60A5FA',
    '#1e40af': '#60A5FA',
    '#0288d1': '#38BDF8',
    '#3949ab': '#818CF8',
    '#5c6bc0': '#A5B4FC',
  };

  const lightMap = {
    '#4643a0': '#372e7d',
    '#6c66bb': '#372e7d',
    '#6d4c41': '#4E342E',
    '#8d6e63': '#4E342E',
    '#00897b': '#00695C',
    '#26a69a': '#00695C',
    '#a21ee5': '#7E22CE',
    '#9742f5': '#7E22CE',
    '#7c3aed': '#6D28D9',
    '#c015b4': '#9333EA',
    '#8e24aa': '#7E22CE',
    '#7b1fa2': '#6A1B9A',
    '#d81b60': '#BE185D',
    '#e65100': '#C2410C',
    '#f57c00': '#C2410C',
    '#00838f': '#0E7490',
    '#006064': '#0E7490',
    '#00acc1': '#0E7490',
    '#0e7490': '#164E63',
    '#164e63': '#164E63',
    '#f9a825': '#B45309',
    '#f57f17': '#B45309',
    '#388e3c': '#15803D',
    '#2e7d32': '#15803D',
    '#546e7a': '#334155',
    '#42a5f5': '#0284C7',
    '#2196f3': '#1D4ED8',
    '#1e88e5': '#1D4ED8',
    '#1565c0': '#1E40AF',
    '#2563eb': '#1D4ED8',
    '#0288d1': '#0369A1',
    '#3949ab': '#312E81',
    '#5c6bc0': '#4338CA',
  };

  const activeMap = normalizedIsDark ? darkMap : lightMap;
  const accessibleColors = {};
  const mapKeys = Object.keys(activeMap);
  for (let k = 0; k < mapKeys.length; k++) {
    const key = mapKeys[k];
    accessibleColors[key] = activeMap[key];
  }

  const getAccessible = (hexColor) => {
    if (!hexColor) return normalizedIsDark ? '#FFFFFF' : '#0F172A';
    const lower = String(hexColor).toLowerCase();
    if (accessibleColors[lower] === undefined) {
      accessibleColors[lower] = activeMap[lower] || hexColor;
    }
    return accessibleColors[lower];
  };

  getAccessible('#42A5F5');

  const itemStyles = {};
  const childStyles = {};
  const childBaseStyles = {};
  const iconBoxActiveStyles = {};
  const iconBoxInactiveStyles = {};
  const countPillStyles = {};
  const subIconBgStyles = {};
  const railSubActiveStyles = {};
  const railSubInactiveStyles = {};
  const subTitleActiveStyles = {};
  const routeToGroupMap = {};
  const pillAlpha = normalizedIsDark ? 0.2 : 0.14;

  const list = Array.isArray(descriptors) ? descriptors : [];
  for (let i = 0; i < list.length; i++) {
    const desc = list[i];
    if (!desc) continue;
    const c = desc.color || '#42A5F5';
    const accessibleItemColor = getAccessible(c);

    if (desc.id) {
      itemStyles[desc.id] = {
        '--accent-color': c,
        '--accent-bg-active': hexToRgba(c, 0.14),
        '--accent-bg-hover': hexToRgba(c, 0.08),
      };
      iconBoxActiveStyles[desc.id] = { backgroundColor: hexToRgba(c, 0.22) };
      iconBoxInactiveStyles[desc.id] = { backgroundColor: hexToRgba(c, 0.1) };
      countPillStyles[desc.id] = {
        color: accessibleItemColor,
        backgroundColor: hexToRgba(c, pillAlpha),
      };
    }

    if (Array.isArray(desc.children)) {
      for (let cIdx = 0; cIdx < desc.children.length; cIdx++) {
        const childPair = desc.children[cIdx];
        if (!childPair) continue;
        const childRoute = childPair[0] || '';
        const cc = childPair[1] || c;
        const ccLower = String(cc).toLowerCase();
        const accessibleChildColor = getAccessible(cc);

        const styleEntry = {
          '--child-color': cc,
          '--child-bg-active': hexToRgba(cc, 0.14),
          '--child-bg-hover': hexToRgba(cc, 0.07),
          '--subnav-idx': cIdx,
          '--subnav-delay-idx': cIdx < 6 ? cIdx : 6,
        };

        if (desc.id) {
          const childKey = `${desc.id}::${childRoute}::${cIdx}`;
          childStyles[childKey] = styleEntry;
          subIconBgStyles[childKey] = { backgroundColor: hexToRgba(cc, 0.12) };
          railSubActiveStyles[childKey] = {
            backgroundColor: hexToRgba(cc, 0.3),
            borderColor: cc,
          };
          railSubInactiveStyles[childKey] = {
            backgroundColor: hexToRgba(cc, 0.12),
            borderColor: hexToRgba(cc, 0.25),
          };
          subTitleActiveStyles[childKey] = { color: accessibleChildColor };
          if (childRoute && !routeToGroupMap[childRoute]) {
            routeToGroupMap[childRoute] = desc.id;
          }
        }

        if (!childBaseStyles[ccLower]) {
          childBaseStyles[ccLower] = {
            '--child-color': cc,
            '--child-bg-active': styleEntry['--child-bg-active'],
            '--child-bg-hover': styleEntry['--child-bg-hover'],
          };
        }
      }
    }
  }

  return {
    isDark: normalizedIsDark,
    itemStyles,
    childStyles,
    childBaseStyles,
    iconBoxActiveStyles,
    iconBoxInactiveStyles,
    countPillStyles,
    subIconBgStyles,
    railSubActiveStyles,
    railSubInactiveStyles,
    subTitleActiveStyles,
    accessibleColors,
    routeToGroupMap,
  };
}

const STATIC_SUBTITLE_INACTIVE_DARK = { color: '#CBD5E1' };
const STATIC_SUBTITLE_INACTIVE_LIGHT = { color: '#334155' };
let _syncColorMapFallback = { dark: null, light: null };

function resolveAccessibleColorFallback(hexColor, isDark) {
  const normalizedIsDark = Boolean(isDark);
  if (!hexColor) return normalizedIsDark ? '#FFFFFF' : '#0F172A';
  const key = normalizedIsDark ? 'dark' : 'light';
  if (!_syncColorMapFallback[key]) {
    _syncColorMapFallback[key] = computeNavStyleCacheWorker([], normalizedIsDark).accessibleColors;
  }
  const lower = String(hexColor).toLowerCase();
  return _syncColorMapFallback[key][lower] || hexColor;
}

function serializeSectionsPlain(sections) {
  if (!Array.isArray(sections)) return [];
  return sections.map((section) => ({
    id: section.id,
    title: section.title,
    items: Array.isArray(section.items)
      ? section.items.map((item) => {
          const copy = {
            id: item.id,
            icon: item.icon,
            title: item.title,
            color: item.color,
            url: item.url,
            perm: item.perm,
          };
          if (Array.isArray(item.children)) {
            copy.children = item.children.map((child) => [
              child[0],
              child[1],
              child[2],
              child[3],
              child[4],
            ]);
          }
          return copy;
        })
      : [],
  }));
}

function serializeStyleDescriptors(sections) {
  const descriptors = [];
  if (!Array.isArray(sections)) return descriptors;
  for (let s = 0; s < sections.length; s++) {
    const items = sections[s] && Array.isArray(sections[s].items) ? sections[s].items : [];
    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      if (!item) continue;
      const itemColor = item.color || '#42A5F5';
      const children = [];
      if (Array.isArray(item.children)) {
        for (let c = 0; c < item.children.length; c++) {
          const child = item.children[c];
          if (!child) continue;
          children.push([child[2] || '', child[4] || itemColor]);
        }
      }
      descriptors.push({
        id: item.id || '',
        color: itemColor,
        children,
      });
    }
  }
  return descriptors;
}

export default {
  name: 'NavigationDrawer',
  setup() {
    const {
      workerFn: runLogoWorker,
      workerStatus: logoWorkerStatus,
      workerTerminate: terminateLogoWorker,
    } = useWebWorkerFn(processLogoPixelsWorker);

    const {
      workerFn: runFilterWorker,
      workerStatus: filterWorkerStatus,
      workerTerminate: terminateFilterWorker,
    } = useWebWorkerFn(filterNavigationSectionsWorker);

    const {
      workerFn: runStyleWorker,
      workerStatus: styleWorkerStatus,
      workerTerminate: terminateStyleWorker,
    } = useWebWorkerFn(computeNavStyleCacheWorker);

    return {
      runLogoWorker,
      logoWorkerStatus,
      terminateLogoWorker,
      runFilterWorker,
      filterWorkerStatus,
      terminateFilterWorker,
      runStyleWorker,
      styleWorkerStatus,
      terminateStyleWorker,
    };
  },
  data() {
    return {
      persistedExpandedGroups: [],
      filterQuery: '',
      workerFilteredSections: null,
      navStyleCache: null,
      isRailSettled: false,
      adaptiveLogoUrl: null,
      avatarLoadFailed: false,
      railTooltip: {
        visible: false,
        positioned: false,
        key: null,
        kind: 'single',
        top: 0,
        left: 0,
        data: null,
      },
    };
  },
  computed: {
    dashboard_waiter() { return useDashboardWaiter(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    online() { return useOnlineUsers(); },
    lang() { return this.main.lang?.code || 'en'; },

    isMobileViewport() {
      const w = this.$vuetify?.display?.width;
      if (typeof w === 'number' && w > 0) return w < 960;
      return typeof window !== 'undefined' ? window.innerWidth < 960 : false;
    },

    isRailMode() {
      return !this.isMobileViewport && !!this.main.sidebar_mini;
    },

    userName() {
      return this.auth.user?.name || this.auth.user?.username || this.t('user');
    },

    userRole() {
      if (this.auth.isAdmin) return this.t('administrator');
      const role = this.auth.user?.role;
      if (role && typeof role === 'object' && role.name) return role.name;
      if (typeof role === 'string' && role.trim()) return role;
      return this.t('staff');
    },

    userInitials() {
      const name = this.userName;
      if (!name) return 'U';
      const parts = name.split(' ').filter(Boolean);
      if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
      }
      return name.slice(0, 2).toUpperCase();
    },

    isServerConnected() {
      if (this.online && typeof this.online.isConnected !== 'undefined') {
        return !!this.online.isConnected;
      }
      return typeof window !== 'undefined' && !!window.Echo;
    },

    displayAvatarUrl() {
      return this.adaptiveLogoUrl || this.systemAvatarUrl;
    },

    systemAvatarUrl() {
      if (this.avatarLoadFailed) {
        return '/images/jupiter-logo.png';
      }
      const cs = useCompanySettings();
      if (cs.settings?.logo_invoice_body_url) return cs.settings.logo_invoice_body_url;
      if (cs.settings?.logo_url) return cs.settings.logo_url;
      return '/images/jupiter-logo.png';
    },

    rawSections() {
      const t = this.t;

      return [
        {
          id: 'analytics',
          title: t('core_analytics'),
          items: [
            {
              id: 'home',
              icon: 'mdi-home-variant-outline',
              title: t('home'),
              color: '#1E88E5',
              url: 'index'
            },
            {
              id: 'main_dashboard',
              icon: 'mdi-chart-box-outline',
              title: t('main_dashboard'),
              color: '#1565C0',
              url: 'main_dashboard'
            },
            {
              id: 'kpi_dashboard',
              icon: 'mdi-view-dashboard-variant-outline',
              title: t('kpi_dashboard'),
              color: '#7B1FA2',
              url: 'kpi_dashboard',
              perm: 'dashboard.view',
              explicitPerm: true
            },
            {
              id: 'jupiter_dashboard',
              icon: 'mdi-orbit-variant',
              title: t('jupiter_dashboard'),
              color: '#0288D1',
              url: 'jupiter_dashboard'
            },
            {
              id: 'user_statistics',
              icon: 'mdi-chart-timeline-variant-shimmer',
              title: t('user_statistics'),
              color: '#3949AB',
              url: 'user_statistics',
              perm: 'user_statistics.view'
            },
          ]
        },
        {
          id: 'operations',
          title: t('operations_logistics'),
          items: [
            {
              id: 'warehouses',
              icon: 'mdi-warehouse',
              title: t('warehouses'),
              color: '#a21ee5',
              children: [
                ['mdi-factory', t('warehouses_company'), 'warehouses_company', 'warehouses.view', '#a21ee5'],
                ['mdi-account-tie-outline', t('warehouses_client'), 'warehouses_client', 'warehouses.view', '#9742f5'],
                ['mdi-package-variant-closed', t('warehouses_packaging'), 'warehouses_packaging', 'warehouses.view', '#7C3AED'],
                ['mdi-chart-timeline-variant-shimmer', t('warehouses_wap_analytics'), 'warehouses_wap_analytics', 'warehouses.view', '#c015b4'],
                ['mdi-receipt-text-outline', t('storage_invoices'), 'storage_invoices', 'warehouses.storage_invoices', '#c015b4'],
              ]
            },
            {
              id: 'inventory',
              icon: 'mdi-clipboard-text-clock-outline',
              title: t('inventory'),
              color: '#6D4C41',
              perm: 'inventory.view',
              children: [
                ['mdi-view-list-outline', t('list_inventory'), 'list_inventory', null, '#6D4C41'],
                ['mdi-sticker-plus-outline', t('add_inventory'), 'add_inventory', null, '#8D6E63'],
              ]
            },
            {
              id: 'charges',
              icon: 'mdi-truck-cargo-container',
              title: t('charges'),
              color: '#42A5F5',
              perm: 'charges.view',
              children: [
                ['mdi-view-list-outline', t('list_charge'), 'list_charge', null, '#42A5F5'],
                ['mdi-plus-circle-outline', t('add_charge'), 'add_charge', 'charges.create', '#42A5F5'],
              ]
            },
            {
              id: 'production',
              icon: 'mdi-factory',
              title: t('production'),
              color: '#00897B',
              children: [
                ['mdi-format-list-bulleted', t('production_list'), 'production_list', 'production.view', '#00897B'],
                ['mdi-link-variant', t('charge_production_management'), 'charge_production_management', 'production.charge_management', '#26A69A'],
                ['mdi-chart-box-outline', t('production_packaging_statistics'), 'production_packaging_statistics', 'production.view', '#00695C'],
              ]
            },
            {
              id: 'shippings',
              icon: 'mdi-package-variant-closed',
              title: t('shippings'),
              color: '#4643a0',
              perm: 'shippings.view',
              children: [
                ['mdi-view-list-outline', t('list_shipping'), 'list_shipping', null, '#4643a0'],
                ['mdi-plus-circle-outline', t('add_shipping'), 'add_shipping', 'shippings.create', '#4643a0'],
              ]
            },
            {
              id: 'transfers',
              icon: 'mdi-swap-horizontal',
              title: t('warehouse_transfers'),
              color: '#F9A825',
              perm: 'warehouse_transfers.view',
              children: [
                ['mdi-view-list-outline', t('list_warehouse_transfer'), 'list_warehouse_transfer', null, '#F9A825'],
              ]
            },
            {
              id: 'spare_parts',
              icon: 'mdi-tools',
              title: t('spare_parts_management'),
              color: '#2563EB',
              url: 'spare_parts_management',
              perm: 'spare_parts.view'
            },
            {
              id: 'quality_control',
              icon: 'mdi-clipboard-check-outline',
              title: t('quality_control'),
              color: '#0E7490',
              perm: 'quality_control.view',
              children: [
                ['mdi-view-list-outline', t('quality_control_list'), 'quality_control', null, '#0E7490'],
              ],
            },
          ]
        },
        {
          id: 'workforce',
          title: t('human_resources'),
          items: [
            {
              id: 'workforce_group',
              icon: 'mdi-account-hard-hat',
              title: t('workforce'),
              color: '#1565C0',
              children: [
                ['mdi-account-multiple', t('workforce_management'), 'workforce_management', 'workforce.view', '#1565C0'],
                ['mdi-account-tie', t('corporal_management'), 'corporal_management', 'workforce.corporals', '#1E88E5'],
                ['mdi-account-group', t('team_management'), 'team_management', 'workforce.teams', '#2196F3'],
                ['mdi-sitemap-outline', t('section_management'), 'section_management', 'workforce.sections', '#42A5F5'],
                ['mdi-calendar-month', t('fortnight_management'), 'fortnight_management', 'workforce.fortnight', '#1565C0'],
                ['mdi-account-clock-outline', t('workforce_absence_movement_title'), 'workforce_absence_movement', 'workforce.absence', '#3949AB'],
                ['mdi-chart-bar', t('workforce_statistics'), 'workforce_statistics', 'workforce.statistics', '#5C6BC0'],
              ]
            }
          ]
        },
        {
          id: 'finance',
          title: t('billing_finance'),
          items: [
            {
              id: 'supplier_invoices',
              icon: 'mdi-file-document-check',
              title: t('supplier_invoices'),
              color: '#E65100',
              children: [
                ['mdi-file-document-multiple', t('list_supplier_invoice'), 'list_supplier_invoice', 'supplier_invoices.view', '#E65100'],
                ['mdi-bank-transfer-out', t('supplier_payment_orders'), 'supplier_payment_orders', 'supplier_invoices.view', '#F57C00'],
                ['mdi-cash-register', t('supplier_settlement'), 'supplier_settlement', 'supplier_invoices.settlement', '#F57C00'],
              ]
            },
            {
              id: 'client_invoices',
              icon: 'mdi-account-cash',
              title: t('client_invoics'),
              color: '#00838F',
              children: [
                ['mdi-file-document-multiple', t('list_client_invoice'), 'list_client_invoice', 'client_invoices.view', '#00838F'],
                ['mdi-cash-register', t('client_settlement'), 'client_settlement', 'client_invoices.settlement', '#00ACC1'],
              ]
            },
            {
              id: 'order_transfers',
              icon: 'mdi-bank-transfer',
              title: t('order_transfers'),
              color: '#00897B',
              url: 'order_transfers_page',
              perm: 'order_transfers.view'
            },
            {
              id: 'accounting_fec',
              icon: 'mdi-book-open-page-variant-outline',
              title: t('accounting_fec'),
              color: '#7B1FA2',
              url: 'accounting_fec',
              perm: 'accounting.fec.view'
            }
          ]
        },
        {
          id: 'system',
          title: t('system_administration'),
          items: [
            {
              id: 'parameters',
              icon: 'mdi-cog-outline',
              title: t('parameters'),
              color: '#546E7A',
              children: [
                ['mdi-warehouse', t('warehouse_management'), 'warehouse_management', 'settings.warehouses', '#a21ee5'],
                ['mdi-fish', t('fish_management'), 'fish_management', 'settings.fish', '#00838F'],
                ['mdi-shape-outline', t('charge_management'), 'charge_management', 'settings.charges', '#42A5F5'],
                ['mdi-tag-multiple-outline', t('shipping_management'), 'shipping_management', 'settings.shippings', '#4643a0'],
                ['mdi-factory', t('production_management'), 'production_management', 'settings.production', '#00897B'],
                ['mdi-clipboard-check-multiple-outline', t('quality_management'), 'quality_management', 'settings.quality', '#0E7490'],
                ['mdi-clipboard-text-clock-outline', t('detail_inventory_category_management'), 'detail_inventory_category_management', 'settings.inventory_categories', '#6D4C41'],
                ['mdi-swap-horizontal', t('warehouse_transfer_category_management'), 'warehouse_transfer_category_management', 'settings.transfer_categories', '#F9A825'],
                ['mdi-leaf', t('guano_management'), 'guano_management', 'settings.guano', '#388E3C'],
                ['mdi-package-variant-closed', t('package_management'), 'package_management', 'settings.packages', '#546E7A'],
                ['mdi-bank', t('bank_name_management'), 'bank_name_management', 'settings.banks', '#1E88E5'],
                ['mdi-domain', t('company_settings'), 'company_settings', 'settings.company', '#3949AB'],
                ['mdi-calendar-clock', t('fortnight_settings'), 'fortnight_settings', 'settings.fortnight', '#1565C0'],
                ['mdi-chart-areaspline', t('chart_management'), 'chart_management', 'settings.charts', '#8E24AA'],
                ['mdi-cash-lock-open', t('static_charge_management'), 'static_charge_management', 'settings.static_charges', '#42A5F5'],
                ['mdi-calculator-variant-outline', t('cost_configuration_management'), 'cost_configuration_management', 'settings.cost_configuration', '#D81B60'],
                ['mdi-account-tie', t('client_management'), 'client_management', 'settings.clients', '#00838F'],
                ['mdi-truck-delivery', t('supplier_management'), 'supplier_management', 'settings.suppliers', '#E65100'],
              ]
            },
            {
              id: 'admin_users',
              icon: 'mdi-shield-account',
              title: t('user_management'),
              color: '#5C6BC0',
              url: 'admin_users',
              perm: 'users.manage'
            },
            {
              id: 'audit_logs',
              icon: 'mdi-shield-search',
              title: t('audit_log_center'),
              color: '#7B1FA2',
              url: 'audit_logs',
              explicitPerms: ['users.manage', 'ai.mutations.view_audit', 'accounting.fec.view', 'ai_prompt.view']
            }
          ]
        }
      ];
    },

    visibleSections() {
      const auth = this.auth;
      return this.rawSections
        .map(section => {
          const filteredItems = section.items
            .map(item => {
              if (Array.isArray(item.explicitPerms) && item.explicitPerms.length > 0) {
                if (!item.explicitPerms.some((p) => auth.hasExplicitPermission(p))) return null;
              } else if (item.perm) {
                if (item.explicitPerm) {
                  if (!auth.hasExplicitPermission(item.perm)) return null;
                } else {
                  if (item.perm === 'users.manage' && !auth.isAdmin) return null;
                  if (!auth.hasPermission(item.perm)) return null;
                }
              }

              if (item.children) {
                const filteredChildren = item.children.filter(child => {
                  const childPerm = child[3];
                  if (!childPerm) return true;
                  return auth.hasPermission(childPerm);
                });
                if (filteredChildren.length === 0) return null;
                return { ...item, children: filteredChildren };
              }

              return item;
            })
            .filter(Boolean);

          if (filteredItems.length === 0) return null;
          return { ...section, items: filteredItems };
        })
        .filter(Boolean);
    },

    styleSyncDeps() {
      return {
        sections: this.visibleSections,
        isDark: Boolean(this.main?.is_dark),
      };
    },

    filteredSections() {
      const q = (this.filterQuery || '').trim();
      if (!q) return this.visibleSections;
      if (this.workerFilteredSections !== null) {
        return this.workerFilteredSections;
      }
      return this.visibleSections;
    }
  },
  watch: {
    '$route.fullPath'() {
      this.hideRailTooltip(true);
      this.$nextTick(() => {
        if (!this._isDestroyed) {
          this.findAndOpenActiveGroup();
        }
      });
    },
    '$route.name': {
      immediate: true,
      handler() {
        this.$nextTick(() => {
          if (!this._isDestroyed) {
            this.findAndOpenActiveGroup();
          }
        });
      }
    },
    isRailMode(val) {
      if (!val) {
        this.hideRailTooltip(true);
      }
      this.syncRailSettledState(val);
    },
    'main.sidebar_mini'(val) {
      if (!val) {
        this.cancelOutsideClose();
      }
    },
    isMobileViewport(isMobile, wasMobile) {
      this.hideRailTooltip(true);
      if (isMobile && !wasMobile && !this.main.sidebar_mini) {
        this.main.setSidebarMini(true);
      }
    },
    visibleSections() {
      const q = (this.filterQuery || '').trim();
      if (q.length > 0) {
        this.scheduleFilterWorker(q);
      } else {
        this.workerFilteredSections = null;
      }
    },
    styleSyncDeps: {
      immediate: true,
      handler(next) {
        this.scheduleStyleWorker(next.sections, next.isDark);
      }
    },
    filterQuery(newVal, oldVal) {
      const q = (newVal || '').trim();
      if (!q) {
        this._filterJobSeq = (this._filterJobSeq || 0) + 1;
        if (this.filterWorkerStatus === 'RUNNING') {
          this.terminateFilterWorker('PENDING');
        }
        this.workerFilteredSections = null;
        return;
      }
      if (q === (oldVal || '').trim() && this.workerFilteredSections !== null) {
        return;
      }
      this.scheduleFilterWorker(q);
    },
    systemAvatarUrl: {
      immediate: true,
      handler(newVal) {
        this.processLogoForTheme(newVal);
      }
    }
  },
  mounted() {
    this._isDestroyed = false;
    this._outsidePointerDown = null;
    this.isRailSettled = this.isRailMode;
    window.addEventListener('keydown', this.handleKeyDown);
    window.addEventListener('resize', this.onViewportResize, { passive: true });
    window.addEventListener('blur', this.onWindowBlur);
    document.addEventListener('pointerdown', this.onDocumentPointerDown, { capture: true, passive: true });
    document.addEventListener('click', this.handleOutsideClick, { capture: true, passive: true });
  },
  beforeUnmount() {
    this._isDestroyed = true;
    this._logoJobSeq = (this._logoJobSeq || 0) + 1;
    this._filterJobSeq = (this._filterJobSeq || 0) + 1;
    this._styleJobSeq = (this._styleJobSeq || 0) + 1;
    this.clearRailSettleSync();
    this.terminateLogoWorker('PENDING');
    this.terminateFilterWorker('PENDING');
    this.terminateStyleWorker('PENDING');
    window.removeEventListener('keydown', this.handleKeyDown);
    window.removeEventListener('resize', this.onViewportResize);
    window.removeEventListener('blur', this.onWindowBlur);
    document.removeEventListener('pointerdown', this.onDocumentPointerDown, { capture: true });
    document.removeEventListener('click', this.handleOutsideClick, { capture: true });
    this.hideRailTooltip(true);
    this.cancelOutsideClose();
    if (this._searchFocusTimer) {
      clearTimeout(this._searchFocusTimer);
      this._searchFocusTimer = null;
    }
  },
  methods: {
    getDrawerElement() {
      const rootEl = this.$refs.drawerRoot?.$el;
      if (rootEl instanceof Element && rootEl.classList?.contains('pro-nav-drawer')) {
        return rootEl;
      }
      if (rootEl?.parentElement) {
        const scopedEl = rootEl.parentElement.querySelector('.pro-nav-drawer');
        if (scopedEl) return scopedEl;
      }
      return typeof document !== 'undefined' ? document.querySelector('.pro-nav-drawer') : null;
    },

    clearRailSettleSync() {
      if (this._railSettleTimer) {
        clearTimeout(this._railSettleTimer);
        this._railSettleTimer = null;
      }
      if (this._railSettleListener && this._railSettleEl) {
        this._railSettleEl.removeEventListener('transitionend', this._railSettleListener);
      }
      this._railSettleListener = null;
      this._railSettleEl = null;
    },

    syncRailSettledState(isRail) {
      this.clearRailSettleSync();
      if (!isRail || this._isDestroyed) {
        this.isRailSettled = false;
        return;
      }

      this.isRailSettled = false;
      this.$nextTick(() => {
        if (this._isDestroyed || !this.isRailMode) return;
        const navEl = this.getDrawerElement();
        if (!navEl) {
          this.isRailSettled = true;
          return;
        }

        const finishSettle = () => {
          this.clearRailSettleSync();
          if (!this._isDestroyed && this.isRailMode) {
            this.isRailSettled = true;
          }
        };

        const computed = typeof window !== 'undefined' ? window.getComputedStyle?.(navEl) : null;
        const rawDuration = computed?.transitionDuration || '';
        const hasZeroDuration = rawDuration === '0s' || rawDuration === '0ms';
        const currentWidth = navEl.getBoundingClientRect?.().width || 0;
        if (hasZeroDuration || (currentWidth > 0 && Math.abs(currentWidth - 70) < 0.75)) {
          finishSettle();
          return;
        }

        const onTransitionEnd = (event) => {
          if (event.target !== navEl || event.propertyName !== 'width') return;
          finishSettle();
        };

        this._railSettleEl = navEl;
        this._railSettleListener = onTransitionEnd;
        navEl.addEventListener('transitionend', onTransitionEnd);
        this._railSettleTimer = setTimeout(finishSettle, 360);
      });
    },
    onDrawerModelUpdate(val) {
      if (this.isMobileViewport) {
        this.main.setSidebarMini(!val);
      }
    },

    onDocumentPointerDown(event) {
      this._outsidePointerDown = {
        x: typeof event.clientX === 'number' ? event.clientX : 0,
        y: typeof event.clientY === 'number' ? event.clientY : 0,
      };
    },

    cancelOutsideClose() {
      if (this._outsideCloseTimer) {
        clearTimeout(this._outsideCloseTimer);
        this._outsideCloseTimer = null;
      }
      if (this._outsideCloseRaf) {
        cancelAnimationFrame(this._outsideCloseRaf);
        this._outsideCloseRaf = null;
      }
    },

    isEventInsideDrawerOrOverlay(event) {
      const target = event?.target;
      const path = typeof event?.composedPath === 'function' ? event.composedPath() : [];
      const selector = '.pro-nav-drawer, .pro-nav-tooltip-floating, .systembar-nav-toggle-btn, .v-overlay__content, .v-overlay__scrim';

      if (target instanceof Element && target.closest(selector)) {
        return true;
      }
      for (const node of path) {
        if (node instanceof Element) {
          if (node.matches(selector)) return true;
        }
      }
      return false;
    },

    handleOutsideClick(event) {
      if (this._isDestroyed || this.main.sidebar_mini || this.isMobileViewport) {
        this._outsidePointerDown = null;
        return;
      }

      const down = this._outsidePointerDown;
      this._outsidePointerDown = null;
      if (down && typeof event.clientX === 'number' && typeof event.clientY === 'number') {
        const dx = Math.abs(event.clientX - down.x);
        const dy = Math.abs(event.clientY - down.y);
        if (dx > 6 || dy > 6) return;
      }

      const sel = typeof window !== 'undefined' ? window.getSelection?.() : null;
      if (sel && sel.toString && sel.toString().length > 0) return;

      if (this.isEventInsideDrawerOrOverlay(event)) return;

      this.cancelOutsideClose();
      this._outsideCloseTimer = setTimeout(() => {
        this._outsideCloseTimer = null;
        if (this._isDestroyed || this.main.sidebar_mini || this.isMobileViewport) return;
        this._outsideCloseRaf = requestAnimationFrame(() => {
          this._outsideCloseRaf = null;
          if (this._isDestroyed || this.main.sidebar_mini || this.isMobileViewport) return;
          this.main.setSidebarMini(true);
        });
      }, 0);
    },

    handleDrawerClick(event) {
      this.cancelOutsideClose();
      if (!this.isRailMode) return;
      if (event?.target instanceof Element && event.target.closest('.pro-nav-scroll-area')) {
        const scrollArea = event.target.closest('.pro-nav-scroll-area');
        if (scrollArea && event.clientX > scrollArea.getBoundingClientRect().left + scrollArea.clientWidth) {
          return;
        }
      }
      this.hideRailTooltip(true);
      this.main.setSidebarMini(false);
    },

    handleKeyDown(e) {
      if (e.key !== 'Escape') return;
      if (this.railTooltip.visible) {
        this.hideRailTooltip(true);
      }
      if (this.main.sidebar_mini) return;
      if (document.querySelector('.v-overlay--active')) return;

      const searchEl = this.$refs.searchInput?.$el?.querySelector?.('input');
      const isSearchFocused = !!(searchEl && document.activeElement === searchEl);
      if (isSearchFocused && this.filterQuery) {
        this.filterQuery = '';
        return;
      }

      const activeEl = document.activeElement;
      const focusInDrawerOrToggle = !!activeEl?.closest?.(
        '.pro-nav-drawer, .pro-nav-tooltip, .systembar-nav-toggle-btn'
      );

      if (this.isMobileViewport || focusInDrawerOrToggle || isSearchFocused) {
        this.main.setSidebarMini(true);
      }
    },

    onViewportResize() {
      this.hideRailTooltip(true);
    },

    onWindowBlur() {
      this.hideRailTooltip(true);
    },

    onNavScroll() {
      if (this.railTooltip.visible || this._tooltipOpenTimer) {
        this.hideRailTooltip(true);
      }
    },

    t(key) {
      const fallbacks = {
        core_analytics: this.lang === 'es' ? 'Analítica e IA' : this.lang === 'fr' ? 'Analytique et IA' : 'Analytics & AI',
        operations_logistics: this.lang === 'es' ? 'Operaciones y Logística' : this.lang === 'fr' ? 'Opérations et Logistique' : 'Operations & Logistics',
        human_resources: this.lang === 'es' ? 'Recursos Humanos' : this.lang === 'fr' ? 'Ressources Humaines' : 'Human Resources',
        billing_finance: this.lang === 'es' ? 'Facturación y Finanzas' : this.lang === 'fr' ? 'Facturation et Finances' : 'Billing & Finance',
        system_administration: this.lang === 'es' ? 'Sistema y Ajustes' : this.lang === 'fr' ? 'Système et Paramètres' : 'System & Settings',
        filter_menu: this.lang === 'es' ? 'Filtrar navegación...' : this.lang === 'fr' ? 'Filtrer la navigation...' : 'Filter navigation...',
        expand_sidebar: this.lang === 'es' ? 'Expandir barra lateral' : this.lang === 'fr' ? 'Agrandir la barre latérale' : 'Expand sidebar',
        collapse_sidebar: this.lang === 'es' ? 'Plegar barra lateral' : this.lang === 'fr' ? 'Réduire la barre latérale' : 'Collapse sidebar',
        home: this.lang === 'es' ? 'Inicio' : this.lang === 'fr' ? 'Accueil' : 'Home',
        my_profile: this.lang === 'es' ? 'Mi Perfil' : this.lang === 'fr' ? 'Mon Profil' : 'My Profile',
        logout: this.lang === 'es' ? 'Cerrar sesión' : this.lang === 'fr' ? 'Déconnexion' : 'Logout',
        administrator: this.lang === 'es' ? 'Administrador' : this.lang === 'fr' ? 'Administrateur' : 'Administrator',
        server_connected: this.lang === 'es' ? 'Servidor Conectado' : this.lang === 'fr' ? 'Serveur Connecté' : 'Server Connected',
        connection_cut: this.lang === 'es' ? 'Conexión Cortada' : this.lang === 'fr' ? 'Connexion Coupée' : 'Connection Cut',
        active: this.lang === 'es' ? 'Activo' : this.lang === 'fr' ? 'Actif' : 'Active',
        search: this.lang === 'es' ? 'Buscar' : this.lang === 'fr' ? 'Rechercher' : 'Search',
        item: this.lang === 'es' ? 'Elemento' : this.lang === 'fr' ? 'Élément' : 'Item',
        items: this.lang === 'es' ? 'elementos' : this.lang === 'fr' ? 'éléments' : 'items',
        cloud: this.lang === 'es' ? 'Nube' : this.lang === 'fr' ? 'Nuage' : 'Cloud',
        staff: this.lang === 'es' ? 'Personal' : this.lang === 'fr' ? 'Personnel' : 'Staff',
        user: this.lang === 'es' ? 'Usuario' : this.lang === 'fr' ? 'Utilisateur' : 'User',
        accounting_fec: this.lang === 'es' ? 'FEC y Contabilidad' : this.lang === 'fr' ? 'FEC & Comptabilité' : 'FEC & Accounting',
        audit_log_center: this.lang === 'es' ? 'Centro de Auditoría' : this.lang === 'fr' ? 'Centre d\'Audit' : 'Audit Log Center',
        quality_control: this.lang === 'es' ? 'Control de Calidad' : this.lang === 'fr' ? 'Contrôle Qualité' : 'Quality Control',
        quality_control_list: this.lang === 'es' ? 'Lista de Control de Calidad' : this.lang === 'fr' ? 'Liste Contrôle Qualité' : 'Quality Control List',
        quality_management: this.lang === 'es' ? 'Gestión de Calidad' : this.lang === 'fr' ? 'Gestion de la Qualité' : 'Quality Management',
        production_packaging_statistics: this.lang === 'es' ? 'Estadísticas de embalaje' : this.lang === 'fr' ? 'Statistiques d\'emballage' : 'Packaging Statistics',
      };

      if (this.$te && this.$te(key)) {
        const val = this.$t(key);
        if (val && val !== key) return val;
      }
      return fallbacks[key] || this.$t(key);
    },

    toggleSidebar() {
      this.cancelOutsideClose();
      this.hideRailTooltip(true);
      this.main.toggleSidebar();
    },

    handleBrandClick() {
      this.cancelOutsideClose();
      if (this.isRailMode) {
        this.hideRailTooltip(true);
        this.main.setSidebarMini(false);
      } else {
        this.navigateTo('index');
      }
    },

    openSearchFromRail() {
      this.cancelOutsideClose();
      this.hideRailTooltip(true);
      this.main.setSidebarMini(false);
      if (this._searchFocusTimer) {
        clearTimeout(this._searchFocusTimer);
        this._searchFocusTimer = null;
      }
      this.$nextTick(() => {
        if (this._isDestroyed) return;
        this._searchFocusTimer = setTimeout(() => {
          this._searchFocusTimer = null;
          if (this._isDestroyed || this.main.sidebar_mini) return;
          const input = this.$refs.searchInput?.$el?.querySelector?.('input')
            || this.$refs.drawerRoot?.$el?.querySelector?.('.pro-search-text-field input')
            || (typeof this.$el?.querySelector === 'function' ? this.$el.querySelector('.pro-search-text-field input') : null);
          if (input) input.focus({ preventScroll: true });
        }, 95);
      });
    },

    handleProfileClick() {
      this.cancelOutsideClose();
      if (this.isRailMode) {
        this.hideRailTooltip(true);
        this.main.setSidebarMini(false);
      } else {
        this.navigateTo('profile_settings');
      }
    },

    handleFooterProfileSettingsClick() {
      this.cancelOutsideClose();
      if (this.isRailMode) {
        this.hideRailTooltip(true);
        this.main.setSidebarMini(false);
        return;
      }
      this.navigateTo('profile_settings');
    },

    handleLogoutClick() {
      this.cancelOutsideClose();
      if (this.isRailMode) {
        this.hideRailTooltip(true);
        this.main.setSidebarMini(false);
        return;
      }
      this.logout();
    },

    handleLeafNavClick(item) {
      this.cancelOutsideClose();
      this.hideRailTooltip(true);
      if (item && item.url) {
        this.navigateTo(item.url);
      }
    },

    handleRailSubItemClick(url) {
      this.cancelOutsideClose();
      this.hideRailTooltip(true);
      if (url) {
        this.navigateTo(url);
      }
    },

    handleTooltipChildClick(url) {
      this.cancelOutsideClose();
      this.hideRailTooltip(true);
      if (url) {
        this.navigateTo(url);
      }
    },

    handleGroupClick(groupId) {
      this.cancelOutsideClose();
      if (this.isRailMode) {
        this.hideRailTooltip(true);
        this.main.setSidebarMini(false);
        if (!this.persistedExpandedGroups.includes(groupId)) {
          this.persistedExpandedGroups.push(groupId);
        }
        return;
      }
      this.toggleGroup(groupId);
    },

    clearTooltipTimers() {
      if (this._tooltipOpenTimer) {
        clearTimeout(this._tooltipOpenTimer);
        this._tooltipOpenTimer = null;
      }
      if (this._tooltipCloseTimer) {
        clearTimeout(this._tooltipCloseTimer);
        this._tooltipCloseTimer = null;
      }
      if (this._tooltipRaf) {
        cancelAnimationFrame(this._tooltipRaf);
        this._tooltipRaf = null;
      }
    },

    cancelTooltipClose() {
      if (this._tooltipCloseTimer) {
        clearTimeout(this._tooltipCloseTimer);
        this._tooltipCloseTimer = null;
      }
    },

    scheduleTooltipClose(delay = 120) {
      if (this._tooltipOpenTimer) {
        clearTimeout(this._tooltipOpenTimer);
        this._tooltipOpenTimer = null;
      }
      if (this._tooltipCloseTimer) {
        clearTimeout(this._tooltipCloseTimer);
      }
      this._tooltipCloseTimer = setTimeout(() => {
        this._tooltipCloseTimer = null;
        if (this._isDestroyed) return;
        this.hideRailTooltip(true);
      }, delay);
    },

    hideRailTooltip(immediate = false) {
      if (immediate) {
        this.clearTooltipTimers();
        this._tooltipAnchorEl = null;
        if (this.railTooltip.visible || this.railTooltip.positioned || this.railTooltip.data) {
          this.railTooltip = {
            visible: false,
            positioned: false,
            key: null,
            kind: 'single',
            top: 0,
            left: 0,
            data: null,
          };
        }
        return;
      }
      this.scheduleTooltipClose(90);
    },

    showRailTooltip(anchorEl, kind, data) {
      if (this._isDestroyed || !this.isRailMode || !anchorEl || !data) return;
      this.cancelTooltipClose();
      if (this._tooltipOpenTimer) {
        clearTimeout(this._tooltipOpenTimer);
        this._tooltipOpenTimer = null;
      }

      if (this.railTooltip.visible && this.railTooltip.key === data.key) {
        this._tooltipAnchorEl = anchorEl;
        this.railTooltip.data = data;
        this.$nextTick(() => {
          if (!this._isDestroyed) this.positionFloatingTooltip();
        });
        return;
      }

      const delay = this.railTooltip.visible ? 16 : 55;
      this._tooltipOpenTimer = setTimeout(() => {
        this._tooltipOpenTimer = null;
        if (this._isDestroyed || !this.isRailMode || !anchorEl.isConnected) return;
        this._tooltipAnchorEl = anchorEl;
        this.railTooltip = {
          visible: true,
          positioned: false,
          key: data.key,
          kind,
          top: 0,
          left: 0,
          data,
        };
        this.$nextTick(() => {
          if (!this._isDestroyed) this.positionFloatingTooltip();
        });
      }, delay);
    },

    positionFloatingTooltip() {
      if (this._isDestroyed || !this.isRailMode || !this.railTooltip.visible) return;
      const tipEl = this.$refs.floatingTooltipEl;
      const anchorEl = this._tooltipAnchorEl;
      if (!tipEl || !anchorEl || !anchorEl.isConnected) {
        this.hideRailTooltip(true);
        return;
      }

      const anchorRect = anchorEl.getBoundingClientRect();
      const tipRect = tipEl.getBoundingClientRect();
      const margin = 12;
      const maxLeft = Math.max(margin, window.innerWidth - tipRect.width - margin);
      const left = Math.max(margin, Math.min(anchorRect.right + 14, maxLeft));

      let desiredTop = anchorRect.top + (anchorRect.height - tipRect.height) / 2;
      if (this.railTooltip.key === 'profile') {
        desiredTop = anchorRect.bottom - tipRect.height;
      }
      const maxTop = Math.max(margin, window.innerHeight - tipRect.height - margin);
      const top = Math.max(margin, Math.min(desiredTop, maxTop));

      this.railTooltip.left = Math.round(left);
      this.railTooltip.top = Math.round(top);

      if (this._tooltipRaf) cancelAnimationFrame(this._tooltipRaf);
      this.$nextTick(() => {
        if (this._isDestroyed || !this.isRailMode || !this.railTooltip.visible) return;
        this._tooltipRaf = requestAnimationFrame(() => {
          this._tooltipRaf = null;
          if (!this._isDestroyed && this.isRailMode && this.railTooltip.visible) {
            this.railTooltip.positioned = true;
          }
        });
      });
    },

    onRailFocusEnter(e, kind, arg1 = null, arg2 = null) {
      if (!this.isRailMode) return;
      if (e.target && typeof e.target.matches === 'function' && !e.target.matches(':focus-visible')) {
        return;
      }
      if (kind === 'brand') this.onRailBrandEnter(e);
      else if (kind === 'search') this.onRailSearchEnter(e);
      else if (kind === 'leaf') this.onRailLeafEnter(e, arg1, arg2);
      else if (kind === 'group') this.onRailGroupEnter(e, arg1);
      else if (kind === 'sub') this.onRailSubItemEnter(e, arg1, arg2);
      else if (kind === 'profile') this.onRailProfileEnter(e);
    },

    onRailBrandEnter(e) {
      this.showRailTooltip(e.currentTarget, 'single', {
        key: 'brand',
        icon: 'mdi-orbit-variant',
        color: '#42A5F5',
        title: `Jupiter ERP v${this.main.app_version}`,
        subtitle: this.isServerConnected ? `${this.t('active')} • ${this.t('cloud')}` : this.t('connection_cut'),
        isActive: false,
      });
    },

    onRailSearchEnter(e) {
      this.showRailTooltip(e.currentTarget, 'single', {
        key: 'search',
        icon: 'mdi-magnify',
        color: '#42A5F5',
        title: this.t('filter_menu'),
        subtitle: this.t('search'),
        isActive: false,
      });
    },

    onRailLeafEnter(e, item, section) {
      this.showRailTooltip(e.currentTarget, 'single', {
        key: `leaf-${item.id}`,
        icon: item.icon,
        color: item.color,
        title: item.title,
        subtitle: section?.title || '',
        isActive: this.isRouteActive(item.url),
      });
    },

    onRailGroupEnter(e, item) {
      this.showRailTooltip(e.currentTarget, 'group', {
        key: `group-${item.id}`,
        id: item.id,
        icon: item.icon,
        color: item.color,
        title: item.title,
        children: item.children || [],
      });
    },

    onRailSubItemEnter(e, child, parentItem) {
      this.showRailTooltip(e.currentTarget, 'single', {
        key: `rail-sub-${parentItem.id}-${child[2]}`,
        icon: child[0] || 'mdi-circle-small',
        color: this.getChildColor(child, parentItem),
        title: child[1],
        subtitle: parentItem.title,
        isActive: this.isRouteActive(child[2]),
      });
    },

    onRailProfileEnter(e) {
      this.showRailTooltip(e.currentTarget, 'single', {
        key: 'profile',
        icon: 'mdi-account',
        color: '#42A5F5',
        title: this.userName,
        subtitle: this.userRole,
        isActive: false,
      });
    },

    onRailTriggerLeave(kind) {
      this.scheduleTooltipClose(kind === 'group' ? 130 : 60);
    },

    onFloatingTooltipEnter() {
      if (this.railTooltip.kind === 'group') {
        this.cancelTooltipClose();
      }
    },

    onFloatingTooltipLeave() {
      if (this.railTooltip.kind === 'group') {
        this.scheduleTooltipClose(120);
      }
    },

    toggleGroup(groupId) {
      if (!Array.isArray(this.persistedExpandedGroups)) {
        this.persistedExpandedGroups = [];
      }
      const idx = this.persistedExpandedGroups.indexOf(groupId);
      if (idx > -1) {
        this.persistedExpandedGroups.splice(idx, 1);
      } else {
        this.persistedExpandedGroups.push(groupId);
      }
    },

    isGroupExpanded(groupId) {
      return Array.isArray(this.persistedExpandedGroups) && this.persistedExpandedGroups.includes(groupId);
    },

    isRouteActive(routeName) {
      const currentName = this.$route?.name;
      const currentTab = this.$route?.query?.tab;
      if (currentName === routeName) {
        if (routeName === 'list_charge' && currentTab === 'add') return false;
        if (routeName === 'list_shipping' && currentTab === 'add') return false;
        if (routeName === 'list_supplier_invoice' && currentTab === 'payment_orders') return false;
        if (routeName === 'supplier_payment_orders' && currentTab && currentTab !== 'payment_orders') return false;
        if (routeName === 'production_list' && currentTab === 'packaging_statistics') return false;
        if (routeName === 'production_packaging_statistics' && currentTab && currentTab !== 'packaging_statistics') return false;
        return true;
      }
      if (routeName === 'add_charge' && currentName === 'list_charge' && currentTab === 'add') return true;
      if (routeName === 'add_shipping' && currentName === 'list_shipping' && currentTab === 'add') return true;
      if (
        routeName === 'supplier_payment_orders' &&
        ((currentName === 'list_supplier_invoice' && currentTab === 'payment_orders') ||
          currentName === 'view_supplier_payment_order')
      ) {
        return true;
      }
      if (
        routeName === 'list_supplier_invoice' &&
        (currentName === 'view_supplier_invoice' ||
          (currentName === 'supplier_payment_orders' && currentTab && currentTab !== 'payment_orders'))
      ) {
        return true;
      }
      if (routeName === 'list_charge' && (currentName === 'view_charge' || currentName === 'edit_charge')) return true;
      if (
        routeName === 'production_packaging_statistics' &&
        currentName === 'production_list' &&
        currentTab === 'packaging_statistics'
      ) {
        return true;
      }
      if (
        routeName === 'production_list' &&
        (currentName === 'view_production' ||
          currentName === 'edit_production' ||
          currentName === 'add_production' ||
          (currentName === 'production_packaging_statistics' && currentTab && currentTab !== 'packaging_statistics'))
      ) {
        return true;
      }
      if (routeName === 'list_shipping' && (currentName === 'view_shipping' || currentName === 'edit_shipping')) return true;
      if (routeName === 'list_inventory' && currentName === 'edit_inventory') return true;
      if (routeName === 'list_warehouse_transfer' && currentName === 'edit_warehouse_transfer') return true;
      if (routeName === 'list_client_invoice' && currentName === 'view_client_invoice') return true;
      return false;
    },

    isAnyChildActive(item) {
      if (!item.children) return false;
      return item.children.some(c => this.isRouteActive(c[2]));
    },

    resolveEffectiveNavRoute() {
      const name = this.$route?.name;
      const tab = this.$route?.query?.tab;
      if (name === 'list_charge' && tab === 'add') return 'add_charge';
      if (name === 'list_shipping' && tab === 'add') return 'add_shipping';
      if ((name === 'list_supplier_invoice' && tab === 'payment_orders') || name === 'view_supplier_payment_order') {
        return 'supplier_payment_orders';
      }
      if (name === 'supplier_payment_orders' && tab && tab !== 'payment_orders') {
        return 'list_supplier_invoice';
      }
      if (name === 'production_list' && tab === 'packaging_statistics') {
        return 'production_packaging_statistics';
      }
      if (name === 'production_packaging_statistics' && tab && tab !== 'packaging_statistics') {
        return 'production_list';
      }
      if (name === 'view_charge' || name === 'edit_charge') return 'list_charge';
      if (name === 'view_production' || name === 'edit_production' || name === 'add_production') return 'production_list';
      if (name === 'view_shipping' || name === 'edit_shipping') return 'list_shipping';
      if (name === 'edit_inventory') return 'list_inventory';
      if (name === 'edit_warehouse_transfer') return 'list_warehouse_transfer';
      if (name === 'view_supplier_invoice') return 'list_supplier_invoice';
      if (name === 'view_client_invoice') return 'list_client_invoice';
      return name;
    },

    findAndOpenActiveGroup() {
      const effectiveRoute = this.resolveEffectiveNavRoute();
      const map = this.navStyleCache?.routeToGroupMap;
      if (map && effectiveRoute) {
        const groupId = map[effectiveRoute];
        if (groupId && !this.persistedExpandedGroups.includes(groupId)) {
          this.persistedExpandedGroups.push(groupId);
        }
        return;
      }
      if (!this.visibleSections) return;
      for (const section of this.visibleSections) {
        for (const item of section.items) {
          if (item.children && this.isAnyChildActive(item)) {
            if (!this.persistedExpandedGroups.includes(item.id)) {
              this.persistedExpandedGroups.push(item.id);
            }
          }
        }
      }
    },

    onAvatarError() {
      this.avatarLoadFailed = true;
    },

    hexToRgba(hex, alpha = 1) {
      if (!hex || typeof hex !== 'string') return `rgba(66, 165, 245, ${alpha})`;
      if (hex.startsWith('rgb')) return hex;
      let clean = hex.replace('#', '');
      if (clean.length === 3) clean = clean.split('').map(x => x + x).join('');
      if (clean.length !== 6) return `rgba(66, 165, 245, ${alpha})`;
      const num = parseInt(clean, 16);
      const r = (num >> 16) & 255;
      const g = (num >> 8) & 255;
      const b = num & 255;
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },

    getItemAccentStyle(item) {
      const cache = this.navStyleCache;
      if (cache && cache.itemStyles && item && item.id && cache.itemStyles[item.id]) {
        return cache.itemStyles[item.id];
      }
      const c = item?.color || '#42A5F5';
      return {
        '--accent-color': c,
        '--accent-bg-active': this.hexToRgba(c, 0.14),
        '--accent-bg-hover': this.hexToRgba(c, 0.08),
      };
    },

    getItemIconBoxStyle(item, isActive) {
      const cache = this.navStyleCache;
      if (cache && item && item.id) {
        const entry = isActive ? cache.iconBoxActiveStyles?.[item.id] : cache.iconBoxInactiveStyles?.[item.id];
        if (entry) return entry;
      }
      const c = item?.color || '#42A5F5';
      return { backgroundColor: this.hexToRgba(c, isActive ? 0.22 : 0.1) };
    },

    getGroupCountPillStyle(item) {
      const isDark = Boolean(this.main?.is_dark);
      const cache = this.navStyleCache;
      if (cache && cache.isDark === isDark && item && item.id && cache.countPillStyles?.[item.id]) {
        return cache.countPillStyles[item.id];
      }
      const c = item?.color || '#42A5F5';
      return {
        color: this.getAccessibleThemeColor(c, isDark),
        backgroundColor: this.hexToRgba(c, isDark ? 0.2 : 0.14),
      };
    },

    getChildColor(child, parentItem) {
      return child[4] || parentItem.color || '#42A5F5';
    },

    getChildAccentStyle(child, parentItem, index = 0) {
      const cache = this.navStyleCache;
      const parentId = parentItem?.id;
      const childRoute = child?.[2] || '';
      if (cache && parentId) {
        const cacheKey = `${parentId}::${childRoute}::${index}`;
        const cachedFull = cache.childStyles?.[cacheKey];
        if (cachedFull) {
          return cachedFull;
        }
        const c = this.getChildColor(child, parentItem);
        const cachedBase = cache.childBaseStyles?.[String(c).toLowerCase()];
        if (cachedBase) {
          return {
            ...cachedBase,
            '--subnav-idx': index,
            '--subnav-delay-idx': Math.min(index, 6),
          };
        }
      }
      const c = this.getChildColor(child, parentItem);
      return {
        '--child-color': c,
        '--child-bg-active': this.hexToRgba(c, 0.14),
        '--child-bg-hover': this.hexToRgba(c, 0.07),
        '--subnav-idx': index,
        '--subnav-delay-idx': Math.min(index, 6),
      };
    },

    getRailSubIconStyle(child, parentItem, index, isActive) {
      const cache = this.navStyleCache;
      const parentId = parentItem?.id;
      const childRoute = child?.[2] || '';
      if (cache && parentId) {
        const cacheKey = `${parentId}::${childRoute}::${index}`;
        const cached = isActive ? cache.railSubActiveStyles?.[cacheKey] : cache.railSubInactiveStyles?.[cacheKey];
        if (cached) return cached;
      }
      const c = this.getChildColor(child, parentItem);
      return {
        backgroundColor: this.hexToRgba(c, isActive ? 0.3 : 0.12),
        borderColor: isActive ? c : this.hexToRgba(c, 0.25),
      };
    },

    getSubIconPillStyle(child, parentItem, index) {
      const cache = this.navStyleCache;
      const parentId = parentItem?.id;
      const childRoute = child?.[2] || '';
      if (cache && parentId) {
        const cacheKey = `${parentId}::${childRoute}::${index}`;
        const cached = cache.subIconBgStyles?.[cacheKey];
        if (cached) return cached;
      }
      return { backgroundColor: this.hexToRgba(this.getChildColor(child, parentItem), 0.12) };
    },

    getSubTitleStyle(child, parentItem, index, isActive) {
      const isDark = Boolean(this.main?.is_dark);
      if (!isActive) {
        return isDark ? STATIC_SUBTITLE_INACTIVE_DARK : STATIC_SUBTITLE_INACTIVE_LIGHT;
      }
      const cache = this.navStyleCache;
      const parentId = parentItem?.id;
      const childRoute = child?.[2] || '';
      if (cache && cache.isDark === isDark && parentId) {
        const cacheKey = `${parentId}::${childRoute}::${index}`;
        const cached = cache.subTitleActiveStyles?.[cacheKey];
        if (cached) return cached;
      }
      return { color: this.getAccessibleThemeColor(this.getChildColor(child, parentItem), isDark) };
    },

    getAccessibleThemeColor(hexColor, isDark) {
      const normalizedIsDark = Boolean(isDark);
      if (!hexColor) return normalizedIsDark ? '#FFFFFF' : '#0F172A';
      const lower = String(hexColor).toLowerCase();
      const cache = this.navStyleCache;
      if (cache && cache.isDark === normalizedIsDark && cache.accessibleColors) {
        const cached = cache.accessibleColors[lower];
        if (cached !== undefined) {
          return cached;
        }
      }
      return resolveAccessibleColorFallback(hexColor, normalizedIsDark);
    },

    async scheduleFilterWorker(rawQuery) {
      const q = (rawQuery || '').trim();
      const jobSeq = (this._filterJobSeq || 0) + 1;
      this._filterJobSeq = jobSeq;

      if (!q) {
        if (this.filterWorkerStatus === 'RUNNING') {
          this.terminateFilterWorker('PENDING');
        }
        this.workerFilteredSections = null;
        return;
      }

      const plainSections = serializeSectionsPlain(this.visibleSections);
      let result;
      try {
        if (typeof Worker !== 'function') {
          throw new Error('Worker unavailable');
        }
        if (this.filterWorkerStatus === 'RUNNING') {
          this.terminateFilterWorker('PENDING');
        }
        result = await this.runFilterWorker(plainSections, q);
      } catch (e) {
        if (this._isDestroyed || jobSeq !== this._filterJobSeq) return;
        result = filterNavigationSectionsWorker(plainSections, q);
      }

      if (this._isDestroyed || jobSeq !== this._filterJobSeq) return;
      if ((this.filterQuery || '').trim() !== q) return;

      const nextSections = Array.isArray(result?.sections) ? result.sections : [];
      this.workerFilteredSections = markRaw(nextSections);
      const expandedIds = Array.isArray(result?.expandedIds) ? result.expandedIds : [];
      for (let i = 0; i < expandedIds.length; i++) {
        const id = expandedIds[i];
        if (!this.persistedExpandedGroups.includes(id)) {
          this.persistedExpandedGroups.push(id);
        }
      }
    },

    async scheduleStyleWorker(sections, isDark) {
      const targetSections = sections || this.visibleSections;
      const normalizedIsDark = Boolean(typeof isDark === 'boolean' ? isDark : this.main?.is_dark);
      const jobSeq = (this._styleJobSeq || 0) + 1;
      this._styleJobSeq = jobSeq;

      const descriptors = serializeStyleDescriptors(targetSections);
      let cache;
      try {
        if (typeof Worker !== 'function') {
          throw new Error('Worker unavailable');
        }
        if (this.styleWorkerStatus === 'RUNNING') {
          this.terminateStyleWorker('PENDING');
        }
        cache = await this.runStyleWorker(descriptors, normalizedIsDark);
      } catch (e) {
        if (this._isDestroyed || jobSeq !== this._styleJobSeq) return;
        cache = computeNavStyleCacheWorker(descriptors, normalizedIsDark);
      }

      if (this._isDestroyed || jobSeq !== this._styleJobSeq) return;
      if (cache) {
        this.navStyleCache = markRaw(cache);
      }
    },

    processLogoForTheme(url) {
      const src = url || this.systemAvatarUrl;
      const jobSeq = (this._logoJobSeq || 0) + 1;
      this._logoJobSeq = jobSeq;

      if (this.logoWorkerStatus === 'RUNNING') {
        this.terminateLogoWorker('PENDING');
      }

      if (!src) {
        this.adaptiveLogoUrl = null;
        return;
      }

      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = async () => {
        if (this._isDestroyed || jobSeq !== this._logoJobSeq) return;
        try {
          const w = img.naturalWidth || img.width;
          const h = img.naturalHeight || img.height;
          if (!w || !h) {
            this.adaptiveLogoUrl = src;
            return;
          }
          const canvas = document.createElement('canvas');
          canvas.width = w;
          canvas.height = h;
          const ctx = canvas.getContext('2d');
          if (!ctx) {
            this.adaptiveLogoUrl = src;
            return;
          }
          ctx.drawImage(img, 0, 0);

          const imgData = ctx.getImageData(0, 0, w, h);
          const pixelCopy = new Uint8ClampedArray(imgData.data);

          let result;
          try {
            if (typeof Worker !== 'function') {
              throw new Error('Worker unavailable');
            }
            if (this.logoWorkerStatus === 'RUNNING') {
              this.terminateLogoWorker('PENDING');
            }
            result = await this.runLogoWorker(pixelCopy, w, h);
          } catch (workerErr) {
            if (this._isDestroyed || jobSeq !== this._logoJobSeq) return;
            result = processLogoPixelsWorker(new Uint8ClampedArray(imgData.data), w, h);
          }

          if (this._isDestroyed || jobSeq !== this._logoJobSeq) return;

          if (result && result.changed && result.pixels) {
            imgData.data.set(result.pixels);
            ctx.putImageData(imgData, 0, 0);
            this.adaptiveLogoUrl = canvas.toDataURL('image/png');
          } else {
            this.adaptiveLogoUrl = src;
          }
        } catch (e) {
          if (!this._isDestroyed && jobSeq === this._logoJobSeq) {
            this.adaptiveLogoUrl = src;
          }
        }
      };
      img.onerror = () => {
        if (!this._isDestroyed && jobSeq === this._logoJobSeq) {
          this.adaptiveLogoUrl = src;
        }
      };
      img.src = src;
    },

    navigateTo(routeName) {
      this.hideRailTooltip(true);
      if (this.isMobileViewport) {
        this.main.setSidebarMini(true);
      }
      if (routeName) {
        this.$router.push({ name: routeName }).catch(() => {});
      }
    },

    async logout() {
      this.hideRailTooltip(true);
      await this.auth.logout();
      this.$router.push({ name: 'login' }).catch(() => {});
    }
  }
};
</script>

<style scoped>
/* =========================================================================
 * PRO NAVIGATION DRAWER (Smooth Ease-In-Out & Zero-Crop Fixed Axis)
 * ========================================================================= */
.pro-nav-drawer {
  user-select: none;
  z-index: 1001 !important;
  overflow-x: hidden !important;
}
.pro-nav-drawer.drawer-is-mobile {
  z-index: 1005 !important;
}
.pro-nav-drawer :deep(.v-navigation-drawer__content) {
  display: flex;
  flex-direction: column;
  height: 100%;
  overflow: hidden !important;
}
.pro-nav-drawer.drawer-is-expanded {
  transition:
    width var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    transform var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    visibility var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    box-shadow 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
    border-color 200ms ease !important;
}
.pro-nav-drawer.drawer-is-rail,
.pro-nav-drawer.drawer-is-mobile:not(.v-navigation-drawer--active) {
  transition:
    width var(--nav-drawer-close-ms, 300ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    transform var(--nav-drawer-close-ms, 300ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    visibility var(--nav-drawer-close-ms, 300ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    box-shadow 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
    border-color 200ms ease !important;
}

/* ── Dark Theme Surfaces ── */
.drawer-theme-dark {
  background: #0B0F19 !important;
  border-right: 1px solid rgba(255, 255, 255, 0.08) !important;
  color: #F8FAFC !important;
}

/* ── Light Theme Surfaces ── */
.drawer-theme-light {
  background: #FFFFFF !important;
  border-right: 1px solid rgba(0, 0, 0, 0.08) !important;
  color: #0F172A !important;
}

/* =========================================================================
 * 1. HEADER & BRAND
 * ========================================================================= */
.pro-header-area {
  flex-shrink: 0;
  padding: 14px 11px 10px;
  position: relative;
}

.pro-brand-row {
  position: relative;
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  white-space: nowrap;
  overflow: hidden;
  height: 48px;
  padding: 4px 3px 4px 4px;
  border-radius: 12px;
  transition: background-color 150ms ease;
}
.pro-brand-main {
  display: flex;
  align-items: center;
  width: 100%;
  height: 100%;
  border-radius: 10px;
}
.pro-brand-row:hover {
  background-color: rgba(66, 165, 245, 0.06);
}

.pro-brand-orb-box {
  width: 40px;
  height: 40px;
  box-sizing: border-box;
  border-radius: 10px;
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  background: rgba(66, 165, 245, 0.1);
  border: 1px solid rgba(66, 165, 245, 0.22);
}

.pro-brand-logo-img {
  width: 26px;
  height: 26px;
  object-fit: contain;
}

.pro-brand-status-dot {
  position: absolute;
  bottom: 1px;
  right: 1px;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  border: 1.5px solid #0B0F19;
}
.drawer-theme-light .pro-brand-status-dot {
  border-color: #FFFFFF;
}
.status-connected {
  background: #00E676;
  box-shadow: 0 0 6px rgba(0, 230, 118, 0.6);
}
.status-cut {
  background: #FF5252;
}

.pro-brand-text-block {
  position: absolute;
  left: 55px;
  width: 157px;
  display: flex;
  flex-direction: column;
  white-space: nowrap;
  overflow: hidden;
}

.pro-brand-name-line {
  display: flex;
  align-items: center;
  gap: 6px;
}
.pro-brand-title {
  font-size: 15px;
  font-weight: 800;
  letter-spacing: -0.2px;
  line-height: 1.2;
}
.drawer-theme-dark .pro-brand-title { color: #FFFFFF; }
.drawer-theme-light .pro-brand-title { color: #0F172A; }

.pro-brand-edition-chip {
  font-size: 9.5px;
  font-weight: 800;
  padding: 1px 5px;
  border-radius: 6px;
  letter-spacing: 0.4px;
  background: linear-gradient(135deg, #1565C0 0%, #42A5F5 100%);
  color: #FFFFFF;
}

.pro-brand-version-chip {
  font-size: 9px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 6px;
  letter-spacing: 0.3px;
  background: rgba(66, 165, 245, 0.15);
  color: #42A5F5;
  border: 1px solid rgba(66, 165, 245, 0.3);
}

.pro-footer-version {
  color: #42A5F5;
  font-weight: 600;
}

.pro-brand-meta-line {
  display: flex;
  align-items: center;
  gap: 5px;
  margin-top: 1px;
}
.pro-meta-pulse-dot {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  flex-shrink: 0;
}
.pulse-live { background: #00E676; box-shadow: 0 0 4px #00E676; }
.pulse-cut { background: #FF5252; }

.pro-meta-label {
  font-size: 11px;
  opacity: 0.65;
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
}

.pro-collapse-btn {
  position: absolute;
  left: 215px;
  top: 11px;
  width: 26px;
  height: 26px;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  background: transparent;
  border: none;
  cursor: pointer;
  color: inherit;
  opacity: 0.55;
}
@media (hover: hover) and (pointer: fine) {
  .pro-collapse-btn:hover {
    opacity: 1 !important;
    background-color: rgba(255, 255, 255, 0.08);
  }
  .drawer-theme-light .pro-collapse-btn:hover {
    background-color: rgba(0, 0, 0, 0.06);
  }
}
.pro-collapse-btn:active {
  transform: scale(0.95);
  transition: transform 90ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              background-color 150ms ease;
}

/* =========================================================================
 * 2. SEARCH AREA
 * ========================================================================= */
.pro-search-area {
  flex-shrink: 0;
  padding: 0 11px 6px;
}
.pro-search-stage {
  position: relative;
  height: 42px;
  overflow: hidden;
}
.pro-search-input-wrap {
  position: absolute;
  top: 1px;
  bottom: 1px;
  left: 0;
  width: 249px;
  display: flex;
  align-items: center;
  opacity: 1;
  transform-origin: left center;
  transition: opacity 110ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 0ms;
}
.drawer-is-rail .pro-search-input-wrap {
  opacity: 1;
  transform: none;
  pointer-events: none;
}
.drawer-is-rail.drawer-rail-settled .pro-search-input-wrap {
  opacity: 0;
  pointer-events: none;
}
.drawer-is-expanded .pro-search-input-wrap {
  opacity: 1;
  transform: none;
  pointer-events: auto;
}
.pro-search-text-field :deep(.v-field) {
  border-radius: 10px !important;
  font-size: 12.5px !important;
}

.pro-rail-search-box {
  position: absolute;
  top: 1px;
  bottom: 1px;
  left: 0;
  width: 47px;
  padding-left: 1px;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  justify-content: center;
  opacity: 0;
  pointer-events: none;
  transition: opacity 110ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 0ms;
}
.drawer-is-expanded .pro-rail-search-box,
.drawer-is-rail:not(.drawer-rail-settled) .pro-rail-search-box {
  opacity: 0;
  transform: none;
  pointer-events: none;
}
.drawer-is-rail.drawer-rail-settled .pro-rail-search-box {
  opacity: 1;
  transform: none;
  pointer-events: auto;
}
.pro-rail-search-btn {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: transparent;
  border: 1px solid rgba(var(--v-border-color), 0.12);
  cursor: pointer;
  color: inherit;
  opacity: 0.75;
  transition: opacity 150ms ease,
              background-color 150ms ease,
              border-color 150ms ease,
              color 150ms ease,
              transform 140ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
@media (hover: hover) and (pointer: fine) {
  .pro-rail-search-btn:hover {
    opacity: 1;
    background: rgba(66, 165, 245, 0.1);
    border-color: #42A5F5;
    color: #42A5F5;
  }
}
.pro-rail-search-btn:active {
  transform: scale(0.95);
  transition-duration: 90ms;
}

/* Divider */
.pro-nav-divider {
  flex-shrink: 0;
  height: 1px;
  background: rgba(var(--v-border-color), 0.08);
}

/* =========================================================================
 * 3. NAVIGATION LIST (Flex-1 Scroll Area, Zero Bottom Crop)
 * ========================================================================= */
.pro-nav-scroll-area {
  flex: 1 1 auto;
  min-height: 0;
  height: auto;
  padding: 4px 7px 12px 11px;
  overflow-y: auto;
  overflow-x: hidden;
  scrollbar-gutter: stable;
  scrollbar-width: thin;
  scrollbar-color: rgba(255, 255, 255, 0.12) transparent;
}
.drawer-is-rail .pro-nav-scroll-area {
  scrollbar-width: none !important;
  -ms-overflow-style: none !important;
  scrollbar-gutter: auto !important;
  padding: 4px 11px 12px !important;
}
.drawer-is-rail .pro-nav-scroll-area::-webkit-scrollbar {
  width: 0 !important;
  height: 0 !important;
  display: none !important;
}
.drawer-theme-light .pro-nav-scroll-area {
  scrollbar-color: rgba(0, 0, 0, 0.12) transparent;
}
.pro-nav-scroll-area:hover {
  scrollbar-color: rgba(255, 255, 255, 0.32) transparent;
}
.drawer-theme-light .pro-nav-scroll-area:hover {
  scrollbar-color: rgba(0, 0, 0, 0.32) transparent;
}
.pro-nav-scroll-area::-webkit-scrollbar {
  width: 4px;
}
.pro-nav-scroll-area::-webkit-scrollbar-track {
  background: transparent !important;
}
.pro-nav-scroll-area::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.12);
  border-radius: 999px;
  transition: background 0.2s ease;
}
.pro-nav-scroll-area:hover::-webkit-scrollbar-thumb,
.pro-nav-scroll-area::-webkit-scrollbar-thumb:hover {
  background: rgba(255, 255, 255, 0.32);
}
.pro-nav-scroll-area::-webkit-scrollbar-thumb:active {
  background: rgba(255, 255, 255, 0.55);
}
.drawer-theme-light .pro-nav-scroll-area::-webkit-scrollbar-thumb {
  background: rgba(0, 0, 0, 0.12);
}
.drawer-theme-light .pro-nav-scroll-area:hover::-webkit-scrollbar-thumb,
.drawer-theme-light .pro-nav-scroll-area::-webkit-scrollbar-thumb:hover {
  background: rgba(0, 0, 0, 0.32);
}
.drawer-theme-light .pro-nav-scroll-area::-webkit-scrollbar-thumb:active {
  background: rgba(0, 0, 0, 0.55);
}

.pro-section-group {
  margin-bottom: 8px;
}

.pro-section-header {
  height: 24px;
  position: relative;
  padding: 0 8px;
  display: flex;
  align-items: center;
  overflow: hidden;
}
.pro-section-title {
  position: absolute;
  left: 8px;
  width: 226px;
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.8px;
  opacity: 0.55;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.pro-rail-micro-separator {
  position: absolute;
  left: 24px;
  top: 50%;
  width: 24px;
  height: 1px;
  background: rgba(var(--v-border-color), 0.15);
  transform: translate(-50%, -50%) scaleX(0.4);
  opacity: 0;
  pointer-events: none;
  transition: opacity 110ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 0ms,
              transform 140ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 0ms;
}
.drawer-is-rail.drawer-rail-settled .pro-rail-micro-separator {
  opacity: 1;
  transform: translate(-50%, -50%) scaleX(1);
}

.pro-section-items-col {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

/* Nav Item Root (Used by Leaf & Group Header) */
.pro-nav-item {
  position: relative;
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  white-space: nowrap;
  height: 38px;
  border-radius: 10px;
  padding: 0 7px 0 8px;
  gap: 0;
  transition: background-color 150ms ease,
              transform 140ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
  overflow: hidden;
}
.pro-nav-item:active {
  transform: scale(0.98);
  transition-duration: 90ms;
}

.pro-item-active-bar {
  position: absolute;
  left: 0;
  top: 6px;
  bottom: 6px;
  width: 3px;
  border-radius: 0 3px 3px 0;
  opacity: 0;
  transition: opacity 150ms ease,
              transform 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
  transform: scaleY(0.4);
}
.pro-nav-item.is-active .pro-item-active-bar {
  opacity: 1;
  transform: scaleY(1);
}

.pro-icon-box {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: background-color 150ms ease,
              transform 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
@media (hover: hover) and (pointer: fine) {
  .pro-nav-item:hover .pro-icon-box {
    transform: scale(1.05);
  }
}

.pro-item-label-wrap {
  position: absolute;
  left: 52px;
  width: 190px;
  display: flex;
  align-items: center;
  white-space: nowrap;
  overflow: hidden;
}

.pro-item-title {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  font-weight: 550;
  letter-spacing: 0.1px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pro-group-count-pill {
  font-size: 9.5px;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 6px;
  letter-spacing: 0.2px;
  line-height: 1.2;
  flex-shrink: 0;
}

.pro-group-header {
  transition: background-color 180ms ease,
              transform 140ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
.pro-group-header:active {
  transform: scale(0.98);
  transition-duration: 90ms;
}

.pro-group-chevron {
  opacity: 0.5;
  flex-shrink: 0;
  transform-origin: center center;
  transition: transform 300ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              opacity 220ms ease;
}
.chevron-rotated {
  transform: rotate(180deg);
  opacity: 0.95;
}

/* Hover & Active States (Dark Theme) */
.drawer-theme-dark .pro-nav-item .pro-item-title {
  color: #F1F5F9;
}
.drawer-theme-dark .pro-nav-item:hover {
  background-color: rgba(255, 255, 255, 0.05);
}
.drawer-theme-dark .pro-nav-item:hover .pro-item-title {
  color: #FFFFFF;
}
.drawer-theme-dark .pro-nav-item.is-active {
  background-color: var(--accent-bg-active, rgba(66, 165, 245, 0.14));
}
.drawer-theme-dark .pro-nav-item.is-active .pro-item-title {
  color: #FFFFFF;
  font-weight: 700;
}

/* Hover & Active States (Light Theme) */
.drawer-theme-light .pro-nav-item:hover {
  background-color: rgba(0, 0, 0, 0.04);
}
.drawer-theme-light .pro-nav-item:hover .pro-item-title {
  color: #0F172A;
}
.drawer-theme-light .pro-nav-item.is-active {
  background-color: var(--accent-bg-active, rgba(66, 165, 245, 0.12));
}
.drawer-theme-light .pro-nav-item.is-active .pro-item-title {
  color: #0F172A;
  font-weight: 700;
}

/* ── 3C. Sub-items Accordion (Silky Ease-In-Out CSS Grid Accordion) ── */
.pro-subnav-accordion {
  display: grid;
  grid-template-rows: 0fr;
  opacity: 1;
  pointer-events: none;
  overflow: hidden;
  transition: grid-template-rows 300ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.pro-subnav-accordion.accordion-expanded {
  grid-template-rows: 1fr;
  opacity: 1;
  pointer-events: auto;
  transition: grid-template-rows 320ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.pro-subnav-accordion:not(.accordion-expanded) {
  grid-template-rows: 0fr;
  opacity: 1;
  pointer-events: none;
  transition: grid-template-rows 300ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}

.pro-subnav-inner {
  min-height: 0;
  overflow: hidden;
  padding: 0 0 0 18px;
  display: flex;
  flex-direction: column;
  gap: 2px;
  opacity: 1 !important;
  transition: padding-top 280ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              padding-bottom 280ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-inner {
  padding: 4px 0 4px 18px;
  opacity: 1 !important;
}

.pro-subnav-row {
  display: flex;
  align-items: center;
  height: 32px;
  min-width: 224px;
  width: 224px;
  box-sizing: border-box;
  white-space: nowrap;
  border-radius: 8px;
  padding: 0 8px;
  gap: 8px;
  position: relative;
  opacity: 1 !important;
  transform: translateY(-4px);
  transition: transform 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              background-color 150ms ease;
  transition-delay: 0ms;
  user-select: none;
}

/* Gentle ease-in-out cascading slide with 100% solid visible text during expand */
.pro-subnav-accordion.accordion-expanded .pro-subnav-row {
  opacity: 1 !important;
  transform: translateY(0);
  transition: transform 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              background-color 150ms ease;
  transition-delay: calc(var(--subnav-delay-idx, 0) * 10ms);
}

/* Keep 100% solid visible text while collapsing smoothly via CSS Grid curtain */
.pro-subnav-accordion:not(.accordion-expanded) .pro-subnav-row {
  opacity: 1 !important;
  transform: translateY(0);
  transition: transform 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              background-color 150ms ease;
  transition-delay: 0ms !important;
}

/* Interactive hover & press on subnav items */
@media (hover: hover) and (pointer: fine) {
  .pro-subnav-accordion.accordion-expanded .pro-subnav-row:hover {
    transform: translateX(3px);
    transition-delay: 0ms !important;
  }
  .pro-subnav-row:hover .pro-subnav-icon-pill {
    transform: scale(1.12);
  }
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-row:active {
  transform: translateX(2px) scale(0.98);
  transition-duration: 90ms;
  transition-delay: 0ms !important;
}

.pro-subnav-tree-line {
  position: absolute;
  left: -8px;
  top: 0;
  bottom: 0;
  width: 1.5px;
  background: rgba(var(--v-border-color), 0.14);
  transform-origin: top;
  transform: scaleY(1);
  opacity: 1;
}
.pro-subnav-accordion.accordion-expanded .pro-subnav-tree-line {
  transform: scaleY(1);
  opacity: 1;
}

.pro-subnav-icon-pill {
  width: 22px;
  height: 22px;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: transform 180ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              background-color 150ms ease;
}

.pro-subnav-title {
  font-size: 12px;
  font-weight: 500;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  opacity: 0.85;
  transition: color 0.15s ease, opacity 0.15s ease;
}

.drawer-theme-dark .pro-subnav-row .pro-subnav-title {
  color: #CBD5E1;
}
.drawer-theme-dark .pro-subnav-row:hover {
  background-color: rgba(255, 255, 255, 0.05);
}
.drawer-theme-dark .pro-subnav-row:hover .pro-subnav-title {
  color: #FFFFFF;
}
.drawer-theme-dark .pro-subnav-row.is-active {
  background-color: var(--child-bg-active, rgba(66, 165, 245, 0.12));
}
.drawer-theme-dark .pro-subnav-row.is-active .pro-subnav-title {
  color: var(--child-color, #42A5F5);
  font-weight: 700;
  opacity: 1;
}

.drawer-theme-light .pro-subnav-row:hover {
  background-color: rgba(0, 0, 0, 0.04);
}
.drawer-theme-light .pro-subnav-row.is-active {
  background-color: var(--child-bg-active, rgba(66, 165, 245, 0.12));
}
.drawer-theme-light .pro-subnav-row.is-active .pro-subnav-title {
  color: var(--child-color, #1565C0);
  font-weight: 700;
  opacity: 1;
}

/* =========================================================================
 * 4. USER PROFILE & FOOTER (Flex-Shrink-0, Never Overlaps List)
 * ========================================================================= */
.pro-footer-area {
  position: relative;
  flex-shrink: 0;
  padding: 8px 11px 10px;
  z-index: 10;
  transition: background-color 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              border-color 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              box-shadow 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.drawer-theme-dark .pro-footer-area {
  background-color: #0B0F19 !important;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  box-shadow: 0 -4px 14px rgba(0, 0, 0, 0.25);
}

.drawer-theme-light .pro-footer-area {
  background-color: #FFFFFF !important;
  border-top: 1px solid rgba(0, 0, 0, 0.08);
  box-shadow: 0 -4px 14px rgba(0, 0, 0, 0.04);
}

.pro-user-row {
  position: relative;
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  white-space: nowrap;
  overflow: hidden;
  height: 46px;
  padding: 6px 6px 6px 7px;
  border-radius: 12px;
  transition: background-color 150ms ease;
}
.pro-user-main {
  display: flex;
  align-items: center;
  width: 100%;
  height: 100%;
  border-radius: 10px;
}
.pro-user-row:hover {
  background-color: rgba(255, 255, 255, 0.05);
}
.drawer-theme-light .pro-user-row:hover {
  background-color: rgba(0, 0, 0, 0.04);
}
.pro-brand-main:focus-visible,
.pro-user-main:focus-visible,
.pro-collapse-btn:focus-visible,
.pro-rail-search-btn:focus-visible,
.pro-nav-item:focus-visible,
.pro-rail-sub-item:focus-visible,
.pro-subnav-row:focus-visible,
.pro-footer-action-btn:focus-visible {
  outline: 2px solid #42A5F5;
  outline-offset: -2px;
}

.pro-user-avatar {
  background: linear-gradient(135deg, #1565C0 0%, #42A5F5 100%) !important;
  color: #FFFFFF !important;
  font-weight: 800;
  font-size: 11px;
  flex-shrink: 0;
}

.pro-user-info-wrap {
  position: absolute;
  left: 53px;
  width: 126px;
  display: flex;
  flex-direction: column;
  white-space: nowrap;
  overflow: hidden;
}
.pro-user-name {
  font-size: 13px;
  font-weight: 700;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.25;
}
.pro-user-role {
  font-size: 10px;
  opacity: 0.6;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pro-footer-actions {
  position: absolute;
  left: 184px;
  width: 58px;
  display: flex;
  align-items: center;
  flex-shrink: 0;
  gap: 2px;
}
.pro-footer-action-btn {
  width: 28px;
  height: 28px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: transparent;
  border: none;
  cursor: pointer;
  color: inherit;
  opacity: 0.6;
  transition: opacity 150ms ease,
              background-color 150ms ease,
              color 150ms ease,
              transform 140ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
@media (hover: hover) and (pointer: fine) {
  .pro-footer-action-btn:hover {
    opacity: 1;
    background-color: rgba(255, 255, 255, 0.08);
    transform: scale(1.08);
  }
  .drawer-theme-light .pro-footer-action-btn:hover {
    background-color: rgba(0, 0, 0, 0.06);
  }
  .logout-action-btn:hover {
    color: #EF5350 !important;
  }
}
.pro-footer-action-btn:active {
  transform: scale(0.95);
  transition-duration: 90ms;
}

/* =========================================================================
 * RAIL MODE RULES (Zero-Jank Transforms & Asymmetric Content Crossfades)
 * ========================================================================= */
.drawer-is-rail {
  cursor: pointer;
}
.drawer-is-rail:hover {
  box-shadow: 4px 0 16px rgba(0, 0, 0, 0.08);
}
.drawer-theme-dark.drawer-is-rail:hover {
  box-shadow: 4px 0 20px rgba(0, 0, 0, 0.35);
}

.pro-brand-text-block,
.pro-item-label-wrap,
.pro-user-info-wrap {
  white-space: nowrap;
  overflow: hidden;
  opacity: 1 !important;
}
.pro-section-title {
  white-space: nowrap;
  overflow: hidden;
  transition: opacity 110ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 0ms;
}
.pro-footer-actions {
  white-space: nowrap;
  overflow: hidden;
  opacity: 1 !important;
  transition: background-color 150ms ease;
}
.pro-collapse-btn {
  white-space: nowrap;
  overflow: hidden;
  opacity: 0.55;
  transition: background-color 150ms ease;
}

.drawer-is-rail .pro-brand-text-block,
.drawer-is-rail .pro-item-label-wrap,
.drawer-is-rail .pro-user-info-wrap,
.drawer-is-rail .pro-footer-actions {
  opacity: 1 !important;
  transform: none;
  pointer-events: none;
}
.drawer-is-rail .pro-collapse-btn {
  opacity: 0.55;
  transform: none;
  pointer-events: none;
}
.drawer-is-rail .pro-section-title {
  opacity: 0.55;
  transform: none;
  pointer-events: none;
}
.drawer-is-rail.drawer-rail-settled .pro-section-title {
  opacity: 0;
  pointer-events: none;
}

.drawer-is-expanded .pro-brand-text-block,
.drawer-is-expanded .pro-item-label-wrap,
.drawer-is-expanded .pro-user-info-wrap,
.drawer-is-expanded .pro-footer-actions {
  opacity: 1 !important;
  transform: none;
  pointer-events: auto;
}
.drawer-is-expanded .pro-section-title,
.drawer-is-expanded .pro-collapse-btn {
  opacity: 0.55;
  transform: none;
  pointer-events: auto;
}

.drawer-is-rail .pro-subnav-accordion {
  grid-template-rows: 0fr;
  opacity: 1;
  pointer-events: none;
  transition: grid-template-rows 280ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.drawer-is-rail .pro-subnav-inner {
  opacity: 1 !important;
  padding: 0 0 0 18px;
  transition: padding-top 280ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              padding-bottom 280ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.drawer-is-rail .pro-subnav-accordion .pro-subnav-row {
  opacity: 1 !important;
  transform: translateY(0) !important;
  transition: background-color 150ms ease;
  transition-delay: 0ms !important;
}

/* ── Rail Subnavs Accordion & Column (Centered cleanly on 35px axis) ── */
.pro-rail-subnavs-accordion {
  display: grid;
  grid-template-rows: 0fr;
  overflow: hidden;
  pointer-events: none;
  transition: grid-template-rows 260ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.pro-rail-subnavs-accordion.rail-subnavs-expanded {
  grid-template-rows: 1fr;
  pointer-events: auto;
  transition: grid-template-rows 280ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1));
}
.pro-rail-subnavs-inner {
  min-height: 0;
  overflow: hidden;
}
.pro-rail-subnavs-col {
  display: flex;
  flex-direction: column;
  align-items: center;
  width: 46px;
  box-sizing: border-box;
  gap: 4px;
  padding: 6px 0;
  margin: 4px 0 6px 1px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px dashed rgba(255, 255, 255, 0.12);
  opacity: 0;
  transform: translateY(-4px);
  transition: opacity 220ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              transform 220ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)),
              background-color 180ms ease,
              border-color 180ms ease;
}
.pro-rail-subnavs-accordion.rail-subnavs-expanded .pro-rail-subnavs-col {
  opacity: 1;
  transform: translateY(0);
  transition: opacity 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 20ms,
              transform 240ms var(--nav-ease-in-out, cubic-bezier(0.42, 0, 0.58, 1)) 20ms,
              background-color 180ms ease,
              border-color 180ms ease;
}
.drawer-theme-light .pro-rail-subnavs-col {
  background: rgba(0, 0, 0, 0.03);
  border-color: rgba(0, 0, 0, 0.1);
}

.pro-rail-sub-item {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 8px;
  cursor: pointer;
  transition: transform 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              background-color 150ms ease;
}
@media (hover: hover) and (pointer: fine) {
  .pro-rail-sub-item:hover {
    transform: scale(1.08);
    background-color: rgba(255, 255, 255, 0.08);
  }
  .drawer-theme-light .pro-rail-sub-item:hover {
    background-color: rgba(0, 0, 0, 0.06);
  }
}
.pro-rail-sub-item:active {
  transform: scale(0.95);
  transition-duration: 90ms;
}

.pro-rail-sub-icon-box {
  width: 28px;
  height: 28px;
  border-radius: 7px;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1.5px solid transparent;
  transition: background-color 150ms ease,
              border-color 150ms ease,
              box-shadow 150ms ease,
              transform 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
.pro-rail-sub-item.is-active .pro-rail-sub-icon-box {
  box-shadow: 0 0 10px rgba(66, 165, 245, 0.45);
}

/* =========================================================================
 * REDUCED MOTION SUPPORT (Keep smooth ease-in-out tracking without vestibular transforms)
 * ========================================================================= */
@media (prefers-reduced-motion: reduce) {
  .pro-nav-drawer.drawer-is-rail {
    cursor: pointer;
  }
  .pro-nav-drawer.drawer-is-expanded,
  .pro-nav-drawer.drawer-is-rail,
  .pro-nav-drawer.drawer-is-mobile:not(.v-navigation-drawer--active) {
    transition:
      width 240ms cubic-bezier(0.42, 0, 0.58, 1),
      transform 240ms cubic-bezier(0.42, 0, 0.58, 1),
      visibility 240ms cubic-bezier(0.42, 0, 0.58, 1),
      box-shadow 180ms ease,
      border-color 180ms ease !important;
  }
  .pro-brand-text-block,
  .pro-item-label-wrap,
  .pro-user-info-wrap,
  .pro-footer-actions,
  .drawer-is-rail .pro-brand-text-block,
  .drawer-is-rail .pro-item-label-wrap,
  .drawer-is-rail .pro-user-info-wrap,
  .drawer-is-rail .pro-footer-actions {
    opacity: 1 !important;
    transform: none !important;
    transition: background-color 150ms ease !important;
  }
  .pro-collapse-btn,
  .drawer-is-rail .pro-collapse-btn {
    opacity: 0.55;
    transform: none !important;
    transition: background-color 150ms ease !important;
  }
  .pro-section-title,
  .drawer-is-rail .pro-section-title {
    opacity: 0.55;
    transform: none !important;
    transition: opacity 110ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
  .drawer-is-rail.drawer-rail-settled .pro-section-title {
    opacity: 0 !important;
  }
  .pro-search-input-wrap,
  .drawer-is-rail .pro-search-input-wrap {
    opacity: 1;
    transform: none !important;
    transition: opacity 110ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
  .drawer-is-rail.drawer-rail-settled .pro-search-input-wrap {
    opacity: 0 !important;
  }
  .pro-rail-search-box,
  .drawer-is-expanded .pro-rail-search-box,
  .drawer-is-rail:not(.drawer-rail-settled) .pro-rail-search-box {
    opacity: 0;
    transform: none !important;
    transition: opacity 110ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
  .drawer-is-rail.drawer-rail-settled .pro-rail-search-box {
    opacity: 1 !important;
  }
  .pro-subnav-tree-line,
  .pro-rail-subnavs-col,
  .pro-rail-subnavs-accordion.rail-subnavs-expanded .pro-rail-subnavs-col {
    transform: none !important;
    transition: opacity 160ms cubic-bezier(0.42, 0, 0.58, 1) 0ms, background-color 150ms ease !important;
  }
  .pro-rail-micro-separator {
    opacity: 0;
    transform: translate(-50%, -50%) !important;
    transition: opacity 110ms cubic-bezier(0.42, 0, 0.58, 1) 0ms !important;
  }
  .drawer-is-rail.drawer-rail-settled .pro-rail-micro-separator {
    opacity: 1 !important;
    transform: translate(-50%, -50%) !important;
  }
  .pro-subnav-accordion,
  .pro-subnav-accordion.accordion-expanded,
  .pro-subnav-accordion:not(.accordion-expanded),
  .pro-rail-subnavs-accordion,
  .pro-rail-subnavs-accordion.rail-subnavs-expanded {
    transition: grid-template-rows 240ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
  .drawer-is-rail .pro-subnav-accordion {
    transition: grid-template-rows 230ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
  .pro-subnav-inner,
  .drawer-is-rail .pro-subnav-inner {
    opacity: 1 !important;
    transform: none !important;
    transition:
      padding-top 230ms cubic-bezier(0.42, 0, 0.58, 1),
      padding-bottom 230ms cubic-bezier(0.42, 0, 0.58, 1) !important;
    transition-delay: 0ms !important;
  }
  .pro-subnav-row,
  .pro-subnav-accordion.accordion-expanded .pro-subnav-row,
  .pro-subnav-accordion:not(.accordion-expanded) .pro-subnav-row,
  .drawer-is-rail .pro-subnav-accordion .pro-subnav-row {
    opacity: 1 !important;
    transform: none !important;
    transition: background-color 150ms ease !important;
    transition-delay: 0ms !important;
  }
  .pro-group-chevron {
    transition:
      transform 240ms cubic-bezier(0.42, 0, 0.58, 1),
      opacity 180ms ease !important;
  }
  .chevron-rotated {
    transform: rotate(180deg) !important;
  }
  .pro-nav-item,
  .pro-group-header,
  .pro-icon-box,
  .pro-item-active-bar,
  .pro-subnav-icon-pill,
  .pro-rail-search-btn,
  .pro-footer-action-btn,
  .pro-rail-sub-item,
  .pro-rail-sub-icon-box {
    transition: opacity 150ms ease, background-color 150ms ease, border-color 150ms ease !important;
  }
  .pro-nav-item:active,
  .pro-group-header:active,
  .pro-nav-item:hover .pro-icon-box,
  .pro-subnav-accordion.accordion-expanded .pro-subnav-row:hover,
  .pro-subnav-accordion.accordion-expanded .pro-subnav-row:active,
  .pro-subnav-row:hover .pro-subnav-icon-pill,
  .pro-collapse-btn:active,
  .pro-rail-search-btn:active,
  .pro-footer-action-btn:hover,
  .pro-footer-action-btn:active,
  .pro-rail-sub-item:hover,
  .pro-rail-sub-item:active {
    transform: none !important;
  }
}
</style>

<style>
/* =========================================================================
 * GLOBAL UNSCOPED OVERLAY RULES (Teleported Tooltips & Popovers)
 * Sleek, high-contrast, theme-color aware tooltip design system
 * ========================================================================= */
.pro-nav-tooltip-floating {
  position: fixed !important;
  z-index: 2400 !important;
  opacity: 0;
  transform: translateX(-4px);
  visibility: hidden;
  transition: opacity 140ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              transform 160ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}
.pro-nav-tooltip-floating.is-positioned {
  opacity: 1;
  transform: translateX(0);
  visibility: visible;
}
.pro-nav-tooltip-floating.pro-nav-tooltip--passive {
  pointer-events: none !important;
}
.pro-nav-tooltip-floating.pro-nav-tooltip--interactive {
  pointer-events: auto !important;
}

.pro-nav-tooltip,
.v-overlay__content.pro-nav-tooltip,
.cyber-tooltip-dark,
.v-overlay__content.cyber-tooltip-dark {
  padding: 0 !important;
  border-radius: 12px !important;
  backdrop-filter: blur(16px) !important;
  -webkit-backdrop-filter: blur(16px) !important;
  background: rgba(15, 23, 42, 0.96) !important;
  color: #F8FAFC !important;
  border: 1px solid rgba(255, 255, 255, 0.15) !important;
  box-shadow: 0 14px 36px -4px rgba(0, 0, 0, 0.65), 0 0 0 1px rgba(255, 255, 255, 0.08) !important;
}

.pro-nav-tooltip--light,
.v-overlay__content.pro-nav-tooltip--light,
.v-theme--light .pro-nav-tooltip,
.pro-nav-tooltip.theme-light,
.cyber-tooltip-light,
.v-overlay__content.cyber-tooltip-light {
  background: rgba(255, 255, 255, 0.98) !important;
  color: #0F172A !important;
  border: 1px solid rgba(15, 23, 42, 0.12) !important;
  box-shadow: 0 14px 36px -4px rgba(15, 23, 42, 0.16), 0 0 0 1px rgba(15, 23, 42, 0.04) !important;
}

/* ── Single Leaf & Sub-Nav Tooltip Card ── */
.pro-single-tooltip-card,
.pro-subnav-tooltip-card {
  display: flex !important;
  align-items: center !important;
  gap: 12px !important;
  padding: 8px 14px !important;
  min-height: 44px !important;
  white-space: nowrap !important;
  user-select: none !important;
  box-sizing: border-box !important;
}

.pro-single-tooltip-icon-box {
  width: 28px !important;
  height: 28px !important;
  border-radius: 8px !important;
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  border: 1px solid !important;
  flex-shrink: 0 !important;
  transition: transform 180ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) !important;
}

.pro-tooltip-text-col {
  display: flex !important;
  flex-direction: column !important;
  justify-content: center !important;
  gap: 2px !important;
  min-width: 0 !important;
}

.pro-tooltip-title-row {
  display: flex !important;
  align-items: center !important;
  gap: 7px !important;
}

.pro-tooltip-theme-title {
  font-size: 13px !important;
  font-weight: 700 !important;
  line-height: 1.25 !important;
  letter-spacing: 0.15px !important;
}

.pro-tooltip-parent-tag {
  font-size: 11px !important;
  font-weight: 500 !important;
  line-height: 1.2 !important;
  opacity: 0.9 !important;
}

.pro-subnav-tooltip-badge {
  font-size: 9.5px !important;
  font-weight: 700 !important;
  text-transform: uppercase !important;
  letter-spacing: 0.5px !important;
  padding: 2px 8px !important;
  border-radius: 999px !important;
  border: 1px solid transparent !important;
  margin-left: 10px !important;
  flex-shrink: 0 !important;
}

/* ── Group Card (Parent Nav with Sub-Navs) ── */
.pro-group-tooltip-card {
  padding: 12px 14px !important;
  min-width: 240px !important;
  max-width: 310px !important;
  user-select: none !important;
  box-sizing: border-box !important;
}

.pro-group-tooltip-header {
  display: flex !important;
  align-items: center !important;
  gap: 12px !important;
  padding-bottom: 9px !important;
  border-bottom: 1px solid transparent !important;
}

.pro-group-tooltip-header-icon-box {
  width: 32px !important;
  height: 32px !important;
  border-radius: 8px !important;
  border: 1px solid !important;
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  flex-shrink: 0 !important;
}

.pro-group-tooltip-title {
  font-size: 13.5px !important;
  font-weight: 700 !important;
  line-height: 1.25 !important;
  letter-spacing: 0.15px !important;
}

.pro-group-tooltip-subtitle {
  font-size: 11px !important;
  font-weight: 500 !important;
  line-height: 1.2 !important;
  margin-top: 1px !important;
}

.pro-group-tooltip-badge {
  font-size: 10.5px !important;
  font-weight: 700 !important;
  padding: 2px 8px !important;
  border-radius: 999px !important;
  border: 1px solid !important;
  margin-left: auto !important;
  flex-shrink: 0 !important;
}

.pro-group-tooltip-divider {
  width: 100% !important;
  height: 1px !important;
  border-top-width: 1px !important;
  border-top-style: solid !important;
  margin: 6px 0 8px 0 !important;
}

.pro-group-tooltip-list {
  display: flex !important;
  flex-direction: column !important;
  gap: 4px !important;
  max-height: min(72vh, 520px) !important;
  overflow-y: auto !important;
  overflow-x: hidden !important;
  overscroll-behavior: contain !important;
  padding-right: 2px !important;
  scrollbar-width: thin !important;
  scrollbar-color: rgba(255, 255, 255, 0.18) transparent !important;
}
.pro-nav-tooltip--light .pro-group-tooltip-list {
  scrollbar-color: rgba(15, 23, 42, 0.18) transparent !important;
}
.pro-group-tooltip-list::-webkit-scrollbar {
  width: 4px !important;
}
.pro-group-tooltip-list::-webkit-scrollbar-track {
  background: transparent !important;
}
.pro-group-tooltip-list::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.18) !important;
  border-radius: 999px !important;
}
.pro-nav-tooltip--light .pro-group-tooltip-list::-webkit-scrollbar-thumb {
  background: rgba(15, 23, 42, 0.18) !important;
}

.pro-group-tooltip-item {
  display: flex !important;
  align-items: center !important;
  gap: 11px !important;
  padding: 7px 10px !important;
  border-radius: 8px !important;
  transition: background-color 140ms ease, transform 140ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) !important;
  text-decoration: none !important;
}
.pro-group-tooltip-item:hover {
  background-color: var(--child-hover-bg, rgba(255, 255, 255, 0.08)) !important;
}
@media (hover: hover) and (pointer: fine) {
  .pro-group-tooltip-item:hover {
    transform: translateX(3px) !important;
  }
}
.pro-group-tooltip-item.is-active {
  background-color: var(--child-active-bg, rgba(255, 255, 255, 0.14)) !important;
}
.pro-group-tooltip-item:focus-visible {
  outline: 2px solid #42A5F5 !important;
  outline-offset: -2px !important;
}

.pro-group-tooltip-child-icon {
  width: 26px !important;
  height: 26px !important;
  border-radius: 7px !important;
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  border: 1px solid !important;
  flex-shrink: 0 !important;
}

.pro-group-tooltip-child-title {
  font-size: 12.5px !important;
  font-weight: 600 !important;
  line-height: 1.25 !important;
  letter-spacing: 0.1px !important;
  white-space: nowrap !important;
  overflow: hidden !important;
  text-overflow: ellipsis !important;
  flex: 1 !important;
}

.pro-group-tooltip-active-dot {
  width: 7px !important;
  height: 7px !important;
  border-radius: 50% !important;
  margin-left: auto !important;
  flex-shrink: 0 !important;
}

.pro-group-tooltip-arrow {
  margin-left: auto !important;
  flex-shrink: 0 !important;
}
@media (prefers-reduced-motion: reduce) {
  .pro-nav-tooltip-floating,
  .pro-single-tooltip-icon-box,
  .pro-group-tooltip-item {
    transform: none !important;
    transition: opacity 140ms ease, background-color 140ms ease !important;
  }
  .pro-group-tooltip-item:hover {
    transform: none !important;
  }
}
</style>
