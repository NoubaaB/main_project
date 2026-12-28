<template>
  <div :class="['home-workspace', main.is_dark ? 'home-dark' : 'home-light']">
    <!-- Initial Cold-Load Skeleton (Zero CLS) -->
    <HomeSkeleton v-if="initialLoading" />

    <template v-else>
      <!-- ============================================================
           1. HERO COMMAND BANNER
           ============================================================ -->
      <section class="home-hero-banner mb-5">
        <div class="hero-ambient-orb" aria-hidden="true"></div>
        <div class="hero-inner">
          <!-- Identity & Telemetry -->
          <div class="hero-identity">
            <div class="hero-emblem-box">
              <img
                v-if="companyLogoUrl && !logoLoadError"
                :src="companyLogoUrl"
                :alt="companyName"
                class="hero-emblem-img"
                @error="logoLoadError = true"
              />
              <v-icon v-else size="30" color="#42A5F5">mdi-factory</v-icon>
              <span
                class="hero-emblem-dot"
                :class="syncStatusClass"
                aria-hidden="true"
              ></span>
            </div>

            <div class="hero-copy">
              <div class="hero-telemetry-row">
                <span class="telemetry-pill telemetry-pill--live">
                  <span class="telemetry-pulse-dot" :class="syncStatusClass"></span>
                  <span>{{ syncStatusLabel }}</span>
                </span>

                <span class="telemetry-pill">
                  <v-icon size="13" class="mr-1">mdi-clock-outline</v-icon>
                  <span>{{ localizedShift }}</span>
                </span>

                <span class="telemetry-pill fnm-currency-num">
                  <v-icon size="13" class="mr-1">mdi-calendar-clock-outline</v-icon>
                  <span>{{ formattedDate }} · {{ formattedTime }}</span>
                </span>

                <span class="telemetry-pill">
                  <v-icon size="13" class="mr-1" color="#059669">mdi-account-group-outline</v-icon>
                  <span>{{ $t('home_online_teammates', { count: onlineTeammatesCount }) }}</span>
                </span>

                <v-btn
                  icon
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="lg"
                  :loading="refreshing"
                  :aria-label="$t('refresh')"
                  class="hero-refresh-btn"
                  @click="fetchOverview(true)"
                >
                  <v-icon size="15">mdi-refresh</v-icon>
                  <v-tooltip activator="parent" location="top">{{ $t('refresh') }}</v-tooltip>
                </v-btn>
              </div>

              <div class="hero-greeting-row">
                <h1 class="hero-title">
                  {{ greetingLabel }},
                  <span class="hero-title-name">{{ userFullName }}</span>
                </h1>
                <v-chip
                  size="small"
                  variant="tonal"
                  color="#42A5F5"
                  class="font-weight-bold hero-role-chip"
                >
                  <v-icon start size="13">mdi-shield-account-outline</v-icon>
                  {{ userRoleLabel }}
                </v-chip>
              </div>

              <p class="hero-subtitle">
                {{ $t('home_hero_subtitle') }}
              </p>
            </div>
          </div>

          <!-- RBAC-Gated Quick Actions (1 Primary Solid + Secondary Tonal + AI) -->
          <div class="hero-actions-cluster">
            <v-btn
              v-for="(cta, idx) in heroQuickActions"
              :key="cta.id"
              :variant="idx === 0 ? 'flat' : 'tonal'"
              :color="idx === 0 ? cta.color : (main.is_dark ? cta.darkTonalColor : cta.color)"
              rounded="lg"
              class="hero-cta-btn text-none font-weight-bold"
              :class="{ 'text-white': idx === 0 }"
              @click="navigateTo(cta.route)"
            >
              <v-icon size="17" class="hero-cta-icon">{{ cta.icon }}</v-icon>
              <span class="hero-cta-label">{{ cta.label }}</span>
            </v-btn>

            <v-btn
              v-if="canOpenAiAssistant"
              variant="tonal"
              color="#42A5F5"
              rounded="lg"
              class="hero-cta-btn text-none font-weight-bold"
              @click="openAiAssistant"
            >
              <v-icon size="17" class="hero-cta-icon">mdi-robot-outline</v-icon>
              <span class="hero-cta-label">{{ $t('home_ask_ai') }}</span>
            </v-btn>
          </div>
        </div>
      </section>

      <!-- ============================================================
           2. ACTIONABLE ATTENTION & ALERTS STRIP
           ============================================================ -->
      <section class="home-attention-strip mb-5">
        <v-card class="home-surface-card rounded-xl border px-4 py-3" elevation="0">
          <div class="attention-row">
            <div class="attention-left">
              <div class="attention-heading">
                <v-icon
                  size="18"
                  :color="actionableAlertsCount > 0 ? '#D97706' : '#059669'"
                  class="mr-2"
                >
                  {{ actionableAlertsCount > 0 ? 'mdi-bell-alert-outline' : 'mdi-shield-check-outline' }}
                </v-icon>
                <span class="text-caption font-weight-bold text-uppercase tracking-wide">
                  {{ $t('home_attention_title') }}
                </span>
              </div>

              <div class="attention-chips">
                <v-chip
                  v-if="openIssuesCount > 0"
                  size="small"
                  :color="main.is_dark ? '#FBBF24' : '#D97706'"
                  variant="tonal"
                  rounded="lg"
                  class="attention-pill font-weight-bold cursor-pointer"
                  @click="recordIssues.openIssuesDialog()"
                >
                  <v-icon start size="15">mdi-alert-circle-outline</v-icon>
                  <span>{{ $t('home_alert_unresolved_issues', { count: openIssuesCount }) }}</span>
                  <v-icon end size="14">mdi-chevron-right</v-icon>
                </v-chip>

                <v-chip
                  v-if="canViewDueInvoices && dueInvoicesCount > 0"
                  size="small"
                  :color="main.is_dark ? '#FFB74D' : '#E65100'"
                  variant="tonal"
                  rounded="lg"
                  class="attention-pill font-weight-bold cursor-pointer"
                  @click="dueInvoices.openDialog('all')"
                >
                  <v-icon start size="15">mdi-calendar-alert</v-icon>
                  <span>{{ $t('home_alert_due_invoices', { count: dueInvoicesCount }) }}</span>
                  <v-icon end size="14">mdi-chevron-right</v-icon>
                </v-chip>

                <v-chip
                  v-if="canViewSpareParts && lowStockPartsCount > 0"
                  size="small"
                  :color="main.is_dark ? '#60A5FA' : '#2563EB'"
                  variant="tonal"
                  rounded="lg"
                  class="attention-pill font-weight-bold cursor-pointer"
                  @click="$router.push({ name: 'spare_parts_management', query: { status: 'low_stock' } })"
                >
                  <v-icon start size="15">mdi-wrench-clock</v-icon>
                  <span>{{ $t('home_alert_low_stock_parts', { count: lowStockPartsCount }) }}</span>
                  <v-icon end size="14">mdi-chevron-right</v-icon>
                </v-chip>

                <v-chip
                  v-if="actionableAlertsCount === 0"
                  size="small"
                  color="success"
                  variant="tonal"
                  rounded="lg"
                  class="font-weight-bold"
                >
                  <v-icon start size="15">mdi-check-decagram</v-icon>
                  <span>{{ $t('home_all_systems_nominal') }}</span>
                </v-chip>
              </div>
            </div>

            <v-chip
              v-if="canViewWarehouses"
              size="small"
              :color="main.is_dark ? '#CE93D8' : '#a21ee5'"
              variant="tonal"
              rounded="lg"
              class="attention-pill font-weight-bold cursor-pointer flex-shrink-0"
              @click="$router.push({ name: 'warehouses' })"
            >
              <v-icon start size="15">mdi-snowflake-thermometer</v-icon>
              <span>{{ $t('home_alert_active_chambers', { count: activeChambersCount }) }}</span>
              <v-icon end size="14">mdi-chevron-right</v-icon>
            </v-chip>
          </div>
        </v-card>
      </section>

      <!-- ============================================================
           3. KPI SUMMARY STRIP (5 Balanced Module-Colored Cards)
           ============================================================ -->
      <section class="home-kpi-section mb-6">
        <div class="kpi-toolbar">
          <div class="kpi-toolbar-title">
            <v-icon size="19" color="#42A5F5" class="mr-2">mdi-chart-timeline-variant</v-icon>
            <h2 class="section-heading">{{ $t('factory_kpis') }}</h2>
          </div>

          <div class="kpi-toolbar-controls">
            <span v-if="lastUpdatedLabel" class="last-updated-pill fnm-currency-num">
              <v-icon size="13" class="mr-1">mdi-update</v-icon>
              {{ $t('home_last_updated', { time: lastUpdatedLabel }) }}
            </span>

            <div class="period-toggle" role="group" :aria-label="$t('factory_kpis')">
              <button
                type="button"
                class="period-toggle-btn"
                :class="{ 'is-active': kpiPeriod === 'today' }"
                @click="kpiPeriod = 'today'"
              >
                {{ $t('today') }}
              </button>
              <button
                type="button"
                class="period-toggle-btn"
                :class="{ 'is-active': kpiPeriod === 'month' }"
                @click="kpiPeriod = 'month'"
              >
                {{ $t('this_month') }}
              </button>
            </div>
          </div>
        </div>

        <div class="kpi-grid-5">
          <article
            v-for="card in kpiCards"
            :key="card.id"
            class="kpi-card home-surface-card"
            :class="{ 'kpi-card--clickable': card.allowed }"
            :style="{ '--kpi-accent': card.color }"
            :tabindex="card.allowed ? 0 : undefined"
            :role="card.allowed ? 'button' : undefined"
            @click="card.allowed && navigateTo(card.route)"
            @keydown.enter="card.allowed && navigateTo(card.route)"
          >
            <div class="kpi-card-top">
              <div
                class="kpi-icon-badge"
                :style="{ backgroundColor: hexToRgba(card.color, 0.13) }"
              >
                <v-icon size="20" :color="card.color">{{ card.icon }}</v-icon>
              </div>

              <!-- Period-over-Period Delta or Status Pill -->
              <span
                v-if="card.deltaPct !== null && card.deltaPct !== undefined"
                class="kpi-delta-pill fnm-currency-num"
                :class="deltaClass(card.deltaPct)"
                :title="kpiPeriod === 'today' ? $t('home_delta_vs_yesterday') : $t('home_delta_vs_last_month')"
              >
                <v-icon size="12" class="mr-0.5">{{ deltaIcon(card.deltaPct) }}</v-icon>
                {{ formatDelta(card.deltaPct) }}
              </span>

              <span
                v-else-if="card.statusBadge"
                class="kpi-status-pill"
                :style="{
                  color: card.statusBadge.color,
                  backgroundColor: hexToRgba(card.statusBadge.color, 0.12)
                }"
              >
                {{ card.statusBadge.label }}
              </span>
            </div>

            <div class="kpi-card-body">
              <span class="kpi-card-label">{{ card.label }}</span>
              <div class="kpi-card-metric">
                <span class="kpi-card-value fnm-currency-num">{{ card.metricValue }}</span>
                <span class="kpi-card-unit">{{ card.unit }}</span>
              </div>
            </div>

            <div class="kpi-card-footer">
              <div class="kpi-card-meta">
                <span class="kpi-meta-primary">{{ card.secondaryText }}</span>
                <span v-if="card.tertiaryText" class="kpi-meta-secondary fnm-currency-num">{{ card.tertiaryText }}</span>
              </div>

              <!-- Crisp 7-Day Inline SVG Sparkline -->
              <div v-if="card.sparkline && card.sparkline.hasData" class="kpi-sparkline-box" :title="$t('home_7d_trend')">
                <svg
                  viewBox="0 0 88 28"
                  class="kpi-sparkline-svg"
                  preserveAspectRatio="none"
                  aria-hidden="true"
                >
                  <defs>
                    <linearGradient :id="'spark-grad-' + card.id" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="0%" :stop-color="card.color" stop-opacity="0.28" />
                      <stop offset="100%" :stop-color="card.color" stop-opacity="0.02" />
                    </linearGradient>
                  </defs>
                  <polygon
                    :points="card.sparkline.areaPoints"
                    :fill="'url(#spark-grad-' + card.id + ')'"
                  />
                  <polyline
                    fill="none"
                    :stroke="card.color"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    :points="card.sparkline.linePoints"
                  />
                </svg>
              </div>
            </div>
          </article>
        </div>
      </section>

      <!-- ============================================================
           4. DUAL-COLUMN CORE WORKSPACE (8/4 Split)
           ============================================================ -->
      <v-row>
        <!-- Left (lg="8"): Categorized & Searchable RBAC-Gated Module Launchpad -->
        <v-col cols="12" lg="8">
          <v-card class="home-surface-card rounded-xl border pa-4 pa-sm-5 h-100" elevation="0">
            <div class="launchpad-header mb-4">
              <div class="d-flex align-center ga-2">
                <v-icon size="20" color="#42A5F5">mdi-view-grid-outline</v-icon>
                <h2 class="section-heading">{{ $t('module_launchpad') }}</h2>
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ filteredModules.length }}
                </v-chip>
              </div>

              <div class="launchpad-search-box">
                <v-text-field
                  v-model="filterQuery"
                  :placeholder="$t('home_search_modules')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-magnify"
                  color="#42A5F5"
                />
              </div>
            </div>

            <!-- Category Filter Chips -->
            <div class="category-chips-row mb-4">
              <v-chip
                v-for="cat in moduleCategories"
                :key="cat.id"
                :color="selectedCategory === cat.id ? '#42A5F5' : undefined"
                :variant="selectedCategory === cat.id ? 'flat' : 'tonal'"
                size="small"
                rounded="lg"
                class="category-chip text-none font-weight-semibold cursor-pointer"
                :class="{ 'text-white': selectedCategory === cat.id }"
                @click="selectedCategory = cat.id"
              >
                <v-icon start size="14">{{ cat.icon }}</v-icon>
                <span>{{ cat.label }}</span>
                <span class="cat-count fnm-currency-num ml-1">({{ cat.count }})</span>
              </v-chip>
            </div>

            <!-- Modules Grid -->
            <div v-if="filteredModules.length > 0" class="modules-grid">
              <div
                v-for="mod in filteredModules"
                :key="mod.id"
                role="button"
                tabindex="0"
                class="module-tile"
                :style="{ '--mod-accent': mod.color }"
                @click="navigateTo(mod.route)"
                @keydown.enter="navigateTo(mod.route)"
              >
                <div
                  class="module-tile-icon"
                  :style="{ backgroundColor: hexToRgba(mod.color, 0.12) }"
                >
                  <v-icon size="22" :color="mod.color">{{ mod.icon }}</v-icon>
                </div>

                <div class="module-tile-copy">
                  <div class="module-tile-title-row">
                    <span class="module-tile-title">{{ mod.title }}</span>
                    <v-icon size="15" class="module-tile-arrow">mdi-arrow-right</v-icon>
                  </div>
                  <p class="module-tile-desc">{{ mod.description }}</p>
                </div>
              </div>
            </div>

            <!-- Empty Search State with Reset Button -->
            <div v-else class="launchpad-empty-state">
              <v-avatar size="52" color="#42A5F5" variant="tonal" rounded="xl" class="mb-3">
                <v-icon size="26" color="#42A5F5">mdi-magnify-remove-outline</v-icon>
              </v-avatar>
              <h3 class="text-subtitle-1 font-weight-bold mb-1">
                {{ $t('home_modules_empty_title') }}
              </h3>
              <p class="text-body-2 text-medium-emphasis mb-4">
                {{ $t('home_modules_empty_desc') }}
              </p>
              <v-btn
                color="#42A5F5"
                variant="tonal"
                rounded="lg"
                prepend-icon="mdi-filter-off-outline"
                class="text-none font-weight-bold"
                @click="resetModuleFilters"
              >
                {{ $t('home_reset_filters') }}
              </v-btn>
            </div>
          </v-card>
        </v-col>

        <!-- Right (lg="4"): Live Operations Pulse + AI Quick-Ask -->
        <v-col cols="12" lg="4">
          <!-- Live Operations Pulse -->
          <v-card class="home-surface-card rounded-xl border pa-4 pa-sm-5 mb-5" elevation="0">
            <div class="pulse-header mb-3">
              <div class="d-flex align-center ga-2">
                <span class="pulse-live-dot" :class="syncStatusClass"></span>
                <h2 class="section-heading">{{ $t('home_pulse_title') }}</h2>
              </div>

              <v-btn
                icon
                size="x-small"
                variant="text"
                :loading="refreshing"
                :aria-label="$t('refresh')"
                @click="fetchOverview(true)"
              >
                <v-icon size="17">mdi-refresh</v-icon>
              </v-btn>
            </div>

            <!-- Feed Filter Pills -->
            <div class="feed-filter-row mb-3">
              <button
                v-for="tab in feedTabs"
                :key="tab.id"
                type="button"
                class="feed-filter-pill"
                :class="{ 'is-active': activeFeedTab === tab.id }"
                @click="activeFeedTab = tab.id"
              >
                {{ tab.label }}
              </button>
            </div>

            <!-- Feed List -->
            <div v-if="filteredActivities.length > 0" class="feed-scroll-list">
              <div
                v-for="act in filteredActivities"
                :key="act.key"
                role="button"
                tabindex="0"
                class="feed-row"
                :style="{ '--act-accent': act.color }"
                @click="onActivityClick(act)"
                @keydown.enter="onActivityClick(act)"
              >
                <div
                  class="feed-row-icon"
                  :style="{ backgroundColor: hexToRgba(act.color, 0.13) }"
                >
                  <v-icon size="17" :color="act.color">{{ act.icon }}</v-icon>
                </div>

                <div class="feed-row-body">
                  <div class="feed-row-top">
                    <span class="feed-row-title">{{ act.title }}</span>
                    <span class="feed-row-time">{{ formatRelativeTime(act.date) }}</span>
                  </div>
                  <div class="feed-row-bottom">
                    <span class="feed-row-subtitle">{{ act.subtitle }}</span>
                    <span v-if="act.metricLabel" class="feed-row-metric fnm-currency-num">
                      {{ act.metricLabel }}
                    </span>
                  </div>
                </div>
              </div>
            </div>

            <div v-else class="feed-empty-box">
              <v-icon size="32" class="mb-2 opacity-60">mdi-pulse</v-icon>
              <div class="text-body-2 font-weight-semibold">{{ $t('no_recent_records') }}</div>
              <div class="text-caption text-medium-emphasis text-center mt-1">
                {{ $t('home_activity_empty_hint') }}
              </div>
            </div>
          </v-card>

          <!-- Compact AI Quick-Prompt Card -->
          <v-card
            v-if="canUseAi"
            class="ai-copilot-card rounded-xl pa-4 pa-sm-5"
            elevation="0"
          >
            <div class="ai-copilot-glow" aria-hidden="true"></div>
            <div class="ai-copilot-inner">
              <div class="d-flex align-center justify-space-between ga-3 mb-3">
                <div class="d-flex align-center ga-3 min-w-0">
                  <div class="ai-copilot-icon-box">
                    <v-icon size="20" color="white">mdi-robot-excited-outline</v-icon>
                  </div>
                  <div class="min-w-0">
                    <div class="text-subtitle-2 font-weight-bold text-white text-truncate">
                      {{ $t('home_ai_quick_title') }}
                    </div>
                    <div class="text-caption text-white text-truncate" style="opacity: 0.82;">
                      {{ $t('home_ai_quick_subtitle') }}
                    </div>
                  </div>
                </div>

                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="white"
                  rounded="lg"
                  class="text-none font-weight-bold flex-shrink-0"
                  @click="openAiAssistant"
                >
                  {{ $t('home_ai_open_chat') }}
                </v-btn>
              </div>

              <div class="ai-prompts-stack">
                <button
                  v-for="prompt in aiStarterPrompts"
                  :key="prompt.id"
                  type="button"
                  class="ai-starter-btn"
                  @click="sendAiStarterPrompt(prompt.text)"
                >
                  <v-icon size="15" color="white" class="flex-shrink-0 mr-2">{{ prompt.icon }}</v-icon>
                  <span class="ai-starter-text">{{ prompt.label }}</span>
                  <v-icon size="14" color="white" class="ml-auto flex-shrink-0 opacity-75">mdi-arrow-top-right</v-icon>
                </button>
              </div>
            </div>
          </v-card>
        </v-col>
      </v-row>
    </template>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="-1"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="320"
      max-width="420"
    >
      <v-progress-linear
        :model-value="summarySnackbar.progress"
        :color="summarySnackbar.color"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center justify-space-between mb-2">
        <div class="d-flex align-center ga-2 min-w-0">
          <v-icon :color="summarySnackbar.color" size="20">{{ summarySnackbar.icon }}</v-icon>
          <span class="text-subtitle-2 font-weight-bold text-truncate">{{ summarySnackbar.title }}</span>
        </div>
        <v-btn
          icon
          size="x-small"
          variant="text"
          :aria-label="$t('close')"
          @click="closeSummarySnackbar"
        >
          <v-icon size="16">mdi-close</v-icon>
        </v-btn>
      </div>
      <v-divider class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.actorLine" class="d-flex align-center ga-2">
          <v-icon size="14" :color="summarySnackbar.color">mdi-account-sync-outline</v-icon>
          <span>{{ summarySnackbar.actorLine }}</span>
        </div>
        <div class="d-flex align-center ga-2">
          <v-icon size="14" :color="summarySnackbar.color">mdi-chart-box-outline</v-icon>
          <span>{{ summarySnackbar.summaryLine }}</span>
        </div>
        <div v-if="summarySnackbar.timeLine" class="d-flex align-center ga-2 text-caption text-medium-emphasis">
          <v-icon size="13">mdi-clock-check-outline</v-icon>
          <span class="fnm-currency-num">{{ summarySnackbar.timeLine }}</span>
        </div>
      </div>
    </v-snackbar>
  </div>
