<template>
  <AuthLayout v-slot="{ branding }">
    <div
      class="reset-container w-100"
      :class="main.is_dark ? 'reset-dark' : 'reset-light'"
    >
      <transition name="reset-state-swap" mode="out-in">
        <!-- ============================================================ -->
        <!-- STATE 1: VALIDATING RESET LINK (Structural Skeleton Loader)  -->
        <!-- ============================================================ -->
        <div
          v-if="viewState === 'loading'"
          key="state-loading"
          class="reset-skeleton-pane"
          aria-busy="true"
          aria-live="polite"
        >
          <div class="d-flex flex-column align-center mb-5">
            <div class="skel-bone rounded-xl mb-3" style="width: 56px; height: 56px;"></div>
            <div class="skel-bone mb-2" style="width: 66%; height: 22px;"></div>
            <div class="skel-bone mb-3" style="width: 82%; height: 12px;"></div>
            <div class="skel-bone skel-pill" style="width: 210px; height: 28px;"></div>
          </div>

          <div class="mb-3">
            <div class="skel-bone d-block ml-1 mb-2" style="width: 38%; height: 12px;"></div>
            <div class="skel-bone rounded-xl d-block w-100" style="height: 48px;"></div>
          </div>

          <div class="reset-strength-box pa-3 rounded-xl mb-4">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="skel-bone" style="width: 36%; height: 11px;"></div>
              <div class="skel-bone" style="width: 18%; height: 11px;"></div>
            </div>
            <div class="d-flex ga-2 mb-3">
              <div
                v-for="n in 4"
                :key="'seg-' + n"
                class="skel-bone skel-pill flex-grow-1"
                style="height: 8px;"
              ></div>
            </div>
            <div class="reset-rules-grid">
              <div
                v-for="r in 4"
                :key="'rule-' + r"
                class="d-flex align-center ga-2"
              >
                <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
                <div class="skel-bone flex-grow-1" style="height: 11px; max-width: 82%;"></div>
              </div>
            </div>
          </div>

          <div class="mb-2">
            <div class="skel-bone d-block ml-1 mb-2" style="width: 44%; height: 12px;"></div>
            <div class="skel-bone rounded-xl d-block w-100" style="height: 48px;"></div>
          </div>

          <div class="d-flex align-center ga-2 ml-1 mt-2 mb-4">
            <div class="skel-bone skel-circle flex-shrink-0" style="width: 14px; height: 14px;"></div>
            <div class="skel-bone" style="width: 46%; height: 11px;"></div>
          </div>

          <div class="skel-bone rounded-xl d-block w-100 mb-4" style="height: 48px;"></div>

          <div class="d-flex align-center justify-center ga-2 text-caption text-medium-emphasis">
            <v-progress-circular
              indeterminate
              size="14"
              width="2"
              color="#1565C0"
            ></v-progress-circular>
            <span>{{ $t('validating_reset_link') }}</span>
          </div>
        </div>

        <!-- ============================================================ -->
        <!-- STATE 2: INVALID OR EXPIRED RESET LINK + SUPPORT CARD        -->
        <!-- ============================================================ -->
        <div
          v-else-if="viewState === 'invalid'"
          key="state-invalid"
          class="reset-invalid-pane"
          role="alert"
        >
          <div class="text-center mb-5">
            <div
              class="reset-status-emblem mx-auto mb-3 d-flex align-center justify-center"
              :class="invalidReason === 'expired' ? 'is-warning' : 'is-error'"
            >
              <v-icon
                size="30"
                :color="invalidReason === 'expired' ? 'warning' : 'error'"
              >
                {{
                  invalidReason === 'recovery_disabled'
                    ? 'mdi-shield-lock-outline'
                    : (invalidReason === 'expired' ? 'mdi-clock-alert-outline' : 'mdi-link-variant-off')
                }}
              </v-icon>
            </div>

            <h1 class="text-h6 font-weight-bold mb-1">
              {{
                invalidReason === 'recovery_disabled'
                  ? $t('reset_recovery_disabled_title')
                  : (invalidReason === 'expired' ? $t('reset_link_expired_title') : $t('reset_link_invalid_title'))
              }}
            </h1>
            <p class="text-caption text-medium-emphasis px-2 mb-0">
              {{
                invalidReason === 'recovery_disabled'
                  ? $t('reset_recovery_disabled_desc')
                  : $t('reset_link_invalid_desc')
              }}
            </p>
          </div>

          <!-- Direct Support Contact Card (Live Company Settings) -->
          <div class="reset-support-card pa-4 rounded-xl mb-5">
            <div class="d-flex align-center ga-2 mb-1">
              <v-icon size="17" color="#1565C0">mdi-headset</v-icon>
              <span class="text-subtitle-2 font-weight-bold">
                {{ $t('support_contact_title') }}
              </span>
            </div>
            <p class="text-caption text-medium-emphasis mb-3">
              {{ $t('support_contact_subtitle') }}
            </p>

            <div class="reset-support-identity d-flex align-center justify-space-between flex-wrap ga-2 pa-3 rounded-lg mb-3">
              <div class="d-flex align-center ga-2 min-w-0">
                <v-avatar size="36" color="#1565C0" variant="tonal" class="flex-shrink-0">
                  <v-icon size="20" color="#1565C0">mdi-account-tie-outline</v-icon>
                </v-avatar>
                <div class="min-w-0">
                  <div class="text-body-2 font-weight-bold text-truncate">
                    {{ getSupportName(branding) }}
                  </div>
                  <div class="text-caption text-medium-emphasis reset-phone-mono">
                    {{ getSupportPhone(branding) }}
                  </div>
                </div>
              </div>

              <v-btn
                size="x-small"
                :variant="phoneCopied ? 'flat' : 'tonal'"
                :color="phoneCopied ? 'success' : '#1565C0'"
                rounded="xl"
                class="text-none font-weight-bold reset-press-btn"
                :prepend-icon="phoneCopied ? 'mdi-check' : 'mdi-content-copy'"
                @click="copySupportPhone(branding)"
              >
                {{ phoneCopied ? $t('phone_copied') : $t('copy_phone') }}
              </v-btn>
            </div>

            <div class="d-flex flex-column flex-sm-row ga-2">
              <v-btn
                :href="getWhatsappHref(branding)"
                target="_blank"
                rel="noopener noreferrer"
                color="#25D366"
                variant="flat"
                rounded="xl"
                height="40"
                class="reset-press-btn text-none font-weight-bold flex-grow-1"
                :style="{ color: '#FFFFFF' }"
                prepend-icon="mdi-whatsapp"
              >
                {{ $t('contact_via_whatsapp') }}
              </v-btn>

              <v-btn
                :href="getTelHref(branding)"
                color="#1565C0"
                variant="tonal"
                rounded="xl"
                height="40"
                class="reset-press-btn text-none font-weight-bold flex-grow-1"
                prepend-icon="mdi-phone-outline"
              >
                {{ $t('call_support') }}
              </v-btn>
            </div>
          </div>

          <v-btn
            block
            height="46"
            rounded="xl"
            elevation="0"
            color="#1565C0"
            class="reset-submit-btn text-none font-weight-bold"
            :style="{ color: '#FFFFFF' }"
            prepend-icon="mdi-arrow-left"
            @click="goToLogin()"
          >
            {{ $t('back_to_sign_in') }}
          </v-btn>
        </div>

        <!-- ============================================================ -->
        <!-- STATE 3: VALID RESET PASSWORD FORM                           -->
        <!-- ============================================================ -->
        <div v-else-if="viewState === 'form'" key="state-form" class="reset-form-pane">
          <!-- Header -->
          <div class="text-center mb-5">
            <div class="reset-status-emblem is-primary mx-auto mb-3 d-flex align-center justify-center">
              <v-icon size="28" color="#1565C0">mdi-key-change</v-icon>
            </div>
            <h1 class="text-h5 font-weight-bold reset-title-gradient mb-1">
              {{ $t('reset_password_title') }}
            </h1>
            <p class="text-caption text-medium-emphasis mb-3 px-2">
              {{ $t('reset_password_subtitle') }}
            </p>

            <!-- Verified Account Email Chip -->
            <div class="d-flex justify-center">
              <v-chip
                color="#1565C0"
                variant="tonal"
                rounded="xl"
                size="small"
                class="font-weight-semibold reset-email-chip"
              >
                <v-icon start size="14" color="#1565C0">mdi-account-check-outline</v-icon>
                <span class="text-truncate" style="max-width: 280px;">
                  {{ userName ? `${userName} · ${email}` : email }}
                </span>
              </v-chip>
            </div>
          </div>

          <!-- Inline Server Validation / Submission Error -->
          <v-expand-transition>
            <v-alert
              v-if="submitError"
              type="error"
              variant="tonal"
              rounded="xl"
              density="compact"
              closable
              icon="mdi-alert-circle-outline"
              class="mb-4"
              role="alert"
              @click:close="submitError = null"
            >
              <span class="text-caption font-weight-medium">{{ submitError }}</span>
            </v-alert>
          </v-expand-transition>

          <v-form @submit.prevent="submitReset" novalidate>
            <!-- New Password Field (AddCharge Style) -->
            <div class="mb-3">
              <div class="d-flex align-center justify-space-between mb-1 ml-1 ga-2">
                <label
                  for="reset-new-password"
                  class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1"
                >
                  <v-icon size="14" color="#1565C0">mdi-lock-plus-outline</v-icon>
                  <span>{{ $t('new_password') }}</span>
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
                id="reset-new-password"
                v-model="password"
                name="new_password"
                :type="showPassword ? 'text' : 'password'"
                autocomplete="new-password"
                density="comfortable"
                variant="outlined"
                rounded="xl"
                color="#1565C0"
                prepend-inner-icon="mdi-key-outline"
                :append-inner-icon="showPassword ? 'mdi-eye-off-outline' : 'mdi-eye-outline'"
                placeholder="••••••••"
                hide-details="auto"
                class="reset-input-field"
                @click:append-inner="showPassword = !showPassword"
                @keyup="checkCapsLock"
                @keydown="checkCapsLock"
              ></v-text-field>
            </div>

            <!-- Live 4-Segment Password Strength Meter & 4-Rule Checklist -->
            <div class="reset-strength-box pa-3 rounded-xl mb-4">
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="text-caption font-weight-semibold text-medium-emphasis">
                  {{ $t('password_strength') }}
                </span>
                <span
                  v-if="strengthScore > 0"
                  class="text-caption font-weight-bold"
                  :style="{ color: strengthColor }"
                >
                  {{ $t(strengthLabelKey) }}
                </span>
              </div>

              <!-- 4-Segment Bar -->
              <div
                class="reset-strength-segments d-flex ga-1.5 mb-3"
                role="progressbar"
                :aria-valuenow="strengthScore"
                aria-valuemin="0"
                aria-valuemax="4"
                :aria-label="$t('password_strength')"
              >
                <div
                  v-for="seg in 4"
                  :key="'strength-seg-' + seg"
                  class="reset-strength-seg flex-grow-1"
                  :class="{ 'is-filled': seg <= strengthScore }"
                  :style="seg <= strengthScore ? { backgroundColor: strengthColor } : {}"
                ></div>
              </div>

              <!-- 4-Rule Live Checklist -->
              <div class="reset-rules-grid">
                <div
                  v-for="rule in passwordRules"
                  :key="rule.key"
                  class="reset-rule-item d-flex align-center ga-1.5"
                  :class="{ 'is-met': rule.met }"
                >
                  <v-icon
                    size="15"
                    :color="rule.met ? '#059669' : undefined"
                    :class="!rule.met ? 'text-medium-emphasis' : ''"
                  >
                    {{ rule.met ? 'mdi-check-circle' : 'mdi-circle-outline' }}
                  </v-icon>
                  <span class="text-caption">{{ $t(rule.labelKey) }}</span>
                </div>
              </div>
            </div>

            <!-- Confirm New Password Field (AddCharge Style) -->
            <div class="mb-2">
              <label
                for="reset-confirm-password"
                class="text-caption font-weight-bold text-medium-emphasis mb-1 ml-1 d-flex align-center ga-1"
              >
                <v-icon size="14" color="#1565C0">mdi-lock-check-outline</v-icon>
                <span>{{ $t('confirm_new_password') }}</span>
              </label>

              <v-text-field
                id="reset-confirm-password"
                v-model="passwordConfirmation"
                name="confirm_new_password"
                :type="showConfirmPassword ? 'text' : 'password'"
                autocomplete="new-password"
                density="comfortable"
                variant="outlined"
                rounded="xl"
                color="#1565C0"
                prepend-inner-icon="mdi-shield-key-outline"
                :append-inner-icon="showConfirmPassword ? 'mdi-eye-off-outline' : 'mdi-eye-outline'"
                placeholder="••••••••"
                hide-details="auto"
                class="reset-input-field"
                @click:append-inner="showConfirmPassword = !showConfirmPassword"
                @keyup="checkCapsLock"
                @keydown="checkCapsLock"
              ></v-text-field>
            </div>

            <!-- Live Passwords Match Indicator -->
            <div
              class="reset-match-row d-flex align-center ga-1.5 ml-1 mb-4"
              :class="{
                'is-met': passwordsMatch,
                'is-mismatch': passwordConfirmation.length > 0 && !passwordsMatch,
              }"
            >
              <v-icon
                size="15"
                :color="
                  passwordsMatch
                    ? '#059669'
                    : passwordConfirmation.length > 0
                      ? '#DC2626'
                      : undefined
                "
                :class="
                  !passwordsMatch && passwordConfirmation.length === 0
                    ? 'text-medium-emphasis'
                    : ''
                "
              >
                {{
                  passwordsMatch
                    ? 'mdi-check-circle'
                    : passwordConfirmation.length > 0
                      ? 'mdi-close-circle-outline'
                      : 'mdi-circle-outline'
                }}
              </v-icon>
              <span class="text-caption">{{ $t('req_passwords_match') }}</span>
            </div>

            <!-- Submit New Password Button -->
            <v-btn
              type="submit"
              block
              height="48"
              rounded="xl"
              elevation="0"
              color="#1565C0"
              class="reset-submit-btn font-weight-bold mb-3"
              :style="{ color: '#FFFFFF' }"
              :loading="submitting"
              :disabled="submitting || !canSubmit"
              prepend-icon="mdi-shield-check-outline"
            >
              <span class="text-subtitle-2 font-weight-bold text-uppercase" style="letter-spacing: 0.04em;">
                {{ $t('update_password_btn') }}
              </span>
            </v-btn>

            <div class="text-center">
              <v-btn
                variant="text"
                size="small"
                rounded="xl"
                color="#1565C0"
                class="text-none font-weight-bold"
                prepend-icon="mdi-arrow-left"
                @click="goToLogin()"
              >
                {{ $t('back_to_sign_in') }}
              </v-btn>
            </div>
          </v-form>
        </div>

        <!-- ============================================================ -->
        <!-- STATE 4: PASSWORD RESET SUCCESS CONFIRMATION                 -->
        <!-- ============================================================ -->
        <div
          v-else
          key="state-success"
          class="reset-success-pane text-center py-4"
          role="status"
          aria-live="polite"
        >
          <div class="reset-success-emblem mx-auto mb-4 d-flex align-center justify-center">
            <v-icon size="38" color="#059669">mdi-check-decagram</v-icon>
          </div>

          <h1 class="text-h5 font-weight-bold mb-2">
            {{ $t('password_reset_success_title') }}
          </h1>
          <p class="text-body-2 text-medium-emphasis mb-6 px-2">
            {{ $t('password_reset_success_desc') }}
          </p>

          <v-btn
            block
            height="48"
            rounded="xl"
            elevation="0"
            color="#1565C0"
            class="reset-submit-btn font-weight-bold"
            :style="{ color: '#FFFFFF' }"
            prepend-icon="mdi-login-variant"
            @click="goToLogin(true)"
          >
            <span class="text-subtitle-2 font-weight-bold text-uppercase" style="letter-spacing: 0.04em;">
              {{ $t('proceed_to_login') }}
            </span>
          </v-btn>
        </div>
      </transition>
    </div>
  </AuthLayout>
