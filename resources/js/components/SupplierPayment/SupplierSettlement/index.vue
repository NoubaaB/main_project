<template>
<v-card class="ss-card" elevation="0">
  <!-- Hero Header -->
  <div class="ss-hero">
    <div class="ss-hero-inner">
      <div class="d-flex align-center ga-3 flex-wrap">
        <div class="ss-hero-icon">
          <v-icon size="30" color="white">mdi-cash-register</v-icon>
        </div>
        <div>
          <div class="ss-hero-title">{{ $t('supplier_settlement') }}</div>
          <div class="ss-hero-subtitle">{{ $t('supplier_settlement_desc') }}</div>
        </div>
      </div>
      <div class="ss-hero-actions">
        <!-- Year Switcher Pill -->
        <div class="ss-year-pill">
          <v-btn icon variant="text" size="x-small" @click="changeYear(-1)" class="ss-year-btn">
            <v-icon size="20">mdi-chevron-left</v-icon>
          </v-btn>
          <span class="ss-year-text">{{ currentYear }}</span>
          <v-btn icon variant="text" size="x-small" @click="changeYear(1)" class="ss-year-btn">
            <v-icon size="20">mdi-chevron-right</v-icon>
          </v-btn>
        </div>
        <!-- Year Status Chip -->
        <v-chip
          v-if="isClosed"
          color="error"
          variant="elevated"
          prepend-icon="mdi-lock"
          class="font-weight-bold"
        >
          {{ $t('year_closed') }}
        </v-chip>
        <v-chip
          v-else
          color="success"
          variant="elevated"
          prepend-icon="mdi-lock-open"
          class="font-weight-bold"
        >
          {{ $t('year_open') }}
        </v-chip>
        <v-btn
          v-if="auth.hasPermission('accounting.fec.view')"
          color="#7B1FA2"
          variant="elevated"
          size="small"
          rounded="pill"
          prepend-icon="mdi-book-open-page-variant-outline"
          class="font-weight-bold text-white"
          :to="{ name: 'accounting_fec', query: { year: currentYear } }"
        >
          {{ $t('accounting_fec') }}
        </v-btn>
      </div>
    </div>
  </div>

  <v-card-text class="pa-4 pa-md-5">
    <!-- Responsive KPI Summary Cards -->
    <v-row dense class="mb-4 g-3">
      <!-- Carry Forward -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="ss-kpi-card ss-kpi-carry" elevation="0">
          <div class="ss-kpi-top">
            <div class="ss-kpi-icon-wrap ss-kpi-icon-amber">
              <v-icon size="19">mdi-bank-transfer</v-icon>
            </div>
            <div class="ss-kpi-label">{{ $t('carry_forward') }}</div>
          </div>
          <div class="ss-kpi-value text-amber-darken-3">
            <template v-if="yearInvoicesLoading || store.loading">
              <div class="skel-bone" style="width: 140px; height: 22px; border-radius: 4px;"></div>
            </template>
            <template v-else>
              {{ main.formatDisplayNumber(totalCarryForward) }} <span class="ss-kpi-cur">{{ main.currency }}</span>
            </template>
          </div>
        </v-card>
      </v-col>
      <!-- Invoices -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="ss-kpi-card ss-kpi-invoices" elevation="0">
          <div class="ss-kpi-top">
            <div class="ss-kpi-icon-wrap ss-kpi-icon-orange">
              <v-icon size="19">mdi-file-document-outline</v-icon>
            </div>
            <div class="ss-kpi-label">{{ $t('supplier_invoices') }}</div>
          </div>
          <div class="ss-kpi-value text-deep-orange">
            <template v-if="yearInvoicesLoading || store.loading">
              <div class="skel-bone" style="width: 140px; height: 22px; border-radius: 4px;"></div>
            </template>
            <template v-else>
              {{ main.formatDisplayNumber(totalInvoices) }} <span class="ss-kpi-cur">{{ main.currency }}</span>
            </template>
          </div>
        </v-card>
      </v-col>
      <!-- Payments -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="ss-kpi-card ss-kpi-payments" elevation="0">
          <div class="ss-kpi-top">
            <div class="ss-kpi-icon-wrap ss-kpi-icon-teal">
              <v-icon size="19">mdi-cash-multiple</v-icon>
            </div>
            <div class="ss-kpi-label">{{ $t('payments') }}</div>
          </div>
          <div class="ss-kpi-value text-teal">
            <template v-if="yearInvoicesLoading || store.loading">
              <div class="skel-bone" style="width: 140px; height: 22px; border-radius: 4px;"></div>
            </template>
            <template v-else>
              {{ main.formatDisplayNumber(totalPayments) }} <span class="ss-kpi-cur">{{ main.currency }}</span>
            </template>
          </div>
        </v-card>
      </v-col>
      <!-- Outstanding Balance -->
      <v-col cols="12" sm="6" lg="3">
        <v-card class="ss-kpi-card" :class="totalBalance > 0 ? 'ss-kpi-bal-pos' : 'ss-kpi-bal-neg'" elevation="0">
          <div class="ss-kpi-top">
            <div class="ss-kpi-icon-wrap" :class="totalBalance > 0 ? 'ss-kpi-icon-red' : 'ss-kpi-icon-green'">
              <v-icon size="19">{{ totalBalance > 0 ? 'mdi-alert-circle-outline' : 'mdi-check-circle-outline' }}</v-icon>
            </div>
            <div class="ss-kpi-label">{{ $t('outstanding_balance') }}</div>
          </div>
          <div class="ss-kpi-value" :class="totalBalance > 0 ? 'text-error' : 'text-success'">
            <template v-if="yearInvoicesLoading || store.loading">
              <div class="skel-bone" style="width: 140px; height: 22px; border-radius: 4px;"></div>
            </template>
            <template v-else>
              {{ main.formatDisplayNumber(totalBalance) }} <span class="ss-kpi-cur">{{ main.currency }}</span>
            </template>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Navigation Tabs (Segment buttons matching Fortnight Management) -->
    <div class="ss-nav-toolbar mb-4">
      <SegmentedPillToggle
        v-model="activeTab"
        :items="[
          { value: 'balance', label: $t('balance_grid'), icon: 'mdi-calendar-month' },
          { value: 'analytics', label: $t('analytics'), icon: 'mdi-chart-bar' }
        ]"
        color="#E65100"
      />
    </div>

    <!-- TAB: Balance Grid -->
    <div v-if="activeTab==='balance'">
      <!-- Filter and Action Toolbar -->
      <div class="d-flex flex-wrap ga-2 mb-4 align-center ss-toolbar">
        <v-autocomplete
          v-model="selectedSupplierIds"
          :items="supplierItems"
          :label="$t('suppliers')"
          variant="outlined"
          density="compact"
          rounded="lg"
          color="#E65100"
          clearable
          hide-details
          multiple
          chips
          closable-chips
          small-chips
          class="flex-grow-1 ss-filter-input"
          :placeholder="$t('all')"
        >
          <template #chip="{ item }">
            <v-chip color="#E65100" variant="tonal" size="small">{{ item.title }}</v-chip>
          </template>
        </v-autocomplete>

        <v-btn
          variant="tonal"
          rounded="lg"
          size="small"
          color="#E65100"
          @click="toggleAllMonths"
          class="flex-shrink-0 font-weight-bold"
          :prepend-icon="isAllMonthsExpanded() ? 'mdi-unfold-less-horizontal' : 'mdi-unfold-more-horizontal'"
        >
          {{ isAllMonthsExpanded() ? $t('collapse_all') : $t('expand_all') }}
        </v-btn>

        <v-btn
          color="#E65100"
          variant="flat"
          rounded="lg"
          prepend-icon="mdi-plus"
          @click="openAddPayment()"
          :disabled="isClosed"
          size="small"
          class="flex-shrink-0 font-weight-bold"
        >
          {{ $t('add_payment') }}
        </v-btn>

        <v-btn
          icon
          variant="tonal"
          color="success"
          size="small"
          rounded="lg"
          @click="exportExcel"
          class="flex-shrink-0"
        >
          <v-icon size="18">mdi-file-excel-outline</v-icon>
          <v-tooltip activator="parent" location="top">{{ $t('export_excel') || 'Excel' }}</v-tooltip>
        </v-btn>

        <v-btn
          icon
          variant="tonal"
          color="#E65100"
          size="small"
          rounded="lg"
          @click="openPrintCustomizer"
          :loading="printLoading"
          class="flex-shrink-0"
        >
          <v-icon size="18">mdi-printer-outline</v-icon>
          <v-tooltip activator="parent" location="top">{{ $t('print') }}</v-tooltip>
        </v-btn>
      </div>

      <!-- Partnerless Invoices Notice -->
      <div
        v-if="unassignedInvoicesMeta.count > 0"
        class="d-flex align-center ga-2 px-3 py-2 mb-3 rounded-lg border text-caption"
        style="background: rgba(245, 124, 0, 0.08); border-color: rgba(245, 124, 0, 0.25) !important;"
      >
        <v-icon size="16" color="#E65100">mdi-information-outline</v-icon>
        <span>
          {{ $t('unassigned_invoices_excluded_hint', { count: unassignedInvoicesMeta.count, amount: `${main.formatDisplayNumber(unassignedInvoicesMeta.total)} ${main.currency}` }) }}
        </span>
      </div>

      <!-- Loading Month Rows Skeleton -->
      <div v-if="yearInvoicesLoading || store.loading" class="d-flex flex-column mb-4">
        <div
          v-for="sk in 12"
          :key="'ss-month-skel-' + sk"
          class="ss-month-row ss-skel-month-row"
        >
          <div class="ss-month-bar">
            <!-- Left: Month avatar circle + month name -->
            <div class="d-flex align-center ga-2 min-w-0">
              <div class="skel-bone skel-circle" style="width: 30px; height: 30px; flex-shrink: 0;"></div>
              <div class="skel-bone" style="width: 120px; height: 16px;"></div>
            </div>

            <!-- Right: Exact replica of the 4 metric pills + excel btn + chevron -->
            <div class="month-metrics-cluster">
              <!-- Pill 1: Invoices -->
              <div class="ss-metric-pill ss-metric-pill--invoices">
                <div class="ss-pill-icon-wrap ss-icon--orange">
                  <div class="skel-bone" style="width: 14px; height: 14px; border-radius: 4px;"></div>
                </div>
                <div class="ss-pill-body">
                  <div class="skel-bone mb-1" style="width: 44px; height: 8px; border-radius: 3px;"></div>
                  <div class="skel-bone" style="width: 76px; height: 12px; border-radius: 3px;"></div>
                </div>
              </div>

              <!-- Pill 2: Payments -->
              <div class="ss-metric-pill ss-metric-pill--payments">
                <div class="ss-pill-icon-wrap ss-icon--teal">
                  <div class="skel-bone" style="width: 14px; height: 14px; border-radius: 4px;"></div>
                </div>
                <div class="ss-pill-body">
                  <div class="skel-bone mb-1" style="width: 48px; height: 8px; border-radius: 3px;"></div>
                  <div class="skel-bone" style="width: 76px; height: 12px; border-radius: 3px;"></div>
                </div>
              </div>

              <!-- Pill 3: Balance -->
              <div class="ss-metric-pill ss-metric-pill--balance">
                <div class="ss-pill-icon-wrap ss-icon--red">
                  <div class="skel-bone" style="width: 14px; height: 14px; border-radius: 4px;"></div>
                </div>
                <div class="ss-pill-body">
                  <div class="skel-bone mb-1" style="width: 42px; height: 8px; border-radius: 3px;"></div>
                  <div class="skel-bone" style="width: 68px; height: 12px; border-radius: 3px;"></div>
                </div>
              </div>

              <!-- Pill 4: Carry Forward -->
              <div class="ss-metric-pill ss-metric-pill--carry">
                <div class="ss-pill-icon-wrap ss-icon--slate">
                  <div class="skel-bone" style="width: 14px; height: 14px; border-radius: 4px;"></div>
                </div>
                <div class="ss-pill-body">
                  <div class="skel-bone mb-1" style="width: 60px; height: 8px; border-radius: 3px;"></div>
                  <div class="skel-bone" style="width: 84px; height: 12px; border-radius: 3px;"></div>
                </div>
              </div>

              <!-- Excel Button Skeleton -->
              <div class="skel-bone rounded-lg" style="width: 28px; height: 28px; flex-shrink: 0;"></div>

              <!-- Chevron Skeleton -->
              <div class="skel-bone skel-circle" style="width: 20px; height: 20px; flex-shrink: 0;"></div>
            </div>
          </div>
        </div>
      </div>

      <template v-else>
        <!-- Month Rows Accordions -->
        <div
          v-for="m in months"
          :key="m.num"
          :id="'month-row-' + m.num"
          class="ss-month-row"
          :class="{'ss-month-disabled': isFutureMonth(m.num), 'ss-month-active': expandedMonths[m.num] && !isFutureMonth(m.num)}"
        >
          <div
            class="ss-month-bar"
            @click="!isFutureMonth(m.num) && toggleMonth(m.num)"
            :style="{cursor: isFutureMonth(m.num) ? 'default' : 'pointer'}"
          >
            <div class="d-flex align-center ga-2 min-w-0">
              <v-avatar size="30" :color="isFutureMonth(m.num) ? 'grey' : '#E65100'" variant="tonal">
                <span class="text-caption font-weight-bold">{{ m.num }}</span>
              </v-avatar>
              <span class="font-weight-bold text-capitalize ss-month-name" :style="{opacity: isFutureMonth(m.num) ? '.4' : '1'}">
                {{ m.label }} {{ currentYear }}
              </span>
              <v-chip
                v-if="currentMonth.year === currentYear && currentMonth.month === m.num"
                size="x-small"
                color="#E65100"
                variant="flat"
                class="font-weight-bold ml-1"
              >
                {{ $t('current') }}
              </v-chip>
            </div>

            <div class="month-metrics-cluster">
              <!-- Invoices KPI Pill -->
              <div class="ss-metric-pill ss-metric-pill--invoices">
                <div class="ss-pill-icon-wrap ss-icon--orange">
                  <v-icon size="14">mdi-receipt-text-outline</v-icon>
                </div>
                <div class="ss-pill-body">
                  <span class="ss-pill-label">{{ $t('invoices') }}</span>
                  <span class="ss-pill-value fnm-currency-num">
                    {{ main.formatDisplayNumber(monthTotals[m.num].invoices) }}
                    <span class="ss-pill-curr">{{ main.currency }}</span>
                  </span>
                </div>
              </div>

              <!-- Payments KPI Pill -->
              <div class="ss-metric-pill ss-metric-pill--payments">
                <div class="ss-pill-icon-wrap ss-icon--teal">
                  <v-icon size="14">mdi-cash-check</v-icon>
                </div>
                <div class="ss-pill-body">
                  <span class="ss-pill-label">{{ $t('payments') }}</span>
                  <span class="ss-pill-value fnm-currency-num">
                    {{ main.formatDisplayNumber(monthTotals[m.num].payments) }}
                    <span class="ss-pill-curr">{{ main.currency }}</span>
                  </span>
                </div>
              </div>

              <!-- Month Balance KPI Pill -->
              <div
                class="ss-metric-pill ss-metric-pill--balance"
                :class="monthTotals[m.num].balance > 0 ? 'ss-pill-bal--due' : 'ss-pill-bal--settled'"
              >
                <div
                  class="ss-pill-icon-wrap"
                  :class="monthTotals[m.num].balance > 0 ? 'ss-icon--red' : 'ss-icon--green'"
                >
                  <v-icon size="14">{{ monthTotals[m.num].balance > 0 ? 'mdi-alert-circle-outline' : 'mdi-check-circle-outline' }}</v-icon>
                </div>
                <div class="ss-pill-body">
                  <span class="ss-pill-label">{{ $t('balance') }}</span>
                  <span class="ss-pill-value fnm-currency-num">
                    {{ main.formatDisplayNumber(monthTotals[m.num].balance) }}
                    <span class="ss-pill-curr">{{ main.currency }}</span>
                  </span>
                </div>
              </div>

              <!-- Carry Forward / Cumulative KPI Pill -->
              <div class="ss-metric-pill ss-metric-pill--carry">
                <div class="ss-pill-icon-wrap ss-icon--slate">
                  <v-icon size="14">mdi-bank-transfer</v-icon>
                </div>
                <div class="ss-pill-body">
                  <span class="ss-pill-label">{{ $t('carry_forward') }}</span>
                  <span class="ss-pill-value fnm-currency-num">
                    {{ main.formatDisplayNumber(cumulativeBalance(m.num)) }}
                    <span class="ss-pill-curr">{{ main.currency }}</span>
                  </span>
                </div>
              </div>

              <v-btn
                v-if="!isFutureMonth(m.num)"
                icon
                variant="tonal"
                color="success"
                size="x-small"
                rounded="lg"
                class="ss-excel-btn"
                @click.stop="exportMonthExcel(m.num, m.label)"
                :disabled="!invoicesByMonth[m.num].length && !paymentsByMonth[m.num].length"
              >
                <v-icon size="14">mdi-file-excel-outline</v-icon>
                <v-tooltip activator="parent" location="top">{{ $t('export_excel') || 'Excel' }}</v-tooltip>
              </v-btn>
              <v-icon
                v-if="!isFutureMonth(m.num)"
                size="20"
                class="ss-chevron"
                :class="{'ss-chevron-expanded': expandedMonths[m.num]}"
              >
                mdi-chevron-down
              </v-icon>
            </div>
          </div>

          <!-- Expanded Content: Sub-tables -->
          <v-expand-transition>
            <div v-show="expandedMonths[m.num] && !isFutureMonth(m.num)" class="ss-expanded-area pa-3 pt-1">
              <v-row dense class="g-3">
                <!-- Left Table: Invoices -->
                <v-col cols="12" lg="6">
                  <div class="ss-sub-card">
                    <div class="ss-sub-header ss-sub-header-inv">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="16" color="#E65100">mdi-file-document-outline</v-icon>
                        <span class="text-truncate">{{ $t('supplier_invoices') }}</span>
                        <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold ml-1">
                          {{ invoicesByMonth[m.num].length }}
                        </v-chip>
                      </div>

                      <!-- Selected Invoices Action Bar in Sub-Header -->
                      <div v-if="getSelectedInvoicesCountMonth(m.num) > 0" class="d-flex align-center ga-2 flex-wrap">
                        <div class="ss-selected-badge ss-selected-badge-inv px-2 py-1 rounded-pill d-flex align-center ga-1">
                          <v-icon size="13" color="#E65100">mdi-checkbox-marked-circle</v-icon>
                          <span class="text-caption font-weight-bold">{{ getSelectedInvoicesCountMonth(m.num) }} {{ $t('selected') }}</span>
                          <span class="opacity-40">•</span>
                          <span class="text-caption font-weight-black text-deep-orange fnm-currency-num">
                            {{ main.formatDisplayNumber(getSelectedInvoicesTotalMonth(m.num)) }} {{ main.currency }}
                          </span>
                        </div>
                        <v-btn
                          size="x-small"
                          color="#E65100"
                          variant="flat"
                          rounded="lg"
                          prepend-icon="mdi-eye-check-outline"
                          class="font-weight-bold text-capitalize shadow-sm"
                          @click="viewSelectedInvoices(m.num)"
                        >
                          {{ $t('view_selected_invoices') }}
                        </v-btn>
                      </div>
                    </div>
                    <div class="ss-sub-table-wrap">
                      <table class="ss-table" v-if="invoicesByMonth[m.num].length">
                        <thead>
                          <tr>
                            <th class="ss-th text-center" style="width:40px; padding: 2px 4px;">
                              <v-checkbox-btn
                                :model-value="isAllInvoicesMonthSelected(m.num)"
                                :indeterminate="isSomeInvoicesMonthSelected(m.num)"
                                color="#E65100"
                                density="compact"
                                @click.stop="toggleAllInvoicesMonth(m.num)"
                              ></v-checkbox-btn>
                            </th>
                            <th class="ss-th text-center" style="width:90px">{{ $t('date') }}</th>
                            <th class="ss-th text-left">{{ $t('suppliers') }}</th>
                            <th class="ss-th text-center">{{ $t('tracking_number') }}</th>
                            <th class="ss-th text-right" style="width:90px">{{ $t('weight') }}</th>
                            <th class="ss-th text-right" style="width:110px">{{ $t('price') }}</th>
                            <th class="ss-th text-center" style="width:60px">{{ $t('actions') }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="inv in invoicesByMonth[m.num]" :key="inv.id" class="ss-row" :class="{'ss-row-selected': isInvoiceSelected(inv.id)}">
                            <td class="ss-td text-center" style="width:40px; padding: 2px 4px;">
                              <v-checkbox-btn
                                :model-value="isInvoiceSelected(inv.id)"
                                color="#E65100"
                                density="compact"
                                @click.stop="toggleInvoice(inv.id)"
                              ></v-checkbox-btn>
                            </td>
                            <td class="ss-td text-center text-caption font-monospace fnm-currency-num">{{ fmtDate(inv.date) }}</td>
                            <td class="ss-td text-left font-weight-medium text-truncate" style="max-width:140px">{{ inv._supplierNames }}</td>
                            <td class="ss-td text-center">
                              <v-chip size="x-small" color="#E65100" variant="tonal" class="fnm-currency-num">{{ inv._trackingStr }}</v-chip>
                            </td>
                            <td class="ss-td text-right font-monospace tabular-nums fnm-currency-num">{{ main.formatDisplayNumber(inv.total_weight) }}</td>
                            <td class="ss-td text-right font-weight-bold text-deep-orange font-monospace tabular-nums fnm-currency-num">
                              {{ main.formatDisplayNumber(getEffectiveInvoiceAmount(inv)) }}
                            </td>
                            <td class="ss-td text-center">
                              <v-btn icon size="x-small" variant="tonal" color="#E65100" rounded="lg" @click="viewInvoiceSource(inv)">
                                <v-icon size="14">mdi-eye</v-icon>
                                <v-tooltip activator="parent" location="top">{{ $t('view') }}</v-tooltip>
                              </v-btn>
                            </td>
                          </tr>
                          <tr v-if="!filteredYearSummary.length">
                <td colspan="5" class="ss-td text-center py-6 text-medium-emphasis">
                  {{ $t('no_data_available') }}
                </td>
              </tr>
              <tr class="ss-foot">
                            <td colspan="5" class="font-weight-bold text-right">{{ $t('total') }}</td>
                            <td class="font-weight-bold text-deep-orange text-right font-monospace tabular-nums fnm-currency-num">
                              {{ main.formatDisplayNumber(monthTotals[m.num].invoices) }}
                            </td>
                            <td></td>
                          </tr>
                        </tbody>
                      </table>
                      <div v-else class="text-center text-caption py-8 text-medium-emphasis">
                        <v-icon size="24" color="grey-lighten-1" class="d-block mx-auto mb-1">mdi-file-document-outline</v-icon>
                        {{ $t('no_data_available') || '-' }}
                      </div>
                    </div>
                  </div>
                </v-col>

                <!-- Right Table: Payments -->
                <v-col cols="12" lg="6">
                  <div class="ss-sub-card">
                    <div class="ss-sub-header ss-sub-header-pay">
                      <div class="d-flex align-center ga-2 min-w-0">
                        <v-icon size="16" color="teal">mdi-cash-multiple</v-icon>
                        <span class="text-truncate">{{ $t('payments') }}</span>
                        <v-chip size="x-small" color="teal" variant="tonal" class="font-weight-bold ml-1">
                          {{ paymentsByMonth[m.num].length }}
                        </v-chip>
                      </div>

                      <div class="d-flex align-center ga-2 flex-wrap justify-end ss-sub-header-actions">
                        <!-- Selected Payments Action Bar in Sub-Header -->
                        <template v-if="getSelectedPaymentsCountMonth(m.num) > 0">
                          <div class="ss-selected-badge ss-selected-badge-pay px-2 py-1 rounded-pill d-flex align-center ga-1">
                            <v-icon size="13" color="teal">mdi-cash-check</v-icon>
                            <span class="text-caption font-weight-bold">{{ getSelectedPaymentsCountMonth(m.num) }} {{ $t('selected') }}</span>
                            <span class="opacity-40">•</span>
                            <span class="text-caption font-weight-black text-teal fnm-currency-num">
                              {{ main.formatDisplayNumber(getSelectedPaymentsTotalMonth(m.num)) }} {{ main.currency }}
                            </span>
                          </div>
                          <v-btn
                            size="x-small"
                            color="error"
                            variant="flat"
                            rounded="lg"
                            prepend-icon="mdi-delete-sweep"
                            class="font-weight-bold text-capitalize shadow-sm"
                            @click.stop="confirmBulkDeleteMonth(m.num)"
                            :disabled="isClosed"
                          >
                            {{ $t('delete_selected') }}
                          </v-btn>
                        </template>

                        <!-- Month-scoped Add Payment Button -->
                        <v-tooltip location="top" :text="isClosed ? $t('year_closed') : `${$t('add_payment')} — ${m.label.charAt(0).toUpperCase() + m.label.slice(1)} ${currentYear}`">
                          <template #activator="{ props: tipProps }">
                            <span v-bind="tipProps" class="d-inline-flex">
                              <v-btn
                                size="x-small"
                                color="#E65100"
                                variant="flat"
                                rounded="lg"
                                prepend-icon="mdi-plus"
                                class="font-weight-bold text-none text-white ss-sub-add-pay-btn"
                                @click.stop="openAddPayment(m.num)"
                                :disabled="isClosed"
                              >
                                {{ $t('add_payment') }}
                              </v-btn>
                            </span>
                          </template>
                        </v-tooltip>
                      </div>
                    </div>
                    <div class="ss-sub-table-wrap">
                      <table class="ss-table" v-if="paymentsByMonth[m.num].length">
                        <thead>
                          <tr>
                            <th class="ss-th text-center" style="width:40px; padding: 2px 4px;">
                              <v-checkbox-btn
                                :model-value="isAllPaymentsMonthSelected(m.num)"
                                :indeterminate="isSomePaymentsMonthSelected(m.num)"
                                color="teal"
                                density="compact"
                                @click.stop="toggleAllPaymentsMonth(m.num)"
                              ></v-checkbox-btn>
                            </th>
                            <th class="ss-th text-center" style="width:90px">{{ $t('date') }}</th>
                            <th class="ss-th text-left">{{ $t('suppliers') }}</th>
                            <th class="ss-th text-center" style="width:100px">{{ $t('payment_type') }}</th>
                            <th class="ss-th text-left">{{ $t('payment_reference') }}</th>
                            <th class="ss-th text-right" style="width:110px">{{ $t('payment_amount') }}</th>
                            <th class="ss-th text-center" style="width:100px">{{ $t('actions') }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="p in paymentsByMonth[m.num]" :key="p.id" class="ss-row" :class="{'ss-row-selected': isPaymentSelected(p.id)}">
                            <td class="ss-td text-center" style="width:40px; padding: 2px 4px;">
                              <v-checkbox-btn
                                :model-value="isPaymentSelected(p.id)"
                                color="teal"
                                density="compact"
                                @click.stop="togglePayment(p.id)"
                              ></v-checkbox-btn>
                            </td>
                            <td class="ss-td text-center text-caption font-monospace fnm-currency-num">
                              <div>{{ fmtDate(p.date) }}</div>
                              <div v-if="p.due_date" class="text-medium-emphasis" style="font-size: 10px;">
                                {{ $t('due_date') }}: {{ fmtDate(p.due_date) }}
                              </div>
                            </td>
                            <td class="ss-td text-left font-weight-medium text-truncate" style="max-width:140px">{{ p._supplierName }}</td>
                            <td class="ss-td text-center">
                              <v-chip
                                size="x-small"
                                :color="p.payment_type==='cash'?'success':p.payment_type==='check'?'blue':p.payment_type==='bank_transfer'?'deep-purple':p.payment_type==='offset'?'indigo':'orange'"
                                variant="tonal"
                              >
                                {{ paymentTypeLabel(p.payment_type) }}
                              </v-chip>
                            </td>
                            <td class="ss-td text-left text-truncate font-monospace fnm-currency-num" style="max-width:110px">{{ p.reference || '-' }}</td>
                            <td class="ss-td text-right font-weight-bold text-teal font-monospace tabular-nums fnm-currency-num">
                              {{ main.formatDisplayNumber(p.amount) }}
                            </td>
                            <td class="ss-td text-center">
                              <v-btn icon size="x-small" variant="tonal" color="warning" rounded="lg" class="mr-1" @click="editPayment(p)" :disabled="isClosed">
                                <v-icon size="14">mdi-pencil</v-icon>
                                <v-tooltip activator="parent" location="top">{{ $t('edit') }}</v-tooltip>
                              </v-btn>
                              <v-btn icon size="x-small" variant="tonal" color="error" rounded="lg" class="mr-1" @click="confirmDelete(p.id)" :disabled="isClosed">
                                <v-icon size="14">mdi-delete</v-icon>
                                <v-tooltip activator="parent" location="top">{{ $t('delete') }}</v-tooltip>
                              </v-btn>
                              <v-btn icon size="x-small" variant="tonal" color="blue-grey" rounded="lg" @click="openAuditLog(p.id)">
                                <v-icon size="14">mdi-history</v-icon>
                                <v-tooltip activator="parent" location="top">{{ $t('audit_log') }}</v-tooltip>
                              </v-btn>
                            </td>
                          </tr>
                          <tr v-if="!filteredYearSummary.length">
                <td colspan="5" class="ss-td text-center py-6 text-medium-emphasis">
                  {{ $t('no_data_available') }}
                </td>
              </tr>
              <tr class="ss-foot">
                            <td colspan="5" class="font-weight-bold text-right">{{ $t('total') }}</td>
                            <td class="font-weight-bold text-teal text-right font-monospace tabular-nums fnm-currency-num">
                              {{ main.formatDisplayNumber(monthTotals[m.num].payments) }}
                            </td>
                            <td></td>
                          </tr>
                        </tbody>
                      </table>
                      <div v-else class="text-center text-caption py-8 text-medium-emphasis">
                        <v-icon size="24" color="grey-lighten-1" class="d-block mx-auto mb-1">mdi-cash-multiple</v-icon>
                        {{ $t('no_data_available') || '-' }}
                      </div>
                    </div>
                  </div>
                </v-col>
              </v-row>
            </div>
          </v-expand-transition>
        </div>

        <!-- Year Summary Section (Loops over filteredYearSummary to fix filter bug) -->
        <div class="mt-6 mb-2">
          <div class="ss-section-title">
            <v-icon size="18" color="#E65100" class="mr-2">mdi-sigma</v-icon>
            {{ $t('year_summary') }}
          </div>
        </div>
        <div class="ss-table-wrap">
          <table class="ss-table">
            <thead>
              <tr>
                <th class="ss-th text-left">{{ $t('suppliers') }}</th>
                <th class="ss-th text-right" style="width:160px">{{ $t('carry_forward') }}</th>
                <th class="ss-th text-right" style="width:170px">{{ $t('supplier_invoices') }}</th>
                <th class="ss-th text-right" style="width:170px">{{ $t('payments') }}</th>
                <th class="ss-th text-right" style="width:180px">{{ $t('outstanding_balance') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in filteredYearSummary" :key="s.supplier_id" class="ss-row">
                <td class="ss-td text-left font-weight-bold">
                  <div class="d-flex align-center ga-1">
                    <span>{{ s.supplier_name }}</span>
                    <v-chip
                      v-if="s.enable_plafond"
                      size="x-small"
                      :color="(s.plafond_amount > 0 && s.balance >= s.plafond_amount) ? 'error' : '#E65100'"
                      variant="tonal"
                      class="ml-1 font-weight-bold"
                      :title="$t('debt_plafond')"
                    >
                      <v-icon start size="10">{{ (s.plafond_amount > 0 && s.balance >= s.plafond_amount) ? 'mdi-alert' : 'mdi-shield-check' }}</v-icon>
                      {{ main.formatDisplayNumber(s.plafond_amount) }}
                    </v-chip>
                  </div>
                </td>
                <td class="ss-td text-right font-monospace tabular-nums">
                  <div>{{ main.formatDisplayNumber(s.carry_forward) }}</div>
                  <v-chip
                    v-if="s.rapport_configured || Number(s.carry_forward) !== 0"
                    size="x-small"
                    variant="flat"
                    class="text-white font-weight-bold mt-1"
                    :style="{ backgroundColor: s.rapport_color || '#2E7D32' }"
                  >
                    {{ s.rapport_label || (s.rapport_mode === 'manual' ? $t('rapport_mode_manual') : $t('rapport_mode_automatic')) }}
                  </v-chip>
                </td>
                <td class="ss-td text-right text-deep-orange font-weight-medium font-monospace tabular-nums">{{ main.formatDisplayNumber(s.total_invoices) }}</td>
                <td class="ss-td text-right text-teal font-weight-medium font-monospace tabular-nums">{{ main.formatDisplayNumber(s.total_payments) }}</td>
                <td class="ss-td text-right font-weight-bold font-monospace tabular-nums" :class="{'text-success': s.balance <= 0, 'text-deep-orange': s.balance > 0}">
                  {{ main.formatDisplayNumber(s.balance) }} {{ main.currency }}
                </td>
              </tr>
              <tr v-if="!filteredYearSummary.length">
                <td colspan="5" class="ss-td text-center py-6 text-medium-emphasis">
                  {{ $t('no_data_available') }}
                </td>
              </tr>
            </tbody>
            <tfoot v-if="filteredYearSummary.length" class="ss-tfoot erp-tfoot erp-tfoot--supplier-invoice">
              <tr>
                <td class="text-left">
                  <div class="erp-tfoot-summary-tag">
                    <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                    <span class="erp-tfoot-summary-tag__count">{{ filteredYearSummary.length }}</span>
                  </div>
                </td>
                <td class="text-right">
                  <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(totalCarryForward) }}</span>
                  </div>
                </td>
                <td class="text-right">
                  <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(totalInvoices) }}</span>
                  </div>
                </td>
                <td class="text-right">
                  <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(totalPayments) }}</span>
                  </div>
                </td>
                <td class="text-right">
                  <div
                    class="erp-tfoot-metric"
                    :class="totalBalance <= 0 ? 'erp-tfoot-metric--money' : 'erp-tfoot-metric--primary'"
                  >
                    <span class="erp-tfoot-metric__sig">Σ</span>
                    <span class="erp-tfoot-metric__val">{{ main.formatDisplayNumber(totalBalance) }}</span>
                    <span class="erp-tfoot-metric__unit">{{ main.currency }}</span>
                  </div>
                </td>
              </tr>
            </tfoot>
          </table>
        </div>

        <!-- Year Actions Bar -->
        <div class="d-flex ga-2 mt-4 justify-end">
          <v-btn
            v-if="!isClosed"
            color="#E65100"
            variant="flat"
            rounded="lg"
            prepend-icon="mdi-lock"
            @click="closeYearDialog=true"
            class="font-weight-bold"
          >
            {{ $t('close_year') }}
          </v-btn>
          <v-btn
            v-if="isClosed"
            color="warning"
            variant="outlined"
            rounded="lg"
            prepend-icon="mdi-lock-open"
            @click="reopenDialog=true"
            class="font-weight-bold"
          >
            {{ $t('reopen_year') }}
          </v-btn>
        </div>
      </template>
    </div>

    <!-- TAB: Analytics -->
    <div v-if="activeTab==='analytics'" class="ss-analytics-container">
      <!-- Top Control Toolbar -->
      <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4 ss-analytics-toolbar">
        <div class="d-flex flex-wrap align-center ga-2 flex-grow-1" style="max-width: 480px;">
          <!-- Synergized supplier filter -->
          <v-autocomplete
            v-model="selectedSupplierIds"
            :items="supplierItems"
            :label="$t('suppliers')"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#E65100"
            hide-details
            multiple
            chips
            closable-chips
            small-chips
            class="flex-grow-1 ss-filter-input"
            :placeholder="$t('all')"
          >
            <template #chip="{ item }">
              <v-chip color="#E65100" variant="tonal" size="small">{{ item.title }}</v-chip>
            </template>
          </v-autocomplete>
        </div>

        <div class="d-flex flex-wrap align-center ga-2">
          <!-- Horizon Period Filter -->
          <SegmentedPillToggle
            v-model="analyticsPeriod"
            :items="[
              { value: 'year', label: $t('full_year') },
              { value: 'q1', label: 'Q1' },
              { value: 'q2', label: 'Q2' },
              { value: 'q3', label: 'Q3' },
              { value: 'q4', label: 'Q4' },
              { value: 'active', label: $t('preset_active_months') }
            ]"
            color="#E65100"
          />

          <!-- Chart Visualization Mode -->
          <SegmentedPillToggle
            v-model="analyticsChartType"
            :items="[
              { value: 'flow', label: $t('chart_flow_mode'), icon: 'mdi-chart-line' },
              { value: 'cumulative', label: $t('chart_cumulative_mode'), icon: 'mdi-chart-areaspline' },
              { value: 'rate', label: $t('chart_rate_mode'), icon: 'mdi-chart-box' }
            ]"
            color="#E65100"
          />
        </div>
      </div>

      <!-- Analytics Loading Skeleton -->
      <template v-if="yearInvoicesLoading || store.loading">
        <!-- 4 Executive KPI Insight Cards Skeleton -->
        <v-row dense class="mb-4">
          <v-col v-for="k in 4" :key="'ss-an-kpi-skel-' + k" cols="12" sm="6" lg="3">
            <v-card class="ss-kpi-card pa-4" rounded="xl" elevation="0">
              <div class="d-flex align-center justify-space-between mb-2">
                <div class="skel-bone" style="width: 96px; height: 12px;"></div>
                <div v-if="k === 3" class="skel-bone skel-pill" style="width: 72px; height: 20px;"></div>
                <div v-else class="skel-bone skel-circle" style="width: 36px; height: 36px; flex-shrink: 0;"></div>
              </div>
              <div class="ss-analytics-kpi-val d-flex align-center">
                <div class="skel-bone" style="width: 152px; height: 26px;"></div>
              </div>
              <div v-if="k === 3" class="mt-2">
                <div class="skel-bone skel-pill" style="width: 100%; height: 6px;"></div>
              </div>
              <div v-else class="d-flex align-center justify-space-between mt-2 pt-2 border-t">
                <div class="skel-bone" style="width: 72px; height: 11px;"></div>
                <div class="skel-bone" style="width: 92px; height: 11px;"></div>
              </div>
            </v-card>
          </v-col>
        </v-row>

        <!-- Primary Visualization Card Skeleton (330px Chart) -->
        <div class="ss-panel-card mb-4">
          <div class="d-flex align-center justify-space-between mb-3 flex-wrap ga-2">
            <div class="d-flex align-center ga-2">
              <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px;"></div>
              <div class="skel-bone" style="width: 185px; height: 18px;"></div>
            </div>
            <div class="skel-bone" style="width: 96px; height: 12px;"></div>
          </div>
          <div class="d-flex flex-column justify-space-between" style="height: 330px; padding: 16px 12px 8px;">
            <div class="d-flex align-end justify-space-between ga-2" style="height: 274px; width: 100%;">
              <div v-for="b in 12" :key="'ss-an-bar-skel-' + b" class="d-flex align-end justify-center ga-1 flex-grow-1 h-100">
                <div class="skel-bone" :style="{ width: '40%', height: (24 + ((b * 23) % 66)) + '%', borderRadius: '4px 4px 0 0' }"></div>
                <div class="skel-bone" :style="{ width: '40%', height: (18 + ((b * 17) % 58)) + '%', borderRadius: '4px 4px 0 0' }"></div>
              </div>
            </div>
            <div class="d-flex justify-space-between mt-2">
              <div v-for="t in 12" :key="'ss-an-lbl-skel-' + t" class="skel-bone" style="width: 24px; height: 10px;"></div>
            </div>
          </div>
        </div>

        <!-- Secondary Visualizations Grid Skeleton -->
        <v-row dense class="mb-4">
          <!-- Left: Top 5 Suppliers Leaderboard Skeleton -->
          <v-col cols="12" md="6">
            <div class="ss-panel-card h-100">
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px;"></div>
                  <div class="skel-bone" style="width: 145px; height: 18px;"></div>
                </div>
                <div class="skel-bone" style="width: 82px; height: 12px;"></div>
              </div>
              <div class="d-flex flex-column ga-3">
                <div v-for="r in 5" :key="'ss-an-top-skel-' + r" class="pa-3 rounded-lg border bg-surface">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="d-flex align-center ga-2">
                      <div class="skel-bone skel-circle" style="width: 24px; height: 24px; flex-shrink: 0;"></div>
                      <div class="skel-bone" :style="{ width: (100 + ((r * 19) % 50)) + 'px', height: '14px' }"></div>
                    </div>
                    <div class="skel-bone" style="width: 112px; height: 14px;"></div>
                  </div>
                  <div class="skel-bone skel-pill my-1" style="width: 100%; height: 5px;"></div>
                  <div class="d-flex align-center justify-space-between mt-1">
                    <div class="skel-bone" style="width: 128px; height: 11px;"></div>
                    <div class="skel-bone" style="width: 118px; height: 11px;"></div>
                  </div>
                </div>
              </div>
            </div>
          </v-col>

          <!-- Right: Payment Methods Donut Skeleton (240px Circular Donut) -->
          <v-col cols="12" md="6">
            <div class="ss-panel-card h-100">
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="skel-bone skel-circle" style="width: 20px; height: 20px;"></div>
                  <div class="skel-bone" style="width: 185px; height: 18px;"></div>
                </div>
                <div class="skel-bone" style="width: 92px; height: 12px;"></div>
              </div>
              <div class="d-flex align-center justify-center" style="height: 240px;">
                <div class="skel-bone skel-circle d-flex align-center justify-center" style="width: 184px; height: 184px;">
                  <div style="width: 108px; height: 108px; border-radius: 50%; background: rgb(var(--v-theme-surface));"></div>
                </div>
              </div>
              <div class="mt-3 d-flex flex-column ga-2">
                <div v-for="m in 4" :key="'ss-an-meth-skel-' + m" class="d-flex align-center justify-space-between px-2 py-1 rounded border bg-surface">
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone" style="width: 86px; height: 12px;"></div>
                    <div class="skel-bone skel-pill" style="width: 26px; height: 18px;"></div>
                  </div>
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone" style="width: 88px; height: 12px;"></div>
                    <div class="skel-bone" style="width: 36px; height: 12px;"></div>
                  </div>
                </div>
              </div>
            </div>
          </v-col>
        </v-row>

        <!-- Monthly Performance Ledger Table Skeleton -->
        <div class="ss-panel-card">
          <div class="d-flex align-center justify-space-between mb-3">
            <div class="d-flex align-center ga-2">
              <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px;"></div>
              <div class="skel-bone" style="width: 165px; height: 18px;"></div>
            </div>
            <div class="skel-bone" style="width: 42px; height: 12px;"></div>
          </div>
          <div class="table-responsive">
            <table class="ss-ledger-table">
              <thead>
                <tr>
                  <th class="text-left">{{ $t('month') }}</th>
                  <th class="text-right">{{ $t('supplier_invoices') }}</th>
                  <th class="text-right">{{ $t('payments') }}</th>
                  <th class="text-right">{{ $t('net_movement') }}</th>
                  <th class="text-right">{{ $t('outstanding_balance') }}</th>
                  <th class="text-center">{{ $t('settlement_rate') }}</th>
                  <th class="text-center" style="width: 80px">{{ $t('actions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="mr in 12" :key="'ss-an-ledger-skel-' + mr" class="app-skeleton-table-row">
                  <td class="text-left">
                    <div class="d-flex align-center ga-2">
                      <div class="skel-bone skel-circle" style="width: 8px; height: 8px; flex-shrink: 0;"></div>
                      <div class="skel-bone" style="width: 92px; height: 13px;"></div>
                    </div>
                  </td>
                  <td class="text-right"><div class="skel-bone ml-auto" style="width: 86px; height: 13px;"></div></td>
                  <td class="text-right"><div class="skel-bone ml-auto" style="width: 86px; height: 13px;"></div></td>
                  <td class="text-right"><div class="skel-bone ml-auto" style="width: 76px; height: 13px;"></div></td>
                  <td class="text-right"><div class="skel-bone ml-auto" style="width: 96px; height: 13px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-pill mx-auto" style="width: 48px; height: 20px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-circle mx-auto" style="width: 24px; height: 24px;"></div></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <template v-else>
      <!-- 4 Executive KPI Insight Cards -->
      <v-row dense class="mb-4">
        <!-- 1. Total Invoiced -->
        <v-col cols="12" sm="6" lg="3">
          <v-card class="ss-kpi-card pa-4" rounded="xl" elevation="0">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('supplier_invoices') }}</span>
              <v-avatar size="36" style="background: rgba(230, 81, 0, 0.14);">
                <v-icon size="20" color="#E65100">mdi-file-document-multiple-outline</v-icon>
              </v-avatar>
            </div>
            <div class="ss-analytics-kpi-val text-deep-orange-darken-3">
              {{ main.formatDisplayNumber(analyticsKPIs.invoiced) }} <span class="text-caption font-weight-bold text-medium-emphasis">{{ main.currency }}</span>
            </div>
            <div class="d-flex align-center justify-space-between mt-2 pt-2 border-t text-caption text-medium-emphasis">
              <span>{{ analyticsKPIs.invoiceCount }} {{ $t('supplier_invoices') }}</span>
              <span v-if="analyticsKPIs.totalWeight > 0" class="font-weight-medium">{{ main.formatDisplayNumber(analyticsKPIs.totalWeight) }} KG</span>
              <span v-else class="font-weight-medium">{{ $t('average_invoice') }}: {{ main.formatDisplayNumber(analyticsKPIs.avgInvoice) }}</span>
            </div>
          </v-card>
        </v-col>

        <!-- 2. Total Settled / Paid -->
        <v-col cols="12" sm="6" lg="3">
          <v-card class="ss-kpi-card pa-4" rounded="xl" elevation="0">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('payments') }}</span>
              <v-avatar size="36" style="background: rgba(0, 137, 123, 0.14);">
                <v-icon size="20" color="#00897B">mdi-cash-check</v-icon>
              </v-avatar>
            </div>
            <div class="ss-analytics-kpi-val text-teal-darken-2">
              {{ main.formatDisplayNumber(analyticsKPIs.payments) }} <span class="text-caption font-weight-bold text-medium-emphasis">{{ main.currency }}</span>
            </div>
            <div class="d-flex align-center justify-space-between mt-2 pt-2 border-t text-caption text-medium-emphasis">
              <span>{{ analyticsKPIs.paymentCount }} {{ $t('payments') }}</span>
              <span class="font-weight-medium">{{ $t('average_payment') }}: {{ main.formatDisplayNumber(analyticsKPIs.avgPayment) }}</span>
            </div>
          </v-card>
        </v-col>

        <!-- 3. Settlement Rate -->
        <v-col cols="12" sm="6" lg="3">
          <v-card class="ss-kpi-card pa-4" rounded="xl" elevation="0">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('settlement_rate') }}</span>
              <v-chip size="x-small" :color="analyticsKPIs.settlementRate >= 90 ? 'success' : (analyticsKPIs.settlementRate >= 50 ? 'warning' : 'error')" variant="flat" class="font-weight-bold">
                {{ analyticsKPIs.settlementRate >= 90 ? $t('healthy_status') : (analyticsKPIs.settlementRate >= 50 ? $t('pending_settlements') : $t('action_required')) }}
              </v-chip>
            </div>
            <div class="ss-analytics-kpi-val" :class="analyticsKPIs.settlementRate >= 90 ? 'text-success' : (analyticsKPIs.settlementRate >= 50 ? 'text-warning' : 'text-error')">
              {{ analyticsKPIs.settlementRate }}%
            </div>
            <div class="mt-2">
              <v-progress-linear :model-value="analyticsKPIs.settlementRate" :color="analyticsKPIs.settlementRate >= 90 ? 'success' : (analyticsKPIs.settlementRate >= 50 ? '#E65100' : 'error')" height="6" rounded></v-progress-linear>
            </div>
          </v-card>
        </v-col>

        <!-- 4. Net Outstanding Balance -->
        <v-col cols="12" sm="6" lg="3">
          <v-card class="ss-kpi-card pa-4" rounded="xl" elevation="0">
            <div class="d-flex align-center justify-space-between mb-2">
              <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('outstanding_balance') }}</span>
              <v-avatar size="36" :style="totalBalance > 0 ? 'background: rgba(211, 47, 47, 0.14);' : 'background: rgba(46, 125, 50, 0.14);'">
                <v-icon size="20" :color="totalBalance > 0 ? '#C62828' : '#2E7D32'">mdi-scale-balance</v-icon>
              </v-avatar>
            </div>
            <div class="ss-analytics-kpi-val" :class="totalBalance > 0 ? 'text-error' : 'text-success'">
              {{ main.formatDisplayNumber(totalBalance) }} <span class="text-caption font-weight-bold text-medium-emphasis">{{ main.currency }}</span>
            </div>
            <div class="d-flex align-center justify-space-between mt-2 pt-2 border-t text-caption text-medium-emphasis">
              <span>{{ $t('carry_forward') }}: {{ main.formatDisplayNumber(totalCarryForward) }}</span>
              <span class="font-weight-medium">{{ $t('net_annual_movement') }}: {{ main.formatDisplayNumber(analyticsKPIs.netBalance) }}</span>
            </div>
          </v-card>
        </v-col>
      </v-row>

      <!-- Primary Visualization Card -->
      <div class="ss-panel-card mb-4">
        <div class="d-flex align-center justify-space-between mb-3 flex-wrap ga-2">
          <div class="ss-section-title">
            <v-icon size="20" color="#E65100" class="mr-2">
              {{ analyticsChartType === 'cumulative' ? 'mdi-chart-areaspline' : (analyticsChartType === 'rate' ? 'mdi-chart-box' : 'mdi-chart-bar') }}
            </v-icon>
            {{ analyticsChartType === 'cumulative' ? $t('chart_cumulative_mode') : (analyticsChartType === 'rate' ? $t('chart_rate_mode') : $t('invoices_vs_payments')) }}
          </div>
          <span class="text-caption text-medium-emphasis font-weight-medium">
            {{ currentYear }} • {{ analyticsPeriod === 'year' ? $t('full_year') : analyticsPeriod.toUpperCase() }}
          </span>
        </div>
        <apexchart
          :key="analyticsChartType + analyticsPeriod + main.is_dark + (main.lang?.short || '')"
          :type="analyticsChartType === 'cumulative' ? 'area' : (analyticsChartType === 'rate' ? 'bar' : 'line')"
          :height="330"
          :options="primaryChartOptions"
          :series="primaryChartSeries"
        ></apexchart>
      </div>

      <!-- Secondary Visualizations Grid -->
      <v-row dense class="mb-4">
        <!-- Left: Top 5 Suppliers Leaderboard -->
        <v-col cols="12" md="6">
          <div class="ss-panel-card h-100">
            <div class="d-flex align-center justify-space-between mb-3">
              <div class="ss-section-title">
                <v-icon size="20" color="#E65100" class="mr-2">mdi-trophy-outline</v-icon>
                {{ $t('top_suppliers') }}
              </div>
              <span class="text-caption text-medium-emphasis">{{ $t('share_of_total') }}</span>
            </div>

            <div v-if="topSuppliersList.length" class="d-flex flex-column ga-3">
              <div
                v-for="sup in topSuppliersList"
                :key="sup.id"
                class="pa-3 rounded-lg border bg-surface"
              >
                <div class="d-flex align-center justify-space-between mb-1">
                  <div class="d-flex align-center ga-2">
                    <v-avatar size="24" :color="sup.rank === 1 ? 'amber-darken-2' : (sup.rank === 2 ? 'blue-grey-darken-1' : (sup.rank === 3 ? 'brown-darken-1' : 'grey-darken-1'))" class="text-white text-caption font-weight-bold">
                      {{ sup.rank }}
                    </v-avatar>
                    <span class="text-body-2 font-weight-bold">{{ sup.name }}</span>
                  </div>
                  <div class="text-right">
                    <span class="text-body-2 font-weight-bold text-deep-orange-darken-3">{{ main.formatDisplayNumber(sup.totalInvoiced) }} {{ main.currency }}</span>
                    <span class="text-caption text-medium-emphasis ml-1 font-weight-medium">({{ sup.share }}%)</span>
                  </div>
                </div>
                <v-progress-linear :model-value="sup.share" color="#E65100" height="5" rounded class="my-1"></v-progress-linear>
                <div class="d-flex align-center justify-space-between text-caption text-medium-emphasis mt-1">
                  <span>{{ $t('payments') }}: {{ main.formatDisplayNumber(sup.totalPayments) }} {{ main.currency }} ({{ sup.rate }}%)</span>
                  <span :class="sup.balance > 0 ? 'text-error font-weight-bold' : 'text-success font-weight-bold'">
                    {{ $t('outstanding_balance') }}: {{ main.formatDisplayNumber(sup.balance) }} {{ main.currency }}
                  </span>
                </div>
              </div>
            </div>
            <div v-else class="text-center py-8 text-medium-emphasis text-caption">
              {{ $t('no_data_period') }}
            </div>
          </div>
        </v-col>

        <!-- Right: Payment Methods Breakdown -->
        <v-col cols="12" md="6">
          <div class="ss-panel-card h-100">
            <div class="d-flex align-center justify-space-between mb-3">
              <div class="ss-section-title">
                <v-icon size="20" color="#00897B" class="mr-2">mdi-chart-donut</v-icon>
                {{ $t('payment_methods_distribution') }}
              </div>
              <span class="text-caption text-medium-emphasis">{{ main.formatDisplayNumber(paymentMethodsDistribution.totalAmount) }} {{ main.currency }}</span>
            </div>

            <div v-if="paymentMethodsDistribution.hasData">
              <apexchart
                :key="'donut-' + analyticsPeriod + main.is_dark + (main.lang?.short || '')"
                type="donut"
                :height="240"
                :options="donutChartOptions"
                :series="paymentMethodsDistribution.series"
              ></apexchart>
              <div class="mt-3 d-flex flex-column ga-2">
                <div
                  v-for="method in paymentMethodsDistribution.details"
                  :key="method.type"
                  class="d-flex align-center justify-space-between text-caption px-2 py-1 rounded border bg-surface"
                >
                  <div class="d-flex align-center ga-2">
                    <span class="font-weight-medium">{{ method.title }}</span>
                    <v-chip size="x-small" variant="tonal" color="blue-grey">{{ method.count }}</v-chip>
                  </div>
                  <div class="d-flex align-center ga-2">
                    <span class="font-weight-bold">{{ main.formatDisplayNumber(method.amount) }} {{ main.currency }}</span>
                    <span class="text-medium-emphasis">({{ method.percent }}%)</span>
                  </div>
                </div>
              </div>
            </div>
            <div v-else class="text-center py-8 text-medium-emphasis text-caption">
              {{ $t('no_data_period') }}
            </div>
          </div>
        </v-col>
      </v-row>

      <!-- Monthly Performance Ledger Table -->
      <div class="ss-panel-card">
        <div class="d-flex align-center justify-space-between mb-3">
          <div class="ss-section-title">
            <v-icon size="20" color="#E65100" class="mr-2">mdi-table-large</v-icon>
            {{ $t('monthly_performance') }}
          </div>
          <span class="text-caption text-medium-emphasis font-weight-medium">{{ currentYear }}</span>
        </div>

        <div class="table-responsive">
          <table class="ss-ledger-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('month') }}</th>
                <th class="text-right">{{ $t('supplier_invoices') }}</th>
                <th class="text-right">{{ $t('payments') }}</th>
                <th class="text-right">{{ $t('net_movement') }}</th>
                <th class="text-right">{{ $t('outstanding_balance') }}</th>
                <th class="text-center">{{ $t('settlement_rate') }}</th>
                <th class="text-center" style="width: 80px">{{ $t('actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in monthlyLedgerData" :key="'ledger-' + row.monthNum">
                <td class="font-weight-bold text-left">
                  <div class="d-flex align-center ga-2">
                    <v-badge dot :color="row.invoicesTotal > 0 || row.paymentsTotal > 0 ? '#E65100' : 'grey'"></v-badge>
                    <span>{{ row.monthLabel }}</span>
                  </div>
                </td>
                <td class="text-right text-deep-orange-darken-3 font-weight-bold">
                  {{ main.formatDisplayNumber(row.invoicesTotal) }}
                  <span class="text-caption text-medium-emphasis font-weight-regular" v-if="row.invoicesCount">({{ row.invoicesCount }})</span>
                </td>
                <td class="text-right text-teal-darken-2 font-weight-bold">
                  {{ main.formatDisplayNumber(row.paymentsTotal) }}
                  <span class="text-caption text-medium-emphasis font-weight-regular" v-if="row.paymentsCount">({{ row.paymentsCount }})</span>
                </td>
                <td class="text-right font-weight-bold" :class="row.net > 0 ? 'text-error' : (row.net < 0 ? 'text-success' : '')">
                  {{ main.formatDisplayNumber(row.net) }}
                </td>
                <td class="text-right font-weight-bold" :class="row.cumulative > 0 ? 'text-error' : 'text-success'">
                  {{ main.formatDisplayNumber(row.cumulative) }} {{ main.currency }}
                </td>
                <td class="text-center">
                  <v-chip size="x-small" :color="row.settlementRate >= 90 ? 'success' : (row.settlementRate >= 50 ? 'warning' : (row.invoicesTotal > 0 ? 'error' : 'grey'))" variant="tonal" class="font-weight-bold">
                    {{ row.settlementRate }}%
                  </v-chip>
                </td>
                <td class="text-center">
                  <v-btn
                    icon
                    size="x-small"
                    variant="tonal"
                    color="#E65100"
                    @click="jumpToMonthInGrid(row.monthNum)"
                    :title="$t('jump_to_month')"
                  >
                    <v-icon size="14">mdi-arrow-right-circle-outline</v-icon>
                  </v-btn>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      </template>
    </div>
  </v-card-text>

  <!-- Add/Edit Payment Dialog (AddCharge Style) -->
  <v-dialog v-model="showPayForm" max-width="620" persistent>
    <v-card class="rounded-xl shadow-lg ss-dialog-card">
      <v-card-title class="pa-4 d-flex align-center ss-modal-title">
        <div class="ss-modal-icon-wrap mr-3">
          <v-icon color="#E65100" size="22">mdi-cash-plus</v-icon>
        </div>
        <span class="font-weight-bold text-subtitle-1">{{ editId ? $t('edit_payment') : $t('add_payment') }}</span>
        <v-spacer/>
        <v-btn icon variant="text" size="small" @click="showPayForm=false;resetPayForm()"><v-icon>mdi-close</v-icon></v-btn>
      </v-card-title>
      <v-divider/>
      <v-card-text class="pa-4 pa-md-5">
        <!-- Date Picker with Quick Presets -->
        <div class="ss-datepicker-box mb-4">
          <div class="d-flex align-center justify-space-between mb-2 px-1">
            <div class="d-flex align-center ga-1">
              <v-icon size="16" color="#E65100">mdi-calendar-month</v-icon>
              <span class="text-caption font-weight-bold text-medium-emphasis">{{ $t('date') }}</span>
              <v-chip v-if="payForm.date" size="x-small" color="#E65100" variant="flat" class="ml-1 font-weight-bold text-white fnm-currency-num">
                {{ fmtDate(payForm.date) }}
              </v-chip>
            </div>
            <div class="d-flex ga-1">
              <v-btn size="x-small" variant="tonal" color="#E65100" rounded="lg" @click="setPayDateToday">{{ $t('today') }}</v-btn>
              <v-btn size="x-small" variant="tonal" color="blue-grey" rounded="lg" @click="setPayDateYesterday">{{ $t('yesterday') }}</v-btn>
            </div>
          </div>
          <div class="d-flex justify-center">
            <DatePicker ref="payDatePickerRef" v-model="payDateModel" :initial-page="payDateInitialPage" :is-dark="main.is_dark" :locale="main.lang?.short||'en'" mode="date" color="orange" :min-date="minPayDate" :max-date="maxPayDate" expanded />
          </div>
        </div>

        <!-- AddCharge Form Fields -->
        <v-form ref="payFormRef" v-model="payValid" @submit.prevent="savePayment">
          <!-- Partner Plafond & Balance Status Banner -->
          <div
            v-if="selectedPartnerPlafondInfo"
            class="d-flex flex-wrap align-center justify-space-between ga-2 pa-3 mb-4 rounded-lg border"
            :style="selectedPartnerPlafondInfo.exceeded ? 'background: rgba(211, 47, 47, 0.08); border-color: rgba(211, 47, 47, 0.35) !important;' : 'background: rgba(230, 81, 0, 0.06); border-color: rgba(230, 81, 0, 0.22) !important;'"
          >
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="18" :color="selectedPartnerPlafondInfo.exceeded ? 'error' : '#E65100'">
                {{ selectedPartnerPlafondInfo.exceeded ? 'mdi-alert-circle-outline' : 'mdi-shield-check-outline' }}
              </v-icon>
              <span class="text-caption font-weight-bold">
                {{ $t('outstanding_balance') }}:
                <span class="font-monospace fnm-currency-num" :class="selectedPartnerPlafondInfo.currentBalance > 0 ? 'text-error' : 'text-success'">
                  {{ main.formatDisplayNumber(selectedPartnerPlafondInfo.currentBalance) }} {{ main.currency }}
                </span>
              </span>
            </div>
            <div v-if="selectedPartnerPlafondInfo.enabled && selectedPartnerPlafondInfo.plafondAmount > 0" class="d-flex align-center ga-1 flex-wrap">
              <v-chip
                size="x-small"
                :color="selectedPartnerPlafondInfo.exceeded ? 'error' : '#E65100'"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t('debt_plafond') }} ({{ selectedPartnerPlafondInfo.plafondMode === 'annual' ? $t('annual_plafond') : $t('monthly_plafond') }}):
                {{ main.formatDisplayNumber(selectedPartnerPlafondInfo.plafondAmount) }} {{ main.currency }}
              </v-chip>
            </div>
          </div>

          <v-row dense>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="payForm.payment_type"
                :items="paymentTypes"
                :label="$t('payment_type')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-credit-card-outline"
                hide-details="auto"
              ></v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="payForm.supplier_id"
                :items="supplierItems"
                :label="$t('suppliers')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-account-tie-outline"
                hide-details="auto"
                @update:model-value="onSupplierChange"
              ></v-autocomplete>
            </v-col>
            <v-col cols="12" v-if="supplierInvoices.length || payForm.supplier_invoice_id">
              <v-autocomplete
                v-model="payForm.supplier_invoice_id"
                :items="supplierInvoiceOptions"
                :label="$t('supplier_invoices')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-file-document-outline"
                hide-details="auto"
                clearable
                :placeholder="$t('all')"
                @update:model-value="onInvoiceChange"
              ></v-autocomplete>
              <div
                v-if="selectedInvoiceSummary"
                class="d-flex flex-wrap align-center ga-3 mt-1 px-2 py-1 rounded border text-caption"
                style="background: rgba(var(--v-theme-on-surface), 0.03);"
              >
                <span>{{ $t('paid_amount') }}: <b class="text-teal">{{ main.formatDisplayNumber(selectedInvoiceSummary.paidAmount) }} {{ main.currency }}</b></span>
                <span>{{ $t('remaining_amount') }}: <b class="text-deep-orange">{{ main.formatDisplayNumber(selectedInvoiceSummary.remainingAmount) }} {{ main.currency }}</b></span>
                <span v-if="selectedInvoiceSummary.dueDate">{{ $t('due_date') }}: <b>{{ fmtDate(selectedInvoiceSummary.dueDate) }}</b></span>
              </div>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model.number="payForm.amount"
                :label="$t('payment_amount')"
                type="number"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-currency-usd"
                :rules="[v => Number(v) > 0 || $t('amount_must_be_positive')]"
                min="0.01"
                step="0.01"
                :suffix="main.currency"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-autocomplete
                ref="bankNameInput"
                v-model="payForm.bank_name"
                :items="bankNameItems"
                :label="$t('bank_name')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-bank-outline"
                hide-details="auto"
                clearable
                @update:search="val => bankNameSearch = val"
                @keydown.enter.prevent="createBankNameIfNew"
              >
                <template #no-data>
                  <v-list-item v-if="bankNameSearch?.trim()">
                    <v-list-item-title class="text-caption">
                      <v-icon size="16" class="mr-1">mdi-plus-circle-outline</v-icon>
                      {{ $t('press_enter_to_create') }} "<strong>{{ bankNameSearch }}</strong>"
                    </v-list-item-title>
                  </v-list-item>
                </template>
              </v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="payForm.reference"
                :label="$t('payment_reference')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-pound"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="payForm.due_date"
                type="date"
                :label="$t('due_date')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-calendar-clock"
                clearable
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-text-field
                v-model="payForm.notes"
                :label="$t('notes')"
                variant="outlined"
                density="compact"
                rounded="lg"
                color="#E65100"
                prepend-inner-icon="mdi-note-text-outline"
                hide-details="auto"
              ></v-text-field>
            </v-col>
          </v-row>
        </v-form>
      </v-card-text>
      <v-divider/>
      <v-card-actions class="pa-4">
        <v-spacer/>
        <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="showPayForm=false;resetPayForm()">{{ $t('cancel') }}</v-btn>
        <v-btn color="#E65100" variant="flat" rounded="lg" prepend-icon="mdi-content-save" :loading="saving" @click="savePayment" :disabled="!payForm.supplier_id||!payForm.amount||payForm.amount<=0||!payForm.date" class="font-weight-bold">
          {{ $t('save') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Delete Dialog -->
  <v-dialog v-model="deleteDialog" max-width="450">
    <v-card class="rounded-xl">
      <v-card-title class="pa-5 pb-2">
        <v-icon color="error" class="mr-2">mdi-alert-circle-outline</v-icon>
        {{ $t('confirm_delete') }}
      </v-card-title>
      <v-card-text class="pa-5 pt-2">
        {{ deleteBulk ? $t('confirm_bulk_delete_message',{count:selected.length}) : $t('confirm_delete_payment_message') }}
      </v-card-text>
      <v-card-actions class="pa-5 pt-0">
        <v-spacer/>
        <v-btn @click="deleteDialog=false" color="red-lighten-1" variant="text" rounded="lg">{{ $t('cancel') }}</v-btn>
        <v-btn color="error" variant="flat" rounded="lg" @click="execDelete" :loading="deleting" class="font-weight-bold">{{ $t('delete') }}</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Close Year Dialog -->
  <v-dialog v-model="closeYearDialog" max-width="500">
    <v-card class="rounded-xl">
      <v-card-title class="pa-5 pb-2">
        <v-icon color="#E65100" class="mr-2">mdi-lock</v-icon>
        {{ $t('fiscal_year_closing') }}
      </v-card-title>
      <v-card-text class="pa-5 pt-2">
        {{ $t('confirm_close_year', {year:currentYear}) }}
      </v-card-text>
      <v-card-actions class="pa-5 pt-0">
        <v-spacer/>
        <v-btn @click="closeYearDialog=false" color="red-lighten-1" variant="text" rounded="lg">{{ $t('cancel') }}</v-btn>
        <v-btn color="#E65100" variant="flat" rounded="lg" @click="doCloseYear" :loading="closingYear" class="font-weight-bold">{{ $t('close_year') }}</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Reopen Year Dialog -->
  <v-dialog v-model="reopenDialog" max-width="450">
    <v-card class="rounded-xl">
      <v-card-title class="pa-5 pb-2">
        <v-icon color="warning" class="mr-2">mdi-lock-open</v-icon>
        {{ $t('reopen_year') }}
      </v-card-title>
      <v-card-text class="pa-5 pt-2">
        {{ $t('confirm_reopen_year', {year:currentYear}) }}
      </v-card-text>
      <v-card-actions class="pa-5 pt-0">
        <v-spacer/>
        <v-btn @click="reopenDialog=false" color="red-lighten-1" variant="text" rounded="lg">{{ $t('cancel') }}</v-btn>
        <v-btn color="warning" variant="flat" rounded="lg" @click="doReopenYear" :loading="reopening" class="font-weight-bold">{{ $t('reopen_year') }}</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Summary Snackbar -->
  <v-snackbar
    v-model="summarySnackbar.show"
    :timeout="5000"
    location="top right"
    color="surface"
    rounded="lg"
    elevation="12"
    min-width="340"
    max-width="400"
    @update:modelValue="onSnackbarModelUpdate"
  >
    <v-progress-linear :model-value="snackbarProgress" color="#E65100" height="3" class="mb-2" rounded></v-progress-linear>
    <div class="d-flex align-start">
      <v-icon :color="summarySnackbar.color || 'success'" class="mr-2 mt-1">
        {{ summarySnackbar.color === 'error' ? 'mdi-alert-circle' : summarySnackbar.color === 'info' ? 'mdi-information-outline' : 'mdi-check-circle' }}
      </v-icon>
      <div class="flex-grow-1 min-w-0">
        <div class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</div>
        <v-divider v-if="summarySnackbar.detail" class="my-1"></v-divider>
        <div v-if="summarySnackbar.detail" class="text-caption text-medium-emphasis">
          {{ summarySnackbar.detail }}
        </div>
      </div>
    </div>
    <template #actions>
      <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
    </template>
  </v-snackbar>

  <!-- Print Trigger Floating Bar -->
  <div v-if="printReady" class="d-flex align-center ga-2 pa-3" style="position:fixed;bottom:20px;right:20px;z-index:999;background:rgba(230,81,0,.95);border-radius:16px;box-shadow:0 8px 32px rgba(230,81,0,.4)">
    <v-icon color="white" size="20">mdi-file-document-outline</v-icon>
    <span class="text-white text-body-2 font-weight-bold mr-2">{{ $t('settlement_bulletin') }} — {{ currentYear }}</span>
    <v-btn v-print="printCfg" color="white" variant="flat" size="small" rounded="lg" prepend-icon="mdi-printer" style="color:#E65100">{{ $t('print') }}</v-btn>
    <v-btn icon size="x-small" variant="text" color="white" @click="printReady = false"><v-icon size="18">mdi-close</v-icon></v-btn>
  </div>
  </v-card>

  <!-- Print Customizer Dialog -->
  <v-dialog v-model="printOptionsDialog" max-width="920" scrollable>
    <v-card class="rounded-xl shadow-lg ss-dialog-card">
      <v-card-title class="pa-4 d-flex align-center ss-modal-title" style="background: linear-gradient(135deg, #E65100 0%, #F57C00 100%); color: white;">
        <div class="ss-modal-icon-wrap mr-3" style="background: rgba(255,255,255,.2)">
          <v-icon color="white" size="22">mdi-printer-outline</v-icon>
        </div>
        <div class="flex-grow-1">
          <div class="font-weight-bold text-subtitle-1 text-white">{{ $t('print_customizer') }}</div>
          <div class="text-caption text-white" style="opacity:.85">{{ $t('choose_data_to_print') }}</div>
        </div>
        <v-chip color="white" variant="outlined" size="small" class="font-weight-bold mr-2">
          {{ currentYear }}
        </v-chip>
        <v-btn icon variant="text" size="small" color="white" @click="printOptionsDialog = false">
          <v-icon>mdi-close</v-icon>
        </v-btn>
      </v-card-title>

      <v-card-text class="pa-4 pa-md-5">
        <!-- Quick Presets -->
        <div class="mb-4">
          <div class="text-caption font-weight-bold text-medium-emphasis mb-2 text-uppercase">{{ $t('presets') || 'Presets' }}</div>
          <div class="d-flex flex-wrap ga-2">
            <v-btn
              size="small"
              rounded="lg"
              :variant="printOptions.preset === 'active' ? 'flat' : 'tonal'"
              color="#E65100"
              prepend-icon="mdi-calendar-check"
              class="font-weight-bold"
              @click="applyPrintPreset('active')"
            >
              {{ $t('preset_active_months') }}
            </v-btn>
            <v-btn
              size="small"
              rounded="lg"
              :variant="printOptions.preset === 'full' ? 'flat' : 'tonal'"
              color="#E65100"
              prepend-icon="mdi-file-document-multiple"
              class="font-weight-bold"
              @click="applyPrintPreset('full')"
            >
              {{ $t('preset_full_report') }}
            </v-btn>
            <v-btn
              size="small"
              rounded="lg"
              :variant="printOptions.preset === 'summary' ? 'flat' : 'tonal'"
              color="#E65100"
              prepend-icon="mdi-table"
              class="font-weight-bold"
              @click="applyPrintPreset('summary')"
            >
              {{ $t('preset_summary_only') }}
            </v-btn>
            <v-btn
              size="small"
              rounded="lg"
              :variant="printOptions.preset === 'current' ? 'flat' : 'tonal'"
              color="#E65100"
              prepend-icon="mdi-calendar-today"
              class="font-weight-bold"
              @click="applyPrintPreset('current')"
            >
              {{ $t('preset_current_month') }}
            </v-btn>
          </div>
        </div>

        <v-row dense>
          <!-- Left Column: Scope & Filters -->
          <v-col cols="12" md="6">
            <div class="pa-4 rounded-xl border bg-surface h-100">
              <div class="d-flex align-center ga-2 mb-3">
                <v-icon size="18" color="#E65100">mdi-filter-variant</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-uppercase">{{ $t('document_scope') }}</span>
              </div>

              <!-- Partner Filter -->
              <div class="mb-3">
                <v-autocomplete
                  v-model="selectedSupplierIds"
                  :items="supplierItems"
                  :label="$t('suppliers')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#E65100"
                  hide-details
                  multiple
                  chips
                  closable-chips
                  small-chips
                  :placeholder="$t('all')"
                >
                  <template #chip="{ item }">
                    <v-chip color="#E65100" variant="tonal" size="small">{{ item.title }}</v-chip>
                  </template>
                </v-autocomplete>
              </div>

              <!-- Month Selection Mode -->
              <div class="mb-3">
                <label class="text-caption font-weight-bold text-medium-emphasis mb-1 d-block">{{ $t('months_to_include') }}</label>
                <v-btn-toggle
                  v-model="printOptions.monthMode"
                  mandatory
                  density="compact"
                  rounded="lg"
                  color="#E65100"
                  variant="outlined"
                  class="w-100 ss-month-mode-toggle"
                >
                  <v-btn value="active" size="small" class="font-weight-bold">{{ $t('active_months_only') }}</v-btn>
                  <v-btn value="all" size="small" class="font-weight-bold">{{ $t('all_months') }}</v-btn>
                  <v-btn value="custom" size="small" class="font-weight-bold">{{ $t('custom_months') }}</v-btn>
                </v-btn-toggle>
              </div>

              <!-- Interactive Month Chips (if custom) -->
              <div v-if="printOptions.monthMode === 'custom'" class="mb-3 pa-2 rounded-lg border bg-surface-light">
                <div class="d-flex flex-wrap ga-1">
                  <v-chip
                    v-for="m in months"
                    :key="'pm-' + m.num"
                    size="small"
                    :color="isPrintMonthSelected(m.num) ? '#E65100' : 'grey'"
                    :variant="isPrintMonthSelected(m.num) ? 'flat' : 'outlined'"
                    class="font-weight-bold cursor-pointer"
                    @click="togglePrintMonth(m.num)"
                  >
                    {{ m.short }}
                  </v-chip>
                </div>
              </div>

              <!-- Custom Note / Observations -->
              <div class="mt-3">
                <v-textarea
                  v-model="printOptions.notes"
                  :label="$t('print_notes')"
                  :placeholder="$t('print_notes_placeholder')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#E65100"
                  rows="2"
                  auto-grow
                  hide-details
                ></v-textarea>
              </div>
            </div>
          </v-col>

          <!-- Right Column: Sections to Include -->
          <v-col cols="12" md="6">
            <div class="pa-4 rounded-xl border bg-surface h-100">
              <div class="d-flex align-center ga-2 mb-3">
                <v-icon size="18" color="#E65100">mdi-checkbox-multiple-marked-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-uppercase">{{ $t('sections_to_include') }}</span>
              </div>

              <div class="d-flex flex-column ga-2">
                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_header') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_header') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includeHeader" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_kpis') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_kpis') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includeKpis" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_invoices') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_invoices') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includeInvoices" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_payments') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_payments') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includePayments" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_year_summary') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_year_summary_supplier') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includeYearSummary" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_analytics') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_analytics') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includeAnalytics" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('include_signatures') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_signatures') }}</div>
                  </div>
                  <v-switch v-model="printOptions.includeSignatures" color="#E65100" density="compact" hide-details></v-switch>
                </div>

                <div class="d-flex align-center justify-space-between pa-2 rounded-lg border">
                  <div>
                    <div class="text-body-2 font-weight-bold">{{ $t('compact_print_mode') }}</div>
                    <div class="text-caption text-medium-emphasis">{{ $t('print_desc_compact') }}</div>
                  </div>
                  <v-switch v-model="printOptions.compactMode" color="#E65100" density="compact" hide-details></v-switch>
                </div>
              </div>
            </div>
          </v-col>
        </v-row>

        <!-- Status Bar -->
        <div class="mt-4 pa-3 rounded-lg border d-flex align-center justify-space-between flex-wrap ga-2" style="background: rgba(230,81,0,.06); border-color: rgba(230,81,0,.2) !important;">
          <div class="d-flex align-center ga-2">
            <v-icon color="#E65100" size="18">mdi-information-outline</v-icon>
            <span class="text-caption font-weight-bold" style="color: #E65100">
              {{ $t('ready_to_print') }}: {{ printableMonths.length }} {{ $t('months') || 'months' }} • {{ printableInvoicesCount }} {{ $t('supplier_invoices') }} • {{ printablePaymentsCount }} {{ $t('payments') }}
            </span>
          </div>
          <div class="text-caption font-weight-bold">
            {{ $t('outstanding_balance') }}: {{ main.formatDisplayNumber(totalBalance) }} {{ main.currency }}
          </div>
        </div>
      </v-card-text>

      <v-divider/>
      <v-card-actions class="pa-4 d-flex align-center justify-space-between">
        <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="printOptionsDialog = false">{{ $t('cancel') }}</v-btn>
        <v-btn
          v-print="printCfg"
          color="#E65100"
          variant="flat"
          rounded="lg"
          size="default"
          prepend-icon="mdi-printer"
          class="font-weight-bold px-6"
        >
          {{ $t('print_now') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>

  <!-- Hidden Print Area -->
  <div style="display:none"><div id="ss-print-area">
    <div class="ss-print-document" :class="{ 'ss-print-compact': printOptions.compactMode }">
      <!-- Header with Logo & Company (if includeHeader) -->
      <div v-if="printOptions.includeHeader" class="ss-print-header">
        <div class="ss-print-header-top">
          <div class="ss-print-logo-box"><img :src="logoUrl" alt="Logo" style="height:52px;object-fit:contain" /></div>
          <div class="ss-print-company-info">
            <h2 style="font-size:17px;font-weight:800;color:#1e293b;margin:0 0 2px">{{ companySettings.companyName }}</h2>
            <p style="font-size:10px;color:#64748b;margin:0">{{ companySettings.companyAddress }}</p>
          </div>
          <div class="ss-print-doc-badge">
            <div style="font-size:8px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#E65100">{{ $t('official_document') }}</div>
            <div style="font-size:14px;font-weight:900;color:#E65100">{{ $t('settlement_bulletin') }}</div>
            <div style="font-size:10px;font-weight:700;color:#334155">{{ currentYear }}</div>
          </div>
        </div>
        <div class="ss-print-meta-bar">
          <div><b>{{ $t('year') }}:</b> {{ currentYear }}</div>
          <div><b>{{ $t('date') }}:</b> {{ new Date().toLocaleDateString() }}</div>
          <div v-if="printSupplierLabel"><b>{{ $t('suppliers') }}:</b> {{ printSupplierLabel }}</div>
          <div style="margin-left:auto"><b>REF:</b> STL-SUP-{{ currentYear }}-{{ String(new Date().getMonth()+1).padStart(2,'0') }}</div>
        </div>
      </div>

      <!-- Custom Notes Callout (if entered) -->
      <div v-if="printOptions.notes" class="ss-print-note-callout">
        <div style="font-size:9px;font-weight:700;text-transform:uppercase;color:#E65100;margin-bottom:2px">{{ $t('print_notes') }}</div>
        <div style="font-size:11px;color:#334155;white-space:pre-wrap">{{ printOptions.notes }}</div>
      </div>

      <!-- Summary Stats Strip (if includeKpis) -->
      <div v-if="printOptions.includeKpis" class="ss-print-kpis-grid">
        <div class="ss-print-kpi-box" style="border-top:3px solid #E65100">
          <div class="ss-print-kpi-lbl">{{ $t('carry_forward') }}</div>
          <div class="ss-print-kpi-num" style="color:#E65100">{{ main.formatDisplayNumber(totalCarryForward) }} <span style="font-size:9px">{{ main.currency }}</span></div>
        </div>
        <div class="ss-print-kpi-box" style="border-top:3px solid #BF360C">
          <div class="ss-print-kpi-lbl">{{ $t('supplier_invoices') }}</div>
          <div class="ss-print-kpi-num" style="color:#BF360C">{{ main.formatDisplayNumber(totalInvoices) }} <span style="font-size:9px">{{ main.currency }}</span></div>
        </div>
        <div class="ss-print-kpi-box" style="border-top:3px solid #00695C">
          <div class="ss-print-kpi-lbl">{{ $t('payments') }}</div>
          <div class="ss-print-kpi-num" style="color:#00695C">{{ main.formatDisplayNumber(totalPayments) }} <span style="font-size:9px">{{ main.currency }}</span></div>
        </div>
        <div class="ss-print-kpi-box" :style="totalBalance>0?'border-top:3px solid #C62828':'border-top:3px solid #2E7D32'">
          <div class="ss-print-kpi-lbl">{{ $t('outstanding_balance') }}</div>
          <div class="ss-print-kpi-num" :style="totalBalance>0?'color:#C62828':'color:#2E7D32'">{{ main.formatDisplayNumber(totalBalance) }} <span style="font-size:9px">{{ main.currency }}</span></div>
        </div>
      </div>

      <!-- Month-by-Month Breakdown (if invoices or payments included) -->
      <div v-if="printOptions.includeInvoices || printOptions.includePayments" class="ss-print-months-wrap">
        <div v-for="m in printableMonths" :key="'print-m-'+m.num" class="ss-print-month-block">
          <!-- Month Header -->
          <div class="ss-print-month-hdr">
            <span style="font-weight:800;letter-spacing:.5px">{{ m.label }} {{ currentYear }}</span>
            <div style="font-size:10px;font-weight:600;display:flex;gap:12px">
              <span v-if="printOptions.includeInvoices">{{ $t('supplier_invoices') }}: <b>{{ main.formatDisplayNumber(monthTotals[m.num].invoices) }} {{ main.currency }}</b></span>
              <span v-if="printOptions.includePayments">{{ $t('payments') }}: <b>{{ main.formatDisplayNumber(monthTotals[m.num].payments) }} {{ main.currency }}</b></span>
              <span>{{ $t('outstanding_balance') }}: <b>{{ main.formatDisplayNumber(monthTotals[m.num].balance) }} {{ main.currency }}</b></span>
            </div>
          </div>

          <!-- Tables -->
          <table class="ss-print-side-table">
            <tr>
              <!-- Invoices Side -->
              <td v-if="printOptions.includeInvoices" :style="{ width: printOptions.includePayments ? '50%' : '100%', verticalAlign: 'top', padding: '0', borderRight: printOptions.includePayments ? '1px solid #CBD5E1' : 'none' }">
                <table class="ss-print-subtable">
                  <thead>
                    <tr style="background:#FFF3E0">
                      <th colspan="4" style="color:#BF360C;font-weight:800;font-size:10px;text-align:left;padding:4px 8px">{{ $t('supplier_invoices') }} ({{ invoicesByMonth[m.num].length }})</th>
                    </tr>
                    <tr style="background:#F8FAFC">
                      <th>{{ $t('date') }}</th>
                      <th>{{ $t('suppliers') }}</th>
                      <th style="text-align:right">{{ $t('weight') }}</th>
                      <th style="text-align:right">{{ $t('price') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="inv in invoicesByMonth[m.num]" :key="'p-inv-'+inv.id">
                      <td>{{ fmtDate(inv.date) }}</td>
                      <td style="font-weight:600">{{ inv._supplierNames }}</td>
                      <td style="text-align:right">{{ main.formatDisplayNumber(inv.total_weight) }}</td>
                      <td style="text-align:right;font-weight:700;color:#BF360C">{{ main.formatDisplayNumber(getEffectiveInvoiceAmount(inv)) }}</td>
                    </tr>
                    <tr v-if="!invoicesByMonth[m.num].length">
                      <td colspan="4" style="text-align:center;color:#94a3b8;padding:6px">—</td>
                    </tr>
                    <tr class="ss-print-tot-row" style="background:#FFF3E0">
                      <td colspan="3" style="text-align:right;font-weight:800">{{ $t('total') }}</td>
                      <td style="text-align:right;font-weight:800;color:#BF360C">{{ main.formatDisplayNumber(monthTotals[m.num].invoices) }}</td>
                    </tr>
                  </tbody>
                </table>
              </td>

              <!-- Payments Side -->
              <td v-if="printOptions.includePayments" :style="{ width: printOptions.includeInvoices ? '50%' : '100%' }" style="vertical-align:top;padding:0">
                <table class="ss-print-subtable">
                  <thead>
                    <tr style="background:#E0F2F1">
                      <th colspan="4" style="color:#00695C;font-weight:800;font-size:10px;text-align:left;padding:4px 8px">{{ $t('payments') }} ({{ paymentsByMonth[m.num].length }})</th>
                    </tr>
                    <tr style="background:#F8FAFC">
                      <th>{{ $t('date') }}</th>
                      <th>{{ $t('suppliers') }}</th>
                      <th>{{ $t('payment_type') }}</th>
                      <th style="text-align:right">{{ $t('payment_amount') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="p in paymentsByMonth[m.num]" :key="'p-pay-'+p.id">
                      <td>{{ fmtDate(p.date) }}</td>
                      <td style="font-weight:600">{{ p._supplierName }}</td>
                      <td>{{ paymentTypeLabel(p.payment_type) }}</td>
                      <td style="text-align:right;font-weight:700;color:#00695C">{{ main.formatDisplayNumber(p.amount) }}</td>
                    </tr>
                    <tr v-if="!paymentsByMonth[m.num].length">
                      <td colspan="4" style="text-align:center;color:#94a3b8;padding:6px">—</td>
                    </tr>
                    <tr class="ss-print-tot-row" style="background:#E0F2F1">
                      <td colspan="3" style="text-align:right;font-weight:800">{{ $t('total') }}</td>
                      <td style="text-align:right;font-weight:800;color:#00695C">{{ main.formatDisplayNumber(monthTotals[m.num].payments) }}</td>
                    </tr>
                  </tbody>
                </table>
              </td>
            </tr>
          </table>
        </div>
      </div>

      <!-- Year Summary Matrix Table (if includeYearSummary) -->
      <div v-if="printOptions.includeYearSummary" class="ss-print-section-block">
        <div class="ss-print-block-hdr" style="background:#E65100">
          {{ $t('year_summary') }} — {{ currentYear }}
        </div>
        <table class="ss-print-matrix-table">
          <thead>
            <tr>
              <th style="text-align:left">{{ $t('suppliers') }}</th>
              <th style="text-align:right">{{ $t('carry_forward') }}</th>
              <th style="text-align:right">{{ $t('supplier_invoices') }}</th>
              <th style="text-align:right">{{ $t('payments') }}</th>
              <th style="text-align:right">{{ $t('outstanding_balance') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in filteredYearSummary" :key="'p-ys-'+s.supplier_id">
              <td style="font-weight:700">{{ s.supplier_name }}</td>
              <td style="text-align:right">{{ main.formatDisplayNumber(s.carry_forward) }}</td>
              <td style="text-align:right;color:#BF360C;font-weight:600">{{ main.formatDisplayNumber(s.total_invoices) }}</td>
              <td style="text-align:right;color:#00695C;font-weight:600">{{ main.formatDisplayNumber(s.total_payments) }}</td>
              <td style="text-align:right;font-weight:800" :style="s.balance>0?'color:#C62828':'color:#2E7D32'">
                {{ main.formatDisplayNumber(s.balance) }} {{ main.currency }}
              </td>
            </tr>
            <tr class="ss-print-matrix-tot" style="background:#FFF3E0">
              <td style="font-weight:900">{{ $t('total') }}</td>
              <td style="text-align:right;font-weight:800">{{ main.formatDisplayNumber(totalCarryForward) }}</td>
              <td style="text-align:right;color:#BF360C;font-weight:900">{{ main.formatDisplayNumber(totalInvoices) }}</td>
              <td style="text-align:right;color:#00695C;font-weight:900">{{ main.formatDisplayNumber(totalPayments) }}</td>
              <td style="text-align:right;font-weight:900" :style="totalBalance>0?'color:#C62828':'color:#2E7D32'">
                {{ main.formatDisplayNumber(totalBalance) }} {{ main.currency }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Financial Analytics & Statistics Strip (if includeAnalytics) -->
      <div v-if="printOptions.includeAnalytics" class="ss-print-stats-strip">
        <div class="ss-print-stat-card" style="border-left:3px solid #E65100;background:#FFF8E1">
          <div class="ss-print-stat-title" style="color:#E65100">{{ $t('settlement_stats_invoices') }}</div>
          <div class="ss-print-stat-item"><span>{{ $t('total_invoices_count') }}:</span> <b>{{ printStats.invoiceCount }}</b></div>
          <div class="ss-print-stat-item"><span>{{ $t('total_weight') }}:</span> <b>{{ main.formatDisplayNumber(printStats.totalWeight) }} KG</b></div>
          <div class="ss-print-stat-item"><span>{{ $t('total') }}:</span> <b style="color:#BF360C">{{ main.formatDisplayNumber(totalInvoices) }} {{ main.currency }}</b></div>
        </div>

        <div class="ss-print-stat-card" style="border-left:3px solid #00695C;background:#E0F7FA">
          <div class="ss-print-stat-title" style="color:#00695C">{{ $t('settlement_stats_payments') }}</div>
          <div class="ss-print-stat-item"><span>{{ $t('total_payments_count') }}:</span> <b>{{ printStats.paymentCount }}</b></div>
          <div class="ss-print-stat-item"><span>{{ $t('settlement_payment_methods') }}:</span> <b>{{ printStats.paymentMethodsSummary }}</b></div>
          <div class="ss-print-stat-item"><span>{{ $t('total') }}:</span> <b style="color:#00695C">{{ main.formatDisplayNumber(totalPayments) }} {{ main.currency }}</b></div>
        </div>

        <div class="ss-print-stat-card" :style="totalBalance>0?'border-left:3px solid #C62828;background:#FFEBEE':'border-left:3px solid #2E7D32;background:#E8F5E9'">
          <div class="ss-print-stat-title" :style="totalBalance>0?'color:#C62828':'color:#2E7D32'">{{ $t('settlement_stats_balance') }}</div>
          <div class="ss-print-stat-item"><span>{{ $t('carry_forward') }}:</span> <b>{{ main.formatDisplayNumber(totalCarryForward) }} {{ main.currency }}</b></div>
          <div class="ss-print-stat-item"><span>{{ $t('net_movement') }}:</span> <b>{{ main.formatDisplayNumber(totalInvoices - totalPayments) }} {{ main.currency }}</b></div>
          <div class="ss-print-stat-item"><span>{{ $t('outstanding_balance') }}:</span> <b :style="totalBalance>0?'color:#C62828':'color:#2E7D32'">{{ main.formatDisplayNumber(totalBalance) }} {{ main.currency }}</b></div>
        </div>
      </div>

      <!-- Signatures & Authorization (if includeSignatures) -->
      <div v-if="printOptions.includeSignatures" class="ss-print-signatures-block">
        <div class="ss-print-sign-box">
          <div class="ss-print-sign-line"></div>
          <div class="ss-print-sign-label">{{ $t('la_direction') }}</div>
        </div>
        <div class="ss-print-sign-box">
          <div class="ss-print-sign-line"></div>
          <div class="ss-print-sign-label">{{ $t('company_signature') }}</div>
        </div>
      </div>

      <!-- Footer -->
      <div class="ss-print-footer">
        <div>Jupiter Financial Suite • {{ $t('printed_on') }}: {{ new Date().toLocaleString() }}</div>
        <div>{{ companySettings.companyName }}</div>
      </div>
    </div>
  </div></div>

<AuditLogDialog v-model="auditLogDialogOpen" auditable-type="SupplierPayment" :auditable-id="auditLogRecordId" module-color="#E65100" />
</template>

<script>
import script from './script.js';
import print from 'vue3-print-nb';
import { useAuth } from '@/stores/Auth';
import AuditLogDialog from '@/components/shared/AuditLogDialog.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
export default {
  ...script,
  components: { ...script.components, AuditLogDialog, SegmentedPillToggle },
  directives: { print },
  computed: { ...script.computed, auth() { return useAuth(); } },
  data(){ return { ...script.data.call(this), printCfg: { id: 'ss-print-area', popTitle: 'Supplier Settlement' }, auditLogDialogOpen: false, auditLogRecordId: 0 }; },
  methods: { ...script.methods, openAuditLog(id) { this.auditLogRecordId = id; this.auditLogDialogOpen = true; } },
};
</script>

<style scoped>
.ss-card {
  border-radius: 20px !important;
  font-family: 'Inter', sans-serif;
  overflow: visible;
}
.ss-hero {
  background: linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%);
  border-radius: inherit;
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
  min-height: 104px;
}
.ss-hero-inner {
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
.ss-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255,255,255,.18);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255,255,255,.2);
  box-shadow: 0 4px 12px rgba(0,0,0,.08);
}
.ss-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: .2px;
  color: #fff;
  line-height: 1.25;
}
.ss-hero-subtitle {
  font-size: 12.5px;
  color: rgba(255,255,255,.85);
  font-weight: 400;
  margin-top: 2px;
}
.ss-hero-actions {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  align-items: center;
}
.ss-year-pill {
  display: inline-flex;
  align-items: center;
  background: rgba(255,255,255,.2);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255,255,255,.25);
  border-radius: 9999px;
  padding: 2px 6px;
  box-shadow: 0 2px 8px rgba(0,0,0,.08);
}
.ss-year-btn {
  color: #fff !important;
}
.ss-year-text {
  font-size: 15px;
  font-weight: 800;
  color: #fff;
  padding: 0 10px;
  min-width: 50px;
  text-align: center;
  letter-spacing: .5px;
}

/* KPI Cards */
.ss-kpi-card {
  border-radius: 16px !important;
  border: 1.5px solid rgba(var(--v-border-color), .12);
  padding: 16px 18px;
  transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
  background: rgb(var(--v-theme-surface));
  position: relative;
  overflow: hidden;
}
.ss-kpi-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 20px rgba(0,0,0,.06);
  border-color: rgba(var(--v-border-color), .24);
}
.ss-kpi-carry { border-top: 3.5px solid #FB8C00 !important; }
.ss-kpi-invoices { border-top: 3.5px solid #E65100 !important; }
.ss-kpi-payments { border-top: 3.5px solid #00897B !important; }
.ss-kpi-bal-pos { border-top: 3.5px solid #E53935 !important; }
.ss-kpi-bal-neg { border-top: 3.5px solid #43A047 !important; }

.ss-kpi-top {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;
}
.ss-kpi-icon-wrap {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.ss-kpi-icon-amber { background: rgba(251,140,0,.14); color: #F57C00; }
.ss-kpi-icon-orange { background: rgba(230,81,0,.14); color: #E65100; }
.ss-kpi-icon-teal { background: rgba(0,137,123,.14); color: #00897B; }
.ss-kpi-icon-red { background: rgba(229,57,53,.14); color: #E53935; }
.ss-kpi-icon-green { background: rgba(67,160,71,.14); color: #43A047; }

.ss-kpi-label {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .5px;
  color: rgba(var(--v-theme-on-surface), .65);
}
.ss-kpi-value {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: -.3px;
  font-feature-settings: "tnum";
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
  font-variant-numeric: tabular-nums;
  line-height: 1.2;
}
.ss-kpi-cur {
  font-size: 12px;
  font-weight: 600;
  opacity: .7;
}

/* Navigation Tabs Toolbar */
.ss-nav-toolbar {
  display: flex;
  align-items: center;
  padding: 2px 0;
}

/* Month rows */
.ss-month-row {
  border: 1.5px solid rgba(var(--v-border-color), .12);
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  margin-bottom: 12px;
  transition: border-color .2s ease, box-shadow .2s ease, background-color .2s ease;
  overflow: hidden;
}
.ss-month-row:hover:not(.ss-month-disabled) {
  border-color: rgba(230,81,0, .35);
  box-shadow: 0 4px 16px rgba(0,0,0,.04);
}
.ss-month-active {
  border-color: rgba(230,81,0, .4) !important;
}
.ss-month-disabled {
  opacity: .42;
  pointer-events: none;
}
.ss-month-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 14px;
  gap: 12px;
  flex-wrap: wrap;
  background: rgba(var(--v-theme-on-surface), .02);
}
.ss-month-name {
  font-size: 14px;
  letter-spacing: .2px;
}
.month-metrics-cluster {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-left: auto;
}

/* Executive Metric Pills */
.ss-metric-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 5px 12px 5px 8px;
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.14);
  background: rgba(var(--v-theme-surface), 0.95);
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  user-select: none;
}
.ss-metric-pill:hover {
  transform: translateY(-1px);
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.07);
}
.ss-pill-icon-wrap {
  width: 26px;
  height: 26px;
  border-radius: 8px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: transform 0.2s ease;
}
.ss-metric-pill:hover .ss-pill-icon-wrap {
  transform: scale(1.08);
}
.ss-pill-body {
  display: flex;
  flex-direction: column;
  justify-content: center;
  line-height: 1.15;
}
.ss-pill-label {
  font-size: 9.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: rgba(var(--v-theme-on-surface), 0.65);
}
.ss-pill-value {
  font-size: 13.5px;
  font-weight: 800;
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  letter-spacing: -0.2px;
  display: inline-flex;
  align-items: baseline;
  gap: 3px;
  line-height: 1.2;
}
.ss-pill-curr {
  font-size: 10px;
  font-weight: 700;
  opacity: 0.75;
}

/* Supplier Invoices Theme */
.ss-metric-pill--invoices {
  background: linear-gradient(135deg, rgba(230, 81, 0, 0.05) 0%, rgba(245, 124, 0, 0.09) 100%);
  border-color: rgba(230, 81, 0, 0.25);
  color: #bf360c;
}
.ss-icon--orange {
  background: rgba(230, 81, 0, 0.12);
  color: #E65100;
}

/* Payments Theme */
.ss-metric-pill--payments {
  background: linear-gradient(135deg, rgba(0, 137, 123, 0.05) 0%, rgba(38, 166, 154, 0.09) 100%);
  border-color: rgba(0, 137, 123, 0.25);
  color: #004d40;
}
.ss-icon--teal {
  background: rgba(0, 137, 123, 0.12);
  color: #00897B;
}

/* Balance Theme */
.ss-pill-bal--due {
  background: linear-gradient(135deg, rgba(211, 47, 47, 0.05) 0%, rgba(229, 57, 53, 0.1) 100%);
  border-color: rgba(211, 47, 47, 0.28);
  color: #c62828;
}
.ss-icon--red {
  background: rgba(211, 47, 47, 0.12);
  color: #d32f2f;
}

.ss-pill-bal--settled {
  background: linear-gradient(135deg, rgba(46, 125, 50, 0.05) 0%, rgba(67, 160, 71, 0.1) 100%);
  border-color: rgba(46, 125, 50, 0.25);
  color: #1b5e20;
}
.ss-icon--green {
  background: rgba(46, 125, 50, 0.12);
  color: #2e7d32;
}

/* Carry Forward Theme */
.ss-metric-pill--carry {
  background: linear-gradient(135deg, rgba(69, 90, 100, 0.05) 0%, rgba(96, 125, 139, 0.09) 100%);
  border-color: rgba(69, 90, 100, 0.25);
  color: #263238;
}
.ss-icon--slate {
  background: rgba(69, 90, 100, 0.12);
  color: #455A64;
}

.ss-excel-btn {
  margin-left: 2px;
}
.ss-chevron {
  transition: transform .25s ease;
  color: rgba(var(--v-theme-on-surface), .6);
}
.ss-chevron-expanded {
  transform: rotate(180deg);
  color: #E65100;
}

/* Sub tables in expanded month */
.ss-expanded-area {
  border-top: 1px solid rgba(var(--v-border-color), .08);
  background: rgba(var(--v-theme-on-surface), .015);
}
.ss-sub-card {
  border: 1px solid rgba(var(--v-border-color), .1);
  border-radius: 12px;
  overflow: hidden;
  background: rgb(var(--v-theme-surface));
  box-shadow: 0 2px 8px rgba(0,0,0,.02);
}
.ss-sub-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  min-height: 44px;
  padding: 8px 14px;
  border-bottom: 1px solid rgba(var(--v-border-color), .08);
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .4px;
}
.ss-sub-header-actions {
  margin-left: auto;
}
.ss-sub-add-pay-btn {
  min-height: 24px !important;
  padding: 0 10px !important;
  letter-spacing: .2px !important;
  box-shadow: 0 2px 6px rgba(230, 81, 0, .25);
  transition: transform .15s ease, box-shadow .15s ease;
}
.ss-sub-add-pay-btn:hover:not(:disabled) {
  transform: translateY(-1px);
  box-shadow: 0 4px 10px rgba(230, 81, 0, .35);
}
.ss-sub-add-pay-btn:disabled,
.ss-sub-add-pay-btn.v-btn--disabled {
  box-shadow: none !important;
}
.ss-sub-header-inv {
  background: rgba(230,81,0, .05);
  color: #BF360C;
}
.ss-sub-header-pay {
  background: rgba(0,137,123, .05);
  color: #00695C;
}
:global(.v-theme--dark) .ss-metric-pill--invoices {
  background: linear-gradient(135deg, rgba(230, 81, 0, 0.14) 0%, rgba(255, 167, 38, 0.1) 100%);
  border-color: rgba(255, 167, 38, 0.35);
  color: #FFB74D;
}
:global(.v-theme--dark) .ss-metric-pill--payments {
  background: linear-gradient(135deg, rgba(0, 137, 123, 0.14) 0%, rgba(77, 182, 172, 0.1) 100%);
  border-color: rgba(77, 182, 172, 0.35);
  color: #80CBC4;
}
:global(.v-theme--dark) .ss-pill-bal--due {
  background: linear-gradient(135deg, rgba(229, 57, 53, 0.16) 0%, rgba(239, 83, 80, 0.1) 100%);
  border-color: rgba(239, 154, 154, 0.35);
  color: #EF9A9A;
}
:global(.v-theme--dark) .ss-pill-bal--settled {
  background: linear-gradient(135deg, rgba(67, 160, 71, 0.16) 0%, rgba(129, 199, 132, 0.1) 100%);
  border-color: rgba(165, 214, 167, 0.35);
  color: #A5D6A7;
}
:global(.v-theme--dark) .ss-metric-pill--carry {
  background: linear-gradient(135deg, rgba(144, 164, 174, 0.14) 0%, rgba(176, 190, 197, 0.1) 100%);
  border-color: rgba(176, 190, 197, 0.32);
  color: #E2E8F0;
}
:global(.v-theme--dark) .ss-icon--slate {
  background: rgba(148, 163, 184, 0.16);
  color: #CBD5E1;
}
:global(.v-theme--dark) .ss-sub-header-inv {
  background: rgba(230, 81, 0, 0.14);
  color: #FFB74D;
}
:global(.v-theme--dark) .ss-sub-header-pay {
  background: rgba(0, 137, 123, 0.14);
  color: #80CBC4;
}
:global(.v-theme--dark) .text-deep-orange,
:global(.v-theme--dark) .text-deep-orange-darken-3,
:global(.v-theme--dark) .text-amber-darken-3 {
  color: #FFB74D !important;
}
:global(.v-theme--dark) .text-teal-darken-2 {
  color: #4DB6AC !important;
}
.ss-selected-badge {
  background: rgba(var(--v-theme-surface), 0.95);
  border: 1px solid rgba(var(--v-border-color), 0.18);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.04);
}
.ss-selected-badge-inv {
  background: rgba(230, 81, 0, 0.08);
  border-color: rgba(230, 81, 0, 0.3);
}
.ss-selected-badge-pay {
  background: rgba(0, 137, 123, 0.08);
  border-color: rgba(0, 137, 123, 0.3);
}
.ss-row-selected {
  background: rgba(230, 81, 0, 0.09) !important;
}
.fnm-currency-num,
.tabular-nums {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
}
.ss-sub-table-wrap {
  overflow-x: auto;
  max-height: 380px;
}

/* Base Tables */
.ss-table-wrap {
  overflow: auto;
  max-height: calc(100vh - 380px);
  border-radius: 14px;
  border: 1.5px solid rgba(var(--v-border-color), .12);
  background: rgb(var(--v-theme-surface));
}
.ss-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 12px;
}
.ss-th {
  padding: 9px 12px;
  border-bottom: 1.5px solid rgba(var(--v-border-color), .12);
  background: rgba(var(--v-theme-on-surface), .03);
  font-size: 10.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .4px;
  color: rgba(var(--v-theme-on-surface), .7);
  white-space: nowrap;
}
.ss-td {
  padding: 8px 12px;
  border-bottom: 1px solid rgba(var(--v-border-color), .06);
  white-space: nowrap;
  font-size: 12px;
  vertical-align: middle;
}
.ss-row {
  transition: background-color .15s ease;
}
.ss-row:hover {
  background: rgba(230,81,0, .04);
}
.ss-foot td {
  padding: 10px 12px;
  border-top: 2px solid rgba(230,81,0, .25);
  background: rgba(var(--v-theme-on-surface), .02);
  font-size: 12.5px;
}

.ss-section-title {
  font-size: 13.5px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .5px;
  color: rgba(var(--v-theme-on-surface), .8);
  display: flex;
  align-items: center;
}
.ss-panel-card {
  border: 1.5px solid rgba(230,81,0, .14);
  border-radius: 16px;
  padding: 20px;
  background: rgb(var(--v-theme-surface));
  box-shadow: 0 4px 16px rgba(0,0,0,.03);
}

/* AddCharge Modal Styling */
.ss-modal-icon-wrap {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(230,81,0,.12);
  display: flex;
  align-items: center;
  justify-content: center;
}
.ss-datepicker-box {
  background: rgba(var(--v-theme-on-surface), .02);
  border: 1px solid rgba(var(--v-border-color), .1);
  border-radius: 12px;
  padding: 12px;
}
.font-monospace {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace, sans-serif !important;
}
.tabular-nums {
  font-feature-settings: "tnum";
  font-variant-numeric: tabular-nums;
}

/* Analytics Styles */
.ss-analytics-container {
  animation: fadeIn 0.3s ease;
}
.ss-analytics-toolbar {
  padding: 4px 0;
}
.ss-kpi-card {
  border: 1.5px solid rgba(var(--v-border-color), .12);
  background: rgb(var(--v-theme-surface));
  transition: transform .2s ease, box-shadow .2s ease;
}
.ss-kpi-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 20px rgba(0,0,0,.06);
}
.ss-analytics-kpi-val {
  font-size: 22px;
  font-weight: 800;
  letter-spacing: -.5px;
  line-height: 1.2;
  font-variant-numeric: tabular-nums;
}
.ss-ledger-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}
.ss-ledger-table th {
  padding: 10px 12px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  color: rgba(var(--v-theme-on-surface), .6);
  border-bottom: 2px solid rgba(var(--v-border-color), .15);
  background: rgba(var(--v-theme-surface-variant), .3);
}
.ss-ledger-table td {
  padding: 10px 12px;
  border-bottom: 1px solid rgba(var(--v-border-color), .08);
  font-variant-numeric: tabular-nums;
}
.ss-ledger-table tr:hover td {
  background: rgba(var(--v-theme-on-surface), .02);
}

@keyframes fadeIn {
  from { opacity: 0; transform: translateY(4px); }
  to { opacity: 1; transform: translateY(0); }
}
.ss-month-mode-toggle {
  height: auto !important;
  flex-wrap: wrap;
  gap: 6px;
  border: none !important;
  overflow: visible !important;
}
.ss-month-mode-toggle :deep(.v-btn) {
  flex: 1 1 auto;
  min-width: fit-content;
  height: auto !important;
  min-height: 34px;
  padding: 6px 10px !important;
  white-space: normal;
  line-height: 1.25;
  text-transform: none;
  letter-spacing: 0;
  border-radius: 8px !important;
  border: 1px solid rgba(var(--v-border-color), 0.22) !important;
}
</style>

<style>
/* Print area styles (unscoped) */
#ss-print-area {
  background: #ffffff;
  color: #1e293b;
}
.ss-print-document {
  padding: 24px 30px;
  max-width: 1060px;
  margin: 0 auto;
  font-family: 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, sans-serif;
  font-size: 11px;
  color: #1e293b;
  background: #ffffff;
}
.ss-print-compact {
  padding: 14px 20px;
  font-size: 10px;
}
.ss-print-header {
  margin-bottom: 14px;
}
.ss-print-header-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 10px;
}
.ss-print-company-info {
  flex-grow: 1;
}
.ss-print-doc-badge {
  text-align: right;
  border-left: 3px solid #E65100;
  padding-left: 12px;
}
.ss-print-meta-bar {
  display: flex;
  align-items: center;
  gap: 16px;
  background: #F8FAFC;
  border: 1px solid #E2E8F0;
  padding: 6px 12px;
  border-radius: 6px;
  font-size: 10px;
  color: #475569;
}
.ss-print-note-callout {
  border-left: 4px solid #E65100;
  background: #FFF8E1;
  padding: 8px 12px;
  border-radius: 4px;
  margin-bottom: 14px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.ss-print-kpis-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 12px;
  margin-bottom: 16px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.ss-print-kpi-box {
  background: #F8FAFC;
  border: 1px solid #E2E8F0;
  border-radius: 6px;
  padding: 8px 12px;
}
.ss-print-kpi-lbl {
  font-size: 9px;
  font-weight: 700;
  text-transform: uppercase;
  color: #64748b;
  letter-spacing: .5px;
}
.ss-print-kpi-num {
  font-size: 15px;
  font-weight: 900;
  margin-top: 2px;
  font-variant-numeric: tabular-nums;
}
.ss-print-months-wrap {
  margin-bottom: 16px;
}
.ss-print-month-block {
  border: 1px solid #E2E8F0;
  border-radius: 8px;
  overflow: hidden;
  margin-bottom: 16px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.ss-print-month-hdr {
  background: linear-gradient(90deg, #E65100, #F57C00);
  color: #ffffff;
  padding: 6px 12px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 11px;
}
.ss-print-side-table {
  width: 100%;
  border-collapse: collapse;
}
.ss-print-subtable {
  width: 100%;
  border-collapse: collapse;
  font-size: 10px;
}
.ss-print-subtable th {
  padding: 5px 8px;
  font-size: 9px;
  font-weight: 700;
  border-bottom: 1px solid #E2E8F0;
  text-align: left;
}
.ss-print-subtable td {
  padding: 4px 8px;
  border-bottom: 1px solid #F1F5F9;
  font-variant-numeric: tabular-nums;
}
.ss-print-tot-row td {
  font-size: 10px;
  padding: 5px 8px;
  border-top: 1px solid #CBD5E1;
}
.ss-print-section-block {
  border: 1px solid #CBD5E1;
  border-radius: 8px;
  overflow: hidden;
  margin-top: 16px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.ss-print-block-hdr {
  color: #ffffff;
  padding: 6px 12px;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: .5px;
  text-transform: uppercase;
}
.ss-print-matrix-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 10px;
}
.ss-print-matrix-table th {
  background: #F8FAFC;
  padding: 6px 10px;
  font-weight: 700;
  font-size: 9px;
  border-bottom: 1px solid #E2E8F0;
  color: #475569;
}
.ss-print-matrix-table td {
  padding: 5px 10px;
  border-bottom: 1px solid #F1F5F9;
  font-variant-numeric: tabular-nums;
}
.ss-print-matrix-tot td {
  padding: 6px 10px;
  border-top: 2px solid #CBD5E1;
}
.ss-print-stats-strip {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 12px;
  margin-top: 16px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.ss-print-stat-card {
  padding: 10px 12px;
  border-radius: 6px;
  border: 1px solid #E2E8F0;
}
.ss-print-stat-title {
  font-size: 9px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .5px;
  margin-bottom: 6px;
}
.ss-print-stat-item {
  font-size: 10px;
  color: #475569;
  margin-bottom: 2px;
  display: flex;
  justify-content: space-between;
}
.ss-print-signatures-block {
  display: flex;
  justify-content: space-between;
  gap: 60px;
  margin-top: 36px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.ss-print-sign-box {
  flex: 1;
  text-align: center;
}
.ss-print-sign-line {
  border-bottom: 1.5px solid #334155;
  height: 36px;
  margin-bottom: 6px;
}
.ss-print-sign-label {
  font-size: 10px;
  font-weight: 700;
  color: #475569;
  text-transform: uppercase;
}
.ss-print-footer {
  margin-top: 20px;
  padding-top: 8px;
  border-top: 1px dashed #CBD5E1;
  font-size: 9px;
  color: #94a3b8;
  display: flex;
  justify-content: space-between;
  page-break-inside: avoid;
  break-inside: avoid;
}

@media print {
  body {
    background: #ffffff !important;
  }
  #ss-print-area {
    display: block !important;
  }
  @page {
    margin: 10mm 12mm;
    size: auto;
  }
}
</style>
