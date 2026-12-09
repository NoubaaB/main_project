<template>
  <div
    class="auth-layout-shell d-flex flex-column align-center justify-center"
    :class="main.is_dark ? 'auth-shell-dark' : 'auth-shell-light'"
  >
    <!-- Subtle Atmospheric Backdrop -->
    <div class="auth-ambient-orb orb-primary" aria-hidden="true"></div>
    <div class="auth-ambient-orb orb-secondary" aria-hidden="true"></div>
    <div class="auth-ambient-grid" aria-hidden="true"></div>

    <!-- Top Floating Utility Pill (Language Switcher + Light/Dark Mode Toggle) -->
    <div class="auth-utility-bar d-flex align-center justify-end w-100">
      <div
        class="auth-utility-pill d-inline-flex align-center ga-1 pa-1"
        role="toolbar"
        :aria-label="$t('switch_language')"
      >
        <div
          class="auth-lang-group d-inline-flex align-center ga-1"
          role="group"
          :aria-label="$t('switch_language')"
        >
          <v-icon size="15" class="auth-utility-icon ml-2 mr-1">mdi-translate</v-icon>
          <button
            v-for="langItem in availableLanguages"
            :key="langItem.code"
            type="button"
            class="auth-lang-btn"
            :class="{ 'is-active': currentLangCode === langItem.code }"
            :aria-pressed="currentLangCode === langItem.code"
            :title="getLangLabel(langItem.code)"
            @click="switchLanguage(langItem)"
          >
            {{ langItem.code.toUpperCase() }}
          </button>
        </div>

        <span class="auth-utility-divider mx-1" aria-hidden="true"></span>

        <button
          type="button"
          class="auth-theme-btn theme-toggle-btn"
          :aria-label="$t('toggle_theme')"
          :title="main.is_dark ? $t('light_mode') : $t('dark_mode')"
          @click="main.toggleTheme()"
        >
          <v-icon size="17" :color="main.is_dark ? '#F59E0B' : '#1565C0'">
            {{ main.is_dark ? 'mdi-white-balance-sunny' : 'mdi-weather-night' }}
          </v-icon>
          <v-tooltip activator="parent" location="bottom">
            {{ $t('toggle_theme') }}
          </v-tooltip>
        </button>
      </div>
    </div>

    <!-- Centered Master Auth Card -->
    <v-card class="auth-master-card" elevation="0">
      <v-row no-gutters class="fill-height">
        <!-- ======================================================== -->
        <!-- LEFT COLUMN: Maritime Industrial Brand & Authority Panel -->
        <!-- ======================================================== -->
        <v-col
          cols="12"
          md="6"
          lg="7"
          class="auth-visual-col d-flex flex-column justify-space-between pa-4 pa-sm-7 pa-lg-10"
        >
          <!-- Deep Ocean Scrim & Geometric Contours -->
          <div class="auth-scrim-overlay" aria-hidden="true"></div>
          <div class="auth-ocean-rings" aria-hidden="true"></div>

          <!-- Top Cluster: Dynamic Company Identity & Operational Status -->
          <div class="auth-visual-top d-flex align-center justify-space-between flex-wrap ga-3 position-relative">
            <div class="d-flex align-center ga-3 min-w-0">
              <div
                class="auth-top-logo-tile d-flex align-center justify-center flex-shrink-0"
                :class="hasCustomShowcaseLogo ? 'is-custom-logo' : 'is-default-logo'"
              >
                <v-img
                  :src="showcaseLogoUrl"
                  :alt="showcaseBrandName"
                  width="36"
                  height="36"
                  contain
                ></v-img>
              </div>
              <div class="min-w-0">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="auth-brand-name text-subtitle-1 font-weight-black text-white text-uppercase text-truncate">
                    {{ showcaseBrandName }}
                  </span>
                  <v-chip
                    size="x-small"
                    variant="tonal"
                    color="white"
                    class="font-weight-bold auth-version-chip"
                  >
                    v{{ main.app_version }}
                  </v-chip>
                </div>
                <div class="text-caption text-white auth-suite-label d-flex align-center flex-wrap ga-2">
                  <span>{{ $t('operational_management_suite') }}</span>
                  <span v-if="branding.company_city" class="auth-city-pill d-inline-flex align-center ga-1">
                    <v-icon size="11" color="white">mdi-map-marker-outline</v-icon>
                    <span>{{ branding.company_city }}</span>
                  </span>
                </div>
              </div>
            </div>

            <!-- Live Operational Indicator -->
            <v-chip
              size="small"
              variant="flat"
              class="auth-status-chip text-white font-weight-bold"
            >
              <span class="auth-live-dot mr-2" aria-hidden="true"></span>
              {{ $t('system_status_operational') }}
            </v-chip>
          </div>

          <!-- Center Cluster: 3 Crisp Industrial Feature Cards -->
          <div class="auth-visual-center d-none d-md-flex flex-column ga-3 my-6 my-lg-8 position-relative">
            <div
              v-for="(feature, idx) in showcaseFeatures"
              :key="feature.key"
              class="auth-feature-card d-flex align-center ga-3 pa-3 pa-sm-4 rounded-xl"
              :style="{ animationDelay: `${idx * 55}ms` }"
            >
              <div class="auth-feature-icon-wrap" :class="feature.accentClass">
                <v-icon size="22" :color="feature.iconColor">{{ feature.icon }}</v-icon>
              </div>
              <div class="min-w-0">
                <div class="text-subtitle-2 font-weight-bold text-white leading-tight mb-0.5">
                  {{ $t(feature.titleKey) }}
                </div>
                <div class="text-caption text-white auth-feature-desc">
                  {{ $t(feature.descKey) }}
                </div>
              </div>
            </div>
          </div>

          <!-- Bottom Cluster: Localized Tagline & Certified Industrial Badges -->
          <div class="auth-visual-bottom d-none d-sm-block mt-5 mt-md-0 position-relative">
            <p class="auth-tagline text-body-2 text-white mb-3">
              “{{ $t('login_tagline') }}”
            </p>
            <div class="d-flex align-center flex-wrap ga-2">
              <v-chip
                size="x-small"
                variant="flat"
                class="auth-metric-badge text-white font-weight-semibold"
              >
                <v-icon start size="13" color="cyan-lighten-3">mdi-thermometer-low</v-icon>
                {{ $t('login_badge_chambers') }}
              </v-chip>
              <v-chip
                size="x-small"
                variant="flat"
                class="auth-metric-badge text-white font-weight-semibold"
              >
                <v-icon start size="13" color="teal-lighten-3">mdi-snowflake</v-icon>
                {{ $t('login_badge_tunnels') }}
              </v-chip>
              <v-chip
                size="x-small"
                variant="flat"
                class="auth-metric-badge text-white font-weight-semibold"
              >
                <v-icon start size="13" color="amber-lighten-3">mdi-certificate-outline</v-icon>
                {{ $t('login_badge_haccp') }}
              </v-chip>
            </div>
          </div>
        </v-col>

        <!-- ======================================================== -->
        <!-- RIGHT COLUMN: Reusable Slot (LoginForm or ResetPassword) -->
        <!-- ======================================================== -->
        <v-col
          cols="12"
          md="6"
          lg="5"
          class="auth-form-col d-flex align-center justify-center pa-6 pa-sm-8 pa-lg-10"
        >
          <slot :branding="branding">
            <LoginForm :branding="branding" />
          </slot>
        </v-col>
      </v-row>
    </v-card>
  </div>
