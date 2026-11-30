<template>
  <div class="po-list-tab">
    <!-- Top Analytics & Filter Row -->
    <v-row dense class="mb-3">
      <!-- Date Range Panel -->
      <v-col cols="12" md="3">
        <div class="po-panel-card">
          <div class="po-panel-header d-flex align-center justify-space-between mb-2">
            <div class="d-flex align-center">
              <v-icon size="16" color="#E65100" class="mr-1">mdi-calendar-range</v-icon>
              <span>{{ $t('date_range') }}</span>
            </div>
            <v-chip v-if="datePreset" size="x-small" color="#E65100" variant="tonal" class="font-weight-bold">
              {{ $t(datePreset) }}
            </v-chip>
          </div>
          <div class="mb-2 d-flex justify-center po-date-presets-wrap">
            <SegmentedPillToggle
              v-model="datePreset"
              :items="datePresetOptions"
              color="#E65100"
              size="x-small"
              block
              @update:model-value="onDatePresetChange"
            />
          </div>
          <DatePicker
            v-model.range="dateRangeVC"
            :is-dark="main.is_dark"
            :locale="main.lang?.short || 'en'"
            mode="date"
            color="orange"
            expanded
            @update:model-value="onDateRangeChange"
          />
          <div class="mt-2 pt-2 border-t d-flex align-center justify-center ga-2 flex-nowrap">
            <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold">
              <v-icon start size="12">mdi-calendar-start</v-icon>
              {{ main.formateDate(dateRange[0]) }}
            </v-chip>
            <v-icon size="12" color="grey">mdi-arrow-right</v-icon>
            <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold">
              <v-icon start size="12">mdi-calendar-end</v-icon>
              {{ main.formateDate(dateRange[1] || dateRange[0]) }}
            </v-chip>
          </div>
        </div>
      </v-col>

      <!-- KPI Summary & Status Breakdown -->
      <v-col cols="12" md="9">
        <div class="po-panel-card h-100 d-flex flex-column justify-space-between">
          <div>
            <div class="po-panel-header d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center">
                <v-icon size="16" color="#E65100" class="mr-1">mdi-bank-transfer-out</v-icon>
                <span>{{ $t('payment_orders_overview') }}</span>
              </div>
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-btn
                  size="small"
                  variant="tonal"
                  color="#E65100"
                  rounded="lg"
                  prepend-icon="mdi-refresh"
                  :loading="orderStore.loading"
                  @click="fetchOrders"
                >
                  {{ $t('refresh') }}
                </v-btn>
                <v-btn
                  v-if="canCreate"
                  size="small"
                  variant="flat"
                  color="#E65100"
                  rounded="lg"
                  class="text-white font-weight-bold"
                  prepend-icon="mdi-plus"
                  @click="openCreateDialog"
                >
                  {{ $t('create_payment_order') }}
                </v-btn>
              </div>
            </div>

            <!-- 4 KPI Cards -->
            <v-row dense class="mb-3">
              <v-col cols="6" sm="3">
                <div class="po-stat-tile pa-3 rounded-xl">
                  <div class="text-caption text-medium-emphasis">{{ $t('total_orders') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #E65100;">
                    {{ filteredOrders.length }}
                  </div>
                </div>
              </v-col>
              <v-col cols="6" sm="3">
                <div class="po-stat-tile pa-3 rounded-xl">
                  <div class="text-caption text-medium-emphasis">{{ $t('issued') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #F57C00;">
                    {{ statusCounts.issued }}
                  </div>
                </div>
              </v-col>
              <v-col cols="6" sm="3">
                <div class="po-stat-tile pa-3 rounded-xl">
                  <div class="text-caption text-medium-emphasis">{{ $t('executed') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num text-success">
                    {{ statusCounts.executed }}
                  </div>
                </div>
              </v-col>
              <v-col cols="6" sm="3">
                <div class="po-stat-tile pa-3 rounded-xl">
                  <div class="text-caption text-medium-emphasis">{{ $t('total_amount') }}</div>
                  <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #E65100;">
                    {{ main.formatDisplayNumber(totalFilteredAmount) }} <span class="text-caption">{{ main.currency }}</span>
                  </div>
                </div>
              </v-col>
            </v-row>
          </div>

          <!-- Status Filter Segmented Toggle + Search Bar -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 pt-2 border-t">
            <SegmentedPillToggle
              v-model="statusFilter"
              :items="statusFilterItems"
              color="#E65100"
              size="small"
            />
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-text-field
                v-model="searchQuery"
                variant="outlined"
                density="compact"
                rounded
                clearable
                color="#E65100"
                hide-details
                prepend-inner-icon="mdi-magnify"
                :placeholder="$t('search_payment_orders_placeholder')"
                style="min-width: 240px;"
              />
              <v-btn
                v-if="selectedIds.length"
                color="#E65100"
                variant="flat"
                size="small"
                rounded="lg"
                class="text-white font-weight-bold"
                prepend-icon="mdi-printer"
                @click="viewOrders(selectedIds, true)"
              >
                {{ $t('print') }} ({{ selectedIds.length }})
              </v-btn>
              <v-btn
                v-if="selectedIds.length && canDelete"
                color="error"
                variant="tonal"
                size="small"
                rounded="lg"
                prepend-icon="mdi-delete"
                @click="confirmBulkDelete"
              >
                {{ $t('delete_selected') }} ({{ selectedIds.length }})
              </v-btn>
            </div>
          </div>
        </div>
      </v-col>
    </v-row>

    <!-- Payment Orders Table -->
    <div class="po-table-wrap rounded-xl border">
      <table class="po-list-table">
        <thead>
          <tr>
            <th style="width: 44px;" class="text-center">
              <v-checkbox-btn
                v-model="selectAll"
                color="#E65100"
                density="compact"
                hide-details
              />
            </th>
            <th style="width: 40px;"></th>
            <th class="text-left">{{ $t('order_number') }}</th>
            <th class="text-center">{{ $t('issue_date') }}</th>
            <th class="text-center">{{ $t('execution_date') }}</th>
            <th class="text-left">{{ $t('beneficiary_supplier') }}</th>
            <th class="text-center">{{ $t('rib') }}</th>
            <th class="text-center">{{ $t('payment_method') }}</th>
            <th class="text-center">{{ $t('supplier_invoices') }}</th>
            <th class="text-right">{{ $t('total_amount') }}</th>
            <th class="text-center">{{ $t('status') }}</th>
            <th class="text-center">{{ $t('print_counter') }}</th>
            <th class="text-center" style="width: 150px;">{{ $t('actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-if="orderStore.loading">
            <tr v-for="r in 6" :key="'po-skel-' + r" class="app-skeleton-table-row">
              <td v-for="c in 13" :key="'po-skel-' + r + '-' + c" class="pa-3 text-center">
                <v-skeleton-loader type="text" class="app-skel-transparent" />
              </td>
            </tr>
          </template>
          <tr v-else-if="!filteredOrders.length">
            <td colspan="13" class="text-center pa-8 text-medium-emphasis">
              <v-icon size="42" color="#E65100" class="mb-2">mdi-bank-transfer-out</v-icon>
              <div class="text-body-2">{{ $t('no_data_available') }}</div>
            </td>
          </tr>
          <template v-else v-for="ord in filteredOrders" :key="ord.id">
            <tr class="po-table-row" :class="{ 'po-row-expanded': expanded[ord.id] }">
              <td class="text-center">
                <v-checkbox-btn
                  :model-value="selectedSet.has(ord.id)"
                  color="#E65100"
                  density="compact"
                  hide-details
                  @update:model-value="toggleSelect(ord.id)"
                />
              </td>
              <td class="text-center">
                <v-btn icon size="24" variant="text" @click="toggleExpand(ord.id)">
                  <v-icon size="16">{{ expanded[ord.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                </v-btn>
              </td>
              <td class="text-left">
                <v-chip
                  size="small"
                  color="#E65100"
                  variant="tonal"
                  class="font-weight-bold fnm-currency-num"
                  style="cursor: pointer;"
                  @click="viewOrders([ord.id], false)"
                >
                  {{ ord.order_number || ('#' + ord.id) }}
                </v-chip>
              </td>
              <td class="text-center fnm-currency-num">{{ main.formateDate(ord.date) }}</td>
              <td class="text-center fnm-currency-num">{{ ord.execution_date ? main.formateDate(ord.execution_date) : '-' }}</td>
              <td class="text-left font-weight-medium">
                <div>{{ ord.beneficiary_name || ord.supplier?.name || '-' }}</div>
                <div v-if="ord.beneficiary_bank_name" class="text-caption text-medium-emphasis">
                  {{ ord.beneficiary_bank_name }}
                </div>
              </td>
              <td class="text-center">
                <v-chip
                  v-if="ord.beneficiary_rib"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  class="fnm-currency-num font-weight-bold"
                  style="cursor: pointer;"
                  @click="copyRib(ord.beneficiary_rib)"
                  :title="$t('copy_reference')"
                >
                  {{ formatRibShort(ord.beneficiary_rib) }}
                </v-chip>
                <v-chip v-else size="x-small" color="warning" variant="tonal" class="font-weight-bold">
                  {{ $t('supplier_rib_missing') }}
                </v-chip>
              </td>
              <td class="text-center">
                <v-chip size="x-small" color="#E65100" variant="outlined" class="font-weight-medium">
                  {{ paymentMethodLabel(ord.payment_method) }}
                </v-chip>
              </td>
              <td class="text-center">
                <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ getOrderInvoices(ord).length }}
                </v-chip>
              </td>
              <td class="text-right font-weight-bold fnm-currency-num" style="color: #E65100;">
                {{ main.formatDisplayNumber(ord.total_amount || 0) }} {{ ord.currency || 'MAD' }}
              </td>
              <td class="text-center">
                <v-chip
                  size="x-small"
                  :color="statusColor(ord.status)"
                  variant="tonal"
                  class="font-weight-bold text-uppercase"
                >
                  {{ $t(ord.status || 'issued') }}
                </v-chip>
              </td>
              <td class="text-center">
                <v-chip size="x-small" :color="ord.print_counter > 0 ? 'success' : 'grey'" variant="tonal" class="fnm-currency-num">
                  <v-icon start size="12">mdi-printer</v-icon>
                  {{ ord.print_counter || 0 }}
                </v-chip>
              </td>
              <td class="text-center">
                <div class="d-inline-flex align-center ga-1">
                  <v-btn
                    icon
                    size="x-small"
                    variant="tonal"
                    color="#E65100"
                    :title="$t('view_and_print')"
                    @click="viewOrders([ord.id], false)"
                  >
                    <v-icon size="15">mdi-printer-eye</v-icon>
                  </v-btn>
                  <v-btn
                    v-if="canEdit && ['draft', 'issued', 'sent_to_bank'].includes(ord.status)"
                    icon
                    size="x-small"
                    variant="tonal"
                    color="success"
                    :title="$t('mark_as_executed')"
                    @click="openExecuteDialog(ord)"
                  >
                    <v-icon size="15">mdi-check-decagram-outline</v-icon>
                  </v-btn>
                  <FileContextMenu
                    :sections="getMenuSections(ord)"
                    btn-color="#E65100"
                  />
                </div>
              </td>
            </tr>

            <!-- Expandable Invoices & Bank Details Row -->
            <tr v-if="expanded[ord.id]">
              <td colspan="13" class="pa-3 po-expand-cell">
                <div class="d-flex flex-wrap justify-space-between ga-3 mb-2 text-caption">
                  <div><strong>{{ $t('motif') }}:</strong> {{ ord.motif || '-' }}</div>
                  <div><strong>{{ $t('amount_in_words') }}:</strong> {{ ord.amount_in_words || '-' }}</div>
                  <div><strong>{{ $t('charge_bearer') }}:</strong> {{ ord.charge_bearer || 'SHA' }}</div>
                </div>
                <v-table v-if="getOrderInvoices(ord).length" density="compact" class="rounded-lg border">
                  <thead>
                    <tr>
                      <th class="text-left">{{ $t('invoice_n°') }}</th>
                      <th class="text-center">{{ $t('invoice_date') }}</th>
                      <th class="text-center">{{ $t('due_date') }}</th>
                      <th class="text-right">{{ $t('total_ttc') }}</th>
                      <th class="text-right">{{ $t('allocated_amount') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="inv in getOrderInvoices(ord)" :key="inv.id || inv.supplier_invoice_id">
                      <td class="font-weight-bold fnm-currency-num">
                        {{ inv.invoice_reference }}
                      </td>
                      <td class="text-center">{{ inv.invoice_date ? main.formateDate(inv.invoice_date) : '-' }}</td>
                      <td class="text-center">{{ inv.invoice_due_date ? main.formateDate(inv.invoice_due_date) : '-' }}</td>
                      <td class="text-right fnm-currency-num">{{ main.formatDisplayNumber(inv.invoice_total_ttc || 0) }} {{ ord.currency || 'MAD' }}</td>
                      <td class="text-right font-weight-bold fnm-currency-num">{{ main.formatDisplayNumber(inv.allocated_amount || 0) }} {{ ord.currency || 'MAD' }}</td>
                    </tr>
                  </tbody>
                </v-table>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>

    <!-- Payment Order Create / Edit Dialog -->
    <PaymentOrderDialog
      v-model="dialogOpen"
      :edit-order="orderToEdit"
      @saved="onOrderSaved"
    />

    <!-- Mark as Executed Dialog with optional Record Supplier Settlement checkbox -->
    <v-dialog v-model="executeDialogOpen" max-width="480">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 pb-2 d-flex align-center ga-2">
          <v-icon color="success">mdi-check-decagram</v-icon>
          <span class="font-weight-bold">{{ $t('confirm_execute_payment_order') }}</span>
        </v-card-title>
        <v-card-text class="pa-4 pt-2">
          <div class="text-body-2 mb-3">
            {{ $t('confirm_execute_payment_order_msg', { order: executeTarget?.order_number || '' }) }}
          </div>
          <v-checkbox
            v-model="recordSettlementOnExecute"
            :label="$t('also_record_supplier_settlement')"
            color="#E65100"
            density="compact"
            hide-details="auto"
          />
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn variant="text" rounded @click="executeDialogOpen = false">{{ $t('cancel') }}</v-btn>
          <v-btn
            color="success"
            variant="flat"
            rounded
            class="text-white font-weight-bold"
            :loading="statusUpdating"
            @click="confirmExecute"
          >
            {{ $t('confirm') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl">
        <v-card-title class="pa-5 pb-2 d-flex align-center">
          <v-icon color="error" class="mr-2">mdi-alert-circle-outline</v-icon>
          {{ $t('confirm_delete') }}
        </v-card-title>
        <v-card-text class="pa-5 pt-2">
          {{ deleteBulk ? $t('confirm_bulk_delete_message', { count: selectedIds.length }) : $t('confirm_delete_payment_order') }}
        </v-card-text>
        <v-card-actions class="pa-5 pt-0">
          <v-spacer />
          <v-btn variant="text" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded :loading="deleting" @click="execDelete">{{ $t('delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar (Rule 5) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="360"
      max-width="430"
      @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#E65100" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <div v-if="summarySnackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ summarySnackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import mitt from '@/plugins/mitt.js';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplierPaymentOrder } from '@/stores/SupplierPaymentOrder';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { getDatePresetRange, detectMatchingPreset, getDatePresetOptions } from '@/utils/datePresets.js';
import PaymentOrderDialog from './PaymentOrderDialog.vue';

export default {
  name: 'PaymentOrderListTab',
  components: { SegmentedPillToggle, PaymentOrderDialog },
  data() {
    const n = new Date();
    const sm = new Date(n.getFullYear(), n.getMonth(), 1);
    return {
      dateRange: [sm, n],
      datePreset: 'this_month',
      statusFilter: 'all',
      searchQuery: '',
      selectedIds: [],
      expanded: {},
      dialogOpen: false,
      orderToEdit: null,
      executeDialogOpen: false,
      executeTarget: null,
      recordSettlementOnExecute: true,
      statusUpdating: false,
      deleteDialog: false,
      deleteBulk: false,
      deleteTargetId: null,
      deleting: false,
      summarySnackbar: { show: false, isError: false, title: '', detail: '' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    orderStore() { return useSupplierPaymentOrder(); },
    canCreate() {
      return this.auth.hasPermission('supplier_invoices.create') || this.auth.hasPermission('supplier_invoices.settlement');
    },
    canEdit() {
      return this.auth.hasPermission('supplier_invoices.edit') || this.auth.hasPermission('supplier_invoices.create') || this.auth.hasPermission('supplier_invoices.settlement');
    },
    canDelete() {
      return this.auth.hasPermission('supplier_invoices.delete');
    },
    datePresetOptions() { return getDatePresetOptions(this.$t); },
    dateRangeVC: {
      get() { return { start: this.dateRange[0], end: this.dateRange[1] || this.dateRange[0] }; },
      set(v) { if (v && v.start && v.end) this.dateRange = [v.start, v.end]; },
    },
    statusCounts() {
      return this.orderStore.statusCounts;
    },
    statusFilterItems() {
      const c = this.statusCounts;
      return [
        { value: 'all', label: this.$t('all'), badge: c.all },
        { value: 'draft', label: this.$t('draft'), badge: c.draft },
        { value: 'issued', label: this.$t('issued'), badge: c.issued },
        { value: 'sent_to_bank', label: this.$t('sent_to_bank'), badge: c.sent_to_bank },
        { value: 'executed', label: this.$t('executed'), badge: c.executed },
        { value: 'cancelled', label: this.$t('cancelled'), badge: c.cancelled },
      ];
    },
    filteredOrders() {
      let list = this.orderStore.orders || [];
      if (this.statusFilter && this.statusFilter !== 'all') {
        list = list.filter(o => (o.status || 'issued') === this.statusFilter);
      }
      if (this.searchQuery && this.searchQuery.trim()) {
        const q = this.searchQuery.trim().toLowerCase();
        list = list.filter(o => {
          const invRefs = this.getOrderInvoices(o).map(i => i.invoice_reference || '').join(' ').toLowerCase();
          return (o.order_number || '').toLowerCase().includes(q)
            || (o.beneficiary_name || '').toLowerCase().includes(q)
            || (o.beneficiary_rib || '').toLowerCase().includes(q)
            || (o.motif || '').toLowerCase().includes(q)
            || invRefs.includes(q);
        });
      }
      return list;
    },
    totalFilteredAmount() {
      return this.filteredOrders.reduce((s, o) => s + Number(o.total_amount || 0), 0);
    },
    selectedSet() {
      return new Set(this.selectedIds);
    },
    selectAll: {
      get() {
        return this.filteredOrders.length > 0 && this.filteredOrders.every(o => this.selectedSet.has(o.id));
      },
      set(val) {
        if (val) {
          this.selectedIds = Array.from(new Set([...this.selectedIds, ...this.filteredOrders.map(o => o.id)]));
        } else {
          const visible = new Set(this.filteredOrders.map(o => o.id));
          this.selectedIds = this.selectedIds.filter(id => !visible.has(id));
        }
      },
    },
  },
  mounted() {
    this.fetchOrders();
    mitt.on('model-changed', this.onMC);
  },
  activated() {
    this.fetchOrders();
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    fmtDate(d) {
      if (!d) return '';
      if (typeof d === 'string') return d.slice(0, 10);
      const y = d.getFullYear();
      const m = String(d.getMonth() + 1).padStart(2, '0');
      const day = String(d.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    async fetchOrders() {
      try {
        const ds = this.dateRange[0];
        const de = this.dateRange[1] || this.dateRange[0];
        await this.orderStore.fetchOrders({
          date_start: this.fmtDate(ds),
          date_end: this.fmtDate(de),
        });
      } catch (e) { /* logged in store */ }
    },
    onMC(d) {
      if (d && (d.model === 'SupplierPaymentOrder' || d.model === 'SupplierPayment')) {
        if (d.model === 'SupplierPaymentOrder' && d.record_data && d.record_data.id) {
          this.orderStore.handleWsUpdate({
            action: d.action,
            id: d.record_id,
            data: d.record_data,
          });
        } else {
          this.fetchOrders();
        }
      }
    },
    onDatePresetChange(preset) {
      if (!preset) return;
      const range = getDatePresetRange(preset);
      if (range && range.start && range.end) {
        this.dateRange = [range.start, range.end];
        this.fetchOrders();
      } else if (Array.isArray(range) && range.length === 2) {
        this.dateRange = [range[0], range[1]];
        this.fetchOrders();
      }
    },
    onDateRangeChange(val) {
      if (val && val.start && val.end) {
        this.dateRange = [val.start, val.end];
      }
      this.datePreset = detectMatchingPreset(this.dateRange[0], this.dateRange[1]);
      this.fetchOrders();
    },
    toggleSelect(id) {
      const idx = this.selectedIds.indexOf(id);
      if (idx > -1) this.selectedIds.splice(idx, 1);
      else this.selectedIds.push(id);
    },
    toggleExpand(id) {
      this.expanded[id] = !this.expanded[id];
      this.expanded = { ...this.expanded };
    },
    openCreateDialog() {
      this.orderToEdit = null;
      this.dialogOpen = true;
    },
    openEditDialog(ord) {
      this.orderToEdit = { ...ord };
      this.dialogOpen = true;
    },
    viewOrders(ids, autoPrint = false) {
      if (!ids || !ids.length) return;
      this.$router.push({
        name: 'view_supplier_payment_order',
        query: { ids, ...(autoPrint ? { autoPrint: 1 } : {}) },
      });
    },
    openExecuteDialog(ord) {
      this.executeTarget = ord;
      this.recordSettlementOnExecute = true;
      this.executeDialogOpen = true;
    },
    async confirmExecute() {
      if (!this.executeTarget) return;
      await this.changeStatus(this.executeTarget, 'executed', this.recordSettlementOnExecute);
      this.executeDialogOpen = false;
      this.executeTarget = null;
    },
    async changeStatus(ord, status, recordSupplierPayment = false) {
      this.statusUpdating = true;
      try {
        await this.orderStore.updateStatus(ord.id, status, recordSupplierPayment);
        this.triggerSummarySnackbar(
          false,
          this.$t('payment_order_status_updated'),
          `${ord.order_number} → ${this.$t(status)}`
        );
      } catch (e) {
        console.error('[PaymentOrderListTab] changeStatus error:', e);
        this.triggerSummarySnackbar(true, e.response?.data?.message || this.$t('error_occurred'), '');
      } finally {
        this.statusUpdating = false;
      }
    },
    confirmDeleteSingle(id) {
      this.deleteTargetId = id;
      this.deleteBulk = false;
      this.deleteDialog = true;
    },
    confirmBulkDelete() {
      this.deleteBulk = true;
      this.deleteDialog = true;
    },
    async execDelete() {
      this.deleting = true;
      try {
        const ids = this.deleteBulk ? [...this.selectedIds] : [this.deleteTargetId];
        await this.orderStore.deleteOrders(ids);
        this.selectedIds = [];
        this.deleteDialog = false;
        this.triggerSummarySnackbar(
          false,
          this.$t('payment_order_deleted_success'),
          `${ids.length} ${this.$t('records')}`
        );
      } catch (e) {
        console.error('[PaymentOrderListTab] execDelete error:', e);
        this.triggerSummarySnackbar(true, e.response?.data?.message || this.$t('error_occurred'), '');
      } finally {
        this.deleting = false;
      }
    },
    onOrderSaved() {
      this.fetchOrders();
    },
    copyRib(rib) {
      if (!rib) return;
      if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(String(rib)).then(() => {
          this.main.add_snackbar({ show: true, message: this.$t('copy_success'), color: 'success' });
        }).catch(() => {});
      }
    },
    formatRibShort(rib) {
      const clean = String(rib || '').replace(/\s+/g, '');
      if (clean.length > 12) return `${clean.slice(0, 6)}...${clean.slice(-4)}`;
      return clean;
    },
    paymentMethodLabel(method) {
      const map = {
        virement_bancaire: this.$t('method_virement_bancaire'),
        virement_instantane: this.$t('method_virement_instantane'),
        cheque: this.$t('method_cheque'),
        effet_commerce: this.$t('method_effet_commerce'),
        mis_a_disposition: this.$t('method_mis_a_disposition'),
      };
      return map[method] || method || '-';
    },
    getOrderInvoices(ord) {
      const raw = (ord?.invoice_items && ord.invoice_items.length)
        ? ord.invoice_items
        : (ord?.invoices || []);
      return raw.map(item => {
        const p = item.pivot || item;
        const inv = item.supplier_invoice || item;
        const ref = p.invoice_reference
          || (Array.isArray(inv.tracking_numbers) ? inv.tracking_numbers.join(', ') : inv.tracking_numbers)
          || `#${p.supplier_invoice_id || inv.id || ''}`;
        return {
          ...item,
          supplier_invoice_id: item.supplier_invoice_id || p.supplier_invoice_id || inv.id,
          invoice_reference: ref,
          invoice_date: p.invoice_date || inv.date || '',
          invoice_due_date: p.invoice_due_date || inv.effective_due_date || inv.due_date || '',
          invoice_total_ttc: Number(p.invoice_total_ttc ?? inv.total_ttc ?? inv.total_price ?? 0),
          allocated_amount: Number(p.allocated_amount ?? 0),
        };
      });
    },
    statusColor(status) {
      switch (status) {
        case 'executed': return 'success';
        case 'sent_to_bank': return '#1565C0';
        case 'issued': return '#E65100';
        case 'draft': return 'grey';
        case 'cancelled': return 'error';
        default: return '#E65100';
      }
    },
    triggerSummarySnackbar(isError, title, detail) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, detail };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.25);
        if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer);
      }, 100);
    },
    getMenuSections(ord) {
      const common = [
        {
          title: this.$t('view_item'),
          icon: 'mdi-eye-outline',
          color: '#E65100',
          action: () => this.viewOrders([ord.id], false),
        },
        {
          title: this.$t('print_document'),
          icon: 'mdi-printer',
          color: '#E65100',
          action: () => this.viewOrders([ord.id], true),
        },
      ];
      if (this.canEdit && ord.status !== 'executed') {
        common.push({
          title: this.$t('edit'),
          icon: 'mdi-pencil-outline',
          color: 'warning',
          action: () => this.openEditDialog(ord),
        });
      }

      const sections = [
        { key: 'common', subheader: this.$t('common_actions'), items: common },
      ];

      if (this.canEdit) {
        const wf = [];
        if (ord.status === 'draft') {
          wf.push({
            title: this.$t('mark_as_issued'),
            icon: 'mdi-send-check-outline',
            color: '#E65100',
            action: () => this.changeStatus(ord, 'issued', false),
          });
        }
        if (ord.status === 'issued') {
          wf.push({
            title: this.$t('mark_as_sent_to_bank'),
            icon: 'mdi-bank-transfer',
            color: '#1565C0',
            action: () => this.changeStatus(ord, 'sent_to_bank', false),
          });
        }
        if (['draft', 'issued', 'sent_to_bank'].includes(ord.status)) {
          wf.push({
            title: this.$t('mark_as_executed'),
            icon: 'mdi-check-decagram-outline',
            color: 'success',
            action: () => this.openExecuteDialog(ord),
          });
          wf.push({
            title: this.$t('cancel_order'),
            icon: 'mdi-close-circle-outline',
            color: 'error',
            action: () => this.changeStatus(ord, 'cancelled', false),
          });
        }
        if (wf.length) {
          sections.push({ key: 'workflow', subheader: this.$t('status_workflow'), items: wf });
        }
      }

      if (this.canDelete) {
        sections.push({
          key: 'danger',
          subheader: this.$t('danger_zone'),
          items: [
            {
              title: this.$t('delete_item'),
              icon: 'mdi-delete-outline',
              color: 'error',
              destructive: true,
              action: () => this.confirmDeleteSingle(ord.id),
            },
          ],
        });
      }

      return sections;
    },
  },
};
</script>

<style scoped>
.po-panel-card {
  border: 1.5px solid rgba(230, 81, 0, 0.15);
  border-radius: 14px;
  padding: 12px;
  background: rgba(var(--v-theme-surface), 1);
}
.po-panel-header {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  color: #E65100;
}
.po-date-presets-wrap {
  width: 100%;
  overflow-x: auto;
  scrollbar-width: none;
}
.po-stat-tile {
  background: rgba(230, 81, 0, 0.04);
  border: 1px solid rgba(230, 81, 0, 0.14);
}
.po-table-wrap {
  overflow-x: auto;
  background: rgb(var(--v-theme-surface));
}
.po-list-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 13px;
}
.po-list-table thead th {
  padding: 10px 8px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  color: rgba(var(--v-theme-on-surface), 0.72);
  border-bottom: 2px solid rgba(var(--v-border-color), 0.12);
  white-space: nowrap;
}
.po-list-table tbody td {
  padding: 8px 8px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.07);
  white-space: nowrap;
}
.po-table-row:hover {
  background: rgba(230, 81, 0, 0.04);
}
.po-row-expanded {
  background: rgba(230, 81, 0, 0.06);
}
.po-expand-cell {
  background: rgba(var(--v-border-color), 0.03);
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
