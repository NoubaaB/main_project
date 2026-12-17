<template>
  <div
    class="ai-proactive-panel ai-scroll-pane d-flex flex-column h-100 min-h-0 pa-4 pa-sm-5 ga-4 overflow-y-auto"
    :class="isDark ? 'ai-proactive-panel--dark' : 'ai-proactive-panel--light'"
    :dir="isRtl ? 'rtl' : 'auto'"
  >
    <!-- ── TOP HEADER STRIP ───────────────────────────────────── -->
    <div class="d-flex align-start justify-space-between flex-wrap ga-3 flex-shrink-0">
      <div class="d-flex align-start ga-3 min-w-0 flex-grow-1">
        <div class="ai-proactive-hero-badge d-flex align-center justify-center rounded-lg flex-shrink-0">
          <v-icon size="22" color="white">mdi-shield-search</v-icon>
        </div>

        <div class="min-w-0 flex-grow-1">
          <div class="d-flex align-center flex-wrap ga-2">
            <span class="text-subtitle-1 font-weight-bold text-start" style="line-height: 1.25;">
              {{ $t('ai_proactive_tab') }}
            </span>

            <v-chip
              size="x-small"
              color="#42A5F5"
              variant="tonal"
              class="font-weight-bold"
            >
              <v-icon start size="12">mdi-eye-check-outline</v-icon>
              {{ $t('ai_proactive_read_only_badge') }}
            </v-chip>

            <v-chip
              size="x-small"
              :color="store.proactiveEffectiveEnabled ? 'success' : 'warning'"
              variant="flat"
              class="font-weight-bold text-white"
            >
              <v-icon start size="12">
                {{ store.proactiveEffectiveEnabled ? 'mdi-check-circle-outline' : 'mdi-power-plug-off-outline' }}
              </v-icon>
              {{ store.proactiveEffectiveEnabled ? $t('ai_proactive_enabled_label') : $t('ai_proactive_disabled_label') }}
            </v-chip>

            <v-chip
              v-if="mutationsLocked"
              size="x-small"
              color="#42A5F5"
              variant="outlined"
              class="font-weight-bold"
            >
              <v-icon start size="12">mdi-shield-lock-outline</v-icon>
              {{ $t('ai_proactive_mutations_locked') }}
            </v-chip>
          </div>

          <div class="text-caption text-medium-emphasis mt-1 text-start">
            {{ $t('ai_proactive_subtitle') }}
          </div>
        </div>
      </div>

      <!-- Header Action Buttons -->
      <div class="d-flex align-center flex-wrap ga-2 flex-shrink-0">
        <v-btn
          size="small"
          variant="flat"
          color="#42A5F5"
          rounded
          class="ai-proactive-btn text-white font-weight-bold px-3 text-none"
          :loading="store.proactiveRunning"
          :disabled="store.proactiveRunning"
          prepend-icon="mdi-radar"
          @click="store.runProactiveMonitors()"
        >
          {{ store.proactiveRunning ? $t('ai_proactive_running') : $t('ai_proactive_run_now') }}
        </v-btn>

        <v-btn
          size="small"
          variant="tonal"
          color="#42A5F5"
          rounded
          class="ai-proactive-btn font-weight-bold px-3 text-none"
          :loading="store.proactiveGeneratingReport"
          :disabled="store.proactiveGeneratingReport"
          prepend-icon="mdi-file-chart-outline"
          @click="store.generateProactiveDailyReport()"
        >
          {{ store.proactiveGeneratingReport ? $t('ai_proactive_generating_report') : $t('ai_proactive_generate_report') }}
        </v-btn>

        <v-btn
          size="small"
          variant="tonal"
          color="#42A5F5"
          rounded
          class="ai-proactive-btn px-3 text-none"
          :loading="store.proactiveLoading || store.proactiveReportsLoading"
          prepend-icon="mdi-refresh"
          @click="refreshAll"
        >
          {{ $t('ai_proactive_refresh') }}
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

    <!-- ── KILL SWITCH WARNING BANNER ─────────────────────────── -->
    <v-alert
      v-if="!store.proactiveEffectiveEnabled"
      type="warning"
      variant="tonal"
      rounded="xl"
      density="comfortable"
      icon="mdi-power-plug-off-outline"
      class="flex-shrink-0"
    >
      <div class="text-body-2 font-weight-bold">{{ $t('ai_proactive_kill_switch_off') }}</div>
      <div class="text-caption mt-1">{{ $t('ai_proactive_kill_switch_hint') }}</div>
    </v-alert>

    <!-- ── GUARDRAILS & RUNTIME STATUS STRIP ──────────────────── -->
    <v-card class="ai-proactive-surface-card rounded-xl border pa-3 flex-shrink-0" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2 text-caption font-weight-bold" style="color: #42A5F5;">
          <v-icon size="16" color="#42A5F5">mdi-shield-check-outline</v-icon>
          <span>{{ $t('ai_proactive_status_panel_title') }}</span>
        </div>

        <div class="d-flex align-center flex-wrap ga-2">
          <v-chip
            v-if="store.proactiveStatus?.environment"
            size="x-small"
            color="#42A5F5"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ $t('ai_proactive_env_label') }}: {{ store.proactiveStatus.environment }}
          </v-chip>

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
      </div>
    </v-card>

    <!-- ── 4 CRISP KPI CARDS ──────────────────────────────────── -->
    <div class="flex-shrink-0">
      <v-row dense>
        <v-col cols="6" sm="3">
          <div class="pa-3 rounded-xl border text-center ai-proactive-kpi-card ai-proactive-kpi-card--blue">
            <div class="text-caption text-medium-emphasis text-truncate mb-1">
              {{ $t('ai_proactive_kpi_unread') }}
            </div>
            <div class="text-h6 font-weight-bold" style="color: #42A5F5;">
              {{ Number(store.proactiveCounts?.unread ?? 0) }}
            </div>
          </div>
        </v-col>

        <v-col cols="6" sm="3">
          <div class="pa-3 rounded-xl border text-center ai-proactive-kpi-card ai-proactive-kpi-card--error">
            <div class="text-caption text-medium-emphasis text-truncate mb-1">
              {{ $t('ai_proactive_kpi_critical') }}
            </div>
            <div class="text-h6 font-weight-bold text-error">
              {{ Number(store.proactiveCounts?.critical ?? 0) }}
            </div>
          </div>
        </v-col>

        <v-col cols="6" sm="3">
          <div class="pa-3 rounded-xl border text-center ai-proactive-kpi-card ai-proactive-kpi-card--warning">
            <div class="text-caption text-medium-emphasis text-truncate mb-1">
              {{ $t('ai_proactive_kpi_warnings') }}
            </div>
            <div class="text-h6 font-weight-bold text-warning">
              {{ Number(store.proactiveCounts?.warning ?? 0) }}
            </div>
          </div>
        </v-col>

        <v-col cols="6" sm="3">
          <div class="pa-3 rounded-xl border text-center ai-proactive-kpi-card ai-proactive-kpi-card--blue">
            <div class="text-caption text-medium-emphasis text-truncate mb-1">
              {{ $t('ai_proactive_kpi_reports') }}
            </div>
            <div class="text-h6 font-weight-bold" style="color: #42A5F5;">
              {{ store.proactiveReports.length }}
            </div>
          </div>
        </v-col>
      </v-row>
    </div>

    <!-- ── FILTER BAR (AddCharge outlined / rounded / compact) ── -->
    <v-card class="ai-proactive-surface-card rounded-xl border pa-3 flex-shrink-0" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <!-- Severity Pills -->
        <div class="d-flex align-center flex-wrap ga-2">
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

        <!-- Category Select & Switches -->
        <div class="d-flex align-center flex-wrap ga-3">
          <div style="min-width: 190px; max-width: 240px;">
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
              class="text-ai-input"
              @update:model-value="setCategoryFilter"
            />
          </div>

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
    </v-card>

    <!-- ── PROACTIVE ALERTS SECTION ───────────────────────────── -->
    <div class="d-flex flex-column ga-3 flex-shrink-0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2">
          <v-icon size="18" color="#42A5F5">mdi-bell-alert-outline</v-icon>
          <span class="text-subtitle-2 font-weight-bold">{{ $t('ai_proactive_alerts_section') }}</span>
          <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
            {{ store.proactiveAlerts.length }}
          </v-chip>
        </div>
      </div>

      <!-- Loading Skeleton -->
      <AiSkeletonLoaders
        v-if="store.proactiveLoading && store.proactiveAlerts.length === 0"
        variant="triggers"
        :count="3"
      />

      <!-- Empty Alerts Card -->
      <v-card
        v-else-if="store.proactiveAlerts.length === 0"
        class="rounded-xl border pa-6 text-center"
        elevation="0"
        style="border-style: dashed !important; border-color: rgba(66, 165, 245, 0.3) !important;"
      >
        <div
          class="mx-auto mb-3 d-flex align-center justify-center rounded-circle"
          style="width: 56px; height: 56px; background: rgba(66, 165, 245, 0.12);"
        >
          <v-icon size="28" color="#42A5F5">mdi-shield-check-outline</v-icon>
        </div>
        <div class="text-subtitle-2 font-weight-bold mb-1">{{ $t('ai_proactive_no_alerts') }}</div>
        <div class="text-caption text-medium-emphasis mx-auto" style="max-width: 400px;">
          {{ $t('ai_proactive_no_alerts_hint') }}
        </div>
      </v-card>

      <!-- Alerts List -->
      <div v-else class="d-flex flex-column ga-3">
        <v-card
          v-for="alert in store.proactiveAlerts"
          :key="alert.id || alert.alert_uuid"
          class="ai-proactive-alert-card rounded-xl border pa-4"
          :class="{ 'ai-proactive-alert-card--unread': !store.isProactiveAlertRead(alert) }"
          :style="{ borderInlineStart: `4px solid ${severityHex(alert.severity)} !important` }"
          elevation="0"
        >
          <!-- Top Meta Badges -->
          <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-2">
            <div class="d-flex align-center flex-wrap ga-2 min-w-0">
              <span
                v-if="!store.isProactiveAlertRead(alert)"
                class="ai-proactive-unread-dot flex-shrink-0"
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

              <v-chip
                v-if="alert.module_key"
                size="x-small"
                color="#42A5F5"
                variant="outlined"
                class="font-weight-medium"
              >
                {{ alert.module_key }}
              </v-chip>

              <v-chip
                v-if="Number(alert.occurrence_count || 1) > 1"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-bold"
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
              class="text-caption text-medium-emphasis flex-shrink-0"
            >
              {{ $t('ai_proactive_last_seen', { time: formatDateTime(alert.last_detected_at || alert.first_detected_at || alert.created_at) }) }}
            </span>
          </div>

          <!-- Title & Summary -->
          <div class="text-subtitle-2 font-weight-bold text-start mb-1">
            {{ store.resolveProactiveAlertTitle(alert) }}
          </div>
          <div class="text-body-2 text-medium-emphasis text-start mb-3">
            {{ store.resolveProactiveAlertSummary(alert) }}
          </div>

          <!-- Metrics Snapshot Chips -->
          <div v-if="alertMetricEntries(alert).length > 0" class="d-flex flex-wrap ga-2 mb-3">
            <v-chip
              v-for="m in alertMetricEntries(alert)"
              :key="m.key"
              size="x-small"
              color="#42A5F5"
              variant="tonal"
              class="font-weight-medium"
            >
              <span class="text-medium-emphasis me-1">{{ m.label }}:</span>
              <strong>{{ m.value }}</strong>
            </v-chip>
          </div>

          <v-divider color="#42A5F5" class="mb-3 opacity-25" />

          <!-- Compact Alert Action Bar -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center flex-wrap ga-2">
              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded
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
                variant="tonal"
                color="warning"
                rounded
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
                variant="tonal"
                color="red-lighten-1"
                rounded
                class="ai-proactive-btn text-none font-weight-bold"
                :loading="store.proactiveAlertActionId === alert.id"
                prepend-icon="mdi-close-circle-outline"
                @click="store.dismissProactiveAlert(alert, null)"
              >
                {{ $t('ai_proactive_dismiss') }}
              </v-btn>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <v-btn
                v-if="alert.route_path"
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded
                class="ai-proactive-btn text-none font-weight-bold"
                prepend-icon="mdi-open-in-new"
                @click="$emit('navigate', alert.route_path)"
              >
                {{ $t('ai_proactive_open_module') }}
              </v-btn>

              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded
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
                rounded
                class="ai-proactive-btn text-white text-none font-weight-bold px-3"
                :loading="store.proactivePreparingProposalId === alert.id"
                prepend-icon="mdi-shield-check-outline"
                @click="store.prepareProactiveProposal(alert)"
              >
                {{ store.proactivePreparingProposalId === alert.id ? $t('ai_proactive_preparing_proposal') : $t('ai_proactive_prepare_proposal') }}
              </v-btn>
            </div>
          </div>
        </v-card>
      </div>
    </div>

    <v-divider color="#42A5F5" class="flex-shrink-0 my-1" />

    <!-- ── DAILY INTELLIGENCE REPORTS SECTION ─────────────────── -->
    <div class="d-flex flex-column ga-3 flex-shrink-0 pb-3">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2">
          <v-icon size="18" color="#42A5F5">mdi-file-chart-outline</v-icon>
          <span class="text-subtitle-2 font-weight-bold">{{ $t('ai_proactive_reports_section') }}</span>
          <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
            {{ store.proactiveReports.length }}
          </v-chip>
        </div>
      </div>

      <AiSkeletonLoaders
        v-if="store.proactiveReportsLoading && store.proactiveReports.length === 0"
        variant="triggers"
        :count="2"
      />

      <v-card
        v-else-if="store.proactiveReports.length === 0"
        class="rounded-xl border pa-6 text-center"
        elevation="0"
        style="border-style: dashed !important; border-color: rgba(66, 165, 245, 0.3) !important;"
      >
        <div
          class="mx-auto mb-3 d-flex align-center justify-center rounded-circle"
          style="width: 52px; height: 52px; background: rgba(66, 165, 245, 0.12);"
        >
          <v-icon size="26" color="#42A5F5">mdi-newspaper-variant-outline</v-icon>
        </div>
        <div class="text-subtitle-2 font-weight-bold mb-1">{{ $t('ai_proactive_no_reports') }}</div>
        <div class="text-caption text-medium-emphasis mx-auto" style="max-width: 420px;">
          {{ $t('ai_proactive_no_reports_hint') }}
        </div>
      </v-card>

      <div v-else class="d-flex flex-column ga-3">
        <v-card
          v-for="report in store.proactiveReports"
          :key="report.id || report.report_uuid"
          class="ai-proactive-surface-card rounded-xl border pa-4"
          elevation="0"
        >
          <div class="d-flex align-start justify-space-between flex-wrap ga-3 mb-2">
            <div class="min-w-0 flex-grow-1">
              <div class="d-flex align-center flex-wrap ga-2 mb-1">
                <v-chip size="x-small" color="#42A5F5" variant="flat" class="font-weight-bold text-white">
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

            <!-- Report Preview & Export Buttons -->
            <div class="d-flex align-center flex-wrap ga-2 flex-shrink-0">
              <v-btn
                size="x-small"
                variant="flat"
                color="#42A5F5"
                rounded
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
                rounded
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
                rounded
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
                rounded
                class="ai-proactive-btn text-none font-weight-bold"
                :loading="store.proactiveExportingReportId === `${report.id}:csv`"
                prepend-icon="mdi-file-delimited-outline"
                @click="store.exportProactiveReport(report, 'csv')"
              >
                {{ $t('ai_proactive_export_csv') }}
              </v-btn>
            </div>
          </div>

          <!-- Compact Report Metrics Preview -->
          <div v-if="reportMetricEntries(report).length > 0" class="d-flex flex-wrap ga-2 mt-2">
            <v-chip
              v-for="rm in reportMetricEntries(report)"
              :key="rm.key"
              size="x-small"
              color="#42A5F5"
              variant="tonal"
              class="font-weight-medium"
            >
              <span class="text-medium-emphasis me-1">{{ rm.label }}:</span>
              <strong>{{ rm.value }}</strong>
            </v-chip>
          </div>
        </v-card>
      </div>
    </div>

    <!-- ── REPORT PREVIEW DIALOG ──────────────────────────────── -->
    <v-dialog v-model="reportPreviewDialog.show" max-width="860" width="94vw" scrollable :z-index="2650">
      <v-card v-if="reportPreviewDialog.report" class="rounded-xl overflow-hidden" :dir="isRtl ? 'rtl' : 'auto'">
        <div class="ai-proactive-dialog-hero pa-4 d-flex align-center justify-space-between ga-3">
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ reportPreviewDialog.report.title }}
            </div>
            <div class="d-flex align-center flex-wrap ga-2 mt-1">
              <v-chip size="x-small" color="white" variant="tonal" class="text-white font-weight-bold">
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
            :title="$t('ai_proactive_close')"
            @click="reportPreviewDialog.show = false"
          />
        </div>

        <v-card-text class="pa-4 pa-sm-5">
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
                <v-card class="ai-proactive-surface-card rounded-xl border pa-3 h-100" elevation="0">
                  <div class="text-caption font-weight-bold mb-2" style="color: #42A5F5;">
                    {{ sec.title }}
                  </div>
                  <div class="d-flex flex-column ga-1">
                    <div
                      v-for="item in sec.items"
                      :key="item.key"
                      class="d-flex align-center justify-space-between ga-2 text-caption"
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
                  class="text-none font-weight-bold"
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
                  class="text-none font-weight-bold"
                  :class="{ 'text-white': reportPreviewDialog.mode === 'json' }"
                  @click="reportPreviewDialog.mode = 'json'"
                >
                  JSON
                </v-btn>
              </div>
            </div>

            <div class="ai-proactive-pre-box rounded-xl border pa-3">
              <pre dir="ltr" class="ai-proactive-pre">{{ previewRawContent }}</pre>
            </div>
          </div>
        </v-card-text>

        <v-divider color="#42A5F5" />

        <v-card-actions class="pa-4 d-flex align-center flex-wrap ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded
            class="text-none font-weight-bold"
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
            rounded
            class="text-none font-weight-bold"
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
            rounded
            class="text-none font-weight-bold"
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
            rounded
            class="text-white text-none font-weight-bold px-4"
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
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import { useTheme } from 'vuetify';
import { useAiChat } from '@/stores/aiChat';
import AiSkeletonLoaders from './AiSkeletonLoaders.vue';

