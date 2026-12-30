<template>
  <div class="po-view-container pa-3">
    <v-row class="po-page-layout align-start flex-nowrap" no-gutters>
      <!-- Left: A4 Bank Document Sheet(s) -->
      <v-col class="po-content-col d-flex justify-center">
        <div id="payment-order-print-area" class="po-print-width">
          <div v-if="loading" class="pa-8 bg-surface rounded-xl border d-flex flex-column ga-5" style="width: var(--invoice-width, 21cm);">
            <!-- Top Accent Bar -->
            <div class="skel-bone" style="width: 100%; height: 6px; border-radius: 999px;"></div>

            <!-- 1. Company Header + Order Badge & QR -->
            <div class="d-flex align-start justify-space-between flex-wrap ga-4 pb-4 border-b">
              <div class="d-flex align-center ga-3">
                <div class="skel-bone rounded-lg" style="width: 56px; height: 56px; flex-shrink: 0;"></div>
                <div class="d-flex flex-column ga-2">
                  <div class="skel-bone" style="width: 190px; height: 18px;"></div>
                  <div class="skel-bone" style="width: 230px; height: 11px;"></div>
                  <div class="skel-bone" style="width: 260px; height: 10px;"></div>
                </div>
              </div>
              <div class="d-flex align-center ga-3">
                <div class="d-flex flex-column align-end ga-2">
                  <div class="skel-bone skel-pill" style="width: 124px; height: 26px;"></div>
                  <div class="skel-bone skel-pill" style="width: 86px; height: 20px;"></div>
                </div>
                <div class="skel-bone rounded-lg" style="width: 56px; height: 56px; flex-shrink: 0;"></div>
              </div>
            </div>

            <!-- 2. Document Title Banner -->
            <div class="rounded-lg border pa-3 d-flex flex-column align-center ga-2">
              <div class="skel-bone" style="width: 240px; height: 18px;"></div>
              <div class="skel-bone" style="width: 170px; height: 11px;"></div>
            </div>

            <!-- 3. Metadata Strip -->
            <div class="d-flex justify-space-between flex-wrap ga-3 py-2 border-y">
              <div v-for="m in 6" :key="'po-view-meta-skel-' + m" class="d-flex flex-column ga-1">
                <div class="skel-bone" style="width: 54px; height: 10px;"></div>
                <div class="skel-bone" style="width: 76px; height: 13px;"></div>
              </div>
            </div>

            <!-- 4. Bank Details Grid (Payer Debit & Beneficiary Credit) -->
            <v-row dense>
              <v-col v-for="p in 2" :key="'po-view-party-skel-' + p" cols="12" sm="6">
                <div class="rounded-lg border pa-3 d-flex flex-column ga-2 h-100">
                  <div class="d-flex align-center justify-space-between">
                    <div class="skel-bone skel-pill" style="width: 82px; height: 18px;"></div>
                    <div class="skel-bone" style="width: 96px; height: 11px;"></div>
                  </div>
                  <div class="skel-bone" style="width: 68%; height: 15px;"></div>
                  <div class="d-flex justify-space-between">
                    <div class="skel-bone" style="width: 34%; height: 11px;"></div>
                    <div class="skel-bone" style="width: 48%; height: 11px;"></div>
                  </div>
                  <div class="d-flex justify-space-between">
                    <div class="skel-bone" style="width: 30%; height: 11px;"></div>
                    <div class="skel-bone" style="width: 42%; height: 11px;"></div>
                  </div>
                  <div class="skel-bone rounded-lg" style="width: 100%; height: 28px;"></div>
                  <div class="d-flex justify-space-between ga-2">
                    <div class="skel-bone" style="width: 54%; height: 11px;"></div>
                    <div class="skel-bone" style="width: 36%; height: 11px;"></div>
                  </div>
                </div>
              </v-col>
            </v-row>

            <!-- 5. Invoices Breakdown Table -->
            <div class="border rounded-lg overflow-hidden">
              <div class="d-flex align-center justify-space-between pa-3 bg-surface-variant border-b">
                <div class="skel-bone" style="width: 6%; height: 13px;"></div>
                <div class="skel-bone" style="width: 24%; height: 13px;"></div>
                <div class="skel-bone" style="width: 14%; height: 13px;"></div>
                <div class="skel-bone" style="width: 14%; height: 13px;"></div>
                <div class="skel-bone" style="width: 16%; height: 13px;"></div>
                <div class="skel-bone" style="width: 16%; height: 13px;"></div>
              </div>
              <div v-for="r in 5" :key="'po-view-tbl-skel-' + r" class="d-flex align-center justify-space-between pa-3 border-b">
                <div class="skel-bone" style="width: 5%; height: 12px;"></div>
                <div class="skel-bone" style="width: 25%; height: 12px;"></div>
                <div class="skel-bone" style="width: 13%; height: 12px;"></div>
                <div class="skel-bone" style="width: 13%; height: 12px;"></div>
                <div class="skel-bone" style="width: 15%; height: 12px;"></div>
                <div class="skel-bone" style="width: 15%; height: 12px;"></div>
              </div>
            </div>

            <!-- 6. Amount in Words + Total Box -->
            <div class="d-flex flex-wrap justify-space-between ga-4">
              <div class="rounded-lg border pa-3 flex-grow-1 d-flex flex-column ga-2" style="min-width: 240px;">
                <div class="skel-bone" style="width: 120px; height: 10px;"></div>
                <div class="skel-bone" style="width: 88%; height: 13px;"></div>
                <div class="skel-bone" style="width: 62%; height: 13px;"></div>
              </div>
              <div class="rounded-lg border pa-3 d-flex flex-column align-end justify-center ga-2" style="min-width: 210px;">
                <div class="skel-bone" style="width: 112px; height: 10px;"></div>
                <div class="skel-bone" style="width: 156px; height: 24px;"></div>
              </div>
            </div>

            <!-- 7. Dual Signature Block -->
            <v-row dense class="pt-2">
              <v-col v-for="s in 2" :key="'po-view-sign-skel-' + s" cols="12" sm="6">
                <div class="rounded-lg border pa-4 d-flex flex-column align-center ga-2">
                  <div class="skel-bone" style="width: 160px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 108px; height: 10px;"></div>
                  <div style="height: 44px;"></div>
                  <div class="skel-bone" style="width: 75%; height: 2px;"></div>
                  <div class="skel-bone" style="width: 116px; height: 10px;"></div>
                </div>
              </v-col>
            </v-row>
          </div>

          <div v-else-if="!orders.length" class="pa-10 bg-surface rounded-xl border text-center" style="width: var(--invoice-width, 21cm);">
            <v-icon size="52" color="#E65100" class="mb-3">mdi-bank-transfer-out</v-icon>
            <div class="text-h6 font-weight-bold mb-1">{{ $t('no_data_available') }}</div>
            <div class="text-body-2 text-medium-emphasis mb-4">{{ $t('payment_order_not_found_hint') }}</div>
            <v-btn
              color="#E65100"
              variant="flat"
              rounded
              class="text-white"
              prepend-icon="mdi-arrow-left"
              @click="goBack"
            >
              {{ $t('back') }}
            </v-btn>
          </div>

          <template v-else>
            <DisplayPaymentOrder
              v-for="(ord, idx) in orders"
              :key="ord.id"
              :order="ord"
              :page-break="idx > 0"
              :show-qr-code="orderStore.allow_qr_code"
              :show-bg-image="orderStore.allow_bg_image"
              :show-bank-details="orderStore.show_bank_details"
              :show-invoices-table="orderStore.show_invoices_table"
            />
          </template>
        </div>
      </v-col>

      <!-- Right: Luxury Sticky Controller Sidebar -->
      <v-col class="po-sidebar-col">
        <v-card class="po-controller-card pa-4" elevation="2">
          <!-- Header -->
          <div class="d-flex align-center justify-space-between pb-3 mb-3 border-b">
            <div class="d-flex align-center ga-2">
              <div class="po-ctrl-icon-box">
                <v-icon size="20">mdi-tune-vertical</v-icon>
              </div>
              <div>
                <div class="text-subtitle-2 font-weight-bold" style="line-height: 1.2;">
                  {{ $t('payment_order_controls') }}
                </div>
                <div class="text-caption text-medium-emphasis" style="font-size: 11px !important;">
                  {{ orders.length }} {{ $t('payment_orders') }}
                </div>
              </div>
            </div>

            <v-btn
              size="small"
              variant="tonal"
              color="#E65100"
              rounded="lg"
              prepend-icon="mdi-arrow-left"
              @click="goBack"
            >
              {{ $t('back') }}
            </v-btn>
          </div>

          <!-- Primary Print & Edit Actions -->
          <div class="mb-3">
            <v-row dense class="mb-2">
              <v-col :cols="orders.length === 1 && canEdit ? 6 : 12">
                <v-btn
                  ref="printBtn"
                  v-print="printConfig"
                  rounded="lg"
                  block
                  class="po-print-btn text-none font-weight-bold"
                  prepend-icon="mdi-printer"
                  :disabled="!orders.length"
                >
                  {{ $t('print') }}
                </v-btn>
              </v-col>
              <v-col v-if="orders.length === 1 && canEdit" cols="6">
                <v-btn
                  rounded="lg"
                  block
                  variant="tonal"
                  color="#E65100"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-pencil-outline"
                  @click="openEditDialog(orders[0])"
                >
                  {{ $t('edit') }}
                </v-btn>
              </v-col>
            </v-row>
          </div>

          <!-- Status Workflow Section -->
          <template v-if="orders.length === 1">
            <v-divider class="my-2 opacity-20" />
            <div class="mb-3">
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="text-caption font-weight-bold text-uppercase" style="color: #E65100; letter-spacing: 0.5px;">
                  {{ $t('status') }}
                </span>
                <v-chip
                  size="small"
                  :color="statusColor(orders[0].status)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t(orders[0].status || 'issued') }}
                </v-chip>
              </div>

              <div class="d-flex flex-column ga-2" v-if="canEdit">
                <v-btn
                  v-if="orders[0].status === 'draft'"
                  block
                  size="small"
                  variant="tonal"
                  color="#E65100"
                  rounded="lg"
                  prepend-icon="mdi-send-check-outline"
                  :loading="statusUpdating"
                  @click="changeStatus(orders[0], 'issued', false)"
                >
                  {{ $t('mark_as_issued') }}
                </v-btn>

                <v-btn
                  v-if="orders[0].status === 'issued'"
                  block
                  size="small"
                  variant="tonal"
                  color="#1565C0"
                  rounded="lg"
                  prepend-icon="mdi-bank-transfer"
                  :loading="statusUpdating"
                  @click="changeStatus(orders[0], 'sent_to_bank', false)"
                >
                  {{ $t('mark_as_sent_to_bank') }}
                </v-btn>

                <v-btn
                  v-if="orders[0].status === 'draft' || orders[0].status === 'issued' || orders[0].status === 'sent_to_bank'"
                  block
                  size="small"
                  variant="flat"
                  color="success"
                  rounded="lg"
                  class="text-white font-weight-bold"
                  prepend-icon="mdi-check-decagram"
                  :loading="statusUpdating"
                  @click="openExecuteDialog(orders[0])"
                >
                  {{ $t('mark_as_executed') }}
                </v-btn>

                <v-btn
                  v-if="orders[0].status !== 'cancelled' && orders[0].status !== 'executed'"
                  block
                  size="small"
                  variant="outlined"
                  color="error"
                  rounded="lg"
                  prepend-icon="mdi-close-circle-outline"
                  :loading="statusUpdating"
                  @click="changeStatus(orders[0], 'cancelled', false)"
                >
                  {{ $t('cancel_order') }}
                </v-btn>
              </div>
            </div>
          </template>

          <v-divider class="my-2 opacity-20" />

          <!-- Display Options Switches -->
          <div class="mb-3">
            <div class="d-flex align-center ga-2 mb-2">
              <v-icon size="15" color="#E65100">mdi-tune-variant</v-icon>
              <span class="text-caption font-weight-bold text-uppercase" style="letter-spacing: 0.5px; color: #E65100;">
                {{ $t('display_options') }}
              </span>
            </div>

            <div class="po-options-box rounded-xl pa-2">
              <div class="po-option-row d-flex align-center justify-space-between py-1 px-2 rounded-lg">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" color="#E65100">mdi-qrcode</v-icon>
                  <span class="text-body-2 font-weight-medium">{{ $t('show_qr_code_on_invoice') }}</span>
                </div>
                <v-switch v-model="orderStore.allow_qr_code" hide-details density="compact" color="#E65100" inset />
              </div>

              <div class="po-option-row d-flex align-center justify-space-between py-1 px-2 rounded-lg">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" color="#E65100">mdi-image-outline</v-icon>
                  <span class="text-body-2 font-weight-medium">{{ $t('show_background_image_on_invoice') }}</span>
                </div>
                <v-switch v-model="orderStore.allow_bg_image" hide-details density="compact" color="#E65100" inset />
              </div>

              <div class="po-option-row d-flex align-center justify-space-between py-1 px-2 rounded-lg">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" color="#E65100">mdi-bank-outline</v-icon>
                  <span class="text-body-2 font-weight-medium">{{ $t('show_bank_rib_details') }}</span>
                </div>
                <v-switch v-model="orderStore.show_bank_details" hide-details density="compact" color="#E65100" inset />
              </div>

              <div class="po-option-row d-flex align-center justify-space-between py-1 px-2 rounded-lg">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" color="#E65100">mdi-file-table-outline</v-icon>
                  <span class="text-body-2 font-weight-medium">{{ $t('show_invoices_breakdown') }}</span>
                </div>
                <v-switch v-model="orderStore.show_invoices_table" hide-details density="compact" color="#E65100" inset />
              </div>
            </div>
          </div>

          <!-- Summary KPI Tiles -->
          <div class="d-flex ga-2 pt-2 border-t">
            <div class="po-kpi-tile pa-2 rounded-lg text-center flex-grow-1">
              <div class="text-caption text-medium-emphasis mb-1">{{ $t('total_amount') }}</div>
              <div class="text-subtitle-1 font-weight-bold fnm-currency-num" style="color: #E65100;">
                {{ main.formatDisplayNumber(totalOrderedAmount) }}
              </div>
            </div>
            <div class="po-kpi-tile pa-2 rounded-lg text-center flex-grow-1">
              <div class="text-caption text-medium-emphasis mb-1">{{ $t('print_counter') }}</div>
              <div class="text-subtitle-1 font-weight-bold fnm-currency-num" style="color: #F57C00;">
                {{ totalPrintCount }}
              </div>
            </div>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Edit Dialog -->
    <PaymentOrderDialog
      v-model="editDialogOpen"
      :edit-order="orderToEdit"
      @saved="onOrderEdited"
    />

    <!-- Mark as Executed Confirmation Dialog -->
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

    <!-- Summary Snackbar (Rule 5) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="7000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="420"
      @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#E65100" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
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
import print from 'vue3-print-nb';
import mitt from '@/plugins/mitt.js';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplierPaymentOrder } from '@/stores/SupplierPaymentOrder';
import {
  extractWsPayload,
  fetchSingleRecordCoalesced,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';
import DisplayPaymentOrder from './DisplayPaymentOrder.vue';
import PaymentOrderDialog from './PaymentOrderDialog.vue';

export default {
  name: 'ViewPaymentOrder',
  directives: { print },
  components: { DisplayPaymentOrder, PaymentOrderDialog },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _loadedIdsKey: '',
      _lastWsSeq: 0,
      orders: [],
      loading: false,
      statusUpdating: false,
      editDialogOpen: false,
      orderToEdit: null,
      executeDialogOpen: false,
      executeTarget: null,
      recordSettlementOnExecute: true,
      autoPrintDone: false,
      summarySnackbar: { show: false, isError: false, title: '', detail: '' },
      snackbarProgress: 100,
      snackbarTimer: null,
      printConfig: {
        id: 'payment-order-print-area',
        closeCallback: () => {
          this.handleAfterPrint();
        },
      },
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    orderStore() { return useSupplierPaymentOrder(); },
    canEdit() {
      return this.auth.hasPermission('supplier_invoices.create')
        || this.auth.hasPermission('supplier_invoices.edit')
        || this.auth.hasPermission('supplier_invoices.settlement');
    },
    totalOrderedAmount() {
      return this.orders.reduce((s, o) => s + Number(o.total_amount || 0), 0);
    },
    totalPrintCount() {
      return this.orders.reduce((s, o) => s + Number(o.print_counter || 0), 0);
    },
  },
  watch: {
    '$route.query.ids'() {
      this.autoPrintDone = false;
      this.loadOrders();
    },
  },
  mounted() {
    this._isActive = true;
    this.loadOrders();
    mitt.on('model-changed', this.onMC);
  },
  activated() {
    this._isActive = true;
    const currentKey = JSON.stringify(this.parseQueryIds());
    if (!this._hasLoaded || this._loadedIdsKey !== currentKey || hasMissedWsSince(this._lastWsSeq)) {
      this.loadOrders();
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    parseQueryIds() {
      let raw = this.$route.query.ids ?? this.$route.query.id;
      if (!raw) return [];
      if (Array.isArray(raw)) {
        return raw.map(v => Number(v)).filter(v => Number.isFinite(v) && v > 0);
      }
      if (typeof raw === 'string') {
        try {
          const parsed = JSON.parse(raw);
          if (Array.isArray(parsed)) {
            return parsed.map(v => Number(v)).filter(v => Number.isFinite(v) && v > 0);
          }
        } catch (e) { /* fall through */ }
        return raw.replace(/[\[\]\s]/g, '').split(',').map(v => Number(v)).filter(v => Number.isFinite(v) && v > 0);
      }
      return Number(raw) > 0 ? [Number(raw)] : [];
    },
    async loadOrders() {
      const ids = this.parseQueryIds();
      this._loadedIdsKey = JSON.stringify(ids);
      if (!ids.length) {
        this.orders = [];
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
        return;
      }
      this.loading = true;
      try {
        this.orders = await this.orderStore.getOrdersByIds(ids);
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
        if (String(this.$route.query.autoPrint) === '1' && !this.autoPrintDone && this.orders.length) {
          this.autoPrintDone = true;
          this.$nextTick(() => {
            setTimeout(() => {
              const btnEl = this.$refs.printBtn?.$el;
              if (btnEl) btnEl.click();
            }, 350);
          });
        }
      } catch (e) {
        console.error('[ViewPaymentOrder] loadOrders error:', e);
      } finally {
        this.loading = false;
      }
    },
    onOrderEdited(ev) {
      const savedOrders = Array.isArray(ev?.orders) ? ev.orders : [];
      if (!savedOrders.length) {
        this.loadOrders();
        return;
      }
      for (const ord of savedOrders) {
        if (!ord || !ord.id) continue;
        const idx = this.orders.findIndex(o => Number(o.id) === Number(ord.id));
        if (idx !== -1) {
          this.orders.splice(idx, 1, { ...this.orders[idx], ...ord });
        }
      }
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(d);
      if (model !== 'SupplierPaymentOrder') return;

      const ids = this.parseQueryIds();
      if (isBulk) {
        await this.loadOrders();
        return;
      }
      if (recordId && !ids.includes(recordId)) return;

      if (action === 'deleted') {
        const idx = this.orders.findIndex(o => Number(o.id) === recordId);
        if (idx !== -1) this.orders.splice(idx, 1);
        this._lastWsSeq = getWsReconnectSeq();
        if (!isLocal && this._isActive && idx !== -1) {
          this.showSnackbar(false, this.$t('payment_order_deleted_success'), `#${recordId}`);
        }
        return;
      }

      if (recordData && !recordData._ws_details_omitted && (recordId || recordData.id)) {
        const targetId = recordId || Number(recordData.id);
        const idx = this.orders.findIndex(o => Number(o.id) === targetId);
        if (idx !== -1) {
          this.orders.splice(idx, 1, { ...this.orders[idx], ...recordData });
          this._lastWsSeq = getWsReconnectSeq();
          if (!isLocal && this._isActive) {
            this.showSnackbar(
              false,
              this.$t('payment_order_status_updated'),
              `${recordData.order_number || '#' + targetId}${recordData.status ? ' → ' + this.$t(recordData.status) : ''}`
            );
          }
          return;
        }
      }

      if (recordId) {
        try {
          const fetched = await fetchSingleRecordCoalesced(`/api/supplier-payment-orders/${recordId}`);
          const ord = fetched?.payment_order || fetched?.supplier_payment_order || fetched?.order || null;
          if (ord && ord.id) {
            const idx = this.orders.findIndex(o => Number(o.id) === Number(ord.id));
            if (idx !== -1) this.orders.splice(idx, 1, ord);
          }
        } catch (e) {
          await this.loadOrders();
        }
        this._lastWsSeq = getWsReconnectSeq();
      }
    },
    async handleAfterPrint() {
      for (const ord of this.orders) {
        const nextCount = await this.orderStore.incrementPrintCounter(ord.id);
        if (nextCount !== null && nextCount !== undefined) {
          ord.print_counter = nextCount;
        }
      }
    },
    goBack() {
      this.$router.push({ name: 'list_supplier_invoice', query: { tab: 'payment_orders' } });
    },
    openEditDialog(order) {
      this.orderToEdit = { ...order };
      this.editDialogOpen = true;
    },
    openExecuteDialog(order) {
      this.executeTarget = order;
      this.recordSettlementOnExecute = true;
      this.executeDialogOpen = true;
    },
    async confirmExecute() {
      if (!this.executeTarget) return;
      await this.changeStatus(this.executeTarget, 'executed', this.recordSettlementOnExecute);
      this.executeDialogOpen = false;
      this.executeTarget = null;
    },
    async changeStatus(order, status, recordSupplierPayment = false) {
      this.statusUpdating = true;
      try {
        const res = await this.orderStore.updateStatus(order.id, status, recordSupplierPayment);
        const updated = res?.payment_order || res?.supplier_payment_order || res?.order;
        if (updated) {
          const idx = this.orders.findIndex(o => Number(o.id) === Number(order.id));
          if (idx !== -1) this.orders.splice(idx, 1, updated);
        } else {
          await this.loadOrders();
        }
        const emitOrder = updated || { ...order, status };
        const emitPayload = res?.invoice_settlements
          ? { ...emitOrder, invoice_settlements: res.invoice_settlements }
          : emitOrder;
        mitt.emit('model-changed', {
          model: 'SupplierPaymentOrder',
          action: 'updated',
          record_id: Number(emitOrder.id || order.id),
          record_data: emitPayload,
          _local: true,
        });
        this.showSnackbar(
          false,
          this.$t('payment_order_status_updated'),
          `${order.order_number} → ${this.$t(status)}`
        );
      } catch (e) {
        console.error('[ViewPaymentOrder] changeStatus error:', e);
        this.showSnackbar(true, e.response?.data?.message || this.$t('error_occurred'), '');
      } finally {
        this.statusUpdating = false;
      }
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
    showSnackbar(isError, title, detail) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, detail };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.4);
        if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer);
      }, 100);
    },
  },
};
</script>

