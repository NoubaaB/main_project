<template>
  <v-app-bar
    height="58"
    flat
    :class="['systembar-premium', main.is_dark ? 'systembar-dark' : 'systembar-light']"
    elevation="0"
  >
    <div class="systembar-inner">
      <!-- Left: Toggle, Navigation History Stepper & Route Breadcrumb Context -->
      <div class="systembar-left">
        <v-btn
          v-if="auth.is_auth"
          icon
          variant="tonal"
          color="primary"
          size="36"
          class="systembar-nav-toggle-btn"
          @click.prevent="toggleSidebar"
        >
          <v-icon size="19" class="systembar-nav-toggle-icon">{{ main.sidebar_mini ? 'mdi-menu' : 'mdi-menu-open' }}</v-icon>
          <v-tooltip activator="parent" location="bottom">
            {{ main.sidebar_mini ? t('expand_sidebar') : t('collapse_sidebar') }}
          </v-tooltip>
        </v-btn>

        <!-- Navigation History Stepper (Back, Forward, History Menu) -->
        <div v-if="auth.is_auth" class="systembar-stepper-cluster" :class="main.is_dark ? 'stepper-dark' : 'stepper-light'">
          <!-- Go Back Button -->
          <v-btn
            icon
            variant="text"
            size="30"
            class="stepper-action-btn"
            :disabled="!navHistory?.canGoBack"
            @click="navHistory?.goBack?.($router)"
            id="sys-nav-back"
          >
            <v-icon size="18">mdi-arrow-left</v-icon>
            <v-tooltip activator="parent" location="bottom">
              <div class="font-weight-bold">{{ $t('navigate_back') }} (Alt + ←)</div>
              <div v-if="navHistory?.previousPage" class="text-caption text-truncate" style="max-width: 220px; opacity: .85">
                {{ navHistory?.previousPage?.title }}
              </div>
            </v-tooltip>
          </v-btn>

          <!-- Go Forward Button -->
          <v-btn
            icon
            variant="text"
            size="30"
            class="stepper-action-btn"
            :disabled="!navHistory?.canGoForward"
            @click="navHistory?.goForward?.($router)"
            id="sys-nav-forward"
          >
            <v-icon size="18">mdi-arrow-right</v-icon>
            <v-tooltip activator="parent" location="bottom">
              <div class="font-weight-bold">{{ $t('navigate_forward') }} (Alt + →)</div>
              <div v-if="navHistory?.nextPage" class="text-caption text-truncate" style="max-width: 220px; opacity: .85">
                {{ navHistory?.nextPage?.title }}
              </div>
            </v-tooltip>
          </v-btn>

          <div class="stepper-sep"></div>

          <!-- History & Recents Dropdown Menu -->
          <v-menu
            v-model="navHistory.historyMenuOpen"
            transition="scale-transition"
            :close-on-content-click="false"
            offset="8"
            location="bottom start"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                v-bind="props"
                icon
                variant="text"
                size="30"
                class="stepper-action-btn history-pill-btn"
                :class="{ 'history-pill-active': navHistory.historyMenuOpen }"
                id="sys-nav-history"
              >
                <v-icon size="16">mdi-history</v-icon>
                <v-tooltip activator="parent" location="bottom">
                  {{ $t('navigation_history') }} (Ctrl + H)
                </v-tooltip>
              </v-btn>
            </template>

            <v-card
              class="nav-history-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              width="430"
              max-width="95vw"
              rounded="xl"
              elevation="18"
            >
              <!-- Panel Header -->
              <div class="nav-history-header">
                <div class="d-flex align-center ga-2">
                  <div class="nav-history-icon-box">
                    <v-icon size="18" color="primary">mdi-compass-outline</v-icon>
                  </div>
                  <div>
                    <div class="text-subtitle-2 font-weight-bold leading-tight">{{ $t('navigation_history') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('quick_jump') }} • {{ navHistory.recentPages.length }} {{ $t('recent_pages').toLowerCase() }}</div>
                  </div>
                </div>

                <div class="d-flex align-center ga-1 ml-auto">
                  <v-btn
                    v-if="navHistory.recentPages.length > 1 || navHistory.stack.length > 1"
                    icon
                    size="x-small"
                    variant="text"
                    color="error"
                    @click="navHistory.clearHistory()"
                    :title="$t('clear_history')"
                  >
                    <v-icon size="16">mdi-trash-can-outline</v-icon>
                  </v-btn>
                  <v-btn
                    icon
                    size="x-small"
                    variant="text"
                    @click="navHistory.historyMenuOpen = false"
                  >
                    <v-icon size="16">mdi-close</v-icon>
                  </v-btn>
                </div>
              </div>

              <!-- Filter Search Input (AddCharge style) -->
              <div class="px-3 pt-2 pb-1">
                <v-text-field
                  v-model="historySearchQuery"
                  density="compact"
                  variant="outlined"
                  color="primary"
                  rounded="lg"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-magnify"
                  :placeholder="$t('search_history')"
                  class="history-search-input"
                ></v-text-field>
              </div>

              <!-- Segmented View Tabs -->
              <div class="px-3 py-1">
                <v-btn-toggle
                  v-model="historyTab"
                  mandatory
                  density="compact"
                  variant="outlined"
                  color="primary"
                  rounded="lg"
                  divided
                  class="w-100 history-tab-toggle"
                >
                  <v-btn value="recents" size="small" class="flex-grow-1 text-none font-weight-medium">
                    <v-icon size="15" start>mdi-clock-outline</v-icon>
                    {{ $t('recents_tab') }}
                  </v-btn>
                  <v-btn value="trail" size="small" class="flex-grow-1 text-none font-weight-medium">
                    <v-icon size="15" start>mdi-swap-horizontal</v-icon>
                    {{ $t('trail_tab') }}
                  </v-btn>
                  <v-btn value="pinned" size="small" class="flex-grow-1 text-none font-weight-medium">
                    <v-icon size="15" start>mdi-pin</v-icon>
                    {{ $t('pinned_tab') }}
                    <v-badge v-if="navHistory.pinnedPages.length" :content="navHistory.pinnedPages.length" color="primary" inline></v-badge>
                  </v-btn>
                </v-btn-toggle>
              </div>

              <v-divider class="my-1"></v-divider>

              <!-- Panel Body (Scrollable) -->
              <div class="nav-history-body">
                <!-- TAB 1: RECENTS -->
                <div v-if="historyTab === 'recents'">
                  <div v-if="filteredRecentPages.length" class="history-items-list pa-2">
                    <div
                      v-for="item in filteredRecentPages"
                      :key="'recent-' + item.fullPath"
                      class="nav-history-item"
                      :class="{ 'item-current': isCurrentPage(item) }"
                      @click="navHistory.navigateTo(item, $router)"
                    >
                      <div class="item-icon-box" :style="{ backgroundColor: hexToRgba(item.color, 0.14), color: item.color }">
                        <v-icon size="18">{{ item.icon }}</v-icon>
                      </div>
                      <div class="item-text-box">
                        <div class="item-title-row">
                          <span class="item-title">{{ item.title }}</span>
                          <v-chip v-if="isCurrentPage(item)" size="x-small" color="primary" variant="flat" class="ml-1 font-weight-bold">
                            {{ $t('you_are_here') }}
                          </v-chip>
                        </div>
                        <div class="item-sub-row">
                          <span class="item-section" :style="{ color: item.color }">{{ item.section }}</span>
                          <span class="item-dot">•</span>
                          <span class="item-time">{{ navHistory.getRelativeTime(item.visitedAt) }}</span>
                        </div>
                      </div>
                      <v-btn
                        icon
                        size="x-small"
                        variant="text"
                        :color="navHistory.isPinned(item.fullPath) ? 'primary' : 'grey'"
                        class="item-pin-btn"
                        @click.stop="navHistory.togglePin(item)"
                        :title="navHistory.isPinned(item.fullPath) ? $t('unpin_page') : $t('pin_page')"
                      >
                        <v-icon size="15">{{ navHistory.isPinned(item.fullPath) ? 'mdi-pin' : 'mdi-pin-outline' }}</v-icon>
                      </v-btn>
                    </div>
                  </div>
                  <div v-else class="empty-history pa-6 text-center text-medium-emphasis">
                    <v-icon size="36" color="grey" class="mb-2">mdi-history</v-icon>
                    <div class="text-caption font-weight-medium">{{ $t('no_recent_pages') }}</div>
                  </div>
                </div>

                <!-- TAB 2: TRAIL (History Stack: Forward, Current, Back) -->
                <div v-else-if="historyTab === 'trail'" class="pa-2">
                  <!-- Forward Stack (Next pages) -->
                  <div v-if="navHistory.forwardStack.length" class="mb-2">
                    <div class="trail-header text-caption font-weight-bold text-success d-flex align-center ga-1 px-2 mb-1">
                      <v-icon size="14">mdi-arrow-right</v-icon>
                      <span>{{ $t('forward_history') }}</span>
                    </div>
                    <div
                      v-for="(fItem, fIdx) in navHistory.forwardStack"
                      :key="'fwd-' + fItem.id"
                      class="nav-history-item trail-item-forward"
                      @click="navHistory.jumpTo(navHistory.currentIndex + 1 + fIdx, $router)"
                    >
                      <v-icon size="16" color="success" class="mr-2">mdi-arrow-right-thin</v-icon>
                      <div class="item-text-box">
                        <span class="item-title">{{ fItem.title }}</span>
                        <span class="item-section text-caption" :style="{ color: fItem.color }">{{ fItem.section }}</span>
                      </div>
                    </div>
                  </div>

                  <!-- Current Page (Here) -->
                  <div v-if="navHistory.currentPage" class="trail-current-box pa-2.5 rounded-lg mb-2" :style="{ borderColor: navHistory.currentPage.color, background: hexToRgba(navHistory.currentPage.color, 0.08) }">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="20" :style="{ color: navHistory.currentPage.color }">{{ navHistory.currentPage.icon }}</v-icon>
                      <div class="flex-grow-1 min-w-0">
                        <div class="text-caption font-weight-bold text-uppercase" :style="{ color: navHistory.currentPage.color }">
                          ● {{ $t('you_are_here') }}
                        </div>
                        <div class="font-weight-bold text-body-2 text-truncate">{{ navHistory.currentPage.title }}</div>
                      </div>
                    </div>
                  </div>

                  <!-- Back Stack (Previous pages) -->
                  <div v-if="navHistory.backStack.length">
                    <div class="trail-header text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1 px-2 mb-1">
                      <v-icon size="14">mdi-arrow-left</v-icon>
                      <span>{{ $t('back_history') }}</span>
                    </div>
                    <div
                      v-for="(bItem, bIdx) in navHistory.backStack"
                      :key="'back-' + bItem.id"
                      class="nav-history-item trail-item-back"
                      @click="navHistory.jumpTo(navHistory.currentIndex - 1 - bIdx, $router)"
                    >
                      <v-icon size="16" color="grey" class="mr-2">mdi-arrow-left-thin</v-icon>
                      <div class="item-text-box">
                        <span class="item-title">{{ bItem.title }}</span>
                        <span class="item-section text-caption" :style="{ color: bItem.color }">{{ bItem.section }}</span>
                      </div>
                    </div>
                  </div>

                  <div v-if="!navHistory.forwardStack.length && !navHistory.backStack.length" class="empty-history pa-6 text-center text-medium-emphasis">
                    <v-icon size="36" color="grey" class="mb-2">mdi-swap-horizontal</v-icon>
                    <div class="text-caption font-weight-medium">{{ $t('no_history') }}</div>
                  </div>
                </div>

                <!-- TAB 3: PINNED WORKSPACES -->
                <div v-else-if="historyTab === 'pinned'">
                  <div v-if="navHistory.pinnedPages.length" class="history-items-list pa-2">
                    <div
                      v-for="pin in navHistory.pinnedPages"
                      :key="'pin-' + pin.fullPath"
                      class="nav-history-item"
                      @click="navHistory.navigateTo(pin, $router)"
                    >
                      <div class="item-icon-box" :style="{ backgroundColor: hexToRgba(pin.color, 0.14), color: pin.color }">
                        <v-icon size="18">{{ pin.icon }}</v-icon>
                      </div>
                      <div class="item-text-box">
                        <span class="item-title">{{ pin.title }}</span>
                        <span class="item-section text-caption" :style="{ color: pin.color }">{{ pin.section }}</span>
                      </div>
                      <v-btn
                        icon
                        size="x-small"
                        variant="text"
                        color="primary"
                        class="item-pin-btn"
                        @click.stop="navHistory.togglePin(pin)"
                        :title="$t('unpin_page')"
                      >
                        <v-icon size="16">mdi-pin-off</v-icon>
                      </v-btn>
                    </div>
                  </div>
                  <div v-else class="empty-history pa-6 text-center text-medium-emphasis">
                    <v-icon size="36" color="grey" class="mb-2">mdi-pin-outline</v-icon>
                    <div class="text-caption font-weight-medium">{{ $t('no_recent_pages') }}</div>
                  </div>
                </div>
              </div>

              <!-- Footer Tip -->
              <div class="nav-history-footer">
                <span class="text-caption text-medium-emphasis">
                  <kbd>Alt</kbd> + <kbd>←</kbd> {{ $t('navigate_back') }} &nbsp;•&nbsp; <kbd>Alt</kbd> + <kbd>→</kbd> {{ $t('navigate_forward') }}
                </span>
              </div>
            </v-card>
          </v-menu>
        </div>

        <!-- Dynamic Interactive Context Breadcrumb (with Sibling Switcher) -->
        <v-menu
          v-if="currentContext && currentContext.siblings && currentContext.siblings.length"
          transition="scale-transition"
          offset="6"
        >
          <template v-slot:activator="{ props }">
            <button
              v-bind="props"
              type="button"
              class="systembar-context-pill systembar-context-interactive d-none d-sm-flex"
              :style="contextStyle"
            >
              <v-icon size="17" class="mr-2" :style="{ color: currentContext.color }">{{ currentContext.icon }}</v-icon>
              <span class="context-section">{{ currentContext.section }}</span>
              <v-icon size="14" class="context-separator mx-1 text-medium-emphasis">mdi-chevron-right</v-icon>
              <span class="context-page">{{ currentContext.title }}</span>
              <v-icon size="13" class="ml-2 context-dropdown-arrow" :style="{ color: currentContext.color }">mdi-chevron-down</v-icon>
              <v-tooltip activator="parent" location="bottom">
                {{ $t('jump_to_sibling') }}
              </v-tooltip>
            </button>
          </template>

          <v-card
            class="dock-panel"
            :class="main.is_dark ? 'panel-dark' : 'panel-light'"
            min-width="220"
            rounded="xl"
            elevation="16"
          >
            <div class="dock-panel-header">
              <v-icon size="16" class="mr-2" :style="{ color: currentContext.color }">{{ currentContext.icon }}</v-icon>
              <span class="text-subtitle-2 font-weight-bold">{{ currentContext.section }}</span>
            </div>
            <v-divider></v-divider>
            <v-list density="compact" class="pa-2">
              <v-list-item
                v-for="sib in currentContext.siblings"
                :key="'sib-' + sib.name + '-' + (sib.query?.tab || '')"
                rounded="lg"
                :prepend-icon="sib.icon"
                :title="sib.title"
                @click="navigateToSibling(sib)"
                class="sibling-item"
              >
                <template v-slot:append>
                  <v-icon size="14" color="grey">mdi-arrow-right</v-icon>
                </template>
              </v-list-item>
            </v-list>
          </v-card>
        </v-menu>

        <!-- Fallback non-interactive breadcrumb if no siblings -->
        <div v-else-if="currentContext" class="systembar-context-pill d-none d-sm-flex" :style="contextStyle">
          <v-icon size="17" class="mr-2" :style="{ color: currentContext.color }">{{ currentContext.icon }}</v-icon>
          <span class="context-section">{{ currentContext.section }}</span>
          <v-icon size="14" class="context-separator mx-1 text-medium-emphasis">mdi-chevron-right</v-icon>
          <span class="context-page">{{ currentContext.title }}</span>
        </div>
      </div>

      <!-- Center: Quick Search/Command Launcher -->
      <div class="systembar-center">
        <button
          v-if="auth.is_auth"
          type="button"
          class="systembar-search-trigger"
          :class="main.is_dark ? 'search-trigger-dark' : 'search-trigger-light'"
          @click="commandPaletteOpen = true"
        >
          <v-icon size="18" class="search-trigger-icon">mdi-magnify</v-icon>
          <span class="search-trigger-text">{{ t('search_placeholder') }}</span>
          <span class="search-trigger-badge">
            <kbd>Ctrl</kbd> + <kbd>K</kbd>
          </span>
        </button>

        <!-- Brand fallback if not logged in -->
        <router-link v-else to="/" class="systembar-logo-link">
          <img :src="miniLogoUrl" alt="Jupiter" class="systembar-mini-logo" />
          <span class="systembar-logo-text">{{ $t("title_logo") }} App</span>
        </router-link>
      </div>

      <!-- Right: Unified Controls Dock -->
      <div class="systembar-right">
        <div class="systembar-dock" :class="main.is_dark ? 'dock-dark' : 'dock-light'">
          <!-- PWA Network-State Indicator (Responsive Online / Offline) -->
          <v-chip
            v-if="!pwa.is_online"
            color="warning"
            variant="flat"
            size="x-small"
            class="systembar-offline-chip pulse-warning mr-1 font-weight-bold"
          >
            <v-icon size="12" class="mr-sm-1">mdi-wifi-off</v-icon>
            <span class="d-none d-sm-inline">{{ $t('offline') || 'Offline' }}</span>
            <v-tooltip activator="parent" location="bottom">
              <div class="font-weight-bold">{{ $t('pwa_offline_readonly_title') }}</div>
              <div v-if="pwa.offline_since" class="text-caption">
                {{ $t('pwa_offline_since') }}: {{ formatDockTime(pwa.offline_since) }}
              </div>
            </v-tooltip>
          </v-chip>
          <span
            v-else
            class="systembar-online-indicator d-inline-flex align-center mr-1"
          >
            <span class="systembar-online-dot"></span>
            <span class="d-none d-lg-inline text-caption font-weight-medium ml-1 text-success">
              {{ $t('pwa_online_status') }}
            </span>
            <v-tooltip activator="parent" location="bottom">
              <div class="font-weight-bold">{{ $t('pwa_online_status') }}</div>
              <div v-if="pwa.last_online_at" class="text-caption">
                {{ $t('pwa_last_online_at') }}: {{ formatDockTime(pwa.last_online_at) }}
              </div>
            </v-tooltip>
          </span>

          <!-- PWA Update Available Indicator -->
          <v-btn
            v-if="pwa.update_available && pwa.is_online"
            icon
            variant="tonal"
            color="#7B1FA2"
            size="30"
            class="dock-btn mr-1"
            @click="pwa.applyUpdate()"
          >
            <v-icon size="17" color="#7B1FA2">mdi-update</v-icon>
            <v-tooltip activator="parent" location="bottom">
              {{ $t('pwa_update_available_title') }} — {{ $t('pwa_update_now') }}
            </v-tooltip>
          </v-btn>

          <!-- PWA Install Button -->
          <v-btn
            v-if="pwa.isInstallable && !pwa.is_installed"
            icon
            variant="text"
            size="32"
            class="dock-btn bounce-btn"
            style="color: #7B1FA2;"
            @click="pwa.triggerInstall"
          >
            <v-icon size="18" color="#7B1FA2">mdi-download-network-outline</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('pwa_install_btn') }}</v-tooltip>
          </v-btn>

          <!-- Online Users Menu -->
          <v-menu
            transition="scale-transition"
            :close-on-content-click="false"
            v-if="auth.is_auth"
            offset="8"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                v-bind="props"
                icon
                variant="text"
                size="32"
                class="dock-btn text-success"
                id="online-users-btn"
              >
                <v-badge
                  v-if="_online.onlineCount > 0"
                  :content="_online.onlineCount"
                  color="success"
                  location="bottom end"
                  offset-x="2"
                  offset-y="2"
                >
                  <v-icon size="18" :class="{ 'online-pulse-icon': _online.onlineCount > 0 }">mdi-account-group</v-icon>
                </v-badge>
                <v-icon v-else size="18">mdi-account-group-outline</v-icon>
                <v-tooltip activator="parent" location="bottom">{{ $t('online_users') }} ({{ _online.onlineCount }})</v-tooltip>
              </v-btn>
            </template>
            <v-card
              class="dock-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              min-width="260"
              max-width="340"
              rounded="xl"
              elevation="16"
            >
              <div class="dock-panel-header">
                <v-icon class="mr-2" size="18" color="success">mdi-circle</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('online_users') }}</span>
                <v-chip size="x-small" color="success" variant="tonal" class="ml-auto font-weight-bold">{{ _online.onlineCount }}</v-chip>
              </div>
              <v-divider></v-divider>
              <v-list density="compact" class="pa-2" v-if="_online.otherUsers.length > 0">
                <v-list-item
                  v-for="user in _online.otherUsers"
                  :key="user.id"
                  class="online-user-item"
                  rounded="lg"
                >
                  <template v-slot:prepend>
                    <v-avatar size="28" color="success" class="mr-2.5">
                      <v-icon size="15" color="white">mdi-account</v-icon>
                    </v-avatar>
                  </template>
                  <v-list-item-title class="text-body-2 font-weight-medium">{{ user.name }}</v-list-item-title>
                  <template v-slot:append>
                    <v-icon size="8" color="success">mdi-circle</v-icon>
                  </template>
                </v-list-item>
              </v-list>
              <div v-else class="text-medium-emphasis d-flex align-center justify-center py-6 text-caption">
                <v-icon icon="mdi-account-off-outline" size="18" class="mr-2"></v-icon>
                <span>{{ $t('no_users_online') || 'No users online' }}</span>
              </div>
            </v-card>
          </v-menu>

          <!-- Unresolved Issues Menu Button (SystemBar) -->
          <v-menu
            transition="scale-transition"
            :close-on-content-click="false"
            v-if="auth.is_auth"
            v-model="issuesMenuOpen"
            offset="8"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                v-bind="props"
                icon
                variant="text"
                size="32"
                :class="['dock-btn', recordIssues.unresolvedCount > 0 ? 'text-error' : 'text-medium-emphasis']"
                id="systembar-issues-btn"
              >
                <v-badge
                  v-if="recordIssues.unresolvedCount > 0"
                  :content="recordIssues.unresolvedCount > 99 ? '99+' : recordIssues.unresolvedCount"
                  color="error"
                  location="bottom end"
                  offset-x="2"
                  offset-y="2"
                >
                  <v-icon size="18" :class="{ 'ri-alert-icon-shake': recordIssues.unresolvedCount > 0 }">mdi-alert-circle</v-icon>
                </v-badge>
                <v-icon v-else size="18">mdi-alert-circle-outline</v-icon>
                <v-tooltip activator="parent" location="bottom">
                  {{ recordIssues.unresolvedCount > 0
                    ? $t('unresolved_issues_dock_tooltip', { count: recordIssues.unresolvedCount })
                    : $t('no_unresolved_issues') }}
                </v-tooltip>
              </v-btn>
            </template>

            <v-card
              class="dock-panel issues-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              min-width="380"
              max-width="440"
              rounded="xl"
              elevation="16"
            >
              <!-- Panel Header -->
              <div class="dock-panel-header d-flex align-center justify-space-between pa-3 border-b">
                <div class="d-flex align-center ga-2">
                  <v-icon size="20" color="error">mdi-alert-circle-outline</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('unresolved_issues_title') }}</span>
                  <v-chip v-if="recordIssues.unresolvedCount > 0" size="x-small" color="error" variant="flat" class="font-weight-bold">
                    {{ recordIssues.unresolvedCount }}
                  </v-chip>
                </div>
                <div class="d-flex align-center ga-1">
                  <v-btn
                    variant="text"
                    size="x-small"
                    color="primary"
                    class="text-none font-weight-bold"
                    @click="openFullIssuesDialog()"
                  >
                    <v-icon size="14" class="mr-1">mdi-open-in-new</v-icon>
                    {{ $t('view_all') || 'Tout afficher' }}
                  </v-btn>
                </div>
              </div>

              <!-- Module Breakdown Strip -->
              <div v-if="recordIssues.unresolvedCount > 0" class="px-3 py-2 d-flex align-center ga-1 border-b" style="background: rgba(128, 128, 128, 0.04);">
                <v-chip
                  v-if="recordIssues.byModule.Charge > 0"
                  size="x-small"
                  style="background: rgba(66, 165, 245, 0.15); color: #42A5F5; font-weight: 700;"
                  variant="flat"
                >
                  <v-icon start size="12">mdi-truck-delivery-outline</v-icon>
                  {{ recordIssues.byModule.Charge }} {{ $t('charges') }}
                </v-chip>
                <v-chip
                  v-if="recordIssues.byModule.Production > 0"
                  size="x-small"
                  style="background: rgba(0, 137, 123, 0.15); color: #00897B; font-weight: 700;"
                  variant="flat"
                >
                  <v-icon start size="12">mdi-factory</v-icon>
                  {{ recordIssues.byModule.Production }} {{ $t('productions') }}
                </v-chip>
                <v-chip
                  v-if="recordIssues.byModule.Shipping > 0"
                  size="x-small"
                  style="background: rgba(70, 67, 160, 0.15); color: #6c66bb; font-weight: 700;"
                  variant="flat"
                >
                  <v-icon start size="12">mdi-ship-wheel</v-icon>
                  {{ recordIssues.byModule.Shipping }} {{ $t('shippings') }}
                </v-chip>
              </div>

              <!-- Issues List (Scrollable) -->
              <div class="issues-dropdown-list pa-2" style="max-height: 380px; overflow-y: auto;">
                <div v-if="recordIssues.unresolvedIssues.length > 0">
                  <div
                    v-for="issue in recordIssues.unresolvedIssues.slice(0, 15)"
                    :key="'sys-issue-' + issue.id"
                    class="issues-dropdown-item pa-2.5 rounded-lg mb-2 border transition-swing"
                    :style="{ borderLeft: `4px solid ${getIssueModuleColor(issue.record_type)} !important` }"
                  >
                    <div class="d-flex align-center justify-space-between mb-1">
                      <div class="d-flex align-center ga-1.5">
                        <span class="text-caption font-weight-bold text-high-emphasis">
                          {{ issue.bon_reference || `${issue.record_type} #${issue.record_id}` }}
                        </span>
                      </div>
                      <v-chip size="x-small" color="error" variant="tonal" class="font-weight-bold">
                        {{ $t('issue_status_' + issue.status) }}
                      </v-chip>
                    </div>

                    <div class="text-caption text-medium-emphasis mb-1">
                      <v-icon size="12" class="mr-1">mdi-account-alert</v-icon>
                      <span>{{ issue.reporter?.name || '-' }}</span>
                      <span class="mx-1">•</span>
                      <span>{{ formatIssueTime(issue.created_at) }}</span>
                    </div>

                    <div class="text-caption text-high-emphasis pa-2 rounded mb-2" style="background: rgba(128, 128, 128, 0.08); white-space: pre-wrap;">
                      {{ issue.description }}
                    </div>

                    <div class="d-flex align-center justify-space-between pt-1">
                      <v-btn
                        size="x-small"
                        variant="text"
                        :color="getIssueModuleColor(issue.record_type)"
                        class="text-none"
                        @click="navigateToBonFromDropdown(issue)"
                      >
                        <v-icon size="13" class="mr-1">mdi-open-in-new</v-icon>
                        {{ $t('view_bon_details') }}
                      </v-btn>

                      <v-btn
                        size="x-small"
                        variant="flat"
                        color="success"
                        rounded
                        class="text-none font-weight-bold"
                        prepend-icon="mdi-check-decagram"
                        @click="resolveIssueFromDropdown(issue)"
                      >
                        {{ $t('resolve') }}
                      </v-btn>
                    </div>
                  </div>
                </div>

                <!-- Empty State -->
                <div v-else class="text-center py-6 text-medium-emphasis">
                  <v-icon size="36" color="success" class="mb-2">mdi-check-decagram-outline</v-icon>
                  <div class="text-caption font-weight-bold">{{ $t('no_unresolved_issues') }}</div>
                  <div class="text-caption text-disabled mt-0.5">{{ $t('no_unresolved_issues_desc') }}</div>
                </div>
              </div>

              <!-- Footer -->
              <div class="pa-2.5 border-t d-flex justify-center" style="background: rgba(128, 128, 128, 0.03);">
                <v-btn
                  block
                  variant="tonal"
                  color="primary"
                  size="small"
                  rounded="lg"
                  prepend-icon="mdi-format-list-checks"
                  class="text-none font-weight-bold"
                  @click="openFullIssuesDialog()"
                >
                  {{ $t('view_all_issues') }} ({{ recordIssues.unresolvedCount }})
                </v-btn>
              </div>
            </v-card>
          </v-menu>

          <!-- Due Settlement Alerts Menu Button (SystemBar) -->
          <v-menu
            transition="scale-transition"
            :close-on-content-click="false"
            v-if="auth.is_auth && canViewDueAlerts"
            v-model="dueAlertsMenuOpen"
            offset="8"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                v-bind="props"
                icon
                variant="text"
                size="32"
                :class="['dock-btn', dueInvoices.summary.total_count > 0 ? 'di-dock-active' : 'text-medium-emphasis']"
                :style="dueInvoices.summary.total_count > 0 ? { color: '#E65100' } : {}"
                id="systembar-due-alerts-btn"
              >
                <v-badge
                  v-if="dueInvoices.summary.total_count > 0"
                  :content="dueInvoices.summary.total_count > 99 ? '99+' : dueInvoices.summary.total_count"
                  :color="hasOverdueInvoices ? 'error' : '#E65100'"
                  location="bottom end"
                  offset-x="2"
                  offset-y="2"
                >
                  <v-icon size="18" :class="{ 'ri-alert-icon-shake': dueInvoices.summary.total_count > 0 }">mdi-calendar-alert</v-icon>
                </v-badge>
                <v-icon v-else size="18">mdi-calendar-check-outline</v-icon>
                <v-tooltip activator="parent" location="bottom">
                  {{ dueInvoices.summary.total_count > 0
                    ? $t('due_invoices_dock_tooltip', { count: dueInvoices.summary.total_count })
                    : $t('no_due_invoices') }}
                </v-tooltip>
              </v-btn>
            </template>

            <v-card
              class="dock-panel due-alerts-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              min-width="400"
              max-width="460"
              rounded="xl"
              elevation="16"
            >
              <!-- Panel Header -->
              <div class="dock-panel-header d-flex align-center justify-space-between pa-3 border-b">
                <div class="d-flex align-center ga-2">
                  <v-icon size="20" color="#E65100">mdi-calendar-alert</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('due_invoices_title') }}</span>
                  <v-chip
                    v-if="dueInvoices.summary.total_count > 0"
                    size="x-small"
                    :color="hasOverdueInvoices ? 'error' : '#E65100'"
                    variant="flat"
                    class="font-weight-bold text-white"
                  >
                    {{ dueInvoices.summary.total_count }}
                  </v-chip>
                </div>
                <div class="d-flex align-center ga-1">
                  <v-btn
                    icon
                    variant="text"
                    size="x-small"
                    color="#E65100"
                    :loading="dueInvoices.checking"
                    @click="dueInvoices.triggerManualCheck()"
                    :title="$t('check_due_alerts')"
                  >
                    <v-icon size="16">mdi-bell-check-outline</v-icon>
                  </v-btn>
                  <v-btn
                    variant="text"
                    size="x-small"
                    color="#E65100"
                    class="text-none font-weight-bold"
                    @click="openFullDueInvoicesDialog('all')"
                  >
                    <v-icon size="14" class="mr-1">mdi-open-in-new</v-icon>
                    {{ $t('view_all') }}
                  </v-btn>
                </div>
              </div>

              <!-- Module Breakdown Strip -->
              <div
                v-if="dueInvoices.summary.total_count > 0"
                class="px-3 py-2 d-flex align-center flex-wrap ga-1.5 border-b"
                style="background: rgba(128, 128, 128, 0.04);"
              >
                <v-chip
                  v-if="dueInvoices.summary.supplier_count > 0"
                  size="x-small"
                  style="background: rgba(230, 81, 0, 0.14); color: #E65100; font-weight: 700;"
                  variant="flat"
                  class="cursor-pointer"
                  @click="openFullDueInvoicesDialog('supplier')"
                >
                  <v-icon start size="12">mdi-file-document-outline</v-icon>
                  {{ dueInvoices.summary.supplier_count }} {{ $t('supplier_invoices') }}
                  • {{ main.formatDisplayNumber(dueInvoices.summary.supplier_total_remaining) }} {{ main.currency }}
                </v-chip>
                <v-chip
                  v-if="dueInvoices.summary.client_count > 0"
                  size="x-small"
                  style="background: rgba(0, 131, 143, 0.14); color: #00838F; font-weight: 700;"
                  variant="flat"
                  class="cursor-pointer"
                  @click="openFullDueInvoicesDialog('client')"
                >
                  <v-icon start size="12">mdi-receipt-text-outline</v-icon>
                  {{ dueInvoices.summary.client_count }} {{ $t('client_invoices') }}
                  • {{ main.formatDisplayNumber(dueInvoices.summary.client_total_remaining) }} {{ main.currency }}
                </v-chip>
              </div>

              <!-- Quick Due Invoices List -->
              <div class="issues-dropdown-list pa-2" style="max-height: 380px; overflow-y: auto;">
                <div v-if="dueInvoices.allDueInvoices.length > 0">
                  <div
                    v-for="inv in dueInvoices.allDueInvoices.slice(0, 10)"
                    :key="'sys-due-' + inv.kind + '-' + inv.id"
                    class="issues-dropdown-item pa-2.5 rounded-lg mb-2 border transition-swing"
                    :style="{ borderLeft: `4px solid ${inv.kind === 'supplier' ? '#E65100' : '#00838F'} !important` }"
                  >
                    <div class="d-flex align-center justify-space-between ga-2 mb-1">
                      <div class="d-flex align-center ga-1.5 min-w-0">
                        <v-icon size="14" :color="inv.kind === 'supplier' ? '#E65100' : '#00838F'">
                          {{ inv.kind === 'supplier' ? 'mdi-file-document-outline' : 'mdi-receipt-text-outline' }}
                        </v-icon>
                        <span class="text-caption font-weight-bold text-high-emphasis text-truncate">
                          {{ inv.trackingNumbers }}
                        </span>
                      </div>
                      <v-chip
                        size="x-small"
                        :color="inv.daysOverdue > 0 ? 'error' : 'warning'"
                        variant="tonal"
                        class="font-weight-bold flex-shrink-0"
                      >
                        {{ inv.daysOverdue > 0 ? $t('overdue_days', { days: inv.daysOverdue }) : $t('due_today') }}
                      </v-chip>
                    </div>

                    <div class="text-caption text-medium-emphasis d-flex align-center flex-wrap ga-2 mb-1">
                      <span class="font-weight-medium text-high-emphasis">{{ inv.partnerName }}</span>
                      <span v-if="inv.dueDate">• {{ main.formateDate(inv.dueDate) }}</span>
                      <v-chip
                        v-if="inv.rib"
                        size="x-small"
                        color="teal"
                        variant="tonal"
                        class="font-weight-medium"
                      >
                        RIB
                      </v-chip>
                      <v-chip
                        v-else
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        class="font-weight-medium"
                      >
                        {{ $t('rib_missing') }}
                      </v-chip>
                    </div>

                    <div class="d-flex align-center justify-space-between pt-1">
                      <span
                        class="text-caption font-weight-bold"
                        :style="{ color: inv.kind === 'supplier' ? '#E65100' : '#00838F' }"
                      >
                        {{ main.formatDisplayNumber(inv.remainingAmount) }} {{ main.currency }}
                      </span>

                      <div class="d-flex align-center ga-1">
                        <v-btn
                          size="x-small"
                          variant="text"
                          :color="inv.kind === 'supplier' ? '#E65100' : '#00838F'"
                          class="text-none"
                          @click="navigateToDueInvoice(inv)"
                        >
                          {{ $t('view_invoice') }}
                        </v-btn>
                        <v-btn
                          v-if="inv.kind === 'supplier' && (auth.hasPermission('supplier_invoices.create') || auth.hasPermission('supplier_invoices.settlement'))"
                          size="x-small"
                          variant="tonal"
                          color="#F57C00"
                          class="text-none font-weight-bold"
                          @click="createPaymentOrderFromDropdown(inv)"
                        >
                          {{ $t('payment_order_short') }}
                        </v-btn>
                        <v-btn
                          v-if="canSettleDueInvoice(inv)"
                          size="x-small"
                          variant="flat"
                          :color="inv.kind === 'supplier' ? '#E65100' : '#00838F'"
                          class="text-none font-weight-bold text-white"
                          @click="settleDueInvoiceFromDropdown(inv)"
                        >
                          {{ $t('settle') }}
                        </v-btn>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Empty State -->
                <div v-else class="text-center py-6 text-medium-emphasis">
                  <v-icon size="36" color="success" class="mb-2">mdi-check-decagram-outline</v-icon>
                  <div class="text-caption font-weight-bold">{{ $t('no_due_invoices') }}</div>
                  <div class="text-caption text-disabled mt-0.5">{{ $t('no_due_invoices_desc') }}</div>
                </div>
              </div>

              <!-- Footer -->
              <div class="pa-2.5 border-t d-flex justify-center" style="background: rgba(128, 128, 128, 0.03);">
                <v-btn
                  block
                  variant="tonal"
                  color="#E65100"
                  size="small"
                  rounded="lg"
                  prepend-icon="mdi-calendar-check-outline"
                  class="text-none font-weight-bold"
                  @click="openFullDueInvoicesDialog('all')"
                >
                  {{ $t('view_due_invoices') }} ({{ dueInvoices.summary.total_count }})
                </v-btn>
              </div>
            </v-card>
          </v-menu>

          <!-- Notification Bell Menu -->
          <v-menu
            transition="scale-transition"
            :close-on-content-click="false"
            v-if="auth.is_auth"
            v-model="notifMenuOpen"
            offset="8"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                v-bind="props"
                icon
                variant="text"
                size="32"
                class="dock-btn text-amber-darken-2"
                id="notification-bell-btn"
              >
                <v-badge
                  v-if="notifCenter.unreadCount > 0"
                  :content="notifCenter.unreadCount > 99 ? '99+' : notifCenter.unreadCount"
                  color="error"
                  location="bottom end"
                  offset-x="2"
                  offset-y="2"
                >
                  <v-icon size="18" class="notif-bell-ring">mdi-bell</v-icon>
                </v-badge>
                <v-icon v-else size="18">mdi-bell-outline</v-icon>
                <v-tooltip activator="parent" location="bottom">{{ $t('notifications') }}</v-tooltip>
              </v-btn>
            </template>
            <v-card
              class="dock-panel notif-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              min-width="380"
              max-width="420"
              rounded="xl"
              elevation="16"
            >
              <div class="dock-panel-header">
                <div class="d-flex align-center">
                  <v-icon size="18" color="amber-darken-2" class="mr-2">mdi-bell-ring-outline</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('notifications') }}</span>
                  <v-chip v-if="notifCenter.unreadCount > 0" size="x-small" color="error" variant="flat" class="ml-2 font-weight-bold">{{ notifCenter.unreadCount }}</v-chip>
                </div>
                <v-btn
                  v-if="notifCenter.unreadCount > 0"
                  variant="text"
                  size="x-small"
                  color="primary"
                  class="text-none ml-auto"
                  @click="notifCenter.markAllAsRead()"
                >
                  <v-icon size="14" class="mr-1">mdi-check-all</v-icon>
                  {{ $t('mark_all_as_read') }}
                </v-btn>
              </div>
              <v-divider></v-divider>

              <!-- Web Push Notification Status / Control Banner -->
              <div v-if="webPush.isSupported" class="webpush-bar px-3 py-2" :class="main.is_dark ? 'webpush-bar--dark' : 'webpush-bar--light'">
                <div class="d-flex align-center justify-space-between">
                  <div class="d-flex align-center ga-2">
                    <v-icon
                      size="18"
                      :color="webPush.isEnabled ? '#4CAF50' : webPush.isBlocked ? '#EF5350' : '#42A5F5'"
                    >
                      {{ webPush.isEnabled ? 'mdi-bell-check' : webPush.isBlocked ? 'mdi-bell-cancel' : 'mdi-bell-ring-outline' }}
                    </v-icon>
                    <div>
                      <div class="text-caption font-weight-bold d-flex align-center ga-1">
                        <span>{{ $t('web_push_notifications') }}</span>
                        <v-chip
                          size="x-small"
                          density="compact"
                          :color="webPush.isEnabled ? 'success' : webPush.isBlocked ? 'error' : '#7B1FA2'"
                          variant="tonal"
                          class="ml-1 font-weight-bold"
                        >
                          {{ webPush.isEnabled ? $t('active') : webPush.isBlocked ? $t('blocked') : $t('disabled') }}
                        </v-chip>
                      </div>
                      <div class="text-caption text-medium-emphasis" style="font-size: 10px !important; line-height: 1.2;">
                        <span v-if="webPush.isEnabled">
                          {{ webPush.deviceCount }} {{ $t('devices_registered') }}
                        </span>
                        <span v-else-if="webPush.isBlocked">
                          {{ $t('webpush_status_blocked') }}
                        </span>
                        <span v-else>
                          {{ $t('webpush_enable_prompt') }}
                        </span>
                      </div>
                    </div>
                  </div>

                  <div class="d-flex align-center ga-1">
                    <!-- Test Button (when enabled) -->
                    <v-btn
                      v-if="webPush.isEnabled"
                      size="x-small"
                      variant="tonal"
                      color="primary"
                      class="text-none font-weight-medium"
                      :loading="webPush.loading"
                      @click="webPush.sendTestNotification()"
                      id="webpush-test-btn"
                    >
                      <v-icon size="13" class="mr-1">mdi-bell-ring</v-icon>
                      {{ $t('test_push') }}
                    </v-btn>

                    <!-- Enable Button (when default) -->
                    <v-btn
                      v-if="webPush.needsPermission"
                      size="x-small"
                      variant="flat"
                      color="#42A5F5"
                      class="text-none font-weight-bold"
                      :loading="webPush.loading"
                      @click="webPush.subscribe()"
                      id="webpush-enable-btn"
                    >
                      <v-icon size="13" class="mr-1">mdi-plus</v-icon>
                      {{ $t('enable') }}
                    </v-btn>

                    <!-- Toggle Switch if granted -->
                    <v-btn
                      v-if="webPush.permission === 'granted'"
                      size="x-small"
                      icon
                      variant="text"
                      :color="webPush.isSubscribed ? 'error' : 'success'"
                      :title="webPush.isSubscribed ? $t('disable') : $t('enable')"
                      @click="webPush.isSubscribed ? webPush.unsubscribe() : webPush.subscribe()"
                    >
                      <v-icon size="16">{{ webPush.isSubscribed ? 'mdi-bell-off-outline' : 'mdi-bell-plus-outline' }}</v-icon>
                    </v-btn>
                  </div>
                </div>
              </div>
              <v-divider></v-divider>

              <div class="notif-list" v-if="notifCenter.notifications.length > 0">
                <div
                  v-for="notif in notifCenter.notifications.slice(0, 30)"
                  :key="notif.id"
                  class="notif-item"
                  :class="{ 'notif-item--unread': !notif.read_at }"
                  @click="onNotifClick(notif)"
                >
                  <div class="notif-item-icon" :style="{ background: (notif.data?.color || notifCenter.getColorForModule(notif.type)) + '18' }">
                    <v-icon size="17" :color="notif.data?.color || notifCenter.getColorForModule(notif.type)">{{ notifCenter.getIconForModule(notif.type) }}</v-icon>
                  </div>
                  <div class="notif-item-body">
                    <div class="notif-item-title">
                      <strong>{{ notif.actor_name || $t('system') }}</strong>
                      {{ notif.data?.is_bulk_summary ? $t('bulk_updated_label') : getNotifActionText(notif.action) }}
                      <v-chip size="x-small" :color="notif.data?.color || notifCenter.getColorForModule(notif.type)" variant="tonal" class="ml-1">{{ $t(notifCenter.getI18nKeyForModule(notif.type)) }}</v-chip>
                      <v-chip
                        v-if="notif.type === 'RapportANouveau' && notif.data?.label"
                        size="x-small"
                        variant="flat"
                        class="ml-1 font-weight-bold text-white"
                        :style="{ backgroundColor: notif.data.color || (notif.data.mode === 'manual' ? '#7B1FA2' : '#2E7D32') }"
                      >
                        {{ notif.data.label }}
                      </v-chip>
                      <v-chip
                        v-if="notif.type === 'RapportANouveau' && notif.data?.year"
                        size="x-small"
                        variant="outlined"
                        color="grey"
                        class="ml-1 font-weight-bold"
                      >
                        {{ notif.data.year }}
                      </v-chip>
                    </div>
                    <div
                      v-if="notif.data && notif.data.is_bulk_summary"
                      class="notif-item-details d-flex align-center flex-wrap ga-1.5 mt-1"
                    >
                      <v-chip
                        size="x-small"
                        :color="notifCenter.getColorForModule(notif.type)"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="11">mdi-layers-edit</v-icon>
                        {{ $t('bulk_summary_records_chip', { count: Number(notif.data.updated_count ?? (notif.data.updated_ids?.length || 0)) }) }}
                      </v-chip>
                      <v-chip
                        v-if="Number(notif.data.detail_updated_count || 0) > 0"
                        size="x-small"
                        color="success"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ $t('bulk_summary_details_updated_chip', { count: Number(notif.data.detail_updated_count) }) }}
                      </v-chip>
                      <v-chip
                        v-if="Number(notif.data.detail_added_count || 0) > 0"
                        size="x-small"
                        color="success"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ $t('bulk_summary_details_added_chip', { count: Number(notif.data.detail_added_count) }) }}
                      </v-chip>
                      <v-chip
                        v-if="notif.data.warehouse_touched"
                        size="x-small"
                        color="#a21ee5"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="11">mdi-warehouse</v-icon>
                        {{ $t('bulk_warehouse_synced') }}
                      </v-chip>
                      <span
                        v-for="fieldKey in (notif.data.changed_fields || []).slice(0, 4)"
                        :key="fieldKey"
                        class="notif-detail-pill"
                      >
                        {{ formatNotifBulkField(fieldKey) }}
                      </span>
                      <span
                        v-if="(notif.data.changed_fields || []).length > 4"
                        class="notif-detail-pill"
                      >
                        +{{ notif.data.changed_fields.length - 4 }}
                      </span>
                    </div>
                    <div
                      v-else-if="hasRichNotifDetails(notif)"
                      class="notif-item-details d-flex align-center flex-wrap ga-1.5 mt-1"
                    >
                      <template v-if="notif.type === 'charge_reminder' || notif.type === 'ChargeReminder'">
                        <v-chip
                          v-if="notif.data?.metric"
                          size="x-small"
                          color="#42A5F5"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ $t(`charge_reminder_metric_${notif.data.metric}`) }}
                        </v-chip>
                        <span v-if="getNotifRef(notif)" class="notif-detail-pill">
                          <v-icon size="11" class="mr-0.5" color="#42A5F5">mdi-truck-delivery-outline</v-icon>{{ getNotifRef(notif) }}
                        </span>
                        <span v-if="notif.data?.threshold_value !== undefined && notif.data?.threshold_value !== null" class="notif-detail-pill">
                          {{ notif.data?.operator || '>=' }} {{ formatChargeReminderNotifVal(notif.data.threshold_value, notif.data?.unit, notif.data?.metric) }}
                        </span>
                        <span
                          v-if="notif.data?.triggered_value !== undefined || notif.data?.actual_value !== undefined || notif.data?.current_value !== undefined"
                          class="notif-detail-pill font-weight-bold"
                          style="color: #42A5F5;"
                        >
                          {{ formatChargeReminderNotifVal(notif.data?.triggered_value ?? notif.data?.actual_value ?? notif.data?.current_value, notif.data?.unit, notif.data?.metric) }}
                        </span>
                      </template>
                      <template v-else>
                      <span v-if="getNotifRef(notif)" class="notif-detail-pill">
                        <v-icon size="11" class="mr-0.5">mdi-file-document-outline</v-icon>{{ getNotifRef(notif) }}
                      </span>
                      <span v-if="getNotifPartner(notif)" class="notif-detail-pill">
                        <v-icon size="11" class="mr-0.5">mdi-domain</v-icon>{{ getNotifPartner(notif) }}
                      </span>
                      <span
                        v-if="getNotifAmount(notif) !== null"
                        class="notif-detail-pill font-weight-bold"
                        :style="{ color: notifCenter.getColorForModule(notif.type) }"
                      >
                        {{ main.formatDisplayNumber(getNotifAmount(notif)) }} {{ notif.data?.currency || main.currency }}
                      </span>
                      <v-chip
                        v-if="notif.data && notif.data.days_overdue > 0"
                        size="x-small"
                        color="error"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ $t('overdue_days', { days: notif.data.days_overdue }) }}
                      </v-chip>
                      <v-chip
                        v-else-if="notif.type === 'SupplierInvoiceDue' || notif.type === 'ClientInvoiceDue'"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ $t('due_today') }}
                      </v-chip>
                      <v-chip
                        v-if="notif.type === 'SupplierPaymentOrder' && notif.data && notif.data.status"
                        size="x-small"
                        color="#E65100"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ $t('payment_order_status_' + notif.data.status) }}
                      </v-chip>
                      </template>
                    </div>
                    <div class="notif-item-meta">
                      <span v-if="notif.data && notif.data.due_date" class="mr-2">
                        <v-icon size="10" class="mr-1">mdi-calendar-clock</v-icon>{{ main.formateDate(notif.data.due_date) }}
                      </span>
                      <span v-else-if="notif.data && notif.data.tracking" class="mr-2">
                        <v-icon size="10" class="mr-1">mdi-barcode</v-icon>{{ notif.data.tracking }}
                      </span>
                      <span v-if="notif.data && (notif.data.partner_rib || notif.data.beneficiary_rib)" class="mr-2">
                        <v-icon size="10" class="mr-1">mdi-bank-outline</v-icon>{{ notif.data.partner_rib || notif.data.beneficiary_rib }}
                      </span>
                      <span class="notif-time">
                        <v-icon size="10" class="mr-1">mdi-clock-outline</v-icon>
                        {{ notifCenter.getRelativeTime(notif.created_at, $t) }}
                      </span>
                    </div>
                  </div>
                  <div v-if="!notif.read_at" class="notif-unread-dot"></div>
                </div>
              </div>

              <div v-else class="d-flex flex-column align-center justify-center py-8" style="opacity:.6">
                <v-icon size="40" color="amber-darken-2" class="mb-2">mdi-bell-sleep-outline</v-icon>
                <span class="text-caption font-weight-medium">{{ $t('no_notifications') }}</span>
              </div>

              <v-progress-linear v-if="notifCenter.loading" indeterminate color="amber-darken-2" height="2"></v-progress-linear>
            </v-card>
          </v-menu>

          <!-- Language Selector -->
          <v-menu
            transition="scale-transition"
            :close-on-content-click="true"
            offset="8"
          >
            <template v-slot:activator="{ props }">
              <v-btn
                v-bind="props"
                variant="text"
                size="32"
                class="dock-btn lang-btn"
              >
                <img :src="currentLangFlag" class="dock-flag-img" :alt="main.lang ? main.lang.code : 'lang'" />
                <v-tooltip activator="parent" location="bottom">{{ $t('language') || 'Language' }}</v-tooltip>
              </v-btn>
            </template>
            <v-card
              class="dock-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              rounded="xl"
              elevation="16"
              min-width="200"
            >
              <div class="dock-panel-header">
                <v-icon size="17" class="mr-2" color="primary">mdi-translate</v-icon>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('language') || 'Language' }}</span>
              </div>
              <v-divider></v-divider>
              <div class="lang-dropdown-list pa-2">
                <button
                  v-for="langItem in main.langs"
                  :key="langItem.id + langItem.code"
                  @click="changeLanguage(langItem)"
                  :class="['lang-option', { 'lang-option-active': main.lang && main.lang.code === langItem.code }]"
                >
                  <img :src="getLangFlag(langItem.code)" class="lang-option-flag" :alt="langItem.code" />
                  <div class="lang-option-info">
                    <span class="lang-option-name">{{ getLangName(langItem.code) }}</span>
                    <span class="lang-option-code">{{ langItem.code.toUpperCase() }}</span>
                  </div>
                  <v-icon
                    v-if="main.lang && main.lang.code === langItem.code"
                    size="16"
                    color="primary"
                    class="lang-option-check"
                  >mdi-check-circle</v-icon>
                </button>
              </div>
            </v-card>
          </v-menu>

          <!-- Theme Toggle (Dark / Light) -->
          <v-btn
            icon
            variant="text"
            size="32"
            class="dock-btn theme-toggle-btn"
            :class="main.is_dark ? 'text-amber' : 'text-indigo-darken-1'"
            @click="main.toggleTheme()"
          >
            <v-icon size="18" :class="{ 'theme-icon-rotate': main.is_dark }">
              {{ main.is_dark ? 'mdi-white-balance-sunny' : 'mdi-weather-night' }}
            </v-icon>
            <v-tooltip activator="parent" location="bottom">
              {{ main.is_dark ? ($t('light_mode') || 'Light Mode') : ($t('dark_mode') || 'Dark Mode') }}
            </v-tooltip>
          </v-btn>

          <!-- App Version Pill Button -->
          <v-btn
            variant="text"
            size="small"
            class="dock-btn version-dock-btn px-2 d-none d-sm-inline-flex"
            @click="aboutDialogOpen = true"
            id="systembar-version-btn"
          >
            <v-chip size="x-small" color="primary" variant="tonal" class="font-weight-bold cursor-pointer">
              v{{ main.app_version }}
            </v-chip>
            <v-tooltip activator="parent" location="bottom">
              <div class="font-weight-bold">Jupiter ERP v{{ main.app_version }} (Build {{ main.app_build }})</div>
              <div class="text-caption" style="opacity: 0.8">{{ $t('click_for_system_info') }}</div>
            </v-tooltip>
          </v-btn>

          <!-- User Profile Menu -->
          <v-menu
            v-if="auth.is_auth"
            transition="scale-transition"
            offset="8"
          >
            <template v-slot:activator="{ props }">
              <button
                v-bind="props"
                type="button"
                class="user-profile-trigger"
                :class="main.is_dark ? 'user-trigger-dark' : 'user-trigger-light'"
              >
                <v-avatar size="26" class="user-trigger-avatar">
                  <v-icon size="16" color="white">mdi-account</v-icon>
                </v-avatar>
                <span class="user-trigger-name d-none d-md-inline">{{ auth.user?.name?.split(' ')[0] || 'User' }}</span>
                <v-icon size="14" class="user-trigger-arrow text-medium-emphasis">mdi-chevron-down</v-icon>
              </button>
            </template>
            <v-card
              class="dock-panel user-menu-panel"
              :class="main.is_dark ? 'panel-dark' : 'panel-light'"
              min-width="240"
              rounded="xl"
              elevation="16"
            >
              <div class="user-menu-header pa-4">
                <v-avatar size="44" class="user-menu-avatar mb-2">
                  <v-icon size="24" color="white">mdi-account</v-icon>
                </v-avatar>
                <div class="text-subtitle-2 font-weight-bold text-truncate">{{ auth.user?.name }}</div>
                <div class="text-caption text-medium-emphasis text-truncate">{{ auth.user?.email }}</div>
                <v-chip size="x-small" color="primary" variant="tonal" class="mt-2 font-weight-medium">
                  {{ auth.user?.role?.name || 'Administrator' }}
                </v-chip>
              </div>

              <v-divider></v-divider>

              <v-list density="compact" class="pa-2">
                <v-list-item
                  rounded="lg"
                  prepend-icon="mdi-account-circle-outline"
                  :title="t('my_profile')"
                  :to="{ name: 'profile_settings' }"
                ></v-list-item>
                <v-list-item
                  v-if="auth.isAdmin"
                  rounded="lg"
                  prepend-icon="mdi-shield-account-outline"
                  :title="$t('user_management')"
                  :to="{ name: 'admin_users' }"
                ></v-list-item>
                <v-list-item
                  rounded="lg"
                  prepend-icon="mdi-information-outline"
                  :title="$t('about_jupiter')"
                  @click="aboutDialogOpen = true"
                >
                  <template #append>
                    <v-chip size="x-small" color="primary" variant="tonal" class="font-weight-bold">
                      v{{ main.app_version }}
                    </v-chip>
                  </template>
                </v-list-item>
                <v-divider class="my-1"></v-divider>
                <v-list-item
                  rounded="lg"
                  prepend-icon="mdi-logout-variant"
                  :title="$t('logout') || 'Logout'"
                  class="text-error"
                  @click="handleLogout"
                ></v-list-item>
              </v-list>
            </v-card>
          </v-menu>
        </div>
      </div>
    </div>

    <!-- Command Palette Dialog -->
    <CommandPalette v-model="commandPaletteOpen" />

    <!-- About Application Dialog -->
    <AboutAppDialog v-model="aboutDialogOpen" />
  </v-app-bar>