const emit = defineEmits(['close', 'navigate', 'ask-ai']);

const { t, locale } = useI18n();
const theme = useTheme();
const store = useAiChat();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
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
  { value: 'low_spare_parts', title: t('ai_proactive_cat_spare_parts') },
  { value: 'overdue_invoices', title: t('ai_proactive_cat_invoices') },
  { value: 'inventory_discrepancies', title: t('ai_proactive_cat_inventory') },
  { value: 'daily_digest', title: t('ai_proactive_cat_daily_digest') },
]);

const reportPreviewDialog = reactive({
  show: false,
  report: null,
  mode: 'markdown',
});

function refreshAll() {
  store.fetchProactiveAlerts();
  store.fetchProactiveReports();
}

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
  min-height: 0;
}

.ai-proactive-panel > * {
  flex-shrink: 0;
}

.ai-proactive-hero-badge {
  width: 42px;
  height: 42px;
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  box-shadow: 0 6px 16px rgba(21, 101, 192, 0.28);
}

.ai-proactive-dialog-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
}

.ai-proactive-surface-card {
  border-color: rgba(66, 165, 245, 0.22) !important;
  background: rgba(var(--v-theme-surface), 0.72);
}

.ai-proactive-panel--dark .ai-proactive-surface-card {
  background: rgba(19, 27, 46, 0.78);
}

