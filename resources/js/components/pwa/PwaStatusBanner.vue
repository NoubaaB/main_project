<template>
  <div class="pwa-status-root">
    <!-- Inline (authenticated) or Floating Overlay (unauthenticated /auth/login) Status Stack -->
    <div
      v-if="!pwa.is_online || pwa.shouldShowInstallBanner"
      :class="[
        'pwa-banner-stack',
        auth.is_auth ? 'pwa-banner-stack--inline' : 'pwa-banner-stack--floating'
      ]"
    >
      <!-- 1. Offline Read-Only Banner with Freshness Timestamp -->
      <v-card
        v-if="!pwa.is_online"
        class="pwa-banner-card pwa-banner-card--offline mb-2"
        :class="main.is_dark ? 'pwa-card--dark' : 'pwa-card--light'"
        rounded="xl"
        elevation="4"
      >
        <div class="pwa-banner-accent pwa-banner-accent--warning"></div>
        <div class="d-flex align-start flex-wrap ga-3 pa-3 pl-4">
          <v-avatar color="warning" size="36" variant="tonal" class="flex-shrink-0 mt-0.5">
            <v-icon size="20" color="warning">mdi-wifi-off</v-icon>
          </v-avatar>

          <div class="flex-grow-1 min-w-0">
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                {{ $t('pwa_offline_readonly_title') }}
              </span>
              <v-chip size="x-small" color="warning" variant="flat" class="font-weight-bold">
                {{ $t('pwa_readonly_badge') }}
              </v-chip>
            </div>

            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('pwa_offline_readonly_desc') }}
            </div>

            <div class="d-flex align-center flex-wrap ga-3 mt-1.5 text-caption text-medium-emphasis">
              <span v-if="pwa.last_online_at" class="d-inline-flex align-center ga-1">
                <v-icon size="13" color="warning">mdi-clock-check-outline</v-icon>
                <span>{{ $t('pwa_last_online_at') }}:</span>
                <strong>{{ formatTimestamp(pwa.last_online_at) }}</strong>
              </span>
              <span v-if="pwa.offline_since" class="d-inline-flex align-center ga-1">
                <v-icon size="13" color="warning">mdi-timer-sand</v-icon>
                <span>{{ $t('pwa_offline_since') }}:</span>
                <strong>{{ formatTimestamp(pwa.offline_since) }}</strong>
              </span>
            </div>
          </div>
        </div>
      </v-card>

      <!-- 2. Contextual Dismissible Install / iOS Home Screen Guidance Banner -->
      <v-card
        v-if="pwa.shouldShowInstallBanner"
        class="pwa-banner-card pwa-banner-card--install mb-2"
        :class="main.is_dark ? 'pwa-card--dark' : 'pwa-card--light'"
        rounded="xl"
        elevation="4"
      >
        <div class="pwa-banner-accent pwa-banner-accent--purple"></div>
        <div class="d-flex align-center flex-wrap ga-3 pa-3 pl-4">
          <v-avatar color="#7B1FA2" size="36" variant="tonal" class="flex-shrink-0">
            <v-icon size="20" color="#7B1FA2">
              {{ pwa.needsIosHomeScreenPwa ? 'mdi-apple-safari' : 'mdi-cellphone-arrow-down' }}
            </v-icon>
          </v-avatar>

          <div class="flex-grow-1 min-w-0">
            <div class="text-subtitle-2 font-weight-bold text-high-emphasis">
              {{ pwa.needsIosHomeScreenPwa ? $t('pwa_ios_install_title') : $t('pwa_install_banner_title') }}
            </div>
            <div class="text-caption text-medium-emphasis mt-0.5">
              {{ pwa.needsIosHomeScreenPwa ? $t('pwa_ios_install_hint') : $t('pwa_install_banner_desc') }}
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-shrink-0 ml-auto">
            <v-btn
              v-if="pwa.isInstallable"
              color="#7B1FA2"
              variant="flat"
              size="small"
              rounded="lg"
              class="text-none font-weight-bold text-white"
              prepend-icon="mdi-download"
              @click="pwa.triggerInstall()"
            >
              {{ $t('pwa_install_btn') }}
            </v-btn>
            <v-btn
              icon="mdi-close"
              variant="text"
              size="x-small"
              color="medium-emphasis"
              :aria-label="$t('close')"
              @click="pwa.dismissInstallBanner()"
            ></v-btn>
          </div>
        </div>
      </v-card>
    </div>

    <!-- 3. Controlled Update Available Summary Snackbar (#7B1FA2 accent, never auto-reloads) -->
    <v-snackbar
      :model-value="pwa.update_available && !pwa.update_dismissed"
      :timeout="-1"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      class="pwa-summary-snackbar"
      min-width="310"
      max-width="420"
    >
      <v-progress-linear
        :model-value="100"
        color="#7B1FA2"
        height="3"
        class="mb-2"
        rounded
      ></v-progress-linear>

      <div class="d-flex align-center mb-2">
        <v-icon color="#7B1FA2" class="mr-2">mdi-update</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ $t('pwa_update_available_title') }}</span>
      </div>

      <v-divider class="mb-2"></v-divider>

      <div class="d-flex flex-column ga-1 text-body-2">
        <div class="text-caption text-medium-emphasis">
          {{ $t('pwa_update_available_desc') }}
        </div>
        <div v-if="pwa.update_detected_at" class="mt-1">
          <v-icon size="14" color="#7B1FA2" class="mr-1">mdi-clock-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('pwa_update_detected_at') }}:</span>
          <strong class="ml-1">{{ formatTimestamp(pwa.update_detected_at) }}</strong>
        </div>
      </div>

      <div class="d-flex align-center justify-end ga-2 mt-3">
        <v-btn
          variant="text"
          size="small"
          rounded="lg"
          class="text-none"
          :disabled="applyingUpdate"
          @click="pwa.dismissUpdate()"
        >
          {{ $t('pwa_update_later') }}
        </v-btn>
        <v-btn
          color="#7B1FA2"
          variant="flat"
          size="small"
          rounded="lg"
          class="text-none font-weight-bold text-white"
          prepend-icon="mdi-refresh"
          :loading="applyingUpdate"
          @click="handleApplyUpdate"
        >
          {{ $t('pwa_update_now') }}
        </v-btn>
      </div>
    </v-snackbar>

    <!-- 4. Offline-Blocked Mutation Summary Snackbar (matches AddCharge Summary Snackbar structure) -->
    <v-snackbar
      v-model="pwa.offlineMutationSnackbar.show"
      :timeout="-1"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      class="pwa-summary-snackbar"
      min-width="310"
      max-width="420"
    >
      <v-progress-linear
        :model-value="pwa.offlineMutationSnackbar.progress"
        color="#7B1FA2"
        height="3"
        class="mb-2"
        rounded
      ></v-progress-linear>

      <div class="d-flex align-center mb-2">
        <v-icon color="warning" class="mr-2">mdi-cloud-off-outline</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ pwa.offlineMutationSnackbar.title }}</span>
      </div>

      <v-divider class="mb-2"></v-divider>

      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="pwa.offlineMutationSnackbar.method">
          <v-icon size="14" color="#7B1FA2" class="mr-1">mdi-swap-horizontal</v-icon>
          <span class="text-medium-emphasis">{{ $t('pwa_blocked_method') }}:</span>
          <strong class="ml-1">{{ pwa.offlineMutationSnackbar.method }}</strong>
        </div>
        <div v-if="pwa.offlineMutationSnackbar.url" class="text-truncate">
          <v-icon size="14" color="#7B1FA2" class="mr-1">mdi-link-variant</v-icon>
          <span class="text-medium-emphasis">{{ $t('pwa_blocked_endpoint') }}:</span>
          <strong class="ml-1">{{ pwa.offlineMutationSnackbar.url }}</strong>
        </div>
        <div v-if="pwa.offlineMutationSnackbar.timestamp">
          <v-icon size="14" color="#7B1FA2" class="mr-1">mdi-clock-alert-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('pwa_blocked_at') }}:</span>
          <strong class="ml-1">{{ formatTimestamp(pwa.offlineMutationSnackbar.timestamp) }}</strong>
        </div>
        <v-divider class="my-1"></v-divider>
        <div class="text-caption text-medium-emphasis">
          {{ pwa.offlineMutationSnackbar.message }}
        </div>
      </div>

      <template #actions>
        <v-btn
          variant="text"
          size="small"
          icon="mdi-close"
          :aria-label="$t('close')"
          @click="pwa.closeOfflineMutationSnackbar()"
        ></v-btn>
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import { usePwa } from '@/stores/pwa';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';

