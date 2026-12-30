<template>
  <div>
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!--  1. APP ACCESS DUE INVOICES ALERT BANNER SNACKBAR                       -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <v-snackbar
      v-model="bannerVisible"
      :timeout="-1"
      location="top center"
      elevation="16"
      rounded="xl"
      class="di-app-access-snackbar"
      :class="{ 'di-banner-stacked': recordIssues.bannerSnackbar.show }"
      color="surface"
    >
      <div class="d-flex align-center pa-1 flex-wrap flex-sm-nowrap ga-2">
        <!-- Pulsing alert avatar -->
        <div class="di-alert-pulse-wrapper mr-1">
          <v-avatar color="#E65100" size="38" class="elevation-2">
            <v-icon color="white" size="22" class="di-bell-shake">mdi-calendar-alert</v-icon>
          </v-avatar>
        </div>

        <!-- Text details & breakdown -->
        <div class="flex-grow-1 pr-2 min-w-0">
          <div class="d-flex align-center flex-wrap ga-2">
            <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
              {{ dueInvoices.bannerSnackbar.title || $t('due_invoices_alert_title') }}
            </span>
            <v-chip size="x-small" color="#E65100" variant="flat" class="font-weight-bold text-white">
              {{ dueInvoices.summary.total_count }} {{ $t('must_be_settled') }}
            </v-chip>
          </div>

          <div class="text-caption text-medium-emphasis mt-0.5">
            {{ dueInvoices.bannerSnackbar.message || $t('due_invoices_alert_desc', { count: dueInvoices.summary.total_count }) }}
          </div>

          <!-- Module mini badges with remaining amounts -->
          <div class="d-flex align-center flex-wrap ga-1.5 mt-1.5">
            <v-chip
              v-if="dueInvoices.summary.supplier_count > 0"
              size="x-small"
              variant="tonal"
              style="color: #E65100; background: rgba(230, 81, 0, 0.12); font-weight: 700;"
              class="cursor-pointer"
              @click="openDialog('supplier')"
            >
              <v-icon start size="12">mdi-file-document-outline</v-icon>
              {{ dueInvoices.summary.supplier_count }} {{ $t('supplier_invoices') }}
              <span class="ml-1">({{ main.formatDisplayNumber(dueInvoices.summary.supplier_total_remaining) }} {{ main.currency }})</span>
            </v-chip>
            <v-chip
              v-if="dueInvoices.summary.client_count > 0"
              size="x-small"
              variant="tonal"
              style="color: #00838F; background: rgba(0, 131, 143, 0.12); font-weight: 700;"
              class="cursor-pointer"
              @click="openDialog('client')"
            >
              <v-icon start size="12">mdi-receipt-text-outline</v-icon>
              {{ dueInvoices.summary.client_count }} {{ $t('client_invoices') }}
              <span class="ml-1">({{ main.formatDisplayNumber(dueInvoices.summary.client_total_remaining) }} {{ main.currency }})</span>
            </v-chip>
          </div>
        </div>

        <!-- Actions -->
        <div class="d-flex align-center ga-1 pl-1 flex-shrink-0">
          <v-btn
            color="#E65100"
            variant="flat"
            size="small"
            rounded="lg"
            class="text-none font-weight-bold px-3 elevation-1 text-white"
            prepend-icon="mdi-calendar-check-outline"
            @click="openDialog('all')"
          >
            {{ $t('view_due_invoices') }}
          </v-btn>
          <v-btn
            icon="mdi-close"
            variant="text"
            size="x-small"
            color="medium-emphasis"
            :title="$t('dismiss')"
            @click="dismissBanner"
          ></v-btn>
        </div>
      </div>
    </v-snackbar>

    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!--  2. ACTIONABLE DUE INVOICES SETTLEMENT MODAL DIALOG                     -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <v-dialog
      v-model="dueInvoices.dialogOpen"
      max-width="1080"
      scrollable
      transition="dialog-bottom-transition"
    >
      <v-card class="rounded-xl overflow-hidden elevation-24">
        <!-- Dialog Header -->
        <div class="di-dialog-header px-5 py-4 d-flex align-center justify-space-between flex-wrap ga-3 border-b">
          <div class="d-flex align-center ga-3">
            <v-avatar color="#E65100" size="42" class="elevation-2">
              <v-icon color="white" size="23">mdi-calendar-alert</v-icon>
            </v-avatar>
            <div>
              <div class="text-h6 font-weight-bold d-flex align-center ga-2 flex-wrap">
                <span>{{ $t('due_invoices_dialog_title') }}</span>
                <v-chip size="x-small" color="#E65100" variant="flat" class="font-weight-bold text-white">
                  {{ dueInvoices.summary.total_count }}
                </v-chip>
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ $t('due_invoices_dialog_subtitle') }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-wrap">
            <v-btn
              variant="tonal"
              color="#E65100"
              size="small"
              rounded="lg"
              class="text-none font-weight-bold"
              prepend-icon="mdi-bell-check-outline"
              :loading="dueInvoices.checking"
              @click="dueInvoices.triggerManualCheck()"
            >
              {{ $t('check_due_alerts') }}
            </v-btn>
            <v-btn
              icon="mdi-refresh"
              variant="text"
              size="small"
              :loading="dueInvoices.loading"
              @click="dueInvoices.checkOnAppAccess(true)"
            >
              <v-tooltip activator="parent" location="bottom">{{ $t('refresh') }}</v-tooltip>
            </v-btn>
            <v-btn
              icon="mdi-close"
              variant="text"
              size="small"
              @click="dueInvoices.closeDialog()"
            ></v-btn>
          </div>
        </div>

        <!-- KPI Breakdown Strip -->
        <div class="px-5 py-3 border-b di-kpi-strip">
          <v-row dense>
            <v-col v-if="canViewSupplier" cols="12" :sm="canViewClient ? 6 : 12">
              <div class="di-kpi-card di-kpi-supplier pa-3 rounded-xl d-flex align-center justify-space-between ga-2">
                <div class="d-flex align-center ga-2">
                  <v-avatar size="34" style="background: rgba(230, 81, 0, 0.14);">
                    <v-icon size="18" color="#E65100">mdi-truck-delivery-outline</v-icon>
                  </v-avatar>
                  <div>
                    <div class="text-caption font-weight-bold" style="color: #E65100;">
                      {{ $t('supplier_invoices') }} ({{ dueInvoices.summary.supplier_count }})
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ dueInvoices.summary.supplier_overdue_count }} {{ $t('overdue') }} • {{ dueInvoices.summary.supplier_due_today_count }} {{ $t('due_today') }}
                    </div>
                  </div>
                </div>
                <div class="text-right">
                  <div class="text-caption text-medium-emphasis">{{ $t('remaining_amount') }}</div>
                  <div class="text-subtitle-2 font-weight-bold" style="color: #E65100;">
                    {{ main.formatDisplayNumber(dueInvoices.summary.supplier_total_remaining) }} {{ main.currency }}
                  </div>
                </div>
              </div>
            </v-col>

            <v-col v-if="canViewClient" cols="12" :sm="canViewSupplier ? 6 : 12">
              <div class="di-kpi-card di-kpi-client pa-3 rounded-xl d-flex align-center justify-space-between ga-2">
                <div class="d-flex align-center ga-2">
                  <v-avatar size="34" style="background: rgba(0, 131, 143, 0.14);">
                    <v-icon size="18" color="#00838F">mdi-account-cash-outline</v-icon>
                  </v-avatar>
                  <div>
                    <div class="text-caption font-weight-bold" style="color: #00838F;">
                      {{ $t('client_invoices') }} ({{ dueInvoices.summary.client_count }})
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ dueInvoices.summary.client_overdue_count }} {{ $t('overdue') }} • {{ dueInvoices.summary.client_due_today_count }} {{ $t('due_today') }}
                    </div>
                  </div>
                </div>
                <div class="text-right">
                  <div class="text-caption text-medium-emphasis">{{ $t('remaining_amount') }}</div>
                  <div class="text-subtitle-2 font-weight-bold" style="color: #00838F;">
                    {{ main.formatDisplayNumber(dueInvoices.summary.client_total_remaining) }} {{ main.currency }}
                  </div>
                </div>
              </div>
            </v-col>
          </v-row>
        </div>

        <!-- Filter Tabs & AddCharge-style Search -->
        <div class="px-5 py-3 border-b bg-surface d-flex flex-wrap align-center justify-space-between ga-3">
          <div class="d-flex align-center ga-1.5 flex-wrap">
            <v-btn
              size="small"
              rounded="lg"
              :variant="dueInvoices.activeTab === 'all' ? 'flat' : 'tonal'"
              :color="dueInvoices.activeTab === 'all' ? '#E65100' : 'default'"
              :class="['text-none font-weight-bold', dueInvoices.activeTab === 'all' ? 'text-white' : '']"
              @click="dueInvoices.activeTab = 'all'"
            >
              <v-icon start size="15">mdi-format-list-bulleted</v-icon>
              {{ $t('all') }}
              <v-chip size="x-small" class="ml-1.5 font-weight-bold" variant="tonal">
                {{ dueInvoices.allDueInvoices.length }}
              </v-chip>
            </v-btn>

            <v-btn
              v-if="canViewSupplier"
              size="small"
              rounded="lg"
              :variant="dueInvoices.activeTab === 'supplier' ? 'flat' : 'tonal'"
              color="#E65100"
              :class="['text-none font-weight-bold', dueInvoices.activeTab === 'supplier' ? 'text-white' : '']"
              @click="dueInvoices.activeTab = 'supplier'"
            >
              <v-icon start size="15">mdi-file-document-outline</v-icon>
              {{ $t('supplier_invoices') }}
              <v-chip size="x-small" class="ml-1.5 font-weight-bold" variant="tonal">
                {{ dueInvoices.supplierInvoices.length }}
              </v-chip>
            </v-btn>

            <v-btn
              v-if="canViewClient"
              size="small"
              rounded="lg"
              :variant="dueInvoices.activeTab === 'client' ? 'flat' : 'tonal'"
              color="#00838F"
              :class="['text-none font-weight-bold', dueInvoices.activeTab === 'client' ? 'text-white' : '']"
              @click="dueInvoices.activeTab = 'client'"
            >
              <v-icon start size="15">mdi-receipt-text-outline</v-icon>
              {{ $t('client_invoices') }}
              <v-chip size="x-small" class="ml-1.5 font-weight-bold" variant="tonal">
                {{ dueInvoices.clientInvoices.length }}
              </v-chip>
            </v-btn>
          </div>

          <div style="min-width: 260px; max-width: 360px;" class="flex-grow-1">
            <v-text-field
              v-model="searchQuery"
              :placeholder="$t('search_due_invoices_placeholder')"
              variant="outlined"
              density="compact"
              rounded
              clearable
              hide-details="auto"
              prepend-inner-icon="mdi-magnify"
              :color="activeAccentColor"
            ></v-text-field>
          </div>
        </div>

        <!-- Scrollable List Body -->
        <v-card-text class="pa-5 di-dialog-body-scroll" style="max-height: 560px; overflow-y: auto;">
          <!-- Skeleton Loading -->
          <div v-if="dueInvoices.loading" class="d-flex flex-column ga-3">
            <div v-for="i in 3" :key="'di-skel-' + i" class="rounded-xl border bg-surface overflow-hidden">
              <!-- Top colored stripe placeholder matching .di-card-stripe -->
              <div
                class="di-card-stripe skel-bone"
                style="display: block; height: 3px; width: 100%; border-radius: 0;"
                :style="{ background: i % 2 === 1 ? 'rgba(230, 81, 0, 0.35)' : 'rgba(0, 131, 143, 0.35)' }"
              ></div>
              <div class="pa-4">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone skel-pill" style="width: 110px; height: 24px;"></div>
                    <div class="skel-bone" style="width: 150px; height: 18px; border-radius: 4px;"></div>
                  </div>
                  <div class="skel-bone skel-pill" style="width: 95px; height: 22px;"></div>
                </div>
                <div class="d-flex justify-space-between flex-wrap ga-3 mb-3">
                  <div class="skel-bone" style="width: 180px; height: 16px; border-radius: 4px;"></div>
                  <div class="skel-bone" style="width: 220px; height: 16px; border-radius: 4px;"></div>
                  <div class="skel-bone" style="width: 120px; height: 16px; border-radius: 4px;"></div>
                </div>
                <div class="d-flex justify-end ga-2 pt-2 border-t">
                  <div class="skel-bone" style="width: 100px; height: 30px; border-radius: 8px;"></div>
                  <div class="skel-bone" style="width: 120px; height: 30px; border-radius: 8px;"></div>
                </div>
              </div>
            </div>
          </div>

          <!-- Empty State -->
          <div v-else-if="filteredInvoices.length === 0" class="text-center py-12 px-4">
            <v-avatar color="success" size="64" class="mb-3" variant="tonal">
              <v-icon size="36" color="success">mdi-check-decagram-outline</v-icon>
            </v-avatar>
            <div class="text-h6 font-weight-bold">{{ $t('no_due_invoices') }}</div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('no_due_invoices_desc') }}
            </div>
          </div>

          <!-- Due Invoices Cards -->
          <div v-else class="d-flex flex-column ga-3">
            <v-card
              v-for="inv in filteredInvoices"
              :key="inv.kind + '-' + inv.id"
              class="rounded-xl border di-invoice-card overflow-hidden"
              elevation="1"
            >
              <!-- Module Color Stripe -->
              <div
                class="di-card-stripe"
                :style="{ background: inv.kind === 'supplier' ? '#E65100' : '#00838F' }"
              ></div>

              <div class="pa-4">
                <!-- Top Row: Type, Invoice N°, Partner, RIB Pill, Overdue Status -->
                <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-3">
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-chip
                      size="small"
                      variant="flat"
                      class="font-weight-bold"
                      :style="inv.kind === 'supplier'
                        ? { background: 'rgba(230, 81, 0, 0.12)', color: '#E65100', border: '1px solid rgba(230, 81, 0, 0.25)' }
                        : { background: 'rgba(0, 131, 143, 0.12)', color: '#00838F', border: '1px solid rgba(0, 131, 143, 0.25)' }"
                    >
                      <v-icon start size="14">
                        {{ inv.kind === 'supplier' ? 'mdi-file-document-outline' : 'mdi-receipt-text-outline' }}
                      </v-icon>
                      {{ inv.kind === 'supplier' ? $t('supplier_invoice') : $t('client_invoice') }}
                    </v-chip>

                    <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                      {{ inv.trackingNumbers }}
                    </span>

                    <v-chip size="x-small" variant="tonal" color="primary" class="font-weight-bold">
                      <v-icon start size="12">
                        {{ inv.kind === 'supplier' ? 'mdi-truck-delivery-outline' : 'mdi-account-tie' }}
                      </v-icon>
                      {{ inv.partnerName }}
                    </v-chip>

                    <!-- RIB Pill or Missing Warning -->
                    <v-chip
                      v-if="inv.rib"
                      size="x-small"
                      variant="tonal"
                      color="teal"
                      class="font-weight-bold cursor-pointer di-rib-pill"
                      @click="copyRib(inv.rib)"
                    >
                      <v-icon start size="12">mdi-bank-outline</v-icon>
                      <span>RIB: {{ inv.rib }}</span>
                      <v-icon end size="11">mdi-content-copy</v-icon>
                      <v-tooltip activator="parent" location="top">
                        <div>{{ inv.bankName || $t('bank_rib') }}</div>
                        <div class="text-caption">{{ $t('click_to_copy_rib') }}</div>
                      </v-tooltip>
                    </v-chip>
                    <v-chip
                      v-else
                      size="x-small"
                      variant="tonal"
                      color="warning"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">mdi-bank-off-outline</v-icon>
                      {{ $t('rib_missing') }}
                    </v-chip>
                  </div>

                  <!-- Status Badges: Overdue / Due Today + Payment Orders count -->
                  <div class="d-flex align-center ga-1.5 flex-wrap">
                    <v-chip
                      v-if="inv.paymentOrdersCount > 0 && inv.kind === 'supplier'"
                      size="x-small"
                      color="#E65100"
                      variant="outlined"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">mdi-bank-transfer-out</v-icon>
                      {{ inv.paymentOrdersCount }} {{ $t('payment_orders_short') }}
                    </v-chip>

                    <v-chip
                      v-if="inv.daysOverdue > 0"
                      size="small"
                      color="error"
                      variant="flat"
                      class="font-weight-bold"
                    >
                      <v-icon start size="14">mdi-alert-circle</v-icon>
                      {{ $t('overdue_days', { days: inv.daysOverdue }) }}
                    </v-chip>
                    <v-chip
                      v-else
                      size="small"
                      color="warning"
                      variant="flat"
                      class="font-weight-bold"
                    >
                      <v-icon start size="14">mdi-clock-alert-outline</v-icon>
                      {{ $t('due_today') }}
                    </v-chip>
                  </div>
                </div>

                <!-- Middle Row: Dates & Financial Breakdown -->
                <v-row dense class="di-meta-grid rounded-lg pa-2.5 mb-3">
                  <v-col cols="6" sm="4" md="2">
                    <div class="text-caption text-medium-emphasis">{{ $t('issue_date') }}</div>
                    <div class="text-body-2 font-weight-semibold">
                      {{ inv.issueDate ? main.formateDate(inv.issueDate) : '-' }}
                    </div>
                  </v-col>
                  <v-col cols="6" sm="4" md="2">
                    <div class="text-caption text-medium-emphasis">{{ $t('due_date') }}</div>
                    <div class="text-body-2 font-weight-bold" :class="inv.daysOverdue > 0 ? 'text-error' : 'text-warning'">
                      {{ inv.dueDate ? main.formateDate(inv.dueDate) : '-' }}
                    </div>
                  </v-col>
                  <v-col cols="6" sm="4" md="2">
                    <div class="text-caption text-medium-emphasis">{{ $t('payment_delay') }}</div>
                    <div class="text-body-2 font-weight-semibold">
                      {{ inv.paymentDelayDays > 0 ? `${inv.paymentDelayDays}${$t('days_short')}` : $t('immediate') }}
                    </div>
                  </v-col>
                  <v-col cols="6" sm="4" md="2">
                    <div class="text-caption text-medium-emphasis">{{ $t('total_amount') }}</div>
                    <div class="text-body-2 font-weight-semibold">
                      {{ main.formatDisplayNumber(inv.totalAmount) }} {{ main.currency }}
                    </div>
                  </v-col>
                  <v-col cols="6" sm="4" md="2">
                    <div class="text-caption text-medium-emphasis">{{ $t('paid_amount') }}</div>
                    <div class="text-body-2 font-weight-semibold text-success">
                      {{ main.formatDisplayNumber(inv.paidAmount) }} {{ main.currency }}
                    </div>
                  </v-col>
                  <v-col cols="6" sm="4" md="2">
                    <div class="text-caption text-medium-emphasis">{{ $t('remaining_amount') }}</div>
                    <div
                      class="text-subtitle-2 font-weight-bold"
                      :style="{ color: inv.kind === 'supplier' ? '#E65100' : '#00838F' }"
                    >
                      {{ main.formatDisplayNumber(inv.remainingAmount) }} {{ main.currency }}
                    </div>
                  </v-col>
                </v-row>

                <!-- Action Buttons Row -->
                <div class="d-flex align-center justify-end flex-wrap ga-2 pt-2 border-t">
                  <v-btn
                    variant="tonal"
                    size="small"
                    rounded="lg"
                    :color="inv.kind === 'supplier' ? '#E65100' : '#00838F'"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-eye-outline"
                    @click="viewInvoice(inv)"
                  >
                    {{ $t('view_invoice') }}
                  </v-btn>

                  <v-btn
                    v-if="inv.kind === 'supplier' && canCreatePaymentOrder"
                    variant="tonal"
                    size="small"
                    rounded="lg"
                    color="#F57C00"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-bank-transfer-out"
                    @click="createPaymentOrder(inv)"
                  >
                    {{ $t('create_payment_order') }}
                  </v-btn>

                  <v-btn
                    v-if="canSettle(inv)"
                    variant="flat"
                    size="small"
                    rounded="lg"
                    :color="inv.kind === 'supplier' ? '#E65100' : '#00838F'"
                    class="text-none font-weight-bold text-white elevation-1"
                    prepend-icon="mdi-cash-register"
                    @click="settleInvoice(inv)"
                  >
                    {{ $t('settle') }}
                  </v-btn>
                </div>
              </div>
            </v-card>
          </div>
        </v-card-text>

        <!-- Dialog Footer -->
        <div class="px-5 py-3 border-t di-kpi-strip d-flex align-center justify-space-between flex-wrap ga-2">
          <div class="text-caption text-medium-emphasis">
            {{ $t('due_invoices_count_pill', { count: filteredInvoices.length }) }}
          </div>
          <v-btn
            variant="tonal"
            rounded="lg"
            size="small"
            class="text-none font-weight-bold"
            @click="dueInvoices.closeDialog()"
          >
            {{ $t('close') }}
          </v-btn>
        </div>
      </v-card>
    </v-dialog>

    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <!--  3. SUMMARY SNACKBAR WITH COUNTDOWN PROGRESS (Rule 5)                   -->
    <!-- ═══════════════════════════════════════════════════════════════════════ -->
    <v-snackbar
      v-model="dueInvoices.summarySnackbar.show"
      :timeout="-1"
      location="top right"
      elevation="16"
      rounded="xl"
      class="di-summary-snackbar"
      :class="{ 'di-summary-stacked': recordIssues.summarySnackbar.show }"
      color="surface"
      min-width="340"
      max-width="440"
    >
      <div class="pa-2">
        <div class="d-flex align-start ga-3 mb-2">
          <v-avatar
            :color="dueInvoices.summarySnackbar.color || '#E65100'"
            size="34"
            class="elevation-1 mt-0.5"
          >
            <v-icon color="white" size="20">{{ dueInvoices.summarySnackbar.icon || 'mdi-calendar-alert' }}</v-icon>
          </v-avatar>

          <div class="flex-grow-1 min-w-0">
            <div class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate">
              {{ dueInvoices.summarySnackbar.title }}
            </div>

            <div class="mt-1 d-flex align-center flex-wrap ga-1">
              <v-chip
                v-if="dueInvoices.summarySnackbar.reference"
                size="x-small"
                :color="dueInvoices.summarySnackbar.color || '#E65100'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="11">mdi-file-document-outline</v-icon>
                {{ dueInvoices.summarySnackbar.reference }}
              </v-chip>

              <v-chip
                v-if="dueInvoices.summarySnackbar.daysOverdue > 0"
                size="x-small"
                color="error"
                variant="flat"
                class="font-weight-bold"
              >
                {{ $t('overdue_days', { days: dueInvoices.summarySnackbar.daysOverdue }) }}
              </v-chip>

              <v-chip
                v-if="dueInvoices.summarySnackbar.statusLabel"
                size="x-small"
                color="primary"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ dueInvoices.summarySnackbar.statusLabel }}
              </v-chip>
            </div>

            <div
              v-if="dueInvoices.summarySnackbar.partnerName || dueInvoices.summarySnackbar.dueDate"
              class="text-caption text-medium-emphasis mt-1 d-flex align-center flex-wrap ga-2"
            >
              <span v-if="dueInvoices.summarySnackbar.partnerName">
                <v-icon size="12" class="mr-0.5">mdi-domain</v-icon>
                <strong>{{ dueInvoices.summarySnackbar.partnerName }}</strong>
              </span>
              <span v-if="dueInvoices.summarySnackbar.dueDate">
                <v-icon size="12" class="mr-0.5">mdi-calendar-clock</v-icon>
                {{ main.formateDate(dueInvoices.summarySnackbar.dueDate) }}
              </span>
            </div>

            <div
              v-if="dueInvoices.summarySnackbar.amount !== null && dueInvoices.summarySnackbar.amount !== undefined"
              class="text-caption font-weight-bold mt-1"
              :style="{ color: dueInvoices.summarySnackbar.color || '#E65100' }"
            >
              {{ $t('amount') }}: {{ main.formatDisplayNumber(dueInvoices.summarySnackbar.amount) }} {{ main.currency }}
            </div>
          </div>

          <v-btn
            icon="mdi-close"
            variant="text"
            size="x-small"
            color="medium-emphasis"
            class="mt-n1 mr-n1"
            @click="dueInvoices.closeSummarySnackbar()"
          ></v-btn>
        </div>

        <div class="d-flex justify-end pt-1">
          <v-btn
            v-if="dueInvoices.summarySnackbar.kind === 'payment_order'"
            variant="text"
            size="x-small"
            color="#E65100"
            class="text-none font-weight-bold"
            prepend-icon="mdi-open-in-new"
            @click="goToPaymentOrders"
          >
            {{ $t('supplier_payment_orders') }}
          </v-btn>
          <v-btn
            v-else
            variant="text"
            size="x-small"
            :color="dueInvoices.summarySnackbar.color || '#E65100'"
            class="text-none font-weight-bold"
            prepend-icon="mdi-open-in-new"
            @click="openDialog(dueInvoices.summarySnackbar.kind === 'client' ? 'client' : 'supplier')"
          >
            {{ $t('view_due_invoices') }}
          </v-btn>
        </div>

        <!-- Animated Progress Linear Countdown Bar (Rule 5 & CLAUDE.md) -->
        <v-progress-linear
          :model-value="dueInvoices.summarySnackbar.progress"
          :color="dueInvoices.summarySnackbar.color || '#E65100'"
          height="3"
          rounded
          class="mt-2"
        ></v-progress-linear>
      </div>
    </v-snackbar>
  </div>
