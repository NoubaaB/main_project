<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="onDialogUpdate"
    max-width="1020"
    persistent
    scrollable
  >
    <v-card class="rounded-xl overflow-hidden bg-surface sp-inv-dialog-card" elevation="12">
      <!-- Dynamic Module Hero Header -->
      <div
        class="sp-inv-hero px-5 py-4 text-white d-flex align-center justify-space-between ga-3"
        :style="{ background: heroGradient }"
      >
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="sp-inv-hero-icon flex-shrink-0">
            <v-icon size="24" color="white">{{ heroIcon }}</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-truncate">
              {{ invoiceKind === 'supplier' ? $t('sp_invoice_dialog_title_supplier') : $t('sp_invoice_dialog_title_client') }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.88;">
              {{ sourceMode === 'movements' ? $t('sp_invoice_mode_movements') : $t('sp_invoice_mode_catalog') }}
              • {{ lineItems.length }} {{ $t('records') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-chip
            size="small"
            color="white"
            variant="outlined"
            class="font-weight-bold fnm-currency-num"
            style="border-color: rgba(255,255,255,0.45);"
          >
            {{ main.formatDisplayNumber(totalTtc) }} {{ main.currency }}
          </v-chip>
          <v-btn icon variant="text" color="white" size="small" :disabled="saving" @click="close">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>
      </div>

      <v-divider></v-divider>

      <v-card-text class="pa-4 pa-sm-5">
        <!-- Permission Gate -->
        <v-alert
          v-if="!canCreateSupplier && !canCreateClient"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="xl"
          class="mb-4"
        >
          {{ $t('sp_invoice_no_permission') }}
        </v-alert>

        <template v-else>
          <!-- Kind Switcher + Partner Payment Terms Bar -->
          <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4">
            <v-btn-toggle
              v-model="invoiceKind"
              mandatory
              density="compact"
              rounded="lg"
              :color="accentColor"
              variant="outlined"
              @update:model-value="onKindChanged"
            >
              <v-btn v-if="canCreateSupplier" value="supplier" size="small" class="font-weight-bold text-none">
                <v-icon size="16" class="mr-1">mdi-truck-delivery-outline</v-icon>
                {{ $t('supplier_invoice') }}
              </v-btn>
              <v-btn v-if="canCreateClient" value="client" size="small" class="font-weight-bold text-none">
                <v-icon size="16" class="mr-1">mdi-account-group-outline</v-icon>
                {{ $t('client_invoice') }}
              </v-btn>
            </v-btn-toggle>

            <div class="d-flex flex-wrap align-center ga-2">
              <v-chip
                v-if="partnerDelayDays !== null"
                size="small"
                :color="accentColor"
                variant="tonal"
                class="font-weight-bold fnm-currency-num"
              >
                <v-icon start size="14">mdi-calendar-clock</v-icon>
                {{ $t('payment_terms') }}: {{ partnerDelayDays }} {{ $t('days_short') }}
                <span v-if="computedDueDate">
                  • {{ $t('due_date') }}: {{ main.formateDate(computedDueDate) }}
                </span>
              </v-chip>
              <v-chip
                v-else-if="form.partnerId"
                size="small"
                color="on-surface-variant"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="14">mdi-calendar-blank-outline</v-icon>
                {{ $t('payment_terms') }}: {{ $t('no_delay') }}
              </v-chip>

              <v-chip
                size="small"
                :color="effectiveTvaRate > 0 ? accentColor : 'success'"
                variant="tonal"
                class="font-weight-bold fnm-currency-num"
              >
                <v-icon start size="14">mdi-percent-outline</v-icon>
                {{ form.type_invoice === 'export' ? $t('sp_invoice_export_exempt') : fiscalBadgeLabel }}
              </v-chip>
            </div>
          </div>

          <!-- Movements Eligibility Warning -->
          <v-alert
            v-if="sourceMode === 'movements' && eligibleMovements.length === 0"
            type="error"
            variant="tonal"
            density="compact"
            rounded="xl"
            class="mb-4"
          >
            <div class="font-weight-bold">{{ $t('sp_invoice_no_eligible_movements') }}</div>
            <div v-if="excludedMovements.length > 0" class="d-flex flex-wrap ga-1 mt-2">
              <v-chip
                v-for="m in excludedMovements"
                :key="'ex-all-' + m.id"
                size="x-small"
                color="error"
                variant="outlined"
                class="fnm-currency-num"
              >
                {{ m.reference || `#${m.id}` }} ({{ $t('invoiced') }})
              </v-chip>
            </div>
          </v-alert>

          <v-alert
            v-else-if="sourceMode === 'movements' && excludedMovements.length > 0"
            type="warning"
            variant="tonal"
            density="compact"
            rounded="xl"
            class="mb-4"
          >
            <div>{{ $t('sp_invoice_skipped_movements_warn', { count: excludedMovements.length }) }}</div>
            <div class="d-flex flex-wrap ga-1 mt-2">
              <v-chip
                v-for="m in excludedMovements"
                :key="'ex-' + m.id"
                size="x-small"
                color="warning"
                variant="outlined"
                class="fnm-currency-num"
              >
                {{ m.reference || `#${m.id}` }} — {{ m.spare_part?.name || `#${m.spare_part_id}` }}
              </v-chip>
            </div>
          </v-alert>

          <!-- Server / Validation Error Alert -->
          <v-alert
            v-if="formError"
            type="error"
            variant="tonal"
            density="compact"
            rounded="xl"
            closable
            class="mb-4"
            @click:close="formError = ''"
          >
            {{ formError }}
          </v-alert>

          <!-- Partner + Invoice Metadata Row -->
          <div class="sp-inv-section rounded-xl border pa-3 pa-sm-4 mb-4">
            <v-row dense align="start">
              <!-- Partner Selector -->
              <v-col cols="12" sm="6" md="4">
                <v-autocomplete
                  v-model="form.partnerId"
                  :items="partnerOptions"
                  item-title="title"
                  item-value="value"
                  :label="(invoiceKind === 'supplier' ? $t('sp_invoice_select_supplier') : $t('sp_invoice_select_client')) + ' *'"
                  :prepend-inner-icon="invoiceKind === 'supplier' ? 'mdi-truck-delivery-outline' : 'mdi-account-group-outline'"
                  variant="outlined"
                  density="compact"
                  rounded
                  :color="accentColor"
                  :loading="loadingPartners"
                  clearable
                  hide-details="auto"
                  class="mb-2"
                >
                  <template #item="{ props, item }">
                    <v-list-item v-bind="props" :title="item.raw.title">
                      <template v-if="item.raw.delay !== null" #append>
                        <v-chip size="x-small" :color="accentColor" variant="tonal" class="fnm-currency-num font-weight-bold">
                          {{ item.raw.delay }}{{ $t('days_short') }}
                        </v-chip>
                      </template>
                    </v-list-item>
                  </template>
                </v-autocomplete>
              </v-col>

              <!-- Invoice Date (VCalendar DatePicker) -->
              <v-col cols="12" sm="6" md="2">
                <DatePicker
                  v-model="form.dateObj"
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  :color="datePickerColor"
                  :max-date="new Date()"
                  @update:model-value="onDateChange"
                >
                  <template #default="{ togglePopover, inputValue }">
                    <v-text-field
                      :model-value="inputValue"
                      :label="$t('invoice_date') + ' *'"
                      variant="outlined"
                      density="compact"
                      rounded
                      :color="accentColor"
                      readonly
                      prepend-inner-icon="mdi-calendar"
                      hide-details="auto"
                      class="mb-2 cursor-pointer"
                      @click="togglePopover"
                    ></v-text-field>
                  </template>
                </DatePicker>
              </v-col>

              <!-- Invoice Type (local / export) -->
              <v-col cols="12" sm="6" md="2">
                <v-autocomplete
                  v-model="form.type_invoice"
                  :items="invoiceTypeOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('invoice_type')"
                  prepend-inner-icon="mdi-earth"
                  variant="outlined"
                  density="compact"
                  rounded
                  :color="accentColor"
                  hide-details="auto"
                  class="mb-2"
                  @update:model-value="onTypeInvoiceChange"
                ></v-autocomplete>
              </v-col>

              <!-- Tracking Number Combobox -->
              <v-col cols="12" sm="6" md="4">
                <v-combobox
                  v-model="form.trackingNumbers"
                  v-model:search="trackingSearchInput"
                  :label="$t('invoice_tracking_number') + ' *'"
                  :hint="$t('sp_invoice_tracking_hint')"
                  persistent-hint
                  variant="outlined"
                  density="compact"
                  rounded
                  :color="accentColor"
                  multiple
                  chips
                  closable-chips
                  :loading="checkingTracking"
                  :error-messages="trackingError"
                  prepend-inner-icon="mdi-barcode"
                  hide-details="auto"
                  class="mb-2"
                  @update:model-value="onTrackingUpdate"
                  @blur="onTrackingBlur"
                >
                  <template #chip="{ props, item }">
                    <v-chip
                      v-bind="props"
                      size="x-small"
                      :color="accentColor"
                      variant="tonal"
                      class="font-weight-bold fnm-currency-num"
                    >
                      {{ item.raw }}
                    </v-chip>
                  </template>
                </v-combobox>
              </v-col>
            </v-row>

            <!-- Optional Export Details (Client Invoice + Export only) -->
            <template v-if="invoiceKind === 'client' && form.type_invoice === 'export'">
              <div class="d-flex align-center justify-space-between mt-2 pt-2 border-t">
                <v-btn
                  size="small"
                  variant="tonal"
                  color="#00838F"
                  rounded="lg"
                  :prepend-icon="showExportDetails ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                  @click="showExportDetails = !showExportDetails"
                >
                  {{ $t('sp_invoice_optional_export') }}
                </v-btn>
              </div>
              <v-expand-transition>
                <div v-show="showExportDetails" class="pt-3">
                  <v-row dense>
                    <v-col cols="12" sm="4" md="2">
                      <v-text-field
                        v-model="exportForm.incoterm"
                        :label="$t('incoterm')"
                        placeholder="FOB / CIF"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#00838F"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="12" sm="4" md="2">
                      <v-text-field
                        v-model="exportForm.currency"
                        :label="$t('currency')"
                        placeholder="EUR / USD"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#00838F"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="12" sm="4" md="4">
                      <v-text-field
                        v-model="exportForm.destination_company"
                        :label="$t('destination_company')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#00838F"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="12" sm="6" md="2">
                      <v-text-field
                        v-model="exportForm.destination_country"
                        :label="$t('destination_country')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#00838F"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                    <v-col cols="12" sm="6" md="2">
                      <v-text-field
                        v-model="exportForm.shipment_country"
                        :label="$t('shipment_country')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#00838F"
                        hide-details="auto"
                        class="mb-2"
                      ></v-text-field>
                    </v-col>
                  </v-row>
                </div>
              </v-expand-transition>
            </template>
          </div>

          <!-- Catalog Stock Movement Switch (Catalog Mode Only) -->
          <div
            v-if="sourceMode === 'catalog'"
            class="sp-inv-stock-toggle rounded-xl border pa-3 mb-4 d-flex flex-wrap align-center justify-space-between ga-3"
            :style="{ borderColor: stockToggleBorderColor }"
          >
            <div class="d-flex align-center ga-3 min-w-0">
              <v-switch
                v-model="form.record_stock_movement"
                :color="accentColor"
                density="compact"
                inset
                hide-details
              >
                <template #label>
                  <span class="text-body-2 font-weight-bold text-high-emphasis">
                    {{ invoiceKind === 'supplier' ? $t('sp_invoice_record_stock_in') : $t('sp_invoice_record_stock_out') }}
                  </span>
                </template>
              </v-switch>
            </div>
            <div class="text-caption text-medium-emphasis">
              <template v-if="form.record_stock_movement">
                {{ invoiceKind === 'supplier' ? $t('sp_invoice_stock_movement_hint_in') : $t('sp_invoice_stock_movement_hint_out') }}
              </template>
              <template v-else>
                {{ $t('sp_invoice_stock_movement_off_hint') }}
              </template>
            </div>
          </div>

          <!-- Editable Line Items Table -->
          <div class="sp-inv-section rounded-xl border overflow-hidden mb-4">
            <div class="px-4 py-2 border-b d-flex align-center justify-space-between ga-2 sp-inv-table-header">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" :color="accentColor">mdi-format-list-bulleted</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ $t('sp_invoice_line_items') }}
                </span>
              </div>
              <v-chip size="x-small" :color="accentColor" variant="tonal" class="font-weight-bold fnm-currency-num">
                {{ lineItems.length }} {{ $t('records') }}
              </v-chip>
            </div>

            <div class="sp-inv-table-scroll">
              <table class="sp-inv-table">
                <thead>
                  <tr>
                    <th class="text-start" style="min-width: 150px;">{{ $t('sp_invoice_col_ref') }}</th>
                    <th class="text-start" style="min-width: 230px;">{{ $t('sp_invoice_col_designation') }}</th>
                    <th class="text-end" style="min-width: 145px;">{{ $t('quantity') }}</th>
                    <th class="text-end" style="min-width: 145px;">{{ $t('unit_price') }}</th>
                    <th class="text-end" style="min-width: 130px;">{{ $t('sp_invoice_col_line_total') }}</th>
                    <th v-if="lineItems.length > 1" class="text-center" style="width: 52px;"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, idx) in lineItems" :key="row.uid">
                    <!-- SKU / Movement Ref -->
                    <td class="text-start">
                      <div class="d-flex flex-column ga-1 py-1">
                        <v-chip
                          v-if="row.sku"
                          size="x-small"
                          color="#2563EB"
                          variant="flat"
                          class="text-white font-weight-bold fnm-currency-num align-self-start"
                        >
                          {{ row.sku }}
                        </v-chip>
                        <v-chip
                          v-if="row.movement_ref"
                          size="x-small"
                          :color="accentColor"
                          variant="tonal"
                          class="font-weight-bold fnm-currency-num align-self-start"
                        >
                          {{ row.movement_ref }}
                        </v-chip>
                        <div
                          v-if="sourceMode === 'catalog'"
                          class="text-caption fnm-currency-num"
                          :class="isRowStockExceeded(row) ? 'text-error font-weight-bold' : 'text-medium-emphasis'"
                        >
                          {{ $t('sp_invoice_available_stock') }}: {{ main.formatDisplayNumber(row.current_stock) }} {{ row.unit }}
                        </div>
                      </div>
                    </td>

                    <!-- Designation -->
                    <td>
                      <v-text-field
                        v-model="row.designation"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="accentColor"
                        hide-details
                        :placeholder="$t('sp_invoice_col_designation')"
                      ></v-text-field>
                    </td>

                    <!-- Quantity + Unit -->
                    <td>
                      <v-text-field
                        v-model.number="row.quantity"
                        type="number"
                        min="0.01"
                        step="0.01"
                        :max="rowMaxQuantity(row)"
                        :suffix="row.unit"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="accentColor"
                        :error="isRowQtyInvalid(row)"
                        hide-details
                        class="sp-inv-num-input"
                      ></v-text-field>
                      <div
                        v-if="isRowStockExceeded(row)"
                        class="text-caption text-error font-weight-bold mt-1"
                      >
                        {{ $t('spare_part_insufficient_stock_error', { available: main.formatDisplayNumber(row.current_stock), unit: row.unit }) }}
                      </div>
                      <div
                        v-else-if="sourceMode === 'movements' && row.max_quantity !== null && Number(row.quantity) > row.max_quantity"
                        class="text-caption text-error font-weight-bold mt-1"
                      >
                        {{ $t('sp_invoice_max_movement_qty', { max: main.formatDisplayNumber(row.max_quantity), unit: row.unit }) }}
                      </div>
                    </td>

                    <!-- Unit Price -->
                    <td>
                      <v-text-field
                        v-model.number="row.unit_price"
                        type="number"
                        min="0"
                        step="0.01"
                        :suffix="main.currency"
                        variant="outlined"
                        density="compact"
                        rounded
                        :color="accentColor"
                        hide-details
                        class="sp-inv-num-input"
                      ></v-text-field>
                    </td>

                    <!-- Line Total -->
                    <td class="text-end">
                      <span class="font-weight-bold fnm-currency-num text-high-emphasis">
                        {{ main.formatDisplayNumber(computeLineTotal(row)) }} {{ main.currency }}
                      </span>
                    </td>

                    <!-- Remove Row -->
                    <td v-if="lineItems.length > 1" class="text-center">
                      <v-btn
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        :title="$t('remove')"
                        @click="removeRow(idx)"
                      >
                        <v-icon size="16">mdi-close-circle-outline</v-icon>
                      </v-btn>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Fiscal Summary Strip -->
          <div class="sp-inv-fiscal-strip rounded-xl border pa-3 pa-sm-4">
            <v-row dense align="center" justify="space-between">
              <v-col cols="12" md="7">
                <div class="d-flex flex-wrap align-center ga-3">
                  <div class="sp-inv-kpi-pill px-3 py-2 rounded-lg border bg-surface">
                    <div class="text-caption text-medium-emphasis">{{ $t('subtotal_ht') }}</div>
                    <div class="text-subtitle-1 font-weight-bold fnm-currency-num text-high-emphasis">
                      {{ main.formatDisplayNumber(subtotalHt) }} {{ main.currency }}
                    </div>
                  </div>

                  <div class="sp-inv-kpi-pill px-3 py-2 rounded-lg border bg-surface">
                    <div class="text-caption text-medium-emphasis">
                      TVA ({{ formatRate(effectiveTvaRate) }}%)
                    </div>
                    <div class="text-subtitle-1 font-weight-bold fnm-currency-num" :style="{ color: accentColor }">
                      {{ main.formatDisplayNumber(tvaAmount) }} {{ main.currency }}
                    </div>
                  </div>

                  <div
                    class="sp-inv-kpi-pill px-3 py-2 rounded-lg border"
                    :style="{ background: ttcBoxBg, borderColor: ttcBoxBorder }"
                  >
                    <div class="text-caption font-weight-bold" :style="{ color: accentColor }">
                      {{ $t('total_ttc') }}
                    </div>
                    <div class="text-h6 font-weight-black fnm-currency-num" :style="{ color: accentColor }">
                      {{ main.formatDisplayNumber(totalTtc) }} {{ main.currency }}
                    </div>
                  </div>
                </div>
              </v-col>

              <v-col cols="12" md="5" class="d-flex flex-wrap align-center justify-md-end ga-2 mt-2 mt-md-0">
                <v-text-field
                  :model-value="effectiveTvaRate"
                  @update:model-value="onTvaRateInput"
                  :label="$t('tva_rate')"
                  type="number"
                  min="0"
                  max="100"
                  step="0.5"
                  suffix="%"
                  variant="outlined"
                  density="compact"
                  rounded
                  :color="accentColor"
                  :clearable="tvaOverridden"
                  hide-details
                  style="max-width: 145px;"
                  @click:clear="resetTvaRate"
                ></v-text-field>
              </v-col>
            </v-row>
          </div>
        </template>
      </v-card-text>

      <v-divider></v-divider>

      <v-card-actions class="pa-4 px-5 d-flex flex-wrap align-center justify-space-between ga-2">
        <div class="text-caption text-medium-emphasis">
          <span v-if="effectiveTvaRate === 0">{{ $t('sp_invoice_ht_equals_ttc') }}</span>
        </div>

        <div class="d-flex align-center ga-3">
          <v-btn variant="tonal" color="red-lighten-1" rounded="lg" :disabled="saving" @click="close">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            v-if="canCreateSupplier || canCreateClient"
            :color="accentColor"
            variant="flat"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-content-save"
            :loading="saving"
            :disabled="!canSubmit"
            @click="submitInvoice"
          >
            {{ $t('sp_invoice_save_btn') }}
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import { DatePicker } from 'v-calendar';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplier } from '@/stores/Supplier';
import { useClient } from '@/stores/Client';
import { useCompanySettings } from '@/stores/CompanySettings';
import { fmtDate as fmtYmd } from '@/utils/datePresets.js';

let _rowUidCounter = 1;

function parseYmdToLocalDate(ymd) {
  if (!ymd || typeof ymd !== 'string') return new Date();
  const parts = ymd.slice(0, 10).split('-').map(Number);
  if (parts.length !== 3 || parts.some((n) => !Number.isFinite(n))) return new Date();
  return new Date(parts[0], parts[1] - 1, parts[2]);
}

export default {
  name: 'SparePartInvoiceDialog',
  components: {
    DatePicker,
  },
  props: {
    modelValue: { type: Boolean, default: false },
    sourceMode: {
      type: String,
      default: 'catalog',
      validator: (v) => ['catalog', 'movements'].includes(v),
    },
    selectedRecords: { type: Array, default: () => [] },
    initialKind: {
      type: String,
      default: 'supplier',
      validator: (v) => ['supplier', 'client'].includes(v),
    },
  },
  emits: ['update:modelValue', 'created'],
  data() {
    return {
      invoiceKind: 'supplier',
      form: {
        partnerId: null,
        dateObj: new Date(),
        type_invoice: 'local',
        trackingNumbers: [],
        record_stock_movement: false,
      },
      exportForm: {
        incoterm: '',
        currency: '',
        destination_company: '',
        destination_country: '',
        shipment_country: '',
      },
      showExportDetails: false,
      lineItems: [],
      tvaOverridden: false,
      customTvaRate: null,
      trackingSearchInput: '',
      checkingTracking: false,
      trackingError: '',
      formError: '',
      saving: false,
      _trackingReqSeq: 0,
      _validatedTrackings: new Set(),
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    supplierStore() { return useSupplier(); },
    clientStore() { return useClient(); },
    companySettingsStore() { return useCompanySettings(); },

    canCreateSupplier() {
      return this.auth.hasPermission('supplier_invoices.create');
    },
    canCreateClient() {
      return this.auth.hasPermission('client_invoices.create');
    },
    accentColor() {
      return this.invoiceKind === 'supplier' ? '#E65100' : '#00838F';
    },
    heroGradient() {
      return this.invoiceKind === 'supplier'
        ? 'linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%)'
        : 'linear-gradient(135deg, #006064 0%, #00838F 40%, #26C6DA 100%)';
    },
    heroIcon() {
      return this.invoiceKind === 'supplier'
        ? 'mdi-file-document-plus-outline'
        : 'mdi-receipt-text-plus-outline';
    },
    datePickerColor() {
      return this.invoiceKind === 'supplier' ? 'orange' : 'cyan';
    },
    stockToggleBorderColor() {
      return this.invoiceKind === 'supplier'
        ? 'rgba(230, 81, 0, 0.25)'
        : 'rgba(0, 131, 143, 0.25)';
    },
    ttcBoxBg() {
      return this.invoiceKind === 'supplier'
        ? 'rgba(230, 81, 0, 0.08)'
        : 'rgba(0, 131, 143, 0.08)';
    },
    ttcBoxBorder() {
      return this.invoiceKind === 'supplier'
        ? 'rgba(230, 81, 0, 0.28)'
        : 'rgba(0, 131, 143, 0.28)';
    },
    loadingPartners() {
      return this.invoiceKind === 'supplier'
        ? Boolean(this.supplierStore.loading)
        : Boolean(this.clientStore.loading);
    },
    partnerList() {
      return this.invoiceKind === 'supplier'
        ? (this.supplierStore.list || [])
        : (this.clientStore.list || []);
    },
    partnerOptions() {
      return this.partnerList.map((p) => ({
        title: p.name || `#${p.id}`,
        value: Number(p.id),
        delay: p.payment_delay_days !== null && p.payment_delay_days !== undefined && p.payment_delay_days !== ''
          ? Number(p.payment_delay_days)
          : null,
      }));
    },
    selectedPartnerObj() {
      if (!this.form.partnerId) return null;
      return this.partnerList.find((p) => Number(p.id) === Number(this.form.partnerId)) || null;
    },
    partnerDelayDays() {
      const val = this.selectedPartnerObj?.payment_delay_days;
      return val !== null && val !== undefined && val !== '' ? Number(val) : null;
    },
    invoiceDateYmd() {
      return fmtYmd(this.form.dateObj) || fmtYmd(new Date());
    },
    computedDueDate() {
      if (this.partnerDelayDays === null) return null;
      const base = parseYmdToLocalDate(this.invoiceDateYmd);
      if (Number.isNaN(base.getTime())) return null;
      base.setDate(base.getDate() + this.partnerDelayDays);
      return fmtYmd(base);
    },
    invoiceTypeOptions() {
      return [
        { title: this.$t('local'), value: 'local' },
        { title: this.$t('export_type'), value: 'export' },
      ];
    },
    eligibleMovements() {
      if (this.sourceMode !== 'movements') return [];
      const fk = this.invoiceKind === 'supplier' ? 'supplier_invoice_id' : 'client_invoice_id';
      return (this.selectedRecords || []).filter((m) => m && !m[fk]);
    },
    excludedMovements() {
      if (this.sourceMode !== 'movements') return [];
      const fk = this.invoiceKind === 'supplier' ? 'supplier_invoice_id' : 'client_invoice_id';
      return (this.selectedRecords || []).filter((m) => m && Boolean(m[fk]));
    },
    fiscalContext() {
      return this.companySettingsStore.fiscalContext || {
        applies_tva: false,
        default_tva_rate: 0,
        badge_label: '0% TVA',
      };
    },
    fiscalBadgeLabel() {
      return this.companySettingsStore.tvaBadgeLabel || this.fiscalContext.badge_label || '0% TVA';
    },
    autoTvaRate() {
      if (this.form.type_invoice === 'export') return 0;
      if (!this.fiscalContext.applies_tva) return 0;
      return Number(this.fiscalContext.default_tva_rate || 0);
    },
    effectiveTvaRate() {
      if (this.tvaOverridden && this.customTvaRate !== null && Number.isFinite(Number(this.customTvaRate))) {
        return Math.max(0, Math.min(100, Number(this.customTvaRate)));
      }
      return this.autoTvaRate;
    },
    subtotalHt() {
      const sum = (this.lineItems || []).reduce((acc, row) => acc + this.computeLineTotal(row), 0);
      return Math.round(sum * 100) / 100;
    },
    tvaAmount() {
      return Math.round(this.subtotalHt * (this.effectiveTvaRate / 100) * 100) / 100;
    },
    totalTtc() {
      return Math.round((this.subtotalHt + this.tvaAmount) * 100) / 100;
    },
    hasStockOverflow() {
      if (this.sourceMode !== 'catalog' || this.invoiceKind !== 'client' || !this.form.record_stock_movement) {
        return false;
      }
      return this.lineItems.some((row) => this.isRowStockExceeded(row));
    },
    hasInvalidRows() {
      if (!this.lineItems.length) return true;
      return this.lineItems.some((row) => {
        const des = String(row.designation || '').trim();
        const qty = Number(row.quantity || 0);
        const price = Number(row.unit_price ?? 0);
        if (!des || !Number.isFinite(qty) || qty <= 0 || !Number.isFinite(price) || price < 0) {
          return true;
        }
        if (this.sourceMode === 'movements' && row.max_quantity !== null && qty > row.max_quantity) {
          return true;
        }
        return false;
      });
    },
    canSubmit() {
      if (this.saving || this.checkingTracking) return false;
      if (this.invoiceKind === 'supplier' && !this.canCreateSupplier) return false;
      if (this.invoiceKind === 'client' && !this.canCreateClient) return false;
      if (this.sourceMode === 'movements' && this.eligibleMovements.length === 0) return false;
      if (!this.form.partnerId) return false;
      if (!this.form.trackingNumbers.length) return false;
      if (this.trackingError) return false;
      if (this.hasInvalidRows || this.hasStockOverflow) return false;
      return true;
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.initializeDialog();
      }
    },
  },
  methods: {
    onDialogUpdate(val) {
      if (!val && !this.saving) {
        this.$emit('update:modelValue', false);
      }
    },
    close() {
      if (this.saving) return;
      this.$emit('update:modelValue', false);
    },
    formatRate(r) {
      const n = Number(r || 0);
      return n % 1 === 0 ? String(n) : n.toFixed(2);
    },
    computeLineTotal(row) {
      const qty = Number(row?.quantity || 0);
      const price = Number(row?.unit_price || 0);
      if (!Number.isFinite(qty) || !Number.isFinite(price)) return 0;
      return Math.round(qty * price * 100) / 100;
    },
    rowMaxQuantity(row) {
      if (this.sourceMode === 'movements' && row.max_quantity !== null) {
        return row.max_quantity;
      }
      if (this.sourceMode === 'catalog' && this.invoiceKind === 'client' && this.form.record_stock_movement) {
        return Math.max(0, Number(row.current_stock || 0));
      }
      return undefined;
    },
    isRowStockExceeded(row) {
      if (this.sourceMode !== 'catalog' || this.invoiceKind !== 'client' || !this.form.record_stock_movement) {
        return false;
      }
      return Number(row.quantity || 0) > Number(row.current_stock || 0);
    },
    isRowQtyInvalid(row) {
      const qty = Number(row.quantity || 0);
      if (!Number.isFinite(qty) || qty <= 0) return true;
      if (this.sourceMode === 'movements' && row.max_quantity !== null && qty > row.max_quantity) return true;
      if (this.isRowStockExceeded(row)) return true;
      return false;
    },
    async initializeDialog() {
      this.formError = '';
      this.trackingError = '';
      this.trackingSearchInput = '';
      this.tvaOverridden = false;
      this.customTvaRate = null;
      this.showExportDetails = false;
      this._validatedTrackings = new Set();

      if (this.initialKind === 'client' && this.canCreateClient) {
        this.invoiceKind = 'client';
      } else if (this.initialKind === 'supplier' && this.canCreateSupplier) {
        this.invoiceKind = 'supplier';
      } else if (this.canCreateSupplier) {
        this.invoiceKind = 'supplier';
      } else if (this.canCreateClient) {
        this.invoiceKind = 'client';
      }

      this.form = {
        partnerId: null,
        dateObj: new Date(),
        type_invoice: 'local',
        trackingNumbers: [],
        record_stock_movement: false,
      };
      this.exportForm = {
        incoterm: '',
        currency: '',
        destination_company: '',
        destination_country: '',
        shipment_country: '',
      };

      await Promise.allSettled([
        this.ensurePartnersLoaded(),
        this.ensureCompanyFiscalSettings(),
      ]);

      this.buildLineItemsAndPartner();
      await this.fetchNextTrackingNumber();
    },
    async ensurePartnersLoaded() {
      const tasks = [];
      if (this.invoiceKind === 'supplier' && (!this.supplierStore.list || this.supplierStore.list.length === 0)) {
        tasks.push(this.supplierStore.fetchSuppliers());
      }
      if (this.invoiceKind === 'client' && (!this.clientStore.list || this.clientStore.list.length === 0)) {
        tasks.push(this.clientStore.fetchClients());
      }
      if (tasks.length) {
        await Promise.allSettled(tasks);
      }
    },
    async ensureCompanyFiscalSettings() {
      const hasSettings =
        Boolean(this.companySettingsStore.fiscalContextData) ||
        Object.keys(this.companySettingsStore.settings || {}).length > 0;
      if (!hasSettings) {
        await this.companySettingsStore.fetchSettings();
      }
    },
    buildLineItemsAndPartner() {
      const records = this.sourceMode === 'movements'
        ? this.eligibleMovements
        : (this.selectedRecords || []);

      if (this.sourceMode === 'movements') {
        this.lineItems = records.map((m) => {
          const qty = Math.abs(Number(m.quantity_delta || 0)) || 1;
          const unitPrice = Number(m.unit_cost ?? m.spare_part?.unit_price ?? 0);
          return {
            uid: _rowUidCounter++,
            spare_part_id: m.spare_part_id || m.spare_part?.id || null,
            spare_part_movement_id: Number(m.id),
            sku: m.spare_part?.reference || '',
            movement_ref: m.reference || `#${m.id}`,
            date: m.date ? String(m.date).slice(0, 10) : this.invoiceDateYmd,
            designation: m.spare_part?.name || `${this.$t('spare_part')} #${m.spare_part_id}`,
            quantity: qty,
            max_quantity: qty,
            current_stock: Number(m.spare_part?.current_stock ?? 0),
            unit: m.spare_part?.unit || 'pcs',
            unit_price: Number.isFinite(unitPrice) ? unitPrice : 0,
            notes: m.notes || m.reason || '',
          };
        });
      } else {
        this.lineItems = records.map((p) => {
          const unitPrice = Number(p.unit_price || 0);
          return {
            uid: _rowUidCounter++,
            spare_part_id: Number(p.id),
            spare_part_movement_id: null,
            sku: p.reference || '',
            movement_ref: '',
            date: this.invoiceDateYmd,
            designation: p.name || p.reference || `#${p.id}`,
            quantity: 1,
            max_quantity: null,
            current_stock: Number(p.current_stock ?? 0),
            unit: p.unit || 'pcs',
            unit_price: Number.isFinite(unitPrice) ? unitPrice : 0,
            notes: '',
          };
        });
      }

      // Preselect partner when all selected/eligible records share the same supplier_id (or client_id)
      if (this.invoiceKind === 'supplier') {
        const supplierIds = records
          .map((r) => r?.supplier_id ?? r?.spare_part?.supplier_id ?? null)
          .filter((id) => id !== null && id !== undefined && id !== '');
        const unique = [...new Set(supplierIds.map(Number))];
        if (unique.length === 1 && records.length > 0 && supplierIds.length === records.length) {
          this.form.partnerId = unique[0];
        } else if (unique.length === 1 && !this.form.partnerId) {
          this.form.partnerId = unique[0];
        } else {
          this.form.partnerId = null;
        }
      } else {
        const clientIds = records
          .map((r) => r?.client_id ?? null)
          .filter((id) => id !== null && id !== undefined && id !== '');
        const unique = [...new Set(clientIds.map(Number))];
        this.form.partnerId = unique.length === 1 && clientIds.length === records.length ? unique[0] : null;
      }
    },
    removeRow(idx) {
      if (this.lineItems.length <= 1) return;
      this.lineItems.splice(idx, 1);
    },
    async onKindChanged() {
      this.formError = '';
      this.trackingError = '';
      this.form.trackingNumbers = [];
      this._validatedTrackings = new Set();
      this.form.partnerId = null;
      if (this.invoiceKind === 'supplier') {
        this.showExportDetails = false;
      }
      await this.ensurePartnersLoaded();
      this.buildLineItemsAndPartner();
      await this.fetchNextTrackingNumber();
    },
    async onDateChange() {
      this.trackingError = '';
      await this.fetchNextTrackingNumber();
    },
    async onTypeInvoiceChange() {
      this.trackingError = '';
      this.form.trackingNumbers = [];
      this._validatedTrackings = new Set();
      await this.fetchNextTrackingNumber();
    },
    getInvoiceYear2() {
      const ymd = this.invoiceDateYmd;
      return ymd ? ymd.slice(2, 4) : String(new Date().getFullYear()).slice(-2);
    },
    formatTrackingToken(raw) {
      let v = String(raw || '').trim();
      if (!v) return '';
      const y = this.getInvoiceYear2();
      const type = this.form.type_invoice || 'local';
      if (type === 'export') {
        if (!v.startsWith(`${y}-E`)) {
          v = `${y}-E${v.replace(/^0+/, '').padStart(3, '0')}`;
        }
      } else {
        if (!v.startsWith(`${y}-`)) {
          v = `${y}-${v.replace(/^0+/, '').padStart(4, '0')}`;
        }
      }
      return v;
    },
    async fetchNextTrackingNumber() {
      const reqId = ++this._trackingReqSeq;
      const endpoint = this.invoiceKind === 'supplier'
        ? '/api/supplier_invoice/next-tracking-number'
        : '/api/client_invoice/next-tracking-number';
      try {
        const res = await axios.get(endpoint, {
          params: {
            type: this.form.type_invoice || 'local',
            date: this.invoiceDateYmd,
          },
        });
        if (reqId !== this._trackingReqSeq) return;
        const nextNum = res.data?.next_tracking_number;
        if (nextNum) {
          this._validatedTrackings = new Set([nextNum]);
          this.form.trackingNumbers = [nextNum];
          this.trackingError = '';
        }
      } catch (err) {
        console.error('[SparePartInvoiceDialog] next-tracking-number failed:', err);
      }
    },
    async validateAndAppendTracking(rawValue) {
      const formatted = this.formatTrackingToken(rawValue);
      if (!formatted) return;

      if (this.form.trackingNumbers.includes(formatted)) {
        this.trackingError = this.$t('sp_invoice_tracking_duplicate', { tracking: formatted });
        return;
      }

      this.checkingTracking = true;
      this.trackingError = '';
      const endpoint = this.invoiceKind === 'supplier'
        ? '/api/supplier_invoice/check-tracking-number'
        : '/api/client_invoice/check-tracking-number';
      try {
        const res = await axios.get(endpoint, {
          params: {
            tracking_number: formatted,
            type_invoice: this.form.type_invoice || 'local',
          },
        });
        if (res.data?.exists) {
          this.trackingError = this.$t('sp_invoice_tracking_duplicate', { tracking: formatted });
        } else {
          this._validatedTrackings.add(formatted);
          this.form.trackingNumbers = [...this.form.trackingNumbers, formatted];
        }
      } catch (err) {
        console.error('[SparePartInvoiceDialog] check-tracking-number failed:', err);
        this._validatedTrackings.add(formatted);
        this.form.trackingNumbers = [...this.form.trackingNumbers, formatted];
      } finally {
        this.checkingTracking = false;
      }
    },
    async onTrackingUpdate(val) {
      if (!Array.isArray(val) || val.length === 0) {
        this.trackingError = '';
        return;
      }
      const alreadyValidated = val.filter((t) => typeof t === 'string' && this._validatedTrackings.has(t));
      const newTokens = val.filter((t) => typeof t === 'string' && !this._validatedTrackings.has(t));
      if (newTokens.length === 0) {
        this.trackingError = '';
        return;
      }
      const latestRaw = newTokens[newTokens.length - 1];
      this.form.trackingNumbers = alreadyValidated;
      this.trackingSearchInput = '';
      await this.validateAndAppendTracking(latestRaw);
    },
    async onTrackingBlur() {
      const pending = String(this.trackingSearchInput || '').trim();
      if (pending) {
        this.trackingSearchInput = '';
        await this.validateAndAppendTracking(pending);
      }
    },
    onTvaRateInput(val) {
      if (val === '' || val === null || val === undefined) {
        this.resetTvaRate();
        return;
      }
      const parsed = Number(val);
      if (Number.isFinite(parsed)) {
        this.tvaOverridden = true;
        this.customTvaRate = Math.max(0, Math.min(100, parsed));
      }
    },
    resetTvaRate() {
      this.tvaOverridden = false;
      this.customTvaRate = null;
    },
    async submitInvoice() {
      this.formError = '';

      if (this.trackingSearchInput && String(this.trackingSearchInput).trim()) {
        await this.onTrackingBlur();
      }
      if (!this.form.partnerId) {
        this.formError = this.$t('sp_invoice_partner_required');
        return;
      }
      if (!this.form.trackingNumbers.length) {
        this.formError = this.$t('sp_invoice_tracking_required');
        return;
      }
      if (!this.canSubmit) return;

      this.saving = true;
      const isSupplier = this.invoiceKind === 'supplier';
      const endpoint = isSupplier ? '/api/supplier_invoice' : '/api/client_invoice';
      const dateStr = this.invoiceDateYmd;

      const movementIds = this.sourceMode === 'movements'
        ? this.lineItems.map((i) => i.spare_part_movement_id).filter(Boolean)
        : [];

      const payload = {
        date: dateStr,
        type_invoice: this.form.type_invoice || 'local',
        tracking_numbers: [...this.form.trackingNumbers],
        [isSupplier ? 'supplier_id' : 'client_id']: Number(this.form.partnerId),
        due_date: this.computedDueDate || null,
        payment_delay_days: this.partnerDelayDays,
        spare_part_movement_ids: movementIds,
        spare_part_items: this.lineItems.map((row) => ({
          spare_part_id: row.spare_part_id || null,
          spare_part_movement_id: row.spare_part_movement_id || null,
          date: row.date || dateStr,
          reference: row.movement_ref || row.sku || null,
          part_reference: row.sku || null,
          designation: String(row.designation || '').trim(),
          unit: row.unit || 'pcs',
          quantity: Number(row.quantity || 0),
          unit_price: Number(row.unit_price || 0),
          notes: row.notes || null,
        })),
        record_stock_movement: this.sourceMode === 'catalog' ? Boolean(this.form.record_stock_movement) : false,
      };

      if (this.tvaOverridden) {
        payload.tax_percentage = Number(this.effectiveTvaRate);
        payload.tva_rate = Number(this.effectiveTvaRate);
      }

      if (!isSupplier && this.form.type_invoice === 'export') {
        if (this.exportForm.incoterm) payload.incoterm = this.exportForm.incoterm.trim();
        if (this.exportForm.currency) payload.currency = this.exportForm.currency.trim();
        if (this.exportForm.destination_company) payload.destination_company = this.exportForm.destination_company.trim();
        if (this.exportForm.destination_country) payload.destination_country = this.exportForm.destination_country.trim();
        if (this.exportForm.shipment_country) payload.shipment_country = this.exportForm.shipment_country.trim();
      }

      try {
        const res = await axios.post(endpoint, payload);
        const created = isSupplier
          ? (res.data?.supplier_invoice || res.data)
          : (res.data?.client_invoice || res.data);

        if (created && created.id) {
          mitt.emit('model-changed', {
            model: isSupplier ? 'SupplierInvoice' : 'ClientInvoice',
            action: 'created',
            record_id: Number(created.id),
            record_data: {
              ...created,
              spare_part_movement_ids: created.spare_part_movement_ids || movementIds,
            },
            _local: true,
          });
        }

        this.$emit('created', {
          kind: this.invoiceKind,
          invoice: created,
          movementIds,
          recordStockMovement: Boolean(payload.record_stock_movement),
        });
        this.$emit('update:modelValue', false);
      } catch (err) {
        const errorsObj = err.response?.data?.errors;
        if (errorsObj && typeof errorsObj === 'object') {
          const firstMsg = Object.values(errorsObj).flat()[0];
          this.formError = firstMsg || err.response?.data?.message || this.$t('error_occurred');
        } else {
          this.formError = err.response?.data?.message || this.$t('error_occurred');
        }
      } finally {
        this.saving = false;
      }
    },
  },
};
</script>

<style scoped>
.sp-inv-dialog-card {
  font-family: 'Inter', sans-serif;
}
.sp-inv-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}
.sp-inv-section,
.sp-inv-stock-toggle,
.sp-inv-fiscal-strip {
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
  background: rgba(var(--v-theme-on-surface), 0.015);
}
.sp-inv-table-header {
  background: rgba(var(--v-theme-on-surface), 0.03);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}
.sp-inv-table-scroll {
  overflow-x: auto;
}
.sp-inv-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}
.sp-inv-table th {
  padding: 9px 12px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.35px;
  color: rgba(var(--v-theme-on-surface), 0.65);
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  white-space: nowrap;
}
.sp-inv-table td {
  padding: 8px 10px;
  vertical-align: middle;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}
.sp-inv-table tbody tr:last-child td {
  border-bottom: none;
}
.sp-inv-num-input :deep(input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}
.sp-inv-kpi-pill {
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
  min-width: 130px;
}
</style>
