<template>
  <div class="mrp-root">
    <!-- ==================== LOADING SKELETON (ZERO CLS) ==================== -->
    <div v-if="loading && !hasLoadedOnce" class="pa-1">
      <v-row>
        <v-col cols="12" lg="6">
          <div class="mrp-panel-card rounded-xl border pa-5">
            <div class="d-flex align-center justify-space-between mb-4">
              <div class="d-flex align-center ga-3">
                <v-skeleton-loader type="avatar" width="42" height="42" class="app-skel-cell" />
                <div>
                  <v-skeleton-loader type="heading" width="210" class="app-skel-cell mb-1" />
                  <v-skeleton-loader type="text" width="270" class="app-skel-cell" />
                </div>
              </div>
              <v-skeleton-loader type="chip" width="96" class="app-skel-cell" />
            </div>
            <v-row dense>
              <v-col cols="12" sm="6" v-for="i in 8" :key="'mrp-skel-f-' + i" class="mb-2">
                <v-skeleton-loader type="text" width="40%" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
              </v-col>
            </v-row>
            <v-skeleton-loader type="image" height="72" class="rounded-lg app-skel-transparent my-3" />
            <div class="d-flex ga-2 mt-3">
              <v-skeleton-loader type="button" width="160" height="36" class="app-skel-cell" />
              <v-skeleton-loader type="button" width="175" height="36" class="app-skel-cell" />
            </div>
          </div>
        </v-col>

        <v-col cols="12" lg="6">
          <div class="mrp-panel-card rounded-xl border pa-5">
            <div class="d-flex align-center justify-space-between mb-4">
              <div class="d-flex align-center ga-3">
                <v-skeleton-loader type="avatar" width="42" height="42" class="app-skel-cell" />
                <div>
                  <v-skeleton-loader type="heading" width="200" class="app-skel-cell mb-1" />
                  <v-skeleton-loader type="text" width="250" class="app-skel-cell" />
                </div>
              </div>
              <v-skeleton-loader type="chip" width="84" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="heading" height="38" class="rounded-pill app-skel-input mb-3" />
            <div v-for="u in 5" :key="'mrp-skel-u-' + u" class="d-flex align-center justify-space-between py-2 border-b">
              <div class="d-flex align-center ga-2">
                <v-skeleton-loader type="avatar" width="34" height="34" class="app-skel-cell" />
                <div>
                  <v-skeleton-loader type="text" width="130" class="app-skel-cell mb-1" />
                  <v-skeleton-loader type="text" width="170" class="app-skel-cell" />
                </div>
              </div>
              <v-skeleton-loader type="button" width="110" height="30" class="app-skel-cell" />
            </div>
          </div>
        </v-col>
      </v-row>

      <div class="mrp-panel-card rounded-xl border pa-5 mt-4">
        <div class="d-flex align-center justify-space-between mb-3">
          <v-skeleton-loader type="heading" width="210" class="app-skel-cell" />
          <v-skeleton-loader type="chip" width="90" class="app-skel-cell" />
        </div>
        <div class="rounded-xl border overflow-hidden mrp-table">
          <table class="w-100" style="border-collapse: collapse;">
            <tbody>
              <tr v-for="r in 4" :key="'mrp-init-log-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="(col, cIdx) in logHeaders"
                  :key="'mrp-init-log-c-' + col.key + '-' + r"
                  :class="col.align === 'right' || col.align === 'end' ? 'text-right' : (col.align === 'left' || col.align === 'start' ? 'text-left' : 'text-center')"
                >
                  <div v-if="col.key === 'email'" class="d-flex flex-column ga-1 py-1">
                    <v-skeleton-loader type="text" :width="getLogNameSkeletonWidth(r)" class="app-skel-cell" />
                    <v-skeleton-loader type="text" :width="getLogEmailSkeletonWidth(r)" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="isLogChipCol(col.key)"
                    type="chip"
                    :width="getLogChipWidth(col.key)"
                    height="22"
                    :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="getTextSkeletonWidth(r, cIdx)"
                    :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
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
      <v-row>
        <!-- ==================== LEFT: MAIL SERVER & HTTPS TRANSPORTS CARD ==================== -->
        <v-col cols="12" lg="6">
          <div ref="mailConfigCard" class="h-100">
          <v-card class="mrp-panel-card rounded-xl border h-100 d-flex flex-column" elevation="0">
            <div class="mrp-accent-strip mrp-accent-mail"></div>
            <v-card-text class="pa-5 flex-grow-1 d-flex flex-column">
              <!-- Card Header -->
              <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-4">
                <div class="d-flex align-center ga-3">
                  <div class="mrp-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
                    <v-icon size="22">mdi-email-lock-outline</v-icon>
                  </div>
                  <div>
                    <div class="text-subtitle-1 font-weight-bold text-high-emphasis">{{ $t('mail_config_title') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('mail_config_desc') }}</div>
                  </div>
                </div>
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-chip
                    size="x-small"
                    :color="mailForm.is_active ? 'success' : 'grey'"
                    variant="tonal"
                    class="font-weight-bold"
                    :prepend-icon="mailForm.is_active ? 'mdi-check-circle-outline' : 'mdi-pause-circle-outline'"
                  >
                    {{ mailForm.is_active ? $t('active') : $t('inactive') }}
                  </v-chip>
                  <v-tooltip
                    v-if="mailStatusChipTooltip"
                    :text="mailStatusChipTooltip"
                    location="top"
                    max-width="320"
                  >
                    <template #activator="{ props: tipProps }">
                      <v-chip
                        v-bind="tipProps"
                        size="x-small"
                        :color="isMailConfiguredReady ? 'success' : 'warning'"
                        variant="tonal"
                        class="font-weight-bold"
                        :prepend-icon="isMailConfiguredReady ? 'mdi-check-decagram-outline' : 'mdi-alert-circle-outline'"
                      >
                        {{ isMailConfiguredReady ? $t('mail_configured_ready') : $t('mail_setup_incomplete') }}
                      </v-chip>
                    </template>
                  </v-tooltip>
                  <v-chip
                    v-else
                    size="x-small"
                    :color="isMailConfiguredReady ? 'success' : 'warning'"
                    variant="tonal"
                    class="font-weight-bold"
                    :prepend-icon="isMailConfiguredReady ? 'mdi-check-decagram-outline' : 'mdi-alert-circle-outline'"
                  >
                    {{ isMailConfiguredReady ? $t('mail_configured_ready') : $t('mail_setup_incomplete') }}
                  </v-chip>
                  <v-chip
                    v-if="mailForm.mailer === 'smtp' && mailSetting.has_password"
                    size="x-small"
                    color="#1565C0"
                    variant="tonal"
                    class="font-weight-bold"
                    prepend-icon="mdi-lock-check-outline"
                  >
                    {{ $t('mail_password_stored_badge') }}
                  </v-chip>
                  <v-chip
                    v-if="mailForm.mailer !== 'smtp' && mailSetting.has_api_key"
                    size="x-small"
                    color="#1565C0"
                    variant="tonal"
                    class="font-weight-bold"
                    prepend-icon="mdi-shield-key-outline"
                  >
                    {{ $t('mail_api_key_stored_badge') }}
                  </v-chip>
                </div>
              </div>

              <!-- Mail Transport & Configuration Form -->
              <v-form @submit.prevent="saveMailSettings">
                <!-- Delivery Method / Transport Selector -->
                <div class="mb-3">
                  <div class="d-flex align-center ga-1 mb-2">
                    <v-icon size="15" color="#AD1457">mdi-transit-connection-variant</v-icon>
                    <span class="text-caption font-weight-bold text-medium-emphasis">{{ $t('mail_transport_mode') }}</span>
                  </div>
                  <div class="mrp-transport-grid" role="radiogroup" :aria-label="$t('mail_transport_mode')">
                    <button
                      v-for="opt in transportOptions"
                      :key="opt.value"
                      type="button"
                      role="radio"
                      :aria-checked="mailForm.mailer === opt.value"
                      class="mrp-transport-pill"
                      :class="{
                        'is-active': mailForm.mailer === opt.value,
                        'is-https': opt.isHttps,
                      }"
                      @click="selectTransport(opt.value)"
                    >
                      <div class="mrp-transport-pill-icon">
                        <v-icon size="16">{{ opt.icon }}</v-icon>
                      </div>
                      <span class="mrp-transport-pill-label">{{ opt.label }}</span>
                      <v-icon
                        v-if="mailForm.mailer === opt.value"
                        size="16"
                        :color="opt.isHttps ? '#1565C0' : '#AD1457'"
                        class="flex-shrink-0"
                      >
                        mdi-check-circle
                      </v-icon>
                    </button>
                  </div>
                </div>

                <!-- ==================== SMTP TRANSPORT FIELDS ==================== -->
                <template v-if="mailForm.mailer === 'smtp' || mailForm.mailer === 'log'">
                  <v-row dense>
                    <v-col cols="12" sm="5">
                      <v-text-field
                        v-model="mailForm.host"
                        :label="$t('mail_host')"
                        placeholder="smtp.gmail.com"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-server-network"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="5" sm="3">
                      <v-text-field
                        v-model.number="mailForm.port"
                        :label="$t('mail_port')"
                        placeholder="587"
                        type="number"
                        min="1"
                        max="65535"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-ethernet"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="7" sm="4">
                      <v-select
                        v-model="mailForm.encryption"
                        :items="encryptionOptions"
                        item-title="title"
                        item-value="value"
                        :label="$t('mail_encryption')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-shield-key-outline"
                        hide-details="auto"
                        class="mb-2"
                      >
                        <template #selection="{ item }">
                          <span class="text-body-2 font-weight-medium text-no-wrap">{{ item.raw?.short || item.title }}</span>
                        </template>
                      </v-select>
                    </v-col>

                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="mailForm.username"
                        :label="$t('mail_username')"
                        placeholder="bachirvillamar@gmail.com"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-account-key-outline"
                        autocomplete="off"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="mailForm.password"
                        :label="$t('mail_password')"
                        :type="showPassword ? 'text' : 'password'"
                        :placeholder="mailSetting.has_password ? '••••••••••••••••' : ''"
                        :hint="mailSetting.has_password ? $t('mail_password_stored_hint') : ''"
                        persistent-hint
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-key-variant"
                        :append-inner-icon="showPassword ? 'mdi-eye-off-outline' : 'mdi-eye-outline'"
                        autocomplete="new-password"
                        hide-details="auto"
                        class="mb-2"
                        @click:append-inner="showPassword = !showPassword"
                      ></v-text-field>
                    </v-col>
                  </v-row>
                </template>

                <!-- ==================== GMAIL HTTPS BRIDGE (GOOGLE APPS SCRIPT — PORT 443) ==================== -->
                <template v-else-if="mailForm.mailer === 'google_script'">
                  <div class="mrp-bridge-card rounded-xl pa-3 mb-3">
                    <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-2">
                      <div class="d-flex align-center ga-2">
                        <div class="mrp-bridge-icon">
                          <v-icon size="18" color="#1565C0">mdi-google</v-icon>
                        </div>
                        <span class="text-caption font-weight-bold text-high-emphasis">
                          {{ $t('gmail_https_bridge_title') }}
                        </span>
                      </div>
                      <v-btn
                        type="button"
                        size="x-small"
                        color="#1565C0"
                        variant="flat"
                        rounded
                        class="text-none font-weight-bold text-white mrp-pressable"
                        prepend-icon="mdi-script-text-outline"
                        @click="openAppsScriptDialog"
                      >
                        {{ $t('gmail_https_bridge_setup_btn') }}
                      </v-btn>
                    </div>
                    <div class="text-caption text-medium-emphasis" style="line-height: 1.48;">
                      {{ $t('gmail_https_bridge_desc') }}
                    </div>
                  </div>

                  <v-row dense>
                    <v-col cols="12">
                      <v-text-field
                        v-model="mailForm.webhook_url"
                        :label="$t('mail_webhook_url')"
                        :placeholder="$t('mail_webhook_url_placeholder')"
                        type="url"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-webhook"
                        :error-messages="webhookUrlError"
                        autocomplete="off"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="12">
                      <v-text-field
                        v-model="mailForm.api_key"
                        :label="$t('mail_script_secret')"
                        :type="showApiKey ? 'text' : 'password'"
                        :placeholder="mailSetting.has_api_key ? '••••••••••••••••' : ''"
                        :hint="mailSetting.has_api_key ? $t('mail_api_key_stored_hint') : ''"
                        persistent-hint
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-shield-key-outline"
                        autocomplete="new-password"
                        hide-details="auto"
                        class="mb-2"
                      >
                        <template #append-inner>
                          <div class="d-flex align-center ga-1">
                            <v-tooltip :text="$t('mail_generate_secret')" location="top">
                              <template #activator="{ props: tipProps }">
                                <v-btn
                                  v-bind="tipProps"
                                  type="button"
                                  icon
                                  size="24"
                                  variant="tonal"
                                  color="#1565C0"
                                  :aria-label="$t('mail_generate_secret')"
                                  @click.stop="generateScriptSecret"
                                >
                                  <v-icon size="15">mdi-key-plus</v-icon>
                                </v-btn>
                              </template>
                            </v-tooltip>
                            <v-btn
                              type="button"
                              icon
                              size="24"
                              variant="text"
                              color="#AD1457"
                              @click.stop="showApiKey = !showApiKey"
                            >
                              <v-icon size="16">{{ showApiKey ? 'mdi-eye-off-outline' : 'mdi-eye-outline' }}</v-icon>
                            </v-btn>
                          </div>
                        </template>
                      </v-text-field>
                    </v-col>
                  </v-row>
                </template>

                <!-- ==================== BREVO / RESEND HTTPS API (PORT 443) ==================== -->
                <template v-else-if="mailForm.mailer === 'brevo' || mailForm.mailer === 'resend'">
                  <v-row dense>
                    <v-col cols="12">
                      <v-text-field
                        v-model="mailForm.api_key"
                        :label="$t('mail_api_key')"
                        :type="showApiKey ? 'text' : 'password'"
                        :placeholder="mailSetting.has_api_key ? '••••••••••••••••' : ''"
                        :hint="mailSetting.has_api_key ? $t('mail_api_key_stored_hint') : ''"
                        persistent-hint
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#AD1457"
                        prepend-inner-icon="mdi-key-chain-variant"
                        :append-inner-icon="showApiKey ? 'mdi-eye-off-outline' : 'mdi-eye-outline'"
                        autocomplete="new-password"
                        hide-details="auto"
                        class="mb-2"
                        @click:append-inner="showApiKey = !showApiKey"
                      ></v-text-field>
                    </v-col>
                  </v-row>
                </template>

                <!-- ==================== COMMON SENDER, APP BASE URL & EXPIRY FIELDS ==================== -->
                <v-row dense>
                  <v-col cols="12" sm="6">
                    <v-text-field
                      v-model="mailForm.from_address"
                      :label="$t('mail_from_address')"
                      placeholder="bachirvillamar@gmail.com"
                      type="email"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#AD1457"
                      prepend-inner-icon="mdi-email-send-outline"
                      hide-details="auto"
                      class="mb-2"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="12" sm="6">
                    <v-text-field
                      v-model="mailForm.from_name"
                      :label="$t('mail_from_name')"
                      placeholder="Jupiter ERP — Villamar"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#AD1457"
                      prepend-inner-icon="mdi-badge-account-horizontal-outline"
                      hide-details="auto"
                      class="mb-2"
                    ></v-text-field>
                  </v-col>

                  <v-col cols="12">
                    <v-text-field
                      v-model="mailForm.app_base_url"
                      :label="$t('mail_app_base_url')"
                      :placeholder="defaultAppOrigin"
                      :hint="$t('mail_app_base_url_hint')"
                      persistent-hint
                      type="url"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#AD1457"
                      prepend-inner-icon="mdi-web"
                      hide-details="auto"
                      class="mb-2"
                    ></v-text-field>
                  </v-col>

                  <v-col cols="12" sm="6">
                    <v-text-field
                      v-model.number="mailForm.reset_expire_minutes"
                      :label="$t('mail_reset_expire_minutes')"
                      type="number"
                      min="5"
                      max="1440"
                      :suffix="$t('ai_unit_minutes_short')"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#AD1457"
                      prepend-inner-icon="mdi-timer-sand"
                      hide-details="auto"
                      class="mb-2"
                    ></v-text-field>
                  </v-col>
                  <v-col cols="12" sm="6" class="d-flex align-center">
                    <v-switch
                      v-model="mailForm.is_active"
                      :label="$t('mail_active_toggle')"
                      color="#AD1457"
                      density="compact"
                      inset
                      hide-details
                      class="ml-1"
                    ></v-switch>
                  </v-col>
                </v-row>

                <!-- Gmail SMTP App Password Guidance Alert (SMTP mode only) -->
                <v-alert
                  v-if="mailForm.mailer === 'smtp' || mailForm.mailer === 'log'"
                  variant="tonal"
                  color="#1565C0"
                  rounded="lg"
                  density="compact"
                  icon="mdi-google"
                  class="mt-2 mb-3 mrp-gmail-alert"
                >
                  <div class="text-caption font-weight-bold mb-1">{{ $t('gmail_smtp_hint_title') }}</div>
                  <div class="text-caption" style="line-height: 1.45;">{{ $t('gmail_smtp_hint_body') }}</div>
                </v-alert>

                <!-- Save, Preview & Network Diagnostics Buttons -->
                <div class="d-flex align-center flex-wrap ga-2 mt-2 mb-4">
                  <v-btn
                    type="submit"
                    color="#AD1457"
                    variant="flat"
                    rounded
                    class="text-none font-weight-bold mrp-primary-btn mrp-pressable"
                    prepend-icon="mdi-content-save-check-outline"
                    :loading="savingMail"
                    :disabled="!mailFormValid"
                  >
                    {{ $t('save_mail_settings') }}
                  </v-btn>

                  <v-btn
                    type="button"
                    color="#1565C0"
                    variant="tonal"
                    rounded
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
                    rounded
                    class="text-none font-weight-bold mrp-pressable"
                    prepend-icon="mdi-lan-check"
                    :loading="diagnosingNetwork"
                    @click="runNetworkDiagnostics"
                  >
                    {{ $t('mail_diagnose_btn') }}
                  </v-btn>
                </div>
              </v-form>

              <!-- ==================== LIVE NETWORK & PORT DIAGNOSTICS RESULTS ==================== -->
              <v-expand-transition>
                <div v-if="diagnosingNetwork || diagnoseResult" class="mrp-diag-box rounded-xl pa-3 mb-4">
                  <div class="d-flex align-center justify-space-between ga-2 mb-2">
                    <div class="d-flex align-center ga-2">
                      <v-icon size="16" color="#1565C0">mdi-lan-connect</v-icon>
                      <span class="text-caption font-weight-bold text-high-emphasis">{{ $t('mail_diagnose_title') }}</span>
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
                    <div class="text-caption text-medium-emphasis">{{ $t('mail_diagnose_running') }}</div>
                  </div>

                  <template v-else-if="diagnoseResult">
                    <div class="d-flex flex-wrap ga-2 mb-2">
                      <v-tooltip
                        v-for="chk in diagnoseResult.checks || []"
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

                    <div v-if="diagnoseResult.summary" class="text-caption text-medium-emphasis mb-2" style="line-height: 1.45;">
                      {{ diagnoseResult.summary }}
                    </div>

                    <!-- Prominent Firewall-Blocked Callout when SMTP is blocked (only suggest switching if not already on google_script) -->
                    <v-alert
                      v-if="!diagnoseResult.smtp_reachable && diagnoseResult.https_reachable && mailForm.mailer !== 'google_script'"
                      color="warning"
                      variant="tonal"
                      rounded="lg"
                      density="compact"
                      icon="mdi-shield-alert-outline"
                      class="mt-2"
                    >
                      <div class="text-caption font-weight-bold mb-1">
                        {{ $t('mail_smtp_blocked_banner_title') }}
                      </div>
                      <div class="text-caption mb-2" style="line-height: 1.45;">
                        {{ $t('mail_smtp_blocked_banner_body') }}
                      </div>
                      <v-btn
                        type="button"
                        size="small"
                        color="#1565C0"
                        variant="flat"
                        rounded
                        class="text-none font-weight-bold text-white mrp-pressable"
                        prepend-icon="mdi-google"
                        @click="switchToGmailHttpsBridge"
                      >
                        {{ $t('switch_to_gmail_https_bridge') }}
                      </v-btn>
                    </v-alert>
                  </template>
                </div>
              </v-expand-transition>

              <v-divider class="mb-4"></v-divider>

              <!-- Inline Test Email & Diagnostics Strip -->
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

                <v-expand-transition>
                  <div
                    v-if="hasUnsavedMailChanges"
                    class="mrp-unsaved-note d-flex align-center ga-2 text-caption px-3 py-1 rounded-lg mb-2"
                  >
                    <v-icon size="15" color="warning" class="flex-shrink-0">mdi-content-save-alert-outline</v-icon>
                    <span class="font-weight-medium" style="line-height: 1.35;">{{ $t('mail_unsaved_changes_hint') }}</span>
                  </div>
                </v-expand-transition>

                <div class="d-flex align-center flex-wrap flex-sm-nowrap ga-2">
                  <v-text-field
                    v-model="testRecipient"
                    :label="$t('test_email_recipient')"
                    type="email"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#AD1457"
                    prepend-inner-icon="mdi-email-fast-outline"
                    hide-details
                    class="flex-grow-1"
                  ></v-text-field>

                  <v-btn
                    color="#1565C0"
                    variant="flat"
                    rounded
                    class="text-none font-weight-bold text-white flex-shrink-0 mrp-pressable"
                    :prepend-icon="hasUnsavedMailChanges ? 'mdi-content-save-move-outline' : 'mdi-send-check-outline'"
                    :loading="testingMail || savingMail"
                    :disabled="!testRecipient || !testRecipient.trim()"
                    @click="sendTestEmail"
                  >
                    {{ hasUnsavedMailChanges ? $t('mail_save_and_test') : $t('send_test_email') }}
                  </v-btn>
                </div>

                <!-- Inline Diagnostic Banner -->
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
                      <div v-if="activeDiagnostic.needsAppsScriptSetup" class="mt-2">
                        <v-btn
                          type="button"
                          size="small"
                          color="#1565C0"
                          variant="flat"
                          rounded
                          class="text-none font-weight-bold text-white mrp-pressable"
                          prepend-icon="mdi-script-text-outline"
                          @click="openAppsScriptDialog"
                        >
                          {{ $t('gmail_https_bridge_setup_btn') }}
                        </v-btn>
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
                        class="text-caption mt-2 pa-3 rounded-lg mrp-blocked-callout"
                      >
                        <div class="d-flex align-center ga-1 font-weight-bold mb-1">
                          <v-icon size="15" color="warning">mdi-shield-alert-outline</v-icon>
                          <span>{{ $t('mail_smtp_blocked_banner_title') }}</span>
                        </div>
                        <div class="mb-2" style="line-height: 1.45;">
                          {{ $t('mail_smtp_blocked_banner_body') }}
                        </div>
                        <v-btn
                          type="button"
                          size="small"
                          color="#1565C0"
                          variant="flat"
                          rounded
                          class="text-none font-weight-bold text-white mrp-pressable"
                          prepend-icon="mdi-google"
                          @click="switchToGmailHttpsBridge"
                        >
                          {{ $t('switch_to_gmail_https_bridge') }}
                        </v-btn>
                      </div>
                    </v-alert>
                  </div>
                </v-expand-transition>
              </div>
            </v-card-text>
          </v-card>
          </div>
        </v-col>

        <!-- ==================== RIGHT: ACCOUNT RECOVERY & RESEND MAIL CARD ==================== -->
        <v-col cols="12" lg="6">
          <v-card class="mrp-panel-card rounded-xl border h-100 d-flex flex-column" elevation="0">
            <div class="mrp-accent-strip mrp-accent-urm"></div>
            <v-card-text class="pa-5 flex-grow-1 d-flex flex-column">
              <!-- Card Header -->
              <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-3">
                  <div class="mrp-icon-badge" style="background: rgba(173, 20, 87, 0.12); color: #AD1457;">
                    <v-icon size="22">mdi-account-key-outline</v-icon>
                  </div>
                  <div>
                    <div class="text-subtitle-1 font-weight-bold text-high-emphasis">{{ $t('user_recovery_center_title') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('user_recovery_center_desc') }}</div>
                  </div>
                </div>
                <v-btn
                  icon
                  size="small"
                  variant="tonal"
                  color="#AD1457"
                  :loading="loading"
                  :title="$t('refresh')"
                  @click="fetchMailSettings(true)"
                >
                  <v-icon size="18">mdi-refresh</v-icon>
                </v-btn>
              </div>

              <!-- Search + Email Language Picker Toolbar -->
              <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3">
                <div class="mrp-search-wrap flex-grow-1">
                  <v-icon size="16" color="#AD1457" style="opacity: 0.75;">mdi-magnify</v-icon>
                  <input
                    v-model="userSearch"
                    type="text"
                    class="mrp-search-input"
                    :placeholder="$t('search_users')"
                    spellcheck="false"
                  />
                  <v-btn
                    v-if="userSearch"
                    icon
                    size="20"
                    variant="text"
                    @click="userSearch = ''"
                  >
                    <v-icon size="12">mdi-close</v-icon>
                  </v-btn>
                </div>

                <div class="d-flex align-center ga-1 flex-shrink-0">
                  <span class="text-caption text-medium-emphasis mr-1 d-none d-sm-inline">{{ $t('email_language') }}:</span>
                  <div class="mrp-lang-pills">
                    <button
                      v-for="lang in localeOptions"
                      :key="lang.value"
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

              <!-- Recovery Alert inside Account Recovery Center (SMTP blocked, unconfigured transport, or Gmail App Password hint) -->
              <v-expand-transition>
                <v-alert
                  v-if="recoveryBlockedAlert"
                  color="warning"
                  variant="tonal"
                  rounded="xl"
                  density="compact"
                  :icon="recoveryBlockedAlert.icon || 'mdi-shield-alert-outline'"
                  closable
                  class="mb-3"
                  @click:close="recoveryBlockedAlert = null"
                >
                  <div class="text-caption font-weight-bold mb-1">
                    {{ recoveryBlockedAlert.title || $t('mail_smtp_blocked_banner_title') }}
                  </div>
                  <div class="text-caption mb-2" style="line-height: 1.45; word-break: break-word;">
                    {{ recoveryBlockedAlert.body || $t('mail_smtp_blocked_banner_body') }}
                  </div>
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-btn
                      v-if="recoveryBlockedAlert.user"
                      type="button"
                      size="small"
                      color="#AD1457"
                      variant="flat"
                      rounded
                      class="text-none font-weight-bold text-white mrp-pressable"
                      prepend-icon="mdi-link-variant-plus"
                      :loading="generatingLinkUserId === recoveryBlockedAlert.user.id"
                      @click="generateManualResetLink(recoveryBlockedAlert.user)"
                    >
                      {{ $t('generate_reset_link') }}
                    </v-btn>
                    <v-btn
                      type="button"
                      size="small"
                      color="#1565C0"
                      variant="tonal"
                      rounded
                      class="text-none font-weight-bold mrp-pressable"
                      prepend-icon="mdi-google"
                      @click="switchToGmailHttpsBridge"
                    >
                      {{ $t('switch_to_gmail_https_bridge') }}
                    </v-btn>
                  </div>
                </v-alert>
              </v-expand-transition>

              <!-- Scrollable User List -->
              <div class="mrp-user-list rounded-xl border flex-grow-1">
                <template v-if="filteredUsers.length > 0">
                  <div
                    v-for="u in filteredUsers"
                    :key="u.id"
                    class="mrp-user-row pa-3 d-flex align-center justify-space-between flex-wrap ga-2"
                  >
                    <div class="d-flex align-center ga-3" style="min-width: 0; flex: 1 1 200px;">
                      <v-avatar size="36" :color="u.role?.is_super_admin ? 'rgba(173, 20, 87, 0.14)' : 'rgba(21, 101, 192, 0.12)'">
                        <span
                          class="text-caption font-weight-bold"
                          :style="{ color: u.role?.is_super_admin ? '#AD1457' : '#1565C0' }"
                        >
                          {{ (u.name || 'U').charAt(0).toUpperCase() }}
                        </span>
                      </v-avatar>
                      <div style="min-width: 0;">
                        <div class="d-flex align-center flex-wrap ga-1">
                          <span class="text-body-2 font-weight-bold text-high-emphasis text-truncate">{{ u.name }}</span>
                          <v-chip
                            size="x-small"
                            :color="u.role?.is_super_admin ? '#AD1457' : '#1565C0'"
                            variant="tonal"
                            class="font-weight-medium"
                          >
                            <v-icon v-if="u.role?.is_super_admin" start size="11">mdi-crown</v-icon>
                            {{ u.role?.name || '-' }}
                          </v-chip>
                          <v-chip
                            v-if="!u.is_active"
                            size="x-small"
                            color="error"
                            variant="tonal"
                            class="font-weight-medium"
                          >
                            {{ $t('disabled') }}
                          </v-chip>
                        </div>
                        <div class="text-caption text-medium-emphasis text-truncate">{{ u.email }}</div>
                      </div>
                    </div>

                    <!-- Last Recovery Status + Dispatch CTA -->
                    <div class="d-flex align-center ga-2 flex-wrap justify-end">
                      <div class="text-right">
                        <v-tooltip
                          v-if="getUserRecoveryInfo(u).error_message"
                          :text="getUserRecoveryInfo(u).error_message"
                          location="top"
                          max-width="320"
                        >
                          <template #activator="{ props: tipProps }">
                            <v-chip
                              v-bind="tipProps"
                              size="x-small"
                              :color="statusChipMeta(getUserRecoveryInfo(u).effectiveStatus).color"
                              variant="tonal"
                              class="font-weight-bold"
                              :prepend-icon="statusChipMeta(getUserRecoveryInfo(u).effectiveStatus).icon"
                            >
                              {{ statusChipMeta(getUserRecoveryInfo(u).effectiveStatus).label }}
                            </v-chip>
                          </template>
                        </v-tooltip>
                        <v-chip
                          v-else
                          size="x-small"
                          :color="statusChipMeta(getUserRecoveryInfo(u).effectiveStatus).color"
                          variant="tonal"
                          class="font-weight-bold"
                          :prepend-icon="statusChipMeta(getUserRecoveryInfo(u).effectiveStatus).icon"
                        >
                          {{ statusChipMeta(getUserRecoveryInfo(u).effectiveStatus).label }}
                        </v-chip>
                        <div
                          v-if="getUserRecoveryInfo(u).timestamp"
                          class="text-caption text-medium-emphasis"
                          style="font-size: 10.5px !important;"
                        >
                          {{ formatDateTime(getUserRecoveryInfo(u).timestamp) }}
                        </div>
                      </div>

                      <div class="d-flex align-center ga-1">
                        <v-tooltip :text="$t('generate_reset_link')" location="top">
                          <template #activator="{ props: tipProps }">
                            <v-btn
                              v-bind="tipProps"
                              icon
                              size="small"
                              variant="tonal"
                              color="#00838F"
                              rounded
                              class="mrp-pressable"
                              :aria-label="$t('generate_reset_link')"
                              :disabled="!u.is_active"
                              :loading="generatingLinkUserId === u.id"
                              @click="generateManualResetLink(u)"
                            >
                              <v-icon size="17">mdi-link-variant-plus</v-icon>
                            </v-btn>
                          </template>
                        </v-tooltip>

                        <v-btn
                          size="small"
                          variant="tonal"
                          color="#1565C0"
                          rounded
                          class="text-none font-weight-bold mrp-pressable"
                          prepend-icon="mdi-email-fast-outline"
                          :disabled="!u.is_active"
                          :loading="dispatchingUserId === u.id"
                          @click="openConfirmDialog(u)"
                        >
                          {{ getUserRecoveryInfo(u).hasHistory ? $t('resend_recovery_email') : $t('send_recovery_email') }}
                        </v-btn>
                      </div>
                    </div>
                  </div>
                </template>
                <TableEmptyState
                  v-else
                  icon="mdi-account-search-outline"
                  color="#AD1457"
                  :title="$t('no_data')"
                  :has-filters="Boolean(userSearch.trim())"
                  :clear-filters-label="$t('clear_filters')"
                  @clear-filters="userSearch = ''"
                />
              </div>
            </v-card-text>
          </v-card>
        </v-col>
      </v-row>

      <!-- ==================== BOTTOM: RECOVERY DISPATCH HISTORY TABLE ==================== -->
      <v-card class="mrp-panel-card rounded-xl border mt-4" elevation="0">
        <v-card-text class="pa-5">
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
            <div class="d-flex align-center ga-3">
              <div class="mrp-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
                <v-icon size="20">mdi-history</v-icon>
              </div>
              <div class="d-flex align-center ga-2">
                <span class="text-subtitle-1 font-weight-bold text-high-emphasis">{{ $t('recovery_audit_log_title') }}</span>
                <v-chip size="x-small" color="#1565C0" variant="tonal" class="font-weight-bold">
                  {{ filteredLogs.length }}
                </v-chip>
              </div>
            </div>

            <!-- Status Filter Chips + Refresh -->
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
            </div>
          </div>

          <v-data-table
            :headers="logHeaders"
            :items="filteredLogs"
            :loading="loading ? '#AD1457' : false"
            :items-per-page="10"
            density="compact"
            class="rounded-xl border mrp-table param-table"
            hover
          >
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'mrp-log-skel-' + r" class="app-skeleton-table-row">
                <td
                  v-for="(col, cIdx) in logHeaders"
                  :key="'mrp-log-c-' + col.key + '-' + r"
                  :class="col.align === 'right' || col.align === 'end' ? 'text-right' : (col.align === 'left' || col.align === 'start' ? 'text-left' : 'text-center')"
                  :style="col.width ? { width: col.width, minWidth: col.minWidth || col.width } : {}"
                >
                  <div v-if="col.key === 'email'" class="d-flex flex-column ga-1 py-1">
                    <v-skeleton-loader type="text" :width="getLogNameSkeletonWidth(r)" class="app-skel-cell" />
                    <v-skeleton-loader type="text" :width="getLogEmailSkeletonWidth(r)" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="isLogChipCol(col.key)"
                    type="chip"
                    :width="getLogChipWidth(col.key)"
                    height="22"
                    :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="getTextSkeletonWidth(r, cIdx)"
                    :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
                  />
                </td>
              </tr>
            </template>
            <template #[`item.email`]="{ item }">
              <div class="py-1">
                <div class="text-body-2 font-weight-bold text-high-emphasis">
                  {{ item.user?.name || resolveUserName(item.user_id, item.email) }}
                </div>
                <div class="text-caption text-medium-emphasis">{{ item.email }}</div>
              </div>
            </template>

            <template #[`item.initiator`]="{ item }">
              <span class="text-body-2">
                {{ item.initiator?.name || (item.channel === 'self_request' ? $t('recovery_channel_self') : $t('system')) }}
              </span>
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

            <template #[`item.status`]="{ item }">
              <div class="d-inline-flex align-center ga-1">
                <v-chip
                  size="x-small"
                  :color="statusChipMeta(resolveLogEffectiveStatus(item)).color"
                  variant="tonal"
                  class="font-weight-bold"
                  :prepend-icon="statusChipMeta(resolveLogEffectiveStatus(item)).icon"
                >
                  {{ statusChipMeta(resolveLogEffectiveStatus(item)).label }}
                </v-chip>
                <v-tooltip v-if="item.error_message" :text="item.error_message" location="top" max-width="340">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="22"
                      variant="text"
                      color="error"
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

            <template #[`item.created_at`]="{ item }">
              <span class="text-caption text-medium-emphasis">
                {{ item.created_at ? formatDateTime(item.created_at) : '-' }}
              </span>
            </template>

            <template #no-data>
              <TableEmptyState
                icon="mdi-email-outline"
                color="#1565C0"
                :title="$t('no_data')"
                :has-filters="logStatusFilter !== 'all'"
                :clear-filters-label="$t('clear_filters')"
                @clear-filters="logStatusFilter = 'all'"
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
            <v-btn
              icon
              size="x-small"
              :variant="previewViewport === 'desktop' ? 'flat' : 'tonal'"
              color="#1565C0"
              @click="previewViewport = 'desktop'"
            >
              <v-icon size="16">mdi-monitor</v-icon>
            </v-btn>
            <v-btn
              icon
              size="x-small"
              :variant="previewViewport === 'mobile' ? 'flat' : 'tonal'"
              color="#1565C0"
              @click="previewViewport = 'mobile'"
            >
              <v-icon size="16">mdi-cellphone</v-icon>
            </v-btn>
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
          <v-btn variant="tonal" color="#1565C0" rounded class="text-none font-weight-bold" @click="previewDialog = false">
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
            rounded
            color="#AD1457"
            prepend-inner-icon="mdi-translate"
            hide-details
          ></v-select>
        </v-card-text>

        <v-card-actions class="pa-5 pt-0">
          <v-spacer></v-spacer>
          <v-btn variant="text" rounded class="text-none" @click="confirmDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#1565C0"
            variant="flat"
            rounded
            class="text-none font-weight-bold text-white"
            prepend-icon="mdi-email-fast-outline"
            :loading="dispatchingUserId !== null"
            @click="confirmDispatchRecovery"
          >
            {{ confirmUser && getUserRecoveryInfo(confirmUser).hasHistory ? $t('resend_recovery_email') : $t('send_recovery_email') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ==================== SETUP GMAIL APPS SCRIPT MODAL ==================== -->
    <v-dialog v-model="appsScriptDialog" max-width="680" scrollable :retain-focus="false">
      <v-card class="rounded-xl">
        <div class="mrp-dialog-header">
          <v-icon size="22" color="white" class="mr-2">mdi-google</v-icon>
          <span>{{ $t('gmail_https_bridge_modal_title') }}</span>
          <v-spacer></v-spacer>
          <v-btn icon variant="text" color="white" size="small" @click="appsScriptDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>

        <v-card-text class="pa-5">
          <v-alert
            v-if="mailSetting.has_api_key && !String(mailForm.api_key || '').trim()"
            variant="tonal"
            color="#1565C0"
            rounded="lg"
            density="compact"
            icon="mdi-shield-key-outline"
            class="mb-4"
          >
            <div class="text-caption" style="line-height: 1.45;">
              {{ $t('mail_existing_secret_notice') }}
            </div>
          </v-alert>

          <!-- 3-Step Setup Instructions -->
          <div class="d-flex flex-column ga-3 mb-4">
            <div class="mrp-step-row d-flex align-start ga-3">
              <div class="mrp-step-badge">1</div>
              <div class="flex-grow-1">
                <div class="text-body-2 text-high-emphasis" style="line-height: 1.5;">
                  {{ $t('gmail_https_bridge_step_1') }}
                </div>
                <v-btn
                  href="https://script.google.com"
                  target="_blank"
                  rel="noopener noreferrer"
                  size="x-small"
                  color="#1565C0"
                  variant="tonal"
                  rounded
                  class="text-none font-weight-bold mt-2"
                  prepend-icon="mdi-open-in-new"
                >
                  script.google.com
                </v-btn>
              </div>
            </div>

            <div class="mrp-step-row d-flex align-start ga-3">
              <div class="mrp-step-badge">2</div>
              <div class="flex-grow-1 text-body-2 text-high-emphasis" style="line-height: 1.5;">
                {{ $t('gmail_https_bridge_step_2') }}
              </div>
            </div>

            <div class="mrp-step-row d-flex align-start ga-3">
              <div class="mrp-step-badge">3</div>
              <div class="flex-grow-1 text-body-2 text-high-emphasis" style="line-height: 1.5;">
                {{ $t('gmail_https_bridge_step_3') }}
              </div>
            </div>
          </div>

          <v-alert
            color="warning"
            variant="tonal"
            density="compact"
            rounded="lg"
            icon="mdi-account-group-outline"
            class="mb-4 text-caption"
          >
            {{ $t('mail_apps_script_access_warning') }}
          </v-alert>

          <!-- Ready-to-Copy Apps Script Code Box -->
          <div class="mrp-code-box rounded-xl border overflow-hidden">
            <div class="mrp-code-toolbar px-3 py-2 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
              <div class="d-flex align-center ga-2">
                <v-icon size="16" color="#1565C0">mdi-code-braces</v-icon>
                <span class="text-caption font-weight-bold text-high-emphasis">Code.gs</span>
              </div>
              <div class="d-flex align-center ga-2">
                <v-btn
                  type="button"
                  size="x-small"
                  color="#AD1457"
                  variant="tonal"
                  rounded
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-key-plus"
                  @click="generateScriptSecret"
                >
                  {{ $t('mail_generate_secret') }}
                </v-btn>
                <v-btn
                  type="button"
                  size="x-small"
                  :color="copiedAppsScript ? 'success' : '#1565C0'"
                  variant="flat"
                  rounded
                  class="text-none font-weight-bold text-white"
                  :prepend-icon="copiedAppsScript ? 'mdi-check-circle' : 'mdi-content-copy'"
                  @click="copyAppsScriptCode"
                >
                  {{ copiedAppsScript ? $t('apps_script_copied') : $t('copy_apps_script') }}
                </v-btn>
              </div>
            </div>
            <pre class="mrp-code-pre pa-3"><code>{{ appsScriptCode }}</code></pre>
          </div>
        </v-card-text>

        <v-card-actions class="pa-5 pt-0">
          <v-spacer></v-spacer>
          <v-btn variant="tonal" color="#1565C0" rounded class="text-none font-weight-bold" @click="appsScriptDialog = false">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ==================== MANUAL RECOVERY LINK MODAL ==================== -->
    <v-dialog v-model="manualLinkDialog" max-width="560" :retain-focus="false">
      <v-card class="rounded-xl">
        <div class="mrp-dialog-header">
          <v-icon size="20" color="white" class="mr-2">mdi-link-variant-plus</v-icon>
          <span>{{ $t('manual_reset_link_modal_title') }}</span>
          <v-spacer></v-spacer>
          <v-btn icon variant="text" color="white" size="small" @click="manualLinkDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>

        <v-card-text v-if="manualLinkData" class="pa-5">
          <!-- User Badge + Single-Use Expiry Chip -->
          <div class="mrp-manual-user-bar rounded-xl pa-3 mb-4 d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-3" style="min-width: 0;">
              <v-avatar size="38" color="rgba(173, 20, 87, 0.14)">
                <span class="text-subtitle-2 font-weight-bold" style="color: #AD1457;">
                  {{ (manualLinkData.user?.name || 'U').charAt(0).toUpperCase() }}
                </span>
              </v-avatar>
              <div style="min-width: 0;">
                <div class="text-body-2 font-weight-bold text-high-emphasis text-truncate">
                  {{ manualLinkData.user?.name || '-' }}
                </div>
                <div class="text-caption text-medium-emphasis text-truncate">
                  {{ manualLinkData.user?.email || '-' }}
                </div>
              </div>
            </div>
            <v-chip
              size="small"
              color="#1565C0"
              variant="tonal"
              class="font-weight-bold"
              prepend-icon="mdi-timer-sand"
            >
              {{ $t('reset_link_expires_in', { minutes: manualLinkData.expire_minutes }) }}
            </v-chip>
          </div>

          <p class="text-body-2 text-medium-emphasis mb-3" style="line-height: 1.5;">
            {{ $t('manual_reset_link_modal_desc', { name: manualLinkData.user?.name || '', email: manualLinkData.user?.email || '' }) }}
          </p>

          <!-- Read-only Selectable Reset URL Box -->
          <v-textarea
            :model-value="manualLinkData.reset_url"
            readonly
            rows="2"
            auto-grow
            variant="outlined"
            density="compact"
            rounded
            color="#1565C0"
            prepend-inner-icon="mdi-link-lock"
            hide-details
            class="mrp-url-textarea mb-4"
            @focus="$event.target.select()"
          ></v-textarea>

          <!-- Action Buttons: Copy & WhatsApp Share -->
          <div class="d-flex align-center flex-wrap ga-2">
            <v-btn
              type="button"
              :color="copiedResetLink ? 'success' : '#1565C0'"
              variant="flat"
              rounded
              class="text-none font-weight-bold text-white flex-grow-1 mrp-pressable"
              :prepend-icon="copiedResetLink ? 'mdi-check-circle' : 'mdi-content-copy'"
              @click="copyManualResetLink"
            >
              {{ copiedResetLink ? $t('reset_link_copied') : $t('copy_reset_link') }}
            </v-btn>

            <v-btn
              :href="manualLinkWhatsAppHref"
              target="_blank"
              rel="noopener noreferrer"
              variant="flat"
              rounded
              class="text-none font-weight-bold flex-grow-1 mrp-whatsapp-btn mrp-pressable"
              prepend-icon="mdi-whatsapp"
            >
              {{ $t('share_link_via_whatsapp') }}
            </v-btn>
          </div>
        </v-card-text>

        <v-card-actions class="pa-5 pt-0">
          <v-spacer></v-spacer>
          <v-btn variant="text" rounded class="text-none" @click="manualLinkDialog = false">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ==================== LOG ERROR DETAIL DIALOG ==================== -->
    <v-dialog v-model="errorDetailDialog" max-width="520" :retain-focus="false">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 pb-2 d-flex align-center ga-2">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('recovery_status_failed') }} — {{ $t('details') }}</span>
          <v-spacer></v-spacer>
          <v-btn icon variant="text" size="small" @click="errorDetailDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>
        <v-card-text class="pa-4 pt-2">
          <div v-if="errorDetailLog" class="mb-3 text-caption text-medium-emphasis">
            <strong>{{ errorDetailLog.email }}</strong> • {{ formatDateTime(errorDetailLog.created_at) }}
          </div>
          <pre class="mrp-error-pre pa-3 rounded-lg">{{ errorDetailLog?.error_message || '-' }}</pre>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-btn
            size="small"
            variant="tonal"
            color="#1565C0"
            rounded
            class="text-none"
            :prepend-icon="copiedError ? 'mdi-check' : 'mdi-content-copy'"
            @click="copyErrorText"
          >
            {{ copiedError ? $t('copied') : $t('copy') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn variant="text" rounded class="text-none" @click="errorDetailDialog = false">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ==================== SUMMARY SNACKBAR WITH COUNTDOWN (RULE 5) ==================== -->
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
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import mitt from '@/plugins/mitt';
import TableEmptyState from '@/components/common/TableEmptyState.vue';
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

function resolveEffectiveLogStatus(log) {
  if (!log) return 'never';
  if (log.effective_status) return log.effective_status;
  if (log.last_status) return log.last_status;
  if (log.used_at || log.last_used_at) return 'used';
  if (log.status === 'used') return 'used';
  if (log.status === 'failed') return 'failed';
  if (log.status === 'sent') return 'sent';
  return 'never';
}

function bindGlobalCacheSync() {
  if (_globalCacheListenerBound) return;
  _globalCacheListenerBound = true;
  mitt.on('model-changed', (d) => {
    if (!d || !_panelCache.loaded) return;
    const { model, recordData } = extractWsPayload(d);
    if (model === 'MailSetting') {
      if (recordData && typeof recordData === 'object') {
        _panelCache.mailSetting = { ...(_panelCache.mailSetting || defaultMailSetting()), ...recordData };
      } else {
        _panelCache.loaded = false;
      }
      return;
    }
    if (model === 'PasswordResetLog') {
      if (recordData && typeof recordData === 'object') {
        const logId = Number(recordData.id || 0);
        const next = [...(_panelCache.logs || [])];
        if (logId > 0) {
          const idx = next.findIndex((item) => Number(item.id) === logId);
          if (idx !== -1) next.splice(idx, 1, { ...next[idx], ...recordData });
          else next.unshift(recordData);
        } else {
          next.unshift(recordData);
        }
        _panelCache.logs = next.slice(0, 50);
        if (recordData.user_id) {
          _panelCache.userRecoverySummary = {
            ...(_panelCache.userRecoverySummary || {}),
            [recordData.user_id]: {
              ...recordData,
              effective_status: resolveEffectiveLogStatus(recordData),
            },
          };
        }
      } else {
        _panelCache.loaded = false;
      }
    }
  });
}

function isAppsScriptDevUrl(rawUrl) {
  const url = String(rawUrl || '').trim().toLowerCase();
  if (!url) return false;
  try {
    const parsed = new URL(url);
    const host = parsed.hostname.toLowerCase();
    const path = parsed.pathname.toLowerCase().replace(/\/+$/, '');
    if (host.includes('script.google.com')) {
      if (path.endsWith('/dev') || path.endsWith('/edit') || path === '/home' || path.startsWith('/home/')) {
        return true;
      }
    }
    if (host.includes('script.googleusercontent.com') && path.includes('/macros/echo')) {
      return true;
    }
  } catch (e) {
    if (/script\.google\.com\/.*\/(?:dev|edit)(?:[/?#]|$)/i.test(url)) {
      return true;
    }
  }
  return false;
}

function defaultMailSetting() {
  return {
    mailer: 'smtp',
    host: 'smtp.gmail.com',
    port: 587,
    encryption: 'tls',
    username: 'bachirvillamar@gmail.com',
    has_password: false,
    webhook_url: '',
    has_api_key: false,
    app_base_url: '',
    from_address: 'bachirvillamar@gmail.com',
    from_name: 'Jupiter ERP — Villamar',
    reset_expire_minutes: 60,
    is_active: true,
    is_configured: false,
    missing_requirements: [],
    last_tested_at: null,
    last_test_status: null,
    last_test_error: null,
  };
}

async function copyTextReliable(text, containerEl = null) {
  if (!text) return false;
  try {
    if (navigator?.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch (e) {
    // Fallback below for non-HTTPS LAN origins
  }
  let host = document.body;
  let ta = null;
  try {
    const activeOverlay = document.activeElement && typeof document.activeElement.closest === 'function'
      ? document.activeElement.closest('.v-overlay__content')
      : null;
    host = containerEl || activeOverlay || document.body;
    ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.top = '0';
    ta.style.left = '0';
    ta.style.width = '1px';
    ta.style.height = '1px';
    ta.style.opacity = '0';
    ta.style.pointerEvents = 'none';
    host.appendChild(ta);
    ta.focus({ preventScroll: true });
    ta.select();
    ta.setSelectionRange(0, text.length);
    return document.execCommand('copy');
  } catch (e) {
    return false;
  } finally {
    if (ta && ta.parentNode) {
      ta.parentNode.removeChild(ta);
    }
  }
}

export default {
  name: 'MailRecoveryPanel',
  components: { TableEmptyState },
  props: {
    users: {
      type: Array,
      default: () => [],
    },
    initialBridgeSwitch: {
      type: Boolean,
      default: false,
    },
  },
  emits: ['summary', 'bridge-switch-consumed'],
  data() {
    return {
      loading: false,
      hasLoadedOnce: false,
      savingMail: false,
      testingMail: false,
      diagnosingNetwork: false,
      showPassword: false,
      showApiKey: false,
      mailSetting: defaultMailSetting(),
      mailForm: {
        mailer: 'smtp',
        host: 'smtp.gmail.com',
        port: 587,
        encryption: 'tls',
        username: 'bachirvillamar@gmail.com',
        password: '',
        webhook_url: '',
        api_key: '',
        app_base_url: '',
        from_address: 'bachirvillamar@gmail.com',
        from_name: 'Jupiter ERP — Villamar',
        reset_expire_minutes: 60,
        is_active: true,
      },
      testRecipient: '',
      testDiagnostic: null,
      dismissedPersistedError: false,
      diagnoseResult: null,
      recoveryBlockedAlert: null,
      // Setup Gmail Apps Script modal
      appsScriptDialog: false,
      copiedAppsScript: false,
      // Instant manual recovery link modal
      generatingLinkUserId: null,
      manualLinkDialog: false,
      manualLinkData: null,
      copiedResetLink: false,
      logs: [],
      userRecoverySummary: {},
      userSearch: '',
      logStatusFilter: 'all',
      selectedLocale: 'en',
      dispatchingUserId: null,
      // Confirm recovery modal
      confirmDialog: false,
      confirmUser: null,
      confirmLocale: 'en',
      // Preview modal
      previewDialog: false,
      previewLocale: 'en',
      previewHtml: '',
      previewSubject: '',
      loadingPreview: false,
      previewViewport: 'desktop',
      // Error detail dialog
      errorDetailDialog: false,
      errorDetailLog: null,
      copiedError: false,
      // Rule 5 Summary Snackbar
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
      bridgeModalTimer: null,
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
    defaultAppOrigin() {
      if (typeof window !== 'undefined' && window.location?.origin) {
        return window.location.origin;
      }
      return 'https://villamar.jupiter.local';
    },
    transportOptions() {
      return [
        {
          value: 'smtp',
          label: this.$t('mail_transport_smtp'),
          icon: 'mdi-server-network',
          isHttps: false,
        },
        {
          value: 'google_script',
          label: this.$t('mail_transport_google_script'),
          icon: 'mdi-google',
          isHttps: true,
        },
        {
          value: 'brevo',
          label: this.$t('mail_transport_brevo'),
          icon: 'mdi-send-circle-outline',
          isHttps: true,
        },
        {
          value: 'resend',
          label: this.$t('mail_transport_resend'),
          icon: 'mdi-lightning-bolt-outline',
          isHttps: true,
        },
      ];
    },
    appsScriptCode() {
      const typedSecret = String(this.mailForm.api_key || '').trim();
      const secretLiteral = JSON.stringify(typedSecret);
      const fallbackName = JSON.stringify(String(this.mailForm.from_name || 'Jupiter ERP — Villamar').trim() || 'Jupiter ERP — Villamar');
      return [
        `const SECRET = ${secretLiteral};`,
        '',
        'function doPost(e) {',
        '  try {',
        "    const data = JSON.parse((e && e.postData && e.postData.contents) || '{}');",
        '    if (SECRET && data.secret !== SECRET) {',
        '      return ContentService',
        "        .createTextOutput(JSON.stringify({ success: false, error: 'Unauthorized: shared secret mismatch' }))",
        '        .setMimeType(ContentService.MimeType.JSON);',
        '    }',
        '',
        "    const to = String((data && data.to) || '').trim();",
        '    if (!to || !/^[^\\s@]+@[^\\s@]+\\.[^\\s@]+$/.test(to)) {',
        '      return ContentService',
        "        .createTextOutput(JSON.stringify({ success: false, error: 'Missing or invalid recipient email (to)' }))",
        '        .setMimeType(ContentService.MimeType.JSON);',
        '    }',
        '',
        '    const options = {',
        "      htmlBody: String(data.html || ''),",
        `      name: String(data.from_name || ${fallbackName}),`,
        '    };',
        "    if (data.reply_to && String(data.reply_to).indexOf('@') !== -1) {",
        '      options.replyTo = String(data.reply_to).trim();',
        '    }',
        '',
        '    GmailApp.sendEmail(',
        '      to,',
        "      String(data.subject || 'Jupiter ERP').trim() || 'Jupiter ERP',",
        "      String(data.text || ''),",
        '      options',
        '    );',
        '',
        '    return ContentService',
        '      .createTextOutput(JSON.stringify({ success: true, sent_to: to }))',
        '      .setMimeType(ContentService.MimeType.JSON);',
        '  } catch (err) {',
        '    return ContentService',
        '      .createTextOutput(JSON.stringify({ success: false, error: String(err) }))',
        '      .setMimeType(ContentService.MimeType.JSON);',
        '  }',
        '}',
      ].join('\n');
    },
    manualLinkWhatsAppHref() {
      const text = this.manualLinkData?.whatsapp_text || this.manualLinkData?.reset_url || '';
      return `https://wa.me/?text=${encodeURIComponent(text)}`;
    },
    encryptionOptions() {
      return [
        { title: 'TLS (587)', short: 'TLS', value: 'tls' },
        { title: 'SSL (465)', short: 'SSL', value: 'ssl' },
        { title: this.$t('disabled'), short: this.$t('disabled'), value: '' },
      ];
    },
    webhookUrlError() {
      if (this.mailForm.mailer !== 'google_script') return [];
      const url = String(this.mailForm.webhook_url || '').trim();
      if (!url) return [];
      if (isAppsScriptDevUrl(url)) {
        return [this.$t('mail_apps_script_dev_url_hint')];
      }
      return [];
    },
    hasUnsavedMailChanges() {
      const f = this.mailForm || {};
      const s = this.mailSetting || {};
      const norm = (v) => String(v ?? '').trim();
      const mode = f.mailer || 'smtp';
      const isSmtpMode = mode === 'smtp' || mode === 'log';
      const isHttpsKeyMode = ['google_script', 'brevo', 'resend'].includes(mode);

      if (mode !== (s.mailer || 'smtp')) return true;

      if (isSmtpMode) {
        if (String(f.password ?? '').trim() !== '') return true;
        if (norm(f.host) !== norm(s.host || 'smtp.gmail.com')) return true;
        if (Number(f.port || 0) !== Number(s.port || 587)) return true;
        if (norm(f.encryption) !== norm(s.encryption)) return true;
        if (norm(f.username) !== norm(s.username)) return true;
      }

      if (mode === 'google_script' && norm(f.webhook_url) !== norm(s.webhook_url)) {
        return true;
      }

      if (isHttpsKeyMode && String(f.api_key ?? '').trim() !== '') {
        return true;
      }

      if (norm(f.app_base_url) !== norm(s.app_base_url)) return true;
      if (norm(f.from_address) !== norm(s.from_address)) return true;
      if (norm(f.from_name) !== norm(s.from_name)) return true;
      if (Number(f.reset_expire_minutes || 60) !== Number(s.reset_expire_minutes || 60)) return true;
      if (Boolean(f.is_active) !== Boolean(s.is_active)) return true;

      return false;
    },
    mailMissingConfigHint() {
      const mode = this.mailForm.mailer || 'smtp';
      if (mode === 'google_script') {
        const url = String(this.mailForm.webhook_url || '').trim();
        let validHttps = false;
        if (url && /^https:\/\//i.test(url)) {
          try {
            const parsed = new URL(url);
            validHttps = parsed.protocol === 'https:' && Boolean(parsed.hostname);
          } catch (e) {
            validHttps = false;
          }
        }
        if (!validHttps) {
          return this.$t('mail_missing_webhook_hint');
        }
        if (isAppsScriptDevUrl(url)) {
          return this.$t('mail_apps_script_dev_url_hint');
        }
        return '';
      }
      if (mode === 'brevo' || mode === 'resend') {
        const typedKey = String(this.mailForm.api_key || '').trim();
        if (!this.mailSetting.has_api_key && !typedKey) {
          return this.$t('mail_missing_api_key_hint');
        }
        return '';
      }
      return '';
    },
    mailFormValid() {
      const hasFrom = Boolean(String(this.mailForm.from_address || '').trim());
      if (!hasFrom) return false;
      const mode = this.mailForm.mailer || 'smtp';
      if (mode === 'smtp') {
        return Boolean(
          String(this.mailForm.host || '').trim() &&
          Number(this.mailForm.port) > 0
        );
      }
      if (mode === 'google_script' && this.webhookUrlError.length > 0) {
        return false;
      }
      return true;
    },
    isMailConfiguredReady() {
      if (this.mailMissingConfigHint || !this.mailFormValid) {
        return false;
      }
      if (typeof this.mailSetting?.is_configured === 'boolean') {
        if (!this.mailSetting.is_configured) {
          return false;
        }
        if (this.hasUnsavedMailChanges && (this.mailForm.mailer || 'smtp') !== (this.mailSetting.mailer || 'smtp')) {
          return false;
        }
        return true;
      }
      return true;
    },
    mailStatusChipTooltip() {
      if (this.isMailConfiguredReady) return '';
      if (this.mailMissingConfigHint) return this.mailMissingConfigHint;
      if (this.hasUnsavedMailChanges) return this.$t('mail_unsaved_changes_hint');
      const missing = Array.isArray(this.mailSetting?.missing_requirements)
        ? this.mailSetting.missing_requirements
        : [];
      if (missing.includes('webhook_url')) return this.$t('mail_missing_webhook_hint');
      if (missing.includes('api_key')) return this.$t('mail_missing_api_key_hint');
      return this.$t('mail_setup_incomplete');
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
        const looksBlocked =
          (this.mailSetting.mailer || 'smtp') === 'smtp' &&
          /(10060|timed out|could not be established|connection refused|firewall|unreachable)/i.test(err);
        const needsAppsScriptSetup =
          this.mailForm.mailer === 'google_script' &&
          (!String(this.mailForm.webhook_url || '').trim() || isAppsScriptDevUrl(this.mailForm.webhook_url));
        return {
          success: false,
          message: err,
          gmailHint: '',
          smtpPortBlocked: looksBlocked,
          needsAppsScriptSetup,
        };
      }
      return null;
    },
    filteredUsers() {
      const list = Array.isArray(this.users) ? this.users : [];
      const q = String(this.userSearch || '').trim().toLowerCase();
      if (!q) return list;
      return list.filter((u) => {
        const name = String(u.name || '').toLowerCase();
        const email = String(u.email || '').toLowerCase();
        const role = String(u.role?.name || '').toLowerCase();
        return name.includes(q) || email.includes(q) || role.includes(q);
      });
    },
    filteredLogs() {
      const list = Array.isArray(this.logs) ? this.logs : [];
      if (this.logStatusFilter === 'all') return list;
      return list.filter((log) => this.resolveLogEffectiveStatus(log) === this.logStatusFilter);
    },
    logHeaders() {
      return [
        { title: this.$t('email'), key: 'email', align: 'start' },
        { title: this.$t('created_by'), key: 'initiator', align: 'start' },
        { title: this.$t('source'), key: 'channel', align: 'center' },
        { title: this.$t('status'), key: 'status', align: 'center' },
        { title: this.$t('language'), key: 'locale', align: 'center' },
        { title: this.$t('date'), key: 'created_at', align: 'end' },
      ];
    },
  },
  watch: {
    initialBridgeSwitch(val) {
      if (val && this.hasLoadedOnce && !this.loading) {
        this.$nextTick(() => {
          this.switchToGmailHttpsBridge();
          this.$emit('bridge-switch-consumed');
        });
      }
    },
  },
  mounted() {
    bindGlobalCacheSync();
    const uiLang = String(this.main.lang?.code || 'en').toLowerCase();
    this.selectedLocale = ['en', 'fr', 'es'].includes(uiLang) ? uiLang : 'en';
    this.confirmLocale = this.selectedLocale;
    this.previewLocale = this.selectedLocale;
    this.testRecipient = this.auth.user?.email || '';

    this.hydrateOrFetch();
    if (this.initialBridgeSwitch && this.hasLoadedOnce && !this.loading) {
      this.$nextTick(() => {
        this.switchToGmailHttpsBridge();
        this.$emit('bridge-switch-consumed');
      });
    }
    mitt.on('model-changed', this._onModelChanged);
  },
  beforeUnmount() {
    if (this.snackTimer) {
      clearInterval(this.snackTimer);
      this.snackTimer = null;
    }
    if (this.bridgeModalTimer) {
      clearTimeout(this.bridgeModalTimer);
      this.bridgeModalTimer = null;
    }
    mitt.off('model-changed', this._onModelChanged);
  },
  methods: {
    isLogChipCol(key) {
      return ['channel', 'status', 'locale'].includes(key);
    },
    getLogChipWidth(key) {
      if (key === 'channel') return 100;
      if (key === 'status') return 80;
      if (key === 'locale') return 44;
      return 84;
    },
    getLogNameSkeletonWidth(row) {
      const widths = [128, 108, 140, 116, 134, 112];
      return widths[(row - 1) % widths.length];
    },
    getLogEmailSkeletonWidth(row) {
      const widths = [176, 154, 188, 162, 170, 148];
      return widths[(row - 1) % widths.length];
    },
    getTextSkeletonWidth(row, colIdx) {
      const widths = ['60%', '75%', '85%', '55%'];
      return widths[(row + colIdx) % widths.length];
    },
    hydrateOrFetch() {
      const uid = Number(this.auth.user?.id || 0);
      if (
        _panelCache.loaded &&
        _panelCache.userId === uid &&
        !hasMissedWsSince(_panelCache.lastWsSeq)
      ) {
        if (_panelCache.mailSetting) {
          this.applyMailSetting(_panelCache.mailSetting, true);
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

    applyMailSetting(ms, preserveTypedSecrets = false) {
      if (!ms || typeof ms !== 'object') return;
      const merged = { ...defaultMailSetting(), ...ms };
      this.mailSetting = merged;
      const currentPwd = preserveTypedSecrets ? this.mailForm.password : '';
      const currentApiKey = preserveTypedSecrets ? this.mailForm.api_key : '';
      this.mailForm = {
        mailer: merged.mailer || 'smtp',
        host: merged.host || 'smtp.gmail.com',
        port: Number(merged.port || 587),
        encryption: merged.encryption || '',
        username: merged.username || '',
        password: currentPwd,
        webhook_url: merged.webhook_url || '',
        api_key: currentApiKey,
        app_base_url: merged.app_base_url || '',
        from_address: merged.from_address || '',
        from_name: merged.from_name || '',
        reset_expire_minutes: Number(merged.reset_expire_minutes || 60),
        is_active: Boolean(merged.is_active),
      };
      if (!this.testRecipient) {
        this.testRecipient = this.auth.user?.email || merged.from_address || '';
      }
    },

    selectTransport(mailer) {
      if (this.mailForm.mailer !== mailer) {
        this.testDiagnostic = null;
      }
      this.mailForm.mailer = mailer;
    },

    transportLabel(mailer) {
      const map = {
        smtp: this.$t('mail_transport_smtp'),
        google_script: this.$t('mail_transport_google_script'),
        brevo: this.$t('mail_transport_brevo'),
        resend: this.$t('mail_transport_resend'),
      };
      return map[mailer] || String(mailer || 'smtp').toUpperCase();
    },

    switchToGmailHttpsBridge() {
      if (this.mailForm.mailer !== 'google_script') {
        this.testDiagnostic = null;
      }
      this.mailForm.mailer = 'google_script';
      this.$nextTick(() => {
        const el = this.$refs.mailConfigCard;
        if (el && typeof el.scrollIntoView === 'function') {
          el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        if (!String(this.mailForm.webhook_url || '').trim()) {
          if (this.bridgeModalTimer) {
            clearTimeout(this.bridgeModalTimer);
          }
          this.bridgeModalTimer = setTimeout(() => {
            this.bridgeModalTimer = null;
            this.openAppsScriptDialog();
          }, 220);
        }
      });
    },

    openAppsScriptDialog() {
      this.copiedAppsScript = false;
      if (
        !this.mailSetting.has_api_key &&
        !String(this.mailForm.api_key || '').trim() &&
        !String(this.mailForm.webhook_url || '').trim()
      ) {
        this.generateScriptSecret();
      }
      this.appsScriptDialog = true;
    },

    generateScriptSecret() {
      const bytes = new Uint8Array(24);
      if (typeof window !== 'undefined' && window.crypto && window.crypto.getRandomValues) {
        window.crypto.getRandomValues(bytes);
      } else {
        for (let i = 0; i < bytes.length; i += 1) {
          bytes[i] = Math.floor(Math.random() * 256);
        }
      }
      this.mailForm.api_key = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
      this.showApiKey = true;
    },

    async copyAppsScriptCode() {
      const ok = await copyTextReliable(this.appsScriptCode);
      if (ok) {
        this.copiedAppsScript = true;
        setTimeout(() => {
          this.copiedAppsScript = false;
        }, 2500);
      }
    },

    dismissTestDiagnostic() {
      this.testDiagnostic = null;
      this.dismissedPersistedError = true;
    },

    async runNetworkDiagnostics() {
      this.diagnosingNetwork = true;
      try {
        const res = await axios.post('/api/admin/mail-settings/diagnose');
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

    async fetchMailSettings(force = false) {
      if (!force && this.hasLoadedOnce && !hasMissedWsSince(_panelCache.lastWsSeq)) return;
      this.loading = true;
      this.dismissedPersistedError = false;
      try {
        const res = await axios.get('/api/admin/mail-settings');
        const data = res.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting, false);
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
        if (this.initialBridgeSwitch && this.hasLoadedOnce) {
          this.$nextTick(() => {
            this.switchToGmailHttpsBridge();
            this.$emit('bridge-switch-consumed');
          });
        }
      }
    },

    async saveMailSettings() {
      if (!this.mailFormValid) return false;
      this.savingMail = true;
      try {
        const mode = this.mailForm.mailer || 'smtp';
        const isSmtpMode = mode === 'smtp' || mode === 'log';
        const isHttpsKeyMode = ['google_script', 'brevo', 'resend'].includes(mode);

        const payload = {
          mailer: mode,
          host: String(this.mailForm.host || '').trim() || 'smtp.gmail.com',
          port: Number(this.mailForm.port || 587),
          encryption: this.mailForm.encryption || null,
          username: String(this.mailForm.username || '').trim() || null,
          webhook_url: String(this.mailForm.webhook_url || '').trim() || null,
          app_base_url: String(this.mailForm.app_base_url || '').trim() || null,
          from_address: String(this.mailForm.from_address || '').trim(),
          from_name: String(this.mailForm.from_name || '').trim() || null,
          reset_expire_minutes: Math.max(5, Math.min(1440, Number(this.mailForm.reset_expire_minutes || 60))),
          is_active: Boolean(this.mailForm.is_active),
        };
        if (isSmtpMode && String(this.mailForm.password || '').trim() !== '') {
          payload.password = this.mailForm.password;
        }
        if (isHttpsKeyMode && String(this.mailForm.api_key || '').trim() !== '') {
          payload.api_key = String(this.mailForm.api_key).trim();
        }

        const res = await axios.put('/api/admin/mail-settings', payload);
        if (res.data?.mail_setting) {
          this.applyMailSetting(res.data.mail_setting, false);
        }
        this.mailForm.password = '';
        this.mailForm.api_key = '';
        this.showPassword = false;
        this.showApiKey = false;
        this.persistCache();

        mitt.emit('model-changed', {
          model: 'MailSetting',
          action: 'updated',
          record_id: Number(this.mailSetting.id || 1),
          record_data: { ...this.mailSetting },
          _local: true,
        });

        const summaryDetails = [
          {
            icon: 'mdi-transit-connection-variant',
            label: this.$t('mail_transport_mode'),
            value: this.transportLabel(this.mailSetting.mailer),
            color: '#1565C0',
          },
          {
            icon: 'mdi-email-send-outline',
            label: this.$t('mail_from_address'),
            value: this.mailSetting.from_address || '-',
            color: '#AD1457',
          },
          {
            icon: 'mdi-timer-sand',
            label: this.$t('mail_reset_expire_minutes'),
            value: `${this.mailSetting.reset_expire_minutes} ${this.$t('ai_unit_minutes_short')}`,
            color: '#1565C0',
          },
        ];

        this.triggerSummary({
          title: this.$t('mail_settings_saved'),
          type: 'success',
          icon: 'mdi-email-check-outline',
          details: summaryDetails,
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

    async sendTestEmail() {
      const recipient = String(this.testRecipient || '').trim();
      if (!recipient) return;

      this.dismissedPersistedError = false;

      const missingHint = this.mailMissingConfigHint;
      if (missingHint) {
        const needsAppsScriptSetup =
          this.mailForm.mailer === 'google_script' &&
          (!String(this.mailForm.webhook_url || '').trim() || isAppsScriptDevUrl(this.mailForm.webhook_url));
        this.testDiagnostic = {
          success: false,
          message: missingHint,
          gmailHint: '',
          smtpPortBlocked: false,
          needsAppsScriptSetup,
        };
        this.triggerSummary({
          title: this.$t('test_email_failed'),
          message: missingHint,
          type: 'error',
          icon: 'mdi-email-alert-outline',
        });
        return;
      }

      if (!this.mailFormValid) {
        const incompleteMsg = this.$t('mail_setup_incomplete');
        this.testDiagnostic = {
          success: false,
          message: incompleteMsg,
          gmailHint: '',
          smtpPortBlocked: false,
          needsAppsScriptSetup: false,
        };
        this.triggerSummary({
          title: this.$t('test_email_failed'),
          message: incompleteMsg,
          type: 'error',
          icon: 'mdi-email-alert-outline',
        });
        return;
      }

      if (this.hasUnsavedMailChanges) {
        const saved = await this.saveMailSettings();
        if (!saved) return;
      }

      this.testingMail = true;
      this.testDiagnostic = null;
      try {
        const res = await axios.post('/api/admin/mail-settings/test', {
          recipient_email: recipient,
          locale: this.selectedLocale || 'en',
        });
        const data = res.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting, true);
        }
        this.persistCache();
        this.testDiagnostic = {
          success: true,
          message: data.message || recipient,
          gmailHint: '',
          smtpPortBlocked: false,
          needsAppsScriptSetup: false,
        };
        this.triggerSummary({
          title: this.$t('test_email_sent_success'),
          type: 'success',
          icon: 'mdi-send-check-outline',
          details: [
            { icon: 'mdi-email-fast-outline', label: this.$t('test_email_recipient'), value: recipient, color: '#1565C0' },
            { icon: 'mdi-transit-connection-variant', label: this.$t('mail_transport_mode'), value: this.transportLabel(this.mailSetting.mailer), color: '#AD1457' },
          ],
        });
      } catch (e) {
        const data = e.response?.data || {};
        if (data.mail_setting) {
          this.applyMailSetting(data.mail_setting, true);
          this.persistCache();
        }
        const errMsg = data.error || data.message || this.$t('test_email_failed');
        const gmailHintText = typeof data.gmail_app_password_hint === 'string'
          ? data.gmail_app_password_hint
          : (data.gmail_app_password_hint ? this.$t('gmail_smtp_hint_body') : '');
        const smtpPortBlocked = Boolean(data.smtp_port_blocked);
        const transportNotConfigured = Boolean(data.transport_not_configured);
        const needsAppsScriptSetup =
          transportNotConfigured &&
          this.mailForm.mailer === 'google_script' &&
          (!String(this.mailForm.webhook_url || '').trim() || isAppsScriptDevUrl(this.mailForm.webhook_url));
        this.testDiagnostic = {
          success: false,
          message: errMsg,
          gmailHint: gmailHintText,
          smtpPortBlocked,
          needsAppsScriptSetup,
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
        const res = await axios.get('/api/admin/mail-settings/preview-reset-email', {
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

    openConfirmDialog(user) {
      if (!user || !user.is_active) return;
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
        this.recoveryBlockedAlert = null;
        this.confirmDialog = false;
        this.triggerSummary({
          title: this.$t('recovery_email_dispatched'),
          type: 'success',
          icon: 'mdi-email-fast-outline',
          details: [
            { icon: 'mdi-account', label: this.$t('name'), value: user.name, color: '#AD1457' },
            { icon: 'mdi-email-outline', label: this.$t('email'), value: user.email, color: '#1565C0' },
            { icon: 'mdi-translate', label: this.$t('email_language'), value: (this.confirmLocale || 'en').toUpperCase(), color: '#1565C0' },
          ],
        });
      } catch (e) {
        const data = e.response?.data || {};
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
        if (data.smtp_port_blocked || data.transport_not_configured || data.gmail_app_password_hint) {
          let alertTitle = this.$t('mail_smtp_blocked_banner_title');
          let alertBody = this.$t('mail_smtp_blocked_banner_body');
          let alertIcon = 'mdi-shield-alert-outline';
          if (data.transport_not_configured) {
            alertTitle = this.$t('mail_setup_incomplete');
            alertBody = errMsg || this.mailMissingConfigHint || this.$t('mail_setup_incomplete');
            alertIcon = 'mdi-email-alert-outline';
          } else if (data.gmail_app_password_hint && !data.smtp_port_blocked) {
            alertTitle = this.$t('gmail_smtp_hint_title');
            alertBody = gmailHintText || this.$t('gmail_smtp_hint_body');
            alertIcon = 'mdi-google';
          }
          this.recoveryBlockedAlert = {
            user,
            title: alertTitle,
            body: alertBody,
            icon: alertIcon,
            message: errMsg,
          };
        }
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

    async generateManualResetLink(user) {
      if (!user || !user.is_active) return;
      this.generatingLinkUserId = user.id;
      try {
        const locale = this.selectedLocale || 'en';
        const res = await axios.post(`/api/admin/users/${user.id}/generate-reset-link`, {
          locale,
        });
        const data = res.data || {};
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
        this.recoveryBlockedAlert = null;
        this.manualLinkData = {
          user,
          reset_url: data.reset_url || '',
          expires_at: data.expires_at || null,
          expire_minutes: Number(data.expire_minutes || this.mailSetting.reset_expire_minutes || 60),
          whatsapp_text: data.whatsapp_text || data.reset_url || '',
          locale,
        };
        this.copiedResetLink = false;
        this.manualLinkDialog = true;
        this.triggerSummary({
          title: this.$t('manual_reset_link_modal_title'),
          type: 'success',
          icon: 'mdi-link-variant-plus',
          details: [
            { icon: 'mdi-account', label: this.$t('name'), value: user.name, color: '#AD1457' },
            { icon: 'mdi-email-outline', label: this.$t('email'), value: user.email, color: '#1565C0' },
            { icon: 'mdi-link-variant', label: this.$t('source'), value: this.$t('recovery_channel_manual_link'), color: '#00838F' },
          ],
        });
      } catch (e) {
        const data = e.response?.data || {};
        const msg = data.error || data.message || this.$t('error_occurred');
        this.triggerSummary({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.generatingLinkUserId = null;
      }
    },

    async copyManualResetLink() {
      const url = this.manualLinkData?.reset_url || '';
      const ok = await copyTextReliable(url);
      if (ok) {
        this.copiedResetLink = true;
        setTimeout(() => {
          this.copiedResetLink = false;
        }, 2500);
      }
    },

    channelChipMeta(channel) {
      if (channel === 'admin_manual_link') {
        return {
          color: '#00838F',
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

    upsertLogEntry(log) {
      if (!log || typeof log !== 'object') return;
      const logId = Number(log.id || 0);
      const nextLogs = [...this.logs];
      if (logId > 0) {
        const idx = nextLogs.findIndex((item) => Number(item.id) === logId);
        if (idx !== -1) {
          nextLogs.splice(idx, 1, { ...nextLogs[idx], ...log });
        } else {
          nextLogs.unshift(log);
        }
      } else {
        nextLogs.unshift(log);
      }
      this.logs = nextLogs.slice(0, 50);

      if (log.user_id) {
        this.userRecoverySummary = {
          ...this.userRecoverySummary,
          [log.user_id]: {
            ...log,
            effective_status: this.resolveLogEffectiveStatus(log),
          },
        };
      }
      this.persistCache();
    },

    _onModelChanged(d) {
      if (!d) return;
      const { model, recordData, isLocal } = extractWsPayload(d);
      const actorId = Number(d.actor_id || d.user_id || 0);
      const myId = Number(this.auth.user?.id || 0);
      const isRemoteUpdate = !isLocal && (!actorId || actorId !== myId);

      if (model === 'MailSetting') {
        if (recordData && typeof recordData === 'object') {
          this.applyMailSetting(recordData, true);
          this.persistCache();
        } else {
          this.fetchMailSettings(true);
        }
        if (isRemoteUpdate) {
          this.triggerSummary({
            title: this.$t('mail_settings_saved'),
            type: 'success',
            icon: 'mdi-email-sync-outline',
            isRemote: true,
            details: [
              { icon: 'mdi-transit-connection-variant', label: this.$t('mail_transport_mode'), value: this.transportLabel(this.mailSetting.mailer), color: '#1565C0' },
              { icon: 'mdi-email-send-outline', label: this.$t('mail_from_address'), value: this.mailSetting.from_address || '-', color: '#AD1457' },
            ],
          });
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
          const eff = this.resolveLogEffectiveStatus(recordData);
          const isManualLink = recordData.channel === 'admin_manual_link';
          this.triggerSummary({
            title: eff === 'failed'
              ? this.$t('recovery_email_failed')
              : (isManualLink ? this.$t('manual_reset_link_modal_title') : this.$t('recovery_email_dispatched')),
            type: eff === 'failed' ? 'error' : 'success',
            icon: eff === 'failed'
              ? 'mdi-email-alert-outline'
              : (isManualLink ? 'mdi-link-variant-plus' : 'mdi-email-fast-outline'),
            isRemote: true,
            details: [
              { icon: 'mdi-email-outline', label: this.$t('email'), value: recordData.email || '-', color: '#1565C0' },
              { icon: 'mdi-check-decagram-outline', label: this.$t('status'), value: this.statusChipMeta(eff).label, color: eff === 'failed' ? 'error' : '#AD1457' },
            ],
          });
        }
      }
    },

    resolveLogEffectiveStatus(log) {
      return resolveEffectiveLogStatus(log);
    },

    getUserRecoveryInfo(user) {
      if (!user) {
        return { effectiveStatus: 'never', timestamp: null, error_message: null, hasHistory: false };
      }
      const fromSummary =
        this.userRecoverySummary?.[user.id] ||
        this.userRecoverySummary?.[String(user.id)] ||
        null;
      const fromLogs =
        (this.logs || []).find(
          (l) =>
            Number(l.user_id) === Number(user.id) ||
            (l.email && user.email && String(l.email).toLowerCase() === String(user.email).toLowerCase())
        ) || null;

      const latest = fromSummary || fromLogs;
      if (!latest) {
        return { effectiveStatus: 'never', timestamp: null, error_message: null, hasHistory: false };
      }
      const effectiveStatus = this.resolveLogEffectiveStatus(latest);
      return {
        effectiveStatus,
        timestamp: latest.used_at || latest.last_used_at || latest.created_at || latest.sent_at || latest.last_sent_at || null,
        error_message: latest.error_message || latest.last_error || null,
        hasHistory: true,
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

.mrp-primary-btn {
  box-shadow: 0 3px 10px rgba(173, 20, 87, 0.28) !important;
}

.mrp-pressable {
  transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}
.mrp-pressable:active:not(:disabled) {
  transform: scale(0.97);
}

/* Delivery Method / Transport Selector */
.mrp-transport-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}
@media (max-width: 480px) {
  .mrp-transport-grid {
    grid-template-columns: 1fr;
  }
}
.mrp-transport-pill {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border-radius: 14px;
  border: 1.5px solid rgba(var(--v-theme-on-surface), 0.14);
  background: rgba(var(--v-theme-surface), 0.75);
  color: inherit;
  cursor: pointer;
  text-align: left;
  font-family: inherit;
  transition: border-color 160ms cubic-bezier(0.23, 1, 0.32, 1),
              background-color 160ms cubic-bezier(0.23, 1, 0.32, 1),
              transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}
.mrp-transport-pill:active {
  transform: scale(0.98);
}
.mrp-transport-pill:focus-visible {
  outline: 2px solid #1565C0;
  outline-offset: 2px;
}
@media (hover: hover) and (pointer: fine) {
  .mrp-transport-pill:hover:not(.is-active) {
    border-color: rgba(21, 101, 192, 0.45);
    background: rgba(21, 101, 192, 0.06);
  }
}
.mrp-transport-pill.is-active {
  border-color: #AD1457;
  background: rgba(173, 20, 87, 0.1);
  box-shadow: 0 2px 8px rgba(173, 20, 87, 0.14);
}
.mrp-transport-pill.is-active.is-https {
  border-color: #1565C0;
  background: rgba(21, 101, 192, 0.11);
  box-shadow: 0 2px 8px rgba(21, 101, 192, 0.16);
}
.mrp-transport-pill-icon {
  width: 28px;
  height: 28px;
  border-radius: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  background: rgba(var(--v-theme-on-surface), 0.06);
  color: #1565C0;
}
.mrp-transport-pill.is-active .mrp-transport-pill-icon {
  background: #AD1457;
  color: #FFFFFF;
}
.mrp-transport-pill.is-active.is-https .mrp-transport-pill-icon {
  background: #1565C0;
  color: #FFFFFF;
}
.mrp-transport-pill-label {
  flex: 1;
  min-width: 0;
  font-size: 12.5px;
  font-weight: 700;
  line-height: 1.25;
}
:global(.v-theme--dark) .mrp-transport-pill-icon {
  color: #90CAF9;
}

/* Gmail HTTPS Bridge Info Card */
.mrp-bridge-card {
  background: rgba(21, 101, 192, 0.07);
  border: 1px solid rgba(21, 101, 192, 0.28);
}
.mrp-bridge-icon {
  width: 28px;
  height: 28px;
  border-radius: 8px;
  background: rgba(21, 101, 192, 0.14);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

/* Network & Port Diagnostics Box */
.mrp-diag-box {
  background: rgba(21, 101, 192, 0.045);
  border: 1px solid rgba(21, 101, 192, 0.22);
}

.mrp-blocked-callout {
  background: rgba(217, 119, 6, 0.12);
  border: 1px solid rgba(217, 119, 6, 0.35);
}

/* Apps Script Setup Modal */
.mrp-step-badge {
  width: 26px;
  height: 26px;
  border-radius: 999px;
  background: #1565C0;
  color: #FFFFFF;
  font-size: 12px;
  font-weight: 800;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  margin-top: 1px;
}
.mrp-code-box {
  border-color: rgba(var(--v-theme-on-surface), 0.14) !important;
  background: rgba(var(--v-theme-on-surface), 0.035);
}
.mrp-code-toolbar {
  background: rgba(21, 101, 192, 0.06);
}
.mrp-code-pre {
  margin: 0;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  line-height: 1.5;
  overflow-x: auto;
  max-height: 280px;
}

/* Manual Recovery Link Modal */
.mrp-manual-user-bar {
  background: rgba(var(--v-theme-on-surface), 0.035);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}
.mrp-url-textarea :deep(textarea) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12.5px;
  line-height: 1.45;
  word-break: break-all;
}
.mrp-whatsapp-btn {
  background-color: #25D366 !important;
  color: #062814 !important;
}
@media (hover: hover) and (pointer: fine) {
  .mrp-whatsapp-btn:hover {
    background-color: #1EBE5D !important;
  }
}

@media (prefers-reduced-motion: reduce) {
  .mrp-pressable,
  .mrp-transport-pill {
    transition: opacity 150ms ease;
    transform: none !important;
  }
}

.mrp-test-box {
  background: rgba(21, 101, 192, 0.04);
  border: 1px solid rgba(21, 101, 192, 0.2);
}

.mrp-unsaved-note {
  background: rgba(217, 119, 6, 0.1);
  border: 1px solid rgba(217, 119, 6, 0.3);
}

.mrp-search-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  background: rgba(var(--v-theme-surface), 0.9);
  border: 1.5px solid rgba(var(--v-theme-on-surface), 0.14);
  border-radius: 9999px;
  padding: 5px 14px;
  min-width: 190px;
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.mrp-search-wrap:focus-within {
  border-color: #AD1457;
  box-shadow: 0 0 0 3px rgba(173, 20, 87, 0.16);
}
.mrp-search-input {
  flex: 1;
  background: transparent;
  border: none;
  outline: none;
  font-size: 0.82rem;
  font-family: inherit;
  color: inherit;
}
.mrp-search-input::placeholder {
  opacity: 0.55;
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

.mrp-user-list {
  max-height: 470px;
  overflow-y: auto;
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
  background: rgba(var(--v-theme-on-surface), 0.015);
}
.mrp-user-row {
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.07);
  transition: background-color 0.16s ease;
}
.mrp-user-row:last-child {
  border-bottom: none;
}
.mrp-user-row:hover {
  background: rgba(173, 20, 87, 0.035);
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

.app-skel-cell :deep(.v-skeleton-loader__avatar),
.app-skel-cell :deep(.v-skeleton-loader__button) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
}
.app-skel-cell :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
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
  height: 40px !important;
  border-radius: 8px !important;
}
.app-skel-transparent :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
}

/* Data Table Skeleton Loader (matches Warehouse Management exact pattern) */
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
