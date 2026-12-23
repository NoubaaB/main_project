<template>
  <v-dialog
    v-model="internalModel"
    max-width="520"
    transition="dialog-bottom-transition"
    class="about-app-dialog"
  >
    <v-card
      class="about-card rounded-2xl overflow-hidden"
      :class="main.is_dark ? 'about-card--dark' : 'about-card--light'"
      elevation="16"
    >
      <!-- Hero Banner with gradient -->
      <div class="about-hero position-relative pa-6 text-center">
        <div class="about-hero-glow"></div>

        <!-- Jupiter Orb Logo -->
        <div class="about-logo-wrapper mx-auto mb-3">
          <img
            :src="logoUrl"
            alt="Jupiter ERP"
            class="about-logo-img"
          />
          <span class="about-pulse-dot" :class="isOnline ? 'pulse-live' : 'pulse-cut'"></span>
        </div>

        <h2 class="text-h5 font-weight-black tracking-wide text-white mb-1">
          Jupiter ERP
        </h2>
        <div class="text-caption text-white opacity-80 mb-3">
          {{ $t('operational_management_suite') || 'Operational & Cold Chain Management Suite' }}
        </div>

        <!-- Version Badge -->
        <div class="d-inline-flex align-center ga-2 px-3 py-1.5 rounded-pill about-version-pill">
          <v-icon size="15" color="#42A5F5">mdi-tag-outline</v-icon>
          <span class="font-weight-bold text-white text-caption">v{{ main.app_version }}</span>
          <span class="about-sep"></span>
          <span class="text-caption text-white opacity-90">{{ $t('build') || 'Build' }} {{ main.app_build }}</span>
        </div>
      </div>

      <v-card-text class="pa-5">
        <!-- Details Grid -->
        <div class="about-details-grid mb-4">
          <!-- Build Time -->
          <div class="about-info-item pa-3 rounded-xl">
            <div class="d-flex align-center ga-2 text-caption text-medium-emphasis mb-1">
              <v-icon size="14" color="primary">mdi-calendar-clock</v-icon>
              <span>{{ $t('last_updated') || 'Last Updated' }}</span>
            </div>
            <div class="text-body-2 font-weight-bold">
              {{ main.app_build_time || '-' }}
            </div>
          </div>

          <!-- Commit Hash -->
          <div class="about-info-item pa-3 rounded-xl">
            <div class="d-flex align-center ga-2 text-caption text-medium-emphasis mb-1">
              <v-icon size="14" color="secondary">mdi-source-commit</v-icon>
              <span>{{ $t('git_commit') || 'Git Commit' }}</span>
            </div>
            <div class="text-body-2 font-weight-bold font-mono">
              <code>{{ main.app_commit || 'local' }}</code>
            </div>
          </div>

          <!-- Environment -->
          <div class="about-info-item pa-3 rounded-xl">
            <div class="d-flex align-center ga-2 text-caption text-medium-emphasis mb-1">
              <v-icon size="14" color="#7B1FA2">mdi-server-network</v-icon>
              <span>{{ $t('environment') || 'Environment' }}</span>
            </div>
            <div class="text-body-2 font-weight-bold text-capitalize">
              {{ main.app_env || 'production' }}
            </div>
          </div>

          <!-- Real-Time Connectivity -->
          <div class="about-info-item pa-3 rounded-xl">
            <div class="d-flex align-center ga-2 text-caption text-medium-emphasis mb-1">
              <v-icon size="14" :color="isOnline ? (isSocketConnected ? 'success' : 'warning') : 'warning'">
                {{ !isOnline ? 'mdi-wifi-off' : (isSocketConnected ? 'mdi-lightning-bolt' : 'mdi-lightning-bolt-outline') }}
              </v-icon>
              <span>{{ $t('realtime_sync') || 'Realtime Sync' }}</span>
            </div>
            <div
              class="text-body-2 font-weight-bold"
              :class="isOnline && isSocketConnected ? 'text-success' : 'text-warning'"
            >
              {{
                !isOnline
                  ? ($t('offline') || 'Offline')
                  : (isSocketConnected ? ($t('connected') || 'Connected') : ($t('reconnecting') || 'Connecting...'))
              }}
            </div>
          </div>
        </div>

        <!-- PWA Update Available Banner inside About Dialog -->
        <div
          v-if="pwa.update_available"
          class="about-pwa-update pa-3 rounded-xl mb-3 d-flex align-center justify-space-between flex-wrap ga-2"
        >
          <div class="d-flex align-center ga-2 min-w-0">
            <v-icon size="18" color="#7B1FA2">mdi-update</v-icon>
            <div class="min-w-0">
              <div class="text-caption font-weight-bold" style="color: #7B1FA2;">
                {{ $t('pwa_update_available_title') }}
              </div>
              <div v-if="pwa.update_detected_at" class="text-caption text-medium-emphasis">
                {{ $t('pwa_update_detected_at') }}: {{ formatTime(pwa.update_detected_at) }}
              </div>
            </div>
          </div>
          <v-btn
            color="#7B1FA2"
            variant="flat"
            size="x-small"
            rounded="lg"
            class="text-none font-weight-bold text-white"
            prepend-icon="mdi-refresh"
            @click="pwa.applyUpdate()"
          >
            {{ $t('pwa_update_now') }}
          </v-btn>
        </div>

        <!-- Tech Stack Pill Strip -->
        <div class="d-flex align-center justify-center flex-wrap ga-2 pt-1 mb-2">
          <v-chip size="x-small" variant="tonal" color="primary">Vue 3.5</v-chip>
          <v-chip size="x-small" variant="tonal" color="#42A5F5">Vuetify 3</v-chip>
          <v-chip size="x-small" variant="tonal" color="error">Laravel 12</v-chip>
          <v-chip size="x-small" variant="tonal" color="purple">PHP 8.2</v-chip>
          <v-chip size="x-small" variant="tonal" color="teal">Pusher / Echo</v-chip>
        </div>
      </v-card-text>

      <v-divider></v-divider>

      <!-- Actions Footer -->
      <v-card-actions class="pa-4 d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            variant="tonal"
            color="#7B1FA2"
            rounded="xl"
            size="small"
            prepend-icon="mdi-refresh"
            :loading="checking"
            @click="checkUpdate"
          >
            {{ $t('check_for_updates') || 'Check for Updates' }}
          </v-btn>

          <v-btn
            v-if="pwa.isInstallable && !pwa.is_installed"
            variant="flat"
            color="#7B1FA2"
            rounded="xl"
            size="small"
            class="text-white font-weight-bold"
            prepend-icon="mdi-download"
            @click="pwa.triggerInstall()"
          >
            {{ $t('pwa_install_btn') }}
          </v-btn>
        </div>

        <v-btn
          variant="text"
          rounded="xl"
          size="small"
          @click="internalModel = false"
        >
          {{ $t('close') || 'Close' }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import axios from 'axios';
import { useMain } from '@/stores/Main';
import { usePwa } from '@/stores/pwa';
import { useOnlineUsers } from '@/stores/OnlineUsers';

export default {
  name: 'AboutAppDialog',
  props: {
    modelValue: {
      type: Boolean,
      default: false
    }
  },
  emits: ['update:modelValue'],
  data() {
    return {
      main: useMain(),
      pwa: usePwa(),
      onlineUsers: useOnlineUsers(),
      checking: false,
    };
  },
  computed: {
    internalModel: {
      get() {
        return this.modelValue;
      },
      set(val) {
        this.$emit('update:modelValue', val);
      }
    },
    logoUrl() {
      return '/images/white-jupiter-logo.png';
    },
    isOnline() {
      return this.pwa.is_online;
    },
    isSocketConnected() {
      return Boolean(window.Echo && window.Echo.connector && window.Echo.connector.pusher && window.Echo.connector.pusher.connection.state === 'connected');
    }
  },
  methods: {
    formatTime(iso) {
      if (!iso) return '-';
      try {
        const d = new Date(iso);
        if (Number.isNaN(d.getTime())) return String(iso);
        return d.toLocaleTimeString(this.main?.lang?.code || undefined, {
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
        });
      } catch (_) {
        return String(iso);
      }
    },
    async checkUpdate() {
      const online = this.pwa.is_online && (typeof navigator === 'undefined' || navigator.onLine !== false);
      if (!online) {
        if (this.main.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('pwa_update_check_offline'),
            color: 'warning'
          });
        }
        return;
      }

      this.checking = true;
      try {
        const oldVersion = this.main.app_version;
        const oldBuild = this.main.app_build;
        const [swResult, versionRes] = await Promise.all([
          this.pwa.checkForUpdates(),
          axios.get('/api/version', { params: { _t: Date.now() } })
        ]);

        if (versionRes?.data?.success) {
          this.main.app_version = versionRes.data.version || this.main.app_version;
          this.main.app_build = versionRes.data.build || this.main.app_build;
          this.main.app_build_time = versionRes.data.build_time || this.main.app_build_time;
          this.main.app_commit = versionRes.data.commit || this.main.app_commit;
          this.main.app_env = versionRes.data.environment || this.main.app_env;
        }

        const newVersion = this.main.app_version;
        const newBuild = this.main.app_build;
        const hasUpdate = Boolean(
          this.pwa.update_available ||
          swResult?.updateAvailable ||
          oldVersion !== newVersion ||
          oldBuild !== newBuild
        );

        if (this.main.add_snackbar) {
          if (hasUpdate) {
            this.main.add_snackbar({
              show: true,
              message: `${this.$t('new_version_available') || 'New version detected'}: v${newVersion}`,
              color: '#7B1FA2'
            });
          } else {
            this.main.add_snackbar({
              show: true,
              message: `${this.$t('app_is_up_to_date') || 'Application is up to date'} (v${newVersion})`,
              color: 'success'
            });
          }
        }
      } catch (_) {
        if (this.main.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('pwa_update_check_failed'),
            color: 'warning'
          });
        }
      } finally {
        setTimeout(() => {
          this.checking = false;
        }, 400);
      }
    }
  }
};
</script>