</template>

<script>
import axios from "axios";
import HomeSkeleton from "./HomeSkeleton.vue";
import { useMain } from "@/stores/Main";
import { useAuth } from "@/stores/Auth";
import { useCompanySettings } from "@/stores/CompanySettings";
import { usePwa } from "@/stores/pwa";
import { useRecordIssues } from "@/stores/RecordIssues";
import { useDueInvoices } from "@/stores/DueInvoices";
import { useOnlineUsers } from "@/stores/OnlineUsers";
import { useAiChat } from "@/stores/aiChat";
import mitt from "@/plugins/mitt.js";
import { getWsReconnectSeq, hasMissedWsSince } from "@/utils/wsTablePatch.js";

const CACHE_KEY = "villamar_home_overview_v2";

const DASHBOARD_WS_MODELS = new Set([
  "Charge",
  "DetailCharge",
  "Production",
  "DetailProduction",
  "Shipping",
  "DetailShipping",
  "Inventory",
  "DetailInventory",
  "WarehouseTransfer",
  "DetailWarehouseTransfer",
  "Warehouse",
  "WarehouseBalance",
  "WarehouseBalanceOperation",
  "SupplierInvoice",
  "ClientInvoice",
  "SupplierPayment",
  "ClientPayment",
  "SupplierPaymentOrder",
  "SparePart",
  "SparePartCategory",
  "SparePartMovement",
  "RecordIssue",
]);