</template>

<script>
import axios from "axios";
import annyang from "annyang";
import LoginForm from "./Form.vue";
import { useMain } from "@/stores/Main";

const DEFAULT_BRANDING = {
  logo_invoice_url: null,
  logo_invoice_body_url: null,
  invoice_header_image_url: null,
  company_name: "",
  company_city: "",
  support_contact_name: "ELBACHIR NOUBAA",
  support_phone: "+212 616-550828",
  support_whatsapp: "+212 616-550828",
  support_email: "",
  loaded: false,
};

let cachedPublicBranding = null;

export default {
  name: "LoginLayout",
  components: {
    LoginForm,
  },
  data() {
    return {
      branding: cachedPublicBranding
        ? { ...cachedPublicBranding }
        : { ...DEFAULT_BRANDING },
    };
  },
  computed: {
    main() {
      return useMain();
    },
    availableLanguages() {
      const order = ["en", "fr", "es"];
      const langs = Array.isArray(this.main.langs) ? this.main.langs : [];
      return order
        .map((code) => langs.find((item) => item.code === code))
        .filter(Boolean);
    },
    currentLangCode() {
      return this.main.lang?.code || this.$i18n?.locale || "en";
    },
    hasCustomShowcaseLogo() {
      return Boolean(this.branding.logo_invoice_body_url || this.branding.logo_invoice_url);
    },
    showcaseLogoUrl() {
      return (
        this.branding.logo_invoice_body_url ||
        this.branding.logo_invoice_url ||
        "/images/white-jupiter-logo.png"
      );
    },
    showcaseBrandName() {
      return (this.branding.company_name || "").trim() || "JUPITER";
    },
    showcaseFeatures() {
      return [
        {
          key: "cold-chain",
          icon: "mdi-snowflake",
          iconColor: "#A5F3FC",
          accentClass: "cold-accent",
          titleKey: "cold_chain_telemetry",
          descKey: "cold_chain_desc",
        },
        {
          key: "yield",
          icon: "mdi-scale-balance",
          iconColor: "#99F6E4",
          accentClass: "yield-accent",
          titleKey: "production_yield_control",
          descKey: "production_yield_desc",
        },
        {
          key: "traceability",
          icon: "mdi-shield-check-outline",
          iconColor: "#FDE68A",
          accentClass: "trace-accent",
          titleKey: "traceability_audit",
          descKey: "traceability_desc",
        },
      ];
    },
  },
  mounted() {
    this.fetchBranding();
  },
  methods: {
    async fetchBranding() {
      try {
        const { data } = await axios.get("/api/public/company-logos");
        if (data && typeof data === "object") {
          const next = {
            logo_invoice_url: data.logo_invoice_url || null,
            logo_invoice_body_url: data.logo_invoice_body_url || null,
            invoice_header_image_url: data.invoice_header_image_url || null,
            company_name: (data.company_name || "").trim(),
            company_city: (data.company_city || "").trim(),
            support_contact_name:
              (data.support_contact_name || "").trim() || DEFAULT_BRANDING.support_contact_name,
            support_phone:
              (data.support_phone || "").trim() || DEFAULT_BRANDING.support_phone,
            support_whatsapp:
              (data.support_whatsapp || "").trim() ||
              (data.support_phone || "").trim() ||
              DEFAULT_BRANDING.support_whatsapp,
            support_email: (data.support_email || "").trim(),
            loaded: true,
          };
          cachedPublicBranding = next;
          this.branding = { ...next };
        }
      } catch (_) {
        this.branding.loaded = true;
      }
    },
    getLangLabel(code) {
      const map = {
        en: this.$t("english"),
        fr: this.$t("french"),
        es: this.$t("spanish"),
      };
      return map[code] || code.toUpperCase();
    },
    switchLanguage(langItem) {
      if (!langItem || !langItem.code) return;
      try {
        localStorage.setItem("language", langItem.code);
      } catch (_) {}
      if (this.$vuetify?.locale) {
        this.$vuetify.locale.current = langItem.code;
      }
      if (this.$i18n) {
        this.$i18n.locale = langItem.code;
      }
      try {
        if (annyang && typeof annyang.setLanguage === "function") {
          annyang.setLanguage(langItem.annyang || "fr-FR");
        }
      } catch (_) {}
      this.main.lang = langItem;
    },
  },
};
</script>