</template>

<script>
import { useDueInvoices } from '@/stores/DueInvoices';
import { useRecordIssues } from '@/stores/RecordIssues';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';

export default {
  name: 'DueInvoicesSnackbar',
  data() {
    return {
      searchQuery: '',
    };
  },
  computed: {
    dueInvoices() {
      return useDueInvoices();
    },
    recordIssues() {
      return useRecordIssues();
    },
    auth() {
      return useAuth();
    },
    main() {
      return useMain();
    },
    bannerVisible: {
      get() {
        return (
          this.auth.is_auth &&
          this.dueInvoices.summary.total_count > 0 &&
          this.dueInvoices.bannerSnackbar.show &&
          !this.dueInvoices.bannerSnackbar.dismissed
        );
      },
      set(val) {
        if (!val) {
          this.dueInvoices.dismissBanner();
        }
      },
    },
    canViewSupplier() {
      return (
        this.auth.hasPermission('supplier_invoices.view') ||
        this.auth.hasPermission('supplier_invoices.settlement')
      );
    },
    canViewClient() {
      return (
        this.auth.hasPermission('client_invoices.view') ||
        this.auth.hasPermission('client_invoices.settlement')
      );
    },
    canCreatePaymentOrder() {
      return (
        this.auth.hasPermission('supplier_invoices.create') ||
        this.auth.hasPermission('supplier_invoices.settlement')
      );
    },
    activeAccentColor() {
      return this.dueInvoices.activeTab === 'client' ? '#00838F' : '#E65100';
    },
    filteredInvoices() {
      let list = [];
      if (this.dueInvoices.activeTab === 'supplier') {
        list = this.dueInvoices.supplierInvoices || [];
      } else if (this.dueInvoices.activeTab === 'client') {
        list = this.dueInvoices.clientInvoices || [];
      } else {
        list = this.dueInvoices.allDueInvoices || [];
      }

      if (this.searchQuery && this.searchQuery.trim()) {
        const q = this.searchQuery.trim().toLowerCase();
        list = list.filter((inv) => {
          return (
            String(inv.trackingNumbers || '').toLowerCase().includes(q) ||
            String(inv.partnerName || '').toLowerCase().includes(q) ||
            String(inv.rib || '').toLowerCase().includes(q) ||
            String(inv.bankName || '').toLowerCase().includes(q) ||
            String(inv.dueDate || '').toLowerCase().includes(q)
          );
        });
      }

      return list;
    },
  },
  methods: {
    openDialog(tab = 'all') {
      this.dueInvoices.openDialog(tab);
    },
    dismissBanner() {
      this.dueInvoices.dismissBanner();
    },
    canSettle(inv) {
      return inv.kind === 'supplier'
        ? this.auth.hasPermission('supplier_invoices.settlement')
        : this.auth.hasPermission('client_invoices.settlement');
    },
    viewInvoice(inv) {
      this.dueInvoices.closeDialog();
      const routeName = inv.kind === 'supplier' ? 'view_supplier_invoice' : 'view_client_invoice';
      this.$router.push({ name: routeName, query: { ids: [inv.id] } }).catch(() => {});
    },
    settleInvoice(inv) {
      this.dueInvoices.closeDialog();
      if (inv.kind === 'supplier') {
        this.$router.push({
          name: 'supplier_settlement',
          query: inv.partnerId ? { supplier_id: inv.partnerId, invoice_id: inv.id } : {},
        }).catch(() => {});
      } else {
        this.$router.push({
          name: 'client_settlement',
          query: inv.partnerId ? { client_id: inv.partnerId, invoice_id: inv.id } : {},
        }).catch(() => {});
      }
    },
    createPaymentOrder(inv) {
      this.dueInvoices.closeDialog();
      this.$router.push({
        name: 'list_supplier_invoice',
        query: { createPaymentOrderFor: inv.id },
      }).catch(() => {});
    },
    goToPaymentOrders() {
      this.dueInvoices.closeSummarySnackbar();
      this.$router.push({
        name: 'supplier_payment_orders',
        query: { tab: 'payment_orders' },
      }).catch(() => {});
    },
    copyRib(rib) {
      if (!rib) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(rib)).then(() => {
          this.main.add_snackbar({
            show: true,
            message: this.$t('copy_success'),
            color: 'success',
          });
        }).catch(() => {
          this.main.add_snackbar({ show: true, message: String(rib), color: 'info' });
        });
      } else {
        this.main.add_snackbar({ show: true, message: String(rib), color: 'info' });
      }
    },
  },
};
</script>

