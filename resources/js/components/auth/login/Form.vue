<template>
  <div
    class="auth-form-container w-100"
    :class="main.is_dark ? 'auth-form-dark' : 'auth-form-light'"
  >
    <transition name="auth-view-swap" mode="out-in">
      <!-- ============================================================== -->
      <!-- VIEW 1: CLEAN SANCTUM CREDENTIALS LOGIN                        -->
      <!-- ============================================================== -->
      <div v-if="viewMode === 'login'" key="login-view" class="auth-view-pane">
        <!-- Brand Header -->
        <div class="auth-brand-header text-center mb-5">
          <div
            class="auth-logo-badge mx-auto mb-3"
            :class="{ 'is-custom-logo': hasCustomLogo }"
          >
            <v-img
              :src="currentLogo"
              max-width="84"
              max-height="84"
              contain
              class="auth-logo-img mx-auto"
              :alt="companyDisplayName"
            >
              <template #placeholder>
                <div class="d-flex align-center justify-center fill-height">
                  <v-progress-circular indeterminate color="#1565C0" size="22"></v-progress-circular>
                </div>
              </template>
            </v-img>
          </div>

          <h1 class="text-h5 font-weight-bold auth-title-gradient mb-1">
            {{ $t('sign_in_to_jupiter') }}
          </h1>
          <p class="text-caption text-medium-emphasis auth-subtitle px-2 mb-3">
            {{ $t('login_subtitle') }}
          </p>

          <!-- Sanctum Auth Indicator -->
          <div class="d-flex justify-center">
            <div class="auth-sanctum-pill d-inline-flex align-center ga-2 px-3 py-1 rounded-pill">
              <span class="auth-sanctum-dot" aria-hidden="true"></span>
              <v-icon size="14" color="#1565C0">mdi-shield-check-outline</v-icon>
              <span class="text-caption font-weight-bold">{{ $t('login_secure_sanctum') }}</span>
            </div>
          </div>
        </div>

        <!-- Password Reset Success Confirmation Banner -->
        <v-expand-transition>
          <v-alert
            v-if="showResetSuccessBanner"
            type="success"
            variant="tonal"
            rounded="xl"
            density="compact"
            closable
            icon="mdi-check-circle-outline"
            class="mb-4 auth-inline-alert"
            role="status"
            @click:close="dismissResetSuccessBanner"
          >
            <span class="text-caption font-weight-medium">
              {{ $t('login_reset_success_banner') }}
            </span>
          </v-alert>
        </v-expand-transition>

        <!-- Inline Auth Error / Account Disabled / Rate-Limited Alert -->
        <v-expand-transition>
          <v-alert
            v-if="errorType"
            :type="errorType === 'disabled' ? 'warning' : 'error'"
            variant="tonal"
            rounded="xl"
            density="compact"
            :closable="errorType !== 'rate_limited'"
            :icon="inlineErrorIcon"
            class="mb-4 auth-inline-alert"
            role="alert"
            aria-live="polite"
            @click:close="clearLoginError"
          >
            <template v-if="errorType === 'disabled'">
              <div class="text-caption font-weight-bold">{{ $t('account_disabled_title') }}</div>
              <div class="text-caption opacity-90">{{ $t('account_disabled_message') }}</div>
            </template>
            <template v-else-if="errorType === 'rate_limited'">
              <div class="text-caption font-weight-bold">
                {{ $t('login_rate_limited', { seconds: rateLimitSeconds }) }}
              </div>
            </template>
            <template v-else>
              <div class="text-caption font-weight-bold">{{ $t('login_error') }}</div>
            </template>
          </v-alert>
        </v-expand-transition>

        <!-- Credentials Form (AddCharge style: outlined, rounded-xl, comfortable, #1565C0) -->
        <v-form @submit.prevent="submit" novalidate class="auth-fields-wrapper">
          <!-- Email Field -->
          <div class="mb-4">
            <label
              for="auth-login-email"
              class="text-caption font-weight-bold text-medium-emphasis mb-1 ml-1 d-flex align-center ga-1"
            >
              <v-icon size="14" color="#1565C0">mdi-email-outline</v-icon>
              <span>{{ $t('enter_your_e_mail') }}</span>
            </label>
            <v-text-field
              id="auth-login-email"
              v-model="auth.model.email"
              name="email"
              type="email"
              autocomplete="username"
              density="comfortable"
              variant="outlined"
              rounded="xl"
              color="#1565C0"
              prepend-inner-icon="mdi-account-circle-outline"
              placeholder="name@company.com"
              :error-messages="emailErrors"
              hide-details="auto"
              class="auth-input-field"
              @update:model-value="onCredentialInput('email')"
              @blur="v$.auth.model.email.$touch()"
            ></v-text-field>
          </div>

          <!-- Password Field -->
          <div class="mb-3">
            <div class="d-flex align-center justify-space-between mb-1 ml-1 ga-2">
              <label
                for="auth-login-password"
                class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1"
              >
                <v-icon size="14" color="#1565C0">mdi-lock-outline</v-icon>
                <span>{{ $t('enter_your_password') }}</span>
              </label>

              <v-chip
                v-if="isCapsLockOn"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-apple-keyboard-caps</v-icon>
                {{ $t('caps_lock_active') }}
              </v-chip>
            </div>

            <v-text-field
              id="auth-login-password"
              v-model="auth.model.password"
              name="password"
              :type="show_password ? 'text' : 'password'"
              autocomplete="current-password"
              density="comfortable"
              variant="outlined"
              rounded="xl"
              color="#1565C0"
              prepend-inner-icon="mdi-key-outline"
              :append-inner-icon="show_password ? 'mdi-eye-off-outline' : 'mdi-eye-outline'"
              placeholder="••••••••"
              :error-messages="passwordErrors"
              hide-details="auto"
              class="auth-input-field"
              @click:append-inner="show_password = !show_password"
              @update:model-value="onCredentialInput('password')"
              @blur="v$.auth.model.password.$touch()"
              @keyup="checkCapsLock"
              @keydown="checkCapsLock"
            ></v-text-field>
          </div>

          <!-- Remember Workstation & Forgot Password Row -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 my-2 px-1">
            <v-checkbox
              v-model="rememberWorkstation"
              density="compact"
              color="#1565C0"
              hide-details
              class="auth-checkbox"
            >
              <template #label>
                <span class="text-caption text-medium-emphasis font-weight-medium">
                  {{ $t('remember_workstation') }}
                </span>
              </template>
            </v-checkbox>

            <button
              type="button"
              class="auth-forgot-link text-caption font-weight-bold"
              @click="openForgotView"
            >
              {{ $t('forget_password?') }}
            </button>
          </div>

          <!-- Primary Sign In Button -->
          <v-btn
            type="submit"
            block
            height="48"
            rounded="xl"
            elevation="0"
            color="#1565C0"
            class="auth-submit-btn font-weight-bold mt-4 mb-2"
            :style="{ color: '#FFFFFF' }"
            :loading="loading"
            :disabled="loading || rateLimitSeconds > 0"
            prepend-icon="mdi-shield-check-outline"
          >
            <span class="text-subtitle-2 font-weight-bold text-uppercase" style="letter-spacing: 0.05em;">
              {{ $t('secure_sign_in') }}
            </span>
          </v-btn>

          <!-- Dedicated Recovery Forgotten Password Button -->
          <v-btn
            type="button"
            block
            height="44"
            rounded="xl"
            variant="tonal"
            color="#1565C0"
            class="auth-recovery-cta-btn text-none font-weight-bold mb-4"
            prepend-icon="mdi-email-lock-outline"
            @click="openForgotView"
          >
            {{ $t('recover_forgotten_password') }}
          </v-btn>
        </v-form>

        <v-divider class="my-4 opacity-20"></v-divider>

        <!-- Footer Trust Seals & Version (CLAUDE.md hex #1565C0) -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 pt-1">
          <div class="d-flex align-center ga-1 text-caption text-medium-emphasis">
            <v-icon size="14" color="success">mdi-shield-lock-outline</v-icon>
            <span style="font-size: 0.72rem;">{{ $t('secure_enterprise_access') }}</span>
          </div>

          <div class="d-flex align-center ga-1">
            <v-chip
              size="x-small"
              color="#1565C0"
              variant="tonal"
              class="font-weight-bold"
            >
              v{{ main.app_version }}
            </v-chip>

            <v-chip
              size="x-small"
              color="#1565C0"
              variant="tonal"
              class="font-weight-medium"
            >
              <v-icon start size="12" color="#1565C0">mdi-robot-outline</v-icon>
              {{ $t('powered_by_ai') }}
            </v-chip>
          </div>
        </div>
      </div>

      <!-- ============================================================== -->
      <!-- VIEW 2: FORGOT PASSWORD & SUPPORT CONTACT RECOVERY VIEW        -->
      <!-- ============================================================== -->
      <div v-else key="forgot-view" class="auth-view-pane">
        <!-- Back to Sign In Action -->
        <div class="mb-3">
          <v-btn
            variant="text"
            size="small"
            rounded="xl"
            color="#1565C0"
            prepend-icon="mdi-arrow-left"
            class="px-2 text-none font-weight-bold auth-back-btn"
            @click="closeForgotView"
          >
            {{ $t('back_to_sign_in') }}
          </v-btn>
        </div>

        <!-- Forgot Password Header -->
        <div class="d-flex align-center ga-3 mb-4">
          <div class="auth-recovery-emblem d-flex align-center justify-center flex-shrink-0">
            <v-icon size="24" color="#1565C0">mdi-lock-reset</v-icon>
          </div>
          <div class="min-w-0">
            <h2 class="text-h6 font-weight-bold leading-tight mb-0.5">
              {{ $t('forgot_password_title') }}
            </h2>
            <p class="text-caption text-medium-emphasis mb-0">
              {{ $t('forgot_password_subtitle') }}
            </p>
          </div>
        </div>

        <!-- Direct Support Contact Card (Live Company Settings) -->
        <div class="auth-support-card pa-4 rounded-xl mb-4">
          <div class="d-flex align-center ga-2 mb-1">
            <v-icon size="17" color="#1565C0">mdi-headset</v-icon>
            <span class="text-subtitle-2 font-weight-bold">
              {{ $t('support_contact_title') }}
            </span>
          </div>
          <p class="text-caption text-medium-emphasis mb-3">
            {{ $t('support_contact_subtitle') }}
          </p>

          <!-- Support Identity & Copy Phone Strip -->
          <div class="auth-support-identity d-flex align-center justify-space-between flex-wrap ga-2 pa-3 rounded-lg mb-3">
            <div class="d-flex align-center ga-2 min-w-0">
              <v-avatar size="36" color="#1565C0" variant="tonal" class="flex-shrink-0">
                <v-icon size="20" color="#1565C0">mdi-account-tie-outline</v-icon>
              </v-avatar>
              <div class="min-w-0">
                <div class="text-body-2 font-weight-bold text-truncate">
                  {{ supportContactName }}
                </div>
                <div class="text-caption text-medium-emphasis auth-phone-mono">
                  {{ supportPhone }}
                </div>
              </div>
            </div>

            <v-btn
              size="x-small"
              :variant="phoneCopied ? 'flat' : 'tonal'"
              :color="phoneCopied ? 'success' : '#1565C0'"
              rounded="xl"
              class="text-none font-weight-bold auth-copy-btn"
              :prepend-icon="phoneCopied ? 'mdi-check' : 'mdi-content-copy'"
              @click="copySupportPhone"
            >
              {{ phoneCopied ? $t('phone_copied') : $t('copy_phone') }}
            </v-btn>
          </div>

          <!-- Support CTAs: WhatsApp + Direct Phone Call -->
          <div class="d-flex flex-column flex-sm-row ga-2">
            <v-btn
              :href="whatsappHref"
              target="_blank"
              rel="noopener noreferrer"
              color="#25D366"
              variant="flat"
              rounded="xl"
              height="40"
              class="auth-cta-btn text-none font-weight-bold flex-grow-1"
              :style="{ color: '#FFFFFF' }"
              prepend-icon="mdi-whatsapp"
            >
              {{ $t('contact_via_whatsapp') }}
            </v-btn>

            <v-btn
              :href="telHref"
              color="#1565C0"
              variant="tonal"
              rounded="xl"
              height="40"
              class="auth-cta-btn text-none font-weight-bold flex-grow-1"
              prepend-icon="mdi-phone-outline"
            >
              {{ $t('call_support') }}
            </v-btn>
          </div>
        </div>

        <!-- Recovery Mail Section -->
        <div class="d-flex align-center ga-3 my-4">
          <v-divider class="opacity-25"></v-divider>
          <span class="text-caption text-medium-emphasis font-weight-semibold text-no-wrap d-inline-flex align-center ga-1">
            <v-icon size="14" color="#1565C0">mdi-email-lock-outline</v-icon>
            <span>{{ $t('recovery_mail_option_title') }}</span>
          </span>
          <v-divider class="opacity-25"></v-divider>
        </div>

        <!-- Self-Service Recovery Confirmation State -->
        <div v-if="forgotStatus === 'sent'" class="auth-recovery-result pa-4 rounded-xl text-center">
          <v-avatar size="46" color="success" variant="tonal" class="mb-2">
            <v-icon size="24" color="success">mdi-email-check-outline</v-icon>
          </v-avatar>
          <div class="text-subtitle-2 font-weight-bold mb-1">
            {{ $t('recovery_email_sent_title') }}
          </div>
          <p class="text-caption text-medium-emphasis mb-3">
            {{ $t('recovery_email_sent_desc') }}
          </p>
          <v-btn
            variant="tonal"
            color="#1565C0"
            rounded="xl"
            size="small"
            class="text-none font-weight-bold"
            prepend-icon="mdi-arrow-left"
            @click="closeForgotView"
          >
            {{ $t('back_to_sign_in') }}
          </v-btn>
        </div>

        <!-- Self-Service Alerts (Recovery Disabled / Daily Limit Reached / SMTP Fallback) + Recovery Mail Form -->
        <div v-else>
          <!-- 403 Recovery Disabled by Admin -->
          <v-expand-transition>
            <v-alert
              v-if="forgotStatus === 'recovery_disabled'"
              type="warning"
              variant="tonal"
              rounded="xl"
              density="compact"
              icon="mdi-shield-lock-outline"
              class="mb-3"
              role="alert"
            >
              <div class="text-caption font-weight-medium">
                {{ $t('forgot_recovery_disabled_notice') }}
              </div>
              <div class="text-caption font-weight-bold mt-1">
                {{ supportContactName }} · {{ supportPhone }}
              </div>
            </v-alert>
          </v-expand-transition>

          <!-- 429 Daily Recovery Limit Reached -->
          <v-expand-transition>
            <v-alert
              v-if="forgotStatus === 'daily_limit_reached'"
              type="warning"
              variant="tonal"
              rounded="xl"
              density="compact"
              icon="mdi-speedometer"
              class="mb-3"
              role="alert"
            >
              <div class="text-caption font-weight-medium">
                {{ $t('forgot_daily_limit_notice', { sent: dailyLimitInfo.sent_today, limit: dailyLimitInfo.daily_limit }) }}
              </div>
              <div class="text-caption font-weight-bold mt-1">
                {{ supportContactName }} · {{ supportPhone }}
              </div>
            </v-alert>
          </v-expand-transition>

          <!-- SMTP Delivery Unavailable Fallback -->
          <v-expand-transition>
            <v-alert
              v-if="forgotStatus === 'smtp_fallback'"
              type="warning"
              variant="tonal"
              rounded="xl"
              density="compact"
              icon="mdi-email-alert-outline"
              class="mb-3"
              role="alert"
            >
              <div class="text-caption font-weight-medium">
                {{ $t('recovery_email_smtp_fallback') }}
              </div>
              <div class="text-caption font-weight-bold mt-1">
                {{ supportContactName }} · {{ supportPhone }}
              </div>
            </v-alert>
          </v-expand-transition>

          <v-expand-transition>
            <v-alert
              v-if="forgotError"
              type="error"
              variant="tonal"
              rounded="xl"
              density="compact"
              icon="mdi-alert-circle-outline"
              class="mb-3"
              role="alert"
            >
              <div class="text-caption font-weight-medium">{{ forgotError }}</div>
            </v-alert>
          </v-expand-transition>

          <v-form @submit.prevent="submitForgotPassword" novalidate>
            <div class="mb-3">
              <label
                for="auth-recovery-email"
                class="text-caption font-weight-bold text-medium-emphasis mb-1 ml-1 d-flex align-center ga-1"
              >
                <v-icon size="14" color="#1565C0">mdi-email-outline</v-icon>
                <span>{{ $t('enter_your_e_mail') }}</span>
              </label>
              <v-text-field
                id="auth-recovery-email"
                v-model="recoveryEmail"
                name="recovery_email"
                type="email"
                autocomplete="email"
                density="comfortable"
                variant="outlined"
                rounded="xl"
                color="#1565C0"
                prepend-inner-icon="mdi-email-fast-outline"
                placeholder="name@company.com"
                :error-messages="recoveryEmailErrors"
                hide-details="auto"
                class="auth-input-field"
                @update:model-value="onRecoveryEmailInput"
                @blur="v$.recoveryEmail.$touch()"
              ></v-text-field>
            </div>

            <v-btn
              type="submit"
              block
              height="44"
              rounded="xl"
              elevation="0"
              color="#1565C0"
              class="auth-submit-btn text-none font-weight-bold"
              :style="{ color: '#FFFFFF' }"
              :loading="forgotLoading"
              :disabled="forgotLoading || forgotRateLimitSeconds > 0"
              prepend-icon="mdi-send-outline"
            >
              {{ $t('send_recovery_email_btn') }}
            </v-btn>
          </v-form>
        </div>
      </div>
    </transition>
  </div>
</template>

<script>
import axios from "axios";
import useVuelidate from "@vuelidate/core";
import { email, required, maxLength, minLength } from "@vuelidate/validators";
import { useAuth } from "@/stores/Auth";
import { useMain } from "@/stores/Main";

const FALLBACK_SUPPORT_NAME = "ELBACHIR NOUBAA";
const FALLBACK_SUPPORT_PHONE = "+212 616-550828";

export default {
  name: "LoginForm",
  props: {
    branding: {
      type: Object,
      default: null,
    },
  },
  setup() {
    return {
      v$: useVuelidate(),
    };
  },
  data() {
    return {
      viewMode: "login", // 'login' | 'forgot'
      show_password: false,
      loading: false,
      errorType: null, // null | 'invalid' | 'disabled' | 'rate_limited'
      rateLimitSeconds: 0,
      rateLimitTimer: null,
      isCapsLockOn: false,
      rememberWorkstation: true,
      showResetSuccessBanner: false,

      // Forgot password & support contact state
      recoveryEmail: "",
      forgotLoading: false,
      forgotStatus: "idle", // 'idle' | 'sent' | 'smtp_fallback' | 'recovery_disabled' | 'daily_limit_reached'
      forgotError: null,
      dailyLimitInfo: { sent_today: 0, daily_limit: 10 },
      forgotRateLimitSeconds: 0,
      forgotRateLimitTimer: null,
      phoneCopied: false,
      phoneCopyTimer: null,

      // Local fallback branding when mounted standalone without Layout prop
      localBranding: null,
    };
  },
  computed: {
    auth() {
      return useAuth();
    },
    main() {
      return useMain();
    },
    resolvedBranding() {
      return this.branding || this.localBranding || {};
    },
    companyDisplayName() {
      return (this.resolvedBranding.company_name || "").trim() || "Jupiter ERP";
    },
    hasCustomLogo() {
      return Boolean(
        this.resolvedBranding.logo_invoice_body_url || this.resolvedBranding.logo_invoice_url
      );
    },
    currentLogo() {
      if (this.resolvedBranding.logo_invoice_body_url) {
        return this.resolvedBranding.logo_invoice_body_url;
      }
      if (this.resolvedBranding.logo_invoice_url) {
        return this.resolvedBranding.logo_invoice_url;
      }
      return this.main.is_dark
        ? "/images/white-jupiter-logo.png"
        : "/images/main-transparent-jupiter-logo.png";
    },
    supportContactName() {
      return (this.resolvedBranding.support_contact_name || "").trim() || FALLBACK_SUPPORT_NAME;
    },
    supportPhone() {
      return (this.resolvedBranding.support_phone || "").trim() || FALLBACK_SUPPORT_PHONE;
    },
    supportWhatsapp() {
      return (
        (this.resolvedBranding.support_whatsapp || "").trim() ||
        this.supportPhone ||
        FALLBACK_SUPPORT_PHONE
      );
    },
    whatsappHref() {
      const digits = this.supportWhatsapp.replace(/\D/g, "");
      const text = encodeURIComponent(this.$t("whatsapp_help_prefill"));
      return `https://wa.me/${digits}?text=${text}`;
    },
    telHref() {
      const cleaned = this.supportPhone.replace(/[^\d+]/g, "");
      return `tel:${cleaned}`;
    },
    currentLang() {
      const code = String(this.main.lang?.code || this.$i18n?.locale || "en")
        .trim()
        .toLowerCase()
        .slice(0, 2);
      return ["en", "fr", "es"].includes(code) ? code : "en";
    },
    inlineErrorIcon() {
      if (this.errorType === "disabled") return "mdi-account-lock-outline";
      if (this.errorType === "rate_limited") return "mdi-timer-lock-outline";
      return "mdi-alert-circle-outline";
    },
    emailErrors() {
      return this.v$.auth.model.email.$errors.map((e) =>
        this.mapValidationError(e, "email")
      );
    },
    passwordErrors() {
      return this.v$.auth.model.password.$errors.map((e) =>
        this.mapValidationError(e, "password")
      );
    },
    recoveryEmailErrors() {
      return this.v$.recoveryEmail.$errors.map((e) =>
        this.mapValidationError(e, "email")
      );
    },
  },
  watch: {
    "$route.query": {
      immediate: true,
      handler(query) {
        if (!query) return;
        if (query.reset === "success") {
          this.showResetSuccessBanner = true;
          this.viewMode = "login";
        }
        if (typeof query.email === "string" && query.email.trim()) {
          this.auth.model.email = query.email.trim();
          this.recoveryEmail = query.email.trim();
        }
      },
    },
  },
  mounted() {
    if (!this.branding) {
      this.fetchFallbackBranding();
    }
    try {
      if (localStorage.getItem("remember_workstation") !== null) {
        this.rememberWorkstation = localStorage.getItem("remember_workstation") === "true";
      }
      const savedEmail = localStorage.getItem("last_auth_email");
      if (savedEmail && !this.auth.model.email) {
        this.auth.model.email = savedEmail;
      }
    } catch (_) {}
  },
  beforeUnmount() {
    this.clearRateLimitTimer();
    this.clearForgotRateLimitTimer();
    if (this.phoneCopyTimer) {
      clearTimeout(this.phoneCopyTimer);
      this.phoneCopyTimer = null;
    }
  },
  methods: {
    mapValidationError(err, field) {
      const validator = err?.$validator;
      if (validator === "required") return this.$t("field_required");
      if (field === "password") {
        if (validator === "minLength") return this.$t("password_min_6");
        if (validator === "maxLength") return this.$t("login_error");
        return this.$t("login_error");
      }
      if (validator === "email" || validator === "minLength" || validator === "maxLength") {
        return this.$t("invalid_email");
      }
      return this.$t("invalid_email");
    },
    async fetchFallbackBranding() {
      try {
        const { data } = await axios.get("/api/public/company-logos");
        if (data && typeof data === "object") {
          this.localBranding = data;
        }
      } catch (_) {}
    },
    checkCapsLock(e) {
      if (e && typeof e.getModifierState === "function") {
        this.isCapsLockOn = e.getModifierState("CapsLock");
      }
    },
    onCredentialInput(field) {
      this.v$.auth.model[field].$touch();
      if (this.errorType && this.errorType !== "rate_limited") {
        this.errorType = null;
      }
    },
    onRecoveryEmailInput() {
      this.v$.recoveryEmail.$touch();
      if (this.forgotError && this.forgotRateLimitSeconds <= 0) {
        this.forgotError = null;
      }
      if (
        this.forgotStatus === "recovery_disabled" ||
        this.forgotStatus === "daily_limit_reached" ||
        this.forgotStatus === "smtp_fallback"
      ) {
        this.forgotStatus = "idle";
      }
    },
    clearLoginError() {
      this.errorType = null;
    },
    dismissResetSuccessBanner() {
      this.showResetSuccessBanner = false;
      if (this.$route?.query?.reset) {
        const nextQuery = { ...this.$route.query };
        delete nextQuery.reset;
        this.$router.replace({ query: nextQuery }).catch(() => {});
      }
    },
    startRateLimitCountdown(seconds) {
      this.clearRateLimitTimer();
      this.rateLimitSeconds = Math.max(1, Number(seconds) || 60);
      this.errorType = "rate_limited";
      this.rateLimitTimer = setInterval(() => {
        if (this.rateLimitSeconds <= 1) {
          this.clearRateLimitTimer();
          this.rateLimitSeconds = 0;
          if (this.errorType === "rate_limited") {
            this.errorType = null;
          }
        } else {
          this.rateLimitSeconds -= 1;
        }
      }, 1000);
    },
    clearRateLimitTimer() {
      if (this.rateLimitTimer) {
        clearInterval(this.rateLimitTimer);
        this.rateLimitTimer = null;
      }
    },
    startForgotRateLimitCountdown(seconds) {
      this.clearForgotRateLimitTimer();
      this.forgotRateLimitSeconds = Math.max(1, Number(seconds) || 60);
      this.forgotError = this.$t("login_rate_limited", {
        seconds: this.forgotRateLimitSeconds,
      });
      this.forgotRateLimitTimer = setInterval(() => {
        if (this.forgotRateLimitSeconds <= 1) {
          this.clearForgotRateLimitTimer();
          this.forgotRateLimitSeconds = 0;
          this.forgotError = null;
        } else {
          this.forgotRateLimitSeconds -= 1;
          this.forgotError = this.$t("login_rate_limited", {
            seconds: this.forgotRateLimitSeconds,
          });
        }
      }, 1000);
    },
    clearForgotRateLimitTimer() {
      if (this.forgotRateLimitTimer) {
        clearInterval(this.forgotRateLimitTimer);
        this.forgotRateLimitTimer = null;
      }
    },
    openForgotView() {
      this.recoveryEmail = (this.auth.model.email || "").trim();
      this.forgotStatus = "idle";
      this.forgotError = null;
      this.dailyLimitInfo = { sent_today: 0, daily_limit: 10 };
      this.v$.recoveryEmail.$reset();
      this.viewMode = "forgot";
    },
    closeForgotView() {
      this.viewMode = "login";
      this.forgotStatus = "idle";
      this.forgotError = null;
      this.dailyLimitInfo = { sent_today: 0, daily_limit: 10 };
    },
    async copySupportPhone() {
      const text = this.supportPhone;
      try {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
          await navigator.clipboard.writeText(text);
        } else {
          const el = document.createElement("textarea");
          el.value = text;
          el.setAttribute("readonly", "");
          el.style.position = "fixed";
          el.style.opacity = "0";
          document.body.appendChild(el);
          el.select();
          document.execCommand("copy");
          document.body.removeChild(el);
        }
        this.phoneCopied = true;
        if (this.phoneCopyTimer) clearTimeout(this.phoneCopyTimer);
        this.phoneCopyTimer = setTimeout(() => {
          this.phoneCopied = false;
        }, 2500);
      } catch (_) {}
    },
    async submit() {
      if (this.loading || this.rateLimitSeconds > 0) return;

      const isValid = await this.v$.auth.$validate();
      if (!isValid) return;

      this.loading = true;
      this.errorType = null;

      try {
        localStorage.setItem("remember_workstation", this.rememberWorkstation ? "true" : "false");
        if (this.rememberWorkstation && this.auth.model.email) {
          localStorage.setItem("last_auth_email", this.auth.model.email.trim());
        } else {
          localStorage.removeItem("last_auth_email");
        }
      } catch (_) {}

      try {
        await this.auth.login({
          email: (this.auth.model.email || "").trim(),
          password: this.auth.model.password || "",
        });
        this.auth.model.password = null;
        this.v$.auth.$reset();
        this.$router.push({ name: "index" });
      } catch (error) {
        this.auth.model.password = null;
        const status = error?.response?.status;
        const data = error?.response?.data || {};
        if (status === 403 && data.disabled) {
          this.errorType = "disabled";
        } else if (status === 429) {
          const retryAfter =
            Number(data.retry_after) ||
            Number(error?.response?.headers?.["retry-after"]) ||
            60;
          this.startRateLimitCountdown(retryAfter);
        } else {
          this.errorType = "invalid";
        }
      } finally {
        this.loading = false;
      }
    },
    async submitForgotPassword() {
      if (this.forgotLoading || this.forgotRateLimitSeconds > 0) return;

      const isValid = await this.v$.recoveryEmail.$validate();
      if (!isValid) return;

      this.forgotLoading = true;
      this.forgotError = null;
      this.forgotStatus = "idle";

      try {
        const res = await this.auth.forget_password(
          this.recoveryEmail.trim(),
          this.currentLang
        );
        if (res && (res.recovery_disabled || res.mail_error === "recovery_disabled")) {
          this.forgotStatus = "recovery_disabled";
        } else if (res && (res.daily_limit_reached || res.mail_error === "daily_limit_reached")) {
          this.dailyLimitInfo = {
            sent_today: Number(res.sent_today ?? 0),
            daily_limit: Number(res.daily_limit ?? 10),
          };
          this.forgotStatus = "daily_limit_reached";
        } else if (res && res.mail_sent === false) {
          this.forgotStatus = "smtp_fallback";
        } else {
          this.forgotStatus = "sent";
        }
      } catch (error) {
        const status = error?.response?.status;
        const data = error?.response?.data || {};
        if (
          (status === 403 && (data.recovery_disabled !== false)) ||
          data.recovery_disabled === true ||
          data.mail_error === "recovery_disabled"
        ) {
          this.forgotStatus = "recovery_disabled";
        } else if (
          status === 429 &&
          (data.daily_limit_reached === true || data.mail_error === "daily_limit_reached")
        ) {
          this.dailyLimitInfo = {
            sent_today: Number(data.sent_today ?? 0),
            daily_limit: Number(data.daily_limit ?? 10),
          };
          this.forgotStatus = "daily_limit_reached";
        } else if (status === 429) {
          const retryAfter =
            Number(data.retry_after) ||
            Number(error?.response?.headers?.["retry-after"]) ||
            60;
          this.startForgotRateLimitCountdown(retryAfter);
        } else if (status === 422) {
          const firstValidationErr = data.errors
            ? Object.values(data.errors).flat()[0]
            : null;
          this.forgotError =
            firstValidationErr || data.message || this.$t("invalid_email");
        } else {
          this.forgotStatus = "smtp_fallback";
        }
      } finally {
        this.forgotLoading = false;
      }
    },
  },
  validations() {
    return {
      auth: {
        model: {
          email: {
            required,
            email,
            minLength: minLength(5),
            maxLength: maxLength(150),
          },
          password: {
            required,
            minLength: minLength(6),
            maxLength: maxLength(250),
          },
        },
      },
      recoveryEmail: {
        required,
        email,
        minLength: minLength(5),
        maxLength: maxLength(150),
      },
    };
  },
};
</script>

<style lang="scss" scoped>
.auth-form-container {
  max-width: 420px;
}

/* View Swap Transition (Emil Design Eng: transform + opacity only, <= 200ms) */
.auth-view-swap-enter-active,
.auth-view-swap-leave-active {
  transition: opacity 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.auth-view-swap-enter-from {
  opacity: 0;
  transform: translateY(8px);
}

.auth-view-swap-leave-to {
  opacity: 0;
  transform: translateY(-6px);
}

/* Brand Header */
.auth-logo-badge {
  width: 88px;
  height: 88px;
  padding: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 22px;
  background: rgba(21, 101, 192, 0.06);
  border: 1px solid rgba(21, 101, 192, 0.16);
  box-shadow: 0 10px 24px -10px rgba(13, 71, 161, 0.2);
}

.auth-form-dark .auth-logo-badge {
  background: rgba(66, 165, 245, 0.1);
  border-color: rgba(255, 255, 255, 0.14);
  box-shadow: 0 12px 28px -10px rgba(0, 0, 0, 0.55);

  &.is-custom-logo {
    background: rgba(255, 255, 255, 0.94);
    border-color: rgba(255, 255, 255, 0.4);
  }
}

.auth-title-gradient {
  letter-spacing: -0.02em;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 55%, #00838F 100%);
  -webkit-background-clip: text;
  background-clip: text;
  -webkit-text-fill-color: transparent;
}

.auth-form-dark .auth-title-gradient {
  background: linear-gradient(135deg, #60A5FA 0%, #93C5FD 55%, #67E8F9 100%);
  -webkit-background-clip: text;
  background-clip: text;
  -webkit-text-fill-color: transparent;
}

/* Sanctum Security Pill */
.auth-sanctum-pill {
  background: rgba(21, 101, 192, 0.07);
  border: 1px solid rgba(21, 101, 192, 0.18);
}

.auth-form-dark .auth-sanctum-pill {
  background: rgba(66, 165, 245, 0.12);
  border-color: rgba(96, 165, 250, 0.24);
}

.auth-sanctum-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background-color: #10B981;
  box-shadow: 0 0 6px rgba(16, 185, 129, 0.75);
}

/* AddCharge Outlined Rounded Inputs */
.auth-input-field {
  :deep(.v-field) {
    border-radius: 16px !important;
    transition: border-color 180ms ease, box-shadow 180ms ease;
  }

  :deep(.v-field--focused) {
    box-shadow: 0 0 0 3px rgba(21, 101, 192, 0.16);
  }
}

.auth-form-dark .auth-input-field {
  :deep(.v-field--focused) {
    box-shadow: 0 0 0 3px rgba(66, 165, 245, 0.22);
  }
}

.auth-checkbox {
  :deep(.v-selection-control) {
    min-height: 28px;
  }
}

.auth-forgot-link {
  appearance: none;
  border: 0;
  background: transparent;
  padding: 4px 6px;
  border-radius: 8px;
  color: #1565C0;
  cursor: pointer;
  transition: color 160ms ease, background-color 160ms ease;

  &:focus-visible {
    outline: 2px solid #1565C0;
    outline-offset: 2px;
  }
}

.auth-form-dark .auth-forgot-link {
  color: #60A5FA;

  &:focus-visible {
    outline-color: #60A5FA;
  }
}

@media (hover: hover) and (pointer: fine) {
  .auth-forgot-link:hover {
    background: rgba(21, 101, 192, 0.08);
    text-decoration: underline;
  }

  .auth-form-dark .auth-forgot-link:hover {
    background: rgba(96, 165, 250, 0.12);
  }
}

/* Submit & CTA Buttons */
.auth-submit-btn {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 60%, #1976D2 100%) !important;
  box-shadow: 0 10px 22px -8px rgba(21, 101, 192, 0.5) !important;
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1), box-shadow 180ms ease !important;

  &:active:not(:disabled) {
    transform: scale(0.97);
  }
}

@media (hover: hover) and (pointer: fine) {
  .auth-submit-btn:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 14px 26px -8px rgba(21, 101, 192, 0.6) !important;
  }
}