<style lang="scss" scoped>
.auth-layout-shell {
  position: relative;
  width: 100%;
  min-height: calc(100vh - 58px);
  padding: 20px 16px 28px;
  overflow-x: hidden;
  overflow-y: auto;
}

.auth-shell-light {
  background: radial-gradient(circle at 12% 16%, rgba(21, 101, 192, 0.08) 0%, #F4F7FB 56%, #EEF3F9 100%);
}

.auth-shell-dark {
  background: radial-gradient(circle at 14% 18%, rgba(21, 101, 192, 0.18) 0%, #0B0F19 64%, #080C15 100%);
}

/* Ambient Orbs & Subtle Grid */
.auth-ambient-orb {
  position: absolute;
  border-radius: 50%;
  filter: blur(72px);
  pointer-events: none;
  z-index: 0;
  will-change: transform;
}

.orb-primary {
  width: 440px;
  height: 440px;
  top: -120px;
  left: -100px;
  background: radial-gradient(circle, rgba(21, 101, 192, 0.22) 0%, rgba(21, 101, 192, 0) 70%);
  animation: drift-ambient 18s ease-in-out infinite alternate;
}

.orb-secondary {
  width: 460px;
  height: 460px;
  bottom: -140px;
  right: -100px;
  background: radial-gradient(circle, rgba(0, 131, 143, 0.2) 0%, rgba(0, 131, 143, 0) 70%);
  animation: drift-ambient 22s ease-in-out infinite alternate-reverse;
}

.auth-ambient-grid {
  position: absolute;
  inset: 0;
  background-image: radial-gradient(rgba(21, 101, 192, 0.11) 1px, transparent 1px);
  background-size: 28px 28px;
  pointer-events: none;
  z-index: 0;
  opacity: 0.6;
}

.auth-shell-dark .auth-ambient-grid {
  background-image: radial-gradient(rgba(96, 165, 250, 0.12) 1px, transparent 1px);
  opacity: 0.45;
}

@keyframes drift-ambient {
  from {
    transform: translate3d(0, 0, 0);
  }
  to {
    transform: translate3d(24px, 16px, 0);
  }
}

/* Floating Top Utility Bar */
.auth-utility-bar {
  position: relative;
  z-index: 2;
  max-width: 1180px;
  margin-bottom: 14px;
}

.auth-utility-pill {
  border-radius: 9999px;
  backdrop-filter: blur(14px);
  -webkit-backdrop-filter: blur(14px);
}

.auth-shell-light .auth-utility-pill {
  background: rgba(255, 255, 255, 0.88);
  border: 1px solid rgba(13, 71, 161, 0.14);
  box-shadow: 0 8px 24px -10px rgba(13, 71, 161, 0.18);
}

.auth-shell-dark .auth-utility-pill {
  background: rgba(19, 27, 46, 0.88);
  border: 1px solid rgba(255, 255, 255, 0.11);
  box-shadow: 0 10px 26px -10px rgba(0, 0, 0, 0.55);
}

.auth-utility-icon {
  color: #1565C0;
}

.auth-shell-dark .auth-utility-icon {
  color: #60A5FA;
}

.auth-lang-btn {
  appearance: none;
  border: 0;
  background: transparent;
  padding: 5px 10px;
  border-radius: 9999px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  line-height: 1;
  cursor: pointer;
  transition: background-color 160ms ease, color 160ms ease, transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}

.auth-shell-light .auth-lang-btn {
  color: #475569;
}

.auth-shell-dark .auth-lang-btn {
  color: #94A3B8;
}

.auth-lang-btn.is-active {
  background: #1565C0;
  color: #FFFFFF !important;
  box-shadow: 0 2px 8px -2px rgba(21, 101, 192, 0.55);
}

.auth-lang-btn:active {
  transform: scale(0.95);
}

.auth-utility-divider {
  display: inline-block;
  width: 1px;
  height: 18px;
  background: rgba(15, 23, 42, 0.12);
}

.auth-shell-dark .auth-utility-divider {
  background: rgba(255, 255, 255, 0.14);
}

.auth-theme-btn {
  appearance: none;
  border: 0;
  width: 30px;
  height: 30px;
  border-radius: 9999px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  background: transparent;
  transition: background-color 160ms ease, transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}

.auth-theme-btn:active {
  transform: scale(0.94);
}

@media (hover: hover) and (pointer: fine) {
  .auth-shell-light .auth-lang-btn:not(.is-active):hover,
  .auth-shell-light .auth-theme-btn:hover {
    background: rgba(21, 101, 192, 0.09);
    color: #0D47A1;
  }

  .auth-shell-dark .auth-lang-btn:not(.is-active):hover,
  .auth-shell-dark .auth-theme-btn:hover {
    background: rgba(255, 255, 255, 0.08);
    color: #F8FAFC;
  }
}

/* Master Card */
.auth-master-card {
  position: relative;
  z-index: 1;
  width: 100%;
  max-width: 1180px;
  min-height: 620px;
  border-radius: 24px !important;
  overflow: hidden;
}

.auth-shell-light .auth-master-card {
  background: #FFFFFF !important;
  border: 1px solid rgba(13, 71, 161, 0.12) !important;
  box-shadow: 0 24px 60px -20px rgba(13, 71, 161, 0.18), 0 4px 16px -6px rgba(15, 23, 42, 0.06) !important;
}

.auth-shell-dark .auth-master-card {
  background: #131B2E !important;
  border: 1px solid rgba(255, 255, 255, 0.1) !important;
  box-shadow: 0 28px 64px -18px rgba(0, 0, 0, 0.65), 0 0 0 1px rgba(255, 255, 255, 0.04) inset !important;
}

/* Left Visual Column */
.auth-visual-col {
  position: relative;
  background: url('/images/login_template.png') center / cover no-repeat;
  overflow: hidden;
  min-height: 580px;

  @media (max-width: 959px) {
    min-height: auto;
  }
}

.auth-scrim-overlay {
  position: absolute;
  inset: 0;
  background: linear-gradient(
    135deg,
    rgba(13, 71, 161, 0.91) 0%,
    rgba(21, 101, 192, 0.86) 52%,
    rgba(0, 131, 143, 0.91) 100%
  );
  backdrop-filter: blur(2px);
  z-index: 1;
}

.auth-shell-dark .auth-scrim-overlay {
  background: linear-gradient(
    135deg,
    rgba(9, 40, 94, 0.94) 0%,
    rgba(13, 71, 161, 0.88) 52%,
    rgba(0, 96, 100, 0.92) 100%
  );
}

.auth-ocean-rings {
  position: absolute;
  right: -130px;
  bottom: -130px;
  width: 380px;
  height: 380px;
  border-radius: 50%;
  border: 1px solid rgba(255, 255, 255, 0.12);
  box-shadow:
    0 0 0 42px rgba(255, 255, 255, 0.03),
    0 0 0 92px rgba(255, 255, 255, 0.02);
  pointer-events: none;
  z-index: 1;
}

.auth-visual-top,
.auth-visual-center,
.auth-visual-bottom {
  z-index: 2;
}

.auth-top-logo-tile {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  padding: 6px;

  &.is-custom-logo {
    background: rgba(255, 255, 255, 0.95);
    box-shadow: 0 6px 18px -6px rgba(0, 0, 0, 0.35);
  }

  &.is-default-logo {
    background: rgba(255, 255, 255, 0.16);
    border: 1px solid rgba(255, 255, 255, 0.3);
    backdrop-filter: blur(8px);
  }
}

.auth-brand-name {
  letter-spacing: 0.08em;
  line-height: 1.2;
}

.auth-version-chip {
  font-size: 10px !important;
  height: 18px !important;
}

.auth-suite-label {
  opacity: 0.88;
  letter-spacing: 0.02em;
}

.auth-city-pill {
  background: rgba(255, 255, 255, 0.14);
  border: 1px solid rgba(255, 255, 255, 0.22);
  padding: 1px 7px;
  border-radius: 9999px;
  font-size: 0.68rem;
}

.auth-status-chip {
  background: rgba(16, 185, 129, 0.22) !important;
  border: 1px solid rgba(110, 231, 183, 0.45);
  backdrop-filter: blur(6px);
  font-size: 0.72rem;
}

.auth-live-dot {
  display: inline-block;
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background-color: #34D399;
  box-shadow: 0 0 8px #34D399;
  animation: pulse-dot 2s ease-out infinite;
}

@keyframes pulse-dot {
  0% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(52, 211, 153, 0.65);
  }
  70% {
    transform: scale(1);
    box-shadow: 0 0 0 6px rgba(52, 211, 153, 0);
  }
  100% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(52, 211, 153, 0);
  }
}