function defaultKpis() {
  return {
    charges: {
      today_count: 0,
      today_weight: 0,
      today_price: 0,
      month_count: 0,
      month_weight: 0,
      month_price: 0,
      total_count: 0,
      yesterday_count: 0,
      yesterday_weight: 0,
      prev_month_count: 0,
      prev_month_weight: 0,
      today_delta_pct: null,
      month_delta_pct: null,
    },
    productions: {
      today_count: 0,
      today_weight: 0,
      frozen_weight: 0,
      month_count: 0,
      month_weight: 0,
      total_count: 0,
      yesterday_count: 0,
      yesterday_weight: 0,
      prev_month_count: 0,
      prev_month_weight: 0,
      today_delta_pct: null,
      month_delta_pct: null,
    },
    shippings: {
      today_count: 0,
      today_weight: 0,
      today_price: 0,
      month_count: 0,
      month_weight: 0,
      total_count: 0,
      yesterday_count: 0,
      yesterday_weight: 0,
      prev_month_count: 0,
      prev_month_weight: 0,
      today_delta_pct: null,
      month_delta_pct: null,
    },
    warehouses: {
      total_warehouses: 0,
      active_count: 0,
      company_count: 0,
      third_party_count: 0,
      total_weight: 0,
      stored_weight: 0,
      stored_packages: 0,
    },
    transfers: {
      today_count: 0,
      month_count: 0,
      month_weight: 0,
      yesterday_count: 0,
      yesterday_weight: 0,
      prev_month_count: 0,
      prev_month_weight: 0,
      today_delta_pct: null,
      month_delta_pct: null,
    },
    spare_parts: {
      total_parts: 0,
      active_parts: 0,
      low_stock_count: 0,
      out_of_stock_count: 0,
      today_movements: 0,
      month_movements: 0,
    },
  };
}

