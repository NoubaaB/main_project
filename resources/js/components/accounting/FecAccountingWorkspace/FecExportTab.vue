<template>
  <div class="fec-export-tab">
    <!-- Loading Skeleton -->
    <div v-if="fecStore.overviewLoading && !preview">
      <!-- 6 KPI Summary Cards Skeleton -->
      <v-row dense class="mb-4">
        <v-col v-for="i in 6" :key="'exp-kpi-skel-' + i" cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="skel-bone" style="width: 48%; height: 12px;"></div>
              <div class="skel-bone" style="width: 34px; height: 34px; border-radius: 10px; flex-shrink: 0;"></div>
            </div>
            <div class="d-flex align-center" style="height: 32px;">
              <div class="skel-bone" style="width: 58%; height: 24px;"></div>
            </div>
            <div class="mt-1 d-flex align-center" style="height: 20px;">
              <div class="skel-bone" style="width: 46%; height: 11px;"></div>
            </div>
          </v-card>
        </v-col>
      </v-row>

      <!-- Export Action & Active Default Format Card Skeleton -->
      <v-card class="fec-panel-card pa-4 mb-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="flex-grow-1" style="min-width: 260px;">
            <div class="d-flex align-center ga-2 flex-wrap">
              <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px; flex-shrink: 0;"></div>
              <div class="skel-bone" style="width: 230px; height: 18px;"></div>
              <div class="skel-bone skel-pill" style="width: 84px; height: 20px;"></div>
            </div>
            <div class="d-flex align-center flex-wrap ga-2 mt-2">
              <div class="skel-bone skel-pill" style="width: 96px; height: 20px;"></div>
              <div class="skel-bone skel-pill" style="width: 108px; height: 20px;"></div>
              <div class="skel-bone skel-pill" style="width: 92px; height: 20px;"></div>
              <div class="skel-bone skel-pill" style="width: 124px; height: 20px;"></div>
              <div class="skel-bone skel-pill" style="width: 164px; height: 20px;"></div>
            </div>
          </div>

          <div class="d-flex align-center flex-wrap ga-2">
            <div class="skel-bone" style="width: 144px; height: 28px; border-radius: 8px;"></div>
            <div class="skel-bone" style="width: 192px; height: 36px; border-radius: 8px;"></div>
          </div>
        </div>
      </v-card>

      <!-- Completeness Gate Panel Skeleton -->
      <v-card class="fec-panel-card pa-4 mb-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div class="d-flex align-center ga-2">
            <div class="skel-bone skel-circle" style="width: 20px; height: 20px; flex-shrink: 0;"></div>
            <div class="skel-bone" style="width: 210px; height: 18px;"></div>
          </div>
          <div class="skel-bone skel-pill" style="width: 96px; height: 24px;"></div>
        </div>
        <div class="skel-bone" style="width: 68%; height: 13px;"></div>
      </v-card>

      <!-- Recent Exports Audit History Skeleton -->
      <v-card class="fec-panel-card pa-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div class="d-flex align-center ga-2">
            <div class="skel-bone skel-circle" style="width: 20px; height: 20px; flex-shrink: 0;"></div>
            <div class="skel-bone" style="width: 195px; height: 18px;"></div>
          </div>
          <div class="skel-bone skel-pill" style="width: 32px; height: 20px;"></div>
        </div>
        <div class="fec-table-wrap">
          <table class="fec-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('date') }}</th>
                <th class="text-center">{{ $t('fiscal_year') }}</th>
                <th class="text-center">{{ $t('fec_export_mode') }}</th>
                <th class="text-left">{{ $t('fec_filename') }}</th>
                <th class="text-right">{{ $t('fec_entries_lines') }}</th>
                <th class="text-left">SHA-256</th>
                <th class="text-left">{{ $t('fec_exported_by') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in 4" :key="'fec-exp-hist-skel-' + r" class="app-skeleton-table-row">
                <td><div class="skel-bone" style="width: 112px; height: 12px;"></div></td>
                <td class="text-center"><div class="skel-bone mx-auto" style="width: 42px; height: 13px;"></div></td>
                <td class="text-center"><div class="skel-bone skel-pill mx-auto" style="width: 78px; height: 20px;"></div></td>
                <td><div class="skel-bone" style="width: 160px; height: 12px;"></div></td>
                <td class="text-right"><div class="skel-bone ml-auto" style="width: 68px; height: 12px;"></div></td>
                <td><div class="skel-bone" style="width: 110px; height: 18px; border-radius: 6px;"></div></td>
                <td><div class="skel-bone" style="width: 92px; height: 12px;"></div></td>
              </tr>
            </tbody>
          </table>
        </div>
      </v-card>
    </div>

    <template v-else>
      <!-- 6 KPI Summary Cards -->
      <v-row dense class="mb-4">
        <!-- Validated Entries -->
        <v-col cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                {{ $t('fec_kpi_validated_entries') }}
              </span>
              <div class="fec-kpi-icon" style="background: rgba(123, 31, 162, 0.12); color: #7B1FA2;">
                <v-icon size="18" color="#7B1FA2">mdi-lock-check-outline</v-icon>
              </div>
            </div>
            <div class="text-h5 font-weight-bold tabular-nums text-fec">
              {{ summary.validated_entries_count ?? 0 }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('fec_kpi_lines_count', { count: summary.validated_lines_count ?? 0 }) }}
            </div>
          </v-card>
        </v-col>

        <!-- Draft Entries -->
        <v-col cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                {{ $t('fec_kpi_draft_entries') }}
              </span>
              <div
                class="fec-kpi-icon"
                :style="{
                  background: Number(summary.draft_entries_count || 0) > 0 ? 'rgba(217, 119, 6, 0.14)' : 'rgba(5, 150, 105, 0.12)',
                }"
              >
                <v-icon size="18" :color="Number(summary.draft_entries_count || 0) > 0 ? 'warning' : 'success'">
                  {{ Number(summary.draft_entries_count || 0) > 0 ? 'mdi-file-clock-outline' : 'mdi-check-circle-outline' }}
                </v-icon>
              </div>
            </div>
            <div
              class="text-h5 font-weight-bold tabular-nums"
              :class="Number(summary.draft_entries_count || 0) > 0 ? 'text-warning' : 'text-success'"
            >
              {{ summary.draft_entries_count ?? 0 }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ Number(summary.draft_entries_count || 0) > 0 ? $t('fec_drafts_blocking_hint') : $t('fec_no_drafts_hint') }}
            </div>
          </v-card>
        </v-col>

        <!-- Total Debit -->
        <v-col cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                {{ $t('fec_total_debit') }}
              </span>
              <div class="fec-kpi-icon" style="background: rgba(123, 31, 162, 0.12); color: #7B1FA2;">
                <v-icon size="18" color="#7B1FA2">mdi-arrow-up-bold-circle-outline</v-icon>
              </div>
            </div>
            <div class="text-h5 font-weight-bold tabular-nums">
              {{ main.formatDisplayNumber(summary.total_debit || 0) }}
              <span class="text-caption font-weight-medium text-medium-emphasis">{{ main.currency }}</span>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">{{ $t('fec_validated_scope_only') }}</div>
          </v-card>
        </v-col>

        <!-- Total Credit -->
        <v-col cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                {{ $t('fec_total_credit') }}
              </span>
              <div class="fec-kpi-icon" style="background: rgba(123, 31, 162, 0.12); color: #7B1FA2;">
                <v-icon size="18" color="#7B1FA2">mdi-arrow-down-bold-circle-outline</v-icon>
              </div>
            </div>
            <div class="text-h5 font-weight-bold tabular-nums">
              {{ main.formatDisplayNumber(summary.total_credit || 0) }}
              <span class="text-caption font-weight-medium text-medium-emphasis">{{ main.currency }}</span>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">{{ $t('fec_validated_scope_only') }}</div>
          </v-card>
        </v-col>

        <!-- Balance Check -->
        <v-col cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                {{ $t('fec_balance_check') }}
              </span>
              <div
                class="fec-kpi-icon"
                :style="{ background: summary.is_balanced ? 'rgba(5, 150, 105, 0.12)' : 'rgba(220, 38, 38, 0.12)' }"
              >
                <v-icon size="18" :color="summary.is_balanced ? 'success' : 'error'">
                  {{ summary.is_balanced ? 'mdi-scale-balance' : 'mdi-scale-unbalanced' }}
                </v-icon>
              </div>
            </div>
            <div class="text-h6 font-weight-bold" :class="summary.is_balanced ? 'text-success' : 'text-error'">
              {{ summary.is_balanced ? $t('fec_balanced') : $t('fec_unbalanced') }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1 tabular-nums">
              {{ $t('fec_balance_delta') }}: {{ main.formatDisplayNumber(summary.balance_delta || 0) }} {{ main.currency }}
            </div>
          </v-card>
        </v-col>

        <!-- Sequence Continuity -->
        <v-col cols="12" sm="6" lg="4">
          <v-card class="fec-kpi-card pa-4" elevation="0" rounded="xl">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                {{ $t('fec_sequence_check') }}
              </span>
              <div
                class="fec-kpi-icon"
                :style="{ background: summary.sequence_ok ? 'rgba(5, 150, 105, 0.12)' : 'rgba(220, 38, 38, 0.12)' }"
              >
                <v-icon size="18" :color="summary.sequence_ok ? 'success' : 'error'">
                  {{ summary.sequence_ok ? 'mdi-numeric' : 'mdi-alert-octagon-outline' }}
                </v-icon>
              </div>
            </div>
            <div class="text-h6 font-weight-bold" :class="summary.sequence_ok ? 'text-success' : 'text-error'">
              {{ summary.sequence_ok ? $t('fec_sequence_continuous') : $t('fec_sequence_broken') }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('fec_missing_docs_count', { count: summary.missing_document_count ?? 0 }) }}
            </div>
          </v-card>
        </v-col>
      </v-row>

      <!-- Export Actions & Active Default Format Card -->
      <v-card class="fec-panel-card pa-4 mb-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="20" color="#7B1FA2">mdi-file-delimited-outline</v-icon>
              <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_download_section_title', { year }) }}</span>
              <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
                {{ $t('fec_18_columns_badge') }}
              </v-chip>
            </div>
            <div class="d-flex align-center flex-wrap ga-2 mt-2 text-caption text-medium-emphasis">
              <v-chip size="x-small" variant="outlined" color="#7B1FA2">
                {{ $t('fec_setting_separator') }}: <strong class="ml-1">{{ displaySeparator }}</strong>
              </v-chip>
              <v-chip size="x-small" variant="outlined" color="#7B1FA2">
                {{ $t('fec_setting_encoding') }}: <strong class="ml-1">{{ activeSettings.encoding || 'UTF-8' }}</strong>
              </v-chip>
              <v-chip size="x-small" variant="outlined" color="#7B1FA2">
                {{ $t('fec_setting_decimal') }}: <strong class="ml-1">{{ activeSettings.decimal_separator || ',' }}</strong>
              </v-chip>
              <v-chip size="x-small" variant="outlined" color="#7B1FA2">
                {{ $t('fec_setting_date_format') }}: <strong class="ml-1">{{ activeSettings.date_format || 'YYYYMMDD' }}</strong>
              </v-chip>
              <v-chip size="x-small" variant="outlined" color="#7B1FA2">
                {{ $t('fec_setting_filename_pattern') }}: <strong class="ml-1">{{ activeSettings.filename_pattern || 'FEC-{ice}-{year}.csv' }}</strong>
              </v-chip>
            </div>
          </div>

          <div class="d-flex align-center flex-wrap ga-2">
            <v-btn
              v-if="canManageMappings"
              variant="tonal"
              color="#7B1FA2"
              rounded="lg"
              size="small"
              prepend-icon="mdi-cog-outline"
              @click="$emit('switch-tab', 'accounts')"
            >
              {{ $t('fec_configure_format') }}
            </v-btn>

            <v-btn
              color="#7B1FA2"
              variant="flat"
              rounded="lg"
              size="default"
              class="text-white font-weight-bold"
              prepend-icon="mdi-download-outline"
              :loading="fecStore.exporting && fecStore.exportModeInFlight === 'complete'"
              :disabled="!canExport || !preview?.can_export_complete || fecStore.exporting"
              @click="downloadFec('complete')"
            >
              {{ $t('fec_download_complete_btn') }}
            </v-btn>
          </div>
        </div>

        <!-- Permission notice if user lacks explicit accounting.fec.export -->
        <v-alert
          v-if="!canExport"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="lg"
          icon="mdi-shield-lock-outline"
          class="mt-3"
        >
          {{ $t('fec_no_export_permission_notice') }}
        </v-alert>

        <!-- Explicit PARTIAL Export Option (rendered ONLY when settings allow_partial_export === true) -->
        <div
          v-if="preview?.allow_partial_export"
          class="fec-partial-box rounded-xl pa-3 mt-4"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-3">
            <div class="d-flex align-start ga-2 flex-grow-1 min-w-0">
              <v-icon size="20" color="warning" class="mt-0-5 flex-shrink-0">mdi-alert-decagram-outline</v-icon>
              <div>
                <div class="d-flex align-center ga-2 flex-wrap">
                  <span class="text-subtitle-2 font-weight-bold text-warning">{{ $t('fec_partial_export_title') }}</span>
                  <v-chip size="x-small" color="warning" variant="flat" class="font-weight-bold">
                    {{ $t('fec_partial_badge') }}
                  </v-chip>
                </div>
                <div class="text-caption text-medium-emphasis mt-1">
                  {{ $t('fec_partial_export_warning') }}
                </div>
              </div>
            </div>

            <v-btn
              color="warning"
              variant="outlined"
              rounded="lg"
              size="small"
              class="font-weight-bold flex-shrink-0"
              prepend-icon="mdi-file-alert-outline"
              :loading="fecStore.exporting && fecStore.exportModeInFlight === 'partial'"
              :disabled="!canExport || !preview?.can_export_partial || fecStore.exporting"
              @click="partialConfirmDialog = true"
            >
              {{ $t('fec_download_partial_btn') }}
            </v-btn>
          </div>
        </div>
      </v-card>

      <!-- Completeness Gate Blockers Panel (French messages from backend gate & 422 responses) -->
      <v-card
        class="fec-panel-card pa-4 mb-4"
        :class="effectiveBlockers.length > 0 ? 'fec-gate-card--blocked' : 'fec-gate-card--ok'"
        elevation="0"
        rounded="xl"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div class="d-flex align-center ga-2">
            <v-icon size="20" :color="effectiveBlockers.length > 0 ? 'error' : 'success'">
              {{ effectiveBlockers.length > 0 ? 'mdi-shield-alert-outline' : 'mdi-shield-check-outline' }}
            </v-icon>
            <span class="text-subtitle-1 font-weight-bold">
              {{ effectiveBlockers.length > 0 ? $t('fec_blockers_title') : $t('fec_no_blockers_title') }}
            </span>
          </div>
          <v-chip
            size="small"
            :color="effectiveBlockers.length > 0 ? 'error' : 'success'"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ effectiveBlockers.length > 0 ? $t('fec_blockers_count', { count: effectiveBlockers.length }) : $t('fec_gate_ready') }}
          </v-chip>
        </div>

        <div v-if="effectiveBlockers.length === 0" class="text-body-2 text-medium-emphasis">
          {{ $t('fec_no_blockers_desc') }}
        </div>

        <div v-else class="d-flex flex-column ga-2">
          <div
            v-for="(blocker, bIdx) in effectiveBlockers"
            :key="'blk-' + (blocker.code || bIdx)"
            class="fec-blocker-row rounded-lg pa-3 d-flex align-start justify-space-between flex-wrap ga-2"
          >
            <div class="d-flex align-start ga-2 flex-grow-1 min-w-0">
              <v-icon
                size="18"
                :color="blocker.severity === 'warning' ? 'warning' : 'error'"
                class="mt-0-5 flex-shrink-0"
              >
                {{ blocker.severity === 'warning' ? 'mdi-alert-outline' : 'mdi-close-octagon-outline' }}
              </v-icon>
              <div class="min-w-0">
                <div class="text-body-2 font-weight-bold">
                  {{ blocker.message_fr || blocker.message || blocker.code }}
                </div>
                <div class="d-flex align-center flex-wrap ga-2 mt-1">
                  <v-chip size="x-small" variant="tonal" :color="blocker.severity === 'warning' ? 'warning' : 'error'">
                    {{ blocker.code }}
                  </v-chip>
                  <span v-if="formatBlockerDetails(blocker.details)" class="text-caption text-medium-emphasis">
                    {{ formatBlockerDetails(blocker.details) }}
                  </span>
                </div>
              </div>
            </div>

            <v-btn
              v-if="resolveBlockerAction(blocker.code)"
              size="x-small"
              variant="tonal"
              color="#7B1FA2"
              rounded="pill"
              :prepend-icon="resolveBlockerAction(blocker.code).icon"
              @click="$emit('switch-tab', resolveBlockerAction(blocker.code).tab)"
            >
              {{ resolveBlockerAction(blocker.code).label }}
            </v-btn>
          </div>
        </div>

        <!-- Source Anomalies Collapsible Table -->
        <div v-if="sourceAnomalies.length > 0" class="mt-4 pt-3 border-t">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-subtitle-2 font-weight-bold text-error d-flex align-center ga-1">
              <v-icon size="16" color="error">mdi-file-alert-outline</v-icon>
              {{ $t('fec_source_anomalies_title') }} ({{ sourceAnomalies.length }})
            </span>
            <v-btn
              size="x-small"
              variant="text"
              color="#7B1FA2"
              @click="showAnomalies = !showAnomalies"
            >
              {{ showAnomalies ? $t('hide') : $t('show') }}
            </v-btn>
          </div>
          <v-expand-transition>
            <div v-show="showAnomalies" class="fec-table-wrap">
              <table class="fec-table">
                <thead>
                  <tr>
                    <th class="text-left">{{ $t('fec_source_document') }}</th>
                    <th class="text-left">{{ $t('code') }}</th>
                    <th class="text-left">{{ $t('fec_anomaly_reason') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(anom, aIdx) in sourceAnomalies" :key="'anom-' + aIdx">
                    <td class="font-weight-medium tabular-nums">{{ anom.source_type }} #{{ anom.source_id }}</td>
                    <td>
                      <v-chip size="x-small" color="error" variant="tonal">{{ anom.code }}</v-chip>
                    </td>
                    <td>{{ anom.message_fr || anom.message }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </v-expand-transition>
        </div>
      </v-card>

      <!-- Recent Exports Audit History -->
      <v-card class="fec-panel-card pa-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div class="d-flex align-center ga-2">
            <v-icon size="20" color="#7B1FA2">mdi-history</v-icon>
            <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_recent_exports_title') }}</span>
          </div>
          <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
            {{ recentExports.length }}
          </v-chip>
        </div>

        <div v-if="recentExports.length === 0" class="text-center py-6 text-medium-emphasis">
          <v-icon size="38" color="#7B1FA2" style="opacity: 0.45;" class="mb-2">mdi-file-export-outline</v-icon>
          <div class="text-body-2">{{ $t('fec_no_recent_exports') }}</div>
        </div>

        <div v-else class="fec-table-wrap">
          <table class="fec-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('date') }}</th>
                <th class="text-center">{{ $t('fiscal_year') }}</th>
                <th class="text-center">{{ $t('fec_export_mode') }}</th>
                <th class="text-left">{{ $t('fec_filename') }}</th>
                <th class="text-right">{{ $t('fec_entries_lines') }}</th>
                <th class="text-left">SHA-256</th>
                <th class="text-left">{{ $t('fec_exported_by') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="exp in recentExports" :key="exp.id">
                <td class="tabular-nums text-caption">{{ formatDateTime(exp.exported_at) }}</td>
                <td class="text-center font-weight-bold tabular-nums">{{ exp.fiscal_year }}</td>
                <td class="text-center">
                  <v-chip
                    size="x-small"
                    :color="exp.export_mode === 'partial' ? 'warning' : 'success'"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ exp.export_mode === 'partial' ? $t('fec_mode_partial') : $t('fec_mode_complete') }}
                  </v-chip>
                </td>
                <td class="font-weight-medium text-caption">{{ exp.filename }}</td>
                <td class="text-right tabular-nums text-caption">
                  {{ exp.entry_count }} / {{ exp.line_count }}
                </td>
                <td class="text-caption">
                  <div class="d-inline-flex align-center ga-1">
                    <code class="fec-hash-chip">{{ shortenHash(exp.file_sha256) }}</code>
                    <v-btn
                      v-if="exp.file_sha256"
                      icon
                      size="x-small"
                      variant="text"
                      color="#7B1FA2"
                      :title="$t('copy')"
                      @click="copyHash(exp.file_sha256)"
                    >
                      <v-icon size="13">mdi-content-copy</v-icon>
                    </v-btn>
                  </div>
                </td>
                <td class="text-caption">{{ exp.exported_by_name || '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </v-card>
    </template>

    <!-- Partial Export Confirmation Dialog -->
    <v-dialog v-model="partialConfirmDialog" max-width="520">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 d-flex align-center ga-2 text-white" style="background: linear-gradient(135deg, #E65100 0%, #D97706 100%);">
          <v-icon color="white">mdi-alert-decagram-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_partial_confirm_title') }}</span>
        </v-card-title>
        <v-card-text class="pa-5">
          <v-alert type="warning" variant="tonal" density="compact" rounded="lg" class="mb-3">
            {{ $t('fec_partial_export_warning') }}
          </v-alert>
          <div class="text-body-2">
            {{ $t('fec_partial_confirm_body', { year }) }}
          </div>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="partialConfirmDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="warning"
            variant="flat"
            rounded="lg"
            class="font-weight-bold"
            prepend-icon="mdi-download-outline"
            :loading="fecStore.exporting && fecStore.exportModeInFlight === 'partial'"
            @click="confirmPartialDownload"
          >
            {{ $t('fec_download_partial_btn') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useAccountingFec } from '@/stores/AccountingFec';

export default {
  name: 'FecExportTab',
  props: {
    year: { type: Number, required: true },
    canExport: { type: Boolean, default: false },
    canManageMappings: { type: Boolean, default: false },
    canValidate: { type: Boolean, default: false },
    canBackfill: { type: Boolean, default: false },
  },
  emits: ['switch-tab', 'notify'],
  data() {
    return {
      showAnomalies: false,
      partialConfirmDialog: false,
    };
  },
  computed: {
    main() { return useMain(); },
    fecStore() { return useAccountingFec(); },
    preview() { return this.fecStore.preview; },
    summary() { return this.preview?.summary || {}; },
    activeSettings() { return this.fecStore.overview?.settings || this.fecStore.settings || {}; },
    recentExports() { return this.fecStore.recentExports || []; },
    sourceAnomalies() { return Array.isArray(this.preview?.source_anomalies) ? this.preview.source_anomalies : []; },
    displaySeparator() {
      const sep = String(this.activeSettings.separator || ';');
      if (sep === '\t' || sep === '\\t' || sep.toLowerCase() === 'tab') return 'TAB (\\t)';
      return `"${sep}"`;
    },
    effectiveBlockers() {
      const previewBlockers = Array.isArray(this.preview?.blockers) ? this.preview.blockers : [];
      const errBlockers = Array.isArray(this.fecStore.lastExportError?.blockers)
        ? this.fecStore.lastExportError.blockers
        : [];
      if (errBlockers.length === 0) return previewBlockers;
      const seen = new Set(previewBlockers.map((b) => `${b.code}|${b.message_fr || b.message}`));
      const merged = [...previewBlockers];
      for (const b of errBlockers) {
        const k = `${b.code}|${b.message_fr || b.message}`;
        if (!seen.has(k)) {
          seen.add(k);
          merged.push(b);
        }
      }
      return merged;
    },
  },
  methods: {
    formatDateTime(val) {
      if (!val) return '—';
      try {
        return new Date(val).toLocaleString();
      } catch {
        return String(val);
      }
    },
    shortenHash(hash) {
      const s = String(hash || '');
      if (!s) return '—';
      return s.length > 16 ? `${s.slice(0, 12)}…${s.slice(-4)}` : s;
    },
    async copyHash(hash) {
      try {
        await navigator.clipboard.writeText(String(hash));
        this.$emit('notify', {
          title: this.$t('fec_hash_copied'),
          message: this.shortenHash(hash),
          type: 'success',
          icon: 'mdi-content-copy',
        });
      } catch {
        // ignore clipboard failure
      }
    },
    formatBlockerDetails(details) {
      if (!details) return '';
      if (Array.isArray(details)) return details.slice(0, 8).join(', ');
      if (typeof details === 'object') {
        const parts = Object.entries(details)
          .slice(0, 4)
          .map(([k, v]) => `${k}: ${Array.isArray(v) ? v.join(', ') : v}`);
        return parts.join(' • ');
      }
      return String(details);
    },
    resolveBlockerAction(code) {
      const c = String(code || '').toLowerCase();
      if (c.includes('mapping') || c.includes('unmapped') || c.includes('unconfirmed')) {
        return { tab: 'accounts', label: this.$t('fec_fix_mappings'), icon: 'mdi-file-tree-outline' };
      }
      if (c.includes('draft') || c.includes('unvalidated') || c.includes('balance') || c.includes('document')) {
        return { tab: 'entries', label: this.$t('fec_open_entries'), icon: 'mdi-book-multiple-outline' };
      }
      if (c.includes('unposted') || c.includes('no_validated')) {
        return { tab: 'backfill', label: this.$t('fec_open_backfill'), icon: 'mdi-database-sync-outline' };
      }
      return null;
    },
    async confirmPartialDownload() {
      this.partialConfirmDialog = false;
      await this.downloadFec('partial');
    },
    async downloadFec(mode = 'complete') {
      const res = await this.fecStore.exportFec(this.year, mode);
      if (res.ok) {
        await this.fecStore.fetchOverview(this.year, { force: true }).catch(() => {});
        this.$emit('notify', {
          title: mode === 'partial' ? this.$t('fec_partial_exported_success') : this.$t('fec_exported_success'),
          type: mode === 'partial' ? 'warning' : 'success',
          icon: 'mdi-file-download-outline',
          details: [
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(this.year), color: '#7B1FA2' },
            { icon: 'mdi-file-delimited-outline', label: this.$t('fec_filename'), value: res.filename, color: '#7B1FA2' },
            {
              icon: 'mdi-shield-check-outline',
              label: this.$t('fec_export_mode'),
              value: mode === 'partial' ? this.$t('fec_mode_partial') : this.$t('fec_mode_complete'),
              color: mode === 'partial' ? 'warning' : 'success',
            },
          ],
        });
      } else {
        this.$emit('notify', {
          title: this.$t('fec_export_blocked_title'),
          message: res.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-shield-alert-outline',
          details: (res.blockers || []).slice(0, 4).map((b) => ({
            icon: 'mdi-close-octagon-outline',
            label: b.code || this.$t('error'),
            value: b.message_fr || b.message || '',
            color: 'error',
          })),
        });
      }
    },
  },
};
</script>

<style scoped>
.fec-kpi-card,
.fec-panel-card {
  border: 1.5px solid rgba(var(--v-border-color), 0.14);
  background: rgb(var(--v-theme-surface));
}

.fec-kpi-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.fec-gate-card--ok {
  border-color: rgba(5, 150, 105, 0.35);
}

.fec-gate-card--blocked {
  border-color: rgba(220, 38, 38, 0.35);
}

.fec-blocker-row {
  background: rgba(220, 38, 38, 0.05);
  border: 1px solid rgba(220, 38, 38, 0.18);
}

.fec-partial-box {
  background: rgba(217, 119, 6, 0.07);
  border: 1.5px dashed rgba(217, 119, 6, 0.4);
}

.fec-table-wrap {
  overflow-x: auto;
}

.fec-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.fec-table thead th {
  padding: 10px 12px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  white-space: nowrap;
}

.fec-table tbody td {
  padding: 10px 12px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
  vertical-align: middle;
}

.fec-hash-chip {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 11px;
  padding: 2px 6px;
  border-radius: 6px;
  background: rgba(123, 31, 162, 0.08);
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

.text-fec {
  color: #7B1FA2;
}

:deep(.v-theme--dark) .text-fec,
.v-theme--dark .text-fec {
  color: #CE93D8;
}
</style>