</template>

<script>
import AuthLayout from "@/components/auth/login/Layout.vue";
import { useAuth } from "@/stores/Auth";
import { useMain } from "@/stores/Main";

const FALLBACK_SUPPORT_NAME = "ELBACHIR NOUBAA";
const FALLBACK_SUPPORT_PHONE = "+212 616-550828";

export default {
  name: "ResetPassword",
  components: {
    AuthLayout,
  },
  data() {
    return {
      viewState: "loading", // 'loading' | 'invalid' | 'form' | 'success'
      invalidReason: "invalid", // 'invalid' | 'expired' | 'recovery_disabled'
      token: "",
      email: "",
      userName: "",
      expiresInMinutes: null,

      password: "",
      passwordConfirmation: "",
      showPassword: false,
      showConfirmPassword: false,
      isCapsLockOn: false,
      submitting: false,
      submitError: null,

      phoneCopied: false,
      phoneCopyTimer: null,
    };
  },
  computed: {
    auth() {
      return useAuth();
    },
    main() {
      return useMain();
    },
    ruleMin8() {
      return this.password.length >= 8;
    },
    ruleUpper() {
      return /[A-Z]/.test(this.password);
    },
    ruleLower() {
      return /[a-z]/.test(this.password);
    },
    ruleNumberOrSymbol() {
      return /[0-9!@#$%^&*()_+\-=[\]{};':"\\|,.<>/?`~]/.test(this.password);
    },
    passwordsMatch() {
      return this.password.length > 0 && this.password === this.passwordConfirmation;
    },
    passwordRules() {
      return [
        { key: "min8", met: this.ruleMin8, labelKey: "req_min_8_chars" },
        { key: "upper", met: this.ruleUpper, labelKey: "req_uppercase" },
        { key: "lower", met: this.ruleLower, labelKey: "req_lowercase" },
        { key: "numsym", met: this.ruleNumberOrSymbol, labelKey: "req_number_or_symbol" },
      ];
    },
    strengthScore() {
      if (!this.password) return 0;
      if (!this.ruleMin8) return 1;
      const passed = [
        this.ruleMin8,
        this.ruleUpper,
        this.ruleLower,
        this.ruleNumberOrSymbol,
      ].filter(Boolean).length;
      return Math.max(1, Math.min(4, passed));
    },
    strengthColor() {
      const palette = {
        1: "#DC2626",
        2: "#D97706",
        3: "#0284C7",
        4: "#059669",
      };
      return palette[this.strengthScore] || "#94A3B8";
    },
    strengthLabelKey() {
      const labels = {
        1: "strength_weak",
        2: "strength_fair",
        3: "strength_good",
        4: "strength_strong",
      };
      return labels[this.strengthScore] || "strength_weak";
    },
    canSubmit() {
      return this.ruleMin8 && this.passwordsMatch;
    },
  },
  watch: {
    "$route.query": {
      handler(nextQuery, prevQuery) {
        if (
          nextQuery?.token !== prevQuery?.token ||
          nextQuery?.email !== prevQuery?.email
        ) {
          this.initAndValidateToken();
        }
      },
    },
  },
  mounted() {
    this.initAndValidateToken();
  },
  beforeUnmount() {
    if (this.phoneCopyTimer) {
      clearTimeout(this.phoneCopyTimer);
      this.phoneCopyTimer = null;
    }
  },
  methods: {
    getSupportName(branding) {
      return (branding?.support_contact_name || "").trim() || FALLBACK_SUPPORT_NAME;
    },
    getSupportPhone(branding) {
      return (branding?.support_phone || "").trim() || FALLBACK_SUPPORT_PHONE;
    },
    getSupportWhatsapp(branding) {
      return (
        (branding?.support_whatsapp || "").trim() ||
        (branding?.support_phone || "").trim() ||
        FALLBACK_SUPPORT_PHONE
      );
    },
    getWhatsappHref(branding) {
      const digits = this.getSupportWhatsapp(branding).replace(/\D/g, "");
      const text = encodeURIComponent(this.$t("whatsapp_help_prefill"));
      return `https://wa.me/${digits}?text=${text}`;
    },
    getTelHref(branding) {
      const cleaned = this.getSupportPhone(branding).replace(/[^\d+]/g, "");
      return `tel:${cleaned}`;
    },
    async copySupportPhone(branding) {
      const text = this.getSupportPhone(branding);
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
    checkCapsLock(e) {
      if (e && typeof e.getModifierState === "function") {
        this.isCapsLockOn = e.getModifierState("CapsLock");
      }
    },
    resolveInvalidReason(reason) {
      if (reason === "expired") return "expired";
      if (reason === "recovery_disabled") return "recovery_disabled";
      return "invalid";
    },
    async initAndValidateToken() {
      const query = this.$route?.query || {};
      this.token = typeof query.token === "string" ? query.token.trim() : "";
      this.email = typeof query.email === "string" ? query.email.trim() : "";
      this.submitError = null;
      this.password = "";
      this.passwordConfirmation = "";

      if (!this.token || !this.email) {
        this.invalidReason = "invalid";
        this.viewState = "invalid";
        return;
      }

      this.viewState = "loading";
      try {
        const res = await this.auth.validate_reset_token(this.email, this.token);
        if (res && res.valid) {
          this.userName = res.user_name || "";
          this.expiresInMinutes = res.expires_in_minutes ?? null;
          this.viewState = "form";
        } else {
          this.invalidReason = this.resolveInvalidReason(res?.reason);
          this.viewState = "invalid";
        }
      } catch (error) {
        const data = error?.response?.data || {};
        this.invalidReason = data.recovery_disabled
          ? "recovery_disabled"
          : this.resolveInvalidReason(data.reason);
        this.viewState = "invalid";
      }
    },
    async submitReset() {
      if (this.submitting || !this.canSubmit) return;

      this.submitting = true;
      this.submitError = null;

      try {
        await this.auth.reset_password({
          email: this.email,
          token: this.token,
          password: this.password,
          password_confirmation: this.passwordConfirmation,
        });
        this.password = "";
        this.passwordConfirmation = "";
        // Clear any existing active session so the user signs in cleanly with the new password
        this.auth.clearLocalAuth();
        this.viewState = "success";
      } catch (error) {
        const status = error?.response?.status;
        const data = error?.response?.data || {};
        if (
          data.reason === "expired" ||
          data.reason === "invalid" ||
          data.reason === "recovery_disabled" ||
          (status === 403 && data.recovery_disabled)
        ) {
          this.invalidReason = data.recovery_disabled
            ? "recovery_disabled"
            : this.resolveInvalidReason(data.reason);
          this.viewState = "invalid";
          return;
        }
        const firstValidationErr = data.errors
          ? Object.values(data.errors).flat()[0]
          : null;
        this.submitError =
          firstValidationErr || data.message || this.$t("an_error_occurred");
      } finally {
        this.submitting = false;
      }
    },
    goToLogin(withResetSuccess = false) {
      if (withResetSuccess) {
        this.auth.clearLocalAuth();
        this.$router.push({
          name: "login",
          query: {
            reset: "success",
            ...(this.email ? { email: this.email } : {}),
          },
        });
      } else {
        this.$router.push({ name: "login" });
      }
    },
  },
};
</script>

<style lang="scss" scoped>
.reset-container {
  max-width: 420px;
}

/* State Transition (transform + opacity, <= 200ms) */
.reset-state-swap-enter-active,
.reset-state-swap-leave-active {
  transition: opacity 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.reset-state-swap-enter-from {
  opacity: 0;
  transform: translateY(8px);
}

.reset-state-swap-leave-to {
  opacity: 0;
  transform: translateY(-6px);
}

/* Status Emblems */
.reset-status-emblem {
  width: 58px;
  height: 58px;
  border-radius: 18px;

  &.is-primary {
    background: rgba(21, 101, 192, 0.1);
    border: 1px solid rgba(21, 101, 192, 0.22);
  }

  &.is-warning {
    background: rgba(217, 119, 6, 0.12);
    border: 1px solid rgba(217, 119, 6, 0.28);
  }

  &.is-error {
    background: rgba(220, 38, 38, 0.1);
    border: 1px solid rgba(220, 38, 38, 0.25);
  }
}

.reset-dark .reset-status-emblem.is-primary {
  background: rgba(66, 165, 245, 0.14);
  border-color: rgba(96, 165, 250, 0.28);
}

.reset-success-emblem {
  width: 72px;
  height: 72px;
  border-radius: 22px;
  background: rgba(5, 150, 105, 0.12);
  border: 1px solid rgba(5, 150, 105, 0.28);
  animation: success-pop 240ms cubic-bezier(0.23, 1, 0.32, 1);
}

@keyframes success-pop {
  from {
    opacity: 0;
    transform: scale(0.92);
  }
  to {
    opacity: 1;
    transform: scale(1);
  }
}

.reset-title-gradient {
  letter-spacing: -0.02em;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 55%, #00838F 100%);
  -webkit-background-clip: text;
  background-clip: text;
  -webkit-text-fill-color: transparent;
}

.reset-dark .reset-title-gradient {
  background: linear-gradient(135deg, #60A5FA 0%, #93C5FD 55%, #67E8F9 100%);
  -webkit-background-clip: text;
  background-clip: text;
  -webkit-text-fill-color: transparent;
}

/* AddCharge Outlined Rounded Inputs */
.reset-input-field {
  :deep(.v-field) {
    border-radius: 16px !important;
    transition: border-color 180ms ease, box-shadow 180ms ease;
  }

  :deep(.v-field--focused) {
    box-shadow: 0 0 0 3px rgba(21, 101, 192, 0.16);
  }
}

.reset-dark .reset-input-field {
  :deep(.v-field--focused) {
    box-shadow: 0 0 0 3px rgba(66, 165, 245, 0.22);
  }
}

/* Strength Meter & Live Rules Box */
.reset-strength-box {
  background: #F8FAFC;
  border: 1px solid rgba(15, 23, 42, 0.08);
}

.reset-dark .reset-strength-box {
  background: rgba(30, 41, 59, 0.55);
  border-color: rgba(255, 255, 255, 0.08);
}

.reset-strength-seg {
  height: 6px;
  border-radius: 9999px;
  background: rgba(15, 23, 42, 0.1);
  transition: background-color 200ms ease, transform 180ms cubic-bezier(0.23, 1, 0.32, 1);

  &.is-filled {
    transform: scaleY(1.08);
  }
}

.reset-dark .reset-strength-seg {
  background: rgba(255, 255, 255, 0.12);
}

.reset-rules-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 6px 12px;

  @media (max-width: 420px) {
    grid-template-columns: 1fr;
  }
}

.reset-rule-item {
  color: rgba(15, 23, 42, 0.65);
  transition: color 180ms ease;

  &.is-met {
    color: #059669;
    font-weight: 600;
  }
}

.reset-dark .reset-rule-item {
  color: rgba(226, 232, 240, 0.68);

  &.is-met {
    color: #34D399;
  }
}

.reset-match-row {
  color: rgba(15, 23, 42, 0.62);
  transition: color 180ms ease;

  &.is-met {
    color: #059669;
    font-weight: 600;
  }

  &.is-mismatch {
    color: #DC2626;
    font-weight: 600;
  }
}

.reset-dark .reset-match-row {
  color: rgba(226, 232, 240, 0.66);

  &.is-met {
    color: #34D399;
  }

  &.is-mismatch {
    color: #F87171;
  }
}

/* Support Contact Card */
.reset-support-card {
  background: #F8FAFC;
  border: 1px solid rgba(21, 101, 192, 0.16);
}

.reset-dark .reset-support-card {
  background: rgba(30, 41, 59, 0.65);
  border-color: rgba(255, 255, 255, 0.1);
}

.reset-support-identity {
  background: #FFFFFF;
  border: 1px solid rgba(15, 23, 42, 0.08);
}

.reset-dark .reset-support-identity {
  background: rgba(15, 23, 42, 0.55);
  border-color: rgba(255, 255, 255, 0.08);
}

.reset-phone-mono {
  font-variant-numeric: tabular-nums;
  letter-spacing: 0.02em;
}

/* Primary Submit & Press Feedback */
.reset-submit-btn {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 60%, #1976D2 100%) !important;
  box-shadow: 0 10px 22px -8px rgba(21, 101, 192, 0.5) !important;
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1), box-shadow 180ms ease !important;

  &:active:not(:disabled) {
    transform: scale(0.97);
  }
}

@media (hover: hover) and (pointer: fine) {
  .reset-submit-btn:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 14px 26px -8px rgba(21, 101, 192, 0.6) !important;
  }
}

.reset-press-btn {
  transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1) !important;

  &:active {
    transform: scale(0.97);
  }
}

/* Reduced Motion */
@media (prefers-reduced-motion: reduce) {
  .reset-state-swap-enter-active,
  .reset-state-swap-leave-active {
    transition: opacity 150ms ease;
  }

  .reset-state-swap-enter-from,
  .reset-state-swap-leave-to {
    transform: none;
  }

  .reset-success-emblem {
    animation: none !important;
  }

  .reset-submit-btn:hover,
  .reset-submit-btn:active,
  .reset-press-btn:active {
    transform: none !important;
  }
}
</style>