export default {
  name: "HomeDashboard",
  components: {
    HomeSkeleton,
  },
  data() {
    return {
      initialLoading: true,
      refreshing: false,
      nowTick: new Date(),
      clockTimer: null,
      lastUpdatedAt: null,
      logoLoadError: false,

      _isActive: true,
      _needsRefresh: false,
      _lastWsSeq: getWsReconnectSeq(),
      _wsRefreshTimer: null,
      _pendingWsMeta: null,

      kpiPeriod: "month",
      filterQuery: "",
      selectedCategory: "all",
      activeFeedTab: "all",

      kpis: defaultKpis(),
      sparklines: {
        dates: [],
        charges: [],
        productions: [],
        shippings: [],
      },
      attention: {
        open_issues_count: 0,
        low_stock_spare_parts_count: 0,
        out_of_stock_spare_parts_count: 0,
        due_supplier_invoices_count: 0,
        due_client_invoices_count: 0,
        due_invoices_count: 0,
      },
      recentActivity: {
        charges: [],
        productions: [],
        shippings: [],
        transfers: [],
        spare_parts: [],
        items: [],
      },
      systemInfo: {
        shift: "",
        shift_key: "shift_morning",
        user_count: 1,
        total_users: 1,
        server_date: "",
      },

      summarySnackbar: {
        show: false,
        title: "",
        actorLine: "",
        summaryLine: "",
        timeLine: "",
        color: "#42A5F5",
        icon: "mdi-sync",
        progress: 100,
      },
      _snackbarTimer: null,
    };
  },

  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    companySettings() { return useCompanySettings(); },
    pwa() { return usePwa(); },
    recordIssues() { return useRecordIssues(); },
    dueInvoices() { return useDueInvoices(); },
    onlineUsers() { return useOnlineUsers(); },
    aiChat() { return useAiChat(); },

    intlLocale() {
      const code = String(this.main.lang?.code || this.$i18n?.locale || "en").slice(0, 2);
      if (code === "fr") return "fr-FR";
      if (code === "es") return "es-ES";
      return "en-US";
    },

    companyName() {
      return this.companySettings.companyName || "Jupiter ERP";
    },

    companyLogoUrl() {
      return (
        this.companySettings.settings?.logo_url ||
        this.companySettings.logoInvoiceBodyUrl ||
        this.companySettings.logoInvoiceUrl ||
        ""
      );
    },

    greetingLabel() {
      const h = this.nowTick.getHours();
      if (h < 12) return this.$t("home_greeting_morning");
      if (h < 18) return this.$t("home_greeting_afternoon");
      return this.$t("home_greeting_evening");
    },

    userFullName() {
      return (
        this.auth.user?.full_name ||
        this.auth.user?.name ||
        this.$t("home_operator")
      );
    },

    userRoleLabel() {
      const roleName =
        this.auth.user?.role?.name ||
        this.auth.user?.role?.display_name ||
        (typeof this.auth.user?.role === "string" ? this.auth.user.role : "");
      if (roleName) return roleName;
      if (this.auth.isSuperAdmin) return this.$t("super_admin");
      if (this.auth.isAdmin) return this.$t("administrator");
      return this.$t("home_staff");
    },

    localizedShift() {
      if (this.systemInfo?.shift_key) {
        const key = `home_${this.systemInfo.shift_key}`;
        const translated = this.$t(key);
        if (translated && translated !== key) return translated;
      }
      if (this.systemInfo?.shift) return this.systemInfo.shift;
      const h = this.nowTick.getHours();
      if (h >= 6 && h < 14) return this.$t("home_shift_morning");
      if (h >= 14 && h < 22) return this.$t("home_shift_afternoon");
      return this.$t("home_shift_night");
    },

    formattedDate() {
      return new Intl.DateTimeFormat(this.intlLocale, {
        weekday: "short",
        month: "short",
        day: "numeric",
      }).format(this.nowTick);
    },

    formattedTime() {
      return new Intl.DateTimeFormat(this.intlLocale, {
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
      }).format(this.nowTick);
    },

    lastUpdatedLabel() {
      if (!this.lastUpdatedAt) return "";
      return new Intl.DateTimeFormat(this.intlLocale, {
        hour: "2-digit",
        minute: "2-digit",
      }).format(this.lastUpdatedAt);
    },

    onlineTeammatesCount() {
      return this.onlineUsers.onlineUsers?.length || this.onlineUsers.users?.length || 0;
    },

    syncStatusClass() {
      if (!this.pwa.is_online) return "is-offline";
      return this.onlineUsers.isConnected ? "is-live" : "is-connecting";
    },

    syncStatusLabel() {
      if (!this.pwa.is_online) return this.$t("pwa_offline");
      return this.onlineUsers.isConnected
        ? this.$t("live_sync_active")
        : this.$t("home_ws_connecting");
    },

    canOpenAiAssistant() {
      return Boolean(this.auth.canAccessAnyAiSegment);
    },

    canUseAi() {
      return Boolean(this.auth.canAccessAiChat);
    },

    canViewSpareParts() {
      return this.auth.hasPermission("spare_parts.view");
    },

    canViewWarehouses() {
      return this.auth.hasPermission("warehouses.view");
    },

    canViewDueInvoices() {
      return this.dueInvoices.hasAnyAccess;
    },

    heroQuickActions() {
      const candidates = [
        {
          id: "add_charge",
          route: "add_charge",
          permission: "charges.create",
          label: this.$t("add_charge"),
          icon: "mdi-plus-circle-outline",
          color: "#42A5F5",
          darkTonalColor: "#42A5F5",
        },
        {
          id: "add_production",
          route: "add_production",
          permission: "production.create",
          label: this.$t("add_production"),
          icon: "mdi-plus-circle-outline",
          color: "#00897B",
          darkTonalColor: "#26A69A",
        },
        {
          id: "add_shipping",
          route: "add_shipping",
          permission: "shippings.create",
          label: this.$t("add_shipping"),
          icon: "mdi-plus-circle-outline",
          color: "#4643a0",
          darkTonalColor: "#9FA8DA",
        },
        {
          id: "spare_parts",
          route: "spare_parts_management",
          permission: "spare_parts.view",
          label: this.$t("home_open_spare_parts"),
          icon: "mdi-wrench-cog-outline",
          color: "#2563EB",
          darkTonalColor: "#60A5FA",
        },
      ];
      return candidates.filter((item) => this.auth.hasPermission(item.permission));
    },

    openIssuesCount() {
      const storeCount = Number(this.recordIssues.unresolvedCount || 0);
      if (storeCount > 0) return storeCount;
      return Number(this.attention.open_issues_count || 0);
    },

    dueInvoicesCount() {
      if (!this.canViewDueInvoices) return 0;
      if (this.dueInvoices.loadedOnce) {
        return Number(this.dueInvoices.summary?.total_count || 0);
      }
      return Number(this.attention.due_invoices_count || 0);
    },

    lowStockPartsCount() {
      if (!this.canViewSpareParts) return 0;
      const fromAttention = Number(this.attention.low_stock_spare_parts_count || 0);
      if (fromAttention > 0) return fromAttention;
      return (
        Number(this.kpis.spare_parts?.low_stock_count || 0) +
        Number(this.kpis.spare_parts?.out_of_stock_count || 0)
      );
    },

    activeChambersCount() {
      return Number(
        this.kpis.warehouses?.active_count ??
        this.kpis.warehouses?.total_warehouses ??
        0
      );
    },

    actionableAlertsCount() {
      return (
        (this.openIssuesCount > 0 ? 1 : 0) +
        (this.canViewDueInvoices && this.dueInvoicesCount > 0 ? 1 : 0) +
        (this.canViewSpareParts && this.lowStockPartsCount > 0 ? 1 : 0)
      );
    },

    kpiCards() {
      const isToday = this.kpiPeriod === "today";
      const charges = this.kpis.charges || {};
      const prods = this.kpis.productions || {};
      const ships = this.kpis.shippings || {};
      const wh = this.kpis.warehouses || {};
      const sp = this.kpis.spare_parts || {};
      const tr = this.kpis.transfers || {};

      const cards = [
        {
          id: "charges",
          label: this.$t("raw_reception"),
          icon: "mdi-truck-cargo-container",
          color: "#42A5F5",
          route: "list_charge",
          allowed: this.auth.hasPermission("charges.view"),
          metricValue: this.formatTons(isToday ? charges.today_weight : charges.month_weight),
          unit: "T",
          secondaryText: `${this.formatInt(isToday ? charges.today_count : charges.month_count)} ${this.$t("receptions_tab")}`,
          tertiaryText: `${this.formatInt(charges.total_count)} ${this.$t("total_records")}`,
          deltaPct: isToday ? charges.today_delta_pct : charges.month_delta_pct,
          sparkline: this.buildSparkline(this.sparklines.charges),
        },
        {
          id: "productions",
          label: this.$t("fish_processed"),
          icon: "mdi-factory",
          color: "#00897B",
          route: "production_list",
          allowed: this.auth.hasPermission("production.view"),
          metricValue: this.formatTons(isToday ? prods.today_weight : prods.month_weight),
          unit: "T",
          secondaryText: `${this.formatInt(isToday ? prods.today_count : prods.month_count)} ${this.$t("productions_tab")}`,
          tertiaryText: `${this.formatInt(prods.total_count)} ${this.$t("total_records")}`,
          deltaPct: isToday ? prods.today_delta_pct : prods.month_delta_pct,
          sparkline: this.buildSparkline(this.sparklines.productions),
        },
        {
          id: "shippings",
          label: this.$t("export_dispatch"),
          icon: "mdi-package-variant-closed",
          color: "#4643a0",
          route: "list_shipping",
          allowed: this.auth.hasPermission("shippings.view"),
          metricValue: this.formatTons(isToday ? ships.today_weight : ships.month_weight),
          unit: "T",
          secondaryText: `${this.formatInt(isToday ? ships.today_count : ships.month_count)} ${this.$t("shipments_tab")}`,
          tertiaryText: `${this.formatInt(ships.total_count)} ${this.$t("total_records")}`,
          deltaPct: isToday ? ships.today_delta_pct : ships.month_delta_pct,
          sparkline: this.buildSparkline(this.sparklines.shippings),
        },
        {
          id: "warehouses",
          label: this.$t("cold_storage"),
          icon: "mdi-warehouse",
          color: "#a21ee5",
          route: "warehouses",
          allowed: this.canViewWarehouses,
          metricValue: this.formatTons(wh.total_weight ?? wh.stored_weight),
          unit: "T",
          secondaryText: `${this.formatInt(wh.active_count ?? wh.total_warehouses)} ${this.$t("active_chambers")}`,
          tertiaryText:
            wh.company_count !== undefined && wh.third_party_count !== undefined
              ? this.$t("home_chambers_split", {
                  company: this.formatInt(wh.company_count),
                  thirdParty: this.formatInt(wh.third_party_count),
                })
              : `${this.formatInt(wh.stored_packages)} ${this.$t("package_count_label")}`,
          deltaPct: null,
          statusBadge: {
            color: "#a21ee5",
            label: `${this.formatInt(wh.stored_packages)} ${this.$t("package_count_label")}`,
          },
          sparkline: this.buildSparkline(this.sparklines.warehouses),
        },
      ];

      if (this.canViewSpareParts) {
        const lowTotal = Number(sp.low_stock_count || 0) + Number(sp.out_of_stock_count || 0);
        cards.push({
          id: "spare_parts",
          label: this.$t("home_kpi_spare_parts"),
          icon: "mdi-wrench-cog-outline",
          color: "#2563EB",
          route: "spare_parts_management",
          allowed: true,
          metricValue: this.formatInt(sp.active_parts ?? sp.total_parts),
          unit: this.$t("home_parts_unit"),
          secondaryText: isToday
            ? this.$t("home_movements_today_count", { count: this.formatInt(sp.today_movements) })
            : this.$t("home_movements_month_count", { count: this.formatInt(sp.month_movements) }),
          tertiaryText: `${this.formatInt(sp.total_parts)} ${this.$t("total_records")}`,
          deltaPct: null,
          statusBadge: {
            color: lowTotal > 0 ? "#D97706" : "#059669",
            label: lowTotal > 0
              ? this.$t("home_low_stock_badge", { count: this.formatInt(lowTotal) })
              : this.$t("home_stock_healthy"),
          },
          sparkline: this.buildSparkline(this.sparklines.spare_parts),
        });
      } else {
        cards.push({
          id: "transfers",
          label: this.$t("home_transfers_kpi_label"),
          icon: "mdi-swap-horizontal-bold",
          color: "#F9A825",
          route: "list_warehouse_transfer",
          allowed: this.auth.hasPermission("warehouse_transfers.view"),
          metricValue: isToday
            ? this.formatInt(tr.today_count)
            : this.formatTons(tr.month_weight),
          unit: isToday ? this.$t("home_transfers_unit") : "T",
          secondaryText: `${this.formatInt(isToday ? tr.today_count : tr.month_count)} ${this.$t("home_transfers_unit")}`,
          tertiaryText: `${this.formatInt(tr.month_count)} ${this.$t("this_month")}`,
          deltaPct: isToday ? tr.today_delta_pct : tr.month_delta_pct,
          sparkline: this.buildSparkline(this.sparklines.transfers),
        });
      }

      return cards;
    },

    allLaunchpadModules() {
      return [
        {
          id: "charges",
          category: "operations",
          permission: "charges.view",
          route: "list_charge",
          color: "#42A5F5",
          icon: "mdi-truck-cargo-container",
          title: this.$t("charges"),
          description: this.$t("home_mod_charges_desc"),
          keywords: "charge reception fish supplier truck raw",
        },
        {
          id: "production",
          category: "operations",
          permission: "production.view",
          route: "production_list",
          color: "#00897B",
          icon: "mdi-factory",
          title: this.$t("production"),
          description: this.$t("home_mod_production_desc"),
          keywords: "production processing factory freezing workshop yield",
        },
        {
          id: "shippings",
          category: "operations",
          permission: "shippings.view",
          route: "list_shipping",
          color: "#4643a0",
          icon: "mdi-package-variant-closed",
          title: this.$t("shippings"),
          description: this.$t("home_mod_shippings_desc"),
          keywords: "shipping export container dispatch client delivery",
        },
        {
          id: "warehouses",
          category: "stock",
          permission: "warehouses.view",
          route: "warehouses",
          color: "#a21ee5",
          icon: "mdi-warehouse",
          title: this.$t("warehouses"),
          description: this.$t("home_mod_warehouses_desc"),
          keywords: "warehouse cold chamber storage stock balance",
        },
        {
          id: "spare_parts",
          category: "stock",
          permission: "spare_parts.view",
          route: "spare_parts_management",
          color: "#2563EB",
          icon: "mdi-wrench-cog-outline",
          title: this.$t("spare_parts_management"),
          description: this.$t("home_mod_spare_parts_desc"),
          keywords: "spare parts storekeeper maintenance tools stock movements",
        },
        {
          id: "transfers",
          category: "stock",
          permission: "warehouse_transfers.view",
          route: "list_warehouse_transfer",
          color: "#F9A825",
          icon: "mdi-swap-horizontal-bold",
          title: this.$t("warehouse_transfers"),
          description: this.$t("home_mod_transfers_desc"),
          keywords: "transfer relocation chamber move warehouse",
        },
        {
          id: "inventory",
          category: "stock",
          permission: "inventory.view",
          route: "list_inventory",
          color: "#6D4C41",
          icon: "mdi-clipboard-text-clock-outline",
          title: this.$t("inventory"),
          description: this.$t("home_mod_inventory_desc"),
          keywords: "inventory audit physical count stock variance",
        },
        {
          id: "supplier_invoices",
          category: "finance",
          permission: "supplier_invoices.view",
          route: "list_supplier_invoice",
          color: "#E65100",
          icon: "mdi-file-document-outline",
          title: this.$t("supplier_invoice"),
          description: this.$t("home_mod_supplier_invoice_desc"),
          keywords: "supplier invoice billing settlement payment",
        },
        {
          id: "client_invoices",
          category: "finance",
          permission: "client_invoices.view",
          route: "list_client_invoice",
          color: "#00838F",
          icon: "mdi-receipt-outline",
          title: this.$t("client_invoice"),
          description: this.$t("home_mod_client_invoice_desc"),
          keywords: "client invoice sales billing receivable settlement",
        },
        {
          id: "order_transfers",
          category: "finance",
          permission: "order_transfers.view",
          route: "order_transfers_page",
          color: "#E65100",
          icon: "mdi-bank-transfer-out",
          title: this.$t("order_transfers"),
          description: this.$t("home_mod_order_transfers_desc"),
          keywords: "order transfer bank wire payment batch",
        },
        {
          id: "workforce",
          category: "finance",
          permission: "workforce.view",
          route: "workforce_management",
          color: "#42A5F5",
          icon: "mdi-account-hard-hat",
          title: this.$t("workforce"),
          description: this.$t("home_mod_workforce_desc"),
          keywords: "workforce staff teams shifts fortnight payroll",
        },
        {
          id: "main_dashboard",
          category: "analytics",
          permission: "dashboard.view",
          route: "main_dashboard",
          color: "#00838F",
          icon: "mdi-chart-box-multiple-outline",
          title: this.$t("main_dashboard"),
          description: this.$t("home_mod_main_dashboard_desc"),
          keywords: "main dashboard charts widgets executive kpi",
        },
        {
          id: "jupiter_dashboard",
          category: "analytics",
          permission: "jupiter_dashboard.view",
          route: "jupiter_dashboard",
          color: "#42A5F5",
          icon: "mdi-orbit-variant",
          title: this.$t("jupiter_dashboard"),
          description: this.$t("home_mod_jupiter_dashboard_desc"),
          keywords: "jupiter analytics cost graphs trends yield",
        },
        {
          id: "admin_users",
          category: "analytics",
          check: () => this.auth.isAdmin,
          route: "admin_users",
          color: "#4F46E5",
          icon: "mdi-shield-account-outline",
          title: this.$t("user_management"),
          description: this.$t("home_mod_admin_users_desc"),
          keywords: "users roles permissions admin security access",
        },
        {
          id: "company_settings",
          category: "analytics",
          permission: "settings.view",
          route: "company_settings",
          color: "#546E7A",
          icon: "mdi-office-building-cog-outline",
          title: this.$t("company_settings"),
          description: this.$t("home_mod_company_settings_desc"),
          keywords: "company settings configuration fiscal tva smtp",
        },
      ];
    },

    accessibleModules() {
      return this.allLaunchpadModules.filter((mod) => {
        if (typeof mod.check === "function") return mod.check();
        return this.auth.hasPermission(mod.permission);
      });
    },

    moduleCategories() {
      const defs = [
        { id: "all", label: this.$t("home_cat_all"), icon: "mdi-apps" },
        { id: "operations", label: this.$t("home_cat_operations"), icon: "mdi-conveyor-belt" },
        { id: "stock", label: this.$t("home_cat_stock"), icon: "mdi-warehouse" },
        { id: "finance", label: this.$t("home_cat_finance"), icon: "mdi-finance" },
        { id: "analytics", label: this.$t("home_cat_analytics"), icon: "mdi-chart-areaspline" },
      ];
      return defs
        .map((cat) => {
          const count =
            cat.id === "all"
              ? this.accessibleModules.length
              : this.accessibleModules.filter((m) => m.category === cat.id).length;
          return { ...cat, count };
        })
        .filter((cat) => cat.id === "all" || cat.count > 0);
    },

    filteredModules() {
      const q = String(this.filterQuery || "").trim().toLowerCase();
      return this.accessibleModules.filter((mod) => {
        if (this.selectedCategory !== "all" && mod.category !== this.selectedCategory) {
          return false;
        }
        if (!q) return true;
        return (
          mod.title.toLowerCase().includes(q) ||
          mod.description.toLowerCase().includes(q) ||
          mod.keywords.includes(q)
        );
      });
    },

    feedTabs() {
      const tabs = [
        { id: "all", label: this.$t("all_activities") },
        { id: "charges", label: this.$t("receptions_tab"), perm: "charges.view" },
        { id: "productions", label: this.$t("productions_tab"), perm: "production.view" },
        { id: "shippings", label: this.$t("shipments_tab"), perm: "shippings.view" },
        { id: "transfers", label: this.$t("transfers_tab"), perm: "warehouse_transfers.view" },
        { id: "spare_parts", label: this.$t("home_spare_parts_tab"), perm: "spare_parts.view" },
      ];
      return tabs.filter((t) => !t.perm || this.auth.hasPermission(t.perm));
    },

    allActivityItems() {
      const ra = this.recentActivity || {};
      const byKey = new Map();

      const pushUnique = (item) => {
        if (!item || !item.key || byKey.has(item.key)) return;
        byKey.set(item.key, item);
      };

      const mapUnifiedItem = (raw) => {
        if (!raw || typeof raw !== "object") return null;
        const typeRaw = String(raw.type || "").toLowerCase();
        const id = raw.record_id ?? raw.id;
        if (typeRaw === "charge" || typeRaw === "charges") {
          if (!this.auth.hasPermission("charges.view")) return null;
          return {
            key: `charge-${id}`,
            type: "charges",
            recordId: id,
            icon: "mdi-truck-cargo-container",
            color: "#42A5F5",
            title: `${this.$t("home_activity_charge_prefix")} #${raw.reference || id}`,
            subtitle: raw.subtitle || raw.supplier_name || raw.supplier?.name || this.$t("raw_reception"),
            metricLabel: raw.weight || raw.total_weight ? `${this.formatInt(raw.weight ?? raw.total_weight)} kg` : "",
            date: raw.created_at || raw.timestamp || raw.date,
            routeName: raw.route_name || (id ? "view_charge" : "list_charge"),
          };
        }
        if (typeRaw === "production" || typeRaw === "productions") {
          if (!this.auth.hasPermission("production.view")) return null;
          return {
            key: `prod-${id}`,
            type: "productions",
            recordId: id,
            icon: "mdi-factory",
            color: "#00897B",
            title: `${this.$t("home_activity_production_prefix")} #${raw.reference || id}`,
            subtitle: raw.subtitle || (raw.production_type ? String(raw.production_type).replace(/_/g, " ") : this.$t("production")),
            metricLabel: raw.weight || raw.total_weight ? `${this.formatInt(raw.weight ?? raw.total_weight)} kg` : "",
            date: raw.created_at || raw.timestamp || raw.date,
            routeName: raw.route_name || (id ? "view_production" : "production_list"),
          };
        }
        if (typeRaw === "shipping" || typeRaw === "shippings") {
          if (!this.auth.hasPermission("shippings.view")) return null;
          return {
            key: `ship-${id}`,
            type: "shippings",
            recordId: id,
            icon: "mdi-package-variant-closed",
            color: "#4643a0",
            title: `${this.$t("home_activity_shipping_prefix")} #${raw.reference || id}`,
            subtitle: raw.subtitle || raw.client_name || raw.client?.name || this.$t("export_dispatch"),
            metricLabel: raw.weight || raw.total_weight ? `${this.formatInt(raw.weight ?? raw.total_weight)} kg` : "",
            date: raw.created_at || raw.timestamp || raw.date,
            routeName: raw.route_name || (id ? "view_shipping" : "list_shipping"),
          };
        }
        if (typeRaw === "transfer" || typeRaw === "transfers" || typeRaw === "warehouse_transfer") {
          if (!this.auth.hasPermission("warehouse_transfers.view")) return null;
          return {
            key: `trans-${id}`,
            type: "transfers",
            recordId: id,
            icon: "mdi-swap-horizontal-bold",
            color: "#F9A825",
            title: `${this.$t("home_activity_transfer_prefix")} #${raw.reference || id}`,
            subtitle:
              raw.subtitle ||
              (Array.isArray(raw.transfer_tracking_number)
                ? raw.transfer_tracking_number.join(", ")
                : this.$t("warehouse_transfers")),
            metricLabel: raw.weight || raw.total_weight ? `${this.formatInt(raw.weight ?? raw.total_weight)} kg` : "",
            date: raw.created_at || raw.timestamp || raw.date,
            routeName: "list_warehouse_transfer",
          };
        }
        if (typeRaw === "spare_part" || typeRaw === "spare_parts" || typeRaw === "spare_part_movement") {
          if (!this.canViewSpareParts) return null;
          const qty = raw.quantity !== undefined ? `${this.formatInt(raw.quantity)}${raw.unit ? " " + raw.unit : ""}` : "";
          return {
            key: `sp-${id}`,
            type: "spare_parts",
            recordId: id,
            icon: "mdi-wrench-cog-outline",
            color: "#2563EB",
            title: raw.part_name || raw.spare_part?.name || `${this.$t("home_activity_spare_part_prefix")} #${id}`,
            subtitle: raw.reference || raw.movement_type || this.$t("movements"),
            metricLabel: qty,
            date: raw.created_at || raw.timestamp || raw.date,
            routeName: "spare_parts_management",
            query: { tab: "movements" },
          };
        }
        return null;
      };

      // Support unified array payloads (recent_activity.items or direct array)
      const unifiedSource = Array.isArray(ra) ? ra : (Array.isArray(ra.items) ? ra.items : []);
      unifiedSource.forEach((raw) => pushUnique(mapUnifiedItem(raw)));

      // Support per-module arrays (backward-compatible + enriched)
      if (this.auth.hasPermission("charges.view")) {
        (ra.charges || []).forEach((c) => {
          pushUnique({
            key: `charge-${c.id}`,
            type: "charges",
            recordId: c.id,
            icon: "mdi-truck-cargo-container",
            color: "#42A5F5",
            title: `${this.$t("home_activity_charge_prefix")} #${c.id}`,
            subtitle: c.supplier?.name || this.$t("raw_reception"),
            metricLabel: `${this.formatInt(c.total_weight)} kg`,
            date: c.created_at || c.date,
            routeName: c.id ? "view_charge" : "list_charge",
          });
        });
      }

      if (this.auth.hasPermission("production.view")) {
        (ra.productions || []).forEach((p) => {
          pushUnique({
            key: `prod-${p.id}`,
            type: "productions",
            recordId: p.id,
            icon: "mdi-factory",
            color: "#00897B",
            title: `${this.$t("home_activity_production_prefix")} #${p.id}`,
            subtitle: p.production_type ? String(p.production_type).replace(/_/g, " ") : this.$t("production"),
            metricLabel: `${this.formatInt(p.total_weight)} kg`,
            date: p.created_at || p.date,
            routeName: p.id ? "view_production" : "production_list",
          });
        });
      }

      if (this.auth.hasPermission("shippings.view")) {
        (ra.shippings || []).forEach((s) => {
          pushUnique({
            key: `ship-${s.id}`,
            type: "shippings",
            recordId: s.id,
            icon: "mdi-package-variant-closed",
            color: "#4643a0",
            title: `${this.$t("home_activity_shipping_prefix")} #${s.id}`,
            subtitle: s.client?.name || this.$t("export_dispatch"),
            metricLabel: `${this.formatInt(s.total_weight)} kg`,
            date: s.created_at || s.date,
            routeName: s.id ? "view_shipping" : "list_shipping",
          });
        });
      }

      if (this.auth.hasPermission("warehouse_transfers.view")) {
        (ra.transfers || []).forEach((tr) => {
          pushUnique({
            key: `trans-${tr.id}`,
            type: "transfers",
            recordId: tr.id,
            icon: "mdi-swap-horizontal-bold",
            color: "#F9A825",
            title: `${this.$t("home_activity_transfer_prefix")} #${tr.id}`,
            subtitle: Array.isArray(tr.transfer_tracking_number)
              ? tr.transfer_tracking_number.join(", ")
              : this.$t("warehouse_transfers"),
            metricLabel: `${this.formatInt(tr.total_weight)} kg`,
            date: tr.created_at || tr.date,
            routeName: "list_warehouse_transfer",
          });
        });
      }

      if (this.canViewSpareParts) {
        const spList = ra.spare_parts || ra.spare_part_movements || [];
        spList.forEach((sp) => {
          const id = sp.record_id ?? sp.id;
          const qty = sp.quantity !== undefined ? `${this.formatInt(sp.quantity)}${sp.unit ? " " + sp.unit : ""}` : "";
          pushUnique({
            key: `sp-${id}`,
            type: "spare_parts",
            recordId: id,
            icon: "mdi-wrench-cog-outline",
            color: "#2563EB",
            title: sp.part_name || sp.spare_part?.name || `${this.$t("home_activity_spare_part_prefix")} #${id}`,
            subtitle: sp.reference || sp.movement_type || this.$t("movements"),
            metricLabel: qty,
            date: sp.created_at || sp.date,
            routeName: "spare_parts_management",
            query: { tab: "movements" },
          });
        });
      }

      return Array.from(byKey.values())
        .sort((a, b) => new Date(b.date || 0) - new Date(a.date || 0))
        .slice(0, 12);
    },

    filteredActivities() {
      if (this.activeFeedTab === "all") return this.allActivityItems;
      return this.allActivityItems.filter((item) => item.type === this.activeFeedTab);
    },

    aiStarterPrompts() {
      return [
        {
          id: "p1",
          icon: "mdi-chart-line",
          label: this.$t("home_ai_prompt_1_label"),
          text: this.$t("home_ai_prompt_1_text"),
        },
        {
          id: "p2",
          icon: "mdi-snowflake",
          label: this.$t("home_ai_prompt_2_label"),
          text: this.$t("home_ai_prompt_2_text"),
        },
        {
          id: "p3",
          icon: "mdi-bell-ring-outline",
          label: this.$t("home_ai_prompt_3_label"),
          text: this.$t("home_ai_prompt_3_text"),
        },
      ];
    },
  },

  mounted() {
    this._isActive = true;
    this.clockTimer = setInterval(() => {
      this.nowTick = new Date();
    }, 1000);

    const hasCache = this.loadFromCache();
    if (hasCache) {
      this.initialLoading = false;
    }

    this.fetchOverview(false);
    mitt.on("model-changed", this.onModelChanged);
  },

  activated() {
    this._isActive = true;
    if (this._needsRefresh || hasMissedWsSince(this._lastWsSeq)) {
      this._needsRefresh = false;
      this.fetchOverview(false);
    }
  },

  deactivated() {
    this._isActive = false;
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
      this._needsRefresh = true;
    }
  },

  beforeUnmount() {
    if (this.clockTimer) {
      clearInterval(this.clockTimer);
      this.clockTimer = null;
    }
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
    }
    this.clearSnackbarTimer();
    mitt.off("model-changed", this.onModelChanged);
  },

  methods: {
    navigateTo(routeName, opts = {}) {
      if (!routeName) return;
      this.$router.push({ name: routeName, ...opts });
    },

    openAiAssistant() {
      if (!this.auth.canAccessAnyAiSegment) return;
      this.aiChat.openWidget(this.aiChat.resolveFirstAllowedTab());
    },

    sendAiStarterPrompt(text) {
      if (!this.auth.canAccessAiChat) return;
      this.aiChat.openWidget("chat");
      if (!this.aiChat.streaming) {
        this.aiChat.sendMessage({ text });
      }
    },

    resetModuleFilters() {
      this.filterQuery = "";
      this.selectedCategory = "all";
    },

    hexToRgba(hex, alpha = 1) {
      if (!hex || !hex.startsWith("#")) return `rgba(66, 165, 245, ${alpha})`;
      let c = hex.substring(1);
      if (c.length === 3) c = c.split("").map((x) => x + x).join("");
      const num = parseInt(c, 16);
      const r = (num >> 16) & 255;
      const g = (num >> 8) & 255;
      const b = num & 255;
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },

    formatTons(kg) {
      const tons = (Number(kg) || 0) / 1000;
      if (tons >= 1000) {
        const formatted = new Intl.NumberFormat(this.intlLocale, {
          minimumFractionDigits: 1,
          maximumFractionDigits: 1,
        }).format(tons / 1000);
        return `${formatted}K`;
      }
      return new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
      }).format(tons);
    },

    formatInt(num) {
      return new Intl.NumberFormat(this.intlLocale, {
        maximumFractionDigits: 0,
      }).format(Math.round(Number(num) || 0));
    },

    deltaClass(pct) {
      const n = Number(pct);
      if (n > 0) return "delta-up";
      if (n < 0) return "delta-down";
      return "delta-flat";
    },

    deltaIcon(pct) {
      const n = Number(pct);
      if (n > 0) return "mdi-trending-up";
      if (n < 0) return "mdi-trending-down";
      return "mdi-minus";
    },

    formatDelta(pct) {
      const n = Number(pct);
      if (!Number.isFinite(n)) return "0%";
      const prefix = n > 0 ? "+" : "";
      const rounded = new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 1,
      }).format(n);
      return `${prefix}${rounded}%`;
    },

    buildSparkline(values) {
      if (!Array.isArray(values) || values.length < 2) {
        return { hasData: false, linePoints: "", areaPoints: "" };
      }
      const nums = values.map((v) => Math.max(0, Number(v) || 0));
      const maxVal = Math.max(...nums);
      const minVal = Math.min(...nums);
      const span = maxVal - minVal;
      const width = 88;
      const height = 28;
      const padY = 4;
      const usableH = height - padY * 2;
      const stepX = width / (nums.length - 1);

      const coords = nums.map((val, i) => {
        const x = (i * stepX).toFixed(1);
        const ratio = span > 0 ? (val - minVal) / span : 0.25;
        const y = (height - padY - ratio * usableH).toFixed(1);
        return `${x},${y}`;
      });

      const linePoints = coords.join(" ");
      const areaPoints = `0,${height} ${linePoints} ${width},${height}`;
      return { hasData: true, linePoints, areaPoints };
    },

    formatRelativeTime(dateStr) {
      if (!dateStr) return "";
      const d = new Date(dateStr);
      if (Number.isNaN(d.getTime())) return "";
      const diffMs = Math.max(0, this.nowTick.getTime() - d.getTime());
      const diffMins = Math.floor(diffMs / 60000);
      const diffHours = Math.floor(diffMins / 60);
      const diffDays = Math.floor(diffHours / 24);

      if (diffMins < 1) return this.$t("home_time_just_now");
      if (diffMins < 60) return this.$t("home_time_m_ago", { count: diffMins });
      if (diffHours < 24) return this.$t("home_time_h_ago", { count: diffHours });
      return this.$t("home_time_d_ago", { count: diffDays });
    },

    applyOverviewPayload(data) {
      if (!data || typeof data !== "object") return;
      if (data.kpis) {
        const defaults = defaultKpis();
        this.kpis = {
          charges: { ...defaults.charges, ...(data.kpis.charges || {}) },
          productions: { ...defaults.productions, ...(data.kpis.productions || {}) },
          shippings: { ...defaults.shippings, ...(data.kpis.shippings || {}) },
          warehouses: { ...defaults.warehouses, ...(data.kpis.warehouses || {}) },
          transfers: { ...defaults.transfers, ...(data.kpis.transfers || {}) },
          spare_parts: { ...defaults.spare_parts, ...(data.kpis.spare_parts || {}) },
        };
      }
      if (data.sparklines) {
        this.sparklines = { ...this.sparklines, ...data.sparklines };
      }
      if (data.attention) {
        this.attention = { ...this.attention, ...data.attention };
      }
      if (data.recent_activity) {
        this.recentActivity = data.recent_activity;
      }
      if (data.system) {
        this.systemInfo = { ...this.systemInfo, ...data.system };
      }
    },

    loadFromCache() {
      try {
        const raw = sessionStorage.getItem(CACHE_KEY);
        if (!raw) return false;
        const parsed = JSON.parse(raw);
        if (parsed && parsed.kpis) {
          this.applyOverviewPayload(parsed);
          if (parsed._cachedAt) {
            this.lastUpdatedAt = new Date(parsed._cachedAt);
          }
          return true;
        }
      } catch (_) {
        // Ignore corrupted cache
      }
      return false;
    },

    saveToCache(data) {
      try {
        sessionStorage.setItem(
          CACHE_KEY,
          JSON.stringify({ ...data, _cachedAt: Date.now() })
        );
      } catch (_) {
        // Ignore storage quota errors
      }
    },

    async fetchOverview(isManual = false, wsMeta = null) {
      if (isManual) this.refreshing = true;
      try {
        const { data } = await axios.get("/api/home/overview");
        if (data && data.success) {
          this.applyOverviewPayload(data);
          this.lastUpdatedAt = new Date();
          this.saveToCache(data);
          this._lastWsSeq = getWsReconnectSeq();

          if (isManual) {
            this.triggerSummarySnackbar({ isManual: true });
          } else if (wsMeta) {
            this.triggerSummarySnackbar({ isManual: false, wsMeta });
          }
        }
      } catch (err) {
        console.warn("[HomeDashboard] fetchOverview failed:", err);
      } finally {
        this.initialLoading = false;
        if (isManual) this.refreshing = false;
      }
    },

    onModelChanged(d) {
      if (!d || !d.model || !DASHBOARD_WS_MODELS.has(d.model)) return;
      this._pendingWsMeta = {
        actor: d.user_name || this.auth.user?.name || this.$t("system"),
        model: d.model,
        action: d.action || "updated",
      };
      if (!this._isActive) {
        this._needsRefresh = true;
        return;
      }
      if (this._wsRefreshTimer) clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = setTimeout(() => {
        this._wsRefreshTimer = null;
        const meta = this._pendingWsMeta;
        this._pendingWsMeta = null;
        if (this._isActive) {
          this.fetchOverview(false, meta);
        } else {
          this._needsRefresh = true;
        }
      }, 450);
    },

    onActivityClick(act) {
      if (!act) return;
      if (act.routeName === "view_charge" && act.recordId) {
        this.$router.push({ name: "view_charge", params: { id: act.recordId } });
      } else if (act.routeName === "view_production" && act.recordId) {
        this.$router.push({ name: "view_production", params: { id: act.recordId } });
      } else if (act.routeName === "view_shipping" && act.recordId) {
        this.$router.push({ name: "view_shipping", params: { id: act.recordId } });
      } else if (act.routeName === "spare_parts_management") {
        this.$router.push({
          name: "spare_parts_management",
          query: act.query || { tab: "movements" },
        });
      } else if (act.routeName) {
        this.$router.push({ name: act.routeName });
      }
    },

    clearSnackbarTimer() {
      if (this._snackbarTimer) {
        clearInterval(this._snackbarTimer);
        this._snackbarTimer = null;
      }
    },

    closeSummarySnackbar() {
      this.clearSnackbarTimer();
      this.summarySnackbar.show = false;
    },

    triggerSummarySnackbar({ isManual = true, wsMeta = null } = {}) {
      this.clearSnackbarTimer();

      const cCount = this.formatInt(this.kpis.charges?.today_count);
      const pCount = this.formatInt(this.kpis.productions?.today_count);
      const sCount = this.formatInt(this.kpis.shippings?.today_count);

      this.summarySnackbar = {
        show: true,
        title: isManual
          ? this.$t("home_sync_snackbar_title_manual")
          : this.$t("home_sync_snackbar_title_ws"),
        actorLine: wsMeta?.actor
          ? this.$t("home_sync_snackbar_actor", {
              actor: wsMeta.actor,
              model: wsMeta.model,
            })
          : "",
        summaryLine: this.$t("home_sync_snackbar_summary", {
          charges: cCount,
          productions: pCount,
          shippings: sCount,
        }),
        timeLine: this.lastUpdatedLabel
          ? this.$t("home_last_updated", { time: this.lastUpdatedLabel })
          : "",
        color: isManual ? "#42A5F5" : "#059669",
        icon: isManual ? "mdi-refresh-circle" : "mdi-sync",
        progress: 100,
      };

      const duration = 6000;
      const interval = 60;
      const step = (interval / duration) * 100;

      this._snackbarTimer = setInterval(() => {
        this.summarySnackbar.progress = Math.max(0, this.summarySnackbar.progress - step);
        if (this.summarySnackbar.progress <= 0) {
          this.closeSummarySnackbar();
        }
      }, interval);
    },
  },
};
</script>