</template>

<script>
import axios from 'axios';
import { useDashboardWaiter } from '@/stores/DashboardWaiter';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useOnlineUsers } from '@/stores/OnlineUsers';
import { useNotificationCenter } from '@/stores/NotificationCenter';
import { useCompanySettings } from '@/stores/CompanySettings';
import { usePwa } from '@/stores/pwa';
import { useNavigationHistory } from '@/stores/NavigationHistory';
import { useWebPush } from '@/stores/WebPush';
import { useRecordIssues } from '@/stores/RecordIssues';
import { useDueInvoices } from '@/stores/DueInvoices';
import { getRouteMetadata } from '@/utils/routeMetadata';
import annyang from 'annyang';
import CommandPalette from '@/components/schema/CommandPalette.vue';
import AboutAppDialog from '@/components/schema/AboutAppDialog.vue';

export default {
  name: 'SystemBar',
  components: {
    CommandPalette,
    AboutAppDialog
  },
  data() {
    return {
      aboutDialogOpen: false,
      notifMenuOpen: false,
      issuesMenuOpen: false,
      dueAlertsMenuOpen: false,
      commandPaletteOpen: false,
      historyTab: 'recents',
      historySearchQuery: '',
    };
  },
  computed: {
    dashboard_waiter() { return useDashboardWaiter(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    _online() { return useOnlineUsers(); },
    recordIssues() { return useRecordIssues(); },
    dueInvoices() { return useDueInvoices(); },
    notifCenter() { return useNotificationCenter(); },
    canViewDueAlerts() {
      return (
        this.auth.hasPermission('supplier_invoices.view') ||
        this.auth.hasPermission('supplier_invoices.settlement') ||
        this.auth.hasPermission('client_invoices.view') ||
        this.auth.hasPermission('client_invoices.settlement')
      );
    },
    hasOverdueInvoices() {
      const s = this.dueInvoices.summary || {};
      return (s.supplier_overdue_count || 0) + (s.client_overdue_count || 0) > 0;
    },
    webPush() { return useWebPush(); },
    pwa() { return usePwa(); },
    navHistory() {
      try {
        const h = useNavigationHistory();
        return h || {
          canGoBack: false,
          canGoForward: false,
          historyMenuOpen: false,
          recentPages: [],
          stack: [],
          pinnedPages: [],
          currentPage: null,
          previousPage: null,
          nextPage: null,
          goBack() {},
          goForward() {},
          init() {},
          clearHistory() {}
        };
      } catch (e) {
        return {
          canGoBack: false,
          canGoForward: false,
          historyMenuOpen: false,
          recentPages: [],
          stack: [],
          pinnedPages: [],
          currentPage: null,
          previousPage: null,
          nextPage: null,
          goBack() {},
          goForward() {},
          init() {},
          clearHistory() {}
        };
      }
    },
    lang() { return this.main.lang?.code || 'en'; },

    currentLangFlag() {
      if (!this.main.lang) return 'https://flagcdn.com/24x18/gb.png';
      return this.getLangFlag(this.main.lang.code);
    },
    miniLogoUrl() {
      const cs = useCompanySettings();
      if (cs.settings?.logo_invoice_body_url) return cs.settings.logo_invoice_body_url;
      return new URL('/images/jupiter-logo.png', window.location.origin).href;
    },
    currentContext() {
      return getRouteMetadata(this.$route);
    },
    filteredRecentPages() {
      const list = this.navHistory.recentPages || [];
      if (!this.historySearchQuery) return list;
      const q = this.historySearchQuery.toLowerCase().trim();
      return list.filter(p =>
        (p.title || '').toLowerCase().includes(q) ||
        (p.section || '').toLowerCase().includes(q) ||
        (p.fullPath || '').toLowerCase().includes(q)
      );
    },
    contextStyle() {
      if (!this.currentContext) return {};
      const c = this.currentContext.color;
      return {
        backgroundColor: this.hexToRgba(c, 0.08),
        borderColor: this.hexToRgba(c, 0.22),
      };
    }
  },
  methods: {
    toggleSidebar() {
      if (typeof this.main.toggleSidebar === 'function') {
        this.main.toggleSidebar();
      } else {
        this.main.sidebar_mini = !this.main.sidebar_mini;
      }
    },
    t(key) {
      const fallbacks = {
        core_analytics: this.lang === 'es' ? 'Analítica e IA' : this.lang === 'fr' ? 'Analytique et IA' : 'Analytics & AI',
        operations_logistics: this.lang === 'es' ? 'Operaciones y Logística' : this.lang === 'fr' ? 'Opérations et Logistique' : 'Operations & Logistics',
        human_resources: this.lang === 'es' ? 'Recursos Humanos' : this.lang === 'fr' ? 'Ressources Humaines' : 'Human Resources',
        billing_finance: this.lang === 'es' ? 'Facturación y Finanzas' : this.lang === 'fr' ? 'Facturation et Finances' : 'Billing & Finance',
        system_administration: this.lang === 'es' ? 'Sistema y Ajustes' : this.lang === 'fr' ? 'Système et Paramètres' : 'System & Settings',
        search_placeholder: this.lang === 'es' ? 'Búsqueda rápida o pulsa Ctrl+K...' : this.lang === 'fr' ? 'Recherche rapide ou Ctrl+K...' : 'Quick search or press Ctrl+K...',
        collapse_sidebar: this.lang === 'es' ? 'Colapsar barra lateral' : this.lang === 'fr' ? 'Réduire la barre latérale' : 'Collapse sidebar',
        expand_sidebar: this.lang === 'es' ? 'Expandir barra lateral' : this.lang === 'fr' ? 'Agrandir la barre latérale' : 'Expand sidebar',
        my_profile: this.lang === 'es' ? 'Mi Perfil' : this.lang === 'fr' ? 'Mon Profil' : 'My Profile',
        home: this.lang === 'es' ? 'Inicio' : this.lang === 'fr' ? 'Accueil' : 'Home',
        main_dashboard: this.$t('main_dashboard'),
        jupiter_dashboard: this.$t('jupiter_dashboard'),
        user_statistics: this.$t('user_statistics'),
      };

      if (this.$te && this.$te(key)) {
        const val = this.$t(key);
        if (val && val !== key) return val;
      }
      return fallbacks[key] || this.$t(key);
    },
    hexToRgba(hex, alpha = 1) {
      if (!hex || typeof hex !== 'string') return `rgba(25, 118, 210, ${alpha})`;
      if (hex.startsWith('rgb')) return hex;
      let clean = hex.replace('#', '');
      if (clean.length === 3) clean = clean.split('').map(x => x + x).join('');
      if (clean.length !== 6) return `rgba(25, 118, 210, ${alpha})`;
      const num = parseInt(clean, 16);
      const r = (num >> 16) & 255;
      const g = (num >> 8) & 255;
      const b = num & 255;
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },
    getLangFlag(code) {
      const flags = {
        en: 'https://flagcdn.com/24x18/gb.png',
        fr: 'https://flagcdn.com/24x18/fr.png',
        es: 'https://flagcdn.com/24x18/es.png',
        ar: 'https://flagcdn.com/24x18/ma.png',
      };
      return flags[code] || 'https://flagcdn.com/24x18/gb.png';
    },
    getLangName(code) {
      const names = {
        en: this.$t('english'),
        fr: this.$t('french'),
        es: this.$t('spanish'),
      };
      return names[code] || code;
    },
    changeLanguage(langItem) {
      localStorage.setItem('language', langItem.code);
      this.$vuetify.locale.current = langItem.code;
      this.$i18n.locale = langItem.code;
      annyang.setLanguage(langItem.annyang);
      this.main.lang = langItem;
      this.navHistory?.refreshMetadata?.();
    },
    getNotifActionText(action) {
      const map = {
        created: this.$t('created').toLowerCase(),
        updated: this.$t('updated').toLowerCase(),
        deleted: this.$t('deleted').toLowerCase(),
        threshold_reached: this.$t('charge_reminder_action_threshold_reached').toLowerCase(),
        triggered: this.$t('charge_reminder_action_threshold_reached').toLowerCase(),
        overdue: this.$t('overdue').toLowerCase(),
        due_today: this.$t('due_today').toLowerCase(),
        sent_to_bank: this.$t('payment_order_status_sent_to_bank').toLowerCase(),
        executed: this.$t('payment_order_status_executed').toLowerCase(),
        approved: this.$t('payment_order_status_approved').toLowerCase(),
        cancelled: this.$t('payment_order_status_cancelled').toLowerCase(),
      };
      return map[action] || action;
    },
    hasRichNotifDetails(notif) {
      const d = notif?.data;
      if (!d || typeof d !== 'object') return false;
      if (d.redacted || notif.permission_denied) return false;
      return Boolean(
        d.is_bulk_summary ||
        this.getNotifRef(notif) ||
        this.getNotifPartner(notif) ||
        this.getNotifAmount(notif) !== null ||
        notif.type === 'SupplierInvoiceDue' ||
        notif.type === 'ClientInvoiceDue' ||
        notif.type === 'SupplierPaymentOrder' ||
        notif.type === 'RapportANouveau' ||
        notif.type === 'charge_reminder' ||
        notif.type === 'ChargeReminder'
      );
    },
    formatNotifBulkField(fieldKey) {
      const map = {
        date: 'date',
        charge_category_id: 'category',
        production_category_id: 'category',
        shipping_category_id: 'category',
        supplier_id: 'supplier',
        supplier_ids: 'suppliers',
        client_id: 'client',
        client_ids: 'clients',
        fishery_id: 'fishery',
        fishery_ids: 'fisheries',
        ship_id: 'ship',
        ship_ids: 'ships',
        origin_id: 'origin',
        truck_ids: 'trucks',
        reception_tracking_number: 'reception_tracking_number',
        tracking_numbers: 'tracking_numbers',
        tracking_number: 'tracking_number',
        production_tracking_number: 'production_tracking_number',
        production_tracking_numbers: 'production_tracking_numbers',
        shipping_tracking_number: 'shipping_tracking_number',
        direction: 'direction',
        production_type: 'production_type',
        charge_id: 'charge',
        tva_rate: 'tva_rate',
        description: 'description',
        observation: 'observation',
        allow_invoice: 'allow_invoice',
        detail_category_id: 'detail_category',
        stockable_type: 'bulk_article_kind',
        stockable_id: 'article',
        article_description: 'article_description',
        package_type_id: 'package_type',
        nbr_box: 'nbr_boxes',
        weight: 'weight',
        weight_invoice: 'weight_invoice',
        unit_price: 'unit_price',
        total_price: 'total_price',
        warehouse_id: 'warehouse',
        warehouse_operation: 'warehouse_operation',
        truck_id: 'truck',
        recalculate_prices: 'bulk_recalculate_prices',
      };
      const key = map[fieldKey];
      return key ? this.$t(key) : fieldKey;
    },
    getNotifRef(notif) {
      const d = notif?.data || {};
      if (notif?.type === 'charge_reminder' || notif?.type === 'ChargeReminder') {
        if (d.charge_label) return d.charge_label;
        if (d.charge_number) return d.charge_number;
        const cid = d.triggered_charge_id || d.charge_id;
        return cid ? `#${cid}` : '';
      }
      if (d.order_number) return d.order_number;
      if (d.tracking) return d.tracking;
      if (d.tracking_number) return d.tracking_number;
      if (Array.isArray(d.tracking_numbers) && d.tracking_numbers.length) {
        if (d.is_bulk_summary && d.tracking_numbers.length > 3) {
          return `${d.tracking_numbers.slice(0, 3).join(', ')} (+${d.tracking_numbers.length - 3})`;
        }
        return d.tracking_numbers.join(', ');
      }
      if (d.invoice_reference) return d.invoice_reference;
      return '';
    },
    getNotifPartner(notif) {
      const d = notif?.data || {};
      return d.partner_name || d.beneficiary_name || d.supplier_name || d.client_name || d.supplier || '';
    },
    getNotifAmount(notif) {
      if (notif?.type === 'charge_reminder' || notif?.type === 'ChargeReminder') return null;
      const d = notif?.data || {};
      const val = d.remaining_amount ?? d.effective_amount ?? d.total_amount ?? d.total_ttc ?? d.price ?? d.total_price ?? null;
      return val !== null && val !== undefined && val !== '' ? Number(val) : null;
    },
    formatChargeReminderNotifVal(val, unit, metric) {
      if (val === null || val === undefined || val === '' || Number.isNaN(Number(val))) {
        return '—';
      }
      const unitStr = (unit === 'kg' || unit === 'Kg' || metric === 'total_weight') ? 'Kg' : (unit || 'MAD');
      return `${this.main.formatDisplayNumber(Number(val))} ${unitStr}`;
    },
    async onNotifClick(notif) {
      if (!notif) return;
      let targetNotif = notif;

      if (notif.type === 'charge_reminder' || notif.type === 'ChargeReminder') {
        try {
          let checkId = notif.id;
          if (String(checkId).startsWith('rt_')) {
            const listRes = await axios.get('/api/notifications', { params: { per_page: 15, page: 1 } });
            const dbMatch = (listRes.data?.data || []).find((n) =>
              (n.type === 'charge_reminder' || n.type === 'ChargeReminder') &&
              Number(n.record_id || 0) === Number(notif.record_id || 0)
            );
            if (dbMatch?.id) {
              checkId = dbMatch.id;
            }
          }

          if (!String(checkId).startsWith('rt_')) {
            const res = await axios.get(`/api/notifications/${encodeURIComponent(checkId)}`);
            if (res?.data?.notification) {
              targetNotif = res.data.notification;
            }
          } else {
            // Fallback strict server permission verification when synthetic WS ID had no persisted notification row yet
            await axios.get('/api/charge-reminders', { params: { status: 'active' } });
          }
        } catch (err) {
          if (err?.response?.status === 403 || err?.response?.status === 404) {
            this.notifMenuOpen = false;
            this.main.add_snackbar({
              show: true,
              message: err.response?.data?.message || this.$t('charge_reminder_notification_forbidden'),
              color: 'error',
            });
            this.notifCenter.fetchNotifications(1);
            this.notifCenter.fetchUnreadCount();
            return;
          }
        }
      }

      if (!targetNotif.read_at) {
        this.notifCenter.markAsRead(targetNotif.id);
      }
      const route = this.notifCenter.getRouteForNotification(targetNotif);
      if (route) {
        this.notifMenuOpen = false;
        this.$router.push(route).catch(() => {});
      }
    },
    formatDockTime(iso) {
      if (!iso) return '-';
      try {
        const d = new Date(iso);
        if (Number.isNaN(d.getTime())) return String(iso);
        return d.toLocaleTimeString(this.lang || undefined, {
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
        });
      } catch (_) {
        return String(iso);
      }
    },
    async handleLogout() {
      await this.auth.logout();
      this.$router.push({ name: 'login' }).catch(() => {});
    },
    navigateToSibling(sib) {
      if (!sib || !sib.name) return;
      const target = sib.query ? { name: sib.name, query: sib.query } : { name: sib.name };
      this.$router.push(target).catch(() => {});
    },
    isCurrentPage(item) {
      if (!item) return false;
      const curPath = this.$route?.fullPath || this.$route?.path;
      return Boolean(curPath && item.fullPath === curPath);
    },
    getIssueModuleColor(type) {
      switch (type) {
        case 'Charge':
          return '#42A5F5';
        case 'Production':
          return '#00897B';
        case 'Shipping':
          return '#4643a0';
        default:
          return '#1565C0';
      }
    },
    formatIssueTime(dateStr) {
      if (!dateStr) return '';
      try {
        return this.notifCenter.getRelativeTime(dateStr, this.$t);
      } catch (e) {
        return dateStr;
      }
    },
    openFullIssuesDialog() {
      this.issuesMenuOpen = false;
      this.recordIssues.openIssuesDialog();
    },
    navigateToBonFromDropdown(issue) {
      this.issuesMenuOpen = false;
      const type = issue.record_type;
      const id = issue.record_id;
      if (type === 'Charge') {
        this.$router.push({ name: 'view_charge', params: { id } });
      } else if (type === 'Production') {
        this.$router.push({ name: 'view_production', params: { id } });
      } else if (type === 'Shipping') {
        this.$router.push({ name: 'view_shipping', params: { id } });
      }
    },
    resolveIssueFromDropdown(issue) {
      this.issuesMenuOpen = false;
      this.recordIssues.promptResolve(issue);
    },
    openFullDueInvoicesDialog(tab = 'all') {
      this.dueAlertsMenuOpen = false;
      this.dueInvoices.openDialog(tab);
    },
    canSettleDueInvoice(inv) {
      return inv.kind === 'supplier'
        ? this.auth.hasPermission('supplier_invoices.settlement')
        : this.auth.hasPermission('client_invoices.settlement');
    },
    navigateToDueInvoice(inv) {
      this.dueAlertsMenuOpen = false;
      const routeName = inv.kind === 'supplier' ? 'view_supplier_invoice' : 'view_client_invoice';
      this.$router.push({ name: routeName, query: { ids: [inv.id] } }).catch(() => {});
    },
    createPaymentOrderFromDropdown(inv) {
      this.dueAlertsMenuOpen = false;
      this.$router.push({
        name: 'list_supplier_invoice',
        query: { createPaymentOrderFor: inv.id },
      }).catch(() => {});
    },
    settleDueInvoiceFromDropdown(inv) {
      this.dueAlertsMenuOpen = false;
      if (inv.kind === 'supplier') {
        this.$router.push({
          name: 'supplier_settlement',
          query: inv.partnerId ? { supplier_id: inv.partnerId, invoice_id: inv.id } : {},
        }).catch(() => {});
      } else {
        this.$router.push({
          name: 'client_settlement',
          query: inv.partnerId ? { client_id: inv.partnerId, invoice_id: inv.id } : {},
        }).catch(() => {});
      }
    }
  },
  watch: {
    // Fix: SystemBar stays mounted during SPA login/logout (never re-mounts).
    // Watch auth.is_auth with immediate:true so WebSocket Echo channels open the
    // moment the user logs in without a page reload, and cleanly disconnect on logout.
    'auth.is_auth': {
      immediate: true,
      handler(isAuth) {
        if (isAuth) {
          // Connect WebSocket (idempotent — OnlineUsers.connect() guards _connected)
          this._online.connect();
          // Init notification center, web push, record issues, and due settlement alerts for the new session
          try { this.notifCenter.init(); } catch (_) {}
          try { this.webPush.init(); } catch (_) {}
          try { this.recordIssues.checkOnAppAccess(); } catch (_) {}
          try { this.dueInvoices.checkOnAppAccess(); } catch (_) {}
        } else {
          // Disconnect Echo when logged out (also fires on cold load before auth resolves)
          this._online.disconnect();
          try { this.dueInvoices.resetOnLogout(); } catch (_) {}
        }
      }
    }
  },
  mounted() {
    this.navHistory.init(this.$router);
    // NOTE: WebSocket connect/init is now handled by the 'auth.is_auth' watcher above
    // (with immediate:true) so it fires both on cold mount AND on SPA login/logout.
  },
  beforeUnmount() {
    this._online.disconnect();
  }
};
</script>

<style scoped>
/* ============================================================
   SystemBar - Redesigned Modern Top Bar
   ============================================================ */
.systembar-premium {
  z-index: 1000 !important;
  border: none !important;
  transition:
    left var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    width var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    transform var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1)),
    background-color 200ms ease,
    border-color 200ms ease,
    box-shadow 200ms ease !important;
}