.ai-proactive-kpi-card {
  transition:
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1),
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-proactive-kpi-card--blue {
  background: rgba(66, 165, 245, 0.07);
  border-color: rgba(66, 165, 245, 0.24) !important;
}

.ai-proactive-kpi-card--error {
  background: rgba(239, 83, 80, 0.07);
  border-color: rgba(239, 83, 80, 0.25) !important;
}

.ai-proactive-kpi-card--warning {
  background: rgba(245, 158, 11, 0.07);
  border-color: rgba(245, 158, 11, 0.25) !important;
}

.ai-proactive-alert-card {
  border-color: rgba(66, 165, 245, 0.22) !important;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-proactive-alert-card--unread {
  background: rgba(66, 165, 245, 0.055);
}

.ai-proactive-panel--dark .ai-proactive-alert-card--unread {
  background: rgba(66, 165, 245, 0.1);
}

.ai-proactive-unread-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #42A5F5;
  box-shadow: 0 0 8px rgba(66, 165, 245, 0.75);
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

.ai-proactive-pre-box {
  border-color: rgba(66, 165, 245, 0.24) !important;
  background: rgba(var(--v-theme-surface-light), 0.7);
  max-height: 360px;
  overflow: auto;
}

.ai-proactive-pre {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  line-height: 1.5;
}

@media (hover: hover) and (pointer: fine) {
  .ai-proactive-alert-card:hover {
    border-color: rgba(66, 165, 245, 0.45) !important;
    box-shadow: 0 6px 20px rgba(21, 101, 192, 0.09);
  }

  .ai-proactive-kpi-card:hover {
    transform: translateY(-1px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-proactive-alert-card,
  .ai-proactive-kpi-card,
  .ai-proactive-btn {
    transition: border-color 150ms ease, box-shadow 150ms ease;
    transform: none !important;
  }
}
</style>
