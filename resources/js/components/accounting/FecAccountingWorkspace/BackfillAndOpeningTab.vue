<template>
  <div class="fec-backfill-tab">
    <!-- Closed Fiscal Year Explicit Hard Lock Banner (Safeguard #15) -->
    <v-alert
      v-if="fiscalYearStatus.is_closed"
      type="error"
      variant="tonal"
      rounded="xl"
      icon="mdi-lock-alert-outline"
      class="mb-4"
    >
      <div class="text-subtitle-2 font-weight-bold mb-1">
        {{ $t('fec_closed_year_backfill_blocked_title', { year }) }}
      </div>
      <div class="text-body-2">
        {{ $t('fec_closed_year_backfill_blocked_desc', { year }) }}
      </div>
    </v-alert>

    <!-- Open Fiscal Year Status Banner -->
    <div v-else class="fec-open-year-banner rounded-xl pa-3 px-4 mb-4 d-flex align-start ga-3">
      <v-icon size="20" color="success" class="mt-0-5 flex-shrink-0">mdi-lock-open-check-outline</v-icon>
      <div>
        <div class="text-subtitle-2 font-weight-bold text-success">
          {{ $t('fec_open_year_ready_title', { year }) }}
        </div>
        <div class="text-caption text-medium-emphasis mt-0-5">
          {{ $t('fec_open_year_ready_desc') }}
        </div>
      </div>
    </div>

    <!-- Permission Notice -->
    <v-alert
      v-if="!canBackfill"
      type="warning"
      variant="tonal"
      density="compact"
      rounded="lg"
      icon="mdi-shield-lock-outline"
      class="mb-4"
    >
      {{ $t('fec_no_backfill_permission_notice') }}
    </v-alert>

    <v-row dense class="mb-4">
      <!-- Card 1: Backfill Fiscal Year Entries -->
      <v-col cols="12" lg="7">
        <v-card class="fec-panel-card pa-4 h-100 d-flex flex-column" elevation="0" rounded="xl">
          <div class="d-flex align-center ga-2 mb-2">
            <div class="fec-card-icon">
              <v-icon size="20" color="#7B1FA2">mdi-database-sync-outline</v-icon>
            </div>
            <div>
              <div class="text-subtitle-1 font-weight-bold">{{ $t('fec_backfill_card_title', { year }) }}</div>
              <div class="text-caption text-medium-emphasis">{{ $t('fec_backfill_card_desc') }}</div>
            </div>
          </div>

          <v-divider class="my-3" color="#7B1FA2" style="opacity: 0.2;" />

          <div class="d-flex flex-column ga-2 mb-4">
            <v-switch
              v-model="includeOpeningBalances"
              :label="$t('fec_include_opening_balances')"
              color="#7B1FA2"
              density="compact"
              inset
              hide-details
              :disabled="!canBackfill || fiscalYearStatus.is_closed"
            />
            <div class="text-caption text-medium-emphasis pl-1">
              {{ $t('fec_backfill_no_charge_double_count_note') }}
            </div>
          </div>

          <div class="mt-auto d-flex align-center flex-wrap ga-2">
            <v-btn
              variant="tonal"
              color="#7B1FA2"
              rounded="lg"
              size="small"
              prepend-icon="mdi-eye-check-outline"
              :loading="fecStore.backfilling && runningDryRun"
              :disabled="!canBackfill || fiscalYearStatus.is_closed || fecStore.backfilling"
              @click="executeBackfill(true)"
            >
              {{ $t('fec_backfill_dry_run_btn') }}
            </v-btn>

            <v-btn
              color="#7B1FA2"
              variant="flat"
              rounded="lg"
              size="small"
              class="text-white font-weight-bold"
              prepend-icon="mdi-play-circle-outline"
              :loading="fecStore.backfilling && !runningDryRun"
              :disabled="!canBackfill || fiscalYearStatus.is_closed || fecStore.backfilling"
              @click="executeBackfill(false)"
            >
              {{ $t('fec_backfill_run_btn', { year }) }}
            </v-btn>
          </div>
        </v-card>
      </v-col>

      <!-- Card 2: Opening Balances (À-Nouveaux / AN) -->
      <v-col cols="12" lg="5">
        <v-card class="fec-panel-card pa-4 h-100 d-flex flex-column" elevation="0" rounded="xl">
          <div class="d-flex align-center ga-2 mb-2">
            <div class="fec-card-icon">
              <v-icon size="20" color="#7B1FA2">mdi-book-arrow-right-outline</v-icon>
            </div>
            <div>
              <div class="text-subtitle-1 font-weight-bold">{{ $t('fec_opening_card_title', { year }) }}</div>
              <div class="text-caption text-medium-emphasis">{{ $t('fec_opening_card_desc', { prevYear: year - 1 }) }}</div>
            </div>
          </div>

          <v-divider class="my-3" color="#7B1FA2" style="opacity: 0.2;" />

          <div class="text-caption text-medium-emphasis mb-4">
            {{ $t('fec_opening_idempotent_note', { year }) }}
          </div>

          <div class="mt-auto d-flex align-center flex-wrap ga-2">
            <v-btn
              color="#7B1FA2"
              variant="flat"
              rounded="lg"
              size="small"
              class="text-white font-weight-bold"
              prepend-icon="mdi-calendar-start"
              :loading="fecStore.generatingOpening"
              :disabled="!canBackfill || fiscalYearStatus.is_closed || fecStore.generatingOpening"
              @click="executeOpeningBalances"
            >
              {{ $t('fec_generate_opening_btn', { year }) }}
            </v-btn>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Latest Reconciliation Report -->
    <v-card v-if="activeReport" class="fec-panel-card pa-4" elevation="0" rounded="xl">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-icon size="20" color="#7B1FA2">mdi-clipboard-check-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold">
            {{ $t('fec_reconciliation_report_title', { year: activeReport.fiscal_year }) }}
          </span>
          <v-chip
            v-if="activeReport.dry_run"
            size="x-small"
            color="warning"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ $t('fec_dry_run_badge') }}
          </v-chip>
        </div>

        <v-btn
          size="x-small"
          variant="tonal"
          color="#7B1FA2"
          rounded="pill"
          prepend-icon="mdi-book-multiple-outline"
          @click="$emit('switch-tab', 'entries')"
        >
          {{ $t('fec_open_entries') }}
        </v-btn>
      </div>

      <v-row dense class="mb-3">
        <v-col cols="6" sm="3">
          <div class="fec-report-tile rounded-xl pa-3 text-center">
            <div class="text-caption text-medium-emphasis">{{ $t('fec_report_created') }}</div>
            <div class="text-h5 font-weight-bold tabular-nums text-success">
              {{ activeReport.report?.created_entries ?? 0 }}
            </div>
          </div>
        </v-col>
        <v-col cols="6" sm="3">
          <div class="fec-report-tile rounded-xl pa-3 text-center">
            <div class="text-caption text-medium-emphasis">{{ $t('fec_report_skipped') }}</div>
            <div class="text-h5 font-weight-bold tabular-nums text-fec">
              {{ activeReport.report?.skipped_existing ?? 0 }}
            </div>
          </div>
        </v-col>
        <v-col cols="6" sm="3">
          <div class="fec-report-tile rounded-xl pa-3 text-center">
            <div class="text-caption text-medium-emphasis">{{ $t('fec_report_opening') }}</div>
            <div class="text-h5 font-weight-bold tabular-nums text-fec">
              {{ activeReport.report?.opening_entries_created ?? activeReport.report?.created_opening_entries ?? 0 }}
            </div>
          </div>
        </v-col>
        <v-col cols="6" sm="3">
          <div class="fec-report-tile rounded-xl pa-3 text-center">
            <div class="text-caption text-medium-emphasis">{{ $t('fec_report_blocked') }}</div>
            <div
              class="text-h5 font-weight-bold tabular-nums"
              :class="Number(activeReport.report?.blocked_anomalies || 0) > 0 ? 'text-error' : 'text-success'"
            >
              {{ activeReport.report?.blocked_anomalies ?? 0 }}
            </div>
          </div>
        </v-col>
      </v-row>

      <!-- Blocked Anomalies Table -->
      <div v-if="reportAnomalies.length > 0" class="fec-table-wrap">
        <div class="text-subtitle-2 font-weight-bold text-error mb-2">
          {{ $t('fec_source_anomalies_title') }} ({{ reportAnomalies.length }})
        </div>
        <table class="fec-table">
          <thead>
            <tr>
              <th class="text-left">{{ $t('fec_source_document') }}</th>
              <th class="text-left">{{ $t('code') }}</th>
              <th class="text-left">{{ $t('fec_anomaly_reason') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(anom, idx) in reportAnomalies" :key="'rep-anom-' + idx">
              <td class="font-weight-medium tabular-nums">{{ anom.source_type }} #{{ anom.source_id }}</td>
              <td>
                <v-chip size="x-small" color="error" variant="tonal">{{ anom.code }}</v-chip>
              </td>
              <td>{{ anom.message_fr || anom.message }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </v-card>
  </div>
</template>

<script>
import { useAccountingFec } from '@/stores/AccountingFec';

export default {
  name: 'BackfillAndOpeningTab',
  props: {
    year: { type: Number, required: true },
    canBackfill: { type: Boolean, default: false },
    fiscalYearStatus: {
      type: Object,
      default: () => ({ supplier_closed: false, client_closed: false, is_closed: false }),
    },
  },
  emits: ['refresh-overview', 'switch-tab', 'notify'],
  data() {
    return {
      includeOpeningBalances: true,
      runningDryRun: false,
    };
  },
  computed: {
    fecStore() { return useAccountingFec(); },
    activeReport() {
      const bf = this.fecStore.lastBackfillReport;
      const op = this.fecStore.lastOpeningReport;
      if (bf && op) {
        return new Date(bf.ran_at) >= new Date(op.ran_at) ? bf : op;
      }
      return bf || op || null;
    },
    reportAnomalies() {
      return Array.isArray(this.activeReport?.report?.anomalies)
        ? this.activeReport.report.anomalies
        : [];
    },
  },
  methods: {
    async executeBackfill(dryRun = false) {
      if (this.fiscalYearStatus?.is_closed) return;
      this.runningDryRun = Boolean(dryRun);
      try {
        const res = await this.fecStore.runBackfill({
          fiscal_year: Number(this.year),
          include_opening_balances: Boolean(this.includeOpeningBalances),
          dry_run: Boolean(dryRun),
        });
        if (!dryRun) {
          this.$emit('refresh-overview');
        }
        const rep = res?.report || {};
        this.$emit('notify', {
          title: res?.snackbar?.title || (dryRun ? this.$t('fec_backfill_dry_run_done') : this.$t('fec_backfill_done')),
          type: Number(rep.blocked_anomalies || 0) > 0 ? 'warning' : 'success',
          icon: 'mdi-database-sync-outline',
          details: [
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(this.year), color: '#7B1FA2' },
            { icon: 'mdi-plus-circle-outline', label: this.$t('fec_report_created'), value: String(rep.created_entries ?? 0), color: 'success' },
            { icon: 'mdi-skip-next-circle-outline', label: this.$t('fec_report_skipped'), value: String(rep.skipped_existing ?? 0), color: '#7B1FA2' },
            { icon: 'mdi-alert-circle-outline', label: this.$t('fec_report_blocked'), value: String(rep.blocked_anomalies ?? 0), color: Number(rep.blocked_anomalies || 0) > 0 ? 'error' : 'success' },
          ],
        });
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },

    async executeOpeningBalances() {
      if (this.fiscalYearStatus?.is_closed) return;
      try {
        const res = await this.fecStore.generateOpeningBalances(this.year);
        this.$emit('refresh-overview');
        const rep = res?.report || {};
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_opening_done'),
          type: 'success',
          icon: 'mdi-book-arrow-right-outline',
          details: [
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(this.year), color: '#7B1FA2' },
            { icon: 'mdi-plus-circle-outline', label: this.$t('fec_report_opening'), value: String(rep.opening_entries_created ?? rep.created_entries ?? 0), color: 'success' },
            { icon: 'mdi-skip-next-circle-outline', label: this.$t('fec_report_skipped'), value: String(rep.skipped_existing ?? 0), color: '#7B1FA2' },
          ],
        });
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },
  },
};
</script>

<style scoped>
.fec-panel-card {
  border: 1.5px solid rgba(var(--v-border-color), 0.14);
  background: rgb(var(--v-theme-surface));
}

.fec-open-year-banner {
  border: 1.5px solid rgba(5, 150, 105, 0.28);
  background: rgba(5, 150, 105, 0.06);
}

.fec-card-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(123, 31, 162, 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.fec-report-tile {
  border: 1px solid rgba(var(--v-border-color), 0.14);
  background: rgba(var(--v-theme-on-surface), 0.025);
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