.app-drawer-rail .systembar-premium {
  transition-duration:
    var(--nav-drawer-close-ms, 300ms),
    var(--nav-drawer-close-ms, 300ms),
    var(--nav-drawer-close-ms, 300ms),
    200ms,
    200ms,
    200ms !important;
}

.app-drawer-mobile .systembar-premium {
  left: 0 !important;
  width: 100% !important;
  transition:
    background-color 200ms ease,
    border-color 200ms ease,
    box-shadow 200ms ease !important;
}

@media (prefers-reduced-motion: reduce) {
  .systembar-premium,
  .app-drawer-rail .systembar-premium {
    transition:
      left 240ms cubic-bezier(0.42, 0, 0.58, 1),
      width 240ms cubic-bezier(0.42, 0, 0.58, 1),
      background-color 150ms ease,
      border-color 150ms ease,
      box-shadow 150ms ease !important;
  }
  .app-drawer-mobile .systembar-premium {
    transition:
      background-color 150ms ease,
      border-color 150ms ease,
      box-shadow 150ms ease !important;
  }
}

.systembar-light {
  background: rgba(255, 255, 255, 0.88) !important;
  backdrop-filter: blur(20px) saturate(180%);
  -webkit-backdrop-filter: blur(20px) saturate(180%);
  border-bottom: 1px solid rgba(0, 0, 0, 0.06) !important;
  box-shadow: 0 2px 14px rgba(0, 0, 0, 0.03);
}