<style scoped>
.home-workspace {
  --home-ease-out: cubic-bezier(0.23, 1, 0.32, 1);
  max-width: 1480px;
  margin: 0 auto;
  width: 100%;
  padding: 0 2px 40px;
  overflow-x: hidden;
}

.home-light {
  color: #0f172a;
}

.home-dark {
  color: #f8fafc;
}

.section-heading {
  font-size: 0.98rem;
  font-weight: 700;
  letter-spacing: -0.01em;
  margin: 0;
}

/* ============================================================
   1. Hero Command Banner
   ============================================================ */
.home-hero-banner {
  position: relative;
  border-radius: 20px;
  padding: 24px 28px;
  border: 1px solid;
  overflow: hidden;
}

.home-light .home-hero-banner {
  background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
  border-color: rgba(15, 23, 42, 0.08);
  box-shadow: 0 6px 24px -10px rgba(15, 23, 42, 0.08);
}

.home-dark .home-hero-banner {
  background: linear-gradient(135deg, #131b2e 0%, #0b0f19 100%);
  border-color: rgba(255, 255, 255, 0.08);
  box-shadow: 0 14px 32px -14px rgba(0, 0, 0, 0.55);
}

.hero-ambient-orb {
  position: absolute;
  top: -64px;
  right: 4%;
  width: 340px;
  height: 220px;
  border-radius: 50%;
  background: radial-gradient(
    circle,
    rgba(66, 165, 245, 0.16) 0%,
    rgba(0, 137, 123, 0.09) 55%,
    transparent 80%
  );
  pointer-events: none;
  filter: blur(36px);
}

.hero-inner {
  position: relative;
  z-index: 1;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  flex-wrap: wrap;
}

.hero-identity {
  display: flex;
  align-items: center;
  gap: 18px;
  flex: 1 1 360px;
  min-width: 0;
}

.hero-emblem-box {
  position: relative;
  width: 64px;
  height: 64px;
  border-radius: 16px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  border: 1px solid;
  padding: 6px;
}

.home-light .hero-emblem-box {
  background: #f8fafc;
  border-color: rgba(15, 23, 42, 0.08);
}

.home-dark .hero-emblem-box {
  background: rgba(26, 36, 61, 0.85);
  border-color: rgba(255, 255, 255, 0.1);
}

.hero-emblem-img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.hero-emblem-dot {
  position: absolute;
  bottom: -3px;
  right: -3px;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  border: 2.5px solid rgb(var(--v-theme-surface));
}

.hero-emblem-dot.is-live,
.telemetry-pulse-dot.is-live,
.pulse-live-dot.is-live {
  background: #10b981;
}

.hero-emblem-dot.is-connecting,
.telemetry-pulse-dot.is-connecting,
.pulse-live-dot.is-connecting {
  background: #f59e0b;
}

.hero-emblem-dot.is-offline,
.telemetry-pulse-dot.is-offline,
.pulse-live-dot.is-offline {
  background: #ef5350;
}

.hero-copy {
  flex: 1;
  min-width: 0;
}

.hero-telemetry-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}