/* Showcase Feature Cards */
.auth-feature-card {
  background: rgba(255, 255, 255, 0.11);
  border: 1px solid rgba(255, 255, 255, 0.2);
  backdrop-filter: blur(10px);
  opacity: 0;
  transform: translateY(8px);
  animation: feature-enter 240ms cubic-bezier(0.23, 1, 0.32, 1) forwards;
  transition: transform 200ms cubic-bezier(0.23, 1, 0.32, 1), background-color 200ms ease, border-color 200ms ease;
}

@keyframes feature-enter {
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

@media (hover: hover) and (pointer: fine) {
  .auth-feature-card:hover {
    transform: translateX(4px);
    background: rgba(255, 255, 255, 0.17);
    border-color: rgba(255, 255, 255, 0.34);
  }
}

.auth-feature-icon-wrap {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;

  &.cold-accent {
    background: rgba(6, 182, 212, 0.24);
    border: 1px solid rgba(165, 243, 252, 0.35);
  }

  &.yield-accent {
    background: rgba(20, 184, 166, 0.24);
    border: 1px solid rgba(153, 246, 228, 0.35);
  }

  &.trace-accent {
    background: rgba(245, 158, 11, 0.24);
    border: 1px solid rgba(253, 230, 138, 0.35);
  }
}

.auth-feature-desc {
  opacity: 0.86;
  line-height: 1.4;
}

/* Bottom Tagline & Badges */
.auth-tagline {
  font-style: italic;
  opacity: 0.92;
  letter-spacing: 0.015em;
  line-height: 1.45;
}

.auth-metric-badge {
  background: rgba(255, 255, 255, 0.15) !important;
  border: 1px solid rgba(255, 255, 255, 0.24);
  backdrop-filter: blur(6px);
  font-size: 0.72rem;
}

/* Right Form Column */
.auth-form-col {
  background: transparent;
}

/* Reduced Motion Accessibility */
@media (prefers-reduced-motion: reduce) {
  .orb-primary,
  .orb-secondary,
  .auth-live-dot {
    animation: none !important;
  }

  .auth-feature-card {
    opacity: 1;
    transform: none;
    animation: none !important;
    transition: background-color 150ms ease, border-color 150ms ease;
  }

  .auth-feature-card:hover {
    transform: none !important;
  }

  .auth-lang-btn:active,
  .auth-theme-btn:active {
    transform: none !important;
  }
}
</style>