.systembar-dark {
  background: rgba(24, 28, 38, 0.90) !important;
  backdrop-filter: blur(20px) saturate(180%);
  -webkit-backdrop-filter: blur(20px) saturate(180%);
  border-bottom: 1px solid rgba(255, 255, 255, 0.07) !important;
  box-shadow: 0 4px 20px rgba(0, 0, 0, 0.25);
}

.systembar-inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  min-width: 0;
  padding: 0 14px;
  height: 58px;
  gap: 12px;
  overflow: hidden;
}

/* ---------- Left ---------- */
.systembar-left {
  display: flex;
  align-items: center;
  gap: 10px;
  flex: 0 1 auto;
  min-width: 0;
}

.systembar-nav-toggle-btn {
  flex-shrink: 0;
  border-radius: 12px !important;
  transition: transform 120ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              background-color 180ms ease,
              box-shadow 180ms ease !important;
}

.systembar-nav-toggle-btn .systembar-nav-toggle-icon {
  transition: transform 220ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)),
              opacity 180ms ease;
}

@media (hover: hover) and (pointer: fine) {
  .systembar-nav-toggle-btn:hover {
    transform: scale(1.04);
  }
  .systembar-nav-toggle-btn:hover .systembar-nav-toggle-icon {
    transform: scale(1.06);
  }
}