<style lang="scss" scoped>
.po-view-container {
  width: 100%;
}
.po-page-layout {
  position: relative;
  width: 100%;
  margin: 0;
  gap: 20px;
}
.po-content-col {
  flex: 1 1 auto;
  min-width: 0;
  padding: 0;
  overflow-x: auto;
}
.po-sidebar-col {
  width: 433px;
  max-width: 428px;
  min-width: 340px;
  flex: 0 0 418px;
  padding: 0;
  position: sticky !important;
  top: 70px !important;
  align-self: flex-start !important;
  z-index: 20;
}
.po-controller-card {
  border-radius: 18px !important;
  border: 1px solid rgba(230, 81, 0, 0.18);
  background: rgba(var(--v-theme-surface), 0.98);
  backdrop-filter: blur(12px);
}
.po-ctrl-icon-box {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  background: rgba(230, 81, 0, 0.12);
  color: #E65100;
  display: flex;
  align-items: center;
  justify-content: center;
}
.po-print-btn {
  background: linear-gradient(135deg, #E65100 0%, #F57C00 100%) !important;
  color: #ffffff !important;
  box-shadow: 0 4px 12px rgba(230, 81, 0, 0.28);
}
.po-options-box {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}
.po-option-row:hover {
  background: rgba(230, 81, 0, 0.05);
}
.po-kpi-tile {
  background: rgba(230, 81, 0, 0.07);
  border: 1px solid rgba(230, 81, 0, 0.2);
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

@media (max-width: 1180px) {
  .po-page-layout {
    flex-wrap: wrap !important;
  }
  .po-sidebar-col {
    width: 100% !important;
    max-width: 100% !important;
    flex: 1 1 100% !important;
    position: static !important;
  }
}

@media print {
  .po-sidebar-col {
    display: none !important;
  }
}
</style>
