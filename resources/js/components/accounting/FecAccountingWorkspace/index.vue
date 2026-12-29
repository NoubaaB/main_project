<template>
  <v-card class="fec-card" elevation="0">
    <!-- Hero Header -->
    <div class="fec-hero">
      <div class="fec-hero-inner">
        <div class="d-flex align-center ga-3 flex-wrap">
          <div class="fec-hero-icon">
            <v-icon size="28" color="white">mdi-book-open-page-variant-outline</v-icon>
          </div>
          <div>
            <div class="fec-hero-title">{{ $t('accounting_fec') }}</div>
            <div class="fec-hero-subtitle">{{ $t('fec_workspace_subtitle') }}</div>
          </div>
        </div>

        <div class="fec-hero-actions">
          <!-- Company ICE Chip -->
          <v-chip
            v-if="companyInfo.ice || companyInfo.name"
            color="white"
            variant="outlined"
            size="small"
            class="font-weight-bold text-white"
            style="border-color: rgba(255,255,255,.4);"
            prepend-icon="mdi-domain"
          >
            {{ companyInfo.ice ? `ICE: ${companyInfo.ice}` : companyInfo.name }}
          </v-chip>

          <!-- Fiscal Year Switcher Pill -->
          <div class="fec-year-pill">
            <v-btn
              icon
              variant="text"
              size="x-small"
              class="fec-year-btn"
              :aria-label="$t('previous')"
              @click="changeYear(-1)"
            >
              <v-icon size="20">mdi-chevron-left</v-icon>
            </v-btn>
            <span class="fec-year-text">{{ selectedYear }}</span>
            <v-btn
              icon
              variant="text"
              size="x-small"
              class="fec-year-btn"
              :aria-label="$t('next')"
              @click="changeYear(1)"
            >
              <v-icon size="20">mdi-chevron-right</v-icon>
            </v-btn>
          </div>

          <!-- Fiscal Year Open / Closed Status Chip -->
          <v-chip
            :color="fiscalYearStatus.is_closed ? 'error' : 'success'"
            variant="elevated"
            size="small"
            :prepend-icon="fiscalYearStatus.is_closed ? 'mdi-lock' : 'mdi-lock-open-variant-outline'"
            class="font-weight-bold"
          >
            {{ fiscalYearStatus.is_closed ? $t('fiscal_year_closed_label') : $t('fiscal_year_open_label') }}
          </v-chip>

          <!-- Refresh Button -->
          <v-btn
            variant="tonal"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-refresh"
            :loading="fecStore.overviewLoading"
            @click="refreshActiveTab(true)"
          >
            {{ $t('refresh') }}
          </v-btn>
        </div>
      </div>
    </div>

    <v-card-text class="pa-4 pa-md-5">
      <!-- Honest Legal Format Disclaimer Banner (Safeguard #12 — NEVER claim statutory certification) -->
      <div class="fec-legal-banner rounded-xl pa-3 px-4 mb-4 d-flex align-start ga-3">
        <div class="fec-legal-icon mt-0-5">
          <v-icon size="20" color="#7B1FA2">mdi-scale-balance</v-icon>
        </div>
        <div class="flex-grow-1 min-w-0">
          <div class="d-flex align-center flex-wrap ga-2 mb-1">
            <span class="text-subtitle-2 font-weight-bold text-fec">{{ $t('fec_legal_disclaimer_title') }}</span>
            <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
              {{ $t('fec_configurable_defaults_badge') }}
            </v-chip>
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ $t('fec_legal_disclaimer_body') }}
          </div>
        </div>
      </div>

      <!-- Segmented Pill Tab Bar -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
        <SegmentedPillToggle
          :model-value="activeTab"
          :items="tabItems"
          color="#7B1FA2"
          size="small"
          @update:model-value="onTabChange"
        />

        <div class="d-flex align-center flex-wrap ga-2">
          <v-chip
            v-if="overview?.preview"
            size="small"
            :color="overview.preview.mappings_confirmed ? 'success' : 'warning'"
            variant="tonal"
            class="font-weight-bold"
            :prepend-icon="overview.preview.mappings_confirmed ? 'mdi-check-decagram-outline' : 'mdi-alert-outline'"
          >
            {{ $t('fec_mappings_progress', { confirmed: overview.preview.confirmed_mappings_count ?? 0, total: overview.preview.mappings_count ?? 0 }) }}
          </v-chip>
          <v-chip
            v-if="overview?.preview"
            size="small"
            :color="overview.preview.can_export_complete ? 'success' : 'error'"
            variant="tonal"
            class="font-weight-bold"
            :prepend-icon="overview.preview.can_export_complete ? 'mdi-shield-check-outline' : 'mdi-shield-alert-outline'"
          >
            {{ overview.preview.can_export_complete ? $t('fec_gate_ready') : $t('fec_gate_blocked') }}
          </v-chip>
        </div>
      </div>

      <!-- Tab 1: FEC Export & Preview -->
      <div v-if="mountedTabs.export" v-show="activeTab === 'export'">
        <FecExportTab
          :year="selectedYear"
          :can-export="canExport"
          :can-manage-mappings="canManageMappings"
          :can-validate="canValidate"
          :can-backfill="canBackfill"
          @switch-tab="onTabChange"
          @notify="triggerSummarySnackbar"
        />
      </div>

      <!-- Tab 2: Journal Entries (Écritures comptables) -->
      <div v-if="mountedTabs.entries" v-show="activeTab === 'entries'">
        <AccountingEntriesTab
          ref="entriesTabRef"
          :year="selectedYear"
          :can-validate="canValidate"
          @refresh-overview="refreshOverviewSilently"
          @notify="triggerSummarySnackbar"
        />
      </div>

      <!-- Tab 3: Chart of Accounts CGNC, Fiscal Year Mappings & FEC Format Settings -->
      <div v-if="mountedTabs.accounts" v-show="activeTab === 'accounts'">
        <ChartAndMappingsTab
          ref="accountsTabRef"
          :year="selectedYear"
          :can-manage-mappings="canManageMappings"
          @refresh-overview="refreshOverviewSilently"
          @notify="triggerSummarySnackbar"
        />
      </div>

      <!-- Tab 4: Backfill & Opening Balances -->
      <div v-if="mountedTabs.backfill" v-show="activeTab === 'backfill'">
        <BackfillAndOpeningTab
          :year="selectedYear"
          :can-backfill="canBackfill"
          :fiscal-year-status="fiscalYearStatus"
          @refresh-overview="refreshOverviewSilently"
          @switch-tab="onTabChange"
          @notify="triggerSummarySnackbar"
        />
      </div>
    </v-card-text>

    <!-- Summary Snackbar (Rule 5: AddCharge Countdown Style) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="summarySnackbar.timeout"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="360"
      max-width="440"
      class="summary-snackbar"
      @update:model-value="val => { if (!val) closeSummarySnackbar(); }"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        :color="summarySnackbar.type === 'error' ? 'error' : '#7B1FA2'"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center justify-space-between ga-2 mb-2">
        <div class="d-flex align-center min-w-0">
          <v-icon
            :color="summarySnackbar.type === 'error' ? 'error' : (summarySnackbar.type === 'warning' ? 'warning' : 'success')"
            class="mr-2 flex-shrink-0"
          >
            {{ summarySnackbar.icon || (summarySnackbar.type === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle') }}
          </v-icon>
          <span class="text-subtitle-2 font-weight-bold text-truncate">{{ summarySnackbar.title }}</span>
        </div>
        <v-chip
          v-if="summarySnackbar.isRemote"
          size="x-small"
          color="#7B1FA2"
          variant="flat"
          class="font-weight-bold text-white flex-shrink-0"
        >
          <v-icon start size="12">mdi-access-point</v-icon>
          {{ $t('realtime_update') }}
        </v-chip>
      </div>

      <template v-if="summarySnackbar.details && summarySnackbar.details.length">
        <v-divider class="mb-2" />
        <div class="d-flex flex-column ga-1 text-body-2">
          <div
            v-for="(row, idx) in summarySnackbar.details"
            :key="'fec-snk-' + idx"
            class="d-flex align-center justify-space-between ga-2"
          >
            <span class="text-medium-emphasis d-flex align-center ga-1">
              <v-icon size="14" :color="row.color || '#7B1FA2'">{{ row.icon || 'mdi-circle-small' }}</v-icon>
              {{ row.label }}:
            </span>
            <strong :class="row.valueClass" class="text-right">{{ row.value }}</strong>
          </div>
        </div>
      </template>

      <div v-else-if="summarySnackbar.message" class="text-caption text-medium-emphasis">
        {{ summarySnackbar.message }}
      </div>

      <template #actions>
        <v-btn icon="mdi-close" variant="text" size="small" @click="closeSummarySnackbar" />
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useAccountingFec, ACCOUNTING_FEC_MODELS, ACCOUNTING_FEC_SOURCE_MODELS } from '@/stores/AccountingFec';
import mitt from '@/plugins/mitt.js';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import FecExportTab from './FecExportTab.vue';
import AccountingEntriesTab from './AccountingEntriesTab.vue';
import ChartAndMappingsTab from './ChartAndMappingsTab.vue';
import BackfillAndOpeningTab from './BackfillAndOpeningTab.vue';

const VALID_TABS = ['export', 'entries', 'accounts', 'backfill'];

const fecTabMixin = createSegmentedTabMixin({
  routeNames: 'accounting_fec',
  prop: null,
  defaultTab: 'export',
  toQuery: (val) => (val && val !== 'export' && VALID_TABS.includes(val) ? val : null),
  fromQuery: (q) => (VALID_TABS.includes(String(q || '')) ? String(q) : 'export'),
  getTab: (vm) => vm.activeTab,
  setTab: (vm, val) => {
    vm.activeTab = val;
    vm.mountedTabs[val] = true;
  },
});

export default {
  name: 'FecAccountingWorkspace',
  mixins: [fecTabMixin],
  components: {
    SegmentedPillToggle,
    FecExportTab,
    AccountingEntriesTab,
    ChartAndMappingsTab,
    BackfillAndOpeningTab,
  },
  data() {
    const queryYear = Number(this.$route?.query?.year);
    const initialYear = Number.isInteger(queryYear) && queryYear >= 2000 && queryYear <= 2100
      ? queryYear
      : new Date().getFullYear();
    const queryTab = String(this.$route?.query?.tab || 'export');
    const initialTab = VALID_TABS.includes(queryTab) ? queryTab : 'export';

    return {
      activeTab: initialTab,
      selectedYear: initialYear,
      mountedTabs: {
        export: initialTab === 'export',
        entries: initialTab === 'entries',
        accounts: initialTab === 'accounts',
        backfill: initialTab === 'backfill',
      },
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      summarySnackbar: {
        show: false,
        title: '',
        message: '',
        type: 'success',
        icon: 'mdi-check-circle',
        isRemote: false,
        timeout: 7000,
        details: [],
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    fecStore() { return useAccountingFec(); },
    overview() { return this.fecStore.overview; },
    companyInfo() { return this.fecStore.companyInfo; },
    fiscalYearStatus() { return this.fecStore.fiscalYearStatus; },
    canValidate() {
      const explicit = this.auth.hasPermission('accounting.fec.validate');
      if (!explicit) return false;
      return this.overview?.permissions ? Boolean(this.overview.permissions.validate) : true;
    },
    canBackfill() {
      const explicit = this.auth.hasPermission('accounting.fec.backfill');
      if (!explicit) return false;
      return this.overview?.permissions ? Boolean(this.overview.permissions.backfill) : true;
    },
    canManageMappings() {
      const explicit = this.auth.hasPermission('accounting.fec.manage_mappings');
      if (!explicit) return false;
      return this.overview?.permissions ? Boolean(this.overview.permissions.manage_mappings) : true;
    },
    canExport() {
      const explicit = this.auth.hasPermission('accounting.fec.export');
      if (!explicit) return false;
      return this.overview?.permissions ? Boolean(this.overview.permissions.export) : true;
    },
    tabItems() {
      const blockerCount = Array.isArray(this.overview?.preview?.blockers)
        ? this.overview.preview.blockers.length
        : 0;
      const summary = this.overview?.preview?.summary;
      const totalEntries = summary
        ? Number(summary.validated_entries_count || 0) + Number(summary.draft_entries_count || 0)
        : null;
      const unconfirmedCount = this.overview?.preview
        ? Math.max(
            0,
            Number(this.overview.preview.mappings_count || 0) - Number(this.overview.preview.confirmed_mappings_count || 0)
          )
        : 0;

      return [
        {
          value: 'export',
          label: this.$t('fec_tab_export'),
          icon: 'mdi-file-export-outline',
          badge: blockerCount > 0 ? blockerCount : null,
        },
        {
          value: 'entries',
          label: this.$t('fec_tab_entries'),
          icon: 'mdi-book-multiple-outline',
          badge: totalEntries !== null && totalEntries > 0 ? totalEntries : null,
        },
        {
          value: 'accounts',
          label: this.$t('fec_tab_accounts'),
          icon: 'mdi-file-tree-outline',
          badge: unconfirmedCount > 0 ? unconfirmedCount : null,
        },
        {
          value: 'backfill',
          label: this.$t('fec_tab_backfill'),
          icon: 'mdi-database-sync-outline',
        },
      ];
    },
  },
  watch: {
    '$route.query.year'(val) {
      if (!this._isActive || this.$route?.name !== 'accounting_fec') return;
      const y = Number(val);
      if (Number.isInteger(y) && y >= 2000 && y <= 2100 && y !== Number(this.selectedYear)) {
        this.selectedYear = y;
        this.fecStore.setSelectedYear(y);
        this.loadOverview(false);
      }
    },
  },
  mounted() {
    this._isActive = true;
    this.fecStore.setSelectedYear(this.selectedYear);
    this.loadOverview(false).then(() => {
      this._hasLoaded = true;
      this._lastWsSeq = getWsReconnectSeq();
    });
    mitt.on('model-changed', this.onModelChanged);
  },
  activated() {
    this._isActive = true;
    const qYear = Number(this.$route?.query?.year);
    if (this.$route?.name === 'accounting_fec' && Number.isInteger(qYear) && qYear >= 2000 && qYear <= 2100 && qYear !== Number(this.selectedYear)) {
      this.selectedYear = qYear;
      this.fecStore.setSelectedYear(qYear);
    }
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.refreshActiveTab(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    if (this.snackbarTimer) {
      clearInterval(this.snackbarTimer);
      this.snackbarTimer = null;
    }
    mitt.off('model-changed', this.onModelChanged);
  },
  methods: {
    async loadOverview(force = false) {
      try {
        await this.fecStore.fetchOverview(this.selectedYear, { force });
        this._lastWsSeq = getWsReconnectSeq();
      } catch (err) {
        const msg = err?.response?.data?.message || this.$t('error_occurred');
        this.triggerSummarySnackbar({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },

    async refreshOverviewSilently() {
      try {
        await this.fecStore.fetchOverview(this.selectedYear, { force: true });
        this._lastWsSeq = getWsReconnectSeq();
      } catch {
        // handled quietly during background sync
      }
    },

    async refreshActiveTab(force = true) {
      await this.loadOverview(force);
      if (this.activeTab === 'entries' && this.$refs.entriesTabRef?.loadEntries) {
        await this.$refs.entriesTabRef.loadEntries(force);
      } else if (this.activeTab === 'accounts' && this.$refs.accountsTabRef?.loadAll) {
        await this.$refs.accountsTabRef.loadAll(force);
      }
    },

    onTabChange(tab) {
      if (!VALID_TABS.includes(tab)) return;
      this.pushSegmentedTab(tab);
    },

    changeYear(delta) {
      const nextYear = Number(this.selectedYear) + delta;
      if (nextYear < 2000 || nextYear > 2100) return;
      this.selectedYear = nextYear;
      this.fecStore.setSelectedYear(nextYear);
      this.fecStore.lastExportError = null;
      this.$router.replace({ query: { ...this.$route.query, year: String(nextYear) } }).catch(() => {});
      this.loadOverview(false);
    },

    async onModelChanged(d) {
      if (!d) return;
      const { model, action, recordData, isLocal } = extractWsPayload(d);
      const normalized = String(model || '').split(/[\\/]/).pop();
      const isFecModel = ACCOUNTING_FEC_MODELS.has(normalized);
      const isSourceModel = ACCOUNTING_FEC_SOURCE_MODELS.has(normalized);
      if (!isFecModel && !isSourceModel) return;

      this.fecStore.handleWsUpdate(d);
      this._lastWsSeq = getWsReconnectSeq();

      if (this._isActive) {
        await this.refreshOverviewSilently();
        if (this.activeTab === 'entries' && this.$refs.entriesTabRef?.loadEntries) {
          this.$refs.entriesTabRef.loadEntries(true);
        }
        if (this.activeTab === 'accounts' && this.$refs.accountsTabRef?.loadAll && isFecModel) {
          this.$refs.accountsTabRef.loadAll(true);
        }

        const isOwn = Boolean(isLocal || d._isOwnAction);
        if (isFecModel && !isOwn) {
          const actor = d.user_name || this.$t('system');
          const details = [
            { icon: 'mdi-account-outline', label: this.$t('user'), value: actor, color: '#7B1FA2' },
          ];
          if (recordData?.fiscal_year) {
            details.push({ icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(recordData.fiscal_year), color: '#7B1FA2' });
          }
          if (recordData?.entry_number) {
            details.push({ icon: 'mdi-pound', label: this.$t('fec_entry_number'), value: `#${recordData.entry_number}`, color: '#7B1FA2' });
          }
          if (recordData?.filename) {
            details.push({ icon: 'mdi-file-delimited-outline', label: this.$t('fec_filename'), value: recordData.filename, color: '#7B1FA2' });
          }
          this.triggerSummarySnackbar({
            title: `${this.$t('accounting_fec')} (${action || 'updated'})`,
            type: 'success',
            icon: 'mdi-book-sync-outline',
            isRemote: true,
            details,
          });
        }
      }
    },

    triggerSummarySnackbar(payload = {}) {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      const timeoutMs = Number(payload.timeout || 7000);
      this.summarySnackbar = {
        show: true,
        title: payload.title || this.$t('accounting_fec'),
        message: payload.message || '',
        type: payload.type || 'success',
        icon: payload.icon || (payload.type === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle'),
        isRemote: Boolean(payload.isRemote),
        timeout: timeoutMs,
        details: Array.isArray(payload.details) ? payload.details : [],
      };
      this.snackbarProgress = 100;
      const stepMs = 50;
      const decrement = 100 / (timeoutMs / stepMs);
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - decrement);
        if (this.snackbarProgress <= 0) {
          this.closeSummarySnackbar();
        }
      }, stepMs);
    },

    closeSummarySnackbar() {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar.show = false;
    },
  },
};
</script>

<style scoped>
.fec-card {
  border-radius: 20px !important;
  font-family: 'Inter', sans-serif;
  overflow: visible;
}

.fec-hero {
  background: linear-gradient(135deg, #4A148C 0%, #6A1B9A 40%, #8E24AA 100%);
  border-radius: inherit;
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
  min-height: 100px;
}

.fec-hero-inner {
  position: relative;
  z-index: 1;
  padding: 22px 26px;
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 16px;
}

.fec-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 0.2);
}

.fec-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: 0.2px;
  color: #fff;
  line-height: 1.25;
}

.fec-hero-subtitle {
  font-size: 12.5px;
  color: rgba(255, 255, 255, 0.85);
  margin-top: 2px;
}

.fec-hero-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.fec-year-pill {
  display: inline-flex;
  align-items: center;
  background: rgba(255, 255, 255, 0.2);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 9999px;
  padding: 2px 6px;
}

.fec-year-btn {
  color: #fff !important;
}

.fec-year-text {
  font-size: 15px;
  font-weight: 800;
  color: #fff;
  padding: 0 10px;
  min-width: 52px;
  text-align: center;
  letter-spacing: 0.5px;
}

.fec-legal-banner {
  border: 1.5px solid rgba(123, 31, 162, 0.26);
  background: rgba(123, 31, 162, 0.05);
}

.fec-legal-icon {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  background: rgba(123, 31, 162, 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.text-fec {
  color: #7B1FA2;
}

:deep(.v-theme--dark) .fec-legal-banner,
.v-theme--dark .fec-legal-banner {
  background: rgba(123, 31, 162, 0.14);
  border-color: rgba(206, 147, 216, 0.32);
}

:deep(.v-theme--dark) .text-fec,
.v-theme--dark .text-fec {
  color: #CE93D8;
}
</style>