.systembar-nav-toggle-btn:active {
  transform: scale(0.94);
  transition-duration: 120ms !important;
}

@media (prefers-reduced-motion: reduce) {
  .systembar-nav-toggle-btn,
  .systembar-nav-toggle-btn .systembar-nav-toggle-icon {
    transition: opacity 150ms ease, background-color 150ms ease !important;
  }
  .systembar-nav-toggle-btn:hover,
  .systembar-nav-toggle-btn:active,
  .systembar-nav-toggle-btn:hover .systembar-nav-toggle-icon,
  .stepper-action-btn:hover:not(:disabled),
  .systembar-context-interactive:hover,
  .systembar-context-interactive:hover .context-dropdown-arrow,
  .search-trigger-light:hover,
  .search-trigger-dark:hover,
  .dock-btn:hover {
    transform: none !important;
  }
}

.systembar-context-pill {
  display: flex;
  align-items: center;
  min-width: 0;
  max-width: clamp(140px, 24vw, 300px);
  overflow: hidden;
  padding: 4px 12px;
  border-radius: 9999px;
  border: 1px solid transparent;
  font-size: 0.82rem;
  font-weight: 500;
  user-select: none;
  transition: background-color 200ms ease, border-color 200ms ease, box-shadow 200ms ease, transform 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.context-section {
  font-weight: 600;
  opacity: 0.9;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  min-width: 0;
}

.context-page {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  min-width: 0;
}

/* ---------- Navigation History Stepper Cluster ---------- */
.systembar-stepper-cluster {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
  border-radius: 12px;
  padding: 2px 4px;
  gap: 2px;
  transition: background-color 200ms ease, border-color 200ms ease;
}

.stepper-light {
  background: rgba(0, 0, 0, 0.04);
  border: 1px solid rgba(0, 0, 0, 0.08);
}

.stepper-dark {
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.stepper-action-btn {
  border-radius: 8px !important;
  transition: background-color 150ms ease, color 150ms ease, transform 150ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)), opacity 150ms ease !important;
  color: rgba(var(--v-theme-on-surface), 0.75) !important;
}

