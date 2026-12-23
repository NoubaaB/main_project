<template>
  <v-row class="kpi-card-grid">
    <v-col
      v-for="kpi in kpis"
      :key="kpi.id"
      cols="12"
      sm="6"
      lg="4"
      xl="3"
    >
      <v-card
        class="kpi-card rounded-xl border h-100 d-flex flex-column"
        :class="{ 'kpi-card--incomplete': kpi.incomplete }"
        elevation="0"
      >
        <v-card-text class="pa-5 d-flex flex-column flex-grow-1">
          <!-- Card Header -->
          <div class="d-flex align-start justify-space-between ga-2 mb-3">
            <div class="d-flex align-start ga-3 min-w-0 flex-grow-1">
              <div class="kpi-card-icon-box flex-shrink-0">
                <v-icon size="21" color="#7B1FA2">{{ getKpiMeta(kpi).icon }}</v-icon>
              </div>
              <div class="min-w-0 flex-grow-1">
                <div class="text-subtitle-2 font-weight-bold text-high-emphasis kpi-card-title">
                  {{ $t(`kpi_title_${kpi.id}`) }}
                </div>
                <div class="d-flex align-center flex-wrap ga-1 mt-1">
                  <v-chip
                    size="x-small"
                    variant="tonal"
                    color="#7B1FA2"
                    class="font-weight-bold"
                  >
                    {{ $t(`kpi_cat_${kpi.category || 'general'}`) }}
                  </v-chip>
                  <v-chip
                    size="x-small"
                    variant="outlined"
                    color="#7B1FA2"
                    class="font-weight-bold"
                  >
                    {{ getTaxOrUnitBadge(kpi) }}
                  </v-chip>
                </div>
              </div>
            </div>

            <!-- Generic Definition & Unit Tooltip (No Restricted Data Exposure) -->
            <v-tooltip location="top" max-width="320">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="x-small"
                  variant="tonal"
                  color="#7B1FA2"
                  rounded="lg"
                  :aria-label="$t('kpi_definition_tooltip_label')"
                  class="flex-shrink-0"
                >
                  <v-icon size="15">mdi-help-circle-outline</v-icon>
                </v-btn>
              </template>
              <div class="text-caption pa-1">
                <div class="font-weight-bold mb-1">{{ $t(`kpi_title_${kpi.id}`) }}</div>
                <div>{{ $t(`kpi_def_${kpi.id}`) }}</div>
                <div class="mt-1 opacity-80">
                  {{ $t('kpi_unit_label') }}: {{ getTaxOrUnitBadge(kpi) }}
                </div>
              </div>
            </v-tooltip>
          </div>

          <!-- Primary Metric -->
          <div class="kpi-primary-block mb-3">
            <div class="text-caption text-medium-emphasis mb-0-5">
              {{ getPrimaryLabel(kpi) }}
            </div>
            <div
              class="kpi-primary-value fnm-currency-num"
              :class="getPrimaryValueClass(kpi)"
            >
              {{ formatPrimaryValue(kpi) }}
            </div>
          </div>

          <!-- Incomplete / Unavailable Data Banner -->
          <v-alert
            v-if="kpi.incomplete || kpi.status === 'unavailable' || kpi.unavailable_reason"
            variant="tonal"
            color="warning"
            density="compact"
            rounded="lg"
            icon="mdi-alert-outline"
            class="mb-3 text-caption kpi-incomplete-alert"
          >
            <div class="font-weight-bold">
              {{ kpi.status === 'unavailable' ? $t('kpi_status_unavailable') : $t('kpi_status_incomplete') }}
            </div>
            <div v-if="kpi.unavailable_reason">
              {{ translateReason(kpi.unavailable_reason) }}
            </div>
          </v-alert>

          <!-- Secondary Breakdown Rows -->
          <div class="kpi-breakdown-list d-flex flex-column ga-1.5 mb-4">
            <div
              v-for="(row, rIdx) in getSecondaryRows(kpi)"
              :key="`${kpi.id}-row-${rIdx}`"
              class="kpi-breakdown-row d-flex align-center justify-space-between ga-2 text-caption"
            >
              <span class="text-medium-emphasis text-truncate">{{ row.label }}</span>
              <strong class="fnm-currency-num text-high-emphasis text-right flex-shrink-0">
                {{ row.value }}
              </strong>
            </div>
          </div>

          <!-- Card Footer: Status + Drill-Down Actions -->
          <div class="d-flex align-center justify-space-between ga-2 pt-3 border-t mt-auto flex-wrap">
            <v-chip
              size="x-small"
              variant="tonal"
              :color="kpi.incomplete ? 'warning' : 'success'"
              class="font-weight-bold"
            >
              <v-icon start size="12">
                {{ kpi.incomplete ? 'mdi-alert-circle-outline' : 'mdi-check-circle-outline' }}
              </v-icon>
              {{ kpi.incomplete ? $t('kpi_badge_partial') : $t('kpi_badge_verified') }}
            </v-chip>

            <div class="d-flex align-center ga-1">
              <v-btn
                v-if="kpi.drill_down?.api_endpoint"
                size="x-small"
                variant="tonal"
                color="#7B1FA2"
                rounded="pill"
                prepend-icon="mdi-table-eye"
                class="text-none font-weight-bold px-3"
                @click="$emit('open-drill-down', kpi)"
              >
                {{ $t('kpi_drill_down_btn') }}
              </v-btn>
              <v-btn
                v-if="kpi.drill_down?.route_name"
                icon
                size="x-small"
                variant="text"
                color="#7B1FA2"
                rounded="lg"
                :aria-label="$t('kpi_open_source_module')"
                @click="$emit('navigate-module', kpi)"
              >
                <v-icon size="16">mdi-open-in-new</v-icon>
                <v-tooltip activator="parent" location="top">{{ $t('kpi_open_source_module') }}</v-tooltip>
              </v-btn>
            </div>
          </div>
        </v-card-text>
      </v-card>
    </v-col>
  </v-row>