export default {
  name: 'PwaStatusBanner',
  data() {
    return {
      applyingUpdate: false,
    };
  },
  computed: {
    pwa() {
      return usePwa();
    },
    auth() {
      return useAuth();
    },
    main() {
      return useMain();
    },
  },
  methods: {
    formatTimestamp(iso) {
      if (!iso) return '-';
      try {
        const d = new Date(iso);
        if (Number.isNaN(d.getTime())) return String(iso);
        const locale = this.main?.lang?.code || undefined;
        return d.toLocaleTimeString(locale, {
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
        });
      } catch (_) {
        return String(iso);
      }
    },
    async handleApplyUpdate() {
      this.applyingUpdate = true;
      try {
        await this.pwa.applyUpdate();
      } finally {
        this.applyingUpdate = false;
      }
    },
  },
};
</script>

<style scoped>
.pwa-status-root {
  max-width: 100%;
  overflow-x: hidden;
}

.pwa-banner-stack--inline {
  padding: 12px 16px 0;
  max-width: 100%;
}

.pwa-banner-stack--floating {
  position: fixed;
  top: 66px;
  left: 50%;
  transform: translateX(-50%);
  width: min(680px, calc(100vw - 24px));
  z-index: 1010;
  pointer-events: none;
}

.pwa-banner-stack--floating .pwa-banner-card {
  pointer-events: auto;
}

.pwa-banner-card {
  position: relative;
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), 0.14);
}

.pwa-card--light {
  background: rgba(255, 255, 255, 0.96) !important;
  backdrop-filter: blur(12px);
}

.pwa-card--dark {
  background: rgba(15, 23, 42, 0.95) !important;
  backdrop-filter: blur(12px);
  border-color: rgba(255, 255, 255, 0.1);
}

.pwa-banner-accent {
  position: absolute;
  top: 0;
  left: 0;
  bottom: 0;
  width: 4px;
}

.pwa-banner-accent--warning {
  background: #FB8C00;
}

.pwa-banner-accent--purple {
  background: #7B1FA2;
}

@media (max-width: 600px) {
  .pwa-banner-stack--inline {
    padding: 8px 10px 0;
  }

  .pwa-summary-snackbar :deep(.v-snackbar__wrapper) {
    max-width: calc(100vw - 20px) !important;
    min-width: 0 !important;
  }
}
</style>