<style scoped>
.di-app-access-snackbar :deep(.v-snackbar__wrapper),
.di-summary-snackbar :deep(.v-snackbar__wrapper) {
  border: 1px solid rgba(128, 128, 128, 0.18) !important;
  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.16) !important;
}

.di-banner-stacked :deep(.v-snackbar__wrapper) {
  margin-top: 96px !important;
}

.di-summary-stacked :deep(.v-snackbar__wrapper) {
  margin-top: 164px !important;
}

.di-alert-pulse-wrapper {
  position: relative;
}

.di-bell-shake {
  animation: diBellShake 3s infinite ease-in-out;
}

@keyframes diBellShake {
  0%, 100% { transform: rotate(0deg); }
  10% { transform: rotate(-12deg); }
  15% { transform: rotate(12deg); }
  20% { transform: rotate(-8deg); }
  25% { transform: rotate(8deg); }
  30% { transform: rotate(0deg); }
}

.di-dialog-header {
  background: linear-gradient(135deg, rgba(230, 81, 0, 0.08) 0%, rgba(0, 131, 143, 0.06) 100%);
}

.di-kpi-strip {
  background: rgba(128, 128, 128, 0.035);
}

.di-kpi-card {
  background: rgba(128, 128, 128, 0.04);
  border: 1px solid rgba(128, 128, 128, 0.14);
}

.di-kpi-supplier {
  border-left: 4px solid #E65100;
}

.di-kpi-client {
  border-left: 4px solid #00838F;
}

.di-invoice-card {
  position: relative;
  transition: transform 0.18s ease, box-shadow 0.18s ease;
}

.di-invoice-card:hover {
  transform: translateY(-1px);
  box-shadow: 0 6px 18px rgba(0, 0, 0, 0.08) !important;
}

.di-card-stripe {
  height: 4px;
  width: 100%;
}

.di-meta-grid {
  background: rgba(128, 128, 128, 0.045);
}

.di-rib-pill {
  transition: transform 0.15s ease;
}

.di-rib-pill:hover {
  transform: scale(1.02);
}

.di-dialog-body-scroll {
  scrollbar-width: thin;
  scrollbar-color: rgba(128, 128, 128, 0.22) transparent;
}
</style>