.telemetry-pill {
  display: inline-flex;
  align-items: center;
  font-size: 0.72rem;
  font-weight: 600;
  padding: 3px 10px;
  border-radius: 999px;
  max-width: 100%;
}

.home-light .telemetry-pill {
  background: rgba(15, 23, 42, 0.05);
  color: #475569;
}

.home-dark .telemetry-pill {
  background: rgba(255, 255, 255, 0.06);
  color: #cbd5e1;
}

.telemetry-pill--live {
  background: rgba(16, 185, 129, 0.12) !important;
  color: #059669 !important;
}

.home-dark .telemetry-pill--live {
  color: #34d399 !important;
}

.telemetry-pulse-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  margin-right: 6px;
  flex-shrink: 0;
}

.telemetry-pulse-dot.is-live,
.pulse-live-dot.is-live {
  animation: homePulse 2.2s ease-in-out infinite;
}

@keyframes homePulse {
  0%, 100% { opacity: 1; transform: scale(1); }
  50% { opacity: 0.5; transform: scale(1.25); }
}

.hero-greeting-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 4px;
}

.hero-title {
  font-size: 1.48rem;
  font-weight: 800;
  letter-spacing: -0.02em;
  line-height: 1.25;
  margin: 0;
}

.hero-title-name {
  color: #1976d2;
}

