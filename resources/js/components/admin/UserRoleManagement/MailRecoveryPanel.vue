<template>
  <div class="mrp-root">
    <!-- ==================== LOADING SKELETON (ZERO CLS) ==================== -->
    <div v-if="loading && !hasLoadedOnce" class="pa-1">
      <!-- KPI Strip Skeleton -->
      <div class="mrp-kpi-row mb-4">
        <div v-for="k in 7" :key="'mrp-kpi-sk-' + k" class="mrp-kpi-tile">
          <v-skeleton-loader type="avatar" width="36" height="36" class="app-skel-cell mrp-skel-kpi-icon flex-shrink-0" />
          <div class="flex-grow-1">
            <v-skeleton-loader type="text" width="76" class="app-skel-cell mb-1" />
            <v-skeleton-loader type="heading" width="40" class="app-skel-cell" />
          </div>
        </div>
      </div>

      <v-row>
        <v-col cols="12" lg="7">
          <div class="mrp-panel-card rounded-xl border pa-5">
            <div class="d-flex align-center justify-space-between mb-4">
              <div class="d-flex align-center ga-3">
                <v-skeleton-loader type="avatar" width="42" height="42" class="app-skel-cell mrp-skel-badge-icon flex-shrink-0" />
                <div>
                  <v-skeleton-loader type="heading" width="220" class="app-skel-cell mb-1" />
                  <v-skeleton-loader type="text" width="290" class="app-skel-cell" />
                </div>
              </div>
              <v-skeleton-loader type="chip" width="96" class="app-skel-cell" />
            </div>
            <v-row dense class="mb-3">
              <v-col cols="12" sm="6" v-for="i in 4" :key="'mrp-skel-env-' + i">
                <v-skeleton-loader type="heading" height="54" class="rounded-lg app-skel-input" />
              </v-col>
            </v-row>
            <div class="d-flex ga-2 mb-4">
              <v-skeleton-loader type="button" width="180" height="36" class="app-skel-cell" />
              <v-skeleton-loader type="button" width="200" height="36" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="heading" height="72" class="rounded-xl app-skel-input" />
          </div>
        </v-col>

        <v-col cols="12" lg="5">
          <div class="mrp-panel-card rounded-xl border pa-5">
            <div class="d-flex align-center justify-space-between mb-4">
              <div class="d-flex align-center ga-3">
                <v-skeleton-loader type="avatar" width="42" height="42" class="app-skel-cell mrp-skel-badge-icon flex-shrink-0" />
                <div>
                  <v-skeleton-loader type="heading" width="190" class="app-skel-cell mb-1" />
                  <v-skeleton-loader type="text" width="240" class="app-skel-cell" />
                </div>
              </div>
              <v-skeleton-loader type="chip" width="80" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-3" />
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-3" />
            <v-skeleton-loader type="text" width="60%" class="app-skel-cell mb-4" />
            <v-skeleton-loader type="button" width="100%" height="40" class="app-skel-cell" />
          </div>
        </v-col>
      </v-row>

      <!-- Table Skeleton -->
      <div class="mrp-panel-card rounded-xl border pa-5 mt-4">
        <div class="d-flex align-center justify-space-between mb-3">
          <v-skeleton-loader type="heading" width="240" class="app-skel-cell" />
          <v-skeleton-loader type="chip" width="90" class="app-skel-cell" />
        </div>
        <div class="rounded-xl border overflow-hidden mrp-table">
          <table class="w-100" style="border-collapse: collapse;">
            <thead>
              <tr>
                <th
                  v-for="col in userTableHeaders"
                  :key="'mrp-init-th-' + col.key"
                  class="mrp-th"
                  :class="col.align === 'end' ? 'text-right' : (col.align === 'center' ? 'text-center' : 'text-left')"
                >
                  <span class="mrp-th-title">{{ col.title }}</span>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in 5" :key="'mrp-init-usr-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="(col, cIdx) in userTableHeaders"
                  :key="'mrp-init-usr-c-' + col.key + '-' + r"
                  :class="col.align === 'end' ? 'text-right' : (col.align === 'start' ? 'text-left' : 'text-center')"
                >
                  <div v-if="col.key === 'name'" class="d-flex align-center ga-2 py-1">
                    <v-skeleton-loader type="avatar" width="30" height="30" class="app-skel-cell flex-shrink-0" />
                    <v-skeleton-loader type="text" :width="getTextSkeletonWidth(r, cIdx)" class="app-skel-cell flex-grow-1" style="max-width: 130px;" />
                  </div>
                  <div v-else-if="col.key === 'actions'" class="d-inline-flex align-center justify-end ga-2">
                    <v-skeleton-loader type="button" width="28" height="28" class="app-skel-cell flex-shrink-0" />
                    <v-skeleton-loader type="button" width="132" height="28" class="app-skel-cell flex-shrink-0" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="isUserChipCol(col.key)"
                    type="chip"
                    :width="getUserChipWidth(col.key)"
                    height="22"
                    :class="['app-skel-cell', col.align === 'start' ? '' : 'mx-auto']"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="getTextSkeletonWidth(r, cIdx)"
                    :class="['app-skel-cell', col.align === 'start' ? '' : 'mx-auto']"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ==================== LOADED CONTENT ==================== -->
    <template v-else>
      <!-- ==================== KPI OVERVIEW STRIP ==================== -->
      <div class="mrp-kpi-row mb-4">
        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(173, 20, 87, 0.12); color: #AD1457;">
            <v-icon size="20">mdi-account-group-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_kpi_total_users') }}</span>
            <span class="mrp-kpi-val">{{ enrichedUsers.length }}</span>
          </div>
        </div>

        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(5, 150, 105, 0.12); color: #059669;">
            <v-icon size="20">mdi-shield-check-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_kpi_enabled') }}</span>
            <span class="mrp-kpi-val">{{ enabledRecoveryCount }}</span>
          </div>
        </div>

        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(220, 38, 38, 0.12); color: #DC2626;">
            <v-icon size="20">mdi-shield-off-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_kpi_blocked') }}</span>
            <span class="mrp-kpi-val">{{ blockedRecoveryCount }}</span>
          </div>
        </div>

        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
            <v-icon size="20">mdi-email-multiple-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_kpi_total_dispatches') }}</span>
            <span class="mrp-kpi-val">{{ normalizedLogs.length }}</span>
          </div>
        </div>

        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
            <v-icon size="20">mdi-email-check-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_status_sent') }}</span>
            <span class="mrp-kpi-val">{{ logCounts.sent }}</span>
          </div>
        </div>

        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(5, 150, 105, 0.12); color: #059669;">
            <v-icon size="20">mdi-check-decagram-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_status_used') }}</span>
            <span class="mrp-kpi-val">{{ logCounts.used }}</span>
          </div>
        </div>

        <div class="mrp-kpi-tile">
          <div class="mrp-kpi-icon-pill" style="background: rgba(217, 119, 6, 0.12); color: #D97706;">
            <v-icon size="20">mdi-email-alert-outline</v-icon>
          </div>
          <div class="mrp-kpi-info">
            <span class="mrp-kpi-label">{{ $t('recovery_kpi_failed_blocked') }}</span>
            <span class="mrp-kpi-val">{{ logCounts.failed + logCounts.blocked }}</span>
          </div>
        </div>
      </div>

      <!-- ==================== TOP CARDS: SMTP STATUS + POLICY ==================== -->
      <v-row>
        <!-- LEFT CARD: SINGLE SMTP READ-ONLY STATUS, DIAGNOSTICS & TEST EMAIL -->
        <v-col cols="12" lg="7">
          <v-card class="mrp-panel-card rounded-xl border h-100 d-flex flex-column" elevation="0">
            <div class="mrp-accent-strip mrp-accent-mail"></div>
            <v-card-text class="pa-5 flex-grow-1 d-flex flex-column">
              <!-- Card Header & Status Badges -->
              <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-4">
                <div class="d-flex align-center ga-3">
                  <div class="mrp-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
                    <v-icon size="22">mdi-email-lock-outline</v-icon>
                  </div>
                  <div>
                    <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                      {{ $t('smtp_env_status_title') }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ $t('smtp_env_status_desc') }}
                    </div>
                  </div>
                </div>

                <div class="d-flex align-center flex-wrap ga-2">
                  <v-chip
                    size="x-small"
                    color="#1565C0"
                    variant="flat"
                    class="font-weight-bold text-white"
                    prepend-icon="mdi-server-network"
                  >
                    {{ $t('mail_transport_mode') }}: SMTP
                  </v-chip>

                  <v-chip
                    size="x-small"
                    :color="isSmtpConfigured ? 'success' : 'warning'"
                    variant="tonal"
                    class="font-weight-bold"
                    :prepend-icon="isSmtpConfigured ? 'mdi-check-decagram-outline' : 'mdi-alert-circle-outline'"
                  >
                    {{ isSmtpConfigured ? $t('mail_configured_ready') : $t('mail_missing_badge') }}
                  </v-chip>

                  <v-chip
                    v-if="mailSetting.has_password"
                    size="x-small"
                    color="success"
                    variant="tonal"
                    class="font-weight-bold"
                    prepend-icon="mdi-lock-check-outline"
                  >
                    {{ $t('smtp_env_password_configured') }}
                  </v-chip>
                </div>
              </div>

              <!-- Read-Only SMTP Telemetry Grid (Never Exposes Secrets) -->
              <div class="mrp-env-grid mb-4">
                <div class="mrp-env-cell">
                  <div class="mrp-env-label">
                    <v-icon size="13" color="#1565C0">mdi-server-network</v-icon>
                    <span>{{ $t('mail_host_port') }}</span>
                  </div>
                  <div class="mrp-env-value text-truncate">
                    {{ smtpHostPortLabel }}
                  </div>
                </div>

                <div class="mrp-env-cell">
                  <div class="mrp-env-label">
                    <v-icon size="13" color="#1565C0">mdi-shield-key-outline</v-icon>
                    <span>{{ $t('mail_encryption') }}</span>
                  </div>
                  <div class="mrp-env-value text-uppercase">
                    {{ smtpSchemeLabel }}
                  </div>
                </div>

                <div class="mrp-env-cell">
                  <div class="mrp-env-label">
                    <v-icon size="13" color="#1565C0">mdi-account-key-outline</v-icon>
                    <span>{{ $t('mail_username') }}</span>
                  </div>
                  <div class="mrp-env-value text-truncate">
                    {{ mailSetting.username || $t('mail_missing_badge') }}
                  </div>
                </div>

                <div class="mrp-env-cell">
                  <div class="mrp-env-label">
                    <v-icon size="13" color="#AD1457">mdi-email-fast-outline</v-icon>
                    <span>{{ $t('mail_from_address') }}</span>
                  </div>
                  <div class="mrp-env-value text-truncate">
                    {{ smtpFromLabel }}
                  </div>
                </div>
              </div>

              <!-- Missing Server Requirements Notice -->
              <v-alert
                v-if="!isSmtpConfigured"
                type="warning"
                variant="tonal"
                rounded="lg"
                density="compact"
                icon="mdi-alert-circle-outline"
                class="mb-4"
              >
                <div class="text-caption font-weight-medium">
                  {{ $t('mail_setup_incomplete') }}
                  <span v-if="missingRequirementsText" class="font-weight-bold ml-1">
                    ({{ missingRequirementsText }})
                  </span>
                </div>
              </v-alert>

              <!-- Action Row: Preview Template + Test SMTP Network (465/587) + Refresh -->
              <div class="d-flex align-center flex-wrap ga-2 mb-4">
                <v-btn
                  type="button"
                  color="#1565C0"
                  variant="tonal"
                  rounded="lg"
                  size="small"
                  class="text-none font-weight-bold mrp-pressable"
                  prepend-icon="mdi-email-search-outline"
                  @click="openPreviewDialog"
                >
                  {{ $t('preview_email_template') }}
                </v-btn>

                <v-btn
                  type="button"
                  color="#1565C0"
                  variant="outlined"
                  rounded="lg"
                  size="small"
                  class="text-none font-weight-bold mrp-pressable"
                  prepend-icon="mdi-lan-check"
                  :loading="diagnosingNetwork"
                  @click="runNetworkDiagnostics"
                >
                  {{ $t('test_smtp_network_btn') }}
                </v-btn>

                <v-btn
                  type="button"
                  color="#AD1457"
                  variant="text"
                  rounded="lg"
                  size="small"
                  class="text-none font-weight-bold ml-auto"
                  prepend-icon="mdi-refresh"
                  :loading="loading"
                  @click="fetchMailSettings(true)"
                >
                  {{ $t('refresh') }}
                </v-btn>
              </div>

              <!-- SMTP-Only Network Diagnostics Results (465/587) -->
              <v-expand-transition>
                <div v-if="diagnosingNetwork || diagnoseResult" class="mrp-diag-box rounded-xl pa-3 mb-4">
                  <div class="d-flex align-center justify-space-between ga-2 mb-2">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="16" color="#1565C0">mdi-lan-connect</v-icon>
                      <span class="text-caption font-weight-bold text-high-emphasis">
                        {{ $t('smtp_network_diag_title') }}
                      </span>
                    </div>
                    <v-btn
                      v-if="!diagnosingNetwork"
                      icon
                      size="22"
                      variant="text"
                      @click="diagnoseResult = null"
                    >
                      <v-icon size="14">mdi-close</v-icon>
                    </v-btn>
                  </div>

                  <div v-if="diagnosingNetwork" class="py-2">
                    <v-progress-linear indeterminate color="#1565C0" height="3" rounded class="mb-2" />
                    <div class="text-caption text-medium-emphasis">{{ $t('smtp_network_diag_running') }}</div>
                  </div>

                  <template v-else-if="diagnoseResult">
                    <div class="d-flex flex-wrap ga-2 mb-2">
                      <v-tooltip
                        v-for="chk in smtpDiagnosticChecks"
                        :key="chk.key || chk.label"
                        :text="chk.detail || chk.label"
                        location="top"
                        max-width="340"
                      >
                        <template #activator="{ props: tipProps }">
                          <v-chip
                            v-bind="tipProps"
                            size="small"
                            :color="chk.ok ? 'success' : 'error'"
                            variant="tonal"
                            class="font-weight-medium"
                            :prepend-icon="chk.ok ? 'mdi-check-circle-outline' : 'mdi-close-circle-outline'"
                          >
                            <span>{{ chk.label }}</span>
                            <span class="mx-1" style="opacity: 0.55;">·</span>
                            <strong>{{ chk.ok ? $t('mail_port_open') : $t('mail_port_blocked') }}</strong>
                            <span v-if="typeof chk.latency_ms === 'number'" class="ml-1 text-caption" style="opacity: 0.78;">
                              ({{ chk.latency_ms }}ms)
                            </span>
                          </v-chip>
                        </template>
                      </v-tooltip>
                    </div>

                    <div v-if="diagnoseResult.summary" class="text-caption text-medium-emphasis" style="line-height: 1.45;">
                      {{ diagnoseResult.summary }}
                    </div>

                    <v-alert
                      v-if="diagnoseResult.smtp_reachable === false"
                      color="warning"
                      variant="tonal"
                      rounded="lg"
                      density="compact"
                      icon="mdi-shield-alert-outline"
                      class="mt-2"
                    >
                      <div class="text-caption" style="line-height: 1.45;">
                        {{ $t('smtp_env_blocked_hint') }}
                      </div>
                    </v-alert>
                  </template>
                </div>
              </v-expand-transition>

              <!-- Send Test Email Strip -->
              <div class="mrp-test-box rounded-xl pa-3 mt-auto">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="16" color="#1565C0">mdi-email-check-outline</v-icon>
                    <span class="text-caption font-weight-bold text-high-emphasis">{{ $t('send_test_email') }}</span>
                  </div>
                  <div class="d-flex align-center ga-2 text-caption text-medium-emphasis">
                    <span>{{ $t('last_tested') }}:</span>
                    <strong class="text-high-emphasis">
                      {{ mailSetting.last_tested_at ? formatDateTime(mailSetting.last_tested_at) : $t('never_sent') }}
                    </strong>
                    <v-chip
                      v-if="mailSetting.last_test_status"
                      size="x-small"
                      :color="mailSetting.last_test_status === 'success' ? 'success' : 'error'"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ mailSetting.last_test_status === 'success' ? $t('recovery_status_sent') : $t('recovery_status_failed') }}
                    </v-chip>
                  </div>
                </div>

                <!-- Quick-Fill Recipients -->
                <div class="d-flex align-center flex-wrap ga-2 mb-2">
                  <span class="text-caption text-medium-emphasis">{{ $t('quick_fill_label') }}:</span>
                  <v-chip
                    size="x-small"
                    color="#1565C0"
                    :variant="testRecipient === 'bachirakf@gmail.com' ? 'flat' : 'tonal'"
                    class="cursor-pointer font-weight-medium"
                    prepend-icon="mdi-flash-outline"
                    @click="testRecipient = 'bachirakf@gmail.com'"
                  >
                    bachirakf@gmail.com
                  </v-chip>
                  <v-chip
                    v-if="auth.user?.email && auth.user.email !== 'bachirakf@gmail.com'"
                    size="x-small"
                    color="#AD1457"
                    :variant="testRecipient === auth.user.email ? 'flat' : 'tonal'"
                    class="cursor-pointer font-weight-medium"
                    prepend-icon="mdi-account-outline"
                    @click="testRecipient = auth.user.email"
                  >
                    {{ auth.user.email }}
                  </v-chip>
                </div>

                <div class="d-flex align-center flex-wrap flex-md-nowrap ga-2">
                  <v-text-field
                    v-model="testRecipient"
                    :label="$t('test_email_recipient')"
                    placeholder="bachirakf@gmail.com"
                    type="email"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#AD1457"
                    prepend-inner-icon="mdi-email-fast-outline"
                    hide-details
                    class="flex-grow-1"
                    style="min-width: 210px;"
                  ></v-text-field>

                  <v-select
                    v-model="testLocale"
                    :items="localeOptions"
                    item-title="short"
                    item-value="value"
                    :label="$t('email_language')"
                    variant="outlined"
                    density="compact"
                    rounded="lg"
                    color="#AD1457"
                    prepend-inner-icon="mdi-translate"
                    hide-details
                    style="min-width: 112px; max-width: 125px;"
                  ></v-select>

                  <v-btn
                    type="button"
                    color="#1565C0"
                    variant="flat"
                    rounded="lg"
                    height="40"
                    class="text-none font-weight-bold text-white flex-shrink-0 mrp-pressable"
                    prepend-icon="mdi-send-check-outline"
                    :loading="testingMail"
                    :disabled="!testRecipient || !testRecipient.trim()"
                    @click="sendTestEmail"
                  >
                    {{ $t('send_test_email') }}
                  </v-btn>
                </div>

                <!-- Inline Actionable Diagnostic Alert -->
                <v-expand-transition>
                  <div v-if="activeDiagnostic" class="mt-3">
                    <v-alert
                      :color="activeDiagnostic.success ? 'success' : 'error'"
                      variant="tonal"
                      rounded="lg"
                      density="compact"
                      :icon="activeDiagnostic.success ? 'mdi-check-circle-outline' : 'mdi-alert-circle-outline'"
                      closable
                      @click:close="dismissTestDiagnostic"
                    >
                      <div class="text-caption font-weight-bold">
                        {{ activeDiagnostic.success ? $t('test_email_sent_success') : $t('test_email_failed') }}
                      </div>
                      <div v-if="activeDiagnostic.message" class="text-caption mt-1" style="word-break: break-word;">
                        {{ activeDiagnostic.message }}
                      </div>
                      <div
                        v-if="activeDiagnostic.gmailHint"
                        class="text-caption mt-2 pa-2 rounded-lg"
                        style="background: rgba(21, 101, 192, 0.1); border: 1px solid rgba(21, 101, 192, 0.25);"
                      >
                        <v-icon size="14" color="#1565C0" class="mr-1">mdi-google</v-icon>
                        <strong>{{ $t('gmail_smtp_hint_title') }}:</strong>
                        {{ activeDiagnostic.gmailHint }}
                      </div>
                      <div
                        v-if="activeDiagnostic.smtpPortBlocked"
                        class="text-caption mt-2 pa-2 rounded-lg mrp-blocked-callout"
                      >
                        <v-icon size="14" color="warning" class="mr-1">mdi-shield-alert-outline</v-icon>
                        {{ $t('smtp_env_blocked_hint') }}
                      </div>
                    </v-alert>
                  </div>
                </v-expand-transition>
              </div>
            </v-card-text>
          </v-card>
        </v-col>

        <!-- RIGHT CARD: EDITABLE RECOVERY POLICY CONTROLS -->
        <v-col cols="12" lg="5">
          <v-card class="mrp-panel-card rounded-xl border h-100 d-flex flex-column" elevation="0">
            <div class="mrp-accent-strip mrp-accent-urm"></div>
            <v-card-text class="pa-5 flex-grow-1 d-flex flex-column">
              <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-4">
                <div class="d-flex align-center ga-3">
                  <div class="mrp-icon-badge" style="background: rgba(173, 20, 87, 0.12); color: #AD1457;">
                    <v-icon size="22">mdi-shield-edit-outline</v-icon>
                  </div>
                  <div>
                    <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                      {{ $t('recovery_policy_title') }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ $t('recovery_policy_desc') }}
                    </div>
                  </div>
                </div>

                <v-chip
                  size="x-small"
                  :color="policyForm.is_active ? 'success' : 'grey'"
                  variant="tonal"
                  class="font-weight-bold"
                  :prepend-icon="policyForm.is_active ? 'mdi-check-circle-outline' : 'mdi-pause-circle-outline'"
                >
                  {{ policyForm.is_active ? $t('active') : $t('inactive') }}
                </v-chip>
              </div>

              <v-form @submit.prevent="saveMailSettings" class="flex-grow-1 d-flex flex-column">
                <v-row dense>
                  <v-col cols="12" sm="6">
                    <v-text-field
                      v-model.number="policyForm.default_daily_limit"
                      :label="$t('default_daily_limit_label')"
                      type="number"
                      min="1"
                      max="500"
                      :suffix="$t('per_day_unit')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#AD1457"
                      prepend-inner-icon="mdi-speedometer"
                      hide-details="auto"
                      class="mb-3"
                    ></v-text-field>
                  </v-col>

                  <v-col cols="12" sm="6">
                    <v-text-field
                      v-model.number="policyForm.reset_expire_minutes"
                      :label="$t('mail_reset_expire_minutes')"
                      type="number"
                      min="5"
                      max="1440"
                      :suffix="$t('ai_unit_minutes_short')"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#AD1457"
                      prepend-inner-icon="mdi-timer-sand"
                      hide-details="auto"
                      class="mb-3"
                    ></v-text-field>
                  </v-col>
                </v-row>

                <div class="mrp-policy-switches rounded-xl pa-3 mb-4 d-flex flex-column ga-2">
                  <div>
                    <v-switch
                      v-model="policyForm.is_active"
                      :label="$t('mail_active_toggle')"
                      color="#AD1457"
                      density="compact"
                      inset
                      hide-details
                    ></v-switch>
                  </div>

                  <v-divider></v-divider>

                  <div>
                    <v-switch
                      v-model="policyForm.apply_default_to_all_users"
                      :label="$t('apply_default_to_all_users')"
                      color="#AD1457"
                      density="compact"
                      inset
                      hide-details
                    ></v-switch>
                    <div class="text-caption text-medium-emphasis ml-1" style="font-size: 11px !important;">
                      {{ $t('apply_default_to_all_users_hint') }}
                    </div>
                  </div>
                </div>

                <!-- Gmail App Password Quick Reference -->
                <v-alert
                  variant="tonal"
                  color="#1565C0"
                  rounded="lg"
                  density="compact"
                  icon="mdi-google"
                  class="mb-4"
                >
                  <div class="text-caption font-weight-bold mb-1">{{ $t('gmail_smtp_hint_title') }}</div>
                  <div class="text-caption" style="line-height: 1.45;">{{ $t('gmail_smtp_hint_body') }}</div>
                </v-alert>

                <div class="d-flex align-center justify-end ga-2 mt-auto">
                  <v-btn
                    type="submit"
                    color="#AD1457"
                    variant="flat"
                    rounded="lg"
                    block
                    height="40"
                    class="text-none font-weight-bold text-white mrp-primary-btn mrp-pressable"
                    prepend-icon="mdi-content-save-check-outline"
                    :loading="savingMail"
                    :disabled="!policyFormValid"
                  >
                    {{ $t('save_recovery_policy') }}
                  </v-btn>
                </div>
              </v-form>
            </v-card-text>
          </v-card>
        </v-col>
      </v-row>

      <!-- ==================== TABLE 1: USERS RECOVERY ACCESS & DAILY QUOTA ==================== -->
      <v-card class="mrp-panel-card rounded-xl border mt-4" elevation="0">
        <div class="mrp-accent-strip mrp-accent-urm"></div>
        <v-card-text class="pa-5">
          <!-- Toolbar -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
            <div class="d-flex align-center ga-3">
              <div class="mrp-icon-badge" style="background: rgba(173, 20, 87, 0.12); color: #AD1457;">
                <v-icon size="20">mdi-account-key-outline</v-icon>
              </div>
              <div>
                <div class="d-flex align-center ga-2">
                  <span class="text-subtitle-1 font-weight-bold text-high-emphasis">
                    {{ $t('recovery_users_table_title') }}
                  </span>
                  <v-chip size="x-small" color="#AD1457" variant="tonal" class="font-weight-bold">
                    {{ filteredUsers.length }} / {{ enrichedUsers.length }}
                  </v-chip>
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ $t('recovery_users_table_desc') }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <!-- AddCharge-style Search -->
              <v-text-field
                v-model="userSearch"
                :placeholder="$t('search_users')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#AD1457"
                prepend-inner-icon="mdi-magnify"
                clearable
                hide-details
                style="min-width: 220px; max-width: 280px;"
              ></v-text-field>

              <!-- Clear Header Filters Button -->
              <v-btn
                v-if="hasUserHeaderFilters"
                type="button"
                variant="tonal"
                color="warning"
                rounded="lg"
                size="small"
                class="text-none font-weight-bold"
                prepend-icon="mdi-filter-off"
                @click="clearUserHeaderFilters"
              >
                {{ $t('clear_header_filters') }}
                <v-badge
                  :content="activeUserHeaderFilterCount"
                  color="warning"
                  inline
                  class="ml-1"
                ></v-badge>
              </v-btn>

              <!-- Email Language Pills -->
              <div class="d-flex align-center ga-1">
                <span class="text-caption text-medium-emphasis mr-1 d-none d-md-inline">{{ $t('email_language') }}:</span>
                <div class="mrp-lang-pills">
                  <button
                    v-for="lang in localeOptions"
                    :key="'usr-lang-' + lang.value"
                    type="button"
                    class="mrp-lang-pill"
                    :class="{ 'is-active': selectedLocale === lang.value }"
                    @click="selectedLocale = lang.value"
                  >
                    {{ lang.short }}
                  </button>
                </div>
              </div>
            </div>
          </div>

          <v-data-table
            :headers="userTableHeaders"
            :items="filteredUsers"
            :loading="loading ? '#AD1457' : false"
            :items-per-page="10"
            density="comfortable"
            class="rounded-xl border mrp-table param-table"
            hover
          >
            <!-- Custom Headers with <TableColumnFilter> -->
            <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
              <tr>
                <th
                  v-for="col in columns"
                  :key="col.key"
                  class="mrp-th"
                  :class="col.align === 'end' ? 'text-right' : (col.align === 'center' ? 'text-center' : 'text-left')"
                  :style="col.width ? { width: col.width, minWidth: col.width } : {}"
                >
                  <div
                    class="d-inline-flex align-center ga-1"
                    :class="col.align === 'center' ? 'justify-center' : (col.align === 'end' ? 'justify-end' : 'justify-start')"
                  >
                    <span
                      class="mrp-th-title"
                      :class="{ 'cursor-pointer': col.sortable !== false }"
                      @click="col.sortable !== false ? toggleSort(col) : null"
                    >
                      {{ col.title }}
                    </span>
                    <v-icon v-if="isSorted(col)" size="13" color="#AD1457">{{ getSortIcon(col) }}</v-icon>
                    <TableColumnFilter
                      v-if="col.key !== 'actions'"
                      v-model="userHeaderFilters[col.key]"
                      :options="getUserFilterOptions(col.key)"
                      :title="col.title"
                      color="#AD1457"
                    />
                  </div>
                </th>
              </tr>
            </template>

            <!-- Zero-CLS Skeleton Rows -->
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'mrp-usr-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="(col, cIdx) in userTableHeaders"
                  :key="'mrp-usr-c-' + col.key + '-' + r"
                  :class="col.align === 'end' ? 'text-right' : (col.align === 'start' ? 'text-left' : 'text-center')"
                >
                  <div v-if="col.key === 'name'" class="d-flex align-center ga-2 py-1">
                    <v-skeleton-loader type="avatar" width="30" height="30" class="app-skel-cell flex-shrink-0" />
                    <v-skeleton-loader type="text" :width="getTextSkeletonWidth(r, cIdx)" class="app-skel-cell flex-grow-1" style="max-width: 130px;" />
                  </div>
                  <div v-else-if="col.key === 'actions'" class="d-inline-flex align-center justify-end ga-2">
                    <v-skeleton-loader type="button" width="28" height="28" class="app-skel-cell flex-shrink-0" />
                    <v-skeleton-loader type="button" width="132" height="28" class="app-skel-cell flex-shrink-0" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="isUserChipCol(col.key)"
                    type="chip"
                    :width="getUserChipWidth(col.key)"
                    height="22"
                    :class="['app-skel-cell', col.align === 'start' ? '' : 'mx-auto']"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="getTextSkeletonWidth(r, cIdx)"
                    :class="['app-skel-cell', col.align === 'start' ? '' : 'mx-auto']"
                  />
                </td>
              </tr>
            </template>

            <!-- User Name -->
            <template #[`item.name`]="{ item }">
              <div class="d-flex align-center ga-2 py-1">
                <v-avatar
                  size="30"
                  :color="item.role?.is_super_admin ? 'rgba(173, 20, 87, 0.14)' : 'rgba(21, 101, 192, 0.12)'"
                >
                  <span
                    class="text-caption font-weight-bold"
                    :style="{ color: item.role?.is_super_admin ? '#AD1457' : '#1565C0' }"
                  >
                    {{ (item.name || 'U').charAt(0).toUpperCase() }}
                  </span>
                </v-avatar>
                <span class="font-weight-bold text-body-2">{{ item.name }}</span>
              </div>
            </template>

            <!-- Email -->
            <template #[`item.email`]="{ item }">
              <span class="text-caption text-medium-emphasis">{{ item.email }}</span>
            </template>

            <!-- Role -->
            <template #[`item.role`]="{ item }">
              <v-chip
                size="x-small"
                :color="item.role?.is_super_admin ? '#AD1457' : '#1565C0'"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon v-if="item.role?.is_super_admin" start size="11">mdi-crown</v-icon>
                {{ item.role?.name || '-' }}
              </v-chip>
            </template>

            <!-- Account Active -->
            <template #[`item.is_active`]="{ item }">
              <v-chip
                size="x-small"
                :color="item.is_active ? 'success' : 'error'"
                variant="tonal"
                class="font-weight-bold"
                :prepend-icon="item.is_active ? 'mdi-check-circle' : 'mdi-close-circle'"
              >
                {{ item.is_active ? $t('active') : $t('disabled') }}
              </v-chip>
            </template>

            <!-- Recovery Access / Spam Control -->
            <template #[`item.can_recover_password`]="{ item }">
              <div class="d-inline-flex align-center justify-center ga-2">
                <v-switch
                  :model-value="item._canRecover"
                  color="#AD1457"
                  density="compact"
                  inset
                  hide-details
                  :loading="togglingRecoveryUserId === item.id"
                  :disabled="togglingRecoveryUserId === item.id"
                  @update:model-value="toggleUserRecovery(item, $event)"
                ></v-switch>
                <v-chip
                  size="x-small"
                  :color="item._canRecover ? 'success' : 'error'"
                  variant="tonal"
                  class="font-weight-bold"
                  :prepend-icon="item._canRecover ? 'mdi-shield-check-outline' : 'mdi-shield-off-outline'"
                >
                  {{ item._canRecover ? $t('recovery_access_enabled') : $t('recovery_access_blocked_spam') }}
                </v-chip>
              </div>
            </template>

            <!-- Daily Quota (sent_today / daily_recovery_limit + Popover Inline Edit) -->
            <template #[`item.daily_limit_status`]="{ item }">
              <div class="d-inline-flex align-center justify-center ga-2">
                <div class="mrp-quota-wrap">
                  <v-chip
                    size="x-small"
                    :color="item._quotaColor"
                    variant="tonal"
                    class="font-weight-bold fnm-currency-num"
                  >
                    {{ item._sentToday }} / {{ item._dailyLimit }}
                  </v-chip>
                  <v-progress-linear
                    :model-value="item._quotaPct"
                    :color="item._quotaColor"
                    height="3"
                    rounded
                    class="mt-1"
                    style="width: 72px;"
                  ></v-progress-linear>
                </div>

                <!-- Popover Edit Limit -->
                <v-menu
                  :model-value="limitMenuOpenId === item.id"
                  :close-on-content-click="false"
                  location="bottom end"
                  @update:model-value="val => { if (!val && limitMenuOpenId === item.id) limitMenuOpenId = null; }"
                >
                  <template #activator="{ props: menuProps }">
                    <v-tooltip :text="$t('edit_daily_limit')" location="top">
                      <template #activator="{ props: tipProps }">
                        <v-btn
                          v-bind="{ ...menuProps, ...tipProps }"
                          icon
                          size="24"
                          variant="tonal"
                          color="#AD1457"
                          @click="openLimitEditor(item)"
                        >
                          <v-icon size="13">mdi-pencil-outline</v-icon>
                        </v-btn>
                      </template>
                    </v-tooltip>
                  </template>

                  <v-card class="rounded-xl pa-3" min-width="240" elevation="10">
                    <div class="text-caption font-weight-bold mb-2 d-flex align-center ga-1">
                      <v-icon size="15" color="#AD1457">mdi-speedometer</v-icon>
                      <span>{{ $t('edit_daily_limit') }} — {{ item.name }}</span>
                    </div>
                    <v-text-field
                      v-model.number="limitEditValue"
                      :label="$t('daily_recovery_limit')"
                      type="number"
                      min="1"
                      max="500"
                      variant="outlined"
                      density="compact"
                      rounded="lg"
                      color="#AD1457"
                      hide-details
                      class="mb-2"
                      @keyup.enter="saveUserRecoveryLimit(item)"
                    ></v-text-field>
                    <div class="d-flex justify-end ga-1">
                      <v-btn
                        size="x-small"
                        variant="text"
                        rounded="lg"
                        class="text-none"
                        @click="limitMenuOpenId = null"
                      >
                        {{ $t('cancel') }}
                      </v-btn>
                      <v-btn
                        size="x-small"
                        color="#AD1457"
                        variant="flat"
                        rounded="lg"
                        class="text-none font-weight-bold text-white"
                        :loading="savingLimitUserId === item.id"
                        :disabled="!isValidLimitValue(limitEditValue)"
                        @click="saveUserRecoveryLimit(item)"
                      >
                        {{ $t('save') }}
                      </v-btn>
                    </div>
                  </v-card>
                </v-menu>
              </div>
            </template>

            <!-- Last Recovery Status -->
            <template #[`item.last_status`]="{ item }">
              <div class="d-inline-flex flex-column align-center">
                <div class="d-inline-flex align-center ga-1">
                  <v-chip
                    size="x-small"
                    :color="statusChipMeta(item._lastStatus).color"
                    variant="tonal"
                    class="font-weight-bold"
                    :prepend-icon="statusChipMeta(item._lastStatus).icon"
                  >
                    {{ statusChipMeta(item._lastStatus).label }}
                  </v-chip>
                  <v-tooltip v-if="item._lastError" :text="item._lastError" location="top" max-width="320">
                    <template #activator="{ props: tipProps }">
                      <v-icon v-bind="tipProps" size="14" color="error">mdi-information-outline</v-icon>
                    </template>
                  </v-tooltip>
                </div>
                <span v-if="item._lastTimestamp" class="text-caption text-medium-emphasis" style="font-size: 10.5px !important;">
                  {{ formatDateTime(item._lastTimestamp) }}
                </span>
              </div>
            </template>

            <!-- Actions: Copy Recovery Link Icon + Send Recovery Email -->
            <template #[`item.actions`]="{ item }">
              <div class="d-inline-flex align-center justify-end ga-2">
                <v-tooltip
                  :text="manualLinkDisabledReason(item) || $t('generate_and_copy_reset_link')"
                  location="top"
                  max-width="300"
                >
                  <template #activator="{ props: tipProps }">
                    <span v-bind="tipProps" class="d-inline-block">
                      <v-btn
                        icon
                        size="small"
                        variant="tonal"
                        :color="copiedLinkUserId === item.id ? 'success' : '#AD1457'"
                        rounded="lg"
                        class="mrp-pressable"
                        :disabled="Boolean(manualLinkDisabledReason(item))"
                        :loading="generatingLinkUserId === item.id"
                        :aria-label="$t('generate_and_copy_reset_link')"
                        @click="generateAndCopyResetLink(item)"
                      >
                        <v-icon size="18">
                          {{ copiedLinkUserId === item.id ? 'mdi-check' : 'mdi-link-variant-plus' }}
                        </v-icon>
                      </v-btn>
                    </span>
                  </template>
                </v-tooltip>

                <v-tooltip
                  :text="sendDisabledReason(item) || $t('send_recovery_email')"
                  location="top"
                  max-width="300"
                >
                  <template #activator="{ props: tipProps }">
                    <span v-bind="tipProps" class="d-inline-block">
                      <v-btn
                        size="small"
                        variant="tonal"
                        color="#1565C0"
                        rounded="lg"
                        class="text-none font-weight-bold mrp-pressable"
                        prepend-icon="mdi-email-fast-outline"
                        :disabled="Boolean(sendDisabledReason(item))"
                        :loading="dispatchingUserId === item.id"
                        @click="openConfirmDialog(item)"
                      >
                        {{ item._hasHistory ? $t('resend_recovery_email') : $t('send_recovery_email') }}
                      </v-btn>
                    </span>
                  </template>
                </v-tooltip>
              </div>
            </template>

            <template #no-data>
              <TableEmptyState
                icon="mdi-account-search-outline"
                color="#AD1457"
                :title="$t('no_data')"
                :has-filters="hasAnyUserFilter"
                :clear-filters-label="$t('clear_filters')"
                @clear-filters="clearAllUserFilters"
              />
            </template>
          </v-data-table>
        </v-card-text>
      </v-card>

      <!-- ==================== TABLE 2: RECOVERY DISPATCH HISTORY ==================== -->
      <v-card class="mrp-panel-card rounded-xl border mt-4" elevation="0">
        <div class="mrp-accent-strip mrp-accent-mail"></div>
        <v-card-text class="pa-5">
          <!-- Header & Toolbar -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
            <div class="d-flex align-center ga-3">
              <div class="mrp-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
                <v-icon size="20">mdi-history</v-icon>
              </div>
              <div class="d-flex align-center ga-2">
                <span class="text-subtitle-1 font-weight-bold text-high-emphasis">
                  {{ $t('recovery_audit_log_title') }}
                </span>
                <v-chip size="x-small" color="#1565C0" variant="tonal" class="font-weight-bold">
                  {{ filteredLogs.length }} / {{ normalizedLogs.length }}
                </v-chip>
              </div>
            </div>

            <!-- Quick Status Pills -->
            <div class="d-flex align-center flex-wrap ga-2">
              <v-chip
                :variant="logStatusFilter === 'all' ? 'flat' : 'outlined'"
                color="#AD1457"
                size="small"
                class="cursor-pointer font-weight-medium"
                @click="logStatusFilter = 'all'"
              >
                {{ $t('all') }}
              </v-chip>
              <v-chip
                :variant="logStatusFilter === 'sent' ? 'flat' : 'outlined'"
                color="#1565C0"
                size="small"
                class="cursor-pointer font-weight-medium"
                @click="logStatusFilter = logStatusFilter === 'sent' ? 'all' : 'sent'"
              >
                <v-icon start size="13">mdi-email-check-outline</v-icon>
                {{ $t('recovery_status_sent') }}
              </v-chip>
              <v-chip
                :variant="logStatusFilter === 'used' ? 'flat' : 'outlined'"
                color="success"
                size="small"
                class="cursor-pointer font-weight-medium"
                @click="logStatusFilter = logStatusFilter === 'used' ? 'all' : 'used'"
              >
                <v-icon start size="13">mdi-check-decagram</v-icon>
                {{ $t('recovery_status_used') }}
              </v-chip>
              <v-chip
                :variant="logStatusFilter === 'failed' ? 'flat' : 'outlined'"
                color="error"
                size="small"
                class="cursor-pointer font-weight-medium"
                @click="logStatusFilter = logStatusFilter === 'failed' ? 'all' : 'failed'"
              >
                <v-icon start size="13">mdi-email-alert-outline</v-icon>
                {{ $t('recovery_status_failed') }}
              </v-chip>
              <v-chip
                :variant="logStatusFilter === 'blocked' ? 'flat' : 'outlined'"
                color="warning"
                size="small"
                class="cursor-pointer font-weight-medium"
                @click="logStatusFilter = logStatusFilter === 'blocked' ? 'all' : 'blocked'"
              >
                <v-icon start size="13">mdi-shield-off-outline</v-icon>
                {{ $t('recovery_status_blocked') }}
              </v-chip>
            </div>
          </div>

          <!-- Search + Clear Header Filters + XLSX Export Toolbar -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center flex-wrap ga-2 flex-grow-1">
              <v-text-field
                v-model="logSearch"
                :placeholder="$t('recovery_logs_search_placeholder')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#1565C0"
                prepend-inner-icon="mdi-magnify"
                clearable
                hide-details
                style="min-width: 240px; max-width: 380px;"
              ></v-text-field>

              <v-btn
                v-if="hasLogHeaderFilters"
                type="button"
                variant="tonal"
                color="warning"
                rounded="lg"
                size="small"
                class="text-none font-weight-bold"
                prepend-icon="mdi-filter-off"
                @click="clearLogHeaderFilters"
              >
                {{ $t('clear_header_filters') }}
                <v-badge
                  :content="activeLogHeaderFilterCount"
                  color="warning"
                  inline
                  class="ml-1"
                ></v-badge>
              </v-btn>
            </div>

            <v-btn
              type="button"
              color="#059669"
              variant="tonal"
              rounded="lg"
              size="small"
              class="text-none font-weight-bold"
              prepend-icon="mdi-microsoft-excel"
              :disabled="filteredLogs.length === 0"
              @click="exportLogsXlsx"
            >
              {{ $t('export_xlsx') }}
            </v-btn>
          </div>

          <v-data-table
            :headers="logHeaders"
            :items="filteredLogs"
            :loading="loading ? '#1565C0' : false"
            :items-per-page="10"
            density="compact"
            class="rounded-xl border mrp-table param-table"
            hover
          >
            <!-- Custom Headers with <TableColumnFilter> on all 7 columns -->
            <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
              <tr>
                <th
                  v-for="col in columns"
                  :key="col.key"
                  class="mrp-th"
                  :class="col.align === 'end' ? 'text-right' : (col.align === 'center' ? 'text-center' : 'text-left')"
                  :style="col.width ? { width: col.width, minWidth: col.width } : {}"
                >
                  <div
                    class="d-inline-flex align-center ga-1"
                    :class="col.align === 'center' ? 'justify-center' : (col.align === 'end' ? 'justify-end' : 'justify-start')"
                  >
                    <span
                      class="mrp-th-title"
                      :class="{ 'cursor-pointer': col.sortable !== false }"
                      @click="col.sortable !== false ? toggleSort(col) : null"
                    >
                      {{ col.title }}
                    </span>
                    <v-icon v-if="isSorted(col)" size="13" color="#1565C0">{{ getSortIcon(col) }}</v-icon>
                    <TableColumnFilter
                      v-model="logHeaderFilters[col.key]"
                      :options="getLogFilterOptions(col.key)"
                      :title="col.title"
                      color="#1565C0"
                    />
                  </div>
                </th>
              </tr>
            </template>

            <!-- Zero-CLS Skeleton Rows -->
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'mrp-log-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="(col, cIdx) in logHeaders"
                  :key="'mrp-log-c-' + col.key + '-' + r"
                  :class="col.align === 'end' ? 'text-right' : (col.align === 'start' ? 'text-left' : 'text-center')"
                >
                  <v-skeleton-loader
                    v-if="isLogChipCol(col.key)"
                    type="chip"
                    :width="getLogChipWidth(col.key)"
                    height="22"
                    :class="['app-skel-cell', col.align === 'end' ? 'ml-auto' : (col.align === 'start' ? '' : 'mx-auto')]"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="getTextSkeletonWidth(r, cIdx)"
                    :class="['app-skel-cell', col.align === 'end' ? 'ml-auto' : (col.align === 'start' ? '' : 'mx-auto')]"
                  />
                </td>
              </tr>
            </template>

            <template #[`item.user_name`]="{ item }">
              <span class="text-body-2 font-weight-bold text-high-emphasis">{{ item.user_name }}</span>
            </template>

            <template #[`item.email`]="{ item }">
              <span class="text-caption text-medium-emphasis">{{ item.email }}</span>
            </template>

            <template #[`item.initiator_name`]="{ item }">
              <span class="text-body-2">{{ item.initiator_name }}</span>
            </template>

            <template #[`item.channel`]="{ item }">
              <v-chip
                size="x-small"
                :color="channelChipMeta(item.channel).color"
                variant="tonal"
                class="font-weight-bold"
                :prepend-icon="channelChipMeta(item.channel).icon"
              >
                {{ channelChipMeta(item.channel).label }}
              </v-chip>
            </template>

            <template #[`item.effective_status`]="{ item }">
              <div class="d-inline-flex align-center ga-1">
                <v-chip
                  size="x-small"
                  :color="statusChipMeta(item.effective_status).color"
                  variant="tonal"
                  class="font-weight-bold"
                  :prepend-icon="statusChipMeta(item.effective_status).icon"
                >
                  {{ statusChipMeta(item.effective_status).label }}
                </v-chip>
                <v-tooltip v-if="item.error_message" :text="item.error_message" location="top" max-width="340">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="22"
                      variant="text"
                      :color="item.effective_status === 'blocked' ? 'warning' : 'error'"
                      @click="openErrorDetail(item)"
                    >
                      <v-icon size="15">mdi-alert-circle-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>

            <template #[`item.locale`]="{ item }">
              <v-chip size="x-small" color="#1565C0" variant="outlined" class="font-weight-bold text-uppercase">
                {{ (item.locale || 'en').toUpperCase() }}
              </v-chip>
            </template>

            <template #[`item.created_date`]="{ item }">
              <span class="text-caption text-medium-emphasis">
                {{ item.created_at ? formatDateTime(item.created_at) : '-' }}
              </span>
            </template>

            <template #no-data>
              <TableEmptyState
                icon="mdi-email-outline"
                color="#1565C0"
                :title="$t('no_data')"
                :has-filters="hasAnyLogFilter"
                :clear-filters-label="$t('clear_filters')"
                @clear-filters="clearAllLogFilters"
              />
            </template>
          </v-data-table>
        </v-card-text>
      </v-card>
    </template>

    <!-- ==================== PREVIEW EMAIL TEMPLATE DIALOG ==================== -->
    <v-dialog v-model="previewDialog" max-width="780" scrollable>
      <v-card class="rounded-xl">
        <div class="mrp-dialog-header">
          <v-icon size="22" color="white" class="mr-2">mdi-email-search-outline</v-icon>
          <span>{{ $t('email_preview_title') }}</span>
          <v-spacer></v-spacer>
          <v-btn icon variant="text" color="white" size="small" @click="previewDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>

        <!-- Preview Language & Viewport Toolbar -->
        <div class="pa-3 px-5 border-b d-flex align-center justify-space-between flex-wrap ga-2">
          <div class="d-flex align-center ga-2 flex-wrap">
            <span class="text-caption font-weight-bold text-medium-emphasis">{{ $t('email_language') }}:</span>
            <div class="mrp-lang-pills">
              <button
                v-for="lang in localeOptions"
                :key="'prev-' + lang.value"
                type="button"
                class="mrp-lang-pill"
                :class="{ 'is-active': previewLocale === lang.value }"
                @click="fetchEmailPreview(lang.value)"
              >
                {{ lang.label }}
              </button>
            </div>
          </div>

          <div class="d-flex align-center ga-1">
            <v-tooltip :text="$t('preview_desktop')" location="top">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="x-small"
                  :variant="previewViewport === 'desktop' ? 'flat' : 'tonal'"
                  color="#1565C0"
                  @click="previewViewport = 'desktop'"
                >
                  <v-icon size="16">mdi-monitor</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
            <v-tooltip :text="$t('preview_mobile')" location="top">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="x-small"
                  :variant="previewViewport === 'mobile' ? 'flat' : 'tonal'"
                  color="#1565C0"
                  @click="previewViewport = 'mobile'"
                >
                  <v-icon size="16">mdi-cellphone</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </div>
        </div>

        <div v-if="previewSubject" class="px-5 py-2 border-b text-caption d-flex align-center ga-2 mrp-subject-bar">
          <v-icon size="15" color="#1565C0">mdi-email-outline</v-icon>
          <strong class="text-high-emphasis">{{ previewSubject }}</strong>
        </div>

        <v-card-text class="pa-4 mrp-preview-canvas">
          <div v-if="loadingPreview" class="pa-4">
            <v-skeleton-loader type="image" height="460" class="rounded-xl app-skel-transparent" />
          </div>
          <div v-else class="d-flex justify-center">
            <iframe
              :srcdoc="previewHtml"
              sandbox="allow-same-origin"
              class="mrp-preview-iframe"
              :class="{ 'mrp-preview-mobile': previewViewport === 'mobile' }"
              :title="$t('email_preview_title')"
            />
          </div>
        </v-card-text>

        <v-card-actions class="pa-4 pt-2">
          <v-spacer></v-spacer>
          <v-btn variant="tonal" color="#1565C0" rounded="lg" class="text-none font-weight-bold" @click="previewDialog = false">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ==================== CONFIRM SEND RECOVERY DIALOG ==================== -->
    <v-dialog v-model="confirmDialog" max-width="460">
      <v-card class="rounded-xl">
        <div class="mrp-dialog-header">
          <v-icon size="20" color="white" class="mr-2">mdi-email-fast-outline</v-icon>
          <span>{{ $t('confirm_send_recovery_title') }}</span>
          <v-spacer></v-spacer>
          <v-btn icon variant="text" color="white" size="small" @click="confirmDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>

        <v-card-text class="pa-5">
          <p class="text-body-2 mb-4">
            {{ $t('confirm_send_recovery_desc', { name: confirmUser?.name || '', email: confirmUser?.email || '' }) }}
          </p>

          <v-select
            v-model="confirmLocale"
            :items="localeOptions"
            item-title="label"
            item-value="value"
            :label="$t('email_language')"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#AD1457"
            prepend-inner-icon="mdi-translate"
            hide-details
          ></v-select>
        </v-card-text>

        <v-card-actions class="pa-5 pt-0">
          <v-spacer></v-spacer>
          <v-btn variant="text" rounded="lg" class="text-none" @click="confirmDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#1565C0"
            variant="flat"
            rounded="lg"
            class="text-none font-weight-bold text-white"
            prepend-icon="mdi-email-fast-outline"
            :loading="dispatchingUserId !== null"
            @click="confirmDispatchRecovery"
          >
            {{ confirmUser && confirmUser._hasHistory ? $t('resend_recovery_email') : $t('send_recovery_email') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ==================== MANUAL PASSWORD RECOVERY LINK DIALOG ==================== -->
    <ManualResetLinkDialog
      v-model="manualLinkDialog"
      :user="manualLinkState.user"
      :reset-url="manualLinkState.resetUrl"
      :whatsapp-text="manualLinkState.whatsappText"
      :expire-minutes="manualLinkState.expireMinutes"
      :auto-copied="manualLinkState.autoCopied"
    />

    <!-- ==================== LOG ERROR DETAIL DIALOG ==================== -->
    <v-dialog v-model="errorDetailDialog" max-width="520" :retain-focus="false">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 pb-2 d-flex align-center ga-2">
          <v-icon :color="errorDetailLog?.effective_status === 'blocked' ? 'warning' : 'error'">
            mdi-alert-circle-outline
          </v-icon>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('recovery_error_detail_title') }}</span>
          <v-spacer></v-spacer>
          <v-btn icon variant="text" size="small" @click="errorDetailDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>
        <v-card-text class="pa-4 pt-2">
          <div v-if="errorDetailLog" class="mb-3 text-caption text-medium-emphasis">
            <strong>{{ errorDetailLog.email }}</strong> · {{ formatDateTime(errorDetailLog.created_at) }}
          </div>
          <pre class="mrp-error-pre pa-3 rounded-lg">{{ errorDetailLog?.error_message || '-' }}</pre>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-btn
            size="small"
            variant="tonal"
            color="#1565C0"
            rounded="lg"
            class="text-none"
            :prepend-icon="copiedError ? 'mdi-check' : 'mdi-content-copy'"
            @click="copyErrorText"
          >
            {{ copiedError ? $t('copied') : $t('copy') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn variant="text" rounded="lg" class="text-none" @click="errorDetailDialog = false">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="snack.show"
      :timeout="7000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="360"
      max-width="440"
      @update:model-value="onSnackModelChange"
    >
      <v-progress-linear
        :model-value="snackProgress"
        :color="snack.type === 'error' ? 'error' : '#AD1457'"
        height="3"
        class="mb-2"
        rounded
      ></v-progress-linear>
      <div class="d-flex align-center justify-space-between ga-2 mb-2">
        <div class="d-flex align-center">
          <v-icon :color="snack.type === 'error' ? 'error' : '#1565C0'" class="mr-2">
            {{ snack.icon || 'mdi-check-circle' }}
          </v-icon>
          <span class="text-subtitle-2 font-weight-bold">{{ snack.title }}</span>
        </div>
        <v-chip v-if="snack.isRemote" size="x-small" color="#1565C0" variant="flat" class="font-weight-bold text-white">
          <v-icon start size="12">mdi-access-point</v-icon>
          {{ $t('realtime_update') }}
        </v-chip>
      </div>
      <v-divider class="mb-2"></v-divider>
      <div v-if="snack.details && snack.details.length" class="d-flex flex-column ga-1 text-body-2">
        <div
          v-for="(row, idx) in snack.details"
          :key="'mrp-snk-' + idx"
          class="d-flex align-center justify-space-between ga-2"
        >
          <span class="text-medium-emphasis d-flex align-center ga-1">
            <v-icon size="14" :color="row.color || '#AD1457'">{{ row.icon }}</v-icon>
            {{ row.label }}:
          </span>
          <strong class="text-truncate" style="max-width: 220px;">{{ row.value }}</strong>
        </div>
      </div>
      <div v-else-if="snack.message" class="text-body-2 text-medium-emphasis" style="word-break: break-word;">
        {{ snack.message }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="closeSnack"></v-btn>
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import axios from 'axios';
import * as XLSX from 'xlsx';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import mitt from '@/plugins/mitt';
import TableEmptyState from '@/components/common/TableEmptyState.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import ManualResetLinkDialog from './ManualResetLinkDialog.vue';
import { copyTextReliable, requestManualRecoveryLink } from '@/utils/recoveryLinkHelper';
import {
  extractWsPayload,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';

// Module-level session cache so switching tabs stays instantaneous while WebSocket keeps data live
const _panelCache = {
  userId: null,
  loaded: false,
  lastWsSeq: 0,
  mailSetting: null,
  logs: [],
  userRecoverySummary: {},
  support: null,
};

let _globalCacheListenerBound = false;

function defaultMailSetting() {
  return {
    mailer: 'smtp',
    transport: 'smtp',
    host: '',
    port: 465,
    scheme: 'smtps',
    encryption: 'smtps',
    username: '',
    has_password: false,
    from_address: '',
    from_name: '',
    app_base_url: '',
    configured: false,
    is_configured: false,
    missing_requirements: [],
    reset_expire_minutes: 60,
    default_daily_limit: 10,
    is_active: true,
    last_tested_at: null,
    last_test_status: null,
    last_test_error: null,
  };
}

function resolveEffectiveLogStatus(log) {
  if (!log) return 'never';
  if (log.effective_status) return log.effective_status;
  if (log.last_status) return log.last_status;
  if (log.used_at || log.last_used_at) return 'used';
  if (log.status === 'blocked') return 'blocked';
  if (log.status === 'used') return 'used';
  if (log.status === 'failed') return 'failed';
  if (log.status === 'sent') return 'sent';
  return 'never';
}

function isSameLocalDay(isoString) {
  if (!isoString) return false;
  const dt = new Date(isoString);
  if (Number.isNaN(dt.getTime())) return false;
  const now = new Date();
  return (
    dt.getFullYear() === now.getFullYear() &&
    dt.getMonth() === now.getMonth() &&
    dt.getDate() === now.getDate()
  );
}

function bindGlobalCacheSync() {
  if (_globalCacheListenerBound) return;
  _globalCacheListenerBound = true;
  mitt.on('model-changed', (d) => {
    if (!d || !_panelCache.loaded) return;
    const { model, recordData } = extractWsPayload(d);
    if (model === 'CompanySetting') {
      if (recordData && typeof recordData === 'object') {
        const nextMs = { ...(_panelCache.mailSetting || defaultMailSetting()) };
        if (recordData.reset_expire_minutes != null || recordData.recovery_reset_expire_minutes != null) {
          nextMs.reset_expire_minutes = Number(recordData.reset_expire_minutes ?? recordData.recovery_reset_expire_minutes) || 60;
        }
        if (recordData.default_daily_limit != null || recordData.recovery_default_daily_limit != null) {
          nextMs.default_daily_limit = Number(recordData.default_daily_limit ?? recordData.recovery_default_daily_limit) || 10;
        }
        if (recordData.is_active !== undefined || recordData.recovery_mail_active != null) {
          const rawAct = recordData.is_active !== undefined ? recordData.is_active : recordData.recovery_mail_active;
          nextMs.is_active = Boolean(rawAct === true || rawAct === 1 || rawAct === '1' || rawAct === 'true');
        }
        if (recordData.last_tested_at !== undefined || recordData.recovery_last_tested_at !== undefined) {
          nextMs.last_tested_at = recordData.last_tested_at ?? recordData.recovery_last_tested_at ?? null;
        }
        if (recordData.last_test_status !== undefined || recordData.recovery_last_test_status !== undefined) {
          nextMs.last_test_status = recordData.last_test_status ?? recordData.recovery_last_test_status ?? null;
        }
        if (recordData.last_test_error !== undefined || recordData.recovery_last_test_error !== undefined) {
          nextMs.last_test_error = recordData.last_test_error ?? recordData.recovery_last_test_error ?? null;
        }
        _panelCache.mailSetting = nextMs;
      }
      return;
    }
    if (model === 'PasswordResetLog') {
      if (recordData && typeof recordData === 'object') {
        const logId = Number(recordData.id || 0);
        const prevLogs = _panelCache.logs || [];
        const existingIdx = logId > 0 ? prevLogs.findIndex((item) => Number(item.id) === logId) : -1;
        const next = [...prevLogs];
        if (existingIdx !== -1) {
          next.splice(existingIdx, 1, { ...next[existingIdx], ...recordData });
        } else {
          next.unshift(recordData);
        }
        _panelCache.logs = next.slice(0, 250);
        if (recordData.user_id) {
          const prevSum = _panelCache.userRecoverySummary?.[recordData.user_id] || {};
          const sentDelta = existingIdx === -1 && recordData.status === 'sent' && recordData.channel !== 'admin_manual_link' && isSameLocalDay(recordData.created_at) ? 1 : 0;
          const prevSentToday = Number(prevSum.sent_today ?? 0);
          const limit = Number(prevSum.daily_recovery_limit ?? 10);
          const nextSentToday = prevSentToday + sentDelta;
          _panelCache.userRecoverySummary = {
            ...(_panelCache.userRecoverySummary || {}),
            [recordData.user_id]: {
              ...prevSum,
              ...recordData,
              effective_status: resolveEffectiveLogStatus(recordData),
              last_status: resolveEffectiveLogStatus(recordData),
              sent_today: nextSentToday,
              remaining_today: Math.max(0, limit - nextSentToday),
              limit_reached: limit <= 0 || nextSentToday >= limit,
            },
          };
        }
      } else {
        _panelCache.loaded = false;
      }
    }
  });
}

export default {
  name: 'MailRecoveryPanel',
  components: { TableEmptyState, TableColumnFilter, ManualResetLinkDialog },
  props: {
    users: {
      type: Array,
      default: () => [],
    },
  },
  emits: ['summary', 'user-updated', 'users-refresh'],
  data() {
    return {
      loading: false,
      hasLoadedOnce: false,
      savingMail: false,
      testingMail: false,
      diagnosingNetwork: false,
      mailSetting: defaultMailSetting(),
      policyForm: {
        default_daily_limit: 10,
        reset_expire_minutes: 60,
        is_active: true,
        apply_default_to_all_users: false,
      },
      testRecipient: 'bachirakf@gmail.com',
      testLocale: 'en',
      testDiagnostic: null,
      dismissedPersistedError: false,
      diagnoseResult: null,
      logs: [],
      userRecoverySummary: {},
      userSearch: '',
      userHeaderFilters: {},
      logSearch: '',
      logStatusFilter: 'all',
      logHeaderFilters: {},
      selectedLocale: 'en',
      togglingRecoveryUserId: null,
      limitMenuOpenId: null,
      limitEditValue: 10,
      savingLimitUserId: null,
      dispatchingUserId: null,
      generatingLinkUserId: null,
      copiedLinkUserId: null,
      copiedLinkTimer: null,
      manualLinkDialog: false,
      manualLinkState: {
        user: null,
        resetUrl: '',
        whatsappText: '',
        expireMinutes: 60,
        autoCopied: false,
      },
      confirmDialog: false,
      confirmUser: null,
      confirmLocale: 'en',
      previewDialog: false,
      previewLocale: 'en',
      previewHtml: '',
      previewSubject: '',
      loadingPreview: false,
      previewViewport: 'desktop',
      errorDetailDialog: false,
      errorDetailLog: null,
      copiedError: false,
      snack: {
        show: false,
        title: '',
        message: '',
        type: 'success',
        icon: 'mdi-check-circle',
        isRemote: false,
        details: [],
      },
      snackProgress: 100,
      snackTimer: null,
    };
  },
  computed: {
    auth() {
      return useAuth();
    },
    main() {
      return useMain();
    },
    localeOptions() {
      return [
        { short: 'EN', label: 'English (EN)', value: 'en' },
        { short: 'FR', label: 'Français (FR)', value: 'fr' },
        { short: 'ES', label: 'Español (ES)', value: 'es' },
      ];
    },
    isSmtpConfigured() {
      if (typeof this.mailSetting?.configured === 'boolean') {
        return this.mailSetting.configured;
      }
      if (typeof this.mailSetting?.is_configured === 'boolean') {
        return this.mailSetting.is_configured;
      }
      return Boolean(this.mailSetting?.host && this.mailSetting?.port && this.mailSetting?.from_address);
    },
    missingRequirementsText() {
      const missing = Array.isArray(this.mailSetting?.missing_requirements)
        ? this.mailSetting.missing_requirements
        : [];
      return missing.join(', ');
    },
    smtpHostPortLabel() {
      const host = String(this.mailSetting?.host || '').trim();
      const port = this.mailSetting?.port;
      if (!host) return this.$t('mail_missing_badge');
      return port ? `${host}:${port}` : host;
    },
    smtpSchemeLabel() {
      return String(this.mailSetting?.encryption || this.mailSetting?.scheme || 'smtps').toUpperCase();
    },
    smtpFromLabel() {
      const addr = String(this.mailSetting?.from_address || '').trim();
      const name = String(this.mailSetting?.from_name || '').trim();
      if (!addr) return this.$t('mail_missing_badge');
      return name ? `${name} (${addr})` : addr;
    },
    smtpDiagnosticChecks() {
      return Array.isArray(this.diagnoseResult?.checks) ? this.diagnoseResult.checks : [];
    },
    policyFormValid() {
      const limit = Number(this.policyForm.default_daily_limit);
      const expire = Number(this.policyForm.reset_expire_minutes);
      return Number.isInteger(limit) && limit >= 1 && limit <= 500 && Number.isInteger(expire) && expire >= 5 && expire <= 1440;
    },
    activeDiagnostic() {
      if (this.testDiagnostic) {
        return this.testDiagnostic;
      }
      if (
        !this.dismissedPersistedError &&
        this.mailSetting?.last_test_status === 'failed' &&
        this.mailSetting?.last_test_error
      ) {
        const err = String(this.mailSetting.last_test_error || '');
        const looksBlocked = /(10060|10051|timed out|could not be established|connection refused|firewall|unreachable)/i.test(err);
        const looksGmailAuth = /(535|534-5\.7\.9|application-specific password|badcredentials|username and password not accepted)/i.test(err);
        return {
          success: false,
          message: err,
          gmailHint: looksGmailAuth ? this.$t('gmail_smtp_hint_body') : '',
          smtpPortBlocked: looksBlocked,
        };
      }
      return null;
    },
    enrichedUsers() {
      const list = Array.isArray(this.users) ? this.users : [];
      return list.map((u) => {
        const summary =
          this.userRecoverySummary?.[u.id] ||
          this.userRecoverySummary?.[String(u.id)] ||
          null;
        const canRecover = (summary?.can_recover_password ?? u.can_recover_password ?? true) !== false;
        const dailyLimit = Math.max(
          1,
          Number(summary?.daily_recovery_limit ?? u.daily_recovery_limit ?? this.mailSetting?.default_daily_limit ?? 10)
        );
        const sentToday = Math.max(0, Number(summary?.sent_today ?? u.sent_today ?? 0));
        const limitReached = Boolean(summary?.limit_reached ?? (sentToday >= dailyLimit));
        const quotaPct = Math.min(100, Math.round((sentToday / dailyLimit) * 100));
        const quotaColor = limitReached
          ? 'error'
          : (sentToday >= Math.ceil(dailyLimit * 0.8) ? 'warning' : '#059669');
        const info = this.getUserRecoveryInfo(u, summary);

        return {
          ...u,
          _canRecover: canRecover,
          _dailyLimit: dailyLimit,
          _sentToday: sentToday,
          _limitReached: limitReached,
          _quotaPct: quotaPct,
          _quotaColor: quotaColor,
          _lastStatus: info.effectiveStatus,
          _lastTimestamp: info.timestamp,
          _lastError: info.error_message,
          _hasHistory: info.hasHistory,
        };
      });
    },
    enabledRecoveryCount() {
      return this.enrichedUsers.filter((u) => u._canRecover).length;
    },
    blockedRecoveryCount() {
      return this.enrichedUsers.filter((u) => !u._canRecover).length;
    },
    userTableHeaders() {
      return [
        { title: this.$t('user'), key: 'name', align: 'start' },
        { title: this.$t('email'), key: 'email', align: 'start' },
        { title: this.$t('role'), key: 'role', align: 'center' },
        { title: this.$t('account_status'), key: 'is_active', align: 'center' },
        { title: this.$t('recovery_access_col'), key: 'can_recover_password', align: 'center' },
        { title: this.$t('daily_quota_col'), key: 'daily_limit_status', align: 'center' },
        { title: this.$t('last_recovery_status'), key: 'last_status', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false },
      ];
    },
    activeUserHeaderFilterCount() {
      return Object.values(this.userHeaderFilters || {}).filter((arr) => Array.isArray(arr) && arr.length > 0).length;
    },
    hasUserHeaderFilters() {
      return this.activeUserHeaderFilterCount > 0;
    },
    hasAnyUserFilter() {
      return Boolean(String(this.userSearch || '').trim()) || this.hasUserHeaderFilters;
    },
    filteredUsers() {
      let list = this.enrichedUsers;
      const q = String(this.userSearch || '').trim().toLowerCase();
      if (q) {
        list = list.filter((u) =>
          String(u.name || '').toLowerCase().includes(q) ||
          String(u.email || '').toLowerCase().includes(q) ||
          String(u.role?.name || '').toLowerCase().includes(q)
        );
      }
      const filters = this.userHeaderFilters || {};
      for (const [key, selected] of Object.entries(filters)) {
        if (Array.isArray(selected) && selected.length > 0) {
          list = list.filter((u) => selected.includes(this.getUserFilterValue(u, key)));
        }
      }
      return list;
    },
    normalizedLogs() {
      const list = Array.isArray(this.logs) ? this.logs : [];
      return list.map((log) => {
        const effStatus = resolveEffectiveLogStatus(log);
        const userName = log.user_name || log.user?.name || this.resolveUserName(log.user_id, log.email);
        const initiatorName =
          log.initiator_name ||
          log.initiator?.name ||
          (log.channel === 'self_request' ? this.$t('self_service') : this.$t('system'));
        const createdDate = log.created_date || (log.created_at ? String(log.created_at).slice(0, 10) : '-');
        return {
          ...log,
          user_name: userName,
          initiator_name: initiatorName,
          effective_status: effStatus,
          locale: String(log.locale || 'en').toLowerCase(),
          created_date: createdDate,
        };
      });
    },
    logCounts() {
      const counts = { sent: 0, used: 0, failed: 0, blocked: 0 };
      this.normalizedLogs.forEach((l) => {
        if (l.effective_status === 'sent') counts.sent += 1;
        else if (l.effective_status === 'used') counts.used += 1;
        else if (l.effective_status === 'failed') counts.failed += 1;
        else if (l.effective_status === 'blocked') counts.blocked += 1;
      });
      return counts;
    },
    logHeaders() {
      return [
        { title: this.$t('recovery_col_target_user'), key: 'user_name', align: 'start' },
        { title: this.$t('recovery_col_target_email'), key: 'email', align: 'start' },
        { title: this.$t('recovery_col_initiated_by'), key: 'initiator_name', align: 'start' },
        { title: this.$t('recovery_col_channel'), key: 'channel', align: 'center' },
        { title: this.$t('status'), key: 'effective_status', align: 'center' },
        { title: this.$t('language'), key: 'locale', align: 'center' },
        { title: this.$t('date'), key: 'created_date', align: 'end' },
      ];
    },
    activeLogHeaderFilterCount() {
      return Object.values(this.logHeaderFilters || {}).filter((arr) => Array.isArray(arr) && arr.length > 0).length;
    },
    hasLogHeaderFilters() {
      return this.activeLogHeaderFilterCount > 0;
    },
    hasAnyLogFilter() {
      return (
        this.logStatusFilter !== 'all' ||
        Boolean(String(this.logSearch || '').trim()) ||
        this.hasLogHeaderFilters
      );
    },
    filteredLogs() {
      let list = this.normalizedLogs;
      if (this.logStatusFilter !== 'all') {
        list = list.filter((l) => l.effective_status === this.logStatusFilter);
      }
      const q = String(this.logSearch || '').trim().toLowerCase();
      if (q) {
        list = list.filter((l) =>
          String(l.user_name || '').toLowerCase().includes(q) ||
          String(l.email || '').toLowerCase().includes(q) ||
          String(l.initiator_name || '').toLowerCase().includes(q) ||
          String(l.channel || '').toLowerCase().includes(q) ||
          String(l.effective_status || '').toLowerCase().includes(q) ||
          String(l.error_message || '').toLowerCase().includes(q)
        );
      }
      const filters = this.logHeaderFilters || {};
      for (const [key, selected] of Object.entries(filters)) {
        if (Array.isArray(selected) && selected.length > 0) {
          list = list.filter((l) => selected.includes(this.getLogFilterValue(l, key)));
        }
      }
      return list;
    },
  },
  mounted() {
    bindGlobalCacheSync();
    const uiLang = String(this.main.lang?.code || 'en').toLowerCase().slice(0, 2);
    const normLang = ['en', 'fr', 'es'].includes(uiLang) ? uiLang : 'en';
    this.selectedLocale = normLang;
    this.confirmLocale = normLang;
    this.previewLocale = normLang;
    this.testLocale = normLang;

    this.hydrateOrFetch();
    mitt.on('model-changed', this._onModelChanged);
  },
  beforeUnmount() {
    if (this.snackTimer) {
      clearInterval(this.snackTimer);
      this.snackTimer = null;
    }
    if (this.copiedLinkTimer) {
      clearTimeout(this.copiedLinkTimer);
      this.copiedLinkTimer = null;
    }
    mitt.off('model-changed', this._onModelChanged);
  },
  methods: {
    isUserChipCol(key) {
      return ['role', 'is_active', 'can_recover_password', 'daily_limit_status', 'last_status'].includes(key);
    },
    getUserChipWidth(key) {
      if (key === 'role') return 92;
      if (key === 'is_active') return 74;
      if (key === 'can_recover_password') return 112;
      if (key === 'daily_limit_status') return 84;
      if (key === 'last_status') return 88;
      if (key === 'actions') return 132;
      return 84;
    },
    isLogChipCol(key) {
      return ['channel', 'effective_status', 'locale'].includes(key);
    },
    getLogChipWidth(key) {
      if (key === 'channel') return 100;
      if (key === 'effective_status') return 82;
      if (key === 'locale') return 46;
      return 84;
    },
    getTextSkeletonWidth(row, colIdx) {
      const widths = ['62%', '78%', '86%', '58%'];
      return widths[(row + colIdx) % widths.length];
    },
    getUserFilterValue(u, key) {
      if (key === 'name') return String(u.name || '-');
      if (key === 'email') return String(u.email || '-');
      if (key === 'role') return String(u.role?.name || '-');
      if (key === 'is_active') return u.is_active ? 'active' : 'disabled';
      if (key === 'can_recover_password') return u._canRecover ? 'enabled' : 'blocked';
      if (key === 'daily_limit_status') return u._limitReached ? 'at_limit' : 'active';
      if (key === 'last_status') return String(u._lastStatus || 'never');
      return String(u[key] ?? '-');
    },
    getUserFilterLabel(key, val) {
      if (key === 'is_active') return val === 'active' ? this.$t('active') : this.$t('disabled');
      if (key === 'can_recover_password') {
        return val === 'enabled' ? this.$t('recovery_access_enabled') : this.$t('recovery_access_blocked_spam');
      }
      if (key === 'daily_limit_status') {
        return val === 'at_limit' ? this.$t('daily_quota_at_limit') : this.$t('daily_quota_active');
      }
      if (key === 'last_status') return this.statusChipMeta(val).label;
      return val;
    },
    getUserFilterOptions(key) {
      const allVals = new Set();
      (this.enrichedUsers || []).forEach((u) => allVals.add(this.getUserFilterValue(u, key)));
      const counts = {};
      const q = String(this.userSearch || '').trim().toLowerCase();
      const filters = this.userHeaderFilters || {};
      (this.enrichedUsers || []).forEach((u) => {
        if (q && !(
          String(u.name || '').toLowerCase().includes(q) ||
          String(u.email || '').toLowerCase().includes(q) ||
          String(u.role?.name || '').toLowerCase().includes(q)
        )) return;
        for (const [fk, sel] of Object.entries(filters)) {
          if (fk === key) continue;
          if (Array.isArray(sel) && sel.length > 0 && !sel.includes(this.getUserFilterValue(u, fk))) return;
        }
        const val = this.getUserFilterValue(u, key);
        counts[val] = (counts[val] || 0) + 1;
      });
      return [...allVals]
        .sort((a, b) => this.getUserFilterLabel(key, a).localeCompare(this.getUserFilterLabel(key, b), undefined, { numeric: true, sensitivity: 'base' }))
        .map((val) => ({
          value: val,
          label: this.getUserFilterLabel(key, val),
          count: counts[val] ?? 0,
        }));
    },
    getLogFilterValue(l, key) {
      if (key === 'user_name') return String(l.user_name || '-');
      if (key === 'email') return String(l.email || '-');
      if (key === 'initiator_name') return String(l.initiator_name || '-');
      if (key === 'channel') return String(l.channel || 'self_request');
      if (key === 'effective_status') return String(l.effective_status || 'sent');
      if (key === 'locale') return String(l.locale || 'en').toLowerCase();
      if (key === 'created_date') return String(l.created_date || '-');
      return String(l[key] ?? '-');
    },
    getLogFilterLabel(key, val) {
      if (key === 'channel') return this.channelChipMeta(val).label;
      if (key === 'effective_status') return this.statusChipMeta(val).label;
      if (key === 'locale') return val.toUpperCase();
      return val;
    },
    getLogFilterOptions(key) {
      const allVals = new Set();
      (this.normalizedLogs || []).forEach((l) => allVals.add(this.getLogFilterValue(l, key)));
      const counts = {};
      const q = String(this.logSearch || '').trim().toLowerCase();
      const filters = this.logHeaderFilters || {};
      (this.normalizedLogs || []).forEach((l) => {
        if (this.logStatusFilter !== 'all' && l.effective_status !== this.logStatusFilter) return;
        if (q && !(
          String(l.user_name || '').toLowerCase().includes(q) ||
          String(l.email || '').toLowerCase().includes(q) ||
          String(l.initiator_name || '').toLowerCase().includes(q) ||
          String(l.channel || '').toLowerCase().includes(q) ||
          String(l.effective_status || '').toLowerCase().includes(q) ||
          String(l.error_message || '').toLowerCase().includes(q)
        )) return;
        for (const [fk, sel] of Object.entries(filters)) {
          if (fk === key) continue;
          if (Array.isArray(sel) && sel.length > 0 && !sel.includes(this.getLogFilterValue(l, fk))) return;
        }
        const val = this.getLogFilterValue(l, key);
        counts[val] = (counts[val] || 0) + 1;
      });
      const keys = [...allVals];
      if (key === 'created_date') {
        keys.sort((a, b) => b.localeCompare(a));
      } else {
        keys.sort((a, b) => this.getLogFilterLabel(key, a).localeCompare(this.getLogFilterLabel(key, b), undefined, { numeric: true, sensitivity: 'base' }));
      }
      return keys.map((val) => ({
        value: val,
        label: this.getLogFilterLabel(key, val),
        count: counts[val] ?? 0,
      }));
    },
    clearUserHeaderFilters() {
      this.userHeaderFilters = {};
    },
    clearAllUserFilters() {
      this.userSearch = '';
      this.userHeaderFilters = {};
    },
    clearLogHeaderFilters() {
      this.logHeaderFilters = {};
    },
    clearAllLogFilters() {
      this.logSearch = '';
      this.logStatusFilter = 'all';
      this.logHeaderFilters = {};
    },
    hydrateOrFetch() {
      const uid = Number(this.auth.user?.id || 0);
      if (
        _panelCache.loaded &&
        _panelCache.userId === uid &&
        !hasMissedWsSince(_panelCache.lastWsSeq)
      ) {
        if (_panelCache.mailSetting) {
          this.applyMailSetting(_panelCache.mailSetting);
        }
        this.logs = Array.isArray(_panelCache.logs) ? [..._panelCache.logs] : [];
        this.userRecoverySummary = _panelCache.userRecoverySummary
          ? { ..._panelCache.userRecoverySummary }
          : {};
        this.hasLoadedOnce = true;
        return;
      }
      this.fetchMailSettings(true);
    },
    persistCache() {
      _panelCache.userId = Number(this.auth.user?.id || 0);
      _panelCache.loaded = true;
      _panelCache.lastWsSeq = getWsReconnectSeq();
      _panelCache.mailSetting = { ...this.mailSetting };
      _panelCache.logs = [...this.logs];
      _panelCache.userRecoverySummary = { ...this.userRecoverySummary };
    },
    applyMailSetting(ms) {
      if (!ms || typeof ms !== 'object') return;
      const merged = { ...defaultMailSetting(), ...ms };
      this.mailSetting = merged;
      this.policyForm = {
        default_daily_limit: Math.max(1, Math.min(500, Number(merged.default_daily_limit || 10))),
        reset_expire_minutes: Math.max(5, Math.min(1440, Number(merged.reset_expire_minutes || 60))),
        is_active: Boolean(merged.is_active),
        apply_default_to_all_users: false,
      };
    },
    async fetchMailSettings(force = false) {
      if (!force && this.hasLoadedOnce && !hasMissedWsSince(_panelCache.lastWsSeq)) return;
      this.loading = true;
      this.dismissedPersistedError = false;
      try {
        const res = await axios.get('/api/admin/mail-settings');
        const data = res.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting);
        }
        this.logs = Array.isArray(data.logs) ? data.logs : [];
        this.userRecoverySummary =
          data.user_recovery_summary && typeof data.user_recovery_summary === 'object'
            ? { ...data.user_recovery_summary }
            : {};
        this.hasLoadedOnce = true;
        this.persistCache();
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.loading = false;
      }
    },
    async saveMailSettings() {
      if (!this.policyFormValid) return false;
      this.savingMail = true;
      try {
        const payload = {
          default_daily_limit: Math.max(1, Math.min(500, Number(this.policyForm.default_daily_limit || 10))),
          reset_expire_minutes: Math.max(5, Math.min(1440, Number(this.policyForm.reset_expire_minutes || 60))),
          is_active: Boolean(this.policyForm.is_active),
          apply_default_to_all_users: Boolean(this.policyForm.apply_default_to_all_users),
        };
        const res = await axios.put('/api/admin/mail-settings', payload);
        const data = res.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting);
        }
        if (data.user_recovery_summary && typeof data.user_recovery_summary === 'object') {
          this.userRecoverySummary = { ...data.user_recovery_summary };
        }
        if (payload.apply_default_to_all_users) {
          this.$emit('users-refresh');
        }
        this.persistCache();

        mitt.emit('model-changed', {
          model: 'CompanySetting',
          action: 'updated',
          record_id: 0,
          record_data: {
            recovery_reset_expire_minutes: this.mailSetting.reset_expire_minutes,
            recovery_default_daily_limit: this.mailSetting.default_daily_limit,
            recovery_mail_active: this.mailSetting.is_active ? '1' : '0',
          },
          _local: true,
        });

        this.triggerSummary({
          title: this.$t('recovery_policy_saved'),
          type: 'success',
          icon: 'mdi-shield-check-outline',
          details: [
            {
              icon: 'mdi-speedometer',
              label: this.$t('default_daily_limit_label'),
              value: `${this.mailSetting.default_daily_limit} ${this.$t('per_day_unit')}`,
              color: '#AD1457',
            },
            {
              icon: 'mdi-timer-sand',
              label: this.$t('mail_reset_expire_minutes'),
              value: `${this.mailSetting.reset_expire_minutes} ${this.$t('ai_unit_minutes_short')}`,
              color: '#1565C0',
            },
            {
              icon: 'mdi-email-lock-outline',
              label: this.$t('recovery_policy_active_status'),
              value: this.mailSetting.is_active ? this.$t('active') : this.$t('inactive'),
              color: this.mailSetting.is_active ? '#059669' : '#64748B',
            },
          ],
        });
        return true;
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
        return false;
      } finally {
        this.savingMail = false;
      }
    },
    async runNetworkDiagnostics() {
      this.diagnosingNetwork = true;
      try {
        const res = await axios.post('/api/admin/mail-settings/diagnostics');
        this.diagnoseResult = res.data || null;
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.diagnosingNetwork = false;
      }
    },
    dismissTestDiagnostic() {
      this.testDiagnostic = null;
      this.dismissedPersistedError = true;
    },
    async sendTestEmail() {
      const recipient = String(this.testRecipient || '').trim();
      if (!recipient) return;

      this.dismissedPersistedError = false;
      this.testingMail = true;
      this.testDiagnostic = null;
      try {
        const res = await axios.post('/api/admin/mail-settings/test', {
          test_email: recipient,
          locale: this.testLocale || 'en',
        });
        const data = res.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting);
        }
        this.persistCache();
        this.testDiagnostic = {
          success: true,
          message: data.message || recipient,
          gmailHint: '',
          smtpPortBlocked: false,
        };
        this.triggerSummary({
          title: this.$t('test_email_sent_success'),
          type: 'success',
          icon: 'mdi-send-check-outline',
          details: [
            { icon: 'mdi-email-fast-outline', label: this.$t('test_email_recipient'), value: recipient, color: '#1565C0' },
            { icon: 'mdi-server-network', label: this.$t('mail_transport_mode'), value: 'SMTP', color: '#AD1457' },
            { icon: 'mdi-translate', label: this.$t('email_language'), value: (this.testLocale || 'en').toUpperCase(), color: '#1565C0' },
          ],
        });
      } catch (e) {
        const data = e.response?.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting);
          this.persistCache();
        }
        const errMsg = data.error || data.message || this.$t('test_email_failed');
        const gmailHintText = typeof data.gmail_app_password_hint === 'string'
          ? data.gmail_app_password_hint
          : (data.gmail_app_password_hint ? this.$t('gmail_smtp_hint_body') : '');
        const smtpPortBlocked = Boolean(data.smtp_port_blocked);
        this.testDiagnostic = {
          success: false,
          message: errMsg,
          gmailHint: gmailHintText,
          smtpPortBlocked,
        };
        this.triggerSummary({
          title: this.$t('test_email_failed'),
          message: gmailHintText ? `${errMsg} — ${gmailHintText}` : errMsg,
          type: 'error',
          icon: 'mdi-email-alert-outline',
        });
      } finally {
        this.testingMail = false;
      }
    },
    async openPreviewDialog() {
      this.previewDialog = true;
      await this.fetchEmailPreview(this.previewLocale || this.selectedLocale || 'en');
    },
    async fetchEmailPreview(locale) {
      const targetLocale = ['en', 'fr', 'es'].includes(locale) ? locale : 'en';
      this.previewLocale = targetLocale;
      this.loadingPreview = true;
      try {
        const res = await axios.get('/api/admin/mail-settings/preview', {
          params: { locale: targetLocale },
        });
        this.previewHtml = res.data?.html || '';
        this.previewSubject = res.data?.subject || '';
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.loadingPreview = false;
      }
    },
    async toggleUserRecovery(user, nextVal) {
      if (!user) return;
      this.togglingRecoveryUserId = user.id;
      try {
        const res = await axios.patch(`/api/admin/users/${user.id}/toggle-recovery`, {
          can_recover_password: Boolean(nextVal),
        });
        const data = res.data || {};
        const updatedUser = data.user || { ...user, can_recover_password: Boolean(nextVal) };
        const prevSum = this.userRecoverySummary?.[user.id] || {};
        const nextSum = data.summary && typeof data.summary === 'object'
          ? { ...prevSum, ...data.summary }
          : { ...prevSum, can_recover_password: Boolean(updatedUser.can_recover_password) };
        this.userRecoverySummary = {
          ...this.userRecoverySummary,
          [user.id]: nextSum,
        };
        this.persistCache();
        this.$emit('user-updated', updatedUser);
        mitt.emit('model-changed', {
          model: 'User',
          action: 'updated',
          record_id: Number(updatedUser.id),
          record_data: updatedUser,
          _local: true,
        });
        const isEnabled = Boolean(updatedUser.can_recover_password);
        this.triggerSummary({
          title: isEnabled ? this.$t('recovery_toggle_enabled_title') : this.$t('recovery_toggle_disabled_title'),
          type: isEnabled ? 'success' : 'error',
          icon: isEnabled ? 'mdi-shield-check-outline' : 'mdi-shield-off-outline',
          details: [
            { icon: 'mdi-account', label: this.$t('user'), value: updatedUser.name, color: '#AD1457' },
            { icon: 'mdi-email-outline', label: this.$t('email'), value: updatedUser.email, color: '#1565C0' },
            {
              icon: isEnabled ? 'mdi-check-circle-outline' : 'mdi-block-helper',
              label: this.$t('recovery_access_col'),
              value: isEnabled ? this.$t('recovery_access_enabled') : this.$t('recovery_access_blocked_spam'),
              color: isEnabled ? '#059669' : '#DC2626',
            },
          ],
        });
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.togglingRecoveryUserId = null;
      }
    },
    openLimitEditor(user) {
      this.limitEditValue = Number(user?._dailyLimit || user?.daily_recovery_limit || 10);
      this.limitMenuOpenId = user.id;
    },
    isValidLimitValue(val) {
      const n = Number(val);
      return Number.isInteger(n) && n >= 1 && n <= 500;
    },
    async saveUserRecoveryLimit(user) {
      const limit = Number(this.limitEditValue);
      if (!user || !this.isValidLimitValue(limit)) return;
      this.savingLimitUserId = user.id;
      try {
        const res = await axios.patch(`/api/admin/users/${user.id}/recovery-limit`, {
          daily_recovery_limit: limit,
        });
        const data = res.data || {};
        const updatedUser = data.user || { ...user, daily_recovery_limit: limit };
        const prevSum = this.userRecoverySummary?.[user.id] || {};
        const sentToday = Number(data.summary?.sent_today ?? prevSum.sent_today ?? user._sentToday ?? 0);
        const nextSum = data.summary && typeof data.summary === 'object'
          ? { ...prevSum, ...data.summary }
          : {
              ...prevSum,
              daily_recovery_limit: limit,
              sent_today: sentToday,
              remaining_today: Math.max(0, limit - sentToday),
              limit_reached: sentToday >= limit,
            };
        this.userRecoverySummary = {
          ...this.userRecoverySummary,
          [user.id]: nextSum,
        };
        this.limitMenuOpenId = null;
        this.persistCache();
        this.$emit('user-updated', updatedUser);
        mitt.emit('model-changed', {
          model: 'User',
          action: 'updated',
          record_id: Number(updatedUser.id),
          record_data: updatedUser,
          _local: true,
        });
        this.triggerSummary({
          title: this.$t('daily_limit_updated'),
          type: 'success',
          icon: 'mdi-speedometer',
          details: [
            { icon: 'mdi-account', label: this.$t('user'), value: updatedUser.name, color: '#AD1457' },
            {
              icon: 'mdi-counter',
              label: this.$t('daily_quota_col'),
              value: `${sentToday} / ${limit}`,
              color: '#1565C0',
            },
          ],
        });
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.savingLimitUserId = null;
      }
    },
    manualLinkDisabledReason(user) {
      if (!user) return '';
      if (!user.is_active) return this.$t('recovery_send_disabled_inactive');
      if (!user._canRecover) return this.$t('recovery_send_disabled_blocked');
      return '';
    },
    async generateAndCopyResetLink(user) {
      if (!user || this.manualLinkDisabledReason(user)) return;
      this.generatingLinkUserId = user.id;
      try {
        const data = await requestManualRecoveryLink(user.id, this.selectedLocale || 'en');
        if (data.summary && typeof data.summary === 'object') {
          this.userRecoverySummary = {
            ...this.userRecoverySummary,
            [user.id]: { ...(this.userRecoverySummary?.[user.id] || {}), ...data.summary },
          };
        }
        if (data.log) {
          this.upsertLogEntry(data.log);
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        if (data.copied) {
          this.copiedLinkUserId = user.id;
          if (this.copiedLinkTimer) clearTimeout(this.copiedLinkTimer);
          this.copiedLinkTimer = setTimeout(() => {
            if (this.copiedLinkUserId === user.id) {
              this.copiedLinkUserId = null;
            }
          }, 2500);
        }
        this.manualLinkState = {
          user,
          resetUrl: data.reset_url,
          whatsappText: data.whatsapp_text || '',
          expireMinutes: Number(data.expire_minutes || 60),
          autoCopied: Boolean(data.copied),
        };
        this.manualLinkDialog = true;
        this.triggerSummary({
          title: data.copied ? this.$t('reset_link_generated_copied') : this.$t('manual_reset_link_modal_title'),
          type: 'success',
          icon: data.copied ? 'mdi-check-circle' : 'mdi-link-variant-plus',
          details: [
            { icon: 'mdi-account', label: this.$t('user'), value: user.name, color: '#AD1457' },
            { icon: 'mdi-email-outline', label: this.$t('email'), value: user.email, color: '#1565C0' },
            {
              icon: 'mdi-timer-sand',
              label: this.$t('validity'),
              value: `${Number(data.expire_minutes || 60)} min`,
              color: '#059669',
            },
          ],
        });
      } catch (e) {
        const data = e.response?.data || {};
        if (data.summary && typeof data.summary === 'object') {
          this.userRecoverySummary = {
            ...this.userRecoverySummary,
            [user.id]: { ...(this.userRecoverySummary?.[user.id] || {}), ...data.summary },
          };
        }
        if (data.log) {
          this.upsertLogEntry(data.log);
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        const errMsg = data.error || data.message || this.$t('recovery_link_generate_failed');
        this.triggerSummary({
          title: this.$t('recovery_link_generate_failed'),
          message: errMsg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.generatingLinkUserId = null;
      }
    },
    sendDisabledReason(user) {
      if (!user) return '';
      if (!user.is_active) return this.$t('recovery_send_disabled_inactive');
      if (!user._canRecover) return this.$t('recovery_send_disabled_blocked');
      if (user._limitReached) return this.$t('recovery_send_disabled_limit');
      return '';
    },
    openConfirmDialog(user) {
      if (!user || this.sendDisabledReason(user)) return;
      this.confirmUser = user;
      this.confirmLocale = this.selectedLocale || 'en';
      this.confirmDialog = true;
    },
    async confirmDispatchRecovery() {
      const user = this.confirmUser;
      if (!user) return;
      this.dispatchingUserId = user.id;
      try {
        const res = await axios.post(`/api/admin/users/${user.id}/send-password-reset`, {
          locale: this.confirmLocale || 'en',
        });
        const data = res.data || {};
        if (data.summary && typeof data.summary === 'object') {
          this.userRecoverySummary = {
            ...this.userRecoverySummary,
            [user.id]: { ...(this.userRecoverySummary?.[user.id] || {}), ...data.summary },
          };
          this.$emit('user-updated', {
            ...user,
            sent_today: data.summary.sent_today ?? user.sent_today,
            daily_recovery_limit: data.summary.daily_recovery_limit ?? user.daily_recovery_limit,
            can_recover_password: data.summary.can_recover_password ?? user.can_recover_password,
          });
        }
        if (data.log) {
          this.upsertLogEntry(data.log);
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        this.confirmDialog = false;
        this.triggerSummary({
          title: this.$t('recovery_email_dispatched'),
          type: 'success',
          icon: 'mdi-email-fast-outline',
          details: [
            { icon: 'mdi-account', label: this.$t('user'), value: user.name, color: '#AD1457' },
            { icon: 'mdi-email-outline', label: this.$t('email'), value: user.email, color: '#1565C0' },
            { icon: 'mdi-translate', label: this.$t('email_language'), value: (this.confirmLocale || 'en').toUpperCase(), color: '#1565C0' },
          ],
        });
      } catch (e) {
        const data = e.response?.data || {};
        if (data.summary && typeof data.summary === 'object') {
          this.userRecoverySummary = {
            ...this.userRecoverySummary,
            [user.id]: { ...(this.userRecoverySummary?.[user.id] || {}), ...data.summary },
          };
          this.$emit('user-updated', {
            ...user,
            sent_today: data.summary.sent_today ?? user.sent_today,
            daily_recovery_limit: data.summary.daily_recovery_limit ?? user.daily_recovery_limit,
            can_recover_password: data.summary.can_recover_password ?? user.can_recover_password,
          });
        }
        if (data.log) {
          this.upsertLogEntry(data.log);
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        this.confirmDialog = false;
        const errMsg = data.error || data.message || this.$t('recovery_email_failed');
        const gmailHintText = typeof data.gmail_app_password_hint === 'string'
          ? data.gmail_app_password_hint
          : (data.gmail_app_password_hint ? this.$t('gmail_smtp_hint_body') : '');
        this.triggerSummary({
          title: this.$t('recovery_email_failed'),
          message: gmailHintText ? `${errMsg} — ${gmailHintText}` : errMsg,
          type: 'error',
          icon: 'mdi-email-alert-outline',
        });
      } finally {
        this.dispatchingUserId = null;
      }
    },
    upsertLogEntry(log) {
      if (!log || typeof log !== 'object') return;
      const logId = Number(log.id || 0);
      const nextLogs = [...this.logs];
      const existsIdx = logId > 0 ? nextLogs.findIndex((item) => Number(item.id) === logId) : -1;
      if (existsIdx !== -1) {
        nextLogs.splice(existsIdx, 1, { ...nextLogs[existsIdx], ...log });
      } else {
        nextLogs.unshift(log);
      }
      this.logs = nextLogs.slice(0, 250);

      if (log.user_id) {
        const prevSum = this.userRecoverySummary?.[log.user_id] || {};
        const isNewSentToday = existsIdx === -1 && log.status === 'sent' && log.channel !== 'admin_manual_link' && isSameLocalDay(log.created_at);
        const prevSentToday = Number(prevSum.sent_today ?? 0);
        const limit = Number(prevSum.daily_recovery_limit ?? 10);
        const nextSentToday = prevSentToday + (isNewSentToday ? 1 : 0);
        const effStatus = resolveEffectiveLogStatus(log);
        this.userRecoverySummary = {
          ...this.userRecoverySummary,
          [log.user_id]: {
            ...prevSum,
            ...log,
            effective_status: effStatus,
            last_status: effStatus,
            last_sent_at: log.created_at || prevSum.last_sent_at,
            last_used_at: log.used_at || prevSum.last_used_at,
            last_error: log.error_message ?? prevSum.last_error,
            sent_today: nextSentToday,
            remaining_today: Math.max(0, limit - nextSentToday),
            limit_reached: limit <= 0 || nextSentToday >= limit,
          },
        };
      }
      this.persistCache();
    },
    _onModelChanged(d) {
      if (!d) return;
      const { model, recordData, isBulk, isLocal } = extractWsPayload(d);
      const actorId = Number(d.actor_id || d.user_id || 0);
      const myId = Number(this.auth.user?.id || 0);
      const isRemoteUpdate = !isLocal && (!actorId || actorId !== myId);

      if (model === 'CompanySetting') {
        if (recordData && typeof recordData === 'object') {
          const updatedMs = { ...this.mailSetting };
          let changed = false;
          if (recordData.reset_expire_minutes != null || recordData.recovery_reset_expire_minutes != null) {
            updatedMs.reset_expire_minutes = Number(recordData.reset_expire_minutes ?? recordData.recovery_reset_expire_minutes) || 60;
            changed = true;
          }
          if (recordData.default_daily_limit != null || recordData.recovery_default_daily_limit != null) {
            updatedMs.default_daily_limit = Number(recordData.default_daily_limit ?? recordData.recovery_default_daily_limit) || 10;
            changed = true;
          }
          if (recordData.is_active !== undefined || recordData.recovery_mail_active != null) {
            const rawAct = recordData.is_active !== undefined ? recordData.is_active : recordData.recovery_mail_active;
            updatedMs.is_active = Boolean(rawAct === true || rawAct === 1 || rawAct === '1' || rawAct === 'true');
            changed = true;
          }
          if (recordData.last_tested_at !== undefined || recordData.recovery_last_tested_at !== undefined) {
            updatedMs.last_tested_at = recordData.last_tested_at ?? recordData.recovery_last_tested_at ?? null;
          }
          if (recordData.last_test_status !== undefined || recordData.recovery_last_test_status !== undefined) {
            updatedMs.last_test_status = recordData.last_test_status ?? recordData.recovery_last_test_status ?? null;
          }
          if (recordData.last_test_error !== undefined || recordData.recovery_last_test_error !== undefined) {
            updatedMs.last_test_error = recordData.last_test_error ?? recordData.recovery_last_test_error ?? null;
          }
          if (changed) {
            this.applyMailSetting(updatedMs);
            this.persistCache();
            if (isRemoteUpdate) {
              this.triggerSummary({
                title: this.$t('recovery_policy_saved'),
                type: 'success',
                icon: 'mdi-shield-sync-outline',
                isRemote: true,
                details: [
                  {
                    icon: 'mdi-speedometer',
                    label: this.$t('default_daily_limit_label'),
                    value: `${updatedMs.default_daily_limit} ${this.$t('per_day_unit')}`,
                    color: '#AD1457',
                  },
                ],
              });
            }
          }
        }
        return;
      }

      if (model === 'User') {
        if (isBulk || !recordData || !recordData.id) {
          this.fetchMailSettings(true);
          return;
        }
        if (recordData && typeof recordData === 'object' && recordData.id) {
          const prevSum = this.userRecoverySummary?.[recordData.id] || {};
          const nextLimit = Number(recordData.daily_recovery_limit ?? prevSum.daily_recovery_limit ?? 10);
          const nextSent = Number(recordData.sent_today ?? prevSum.sent_today ?? 0);
          this.userRecoverySummary = {
            ...this.userRecoverySummary,
            [recordData.id]: {
              ...prevSum,
              ...(recordData.can_recover_password !== undefined ? { can_recover_password: Boolean(recordData.can_recover_password) } : {}),
              daily_recovery_limit: nextLimit,
              sent_today: nextSent,
              remaining_today: Math.max(0, nextLimit - nextSent),
              limit_reached: nextLimit <= 0 || nextSent >= nextLimit,
            },
          };
          this.persistCache();
        }
        return;
      }

      if (model === 'PasswordResetLog') {
        if (recordData && typeof recordData === 'object') {
          this.upsertLogEntry(recordData);
        } else {
          this.fetchMailSettings(true);
        }
        if (isRemoteUpdate && recordData) {
          const eff = resolveEffectiveLogStatus(recordData);
          this.triggerSummary({
            title: eff === 'failed' || eff === 'blocked'
              ? this.$t('recovery_email_failed')
              : this.$t('recovery_email_dispatched'),
            type: eff === 'failed' || eff === 'blocked' ? 'error' : 'success',
            icon: eff === 'failed' || eff === 'blocked' ? 'mdi-email-alert-outline' : 'mdi-email-fast-outline',
            isRemote: true,
            details: [
              { icon: 'mdi-email-outline', label: this.$t('email'), value: recordData.email || '-', color: '#1565C0' },
              {
                icon: 'mdi-check-decagram-outline',
                label: this.$t('status'),
                value: this.statusChipMeta(eff).label,
                color: eff === 'failed' || eff === 'blocked' ? 'error' : '#AD1457',
              },
            ],
          });
        }
      }
    },
    getUserRecoveryInfo(user, summary = null) {
      if (!user) {
        return { effectiveStatus: 'never', timestamp: null, error_message: null, hasHistory: false };
      }
      const fromSummary =
        summary ||
        this.userRecoverySummary?.[user.id] ||
        this.userRecoverySummary?.[String(user.id)] ||
        null;
      const fromLogs =
        (this.logs || []).find(
          (l) =>
            Number(l.user_id) === Number(user.id) ||
            (l.email && user.email && String(l.email).toLowerCase() === String(user.email).toLowerCase())
        ) || null;

      const latest = fromSummary?.last_status || fromSummary?.status ? fromSummary : (fromLogs || null);
      if (!latest) {
        return { effectiveStatus: 'never', timestamp: null, error_message: null, hasHistory: false };
      }
      const effectiveStatus = resolveEffectiveLogStatus(latest);
      if (effectiveStatus === 'never') {
        return { effectiveStatus: 'never', timestamp: null, error_message: null, hasHistory: false };
      }
      return {
        effectiveStatus,
        timestamp: latest.used_at || latest.last_used_at || latest.created_at || latest.sent_at || latest.last_sent_at || null,
        error_message: latest.error_message || latest.last_error || null,
        hasHistory: true,
      };
    },
    channelChipMeta(channel) {
      if (channel === 'admin_manual_link') {
        return {
          color: '#0D9488',
          icon: 'mdi-link-variant',
          label: this.$t('recovery_channel_manual_link'),
        };
      }
      if (channel === 'admin_resend') {
        return {
          color: '#AD1457',
          icon: 'mdi-shield-crown-outline',
          label: this.$t('recovery_channel_admin'),
        };
      }
      return {
        color: '#1565C0',
        icon: 'mdi-account-arrow-right-outline',
        label: this.$t('recovery_channel_self'),
      };
    },
    statusChipMeta(status) {
      if (status === 'used') {
        return {
          color: 'success',
          icon: 'mdi-check-decagram',
          label: this.$t('recovery_status_used'),
        };
      }
      if (status === 'sent') {
        return {
          color: '#1565C0',
          icon: 'mdi-email-check-outline',
          label: this.$t('recovery_status_sent'),
        };
      }
      if (status === 'blocked') {
        return {
          color: 'warning',
          icon: 'mdi-shield-off-outline',
          label: this.$t('recovery_status_blocked'),
        };
      }
      if (status === 'failed') {
        return {
          color: 'error',
          icon: 'mdi-email-alert-outline',
          label: this.$t('recovery_status_failed'),
        };
      }
      return {
        color: 'grey',
        icon: 'mdi-email-off-outline',
        label: this.$t('never_sent'),
      };
    },
    resolveUserName(userId, fallbackEmail) {
      const matched = (this.users || []).find((u) => Number(u.id) === Number(userId));
      return matched?.name || fallbackEmail || '-';
    },
    formatDateTime(iso) {
      if (!iso) return '-';
      const dt = new Date(iso);
      if (Number.isNaN(dt.getTime())) return String(iso);
      const langCode = this.main.lang?.code || 'en';
      const localeMap = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
      try {
        return new Intl.DateTimeFormat(localeMap[langCode] || 'en-US', {
          dateStyle: 'medium',
          timeStyle: 'short',
        }).format(dt);
      } catch (e) {
        return dt.toLocaleString();
      }
    },
    openErrorDetail(log) {
      this.errorDetailLog = log;
      this.copiedError = false;
      this.errorDetailDialog = true;
    },
    async copyErrorText() {
      const text = this.errorDetailLog?.error_message || '';
      const ok = await copyTextReliable(text);
      if (ok) {
        this.copiedError = true;
        setTimeout(() => {
          this.copiedError = false;
        }, 2000);
      }
    },
    exportLogsXlsx() {
      if (!this.filteredLogs.length) return;
      const rows = this.filteredLogs.map((l) => ({
        [this.$t('recovery_col_target_user')]: l.user_name,
        [this.$t('recovery_col_target_email')]: l.email,
        [this.$t('recovery_col_initiated_by')]: l.initiator_name,
        [this.$t('recovery_col_channel')]: this.channelChipMeta(l.channel).label,
        [this.$t('status')]: this.statusChipMeta(l.effective_status).label,
        [this.$t('language')]: (l.locale || 'en').toUpperCase(),
        [this.$t('date')]: this.formatDateTime(l.created_at),
        [this.$t('details')]: l.error_message || '',
      }));
      const ws = XLSX.utils.json_to_sheet(rows);
      const wb = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(wb, ws, 'RecoveryLogs');
      const stamp = new Date().toISOString().slice(0, 10);
      XLSX.writeFile(wb, `password-recovery-logs-${stamp}.xlsx`);
    },
    triggerSummary(snap) {
      if (this.snackTimer) clearInterval(this.snackTimer);
      this.snack = {
        show: true,
        title: snap.title || '',
        message: snap.message || '',
        type: snap.type || 'success',
        icon: snap.icon || 'mdi-check-circle',
        isRemote: Boolean(snap.isRemote),
        details: Array.isArray(snap.details) ? snap.details : [],
      };
      this.snackProgress = 100;
      this.snackTimer = setInterval(() => {
        this.snackProgress = Math.max(0, this.snackProgress - 1.43);
        if (this.snackProgress <= 0) {
          this.closeSnack();
        }
      }, 100);
      this.$emit('summary', { ...snap, _handledLocally: true });
    },
    onSnackModelChange(val) {
      if (!val) {
        this.closeSnack();
      }
    },
    closeSnack() {
      if (this.snackTimer) {
        clearInterval(this.snackTimer);
        this.snackTimer = null;
      }
      this.snack.show = false;
    },
  },
};
</script>

<style scoped>
.mrp-kpi-row {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
}
.mrp-kpi-tile {
  background: rgba(var(--v-theme-surface), 0.9);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  border-radius: 14px;
  padding: 10px 12px;
  display: flex;
  align-items: center;
  gap: 10px;
}
.mrp-kpi-icon-pill {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.mrp-kpi-info {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.mrp-kpi-label {
  font-size: 0.68rem;
  color: rgba(var(--v-theme-on-surface), 0.65);
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.35px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.mrp-kpi-val {
  font-size: 1.15rem;
  font-weight: 800;
  line-height: 1.2;
}

.mrp-panel-card {
  position: relative;
  overflow: hidden;
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
}

.mrp-accent-strip {
  height: 4px;
  width: 100%;
}
.mrp-accent-mail {
  background: linear-gradient(90deg, #0D47A1 0%, #1565C0 55%, #AD1457 100%);
}
.mrp-accent-urm {
  background: linear-gradient(90deg, #880E4F 0%, #AD1457 55%, #1565C0 100%);
}

.mrp-icon-badge {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.mrp-env-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}
@media (max-width: 600px) {
  .mrp-env-grid {
    grid-template-columns: 1fr;
  }
}
.mrp-env-cell {
  background: rgba(21, 101, 192, 0.045);
  border: 1px solid rgba(21, 101, 192, 0.16);
  border-radius: 12px;
  padding: 9px 12px;
  min-width: 0;
}
.mrp-env-label {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  font-weight: 700;
  color: rgba(var(--v-theme-on-surface), 0.64);
  margin-bottom: 3px;
}
.mrp-env-value {
  font-size: 13px;
  font-weight: 700;
  color: rgba(var(--v-theme-on-surface), 0.9);
  font-variant-numeric: tabular-nums;
}

.mrp-policy-switches {
  background: rgba(173, 20, 87, 0.04);
  border: 1px solid rgba(173, 20, 87, 0.16);
}

.mrp-primary-btn {
  box-shadow: 0 3px 10px rgba(173, 20, 87, 0.28) !important;
}

.mrp-pressable {
  transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}
.mrp-pressable:active:not(:disabled) {
  transform: scale(0.97);
}

.mrp-diag-box {
  background: rgba(21, 101, 192, 0.045);
  border: 1px solid rgba(21, 101, 192, 0.22);
}

.mrp-blocked-callout {
  background: rgba(217, 119, 6, 0.12);
  border: 1px solid rgba(217, 119, 6, 0.35);
}

.mrp-test-box {
  background: rgba(21, 101, 192, 0.04);
  border: 1px solid rgba(21, 101, 192, 0.2);
}

.mrp-lang-pills {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 3px;
  border-radius: 9999px;
  background: rgba(21, 101, 192, 0.08);
  border: 1px solid rgba(21, 101, 192, 0.22);
}
.mrp-lang-pill {
  border: none;
  background: transparent;
  color: inherit;
  font-size: 11.5px;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 9999px;
  cursor: pointer;
  transition: background-color 0.18s ease, color 0.18s ease;
}
.mrp-lang-pill:hover:not(.is-active) {
  background: rgba(21, 101, 192, 0.14);
}
.mrp-lang-pill.is-active {
  background: #1565C0;
  color: #FFFFFF;
}

.mrp-th {
  padding: 10px 12px !important;
  white-space: nowrap;
  border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-surface), 1);
}
.mrp-th-title {
  font-size: 11.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.35px;
  opacity: 0.78;
}

.mrp-quota-wrap {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
}

.mrp-dialog-header {
  background: linear-gradient(135deg, #880E4F 0%, #AD1457 50%, #1565C0 100%);
  color: #FFFFFF;
  padding: 15px 20px;
  display: flex;
  align-items: center;
  font-size: 15.5px;
  font-weight: 700;
  border-radius: inherit;
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
}

.mrp-subject-bar {
  background: rgba(21, 101, 192, 0.05);
}

.mrp-preview-canvas {
  background: rgba(var(--v-theme-on-surface), 0.04);
  min-height: 500px;
}

.mrp-preview-iframe {
  width: 100%;
  height: 540px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  border-radius: 12px;
  background: #FFFFFF;
  transition: width 0.25s ease;
}
.mrp-preview-iframe.mrp-preview-mobile {
  width: 390px;
  max-width: 100%;
}

.mrp-error-pre {
  background: rgba(var(--v-theme-on-surface), 0.05);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-word;
  max-height: 260px;
  overflow-y: auto;
  margin: 0;
}

@media (prefers-reduced-motion: reduce) {
  .mrp-pressable {
    transition: opacity 150ms ease;
    transform: none !important;
  }
}

.app-skel-cell :deep(.v-skeleton-loader__avatar),
.app-skel-cell :deep(.v-skeleton-loader__button) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
}
.app-skel-cell :deep(.v-skeleton-loader__button) {
  border-radius: 8px !important;
}
.mrp-skel-kpi-icon :deep(.v-skeleton-loader__avatar) {
  border-radius: 10px !important;
}
.mrp-skel-badge-icon :deep(.v-skeleton-loader__avatar) {
  border-radius: 12px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__heading) {
  height: 18px !important;
  border-radius: 6px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__text) {
  height: 12px !important;
  border-radius: 6px !important;
}
.app-skel-input :deep(.v-skeleton-loader__heading) {
  margin: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
}
.app-skel-transparent :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
}

/* Data Table Skeleton Loader */
.mrp-table :deep(.v-data-table-rows-loading),
.mrp-table :deep(.v-data-table-rows-loading > td) {
  display: contents !important;
}
.mrp-table :deep(.app-skeleton-table-row > td) {
  height: var(--v-table-row-height, 44px);
  vertical-align: middle;
}
.mrp-table :deep(.app-skeleton-table-row:not(:last-child) > td) {
  border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.mrp-table :deep(.app-skeleton-table-row .app-skel-cell) {
  overflow: hidden;
  background: transparent !important;
}
.mrp-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
  margin: 0 !important;
}
.mrp-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__button) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
  border-radius: 8px !important;
  margin: 0 !important;
}
.mrp-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__chip) {
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
  margin: 0 !important;
}
.mrp-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__text) {
  height: 12px !important;
  border-radius: 6px !important;
  margin: 0 !important;
}
</style>