.auth-cta-btn,
.auth-copy-btn,
.auth-back-btn,
.auth-recovery-cta-btn {
  transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1) !important;

  &:active {
    transform: scale(0.97);
  }
}

/* Recovery Header & Support Card */
.auth-recovery-emblem {
  width: 46px;
  height: 46px;
  border-radius: 14px;
  background: rgba(21, 101, 192, 0.1);
  border: 1px solid rgba(21, 101, 192, 0.2);
}

.auth-form-dark .auth-recovery-emblem {
  background: rgba(66, 165, 245, 0.14);
  border-color: rgba(96, 165, 250, 0.24);
}

.auth-support-card {
  background: #F8FAFC;
  border: 1px solid rgba(21, 101, 192, 0.16);
}

.auth-form-dark .auth-support-card {
  background: rgba(30, 41, 59, 0.65);
  border-color: rgba(255, 255, 255, 0.1);
}

.auth-support-identity {
  background: #FFFFFF;
  border: 1px solid rgba(15, 23, 42, 0.08);
}

.auth-form-dark .auth-support-identity {
  background: rgba(15, 23, 42, 0.55);
  border-color: rgba(255, 255, 255, 0.08);
}

.auth-phone-mono {
  font-variant-numeric: tabular-nums;
  letter-spacing: 0.02em;
}

.auth-recovery-result {
  background: rgba(5, 150, 105, 0.07);
  border: 1px solid rgba(5, 150, 105, 0.22);
}

.auth-form-dark .auth-recovery-result {
  background: rgba(16, 185, 129, 0.1);
  border-color: rgba(16, 185, 129, 0.26);
}

/* Reduced Motion */
@media (prefers-reduced-motion: reduce) {
  .auth-view-swap-enter-active,
  .auth-view-swap-leave-active {
    transition: opacity 150ms ease;
  }

  .auth-view-swap-enter-from,
  .auth-view-swap-leave-to {
    transform: none;
  }

  .auth-submit-btn:hover,
  .auth-submit-btn:active,
  .auth-cta-btn:active,
  .auth-copy-btn:active,
  .auth-back-btn:active,
  .auth-recovery-cta-btn:active {
    transform: none !important;
  }
}
</style>