.home-dark .hero-title-name {
  color: #42a5f5;
}

.hero-subtitle {
  font-size: 0.86rem;
  margin: 0;
  max-width: 620px;
}

.home-light .hero-subtitle {
  color: #475569;
}

.home-dark .hero-subtitle {
  color: #94a3b8;
}

.hero-actions-cluster {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.hero-cta-btn {
  height: 38px !important;
  max-width: 100%;
  padding-inline: 14px !important;
  transition: transform 140ms var(--home-ease-out), box-shadow 180ms ease;
}

.hero-cta-btn :deep(.v-btn__content) {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
  max-width: 100%;
  overflow: visible;
}

.hero-cta-icon {
  flex-shrink: 0;
  margin: 0 !important;
}

.hero-cta-label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.hero-cta-btn:active {
  transform: scale(0.97);
}

/* ============================================================
   2. Surface Cards & Attention Strip
   ============================================================ */
.home-light .home-surface-card {
  background: #ffffff;
  border-color: rgba(15, 23, 42, 0.08) !important;
  box-shadow: 0 2px 12px -4px rgba(15, 23, 42, 0.05);
}

.home-dark .home-surface-card {
  background: #131b2e;
  border-color: rgba(255, 255, 255, 0.08) !important;
  box-shadow: 0 8px 24px -10px rgba(0, 0, 0, 0.45);
}

.attention-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.attention-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  min-width: 0;
}

.attention-heading {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
}

.attention-chips {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.attention-pill {
  transition: transform 140ms var(--home-ease-out), opacity 140ms ease;
}

.attention-pill:active {
  transform: scale(0.97);
}

/* ============================================================
   3. KPI Summary Strip (5 Balanced Cards)
   ============================================================ */
.kpi-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 12px;
}

.kpi-toolbar-title {
  display: flex;
  align-items: center;
}