<style scoped>
.about-card--light {
  background: #ffffff !important;
  color: #1e293b !important;
}

.about-card--dark {
  background: #0f172a !important;
  color: #f8fafc !important;
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.about-hero {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
  overflow: hidden;
}

.about-hero-glow {
  position: absolute;
  top: -50%;
  left: 50%;
  transform: translateX(-50%);
  width: 280px;
  height: 280px;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.25) 0%, transparent 70%);
  pointer-events: none;
}

.about-logo-wrapper {
  position: relative;
  width: 64px;
  height: 64px;
  border-radius: 18px;
  background: rgba(255, 255, 255, 0.16);
  backdrop-filter: blur(8px);
  border: 1.5px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.18);
}

.about-logo-img {
  width: 42px;
  height: 42px;
  object-fit: contain;
}

.about-pulse-dot {
  position: absolute;
  bottom: -2px;
  right: -2px;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  border: 2px solid #ffffff;
}

.pulse-live {
  background-color: #4CAF50;
  box-shadow: 0 0 0 3px rgba(76, 175, 80, 0.35);
}

.pulse-cut {
  background-color: #EF5350;
}

.about-version-pill {
  background: rgba(0, 0, 0, 0.25);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.2);
}

.about-sep {
  width: 4px;
  height: 4px;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.6);
}

.about-details-grid {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 10px;
}

.about-info-item {
  background: rgba(var(--v-theme-surface-variant), 0.35);
  border: 1px solid rgba(var(--v-border-color), 0.1);
}

.about-card--dark .about-info-item {
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.06);
}

.about-pwa-update {
  background: rgba(123, 31, 162, 0.08);
  border: 1px solid rgba(123, 31, 162, 0.28);
}

.font-mono {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
}
</style>