</template>

<script>
const KPI_META = {
  charges_purchases_ht: { icon: 'mdi-truck-cargo-container' },
  production_output_volume: { icon: 'mdi-factory' },
  production_yield_equilibrium: { icon: 'mdi-scale-balance' },
  shippings_sales_volume: { icon: 'mdi-package-variant-closed' },
  warehouse_merchandise_stock: { icon: 'mdi-warehouse' },
  warehouse_storage_revenue: { icon: 'mdi-receipt-text-outline' },
  warehouse_transfers_volume: { icon: 'mdi-swap-horizontal' },
  client_invoicing_revenue: { icon: 'mdi-account-cash' },
  client_settlement_receivables: { icon: 'mdi-cash-check' },
  supplier_invoicing_payables: { icon: 'mdi-file-document-check' },
  supplier_settlement_payables: { icon: 'mdi-cash-register' },
  workforce_payroll_activity: { icon: 'mdi-account-hard-hat' },
  spare_parts_mro_stock: { icon: 'mdi-tools' },
  accounting_fec_ledger: { icon: 'mdi-book-open-page-variant-outline' },
  operational_trading_spread: { icon: 'mdi-chart-timeline-variant' },
};

export default {
  name: 'KpiCardGrid',
  props: {
    kpis: {
      type: Array,
      default: () => [],
    },
    locale: {
      type: String,
      default: 'en',
    },
    weightUnit: {
      type: String,
      default: 'kg',
    },
  },
  emits: ['open-drill-down', 'navigate-module'],
  computed: {
    intlLocale() {
      const code = String(this.locale || this.$i18n?.locale || 'en').slice(0, 2);
      if (code === 'fr') return 'fr-FR';
      if (code === 'es') return 'es-ES';
      return 'en-US';
    },
  },
  methods: {
    getKpiMeta(kpi) {
      return KPI_META[kpi?.id] || { icon: 'mdi-chart-box-outline' };
    },

    formatNum(val, decimals = 2) {
      if (val === null || val === undefined || val === '' || Number.isNaN(Number(val))) {
        return '—';
      }
      return new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
      }).format(Number(val));
    },

    formatInt(val) {
      if (val === null || val === undefined || val === '' || Number.isNaN(Number(val))) {
        return '—';
      }
      return new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 0,
      }).format(Number(val));
    },

    formatCurrency(val) {
      const formatted = this.formatNum(val, 2);
      return formatted === '—' ? '—' : `${formatted} ${this.$t('kpi_currency_mad')}`;
    },

    formatWeight(kgVal, tonnesVal = null) {
      if (this.weightUnit === 'tonnes') {
        const t = tonnesVal !== null && tonnesVal !== undefined
          ? Number(tonnesVal)
          : (kgVal !== null && kgVal !== undefined ? Number(kgVal) / 1000 : null);
        const formatted = this.formatNum(t, 3);
        return formatted === '—' ? '—' : `${formatted} ${this.$t('kpi_unit_tonnes')}`;
      }
      const formatted = this.formatNum(kgVal, 2);
      return formatted === '—' ? '—' : `${formatted} ${this.$t('kpi_unit_kg')}`;
    },

    formatPercent(val) {
      const formatted = this.formatNum(val, 2);
      return formatted === '—' ? '—' : `${formatted}%`;
    },

    translateReason(reasonCode) {
      const key = `kpi_reason_${reasonCode}`;
      if (this.$te && this.$te(key)) {
        return this.$t(key);
      }
      return String(reasonCode || '');
    },

    getTaxOrUnitBadge(kpi) {
      const id = kpi?.id;
      if (id === 'production_output_volume' || id === 'warehouse_merchandise_stock' || id === 'warehouse_transfers_volume') {
        return this.weightUnit === 'tonnes' ? this.$t('kpi_unit_tonnes') : this.$t('kpi_unit_kg');
      }
      if (id === 'production_yield_equilibrium') {
        return `% / ${this.weightUnit === 'tonnes' ? this.$t('kpi_unit_tonnes') : this.$t('kpi_unit_kg')}`;
      }
      if (kpi?.tax_basis === 'HT') return `${this.$t('kpi_currency_mad')} (${this.$t('kpi_basis_ht')})`;
      if (kpi?.tax_basis === 'TTC') return `${this.$t('kpi_currency_mad')} (${this.$t('kpi_basis_ttc')})`;
      if (kpi?.tax_basis === 'HT_AND_TTC') return `${this.$t('kpi_currency_mad')} (${this.$t('kpi_basis_ht_ttc')})`;
      return kpi?.currency || this.$t('kpi_currency_mad');
    },

    getPrimaryLabel(kpi) {
      const key = `kpi_primary_${kpi?.id}`;
      return this.$te && this.$te(key) ? this.$t(key) : this.$t(`kpi_title_${kpi?.id}`);
    },

    getPrimaryValueClass(kpi) {
      const m = kpi?.metrics || {};
      if (kpi?.id === 'production_yield_equilibrium' && m.equilibrium_kg !== null && m.equilibrium_kg !== undefined) {
        return Number(m.equilibrium_kg) < 0 ? 'text-warning' : 'text-kpi-accent';
      }
      if (kpi?.id === 'operational_trading_spread' || kpi?.id === 'accounting_fec_ledger') {
        const val = kpi.id === 'operational_trading_spread' ? m.operational_spread_mad : m.validated_net_result_mad;
        if (val !== null && val !== undefined) {
          return Number(val) < 0 ? 'text-error' : 'text-success';
        }
      }
      return 'text-kpi-accent';
    },

    formatPrimaryValue(kpi) {
      const m = kpi?.metrics || {};
      switch (kpi?.id) {
        case 'charges_purchases_ht':
          return this.formatCurrency(m.total_ht_mad);
        case 'production_output_volume':
          return this.formatWeight(m.total_output_kg, m.total_output_tonnes);
        case 'production_yield_equilibrium':
          return this.formatPercent(m.frozen_yield_pct);
        case 'shippings_sales_volume':
          return this.formatCurrency(m.total_value_ht_mad);
        case 'warehouse_merchandise_stock':
          return this.formatWeight(m.total_merchandise_weight_kg, m.total_merchandise_weight_tonnes);
        case 'warehouse_storage_revenue':
          return this.formatCurrency(m.total_ttc_mad);
        case 'warehouse_transfers_volume':
          return this.formatWeight(m.total_weight_kg, m.total_weight_tonnes);
        case 'client_invoicing_revenue':
          return this.formatCurrency(m.total_ttc_mad);
        case 'client_settlement_receivables':
          return this.formatCurrency(m.period_collected_mad);
        case 'supplier_invoicing_payables':
          return this.formatCurrency(m.total_ttc_mad);
        case 'supplier_settlement_payables':
          return this.formatCurrency(m.period_paid_mad);
        case 'workforce_payroll_activity':
          return this.formatCurrency(m.total_payroll_mad);
        case 'spare_parts_mro_stock':
          return this.formatCurrency(m.total_stock_value_mad);
        case 'accounting_fec_ledger':
          return this.formatCurrency(m.validated_net_result_mad);
        case 'operational_trading_spread':
          return this.formatCurrency(m.operational_spread_mad);
        default:
          return '—';
      }
    },

    getSecondaryRows(kpi) {
      const m = kpi?.metrics || {};
      switch (kpi?.id) {
        case 'charges_purchases_ht':
          return [
            { label: this.$t('kpi_metric_total_ttc'), value: this.formatCurrency(m.total_ttc_mad) },
            { label: this.$t('kpi_metric_total_weight'), value: this.formatWeight(m.total_weight_kg, m.total_weight_tonnes) },
            { label: this.$t('kpi_metric_records_invoiced'), value: `${this.formatInt(m.invoiced_count)} / ${this.formatInt(m.record_count)}` },
          ];
        case 'production_output_volume':
          return [
            { label: this.$t('kpi_metric_frozen_weight'), value: this.formatWeight(m.frozen_weight_kg) },
            { label: this.$t('kpi_metric_guano_weight'), value: this.formatWeight(m.guano_weight_kg) },
            { label: this.$t('kpi_metric_pkg_cost_ht'), value: this.formatCurrency(m.secondary_packaging_cost_mad) },
            { label: this.$t('kpi_metric_batches_count'), value: this.formatInt(m.production_count) },
          ];
        case 'production_yield_equilibrium':
          return [
            { label: this.$t('kpi_metric_fresh_input'), value: this.formatWeight(m.fresh_reception_kg) },
            { label: this.$t('kpi_metric_equilibrium'), value: this.formatWeight(m.equilibrium_kg) },
            { label: this.$t('kpi_metric_guano_ratio'), value: this.formatPercent(m.guano_ratio_pct) },
          ];
        case 'shippings_sales_volume':
          return [
            { label: this.$t('kpi_metric_total_weight'), value: this.formatWeight(m.total_weight_kg, m.total_weight_tonnes) },
            { label: this.$t('kpi_metric_shippings_count'), value: this.formatInt(m.shipping_count) },
            { label: this.$t('kpi_metric_pending_invoice'), value: this.formatInt(m.pending_invoice_count) },
          ];
        case 'warehouse_merchandise_stock':
          return [
            { label: this.$t('kpi_metric_company_stock'), value: `${this.formatWeight(m.company_weight_kg)} • ${this.formatCurrency(m.company_valuation_mad)}` },
            { label: this.$t('kpi_metric_client_stock'), value: `${this.formatWeight(m.client_weight_kg)} • ${this.formatInt(m.client_lots_count)} ${this.$t('kpi_unit_lots')}` },
            { label: this.$t('kpi_metric_packaging_units'), value: `${this.formatInt(m.packaging_units)} (${this.formatCurrency(m.packaging_valuation_mad)})` },
          ];
        case 'warehouse_storage_revenue':
          return [
            { label: this.$t('kpi_metric_total_ht'), value: this.formatCurrency(m.total_ht_mad) },
            { label: this.$t('kpi_metric_sejour_amount'), value: this.formatCurrency(m.total_sejour_mad) },
            { label: this.$t('kpi_metric_manipulation_amount'), value: this.formatCurrency(m.total_manipulation_mad) },
            { label: this.$t('kpi_metric_finalized_invoices'), value: this.formatInt(m.invoice_count) },
          ];
        case 'warehouse_transfers_volume':
          return [
            { label: this.$t('kpi_metric_weight_tonnes_alt'), value: this.formatWeight(m.total_weight_kg, m.total_weight_tonnes) },
            { label: this.$t('kpi_metric_transfers_count'), value: this.formatInt(m.transfer_count) },
          ];
        case 'client_invoicing_revenue':
          return [
            { label: this.$t('kpi_metric_total_ht'), value: this.formatCurrency(m.total_ht_mad) },
            { label: this.$t('kpi_metric_tva_amount'), value: this.formatCurrency(m.total_tva_mad) },
            { label: this.$t('kpi_metric_invoices_count'), value: this.formatInt(m.invoice_count) },
          ];
        case 'client_settlement_receivables':
          return [
            { label: this.$t('kpi_metric_period_outstanding'), value: this.formatCurrency(m.period_invoiced_outstanding_mad) },
            { label: this.$t('kpi_metric_overdue_amount'), value: this.formatCurrency(m.overdue_amount_mad) },
            { label: this.$t('kpi_metric_overdue_count'), value: this.formatInt(m.overdue_count) },
          ];
        case 'supplier_invoicing_payables':
          return [
            { label: this.$t('kpi_metric_total_ht'), value: this.formatCurrency(m.total_ht_mad) },
            { label: this.$t('kpi_metric_payment_orders'), value: `${this.formatInt(m.payment_orders_count)} • ${this.formatCurrency(m.payment_orders_total_mad)}` },
            { label: this.$t('kpi_metric_invoices_count'), value: this.formatInt(m.invoice_count) },
          ];
        case 'supplier_settlement_payables':
          return [
            { label: this.$t('kpi_metric_period_outstanding'), value: this.formatCurrency(m.period_invoiced_outstanding_mad) },
            { label: this.$t('kpi_metric_overdue_amount'), value: this.formatCurrency(m.overdue_amount_mad) },
            { label: this.$t('kpi_metric_overdue_count'), value: this.formatInt(m.overdue_count) },
          ];
        case 'workforce_payroll_activity':
          return [
            { label: this.$t('kpi_metric_active_workers'), value: this.formatInt(m.active_workers_count) },
            { label: this.$t('kpi_metric_worker_days'), value: this.formatInt(m.activity_days_count) },
            { label: this.$t('kpi_metric_unpaid_fortnights'), value: this.formatInt(m.unpaid_fortnights_count) },
          ];
        case 'spare_parts_mro_stock':
          return [
            { label: this.$t('kpi_metric_active_skus'), value: this.formatInt(m.active_skus_count) },
            { label: this.$t('kpi_metric_low_out_stock'), value: `${this.formatInt(m.low_stock_count)} / ${this.formatInt(m.out_of_stock_count)}` },
            { label: this.$t('kpi_metric_stock_out_cost'), value: this.formatCurrency(m.period_stock_out_cost_mad) },
          ];
        case 'accounting_fec_ledger':
          return [
            { label: this.$t('kpi_metric_validated_debit'), value: this.formatCurrency(m.validated_total_debit_mad) },
            { label: this.$t('kpi_metric_validated_credit'), value: this.formatCurrency(m.validated_total_credit_mad) },
            { label: this.$t('kpi_metric_validated_vs_draft'), value: `${this.formatInt(m.validated_entries_count)} / ${this.formatInt(m.period_draft_entries_count)}` },
          ];
        case 'operational_trading_spread':
          return [
            { label: this.$t('kpi_metric_sales_ht'), value: this.formatCurrency(m.sales_dispatches_ht_mad) },
            { label: this.$t('kpi_metric_charges_ht'), value: this.formatCurrency(m.charges_purchases_ht_mad) },
            { label: this.$t('kpi_metric_workforce_payroll'), value: this.formatCurrency(m.workforce_payroll_mad) },
          ];
        default:
          return [];
      }
    },
  },
};
</script>

<style scoped>
.kpi-card {
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
  transition: transform 0.18s ease, border-color 0.18s ease, box-shadow 0.18s ease;
}

.kpi-card:hover {
  border-color: rgba(123, 31, 162, 0.35) !important;
  transform: translateY(-2px);
}

.kpi-card--incomplete {
  border-color: rgba(245, 158, 11, 0.4) !important;
}

.kpi-card-icon-box {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(123, 31, 162, 0.11);
  border: 1px solid rgba(123, 31, 162, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}

.kpi-card-title {
  line-height: 1.3;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.kpi-primary-value {
  font-size: 1.5rem;
  font-weight: 800;
  line-height: 1.2;
  letter-spacing: -0.02em;
}

.text-kpi-accent {
  color: #7B1FA2;
}

.v-theme--dark .text-kpi-accent {
  color: #CE93D8;
}

.kpi-breakdown-row {
  padding: 4px 8px;
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), 0.03);
}

.kpi-incomplete-alert {
  line-height: 1.35;
}
</style>