.kpi-toolbar-controls {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.last-updated-pill {
  display: inline-flex;
  align-items: center;
  font-size: 0.72rem;
  font-weight: 600;
  opacity: 0.72;
}

.period-toggle {
  display: inline-flex;
  padding: 3px;
  border-radius: 10px;
  border: 1px solid;
}

.home-light .period-toggle {
  background: #f1f5f9;
  border-color: rgba(15, 23, 42, 0.08);
}

.home-dark .period-toggle {
  background: #0b0f19;
  border-color: rgba(255, 255, 255, 0.08);
}

.period-toggle-btn {
  border: none;
  background: transparent;
  padding: 5px 12px;
  border-radius: 7px;
  font-size: 0.76rem;
  font-weight: 600;
  cursor: pointer;
  color: inherit;
  opacity: 0.7;
  transition: background-color 160ms ease, color 160ms ease, opacity 160ms ease, transform 120ms var(--home-ease-out);
}

.period-toggle-btn.is-active {
  opacity: 1;
  color: #1976d2;
}

.home-light .period-toggle-btn.is-active {
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}

.home-dark .period-toggle-btn.is-active {
  background: #1a243d;
  color: #42a5f5;
}

.period-toggle-btn:active {
  transform: scale(0.97);
}

.kpi-grid-5 {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 16px;
}

.kpi-card {
  border-radius: 18px;
  border: 1px solid;
  padding: 16px;
  min-height: 158px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 10px;
  transition: transform 180ms var(--home-ease-out), border-color 180ms ease, box-shadow 180ms ease;
}

.kpi-card--clickable {
  cursor: pointer;
}

.kpi-card--clickable:active {
  transform: scale(0.985);
}

.kpi-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.kpi-icon-badge {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.kpi-delta-pill,
.kpi-status-pill {
  display: inline-flex;
  align-items: center;
  font-size: 0.7rem;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 999px;
  white-space: nowrap;
}

.delta-up {
  background: rgba(16, 185, 129, 0.14);
  color: #059669;
}

.home-dark .delta-up {
  color: #34d399;
}

.delta-down {
  background: rgba(220, 38, 38, 0.14);
  color: #dc2626;
}

.home-dark .delta-down {
  color: #f87171;
}

.delta-flat {
  background: rgba(148, 163, 184, 0.14);
  color: #64748b;
}

.kpi-card-body {
  min-width: 0;
}

.kpi-card-label {
  display: block;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  opacity: 0.72;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.kpi-card-metric {
  display: flex;
  align-items: baseline;
  gap: 5px;
  margin-top: 4px;
}

.kpi-card-value {
  font-size: 1.48rem;
  font-weight: 800;
  line-height: 1.1;
  letter-spacing: -0.02em;
}

.kpi-card-unit {
  font-size: 0.78rem;
  font-weight: 700;
  opacity: 0.65;
}

.kpi-card-footer {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 8px;
}

.kpi-card-meta {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.kpi-meta-primary {
  font-size: 0.74rem;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.kpi-meta-secondary {
  font-size: 0.68rem;
  opacity: 0.65;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.kpi-sparkline-box {
  width: 82px;
  height: 28px;
  flex-shrink: 0;
}

.kpi-sparkline-svg {
  width: 100%;
  height: 100%;
  display: block;
}

/* ============================================================
   4. Module Launchpad
   ============================================================ */
.launchpad-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  flex-wrap: wrap;
}

.launchpad-search-box {
  width: 270px;
  max-width: 100%;
}

.category-chips-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.category-chip {
  transition: transform 130ms var(--home-ease-out), background-color 150ms ease;
}

.category-chip:active {
  transform: scale(0.96);
}

.cat-count {
  opacity: 0.8;
  font-size: 0.68rem;
}

.modules-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.module-tile {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 14px 16px;
  min-height: 76px;
  border-radius: 14px;
  border: 1px solid;
  cursor: pointer;
  min-width: 0;
  transition: transform 170ms var(--home-ease-out), border-color 170ms ease, background-color 170ms ease, box-shadow 170ms ease;
}

.home-light .module-tile {
  background: #f8fafc;
  border-color: rgba(15, 23, 42, 0.06);
}

.home-dark .module-tile {
  background: rgba(11, 15, 25, 0.58);
  border-color: rgba(255, 255, 255, 0.06);
}

.module-tile:active {
  transform: scale(0.985);
}

.module-tile-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: transform 170ms var(--home-ease-out);
}

.module-tile-copy {
  flex: 1;
  min-width: 0;
}

.module-tile-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.module-tile-title {
  font-size: 0.86rem;
  font-weight: 700;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.module-tile-arrow {
  opacity: 0;
  transform: translateX(-4px);
  color: var(--mod-accent, #42a5f5);
  transition: opacity 160ms ease, transform 160ms var(--home-ease-out);
  flex-shrink: 0;
}

.module-tile-desc {
  margin: 3px 0 0;
  font-size: 0.73rem;
  line-height: 1.35;
  opacity: 0.68;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.launchpad-empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 44px 16px;
}

/* ============================================================
   5. Live Operations Pulse & AI Quick-Ask
   ============================================================ */
.pulse-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.pulse-live-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}

.feed-filter-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.feed-filter-pill {
  border: 1px solid transparent;
  border-radius: 8px;
  padding: 4px 10px;
  font-size: 0.72rem;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  color: inherit;
  opacity: 0.72;
  transition: background-color 150ms ease, color 150ms ease, border-color 150ms ease, opacity 150ms ease, transform 120ms var(--home-ease-out);
}

.home-light .feed-filter-pill {
  background: #f1f5f9;
}

.home-dark .feed-filter-pill {
  background: rgba(255, 255, 255, 0.05);
}

.feed-filter-pill.is-active {
  opacity: 1;
  background: rgba(66, 165, 245, 0.14);
  border-color: rgba(66, 165, 245, 0.35);
  color: #1976d2;
}

.home-dark .feed-filter-pill.is-active {
  color: #42a5f5;
}

.feed-filter-pill:active {
  transform: scale(0.96);
}

.feed-scroll-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 368px;
  overflow-y: auto;
  padding-right: 2px;
}

.feed-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid;
  cursor: pointer;
  min-width: 0;
  transition: transform 160ms var(--home-ease-out), border-color 160ms ease, background-color 160ms ease;
}

.home-light .feed-row {
  background: #f8fafc;
  border-color: rgba(15, 23, 42, 0.06);
}

.home-dark .feed-row {
  background: rgba(11, 15, 25, 0.55);
  border-color: rgba(255, 255, 255, 0.06);
}

.feed-row:active {
  transform: scale(0.985);
}

.feed-row-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.feed-row-body {
  flex: 1;
  min-width: 0;
}

.feed-row-top,
.feed-row-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.feed-row-title {
  font-size: 0.8rem;
  font-weight: 700;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.feed-row-time {
  font-size: 0.68rem;
  opacity: 0.62;
  flex-shrink: 0;
}

.feed-row-subtitle {
  font-size: 0.72rem;
  opacity: 0.72;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.feed-row-metric {
  font-size: 0.72rem;
  font-weight: 700;
  color: #059669;
  flex-shrink: 0;
}

.home-dark .feed-row-metric {
  color: #34d399;
}

.feed-empty-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 36px 12px;
}

/* AI Quick-Prompt Card */
.ai-copilot-card {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, #1565c0 0%, #1e88e5 45%, #42a5f5 100%) !important;
  color: #ffffff;
  box-shadow: 0 10px 26px -8px rgba(21, 101, 192, 0.4) !important;
}

.ai-copilot-glow {
  position: absolute;
  top: -40%;
  right: -20%;
  width: 200px;
  height: 200px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.22) 0%, transparent 72%);
  pointer-events: none;
}

.ai-copilot-inner {
  position: relative;
  z-index: 1;
}

.ai-copilot-icon-box {
  width: 38px;
  height: 38px;
  border-radius: 11px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.ai-prompts-stack {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.ai-starter-btn {
  display: flex;
  align-items: center;
  width: 100%;
  text-align: left;
  padding: 9px 12px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.22);
  background: rgba(255, 255, 255, 0.14);
  color: #ffffff;
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  min-width: 0;
  transition: transform 150ms var(--home-ease-out), background-color 150ms ease;
}

.ai-starter-text {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.ai-starter-btn:active {
  transform: scale(0.985);
}

/* ============================================================
   6. Pointer-Gated Hover Motion & Reduced Motion
   ============================================================ */
@media (hover: hover) and (pointer: fine) {
  .hero-cta-btn:hover {
    transform: translateY(-1px);
  }

  .kpi-card--clickable:hover {
    transform: translateY(-3px);
    border-color: var(--kpi-accent, #42a5f5) !important;
    box-shadow: 0 12px 24px -10px rgba(15, 23, 42, 0.16);
  }

  .home-dark .kpi-card--clickable:hover {
    box-shadow: 0 14px 28px -10px rgba(0, 0, 0, 0.65);
  }

  .module-tile:hover {
    transform: translateY(-2px);
    border-color: var(--mod-accent, #42a5f5);
  }

  .home-light .module-tile:hover {
    background: #ffffff;
    box-shadow: 0 8px 20px -8px rgba(15, 23, 42, 0.14);
  }

  .home-dark .module-tile:hover {
    background: #1a243d;
    box-shadow: 0 10px 24px -8px rgba(0, 0, 0, 0.55);
  }

  .module-tile:hover .module-tile-icon {
    transform: scale(1.06);
  }

  .module-tile:hover .module-tile-arrow {
    opacity: 1;
    transform: translateX(0);
  }

  .feed-row:hover {
    transform: translateX(2px);
    border-color: var(--act-accent, #42a5f5);
  }

  .home-light .feed-row:hover {
    background: #ffffff;
  }

  .home-dark .feed-row:hover {
    background: #1a243d;
  }

  .ai-starter-btn:hover {
    background: rgba(255, 255, 255, 0.24);
    transform: translateY(-1px);
  }

  .attention-pill:hover {
    transform: translateY(-1px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .telemetry-pulse-dot.is-live,
  .pulse-live-dot.is-live {
    animation: none;
  }

  .hero-cta-btn,
  .attention-pill,
  .period-toggle-btn,
  .kpi-card,
  .category-chip,
  .module-tile,
  .module-tile-icon,
  .module-tile-arrow,
  .feed-filter-pill,
  .feed-row,
  .ai-starter-btn {
    transition: opacity 160ms ease, background-color 160ms ease, border-color 160ms ease !important;
    transform: none !important;
  }
}

/* ============================================================
   7. Responsive Breakpoints (1280px / 768px / 360px)
   ============================================================ */
@media (max-width: 1279px) {
  .kpi-grid-5 {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 959px) {
  .kpi-grid-5 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 768px) {
  .home-hero-banner {
    padding: 18px 16px;
  }

  .hero-identity {
    flex: 1 1 100%;
    align-items: flex-start;
  }

  .hero-actions-cluster {
    width: 100%;
  }

  .launchpad-search-box {
    width: 100%;
  }
}

@media (max-width: 600px) {
  .kpi-grid-5,
  .modules-grid {
    grid-template-columns: 1fr;
  }

  .hero-title {
    font-size: 1.24rem;
  }

  .hero-emblem-box {
    width: 52px;
    height: 52px;
  }

  .hero-actions-cluster .hero-cta-btn {
    flex: 1 1 auto;
    min-width: 0;
    max-width: 100%;
  }
}

@media (max-width: 520px) {
  .hero-identity {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }
}

@media (max-width: 460px) {
  .hero-actions-cluster .hero-cta-btn {
    flex: 1 1 100%;
    width: 100%;
  }
}
</style>