.stepper-action-btn:hover:not(:disabled) {
  background: rgba(var(--v-theme-primary), 0.12) !important;
  color: rgb(var(--v-theme-primary)) !important;
  transform: translateY(-0.5px);
}

.stepper-action-btn:disabled {
  opacity: 0.28 !important;
  pointer-events: none;
}

.stepper-sep {
  width: 1px;
  height: 16px;
  background: rgba(var(--v-border-color), 0.16);
  margin: 0 1px;
}

.history-pill-btn {
  color: rgb(var(--v-theme-primary)) !important;
}

.history-pill-active {
  background: rgba(var(--v-theme-primary), 0.16) !important;
}

/* ---------- Navigation History Dropdown Panel ---------- */
.nav-history-panel {
  overflow: hidden;
  display: flex;
  flex-direction: column;
}

.nav-history-header {
  display: flex;
  align-items: center;
  padding: 12px 14px 10px;
}

.nav-history-icon-box {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  background: rgba(var(--v-theme-primary), 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
}

.nav-history-body {
  max-height: 420px;
  overflow-y: auto;
  overflow-x: hidden;
}

.history-items-list {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.nav-history-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  border-radius: 10px;
  cursor: pointer;
  transition: background-color 0.15s ease, transform 0.15s ease;
  user-select: none;
}

.nav-history-item:hover {
  background: rgba(var(--v-theme-primary), 0.08);
  transform: translateX(2px);
}

.item-current {
  background: rgba(var(--v-theme-primary), 0.1) !important;
  border-left: 3px solid rgb(var(--v-theme-primary));
}

.item-icon-box {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.item-text-box {
  flex: 1;
  min-width: 0;
}

.item-title-row {
  display: flex;
  align-items: center;
  gap: 6px;
}

.item-title {
  font-size: 0.84rem;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.item-sub-row {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 0.72rem;
  opacity: 0.8;
  margin-top: 1px;
}

.item-section {
  font-weight: 600;
}

.item-dot {
  opacity: 0.5;
}

.item-time {
  opacity: 0.7;
}

.item-pin-btn {
  opacity: 0.4;
  transition: opacity 0.15s ease;
}

.nav-history-item:hover .item-pin-btn {
  opacity: 1;
}

.trail-header {
  text-transform: uppercase;
  letter-spacing: 0.5px;
  font-size: 0.68rem;
}

.trail-item-forward {
  border-left: 2px solid rgba(76, 175, 80, 0.4);
}

.trail-item-back {
  border-left: 2px solid rgba(158, 158, 158, 0.3);
}

.trail-current-box {
  border: 1.5px solid;
}

.nav-history-footer {
  padding: 8px 14px;
  border-top: 1px solid rgba(var(--v-border-color), 0.1);
  background: rgba(var(--v-theme-on-surface), 0.02);
  display: flex;
  align-items: center;
  justify-content: center;
}

.nav-history-footer kbd {
  font-family: inherit;
  padding: 1px 4px;
  border-radius: 4px;
  background: rgba(var(--v-theme-on-surface), 0.08);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

/* Interactive Breadcrumb */
.systembar-context-interactive {
  background: none;
  border: 1px solid transparent;
  cursor: pointer;
  outline: none;
  font-family: inherit;
  transition: background-color 200ms ease, border-color 200ms ease, box-shadow 200ms ease, transform 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
}

.systembar-context-interactive:hover {
  transform: translateY(-1px);
  filter: brightness(1.08);
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
}

.context-dropdown-arrow {
  opacity: 0.7;
  transition: transform 0.2s ease;
}

.systembar-context-interactive:hover .context-dropdown-arrow {
  opacity: 1;
  transform: translateY(1px);
}

.sibling-item {
  transition: background-color 0.15s ease;
}

.sibling-item:hover {
  background: rgba(var(--v-theme-primary), 0.08);
}

/* ---------- Center: Quick Search Trigger ---------- */
.systembar-center {
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 1 1 140px;
  min-width: 0;
  max-width: 440px;
}

.systembar-search-trigger {
  width: 100%;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 12px;
  border-radius: 9999px;
  border: 1px solid;
  cursor: pointer;
  outline: none;
  overflow: hidden;
  transition: background-color 200ms ease, border-color 200ms ease, color 200ms ease, transform 200ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1));
  font-family: inherit;
  font-size: 0.84rem;
}

.search-trigger-light {
  background: rgba(0, 0, 0, 0.035);
  border-color: rgba(0, 0, 0, 0.08);
  color: rgba(0, 0, 0, 0.55);
}

.search-trigger-light:hover {
  background: rgba(0, 0, 0, 0.06);
  border-color: rgba(33, 150, 243, 0.3);
  color: rgba(0, 0, 0, 0.85);
  transform: translateY(-1px);
}

.search-trigger-dark {
  background: rgba(255, 255, 255, 0.05);
  border-color: rgba(255, 255, 255, 0.08);
  color: rgba(255, 255, 255, 0.55);
}

.search-trigger-dark:hover {
  background: rgba(255, 255, 255, 0.09);
  border-color: rgba(66, 165, 245, 0.35);
  color: rgba(255, 255, 255, 0.9);
  transform: translateY(-1px);
}

.search-trigger-icon {
  opacity: 0.6;
}

.search-trigger-text {
  flex: 1;
  text-align: left;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.search-trigger-badge {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  gap: 2px;
  font-size: 0.7rem;
  opacity: 0.65;
  font-weight: 600;
}

.search-trigger-badge kbd {
  font-family: inherit;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(var(--v-theme-on-surface), 0.08);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

/* Brand Link Fallback */
.systembar-logo-link {
  text-decoration: none;
  display: flex;
  align-items: center;
  gap: 8px;
}

.systembar-mini-logo {
  width: 28px;
  height: 28px;
  object-fit: contain;
  border-radius: 6px;
}

.systembar-logo-text {
  font-family: 'Inter', system-ui, sans-serif;
  font-weight: 800;
  font-size: 1.25rem;
  background: linear-gradient(135deg, #1565c0 0%, #42a5f5 50%, #1565c0 100%);
  -webkit-background-clip: text;
  background-clip: text;
  -webkit-text-fill-color: transparent;
}

/* ---------- Right: Unified Dock ---------- */
.systembar-right {
  display: flex;
  align-items: center;
  flex-shrink: 0;
}

.systembar-dock {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 3px 6px;
  border-radius: 9999px;
  border: 1px solid;
  transition: background-color 200ms ease, border-color 200ms ease;
}

.dock-light {
  background: rgba(0, 0, 0, 0.03);
  border-color: rgba(0, 0, 0, 0.06);
}

.dock-dark {
  background: rgba(255, 255, 255, 0.04);
  border-color: rgba(255, 255, 255, 0.07);
}

.dock-btn {
  border-radius: 50% !important;
  transition: background-color 180ms ease, color 180ms ease, transform 180ms var(--nav-ease-out, cubic-bezier(0.23, 1, 0.32, 1)) !important;
}

.dock-btn:hover {
  background: rgba(var(--v-theme-on-surface), 0.08) !important;
  transform: translateY(-1px);
}

.dock-flag-img {
  width: 20px;
  height: 15px;
  border-radius: 3px;
  object-fit: cover;
}

/* Theme icon animation */
.theme-toggle-btn .v-icon {
  transition: transform 0.4s cubic-bezier(0.34, 1.56, 0.64, 1) !important;
}
.theme-icon-rotate {
  transform: rotate(180deg);
}

/* User Profile Trigger */
.user-profile-trigger {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 3px 8px 3px 3px;
  border-radius: 9999px;
  border: none;
  cursor: pointer;
  outline: none;
  max-width: 170px;
  transition: background-color 180ms ease, color 180ms ease;
  font-family: inherit;
}

.user-trigger-light {
  background: rgba(0, 0, 0, 0.04);
  color: rgba(0, 0, 0, 0.85);
}

.user-trigger-light:hover {
  background: rgba(33, 150, 243, 0.1);
}

.user-trigger-dark {
  background: rgba(255, 255, 255, 0.06);
  color: rgba(255, 255, 255, 0.9);
}

.user-trigger-dark:hover {
  background: rgba(33, 150, 243, 0.15);
}

.user-trigger-avatar {
  background: linear-gradient(135deg, #1976D2, #42A5F5) !important;
}

.user-trigger-name {
  font-size: 0.82rem;
  font-weight: 600;
  max-width: 110px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* Panels */
.dock-panel {
  overflow: hidden;
  font-family: 'Inter', system-ui, sans-serif;
}

.panel-light {
  background: #FFFFFF !important;
  border: 1px solid rgba(0, 0, 0, 0.09) !important;
  box-shadow: 0 16px 40px -10px rgba(0, 0, 0, 0.16), 0 0 1px 1px rgba(0, 0, 0, 0.04) !important;
  color: #0F172A !important;
}

.panel-light .dock-panel-header {
  background: #F8FAFC !important;
  border-bottom: 1px solid rgba(0, 0, 0, 0.06);
  color: #0F172A !important;
}

.panel-light .user-menu-header {
  background: #F8FAFC !important;
  color: #0F172A !important;
}
.panel-light .user-menu-header .text-subtitle-2 {
  color: #0F172A !important;
}
.panel-light .user-menu-header .text-caption {
  color: #64748B !important;
}

.panel-light :deep(.v-list) {
  background: #FFFFFF !important;
  color: #0F172A !important;
}
.panel-light :deep(.v-list-item) {
  color: #1E293B !important;
}
.panel-light :deep(.v-list-item:hover) {
  background: rgba(0, 0, 0, 0.04) !important;
}
.panel-light :deep(.v-list-item-title) {
  color: #1E293B !important;
  font-weight: 500;
}

.panel-light .lang-option {
  color: #1E293B !important;
}
.panel-light .lang-option:hover {
  background: rgba(33, 150, 243, 0.08) !important;
}
.panel-light .lang-option-name {
  color: #0F172A !important;
}
.panel-light .lang-option-code {
  color: #64748B !important;
}

.panel-light .notif-item {
  color: #0F172A !important;
}
.panel-light .notif-item:hover {
  background: rgba(0, 0, 0, 0.035) !important;
}
.panel-light .notif-item-title {
  color: #0F172A !important;
}
.panel-light .notif-item-meta {
  color: #64748B !important;
}

.panel-dark {
  background: #181C26 !important;
  border: 1px solid rgba(255, 255, 255, 0.1) !important;
  box-shadow: 0 20px 50px -10px rgba(0, 0, 0, 0.65), 0 0 1px 1px rgba(255, 255, 255, 0.05) !important;
  color: #F8FAFC !important;
}

.panel-dark .dock-panel-header {
  background: rgba(255, 255, 255, 0.03) !important;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  color: #F8FAFC !important;
}

.panel-dark .user-menu-header {
  background: rgba(255, 255, 255, 0.03) !important;
  color: #F8FAFC !important;
}
.panel-dark .user-menu-header .text-subtitle-2 {
  color: #F8FAFC !important;
}
.panel-dark .user-menu-header .text-caption {
  color: #94A3B8 !important;
}

.panel-dark :deep(.v-list) {
  background: #181C26 !important;
  color: #F8FAFC !important;
}
.panel-dark :deep(.v-list-item) {
  color: #E2E8F0 !important;
}
.panel-dark :deep(.v-list-item:hover) {
  background: rgba(255, 255, 255, 0.06) !important;
}
.panel-dark :deep(.v-list-item-title) {
  color: #E2E8F0 !important;
  font-weight: 500;
}

.panel-dark .lang-option {
  color: #E2E8F0 !important;
}
.panel-dark .lang-option:hover {
  background: rgba(33, 150, 243, 0.15) !important;
}
.panel-dark .lang-option-name {
  color: #F8FAFC !important;
}
.panel-dark .lang-option-code {
  color: #94A3B8 !important;
}

.panel-dark .notif-item {
  color: #F8FAFC !important;
}
.panel-dark .notif-item:hover {
  background: rgba(255, 255, 255, 0.05) !important;
}
.panel-dark .notif-item-title {
  color: #F8FAFC !important;
}
.panel-dark .notif-item-meta {
  color: #94A3B8 !important;
}

.dock-panel-header {
  display: flex;
  align-items: center;
  padding: 12px 16px;
}

/* User Menu Header */
.user-menu-header {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.user-menu-avatar {
  background: linear-gradient(135deg, #1976D2, #42A5F5) !important;
}

/* Language Dropdown */
.lang-dropdown-list {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.lang-option {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 8px 12px;
  border-radius: 10px;
  border: none;
  background: transparent;
  cursor: pointer;
  transition: background-color 160ms ease, color 160ms ease;
  width: 100%;
  text-align: left;
  color: inherit;
  font-family: inherit;
}

.lang-option:hover {
  background: rgba(33, 150, 243, 0.08);
}

.lang-option-active {
  background: rgba(33, 150, 243, 0.12);
}

.lang-option-flag {
  width: 28px;
  height: 20px;
  border-radius: 4px;
  object-fit: cover;
}

.lang-option-info {
  flex: 1;
  display: flex;
  flex-direction: column;
}

.lang-option-name {
  font-size: 0.85rem;
  font-weight: 600;
}

.lang-option-code {
  font-size: 0.68rem;
  opacity: 0.5;
}

/* Notifications */
.webpush-bar {
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), .06);
  transition: background-color 180ms ease, border-color 180ms ease;
}
.webpush-bar--light {
  background: rgba(66, 165, 245, 0.05);
}
.webpush-bar--dark {
  background: rgba(66, 165, 245, 0.08);
}

.notif-bell-ring {
  animation: bellRing 2.5s ease-in-out infinite;
}
@keyframes bellRing {
  0%   { transform: rotate(0); }
  5%   { transform: rotate(12deg); }
  10%  { transform: rotate(-10deg); }
  15%  { transform: rotate(8deg); }
  20%  { transform: rotate(-6deg); }
  25%  { transform: rotate(0); }
  100% { transform: rotate(0); }
}

.notif-list {
  max-height: 380px;
  overflow-y: auto;
  padding: 4px;
  scrollbar-width: thin;
  scrollbar-color: rgba(var(--v-theme-on-surface), 0.12) transparent;

  &:hover {
    scrollbar-color: rgba(var(--v-theme-on-surface), 0.32) transparent;
  }
}
.notif-list::-webkit-scrollbar { width: 4px; }
.notif-list::-webkit-scrollbar-track { background: transparent !important; }
.notif-list::-webkit-scrollbar-thumb {
  background: rgba(var(--v-theme-on-surface), 0.12);
  border-radius: 999px;
  transition: background 0.2s ease;
}
.notif-list:hover::-webkit-scrollbar-thumb,
.notif-list::-webkit-scrollbar-thumb:hover {
  background: rgba(var(--v-theme-on-surface), 0.32);
}
.notif-list::-webkit-scrollbar-thumb:active {
  background: rgba(var(--v-theme-on-surface), 0.55);
}

.notif-item {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 12px;
  cursor: pointer;
  transition: background .2s ease;
}
.notif-item:hover {
  background: rgba(var(--v-theme-on-surface), .05);
}
.notif-item--unread {
  background: rgba(255, 160, 0, .05);
}

.notif-item-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.notif-item-body {
  flex: 1;
  min-width: 0;
}

.notif-item-title {
  font-size: 12px;
  line-height: 1.4;
}

.notif-item-details {
  font-size: 11px;
  line-height: 1.35;
}

.notif-detail-pill {
  display: inline-flex;
  align-items: center;
  padding: 1px 6px;
  border-radius: 6px;
  background: rgba(128, 128, 128, 0.08);
  font-size: 10.5px;
}

.notif-item-meta {
  font-size: 10.5px;
  color: rgba(var(--v-theme-on-surface), .5);
  margin-top: 2px;
  display: flex;
  align-items: center;
  gap: 6px;
}

.notif-unread-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #FF9800;
  flex-shrink: 0;
  margin-top: 6px;
  box-shadow: 0 0 6px rgba(255, 152, 0, .4);
}

/* Online Pulse */
.online-pulse-icon {
  animation: onlinePulse 1.8s ease-in-out infinite;
}
@keyframes onlinePulse {
  0%   { opacity: 1; transform: scale(1); }
  5%   { opacity: 0.6; transform: scale(1.15); }
  100% { opacity: 1; transform: scale(1); }
}

.systembar-online-indicator {
  padding: 2px 6px;
  border-radius: 9999px;
  user-select: none;
}

.systembar-online-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #4CAF50;
  box-shadow: 0 0 0 3px rgba(76, 175, 80, 0.22);
  flex-shrink: 0;
}

.pulse-warning {
  animation: pulseWarning 2s infinite;
}
@keyframes pulseWarning {
  0%   { box-shadow: 0 0 0 0 rgba(255, 152, 0, 0.4); }
  70%  { box-shadow: 0 0 0 8px rgba(255, 152, 0, 0); }
  100% { box-shadow: 0 0 0 0 rgba(255, 152, 0, 0); }
}

.ri-alert-icon-shake {
  animation: riShake 3.5s infinite ease-in-out;
}
@keyframes riShake {
  0%, 100% { transform: rotate(0deg); }
  15% { transform: rotate(-14deg); }
  20% { transform: rotate(14deg); }
  25% { transform: rotate(-10deg); }
  30% { transform: rotate(10deg); }
  35% { transform: rotate(0deg); }
}

.issues-dropdown-item {
  background: rgba(128, 128, 128, 0.03);
  transition: background-color 180ms ease, border-color 180ms ease;
}
.issues-dropdown-item:hover {
  background: rgba(128, 128, 128, 0.08);
}

/* ---------- Responsive Overflow Guards (No Right-Edge Cropping) ---------- */
@media (max-width: 1360px) {
  .app-drawer-expanded .systembar-context-pill {
    max-width: 185px;
  }
  .app-drawer-expanded .context-section,
  .app-drawer-expanded .context-separator {
    display: none;
  }
}

@media (max-width: 1180px) {
  .app-drawer-expanded .systembar-context-pill,
  .app-drawer-expanded .version-dock-btn {
    display: none !important;
  }
  .app-drawer-expanded .search-trigger-badge {
    display: none;
  }
}

@media (max-width: 960px) {
  .systembar-context-pill {
    max-width: 170px;
  }
  .context-section,
  .context-separator {
    display: none;
  }
  .search-trigger-badge {
    display: none;
  }
}

@media (max-width: 768px) {
  .systembar-inner {
    padding: 0 10px;
    gap: 8px;
  }
  .systembar-left {
    flex-shrink: 0;
    gap: 6px;
  }
  .systembar-context-pill,
  .version-dock-btn {
    display: none !important;
  }
}

@media (max-width: 540px) {
  .systembar-inner {
    padding: 0 8px;
    gap: 6px;
  }
  .systembar-left {
    flex-shrink: 0;
    gap: 6px;
  }
  .systembar-stepper-cluster {
    padding: 2px;
    gap: 0;
  }
  .systembar-center {
    flex: 0 1 auto;
  }
  .systembar-search-trigger {
    width: 34px;
    height: 34px;
    padding: 0;
    justify-content: center;
  }
  .search-trigger-text {
    display: none;
  }
  .systembar-dock {
    gap: 2px;
    padding: 3px 4px;
  }
  .systembar-dock .dock-btn {
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
  }
  .user-profile-trigger {
    padding: 3px;
    gap: 0;
  }
  .user-trigger-name,
  .user-trigger-arrow {
    display: none !important;
  }
}

@media (max-width: 440px) {
  .systembar-inner {
    padding: 0 6px;
    gap: 4px;
  }
  .systembar-left {
    gap: 4px;
  }
  .stepper-action-btn {
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
  }
  #sys-nav-back,
  #sys-nav-forward,
  .stepper-sep {
    display: none !important;
  }
}
</style>
