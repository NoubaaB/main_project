<template>
  <div
    class="ai-proactive-panel ai-panel-container d-flex flex-column h-100 min-h-0"
    :class="isDark ? 'ai-proactive-panel--dark' : 'ai-proactive-panel--light'"
    :dir="isRtl ? 'rtl' : 'auto'"
  >
    <!-- ── PINNED TOP CHROME (HEADER + KPI STRIP + SUB-TABS) ── -->
    <div class="ai-proactive-chrome flex-shrink-0">
      <!-- Top Header Bar -->
      <div class="ai-proactive-header-row">
        <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
          <div class="ai-proactive-hero-badge d-flex align-center justify-center rounded-lg flex-shrink-0">
            <v-icon size="20" color="white">mdi-shield-search</v-icon>
          </div>

          <div class="min-w-0 flex-grow-1">
            <div class="d-flex align-center ga-2 flex-wrap min-w-0">
              <h2 class="ai-proactive-heading text-truncate">
                {{ $t('ai_proactive_tab') }}
              </h2>

              <span
                class="ai-proactive-status-pill flex-shrink-0"
                :class="store.proactiveEffectiveEnabled ? 'ai-proactive-status-pill--on' : 'ai-proactive-status-pill--off'"
              >
                <span class="ai-proactive-status-dot" />
                {{ store.proactiveEffectiveEnabled ? $t('ai_proactive_enabled_label') : $t('ai_proactive_disabled_label') }}
              </span>

              <v-chip
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                class="ai-proactive-desktop-badge font-weight-bold"
              >
                <v-icon start size="11">mdi-eye-check-outline</v-icon>
                {{ $t('ai_proactive_read_only_badge') }}
              </v-chip>

              <v-chip
                v-if="mutationsLocked"
                size="x-small"
                color="#42A5F5"
                variant="outlined"
                class="ai-proactive-desktop-badge font-weight-bold"
              >
                <v-icon start size="11">mdi-shield-lock-outline</v-icon>
                {{ $t('ai_proactive_mutations_locked') }}
              </v-chip>
            </div>

            <p class="ai-proactive-subtitle text-truncate ma-0">
              {{ $t('ai_proactive_subtitle') }}
            </p>
          </div>
        </div>

        <!-- Compact Header Actions -->
        <div class="ai-proactive-header-actions flex-shrink-0">
          <v-btn
            v-if="auth.canRunAiProactive"
            size="small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn ai-proactive-run-btn text-white font-weight-bold text-none"
            :loading="store.proactiveRunning"
            :disabled="store.proactiveRunning"
            :title="store.proactiveRunning ? $t('ai_proactive_running') : $t('ai_proactive_run_now')"
            @click="store.runProactiveMonitors()"
          >
            <v-icon size="16">mdi-radar</v-icon>
            <span class="ai-proactive-run-label ms-1">
              {{ store.proactiveRunning ? $t('ai_proactive_running') : $t('ai_proactive_run_now') }}
            </span>
          </v-btn>

          <v-btn
            v-if="auth.canRunAiProactive"
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn ai-proactive-report-btn font-weight-bold text-none"
            :loading="store.proactiveGeneratingReport"
            :disabled="store.proactiveGeneratingReport"
            :title="store.proactiveGeneratingReport ? $t('ai_proactive_generating_report') : $t('ai_proactive_generate_report')"
            @click="store.generateProactiveDailyReport()"
          >
            <v-icon size="16">mdi-file-chart-outline</v-icon>
            <span class="ai-proactive-report-label ms-1">
              {{ store.proactiveGeneratingReport ? $t('ai_proactive_generating_report') : $t('ai_proactive_generate_report') }}
            </span>
          </v-btn>

          <v-btn
            icon
            size="small"
            variant="tonal"
            color="#42A5F5"
            class="ai-proactive-btn"
            :loading="store.proactiveLoading || store.proactiveReportsLoading"
            :title="$t('ai_proactive_refresh')"
            :aria-label="$t('ai_proactive_refresh')"
            @click="refreshAll"
          >
            <v-icon size="16">mdi-refresh</v-icon>
          </v-btn>

          <v-btn
            icon
            size="small"
            variant="text"
            color="#42A5F5"
            class="ai-proactive-btn"
            :title="$t('ai_proactive_close')"
            :aria-label="$t('ai_proactive_close')"
            @click="$emit('close')"
          >
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
      </div>

      <!-- Compact Interactive KPI / Severity Strip -->
      <div class="ai-proactive-kpi-strip">
        <button
          type="button"
          class="ai-proactive-kpi-pill ai-proactive-kpi-pill--blue ai-proactive-btn"
          :class="{ 'ai-proactive-kpi-pill--active': activeSubTab === 'alerts' && store.proactiveFilters.unreadOnly }"
          @click="quickSelectUnread"
        >
          <span class="ai-proactive-kpi-dot" style="background: #42A5F5;" />
          <span class="ai-proactive-kpi-label text-truncate">{{ $t('ai_proactive_kpi_unread') }}</span>
          <strong class="ai-proactive-kpi-val ai-tabular-nums" style="color: #42A5F5;">
            {{ Number(store.proactiveCounts?.unread ?? 0) }}
          </strong>
        </button>

        <button
          type="button"
          class="ai-proactive-kpi-pill ai-proactive-kpi-pill--error ai-proactive-btn"
          :class="{ 'ai-proactive-kpi-pill--active': activeSubTab === 'alerts' && store.proactiveFilters.severity === 'critical' }"
          @click="quickSelectSeverity('critical')"
        >
          <span class="ai-proactive-kpi-dot" style="background: #EF5350;" />
          <span class="ai-proactive-kpi-label text-truncate">{{ $t('ai_proactive_kpi_critical') }}</span>
          <strong class="ai-proactive-kpi-val ai-tabular-nums text-error">
            {{ Number(store.proactiveCounts?.critical ?? 0) }}
          </strong>
        </button>

        <button
          type="button"
          class="ai-proactive-kpi-pill ai-proactive-kpi-pill--warning ai-proactive-btn"
          :class="{ 'ai-proactive-kpi-pill--active': activeSubTab === 'alerts' && store.proactiveFilters.severity === 'warning' }"
          @click="quickSelectSeverity('warning')"
        >
          <span class="ai-proactive-kpi-dot" style="background: #F59E0B;" />
          <span class="ai-proactive-kpi-label text-truncate">{{ $t('ai_proactive_kpi_warnings') }}</span>
          <strong class="ai-proactive-kpi-val ai-tabular-nums text-warning">
            {{ Number(store.proactiveCounts?.warning ?? 0) }}
          </strong>
        </button>

        <button
          type="button"
          class="ai-proactive-kpi-pill ai-proactive-kpi-pill--blue ai-proactive-btn"
          :class="{ 'ai-proactive-kpi-pill--active': activeSubTab === 'reports' }"
          @click="activeSubTab = 'reports'"
        >
          <v-icon size="13" color="#42A5F5" class="flex-shrink-0">mdi-file-chart-outline</v-icon>
          <span class="ai-proactive-kpi-label text-truncate">{{ $t('ai_proactive_kpi_reports') }}</span>
          <strong class="ai-proactive-kpi-val ai-tabular-nums" style="color: #42A5F5;">
            {{ store.proactiveReports.length }}
          </strong>
        </button>
      </div>

      <!-- Segmented Sub-Tabs (Alerts | Reports | Push & Health) -->
      <div class="ai-proactive-subtabs" role="tablist">
        <button
          type="button"
          role="tab"
          :aria-selected="activeSubTab === 'alerts'"
          class="ai-proactive-subtab ai-proactive-btn"
          :class="{ 'ai-proactive-subtab--active': activeSubTab === 'alerts' }"
          @click="activeSubTab = 'alerts'"
        >
          <v-icon size="15">mdi-bell-alert-outline</v-icon>
          <span class="text-truncate">{{ $t('ai_proactive_tab_alerts') }}</span>
          <span class="ai-proactive-subtab-badge ai-tabular-nums">{{ filteredProactiveAlerts.length }}</span>
        </button>

        <button
          type="button"
          role="tab"
          :aria-selected="activeSubTab === 'reports'"
          class="ai-proactive-subtab ai-proactive-btn"
          :class="{ 'ai-proactive-subtab--active': activeSubTab === 'reports' }"
          @click="activeSubTab = 'reports'"
        >
          <v-icon size="15">mdi-file-chart-outline</v-icon>
          <span class="text-truncate">{{ $t('ai_proactive_tab_reports') }}</span>
          <span class="ai-proactive-subtab-badge ai-tabular-nums">{{ store.proactiveReports.length }}</span>
        </button>

        <button
          type="button"
          role="tab"
          :aria-selected="activeSubTab === 'settings'"
          class="ai-proactive-subtab ai-proactive-btn"
          :class="{ 'ai-proactive-subtab--active': activeSubTab === 'settings' }"
          @click="activeSubTab = 'settings'"
        >
          <v-icon size="15">mdi-bell-cog-outline</v-icon>
          <span class="text-truncate">{{ $t('ai_proactive_tab_settings') }}</span>
          <span
            class="ai-proactive-health-dot"
            :class="circuitIsOpen || webPush.isBlocked ? 'ai-proactive-health-dot--warn' : (webPush.isEnabled ? 'ai-proactive-health-dot--ok' : 'ai-proactive-health-dot--idle')"
          />
        </button>
      </div>
    </div>

    <!-- ── SCROLLABLE WORKSPACE CONTENT ──────────────────────── -->
    <div class="ai-proactive-scroll ai-panel-scroll ai-scroll-pane flex-grow-1 min-h-0">
      <!-- Kill Switch Warning Banner -->
      <v-alert
        v-if="!store.proactiveEffectiveEnabled"
        type="warning"
        variant="tonal"
        rounded="xl"
        density="compact"
        icon="mdi-power-plug-off-outline"
        class="flex-grow-0 flex-shrink-0"
      >
        <div class="text-body-2 font-weight-bold">{{ $t('ai_proactive_kill_switch_off') }}</div>
        <div class="text-caption mt-1">{{ $t('ai_proactive_kill_switch_hint') }}</div>
      </v-alert>

      <!-- Deep-Link Access Denied Banner (Zero Leakage) -->
      <v-alert
        v-if="store.deepLinkAccessDenied"
        type="warning"
        variant="tonal"
        rounded="xl"
        density="compact"
        icon="mdi-shield-lock-outline"
        closable
        class="flex-grow-0 flex-shrink-0"
        @click:close="store.clearDeepLinkAccessDenied()"
      >
        <div class="text-body-2 font-weight-bold">{{ $t('ai.proactive.changeIntelligence.accessDeniedTitle') }}</div>
        <div class="text-caption mt-1">
          {{ store.deepLinkAccessDeniedMessage || $t('ai.proactive.changeIntelligence.accessDeniedBody') }}
        </div>
      </v-alert>

      <!-- Active Alert Detail Inspection View (Deep-Link or View Details) -->
      <v-card
        v-if="store.activeAlertDetailLoading || store.activeAlertDetail"
        class="ai-proactive-surface-card rounded-xl pa-4 flex-shrink-0"
        elevation="0"
        :style="store.activeAlertDetail ? { borderInlineStart: `4px solid ${severityHex(store.activeAlertDetail.severity)} !important` } : {}"
      >
        <div v-if="store.activeAlertDetailLoading" class="py-2">
          <AiSkeletonLoaders variant="triggers" :count="1" />
        </div>

        <template v-else-if="store.activeAlertDetail">
          <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center flex-wrap ga-2 min-w-0">
              <v-chip
                size="x-small"
                :color="severityChipColor(store.activeAlertDetail.severity)"
                variant="flat"
                class="font-weight-bold text-white"
              >
                <v-icon start size="11">{{ severityIcon(store.activeAlertDetail.severity) }}</v-icon>
                {{ severityLabel(store.activeAlertDetail.severity) }}
              </v-chip>

              <v-chip
                v-if="changeMeta(store.activeAlertDetail).operation"
                size="x-small"
                :color="operationChipColor(changeMeta(store.activeAlertDetail).operation)"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ operationLabel(changeMeta(store.activeAlertDetail).operation) }}
              </v-chip>

              <v-chip
                v-if="isChangeAlert(store.activeAlertDetail)"
                size="x-small"
                :color="sourceBadgeColor(store.activeAlertDetail)"
                :variant="changeMeta(store.activeAlertDetail).mandatory ? 'flat' : 'tonal'"
                :class="{ 'text-white': changeMeta(store.activeAlertDetail).mandatory }"
                class="font-weight-bold"
              >
                {{ sourceBadgeLabel(store.activeAlertDetail) }}
              </v-chip>

              <v-chip
                v-if="changeMeta(store.activeAlertDetail).tableName"
                size="x-small"
                color="#42A5F5"
                variant="outlined"
                class="font-weight-medium"
              >
                {{ $t('ai.proactive.changeIntelligence.tableLabel') }}: {{ changeMeta(store.activeAlertDetail).tableName }}
              </v-chip>
            </div>

            <div class="d-flex align-center ga-2">
              <v-btn
                v-if="alertTargetRoute(store.activeAlertDetail)"
                size="x-small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-white text-none font-weight-bold px-3"
                prepend-icon="mdi-open-in-new"
                :loading="openingRecordKey === alertActionKey(store.activeAlertDetail)"
                :disabled="store.activeAlertDetailLoading || openingRecordKey === alertActionKey(store.activeAlertDetail)"
                @click="openAlertRecord(store.activeAlertDetail)"
              >
                {{ $t('ai.proactive.changeIntelligence.openRecord') }}
              </v-btn>

              <v-btn
                icon="mdi-close"
                size="x-small"
                variant="text"
                color="#42A5F5"
                class="ai-proactive-btn"
                :title="$t('ai_proactive_close')"
                @click="store.clearActiveAlertDetail()"
              />
            </div>
          </div>

          <div class="text-subtitle-2 font-weight-bold text-start mb-1">
            {{ store.resolveProactiveAlertTitle(store.activeAlertDetail) }}
          </div>
          <div class="text-body-2 text-medium-emphasis text-start mb-3">
            {{ store.resolveProactiveAlertSummary(store.activeAlertDetail) }}
          </div>

          <div class="ai-proactive-detail-meta-grid mb-3">
            <div v-if="changeMeta(store.activeAlertDetail).evaluationUuid" class="ai-proactive-detail-meta-item">
              <div class="text-caption text-medium-emphasis">{{ $t('ai.proactive.changeIntelligence.evaluationUuid') }}</div>
              <div class="text-caption font-weight-bold text-truncate ai-proactive-mono">
                {{ changeMeta(store.activeAlertDetail).evaluationUuid }}
              </div>
            </div>
            <div v-if="changeMeta(store.activeAlertDetail).ruleCode" class="ai-proactive-detail-meta-item">
              <div class="text-caption text-medium-emphasis">{{ $t('ai.proactive.changeIntelligence.ruleCode') }}</div>
              <div class="text-caption font-weight-bold">{{ changeMeta(store.activeAlertDetail).ruleCode }}</div>
            </div>
            <div v-if="changeMeta(store.activeAlertDetail).module" class="ai-proactive-detail-meta-item">
              <div class="text-caption text-medium-emphasis">{{ $t('ai.proactive.changeIntelligence.moduleLabel') }}</div>
              <div class="text-caption font-weight-bold">{{ moduleDisplayLabel(changeMeta(store.activeAlertDetail).module) }}</div>
            </div>
            <div v-if="changeMeta(store.activeAlertDetail).actorName" class="ai-proactive-detail-meta-item">
              <div class="text-caption text-medium-emphasis">{{ $t('ai.proactive.changeIntelligence.actorLabel') }}</div>
              <div class="text-caption font-weight-bold">{{ changeMeta(store.activeAlertDetail).actorName }}</div>
            </div>
            <div class="ai-proactive-detail-meta-item">
              <div class="text-caption text-medium-emphasis">
                {{ $t('ai.proactive.changeIntelligence.recordCount', { count: changeMeta(store.activeAlertDetail).recordCount }) }}
              </div>
              <div class="text-caption font-weight-bold ai-tabular-nums">
                {{ changeMeta(store.activeAlertDetail).recordCount }}
              </div>
            </div>
          </div>

          <!-- Changed Fields Diffs -->
          <div class="mb-3">
            <div class="text-caption font-weight-bold mb-2 d-flex align-center ga-1" style="color: #42A5F5;">
              <v-icon size="15" color="#42A5F5">mdi-file-compare</v-icon>
              <span>{{ $t('ai.proactive.changeIntelligence.changedFields') }}</span>
            </div>

            <div v-if="extractChangedFieldDiffs(store.activeAlertDetail).length > 0" class="d-flex flex-column ga-2">
              <div
                v-for="diff in extractChangedFieldDiffs(store.activeAlertDetail)"
                :key="diff.field"
                class="ai-proactive-diff-row rounded-lg pa-2 d-flex align-center justify-space-between flex-wrap ga-2 text-caption"
              >
                <span class="font-weight-bold">{{ formatMetricLabel(diff.field) }}</span>
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-chip v-if="diff.hasBefore" size="x-small" color="error" variant="tonal">
                    {{ $t('ai.proactive.changeIntelligence.beforeValue') }}: {{ diff.before }}
                  </v-chip>
                  <v-icon v-if="diff.hasBefore && diff.hasAfter" size="14" color="#42A5F5">mdi-arrow-right</v-icon>
                  <v-chip v-if="diff.hasAfter" size="x-small" color="success" variant="tonal">
                    {{ $t('ai.proactive.changeIntelligence.afterValue') }}: {{ diff.after }}
                  </v-chip>
                </div>
              </div>
            </div>

            <div v-else class="text-caption text-medium-emphasis">
              {{ $t('ai.proactive.changeIntelligence.noFieldDiffs') }}
            </div>
          </div>

          <!-- Delivery Channel Outcomes -->
          <div v-if="extractDeliveries(store.activeAlertDetail).length > 0">
            <div class="text-caption font-weight-bold mb-2 d-flex align-center ga-1" style="color: #42A5F5;">
              <v-icon size="15" color="#42A5F5">mdi-send-check-outline</v-icon>
              <span>{{ $t('ai.proactive.changeIntelligence.deliveriesTitle') }}</span>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <v-chip
                v-for="(del, idx) in extractDeliveries(store.activeAlertDetail)"
                :key="del.id || idx"
                size="x-small"
                :color="deliveryStatusColor(del.status)"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ del.channel }} · {{ deliveryStatusLabel(del.status) }}
              </v-chip>
            </div>
          </div>
        </template>
      </v-card>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- SUB-TAB 1: ALERTS                                       -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <template v-if="activeSubTab === 'alerts'">
        <!-- Practical Collapsible Filter Bar -->
        <v-card class="ai-proactive-surface-card rounded-xl pa-3 flex-shrink-0" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <!-- Severity Pills -->
            <div class="d-flex align-center flex-wrap ga-1">
              <v-btn
                v-for="sev in severityOptions"
                :key="sev.value"
                size="x-small"
                rounded="pill"
                :variant="store.proactiveFilters.severity === sev.value ? 'flat' : 'tonal'"
                :color="store.proactiveFilters.severity === sev.value ? sev.activeColor : '#42A5F5'"
                class="ai-proactive-btn text-none font-weight-bold px-3"
                :class="{ 'text-white': store.proactiveFilters.severity === sev.value }"
                @click="setSeverityFilter(sev.value)"
              >
                {{ sev.label }}
              </v-btn>
            </div>

            <!-- Right Filter Controls -->
            <div class="d-flex align-center flex-wrap ga-2">
              <v-btn
                size="x-small"
                rounded="pill"
                :variant="store.proactiveFilters.unreadOnly ? 'flat' : 'tonal'"
                color="#42A5F5"
                class="ai-proactive-btn text-none font-weight-bold px-3"
                :class="{ 'text-white': store.proactiveFilters.unreadOnly }"
                prepend-icon="mdi-email-outline"
                @click="toggleUnreadFilter(!store.proactiveFilters.unreadOnly)"
              >
                {{ $t('ai_proactive_filter_unread') }}
              </v-btn>

              <v-btn
                size="x-small"
                rounded="pill"
                :variant="filtersDrawerOpen || activeExtraFilterCount > 0 ? 'tonal' : 'outlined'"
                color="#42A5F5"
                class="ai-proactive-btn text-none font-weight-bold px-3"
                :prepend-icon="filtersDrawerOpen ? 'mdi-chevron-up' : 'mdi-tune-variant'"
                @click="filtersDrawerOpen = !filtersDrawerOpen"
              >
                <span>{{ $t('filters') }}</span>
                <v-chip
                  v-if="activeExtraFilterCount > 0"
                  size="x-small"
                  color="#42A5F5"
                  variant="flat"
                  class="ms-1 text-white font-weight-bold ai-tabular-nums"
                  style="height: 16px; min-width: 16px; padding-inline: 5px;"
                >
                  {{ activeExtraFilterCount }}
                </v-chip>
              </v-btn>

              <v-btn
                v-if="hasAnyActiveFilter"
                size="x-small"
                rounded="pill"
                variant="tonal"
                color="warning"
                class="ai-proactive-btn text-none font-weight-bold px-2"
                prepend-icon="mdi-filter-remove-outline"
                @click="resetAllFilters"
              >
                {{ $t('reset_filters') }}
              </v-btn>
            </div>
          </div>

          <!-- Expandable AddCharge-Styled Filter Drawer -->
          <v-expand-transition>
            <div v-show="filtersDrawerOpen" class="ai-proactive-filter-drawer pt-3 mt-3">
              <div class="ai-proactive-filter-grid">
                <v-select
                  :model-value="store.proactiveFilters.category"
                  :items="categoryOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('ai_proactive_filter_category')"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#42A5F5"
                  hide-details
                  class="ai-input-outlined text-ai-input"
                  @update:model-value="setCategoryFilter"
                />

                <v-select
                  v-if="store.proactiveFilters.category === 'change_intelligence' || availableAlertModules.length > 0"
                  v-model="selectedModuleFilter"
                  :items="moduleFilterItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('ai.proactive.changeIntelligence.filterModule')"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#42A5F5"
                  hide-details
                  class="ai-input-outlined text-ai-input"
                />

                <v-select
                  v-if="store.proactiveFilters.category === 'change_intelligence' || availableAlertOperations.length > 0"
                  v-model="selectedOperationFilter"
                  :items="operationFilterItems"
                  item-title="title"
                  item-value="value"
                  :label="$t('ai.proactive.changeIntelligence.filterOperation')"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#42A5F5"
                  hide-details
                  class="ai-input-outlined text-ai-input"
                />
              </div>

              <div class="d-flex align-center flex-wrap ga-4 mt-3">
                <v-switch
                  :model-value="store.proactiveFilters.unreadOnly"
                  :label="$t('ai_proactive_filter_unread')"
                  color="#42A5F5"
                  density="compact"
                  hide-details
                  inset
                  @update:model-value="toggleUnreadFilter"
                />

                <v-switch
                  :model-value="store.proactiveFilters.includeDismissed"
                  :label="$t('ai_proactive_include_dismissed')"
                  color="#42A5F5"
                  density="compact"
                  hide-details
                  inset
                  @update:model-value="toggleDismissedFilter"
                />
              </div>
            </div>
          </v-expand-transition>
        </v-card>

        <!-- Loading Skeleton -->
        <AiSkeletonLoaders
          v-if="store.proactiveLoading && store.proactiveAlerts.length === 0"
          variant="triggers"
          :count="3"
          class="flex-shrink-0"
        />

        <!-- Empty Alerts Card -->
        <v-card
          v-else-if="filteredProactiveAlerts.length === 0"
          class="ai-proactive-empty rounded-xl pa-6 text-center flex-shrink-0"
          elevation="0"
        >
          <div class="ai-proactive-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
            <v-icon size="28" color="#42A5F5">mdi-shield-check-outline</v-icon>
          </div>
          <div class="text-subtitle-2 font-weight-bold mb-1">{{ $t('ai_proactive_no_alerts') }}</div>
          <div class="text-caption text-medium-emphasis mx-auto mb-3" style="max-width: 400px;">
            {{ $t('ai_proactive_no_alerts_hint') }}
          </div>
          <v-btn
            v-if="hasAnyActiveFilter"
            size="small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="ai-proactive-btn text-none font-weight-bold"
            prepend-icon="mdi-filter-remove-outline"
            @click="resetAllFilters"
          >
            {{ $t('reset_filters') }}
          </v-btn>
        </v-card>

        <!-- Elevated Alert Cards Feed -->
        <div v-else class="ai-proactive-alerts-list">
          <article
            v-for="alert in filteredProactiveAlerts"
            :key="alert.id || alert.alert_uuid"
            class="ai-proactive-alert-card ai-card-surface rounded-xl"
            :class="{ 'ai-proactive-alert-card--unread': !store.isProactiveAlertRead(alert) }"
            :style="{ borderInlineStart: `4px solid ${severityHex(alert.severity)} !important` }"
          >
            <!-- Top Meta Badges + Timestamp -->
            <div class="ai-proactive-alert-meta">
              <div class="d-flex align-center flex-wrap ga-1 min-w-0 flex-grow-1">
                <span
                  v-if="!store.isProactiveAlertRead(alert)"
                  class="ai-proactive-unread-dot flex-shrink-0 me-1"
                />

                <v-chip
                  size="x-small"
                  :color="severityChipColor(alert.severity)"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="11">{{ severityIcon(alert.severity) }}</v-icon>
                  {{ severityLabel(alert.severity) }}
                </v-chip>

                <v-chip
                  v-if="alert.category"
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ categoryLabel(alert.category) }}
                </v-chip>

                <!-- Change Intelligence Badges -->
                <template v-if="isChangeAlert(alert)">
                  <v-chip
                    v-if="changeMeta(alert).operation"
                    size="x-small"
                    :color="operationChipColor(changeMeta(alert).operation)"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ operationLabel(changeMeta(alert).operation) }}
                  </v-chip>

                  <v-chip
                    size="x-small"
                    :color="sourceBadgeColor(alert)"
                    :variant="changeMeta(alert).mandatory ? 'flat' : 'outlined'"
                    :class="{ 'text-white': changeMeta(alert).mandatory }"
                    class="font-weight-bold"
                  >
                    {{ sourceBadgeLabel(alert) }}
                  </v-chip>

                  <v-chip
                    v-if="changeMeta(alert).tableName"
                    size="x-small"
                    color="#42A5F5"
                    variant="outlined"
                    class="font-weight-medium ai-proactive-mono"
                  >
                    {{ changeMeta(alert).tableName }}
                  </v-chip>

                  <v-chip
                    v-if="changeMeta(alert).recordCount > 1"
                    size="x-small"
                    color="warning"
                    variant="tonal"
                    class="font-weight-bold ai-tabular-nums"
                  >
                    <v-icon start size="11">mdi-layers-triple-outline</v-icon>
                    {{ $t('ai.proactive.changeIntelligence.bulkGroupedBadge') }} · {{ $t('ai.proactive.changeIntelligence.recordCount', { count: changeMeta(alert).recordCount }) }}
                  </v-chip>
                </template>

                <v-chip
                  v-if="alert.module_key"
                  size="x-small"
                  color="#42A5F5"
                  variant="outlined"
                  class="font-weight-medium"
                >
                  {{ moduleDisplayLabel(alert.module_key) }}
                </v-chip>

                <v-chip
                  v-if="Number(alert.occurrence_count || 1) > 1"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold ai-tabular-nums"
                >
                  <v-icon start size="11">mdi-repeat</v-icon>
                  {{ $t('ai_proactive_occurrences', { count: Number(alert.occurrence_count) }) }}
                </v-chip>

                <v-chip
                  v-if="isCooldownActive(alert)"
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  <v-icon start size="11">mdi-timer-sand</v-icon>
                  {{ $t('ai_proactive_cooldown_active') }}
                </v-chip>

                <v-chip
                  v-if="store.isProactiveAlertDismissed(alert)"
                  size="x-small"
                  color="grey"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('ai_proactive_dismissed') }}
                </v-chip>

                <v-chip
                  v-if="alert.proposal_id || alert.proposal"
                  size="x-small"
                  color="#42A5F5"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="11">mdi-shield-check-outline</v-icon>
                  {{ $t('ai_proactive_proposal_staged') }}
                </v-chip>

                <v-chip
                  v-else-if="alert.recommended_action && alert.recommended_action.executable === false"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">mdi-shield-lock-outline</v-icon>
                  {{ $t('ai_proactive_proposal_non_executable') }}
                </v-chip>
              </div>

              <span
                v-if="alert.last_detected_at || alert.first_detected_at || alert.created_at"
                class="ai-proactive-timestamp ai-tabular-nums flex-shrink-0"
              >
                {{ $t('ai_proactive_last_seen', { time: formatDateTime(alert.last_detected_at || alert.first_detected_at || alert.created_at) }) }}
              </span>
            </div>

            <!-- Title & Concise Summary -->
            <div class="ai-proactive-alert-title text-start">
              {{ store.resolveProactiveAlertTitle(alert) }}
            </div>
            <div class="ai-proactive-alert-summary text-start">
              {{ store.resolveProactiveAlertSummary(alert) }}
            </div>

            <!-- Change Intelligence Diff Summary -->
            <div v-if="isChangeAlert(alert) && extractChangedFieldDiffs(alert).length > 0" class="d-flex flex-wrap ga-1">
              <v-chip
                v-for="diff in extractChangedFieldDiffs(alert).slice(0, 4)"
                :key="diff.field"
                size="x-small"
                color="#42A5F5"
                variant="outlined"
                class="font-weight-medium"
              >
                <span class="me-1">{{ formatMetricLabel(diff.field) }}:</span>
                <strong v-if="diff.hasBefore && diff.hasAfter">{{ diff.before }} → {{ diff.after }}</strong>
                <strong v-else-if="diff.hasBefore">{{ diff.before }}</strong>
                <strong v-else>{{ diff.after }}</strong>
              </v-chip>
            </div>

            <!-- Metrics Snapshot Chips -->
            <div v-if="!isChangeAlert(alert) && alertMetricEntries(alert).length > 0" class="d-flex flex-wrap ga-1">
              <v-chip
                v-for="m in alertMetricEntries(alert)"
                :key="m.key"
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                class="font-weight-medium ai-tabular-nums"
              >
                <span class="text-medium-emphasis me-1">{{ m.label }}:</span>
                <strong>{{ m.value }}</strong>
              </v-chip>
            </div>

            <!-- Responsive Action Bar (Zero Clipped Buttons) -->
            <div class="ai-proactive-alert-actions">
              <!-- Primary Investigation / Action Group -->
              <div class="d-flex align-center flex-wrap ga-1">
                <v-btn
                  v-if="auth.canAccessAiChat"
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  prepend-icon="mdi-robot-outline"
                  @click="emitAskAi(alert)"
                >
                  {{ $t('ai_proactive_ask_ai') }}
                </v-btn>

                <v-btn
                  v-if="canStageProposal(alert)"
                  size="x-small"
                  variant="flat"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-proactive-btn text-white text-none font-weight-bold px-3"
                  :loading="store.proactivePreparingProposalId === alert.id"
                  prepend-icon="mdi-shield-check-outline"
                  @click="store.prepareProactiveProposal(alert)"
                >
                  {{ store.proactivePreparingProposalId === alert.id ? $t('ai_proactive_preparing_proposal') : $t('ai_proactive_prepare_proposal') }}
                </v-btn>

                <v-btn
                  v-if="alertTargetRoute(alert)"
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  prepend-icon="mdi-open-in-new"
                  :loading="openingRecordKey === alertActionKey(alert)"
                  :disabled="openingRecordKey === alertActionKey(alert)"
                  @click="openAlertRecord(alert)"
                >
                  {{ isChangeAlert(alert) ? $t('ai.proactive.changeIntelligence.openRecord') : $t('ai_proactive_open_module') }}
                </v-btn>

                <v-btn
                  v-if="isChangeAlert(alert) && alert.alert_uuid"
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  prepend-icon="mdi-eye-outline"
                  @click="store.openAlertByUuid(alert.alert_uuid)"
                >
                  {{ $t('ai.proactive.changeIntelligence.viewDetails') }}
                </v-btn>
              </div>

              <!-- Triage Group (Read / Snooze / Dismiss) -->
              <div class="d-flex align-center flex-wrap ga-1">
                <v-btn
                  size="x-small"
                  variant="text"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  :loading="store.proactiveAlertActionId === alert.id"
                  :prepend-icon="store.isProactiveAlertRead(alert) ? 'mdi-email-mark-as-unread' : 'mdi-email-open-outline'"
                  @click="store.markProactiveAlertRead(alert, !store.isProactiveAlertRead(alert))"
                >
                  {{ store.isProactiveAlertRead(alert) ? $t('ai_proactive_mark_unread') : $t('ai_proactive_mark_read') }}
                </v-btn>

                <v-btn
                  v-if="!store.isProactiveAlertDismissed(alert)"
                  size="x-small"
                  variant="text"
                  color="warning"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  :loading="store.proactiveAlertActionId === alert.id"
                  prepend-icon="mdi-clock-outline"
                  @click="store.dismissProactiveAlert(alert, 4)"
                >
                  {{ $t('ai_proactive_snooze_4h') }}
                </v-btn>

                <v-btn
                  v-if="!store.isProactiveAlertDismissed(alert)"
                  size="x-small"
                  variant="text"
                  color="red-lighten-1"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  :loading="store.proactiveAlertActionId === alert.id"
                  prepend-icon="mdi-close-circle-outline"
                  @click="store.dismissProactiveAlert(alert, null)"
                >
                  {{ $t('ai_proactive_dismiss') }}
                </v-btn>
              </div>
            </div>
          </article>
        </div>
      </template>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- SUB-TAB 2: DAILY INTELLIGENCE REPORTS                   -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <template v-else-if="activeSubTab === 'reports'">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 flex-shrink-0">
          <div class="d-flex align-center ga-2">
            <v-icon size="18" color="#42A5F5">mdi-file-chart-outline</v-icon>
            <span class="text-subtitle-2 font-weight-bold">{{ $t('ai_proactive_reports_section') }}</span>
            <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold ai-tabular-nums">
              {{ store.proactiveReports.length }}
            </v-chip>
          </div>

          <v-btn
            v-if="auth.canRunAiProactive"
            size="x-small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn text-white text-none font-weight-bold px-3"
            :loading="store.proactiveGeneratingReport"
            :disabled="store.proactiveGeneratingReport"
            prepend-icon="mdi-plus"
            @click="store.generateProactiveDailyReport()"
          >
            {{ store.proactiveGeneratingReport ? $t('ai_proactive_generating_report') : $t('ai_proactive_generate_report') }}
          </v-btn>
        </div>

        <AiSkeletonLoaders
          v-if="store.proactiveReportsLoading && store.proactiveReports.length === 0"
          variant="triggers"
          :count="2"
          class="flex-shrink-0"
        />

        <v-card
          v-else-if="store.proactiveReports.length === 0"
          class="ai-proactive-empty rounded-xl pa-6 text-center flex-shrink-0"
          elevation="0"
        >
          <div class="ai-proactive-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
            <v-icon size="26" color="#42A5F5">mdi-newspaper-variant-outline</v-icon>
          </div>
          <div class="text-subtitle-2 font-weight-bold mb-1">{{ $t('ai_proactive_no_reports') }}</div>
          <div class="text-caption text-medium-emphasis mx-auto" style="max-width: 420px;">
            {{ $t('ai_proactive_no_reports_hint') }}
          </div>
        </v-card>

        <div v-else class="ai-proactive-reports-grid">
          <v-card
            v-for="report in store.proactiveReports"
            :key="report.id || report.report_uuid"
            class="ai-proactive-surface-card rounded-xl pa-4 d-flex flex-column ga-3"
            elevation="0"
          >
            <div class="min-w-0">
              <div class="d-flex align-center flex-wrap ga-1 mb-2">
                <v-chip size="x-small" color="#42A5F5" variant="flat" class="font-weight-bold text-white ai-tabular-nums">
                  <v-icon start size="11">mdi-calendar-today</v-icon>
                  {{ formatReportDate(report.report_date) }}
                </v-chip>

                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                  {{ report.generated_via || 'deterministic' }}
                </v-chip>

                <v-chip
                  size="x-small"
                  :color="report.email_status === 'prepared' ? 'warning' : '#42A5F5'"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">
                    {{ report.email_status === 'prepared' ? 'mdi-email-edit-outline' : 'mdi-email-off-outline' }}
                  </v-icon>
                  {{ report.email_status === 'prepared' ? $t('ai_proactive_email_prepared_badge') : $t('ai_proactive_email_disabled_badge') }}
                </v-chip>
              </div>

              <div class="text-subtitle-2 font-weight-bold text-start">
                {{ report.title }}
              </div>
            </div>

            <!-- Compact Report Metrics Preview -->
            <div v-if="reportMetricEntries(report).length > 0" class="d-flex flex-wrap ga-1">
              <v-chip
                v-for="rm in reportMetricEntries(report)"
                :key="rm.key"
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                class="font-weight-medium ai-tabular-nums"
              >
                <span class="text-medium-emphasis me-1">{{ rm.label }}:</span>
                <strong>{{ rm.value }}</strong>
              </v-chip>
            </div>

            <!-- Report Preview & Export Buttons -->
            <div class="ai-proactive-report-actions mt-auto pt-2 d-flex align-center flex-wrap ga-2">
              <v-btn
                size="x-small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-white text-none font-weight-bold px-3"
                prepend-icon="mdi-eye-outline"
                @click="openReportPreview(report)"
              >
                {{ $t('ai_proactive_preview_report') }}
              </v-btn>

              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-none font-weight-bold"
                :loading="store.proactiveExportingReportId === `${report.id}:json`"
                prepend-icon="mdi-code-json"
                @click="store.exportProactiveReport(report, 'json')"
              >
                {{ $t('ai_proactive_export_json') }}
              </v-btn>

              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-none font-weight-bold"
                :loading="store.proactiveExportingReportId === `${report.id}:markdown`"
                prepend-icon="mdi-language-markdown-outline"
                @click="store.exportProactiveReport(report, 'markdown')"
              >
                {{ $t('ai_proactive_export_markdown') }}
              </v-btn>

              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-none font-weight-bold"
                :loading="store.proactiveExportingReportId === `${report.id}:csv`"
                prepend-icon="mdi-file-delimited-outline"
                @click="store.exportProactiveReport(report, 'csv')"
              >
                {{ $t('ai_proactive_export_csv') }}
              </v-btn>
            </div>
          </v-card>
        </div>
      </template>

      <!-- ═══════════════════════════════════════════════════════ -->
      <!-- SUB-TAB 3: PUSH PREFERENCES, GUARDRAILS & OBSERVABILITY -->
      <!-- ═══════════════════════════════════════════════════════ -->
      <template v-else-if="activeSubTab === 'settings'">
        <!-- 1. Guardrails & Runtime Status Card -->
        <v-card class="ai-proactive-surface-card rounded-xl pa-4 flex-shrink-0" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2 text-subtitle-2 font-weight-bold">
              <v-avatar size="30" rounded="lg" color="#42A5F5" variant="tonal">
                <v-icon size="17" color="#42A5F5">mdi-shield-check-outline</v-icon>
              </v-avatar>
              <span>{{ $t('ai_proactive_status_panel_title') }}</span>
            </div>

            <div class="d-flex align-center flex-wrap ga-1">
              <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                <v-icon start size="11">mdi-eye-check-outline</v-icon>
                {{ $t('ai_proactive_read_only_badge') }}
              </v-chip>
              <v-chip v-if="mutationsLocked" size="x-small" color="#42A5F5" variant="outlined" class="font-weight-bold">
                <v-icon start size="11">mdi-shield-lock-outline</v-icon>
                {{ $t('ai_proactive_mutations_locked') }}
              </v-chip>
            </div>
          </div>

          <div class="d-flex align-center flex-wrap ga-2">
            <v-chip
              size="x-small"
              :color="store.proactiveStatus?.event_driven_enabled ? 'success' : '#42A5F5'"
              variant="tonal"
              class="font-weight-medium"
            >
              {{ $t('ai_proactive_event_hooks') }}:
              {{ store.proactiveStatus?.event_driven_enabled ? $t('ai_proactive_enabled_label') : $t('ai_proactive_disabled_label') }}
            </v-chip>

            <v-chip size="x-small" color="#42A5F5" variant="outlined" class="font-weight-medium">
              <v-icon start size="11">mdi-wrench-outline</v-icon>
              {{ $t('ai_proactive_monitored_spare_parts') }}
            </v-chip>
            <v-chip size="x-small" color="#42A5F5" variant="outlined" class="font-weight-medium">
              <v-icon start size="11">mdi-file-document-outline</v-icon>
              {{ $t('ai_proactive_monitored_invoices') }}
            </v-chip>
            <v-chip size="x-small" color="#42A5F5" variant="outlined" class="font-weight-medium">
              <v-icon start size="11">mdi-warehouse</v-icon>
              {{ $t('ai_proactive_monitored_inventory') }}
            </v-chip>
          </div>
        </v-card>

        <!-- 2. Push Notifications & Per-User Delivery Preferences -->
        <v-card class="ai-proactive-surface-card rounded-xl pa-4 flex-shrink-0 d-flex flex-column ga-4" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3 min-w-0">
              <v-avatar size="34" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
                <v-icon size="18" color="#42A5F5">mdi-bell-cog-outline</v-icon>
              </v-avatar>
              <div class="min-w-0">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="text-subtitle-2 font-weight-bold">
                    {{ $t('ai.proactive.pushSettings.enablePushTitle') }}
                  </span>
                  <v-chip
                    size="x-small"
                    :color="webPush.isEnabled ? 'success' : (webPush.isBlocked ? 'error' : '#42A5F5')"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ webPush.isEnabled ? $t('active') : (webPush.isBlocked ? $t('blocked') : $t('disabled')) }}
                  </v-chip>
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ $t('ai.proactive.pushSettings.enablePushSubtitle') }}
                </div>
              </div>
            </div>
          </div>

          <!-- iOS PWA / HTTPS / Blocked Permission Hints -->
          <v-alert
            v-if="webPush.needsIosHomeScreenPwa"
            color="#42A5F5"
            variant="tonal"
            rounded="xl"
            density="compact"
            icon="mdi-cellphone-arrow-down"
            class="flex-grow-0 flex-shrink-0"
          >
            <div class="text-caption font-weight-bold">{{ $t('ai.proactive.pushSettings.iosPwaHint') }}</div>
            <div class="text-caption mt-1">{{ $t('ai.proactive.pushSettings.iosPwaHintBody') }}</div>
          </v-alert>

          <v-alert
            v-else-if="!webPush.isSecureOrigin || !webPush.isSupported"
            type="warning"
            variant="tonal"
            rounded="xl"
            density="compact"
            icon="mdi-lock-alert-outline"
            class="flex-grow-0 flex-shrink-0"
          >
            <div class="text-caption">{{ $t('ai.proactive.pushSettings.unsupportedHint') }}</div>
          </v-alert>

          <v-alert
            v-else-if="webPush.isBlocked"
            type="warning"
            variant="tonal"
            rounded="xl"
            density="compact"
            icon="mdi-bell-cancel-outline"
            class="flex-grow-0 flex-shrink-0"
          >
            <div class="text-caption">{{ $t('ai.proactive.pushSettings.permissionBlockedHint') }}</div>
          </v-alert>

          <!-- Device Push Controls -->
          <div class="d-flex align-center flex-wrap ga-2">
            <v-btn
              v-if="webPush.isSupported && webPush.isSecureOrigin && !webPush.isBlocked && !webPush.isEnabled"
              size="small"
              variant="flat"
              color="#42A5F5"
              rounded="pill"
              class="ai-proactive-btn text-white text-none font-weight-bold px-3"
              :loading="webPush.loading"
              prepend-icon="mdi-bell-plus-outline"
              @click="webPush.subscribe()"
            >
              {{ $t('ai.proactive.pushSettings.enableBrowserPush') }}
            </v-btn>

            <template v-if="webPush.isEnabled">
              <v-btn
                size="small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-none font-weight-bold px-3"
                :loading="webPush.loading"
                prepend-icon="mdi-bell-ring-outline"
                @click="webPush.sendTestNotification()"
              >
                {{ $t('ai.proactive.pushSettings.sendTestPush') }}
              </v-btn>

              <v-btn
                size="small"
                variant="tonal"
                color="red-lighten-1"
                rounded="pill"
                class="ai-proactive-btn text-none font-weight-bold px-3"
                :loading="webPush.loading"
                prepend-icon="mdi-bell-off-outline"
                @click="webPush.unsubscribe()"
              >
                {{ $t('ai.proactive.pushSettings.disablePush') }}
              </v-btn>
            </template>
          </div>

          <!-- Registered Devices List -->
          <div class="ai-proactive-subbox rounded-xl pa-3">
            <div class="d-flex align-center justify-space-between ga-2 mb-2">
              <div class="text-caption font-weight-bold d-flex align-center ga-1" style="color: #42A5F5;">
                <v-icon size="15" color="#42A5F5">mdi-devices</v-icon>
                <span>{{ $t('ai.proactive.pushSettings.devicesTitle') }}</span>
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold ms-1 ai-tabular-nums">
                  {{ webPush.devices.length }}
                </v-chip>
              </div>

              <v-btn
                icon="mdi-refresh"
                size="x-small"
                variant="text"
                color="#42A5F5"
                class="ai-proactive-btn"
                :loading="webPush.devicesLoading"
                @click="webPush.fetchDevices()"
              />
            </div>

            <div v-if="webPush.devices.length === 0" class="text-caption text-medium-emphasis py-1">
              {{ $t('ai.proactive.pushSettings.noDevicesRegistered') }}
            </div>

            <div v-else class="d-flex flex-column ga-2">
              <div
                v-for="device in webPush.devices"
                :key="device.id"
                class="ai-proactive-device-row d-flex align-center justify-space-between flex-wrap ga-2 rounded-lg pa-2"
              >
                <div class="min-w-0 flex-grow-1">
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-icon size="15" color="#42A5F5">mdi-cellphone-link</v-icon>
                    <span class="text-caption font-weight-bold text-truncate">
                      {{ formatDeviceLabel(device) }}
                    </span>
                    <v-chip
                      v-if="device.is_current"
                      size="x-small"
                      color="#42A5F5"
                      variant="flat"
                      class="text-white font-weight-bold"
                    >
                      {{ $t('ai.proactive.pushSettings.deviceCurrent') }}
                    </v-chip>
                  </div>
                  <div class="text-caption text-medium-emphasis mt-1 ai-tabular-nums">
                    {{ $t('ai.proactive.pushSettings.lastUsed') }}:
                    {{ formatDateTime(device.updated_at || device.created_at) }}
                    <span v-if="device.endpoint_hint"> · {{ device.endpoint_hint }}</span>
                  </div>
                </div>

                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="red-lighten-1"
                  rounded="pill"
                  class="ai-proactive-btn text-none font-weight-bold"
                  :loading="webPush.revokingDeviceId === device.id"
                  prepend-icon="mdi-delete-outline"
                  @click="webPush.revokeDevice(device.id)"
                >
                  {{ $t('ai.proactive.pushSettings.revokeDevice') }}
                </v-btn>
              </div>
            </div>
          </div>

          <!-- Per-User Delivery Preferences Form (AddCharge Outlined Compact Rounded Style) -->
          <div class="ai-proactive-subbox rounded-xl pa-3">
            <v-row dense class="align-center" style="row-gap: 8px;">
              <v-col cols="12" sm="6">
                <v-switch
                  v-model="prefsForm.in_app_enabled"
                  :label="$t('ai.proactive.pushSettings.inAppSnackbarEnabled')"
                  color="#42A5F5"
                  density="compact"
                  hide-details
                  inset
                />
              </v-col>
              <v-col cols="12" sm="6">
                <v-switch
                  v-model="prefsForm.push_enabled"
                  :label="$t('ai.proactive.pushSettings.webPushAlertsEnabled')"
                  color="#42A5F5"
                  density="compact"
                  hide-details
                  inset
                />
              </v-col>

              <v-col cols="12" sm="6">
                <v-select
                  v-model="prefsForm.min_push_severity"
                  :items="pushSeverityOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('ai.proactive.pushSettings.minPushSeverity')"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#42A5F5"
                  hide-details
                  class="ai-input-outlined text-ai-input"
                />
              </v-col>

              <v-col cols="12" sm="6">
                <v-select
                  v-model="prefsForm.muted_modules"
                  :items="moduleSelectOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('ai.proactive.pushSettings.mutedModules')"
                  multiple
                  chips
                  closable-chips
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#42A5F5"
                  hide-details
                  class="ai-input-outlined text-ai-input"
                />
              </v-col>

              <v-col cols="12">
                <v-switch
                  v-model="prefsForm.quiet_hours_enabled"
                  :label="$t('ai.proactive.pushSettings.quietHoursEnabled')"
                  color="#42A5F5"
                  density="compact"
                  hide-details
                  inset
                />
              </v-col>

              <template v-if="prefsForm.quiet_hours_enabled">
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="prefsForm.quiet_hours_start"
                    type="time"
                    :label="$t('ai.proactive.pushSettings.quietHoursStart')"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#42A5F5"
                    hide-details
                    class="ai-input-outlined text-ai-input"
                  />
                </v-col>
                <v-col cols="12" sm="6">
                  <v-text-field
                    v-model="prefsForm.quiet_hours_end"
                    type="time"
                    :label="$t('ai.proactive.pushSettings.quietHoursEnd')"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#42A5F5"
                    hide-details
                    class="ai-input-outlined text-ai-input"
                  />
                </v-col>
              </template>
            </v-row>

            <div class="d-flex justify-end mt-4">
              <v-btn
                size="small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="ai-proactive-btn text-white text-none font-weight-bold px-4"
                :loading="store.pushPreferencesSaving"
                prepend-icon="mdi-content-save-outline"
                @click="savePreferences"
              >
                {{ $t('ai.proactive.pushSettings.savePreferences') }}
              </v-btn>
            </div>
          </div>
        </v-card>

        <!-- 3. Change Intelligence Observability -->
        <v-card class="ai-proactive-surface-card rounded-xl pa-4 flex-shrink-0 d-flex flex-column ga-3" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3 min-w-0">
              <v-avatar size="34" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
                <v-icon size="18" color="#42A5F5">mdi-pulse</v-icon>
              </v-avatar>
              <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                <span class="text-subtitle-2 font-weight-bold">
                  {{ $t('ai.proactive.changeIntelligence.observabilityTitle') }}
                </span>
                <v-chip
                  size="x-small"
                  :color="circuitIsOpen ? 'error' : 'success'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ circuitIsOpen ? $t('ai.proactive.changeIntelligence.circuitOpen') : $t('ai.proactive.changeIntelligence.circuitClosed') }}
                </v-chip>
              </div>
            </div>

            <v-btn
              icon="mdi-refresh"
              size="x-small"
              variant="text"
              color="#42A5F5"
              class="ai-proactive-btn"
              :loading="store.proactiveObservabilityLoading"
              @click="store.fetchProactiveObservability({ silent: false })"
            />
          </div>

          <div class="ai-proactive-obs-kpi-grid">
            <div class="ai-proactive-subbox rounded-xl pa-3 text-center">
              <div class="text-caption text-medium-emphasis mb-1">
                {{ $t('ai.proactive.changeIntelligence.activePushDevices') }}
              </div>
              <div class="text-subtitle-1 font-weight-bold ai-tabular-nums" style="color: #42A5F5;">
                {{ observabilityDevicesCount }}
              </div>
            </div>

            <div class="ai-proactive-subbox rounded-xl pa-3 text-center">
              <div class="text-caption text-medium-emphasis mb-1">
                {{ $t('ai.proactive.changeIntelligence.lastEvaluationAt') }}
              </div>
              <div class="text-caption font-weight-bold ai-tabular-nums">
                {{ observabilityLastEvalAt ? formatDateTime(observabilityLastEvalAt) : $t('ai.proactive.changeIntelligence.never') }}
              </div>
            </div>

            <div class="ai-proactive-subbox rounded-xl pa-3 text-center">
              <div class="text-caption text-medium-emphasis mb-1">
                {{ $t('ai.proactive.changeIntelligence.circuitBreakerState') }}
              </div>
              <v-chip
                size="x-small"
                :color="circuitIsOpen ? 'error' : 'success'"
                variant="flat"
                class="text-white font-weight-bold"
              >
                {{ circuitIsOpen ? $t('ai.proactive.changeIntelligence.circuitOpen') : $t('ai.proactive.changeIntelligence.circuitClosed') }}
              </v-chip>
            </div>
          </div>

          <!-- 24h Delivery Counters -->
          <div v-if="deliveryStatEntries.length > 0" class="d-flex flex-wrap ga-2">
            <v-chip
              v-for="ds in deliveryStatEntries"
              :key="ds.key"
              size="x-small"
              :color="deliveryStatusColor(ds.key)"
              variant="tonal"
              class="font-weight-bold ai-tabular-nums"
            >
              {{ deliveryStatusLabel(ds.key) }}: {{ ds.count }}
            </v-chip>
          </div>

          <!-- Recent Authorized Evaluations -->
          <div>
            <div class="text-caption font-weight-bold mb-2 d-flex align-center ga-1" style="color: #42A5F5;">
              <v-icon size="15" color="#42A5F5">mdi-history</v-icon>
              <span>{{ $t('ai.proactive.changeIntelligence.recentEvaluations') }}</span>
            </div>

            <div v-if="recentEvaluations.length === 0" class="text-caption text-medium-emphasis">
              {{ $t('ai.proactive.changeIntelligence.noEvaluationsYet') }}
            </div>

            <div v-else class="d-flex flex-column ga-2">
              <div
                v-for="ev in recentEvaluations"
                :key="ev.id || ev.evaluation_uuid"
                class="ai-proactive-device-row rounded-lg pa-2 d-flex align-center justify-space-between flex-wrap ga-2 text-caption"
              >
                <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                  <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                    {{ moduleDisplayLabel(ev.module) }}
                  </v-chip>
                  <span class="font-weight-bold ai-proactive-mono">{{ ev.table_name }}</span>
                  <v-chip size="x-small" :color="operationChipColor(ev.operation)" variant="outlined">
                    {{ operationLabel(ev.operation) }}
                  </v-chip>
                  <v-chip
                    size="x-small"
                    :color="ev.final_decision === 'alert' ? 'warning' : (ev.final_decision === 'error_fail_closed' ? 'error' : '#42A5F5')"
                    variant="tonal"
                  >
                    {{ $t('ai.proactive.changeIntelligence.decisionOutcome') }}: {{ ev.final_decision }}
                  </v-chip>
                </div>
                <div class="d-flex align-center ga-2 text-medium-emphasis ai-tabular-nums">
                  <span v-if="ev.latency_ms !== null && ev.latency_ms !== undefined">
                    {{ ev.latency_ms }} ms
                  </span>
                  <span v-if="ev.evaluated_at">
                    {{ formatDateTime(ev.evaluated_at) }}
                  </span>
                </div>
              </div>
            </div>
          </div>
        </v-card>
      </template>
    </div>

    <!-- ── REPORT PREVIEW DIALOG (RESPONSIVE + STICKY CHROME) ── -->
    <v-dialog
      v-model="reportPreviewDialog.show"
      :fullscreen="isCompactViewport"
      :max-width="isCompactViewport ? undefined : 880"
      :width="isCompactViewport ? '100%' : '94vw'"
      scrollable
      :z-index="2650"
    >
      <v-card
        v-if="reportPreviewDialog.report"
        class="ai-dialog-surface ai-proactive-report-dialog d-flex flex-column overflow-hidden elevation-10"
        :class="[
          isDark ? 'v-theme--dark ai-proactive-report-dialog--dark' : 'v-theme--light',
          isCompactViewport ? 'rounded-0 ai-proactive-report-dialog--fullscreen' : 'rounded-xl',
        ]"
        :dir="isRtl ? 'rtl' : 'auto'"
      >
        <div class="ai-dialog-header ai-proactive-dialog-hero pa-4 d-flex align-center justify-space-between ga-3 flex-shrink-0">
          <div class="min-w-0 flex-grow-1">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ reportPreviewDialog.report.title }}
            </div>
            <div class="d-flex align-center flex-wrap ga-2 mt-1">
              <v-chip size="x-small" color="white" variant="tonal" class="text-white font-weight-bold ai-tabular-nums">
                {{ formatReportDate(reportPreviewDialog.report.report_date) }}
              </v-chip>
              <v-chip size="x-small" color="white" variant="outlined" class="text-white font-weight-bold">
                {{ reportPreviewDialog.report.generated_via || 'deterministic' }}
              </v-chip>
              <v-chip size="x-small" color="white" variant="tonal" class="text-white font-weight-bold">
                {{ reportPreviewDialog.report.email_status === 'prepared' ? $t('ai_proactive_email_prepared_badge') : $t('ai_proactive_email_disabled_badge') }}
              </v-chip>
            </div>
          </div>

          <v-btn
            icon="mdi-close"
            size="small"
            variant="text"
            color="white"
            class="ai-proactive-btn"
            :title="$t('ai_proactive_close')"
            @click="reportPreviewDialog.show = false"
          />
        </div>

        <v-card-text class="ai-dialog-body ai-scroll-pane pa-4 pa-sm-5">
          <!-- Structured Section Metrics Cards -->
          <div v-if="previewSectionCards.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" color="#42A5F5">mdi-view-grid-outline</v-icon>
              <span>{{ $t('ai_proactive_metrics_label') }}</span>
            </div>
            <v-row dense>
              <v-col
                v-for="sec in previewSectionCards"
                :key="sec.key"
                cols="12"
                sm="6"
              >
                <v-card class="ai-proactive-surface-card rounded-xl pa-3 h-100" elevation="0">
                  <div class="text-caption font-weight-bold mb-2" style="color: #42A5F5;">
                    {{ sec.title }}
                  </div>
                  <div class="d-flex flex-column ga-1">
                    <div
                      v-for="item in sec.items"
                      :key="item.key"
                      class="d-flex align-center justify-space-between ga-2 text-caption ai-tabular-nums"
                    >
                      <span class="text-medium-emphasis">{{ item.label }}</span>
                      <strong>{{ item.value }}</strong>
                    </div>
                  </div>
                </v-card>
              </v-col>
            </v-row>
          </div>

          <!-- Executive Summary Markdown / JSON Preview -->
          <div>
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <div class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="15" color="#42A5F5">mdi-text-box-outline</v-icon>
                <span>{{ $t('ai_proactive_summary_label') }}</span>
              </div>
              <div class="d-flex align-center ga-2">
                <v-btn
                  size="x-small"
                  rounded="pill"
                  :variant="reportPreviewDialog.mode === 'markdown' ? 'flat' : 'tonal'"
                  color="#42A5F5"
                  class="ai-proactive-btn text-none font-weight-bold"
                  :class="{ 'text-white': reportPreviewDialog.mode === 'markdown' }"
                  @click="reportPreviewDialog.mode = 'markdown'"
                >
                  Markdown
                </v-btn>
                <v-btn
                  size="x-small"
                  rounded="pill"
                  :variant="reportPreviewDialog.mode === 'json' ? 'flat' : 'tonal'"
                  color="#42A5F5"
                  class="ai-proactive-btn text-none font-weight-bold"
                  :class="{ 'text-white': reportPreviewDialog.mode === 'json' }"
                  @click="reportPreviewDialog.mode = 'json'"
                >
                  JSON
                </v-btn>
              </div>
            </div>

            <div class="ai-proactive-pre-box ai-scroll-pane rounded-xl pa-3">
              <pre dir="ltr" class="ai-proactive-pre">{{ previewRawContent }}</pre>
            </div>
          </div>
        </v-card-text>

        <v-divider />

        <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex align-center flex-wrap ga-2 flex-shrink-0">
          <v-btn
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn text-none font-weight-bold"
            :loading="store.proactiveExportingReportId === `${reportPreviewDialog.report.id}:json`"
            prepend-icon="mdi-code-json"
            @click="store.exportProactiveReport(reportPreviewDialog.report, 'json')"
          >
            {{ $t('ai_proactive_export_json') }}
          </v-btn>
          <v-btn
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn text-none font-weight-bold"
            :loading="store.proactiveExportingReportId === `${reportPreviewDialog.report.id}:markdown`"
            prepend-icon="mdi-language-markdown-outline"
            @click="store.exportProactiveReport(reportPreviewDialog.report, 'markdown')"
          >
            {{ $t('ai_proactive_export_markdown') }}
          </v-btn>
          <v-btn
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn text-none font-weight-bold"
            :loading="store.proactiveExportingReportId === `${reportPreviewDialog.report.id}:csv`"
            prepend-icon="mdi-file-delimited-outline"
            @click="store.exportProactiveReport(reportPreviewDialog.report, 'csv')"
          >
            {{ $t('ai_proactive_export_csv') }}
          </v-btn>

          <v-spacer />

          <v-btn
            size="small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            class="ai-proactive-btn text-white text-none font-weight-bold px-4"
            @click="reportPreviewDialog.show = false"
          >
            {{ $t('ai_proactive_close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAuth } from '@/stores/Auth';
import { useAiChat } from '@/stores/aiChat';
import { useWebPush } from '@/stores/WebPush';
import AiSkeletonLoaders from './AiSkeletonLoaders.vue';

const emit = defineEmits(['close', 'navigate', 'ask-ai']);

const { t, te, locale } = useI18n();
const theme = useTheme();
const display = useDisplay();
const auth = useAuth();
const store = useAiChat();
const webPush = useWebPush();

const activeSubTab = ref('alerts');
const filtersDrawerOpen = ref(false);
const selectedModuleFilter = ref('all');
const selectedOperationFilter = ref('all');
const openingRecordKey = ref('');

const prefsForm = reactive({
  in_app_enabled: true,
  push_enabled: true,
  min_push_severity: 'warning',
  quiet_hours_enabled: false,
  quiet_hours_start: '22:00',
  quiet_hours_end: '07:00',
  quiet_hours_timezone: 'Africa/Casablanca',
  muted_modules: [],
  muted_tables: [],
});

watch(
  () => store.pushPreferences,
  (val) => {
    if (!val || typeof val !== 'object') return;
    prefsForm.in_app_enabled = val.in_app_enabled !== false;
    prefsForm.push_enabled = val.push_enabled !== false;
    prefsForm.min_push_severity = val.min_push_severity || 'warning';
    prefsForm.quiet_hours_enabled = Boolean(val.quiet_hours_enabled);
    prefsForm.quiet_hours_start = val.quiet_hours_start || '22:00';
    prefsForm.quiet_hours_end = val.quiet_hours_end || '07:00';
    prefsForm.quiet_hours_timezone = val.quiet_hours_timezone || 'Africa/Casablanca';
    prefsForm.muted_modules = Array.isArray(val.muted_modules) ? [...val.muted_modules] : [];
    prefsForm.muted_tables = Array.isArray(val.muted_tables) ? [...val.muted_tables] : [];
  },
  { immediate: true, deep: true }
);

onMounted(() => {
  if (!auth.canViewAiProactive) return;
  webPush.init();
  store.fetchPushPreferences({ silent: true });
  store.fetchProactiveObservability({ silent: true });
});

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);
const isRtl = computed(() => {
  const code = String(locale.value || '').toLowerCase().split(/[-_]/)[0];
  if (['ar', 'he', 'fa', 'ur'].includes(code)) return true;
  if (typeof document !== 'undefined') {
    return document.documentElement?.dir === 'rtl';
  }
  return false;
});

const DATE_LOCALE_MAP = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
const resolvedIntlLocale = computed(() => {
  const code = String(locale.value || 'en').toLowerCase().split(/[-_]/)[0];
  return DATE_LOCALE_MAP[code] || 'en-US';
});

const mutationsLocked = computed(() =>
  !Boolean(store.proactiveStatus?.execution_allowed ?? store.mutationStatus?.execution_allowed)
);

const severityOptions = computed(() => [
  { value: 'all', label: t('ai_proactive_filter_all'), activeColor: '#42A5F5' },
  { value: 'critical', label: t('ai_proactive_filter_critical'), activeColor: 'error' },
  { value: 'warning', label: t('ai_proactive_filter_warning'), activeColor: 'warning' },
  { value: 'info', label: t('ai_proactive_filter_info'), activeColor: '#42A5F5' },
]);

const categoryOptions = computed(() => [
  { value: 'all', title: t('ai_proactive_cat_all') },
  { value: 'change_intelligence', title: t('ai.proactive.categories.change_intelligence') },
  { value: 'low_spare_parts', title: t('ai_proactive_cat_spare_parts') },
  { value: 'overdue_invoices', title: t('ai_proactive_cat_invoices') },
  { value: 'inventory_discrepancies', title: t('ai_proactive_cat_inventory') },
  { value: 'daily_digest', title: t('ai_proactive_cat_daily_digest') },
]);

const KNOWN_ERP_MODULES = [
  'charges',
  'productions',
  'quality_control',
  'shippings',
  'warehouses',
  'warehouse_transfers',
  'inventory',
  'spare_parts',
  'client_invoices',
  'supplier_invoices',
  'accounting',
  'order_transfers',
  'workforce',
  'partners',
  'users',
  'settings',
  'record_issues',
];

function moduleDisplayLabel(modKey) {
  const key = String(modKey || '').trim();
  if (!key) return '';
  if (te(key)) return t(key);
  return formatMetricLabel(key);
}

const moduleSelectOptions = computed(() =>
  KNOWN_ERP_MODULES.map((m) => ({
    value: m,
    title: moduleDisplayLabel(m),
  }))
);

const pushSeverityOptions = computed(() => [
  { value: 'info', title: t('ai_proactive_sev_info') },
  { value: 'warning', title: t('ai_proactive_sev_warning') },
  { value: 'critical', title: t('ai_proactive_sev_critical') },
]);

const availableAlertModules = computed(() => {
  const set = new Set();
  for (const a of store.proactiveAlerts || []) {
    const m = changeMeta(a).module || a.module_key;
    if (m) set.add(String(m));
  }
  return [...set];
});

const availableAlertOperations = computed(() => {
  const set = new Set();
  for (const a of store.proactiveAlerts || []) {
    const op = changeMeta(a).operation;
    if (op) set.add(String(op));
  }
  return [...set];
});

const moduleFilterItems = computed(() => [
  { value: 'all', title: t('ai.proactive.changeIntelligence.allModules') },
  ...availableAlertModules.value.map((m) => ({ value: m, title: moduleDisplayLabel(m) })),
]);

const operationFilterItems = computed(() => [
  { value: 'all', title: t('ai.proactive.changeIntelligence.allOperations') },
  ...availableAlertOperations.value.map((op) => ({ value: op, title: operationLabel(op) })),
]);

const activeExtraFilterCount = computed(() => {
  let count = 0;
  if (store.proactiveFilters.category && store.proactiveFilters.category !== 'all') count += 1;
  if (selectedModuleFilter.value !== 'all') count += 1;
  if (selectedOperationFilter.value !== 'all') count += 1;
  if (store.proactiveFilters.includeDismissed) count += 1;
  return count;
});

const hasAnyActiveFilter = computed(() =>
  store.proactiveFilters.severity !== 'all'
  || Boolean(store.proactiveFilters.unreadOnly)
  || activeExtraFilterCount.value > 0
);

const filteredProactiveAlerts = computed(() => {
  return (store.proactiveAlerts || []).filter((alert) => {
    const meta = changeMeta(alert);
    if (selectedModuleFilter.value !== 'all') {
      const m = String(meta.module || alert.module_key || '');
      if (m !== selectedModuleFilter.value) return false;
    }
    if (selectedOperationFilter.value !== 'all') {
      const op = String(meta.operation || '');
      if (op !== selectedOperationFilter.value) return false;
    }
    return true;
  });
});

const reportPreviewDialog = reactive({
  show: false,
  report: null,
  mode: 'markdown',
});

function refreshAll() {
  if (!auth.canViewAiProactive) return;
  store.fetchProactiveAlerts();
  store.fetchProactiveReports();
  store.fetchProactiveObservability({ silent: true });
  webPush.fetchDevices();
}

function quickSelectUnread() {
  activeSubTab.value = 'alerts';
  toggleUnreadFilter(!store.proactiveFilters.unreadOnly);
}

function quickSelectSeverity(sev) {
  activeSubTab.value = 'alerts';
  setSeverityFilter(store.proactiveFilters.severity === sev ? 'all' : sev);
}

function resetAllFilters() {
  store.proactiveFilters.severity = 'all';
  store.proactiveFilters.category = 'all';
  store.proactiveFilters.unreadOnly = false;
  store.proactiveFilters.includeDismissed = false;
  selectedModuleFilter.value = 'all';
  selectedOperationFilter.value = 'all';
  store.fetchProactiveAlerts();
}

async function savePreferences() {
  await store.savePushPreferences({ ...prefsForm });
}

function isChangeAlert(alert) {
  return String(alert?.category || '').toLowerCase() === 'change_intelligence'
    || Boolean(changeMeta(alert).operation || changeMeta(alert).evaluationUuid);
}

function changeMeta(alert) {
  const metrics = (alert?.metrics && typeof alert.metrics === 'object') ? alert.metrics : {};
  const metadata = (alert?.metadata && typeof alert.metadata === 'object') ? alert.metadata : {};
  const evaluation = (alert?.evaluation && typeof alert.evaluation === 'object') ? alert.evaluation : {};
  const hasExplicitTargetRoute = Boolean(
    alert && typeof alert === 'object' && Object.prototype.hasOwnProperty.call(alert, 'target_route')
  );
  return {
    operation: metrics.operation || metadata.operation || alert?.operation || '',
    tableName: metrics.table_name || metadata.table_name || alert?.table_name || '',
    module: metrics.module || metadata.module || alert?.module_key || '',
    recordCount: Number(metrics.record_count ?? metadata.record_count ?? evaluation.record_count ?? 1),
    mandatory: Boolean(metrics.mandatory ?? metadata.mandatory ?? evaluation.deterministic_decision === 'mandatory_alert'),
    aiEvaluated: Boolean(metrics.ai_evaluated ?? metadata.ai_evaluated ?? evaluation.ai_invoked),
    failClosed: Boolean(metrics.fail_closed ?? evaluation.final_decision === 'error_fail_closed'),
    evaluationUuid: metrics.evaluation_uuid || metadata.evaluation_uuid || evaluation.evaluation_uuid || '',
    ruleCode: metrics.rule_code || metadata.rule_code || '',
    actorName: metrics.actor_name || metadata.actor_name || evaluation.actor?.name || '',
    targetRoute: hasExplicitTargetRoute
      ? (alert.target_route || '')
      : (metrics.target_route || metadata.target_route || alert?.route_path || ''),
    changedFields: metrics.changed_fields ?? metadata.changed_fields ?? evaluation.sanitized_payload?.changed_fields ?? null,
    preDeleteSnapshot: metrics.pre_delete_snapshot ?? metadata.pre_delete_snapshot ?? null,
  };
}

function alertActionKey(alert) {
  return String(alert?.alert_uuid || alert?.id || '');
}

function alertTargetRoute(alert) {
  if (!alert || typeof alert !== 'object') return '';
  if (Object.prototype.hasOwnProperty.call(alert, 'target_route')) {
    return String(alert.target_route || '').trim();
  }
  return String(changeMeta(alert).targetRoute || alert?.route_path || '').trim();
}

async function openAlertRecord(alert) {
  if (!alert) return;

  const alertUuid = String(alert?.alert_uuid || '').trim();
  if (alertUuid) {
    openingRecordKey.value = alertActionKey(alert);
    try {
      const result = await store.openAlertByUuid(alertUuid);
      if (result?.ok && result.target_route) {
        emit('navigate', result.target_route);
      }
    } finally {
      openingRecordKey.value = '';
    }
    return;
  }

  const fallbackRoute = alertTargetRoute(alert);
  if (fallbackRoute) {
    emit('navigate', fallbackRoute);
  }
}

function operationLabel(op) {
  const keyMap = {
    created: 'ai.proactive.changeIntelligence.created',
    updated: 'ai.proactive.changeIntelligence.updated',
    soft_deleted: 'ai.proactive.changeIntelligence.softDeleted',
    hard_deleted: 'ai.proactive.changeIntelligence.hardDeleted',
    reference_deleted: 'ai.proactive.changeIntelligence.referenceDeleted',
    cancelled: 'ai.proactive.changeIntelligence.cancelled',
    status_removed: 'ai.proactive.changeIntelligence.statusRemoved',
  };
  const key = keyMap[String(op || '').toLowerCase()];
  return key ? t(key) : formatMetricLabel(op);
}

function operationChipColor(op) {
  const s = String(op || '').toLowerCase();
  if (['hard_deleted', 'soft_deleted', 'reference_deleted', 'cancelled', 'status_removed'].includes(s)) return 'error';
  if (s === 'created') return 'success';
  return '#42A5F5';
}

function sourceBadgeLabel(alert) {
  const meta = changeMeta(alert);
  if (meta.mandatory) return t('ai.proactive.changeIntelligence.mandatory');
  if (meta.failClosed) return t('ai.proactive.changeIntelligence.failClosed');
  if (meta.aiEvaluated) return t('ai.proactive.changeIntelligence.aiEvaluated');
  return t('ai.proactive.changeIntelligence.deterministic');
}

function sourceBadgeColor(alert) {
  const meta = changeMeta(alert);
  if (meta.mandatory || meta.failClosed) return 'error';
  return '#42A5F5';
}

function formatDiffVal(val) {
  if (val === null || val === undefined || val === '') return '—';
  if (typeof val === 'object') return JSON.stringify(val);
  return String(val);
}

function extractChangedFieldDiffs(alert) {
  const meta = changeMeta(alert);
  const raw = meta.changedFields;
  const diffs = [];

  if (Array.isArray(raw)) {
    for (const item of raw) {
      if (typeof item === 'string') {
        diffs.push({ field: item, hasBefore: false, hasAfter: false, before: '', after: '' });
      } else if (item && typeof item === 'object') {
        const field = item.field || item.key || item.name || '';
        if (!field) continue;
        const hasBefore = item.before !== undefined || item.old !== undefined;
        const hasAfter = item.after !== undefined || item.new !== undefined;
        diffs.push({
          field: String(field),
          hasBefore,
          hasAfter,
          before: formatDiffVal(item.before !== undefined ? item.before : item.old),
          after: formatDiffVal(item.after !== undefined ? item.after : item.new),
        });
      }
    }
  } else if (raw && typeof raw === 'object') {
    for (const [field, entry] of Object.entries(raw)) {
      if (entry && typeof entry === 'object' && ('before' in entry || 'after' in entry || 'old' in entry || 'new' in entry)) {
        const hasBefore = entry.before !== undefined || entry.old !== undefined;
        const hasAfter = entry.after !== undefined || entry.new !== undefined;
        diffs.push({
          field,
          hasBefore,
          hasAfter,
          before: formatDiffVal(entry.before !== undefined ? entry.before : entry.old),
          after: formatDiffVal(entry.after !== undefined ? entry.after : entry.new),
        });
      } else {
        diffs.push({
          field,
          hasBefore: false,
          hasAfter: true,
          before: '',
          after: formatDiffVal(entry),
        });
      }
    }
  }

  if (diffs.length === 0 && meta.preDeleteSnapshot && typeof meta.preDeleteSnapshot === 'object') {
    for (const [field, val] of Object.entries(meta.preDeleteSnapshot)) {
      if (val === null || val === undefined || typeof val === 'object') continue;
      diffs.push({
        field,
        hasBefore: true,
        hasAfter: false,
        before: formatDiffVal(val),
        after: '',
      });
    }
  }

  return diffs.slice(0, 12);
}

function extractDeliveries(alert) {
  if (Array.isArray(alert?.deliveries)) return alert.deliveries;
  if (Array.isArray(alert?.user_deliveries)) return alert.user_deliveries;
  return [];
}

function deliveryStatusLabel(status) {
  const map = {
    queued: 'ai.proactive.changeIntelligence.queued',
    sent: 'ai.proactive.changeIntelligence.sent',
    skipped_pref: 'ai.proactive.changeIntelligence.skippedPref',
    skipped_quiet: 'ai.proactive.changeIntelligence.skippedQuiet',
    skipped_dedup: 'ai.proactive.changeIntelligence.skippedDedup',
    skipped_read: 'ai.proactive.changeIntelligence.skippedRead',
    failed: 'ai.proactive.changeIntelligence.failed',
    expired: 'ai.proactive.changeIntelligence.expired',
  };
  const key = map[String(status || '').toLowerCase()];
  return key ? t(key) : formatMetricLabel(status);
}

function deliveryStatusColor(status) {
  const s = String(status || '').toLowerCase();
  if (s === 'sent') return 'success';
  if (s === 'failed' || s === 'expired') return 'error';
  if (s === 'queued') return '#42A5F5';
  return 'warning';
}

function formatDeviceLabel(device) {
  const ua = String(device?.user_agent || '');
  if (!ua) return device?.endpoint_hint || t('ai.proactive.pushSettings.deviceCurrent');
  if (/Edg\//i.test(ua)) return 'Microsoft Edge';
  if (/Chrome\//i.test(ua) && !/Edg\//i.test(ua)) return 'Google Chrome';
  if (/Firefox\//i.test(ua)) return 'Mozilla Firefox';
  if (/Safari\//i.test(ua) && !/Chrome\//i.test(ua)) return 'Apple Safari';
  return ua.slice(0, 48);
}

const observabilityData = computed(() => store.proactiveObservability || {});
const observabilityDevicesCount = computed(() =>
  Number(
    observabilityData.value?.push_subscribers_count
    ?? observabilityData.value?.active_push_devices
    ?? store.proactiveStatus?.push_subscribers_count
    ?? webPush.deviceCount
    ?? 0
  )
);
const observabilityLastEvalAt = computed(() =>
  observabilityData.value?.last_change_evaluation?.evaluated_at
  || observabilityData.value?.last_evaluation_at
  || store.proactiveStatus?.last_change_evaluation?.evaluated_at
  || null
);
const circuitIsOpen = computed(() =>
  Boolean(
    observabilityData.value?.circuit_breaker?.open
    ?? observabilityData.value?.circuit_breaker?.is_open
    ?? store.proactiveStatus?.circuit_breaker?.open
    ?? false
  )
);
const deliveryStatEntries = computed(() => {
  const stats = observabilityData.value?.delivery_stats_24h || store.proactiveStatus?.delivery_stats_24h || {};
  if (!stats || typeof stats !== 'object') return [];
  return Object.entries(stats)
    .filter(([, count]) => typeof count === 'number')
    .map(([key, count]) => ({ key, count }));
});
const recentEvaluations = computed(() => {
  const list = observabilityData.value?.recent_evaluations || store.proactiveStatus?.recent_evaluations_summary || [];
  return Array.isArray(list) ? list.slice(0, 8) : [];
});

function setSeverityFilter(val) {
  store.proactiveFilters.severity = val;
  store.fetchProactiveAlerts();
}

function setCategoryFilter(val) {
  store.proactiveFilters.category = val || 'all';
  store.fetchProactiveAlerts();
}

function toggleUnreadFilter(val) {
  store.proactiveFilters.unreadOnly = Boolean(val);
  store.fetchProactiveAlerts();
}

function toggleDismissedFilter(val) {
  store.proactiveFilters.includeDismissed = Boolean(val);
  store.fetchProactiveAlerts();
}

function normalizeSeverity(sev) {
  const s = String(sev || 'info').toLowerCase();
  if (s === 'critical') return 'critical';
  if (s === 'warning' || s === 'high' || s === 'medium') return 'warning';
  return 'info';
}

function severityHex(sev) {
  const norm = normalizeSeverity(sev);
  if (norm === 'critical') return '#EF5350';
  if (norm === 'warning') return '#F59E0B';
  return '#42A5F5';
}

function severityChipColor(sev) {
  const norm = normalizeSeverity(sev);
  if (norm === 'critical') return 'error';
  if (norm === 'warning') return 'warning';
  return '#42A5F5';
}

function severityIcon(sev) {
  const norm = normalizeSeverity(sev);
  if (norm === 'critical') return 'mdi-alert-octagon-outline';
  if (norm === 'warning') return 'mdi-alert-outline';
  return 'mdi-information-outline';
}

function severityLabel(sev) {
  const norm = normalizeSeverity(sev);
  if (norm === 'critical') return t('ai_proactive_sev_critical');
  if (norm === 'warning') return t('ai_proactive_sev_warning');
  return t('ai_proactive_sev_info');
}

function categoryLabel(cat) {
  const c = String(cat || '').toLowerCase();
  if (c === 'change_intelligence') return t('ai.proactive.categories.change_intelligence');
  if (c === 'low_spare_parts' || c === 'spare_parts') return t('ai_proactive_cat_spare_parts');
  if (c === 'overdue_invoices' || c === 'invoices') return t('ai_proactive_cat_invoices');
  if (c === 'inventory_discrepancies' || c === 'inventory') return t('ai_proactive_cat_inventory');
  if (c === 'daily_digest') return t('ai_proactive_cat_daily_digest');
  return cat;
}

function isCooldownActive(alert) {
  if (!alert?.cooldown_until) return false;
  const ts = Date.parse(alert.cooldown_until);
  return Number.isFinite(ts) && ts > Date.now();
}

function canStageProposal(alert) {
  const ra = alert?.recommended_action;
  if (!ra || typeof ra !== 'object') return false;
  if (ra.can_stage === false || ra.supported === false || ra.stageable === false) return false;
  return Boolean(
    ra.can_stage
    || ra.stageable
    || ra.supported
    || ra.action_name
    || ra.proposal_type
    || ra.action === 'prepare_proposal'
    || ra.type === 'mutation_proposal'
    || ra.module_key === 'spare_parts'
  );
}

function formatMetricLabel(key) {
  return String(key || '')
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (ch) => ch.toUpperCase());
}

function formatMetricValue(val) {
  if (typeof val === 'number') {
    return new Intl.NumberFormat(resolvedIntlLocale.value, { maximumFractionDigits: 2 }).format(val);
  }
  return String(val);
}

function extractFlatMetricEntries(obj, limit = 5) {
  if (!obj || typeof obj !== 'object' || Array.isArray(obj)) return [];
  const entries = [];
  for (const [key, val] of Object.entries(obj)) {
    if (val === null || val === undefined || val === '' || typeof val === 'object') continue;
    entries.push({
      key,
      label: formatMetricLabel(key),
      value: formatMetricValue(val),
    });
    if (entries.length >= limit) break;
  }
  return entries;
}

function alertMetricEntries(alert) {
  return extractFlatMetricEntries(alert?.metrics, 5);
}

function reportMetricEntries(report) {
  return extractFlatMetricEntries(report?.metrics, 6);
}

function formatDateTime(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(d);
}

function formatReportDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso).slice(0, 10);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  }).format(d);
}

function emitAskAi(alert) {
  if (!auth.canAccessAiChat) return;
  const prompt = store.buildProactiveAlertPrompt(alert);
  emit('ask-ai', prompt || alert);
}

function openReportPreview(report) {
  reportPreviewDialog.report = report;
  reportPreviewDialog.mode = report?.summary_markdown ? 'markdown' : 'json';
  reportPreviewDialog.show = true;
}

const previewSectionCards = computed(() => {
  const rep = reportPreviewDialog.report;
  if (!rep) return [];
  const cards = [];

  if (rep.sections && typeof rep.sections === 'object') {
    for (const [secKey, secVal] of Object.entries(rep.sections)) {
      if (!secVal || typeof secVal !== 'object') continue;
      const items = extractFlatMetricEntries(secVal, 8);
      if (items.length > 0) {
        cards.push({
          key: secKey,
          title: secVal.title || formatMetricLabel(secKey),
          items,
        });
      }
    }
  }

  if (cards.length === 0 && rep.metrics && typeof rep.metrics === 'object') {
    const items = extractFlatMetricEntries(rep.metrics, 12);
    if (items.length > 0) {
      cards.push({
        key: 'metrics',
        title: t('ai_proactive_metrics_label'),
        items,
      });
    }
  }

  return cards;
});

const previewRawContent = computed(() => {
  const rep = reportPreviewDialog.report;
  if (!rep) return '';
  if (reportPreviewDialog.mode === 'markdown' && rep.summary_markdown) {
    return rep.summary_markdown;
  }
  return JSON.stringify(
    {
      title: rep.title,
      report_date: rep.report_date,
      generated_via: rep.generated_via,
      email_status: rep.email_status,
      metrics: rep.metrics || {},
      sections: rep.sections || {},
    },
    null,
    2
  );
});
</script>

<style scoped>
.ai-proactive-panel {
  container-type: inline-size;
  container-name: ai-panel;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
  background: var(--ai-canvas, #F8FAFC);
}

.ai-proactive-panel--dark {
  background: var(--ai-canvas, #0B1221);
}

/* ── Pinned Top Chrome ──────────────────────────────────────── */
.ai-proactive-chrome {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px 16px;
  background: var(--ai-surface, #FFFFFF);
  border-bottom: 1px solid var(--ai-border, rgba(21, 101, 192, 0.13));
  min-width: 0;
}

.ai-proactive-panel--dark .ai-proactive-chrome {
  background: var(--ai-surface, #131B2E);
  border-bottom-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-proactive-header-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  min-width: 0;
}

.ai-proactive-hero-badge {
  width: 36px;
  height: 36px;
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 45%, #42A5F5 100%);
  box-shadow: 0 4px 12px rgba(21, 101, 192, 0.25);
}

.ai-proactive-heading {
  font-size: 0.94rem;
  font-weight: 700;
  line-height: 1.25;
  color: var(--ai-text-primary, #0F172A);
  margin: 0;
}

.ai-proactive-panel--dark .ai-proactive-heading {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-proactive-subtitle {
  font-size: 0.74rem;
  color: var(--ai-text-muted, #64748B);
  margin-top: 2px;
}

.ai-proactive-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.69rem;
  font-weight: 700;
}

.ai-proactive-status-pill--on {
  background: rgba(16, 185, 129, 0.12);
  color: #059669;
  border: 1px solid rgba(16, 185, 129, 0.24);
}

.ai-proactive-panel--dark .ai-proactive-status-pill--on {
  background: rgba(16, 185, 129, 0.16);
  color: #34D399;
}

.ai-proactive-status-pill--off {
  background: rgba(245, 158, 11, 0.14);
  color: #D97706;
  border: 1px solid rgba(245, 158, 11, 0.26);
}

.ai-proactive-panel--dark .ai-proactive-status-pill--off {
  color: #FBBF24;
}

.ai-proactive-status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.ai-proactive-header-actions {
  display: flex;
  align-items: center;
  gap: 6px;
}

.ai-proactive-run-btn,
.ai-proactive-report-btn {
  padding-inline: 11px !important;
}

/* ── Compact KPI Strip ──────────────────────────────────────── */
.ai-proactive-kpi-strip {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 6px;
}

.ai-proactive-kpi-pill {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 6px 8px;
  border-radius: 10px;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.13));
  background: var(--ai-surface-subtle, #F8FAFC);
  cursor: pointer;
  min-width: 0;
  transition:
    border-color 160ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 160ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-proactive-panel--dark .ai-proactive-kpi-pill {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-proactive-kpi-pill--blue.ai-proactive-kpi-pill--active {
  border-color: rgba(66, 165, 245, 0.58);
  background: rgba(66, 165, 245, 0.12);
}

.ai-proactive-kpi-pill--error.ai-proactive-kpi-pill--active {
  border-color: rgba(239, 83, 80, 0.58);
  background: rgba(239, 83, 80, 0.12);
}

.ai-proactive-kpi-pill--warning.ai-proactive-kpi-pill--active {
  border-color: rgba(245, 158, 11, 0.58);
  background: rgba(245, 158, 11, 0.12);
}

.ai-proactive-kpi-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
}

.ai-proactive-kpi-label {
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--ai-text-muted, #64748B);
}

.ai-proactive-kpi-val {
  font-size: 0.85rem;
  font-weight: 800;
  flex-shrink: 0;
}

/* ── Segmented Sub-Tabs ─────────────────────────────────────── */
.ai-proactive-subtabs {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 4px;
  padding: 3px;
  border-radius: 12px;
  background: var(--ai-surface-subtle, #F1F5F9);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-proactive-panel--dark .ai-proactive-subtabs {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-proactive-subtab {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 6px 8px;
  border-radius: 9px;
  border: none;
  background: transparent;
  color: var(--ai-text-secondary, #475569);
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  min-width: 0;
  transition:
    background-color 160ms cubic-bezier(0.23, 1, 0.32, 1),
    color 160ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 160ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-proactive-panel--dark .ai-proactive-subtab {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-proactive-subtab--active {
  background: var(--ai-surface, #FFFFFF);
  color: #1565C0;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}

.ai-proactive-panel--dark .ai-proactive-subtab--active {
  background: var(--ai-surface-elevated, #1E293B);
  color: #90CAF9;
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.34);
}

.ai-proactive-subtab-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  padding: 0 5px;
  border-radius: 999px;
  font-size: 0.67rem;
  font-weight: 800;
  background: rgba(66, 165, 245, 0.14);
  color: #1565C0;
  flex-shrink: 0;
}

.ai-proactive-panel--dark .ai-proactive-subtab-badge {
  background: rgba(66, 165, 245, 0.2);
  color: #90CAF9;
}

.ai-proactive-health-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
}

.ai-proactive-health-dot--ok {
  background: #10B981;
}

.ai-proactive-health-dot--warn {
  background: #EF5350;
}

.ai-proactive-health-dot--idle {
  background: #94A3B8;
}

/* ── Scrollable Workspace Body ──────────────────────────────── */
.ai-proactive-scroll {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px 16px 20px;
  overflow-y: auto;
  overflow-x: hidden;
  min-width: 0;
}

.ai-proactive-scroll > * {
  flex-shrink: 0;
}

.ai-proactive-panel :deep(.v-alert) {
  flex: 0 0 auto !important;
}

.ai-proactive-surface-card {
  background: var(--ai-surface, #FFFFFF) !important;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14)) !important;
}

.ai-proactive-panel--dark .ai-proactive-surface-card {
  background: var(--ai-surface, #131B2E) !important;
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18)) !important;
}

.ai-proactive-subbox {
  background: var(--ai-surface-subtle, #F8FAFC);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-proactive-panel--dark .ai-proactive-subbox {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16));
}

.ai-proactive-device-row,
.ai-proactive-diff-row {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-proactive-panel--dark .ai-proactive-device-row,
.ai-proactive-panel--dark .ai-proactive-diff-row {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16));
}

/* ── Filter Drawer ──────────────────────────────────────────── */
.ai-proactive-filter-drawer {
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-proactive-filter-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
  gap: 10px;
}

/* ── Detail & Observability Grids ───────────────────────────── */
.ai-proactive-detail-meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
  gap: 8px;
}

.ai-proactive-detail-meta-item {
  padding: 6px 10px;
  border-radius: 10px;
  background: var(--ai-surface-subtle, #F8FAFC);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.1));
  min-width: 0;
}

.ai-proactive-panel--dark .ai-proactive-detail-meta-item {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16));
}

.ai-proactive-obs-kpi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
}

/* ── Alerts List & Elevated Cards ───────────────────────────── */
.ai-proactive-alerts-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
  flex-shrink: 0;
}

.ai-proactive-alert-card {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 14px;
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  min-width: 0;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-proactive-panel--dark .ai-proactive-alert-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-proactive-alert-card--unread {
  background: linear-gradient(90deg, rgba(66, 165, 245, 0.06) 0%, var(--ai-surface, #FFFFFF) 42%);
}

.ai-proactive-panel--dark .ai-proactive-alert-card--unread {
  background: linear-gradient(90deg, rgba(66, 165, 245, 0.12) 0%, var(--ai-surface, #131B2E) 42%);
}

.ai-proactive-alert-meta {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 6px;
}

.ai-proactive-unread-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #42A5F5;
  box-shadow: 0 0 8px rgba(66, 165, 245, 0.7);
}

.ai-proactive-timestamp {
  font-size: 0.71rem;
  color: var(--ai-text-muted, #64748B);
}

.ai-proactive-alert-title {
  font-size: 0.9rem;
  font-weight: 700;
  line-height: 1.35;
  color: var(--ai-text-primary, #0F172A);
  word-break: break-word;
}

.ai-proactive-panel--dark .ai-proactive-alert-title {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-proactive-alert-summary {
  font-size: 0.81rem;
  line-height: 1.48;
  color: var(--ai-text-secondary, #475569);
  word-break: break-word;
}

.ai-proactive-panel--dark .ai-proactive-alert-summary {
  color: var(--ai-text-secondary, #CBD5E1);
}

.ai-proactive-alert-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  padding-top: 8px;
  margin-top: 2px;
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.11));
}

/* ── Reports Grid ───────────────────────────────────────────── */
.ai-proactive-reports-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  flex-shrink: 0;
}

.ai-proactive-report-actions {
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.11));
}

/* ── Empty State ────────────────────────────────────────────── */
.ai-proactive-empty {
  border: 1px dashed rgba(66, 165, 245, 0.34) !important;
  background: var(--ai-surface, #FFFFFF) !important;
}

.ai-proactive-panel--dark .ai-proactive-empty {
  background: var(--ai-surface, #131B2E) !important;
}

.ai-proactive-empty-orb {
  width: 54px;
  height: 54px;
  background: rgba(66, 165, 245, 0.12);
}

/* ── Report Preview Dialog ──────────────────────────────────── */
.ai-proactive-report-dialog {
  max-height: 90vh;
  background: var(--ai-canvas, #F8FAFC);
}

.ai-proactive-report-dialog--dark {
  background: var(--ai-canvas, #0B1221);
}

.ai-proactive-report-dialog--fullscreen {
  max-height: 100dvh;
  height: 100dvh;
}

.ai-proactive-dialog-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 45%, #42A5F5 100%);
}

.ai-proactive-report-dialog--dark .ai-proactive-dialog-hero {
  background: linear-gradient(135deg, #0B1F44 0%, #102F66 52%, #15458F 100%);
}

.ai-proactive-pre-box {
  border: 1px solid var(--ai-border, rgba(66, 165, 245, 0.2));
  background: var(--ai-surface, #FFFFFF);
  max-height: 360px;
  overflow: auto;
}

.ai-proactive-report-dialog--dark .ai-proactive-pre-box {
  background: var(--ai-surface, #131B2E);
}

.ai-proactive-pre {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  line-height: 1.5;
  color: var(--ai-text-primary, #0F172A);
}

.ai-proactive-report-dialog--dark .ai-proactive-pre {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-proactive-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.ai-tabular-nums {
  font-variant-numeric: tabular-nums;
}

.ai-proactive-btn {
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-proactive-btn:active {
  transform: scale(0.97);
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}

/* ── Container Query Breakpoints (390px / 500px / 800px / 1360px) ── */
@container ai-panel (min-width: 960px) {
  .ai-proactive-reports-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@container ai-panel (max-width: 660px) {
  .ai-proactive-report-label {
    display: none;
  }

  .ai-proactive-report-btn {
    min-width: 32px !important;
    padding-inline: 7px !important;
  }
}

@container ai-panel (max-width: 540px) {
  .ai-proactive-chrome {
    padding: 10px 12px;
    gap: 8px;
  }

  .ai-proactive-scroll {
    padding: 12px;
  }

  .ai-proactive-desktop-badge,
  .ai-proactive-run-label {
    display: none !important;
  }

  .ai-proactive-run-btn {
    min-width: 32px !important;
    padding-inline: 8px !important;
  }
}

@container ai-panel (max-width: 460px) {
  .ai-proactive-subtitle {
    display: none;
  }

  .ai-proactive-hero-badge {
    width: 32px;
    height: 32px;
  }

  .ai-proactive-kpi-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .ai-proactive-obs-kpi-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .ai-proactive-subtab {
    padding: 6px 4px;
    font-size: 0.72rem;
    gap: 4px;
  }
}

@media (hover: hover) and (pointer: fine) {
  .ai-proactive-alert-card:hover {
    border-color: rgba(66, 165, 245, 0.45);
    box-shadow: var(--ai-card-shadow-hover, 0 8px 24px rgba(21, 101, 192, 0.09));
  }

  .ai-proactive-kpi-pill:hover {
    border-color: rgba(66, 165, 245, 0.42);
    transform: translateY(-1px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-proactive-alert-card,
  .ai-proactive-kpi-pill,
  .ai-proactive-subtab,
  .ai-proactive-btn {
    transition: border-color 150ms ease, background-color 150ms ease;
    transform: none !important;
  }
}
</style>
