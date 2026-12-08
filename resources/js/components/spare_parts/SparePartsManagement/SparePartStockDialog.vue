<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="onDialogUpdate"
    max-width="820"
    persistent
    scrollable
  >
    <v-card class="rounded-xl overflow-hidden bg-surface sp-stock-card" elevation="12">
      <!-- Cobalt Hero Header -->
      <div class="sp-stock-hero px-5 py-4 text-white d-flex align-center justify-space-between ga-3">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="sp-stock-hero-icon flex-shrink-0">
            <v-icon size="24" color="white">{{ modeIcon }}</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-truncate">
              {{ modeTitle }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.85;">
              {{ activePart ? `${activePart.reference} — ${activePart.name}` : $t('spare_part_select_part_hint') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-chip
            v-if="activePart"
            size="small"
            color="white"
            variant="outlined"
            class="font-weight-bold fnm-currency-num"
            style="border-color: rgba(255,255,255,0.4);"
          >
            {{ main.formatDisplayNumber(stockBefore) }} {{ activePart.unit || 'pcs' }}
          </v-chip>
          <v-btn icon variant="text" color="white" size="small" @click="close">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>
      </div>

      <v-divider></v-divider>

      <v-card-text class="pa-4 pa-sm-5">
        <!-- Mode Switcher (RBAC Gated) -->
        <div v-if="allowedModes.length > 0" class="mb-4 overflow-x-auto">
          <SegmentedPillToggle
            v-model="mode"
            :items="allowedModes"
            color="#2563EB"
            size="small"
            block
          />
        </div>

        <v-alert
          v-if="allowedModes.length === 0"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="lg"
          class="mb-4"
        >
          {{ $t('spare_part_no_movement_permission') }}
        </v-alert>

        <v-alert
          v-if="formError"
          type="error"
          variant="tonal"
          density="compact"
          rounded="lg"
          closable
          class="mb-4"
          @click:close="formError = ''"
        >
          {{ formError }}
        </v-alert>

        <!-- Part Selector (when opened without a locked part or from toolbar) -->
        <div v-if="!part" class="mb-4">
          <v-autocomplete
            v-model="selectedPartId"
            :items="partSelectOptions"
            item-title="title"
            item-value="value"
            :label="$t('spare_part_select_part') + ' *'"
            prepend-inner-icon="mdi-tools"
            variant="outlined"
            rounded
            density="compact"
            color="#2563EB"
            hide-details="auto"
          >
            <template #item="{ props, item }">
              <v-list-item v-bind="props" :title="item.raw.title" :subtitle="item.raw.subtitle">
                <template #append>
                  <v-chip
                    size="x-small"
                    :color="item.raw.stock_status === 'out_of_stock' ? 'error' : (item.raw.stock_status === 'low_stock' ? 'warning' : 'success')"
                    variant="tonal"
                    class="font-weight-bold fnm-currency-num"
                  >
                    {{ main.formatDisplayNumber(item.raw.current_stock) }} {{ item.raw.unit }}
                  </v-chip>
                </template>
              </v-list-item>
            </template>
          </v-autocomplete>
        </div>

        <!-- Selected Part Info Strip & Live Before -> After Projected Stock Indicator -->
        <div v-if="activePart" class="sp-projection-card rounded-xl border pa-3 pa-sm-4 mb-4">
          <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3">
            <div class="d-flex align-center ga-2 min-w-0">
              <v-chip size="x-small" color="#2563EB" variant="flat" class="text-white font-weight-bold fnm-currency-num">
                {{ activePart.reference }}
              </v-chip>
              <span class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate">
                {{ activePart.name }}
              </span>
              <v-chip v-if="activePart.bin_location" size="x-small" variant="tonal" color="#2563EB">
                <v-icon start size="12">mdi-map-marker-outline</v-icon>
                {{ activePart.bin_location }}
              </v-chip>
            </div>

            <div class="d-flex align-center ga-2">
              <v-chip size="x-small" variant="tonal" color="#2563EB" class="fnm-currency-num">
                {{ $t('spare_part_min_stock') }}: {{ main.formatDisplayNumber(activePart.min_stock) }} {{ unitLabel }}
              </v-chip>
              <v-chip size="x-small" variant="tonal" color="success" class="fnm-currency-num font-weight-bold">
                {{ main.formatDisplayNumber(effectiveUnitCost) }} {{ main.currency }} / {{ unitLabel }}
              </v-chip>
            </div>
          </div>

          <!-- Before -> After Meter -->
          <div class="sp-meter-row d-flex flex-wrap align-center justify-space-between ga-3 pa-3 rounded-lg">
            <div class="d-flex align-center ga-3 flex-wrap">
              <div>
                <div class="text-caption text-medium-emphasis">{{ $t('spare_part_stock_before') }}</div>
                <div class="text-h6 font-weight-bold fnm-currency-num text-high-emphasis">
                  {{ main.formatDisplayNumber(stockBefore) }}
                  <span class="text-caption font-weight-medium">{{ unitLabel }}</span>
                </div>
              </div>

              <v-icon color="#2563EB" size="22">mdi-arrow-right-bold</v-icon>

              <div>
                <div class="text-caption text-medium-emphasis">{{ $t('spare_part_movement_delta') }}</div>
                <v-chip
                  size="small"
                  :color="projectedDelta > 0 ? 'success' : (projectedDelta < 0 ? (isInsufficientStock ? 'error' : '#2563EB') : 'warning')"
                  variant="tonal"
                  class="font-weight-bold fnm-currency-num"
                >
                  {{ projectedDelta > 0 ? '+' : '' }}{{ main.formatDisplayNumber(projectedDelta) }} {{ unitLabel }}
                </v-chip>
              </div>

              <v-icon color="#2563EB" size="22">mdi-arrow-right-bold</v-icon>

              <div>
                <div class="text-caption text-medium-emphasis">{{ $t('spare_part_stock_after') }}</div>
                <div
                  class="text-h6 font-weight-black fnm-currency-num"
                  :class="isInsufficientStock || projectedAfter < 0 ? 'text-error' : (projectedStatus === 'low_stock' ? 'text-warning' : (projectedStatus === 'out_of_stock' ? 'text-error' : 'text-success'))"
                >
                  {{ main.formatDisplayNumber(projectedAfter) }}
                  <span class="text-caption font-weight-medium">{{ unitLabel }}</span>
                </div>
              </div>
            </div>

            <div class="d-flex flex-column align-end ga-1">
              <v-chip
                size="small"
                :color="projectedBadgeColor"
                variant="flat"
                class="font-weight-bold"
              >
                <v-icon start size="14">{{ projectedBadgeIcon }}</v-icon>
                {{ projectedBadgeLabel }}
              </v-chip>
              <span class="text-caption text-medium-emphasis fnm-currency-num">
                {{ $t('spare_part_movement_value') }}:
                <strong class="text-high-emphasis">{{ main.formatDisplayNumber(projectedTotalCost) }} {{ main.currency }}</strong>
              </span>
            </div>
          </div>

          <!-- Insufficient stock / zero-delta warnings -->
          <v-alert
            v-if="isInsufficientStock"
            type="error"
            variant="tonal"
            density="compact"
            rounded="lg"
            class="mt-3"
          >
            {{ $t('spare_part_insufficient_stock_error', { available: main.formatDisplayNumber(stockBefore), unit: unitLabel }) }}
          </v-alert>
          <v-alert
            v-else-if="mode === 'stock_out' && projectedStatus === 'low_stock' && projectedQty > 0"
            type="warning"
            variant="tonal"
            density="compact"
            rounded="lg"
            class="mt-3"
          >
            {{ $t('spare_part_will_trigger_low_stock') }}
          </v-alert>
        </div>

        <!-- Movement Form -->
        <v-form v-if="activePart && allowedModes.length > 0" ref="stockForm" @submit.prevent="submit">
          <v-row dense>
            <!-- Adjustment method toggle -->
            <v-col v-if="mode === 'adjustment'" cols="12" class="mb-2">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 pa-2 px-3 rounded-lg border">
                <span class="text-caption font-weight-bold text-high-emphasis">
                  {{ $t('spare_part_adjust_method') }}
                </span>
                <SegmentedPillToggle
                  v-model="adjustMethod"
                  :items="[
                    { value: 'new_stock', label: $t('spare_part_adjust_physical_count'), icon: 'mdi-counter' },
                    { value: 'delta', label: $t('spare_part_adjust_delta'), icon: 'mdi-plus-minus-variant' },
                  ]"
                  color="#2563EB"
                  size="x-small"
                />
              </div>
            </v-col>

            <!-- Quantity or New Stock -->
            <v-col v-if="mode !== 'adjustment' || adjustMethod === 'delta'" cols="12" sm="4">
              <v-text-field
                v-model.number="form.quantity"
                type="number"
                min="0.01"
                step="0.01"
                :max="mode === 'stock_out' ? stockBefore : undefined"
                :label="quantityFieldLabel + ' *'"
                :suffix="unitLabel"
                prepend-inner-icon="mdi-numeric"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                :error-messages="fieldErrors.quantity"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>

            <v-col v-if="mode === 'adjustment' && adjustMethod === 'delta'" cols="12" sm="4">
              <v-select
                v-model="form.direction"
                :items="[
                  { value: 'increase', title: $t('spare_part_adjust_increase') },
                  { value: 'decrease', title: $t('spare_part_adjust_decrease') },
                ]"
                item-title="title"
                item-value="value"
                :label="$t('spare_part_adjust_direction')"
                prepend-inner-icon="mdi-swap-vertical"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              ></v-select>
            </v-col>

            <v-col v-if="mode === 'adjustment' && adjustMethod === 'new_stock'" cols="12" sm="4">
              <v-text-field
                v-model.number="form.new_stock"
                type="number"
                min="0"
                step="0.01"
                :label="$t('spare_part_new_physical_stock') + ' *'"
                :suffix="unitLabel"
                prepend-inner-icon="mdi-counter"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                :error-messages="fieldErrors.new_stock"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>

            <v-col cols="12" sm="4">
              <v-text-field
                v-model="form.date"
                type="date"
                :label="$t('date')"
                prepend-inner-icon="mdi-calendar"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                :error-messages="fieldErrors.date"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>

            <v-col cols="12" sm="4">
              <v-text-field
                v-model="form.reference"
                :label="$t('spare_part_voucher_ref')"
                :placeholder="autoVoucherHint"
                prepend-inner-icon="mdi-pound"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                :error-messages="fieldErrors.reference"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>

            <!-- Stock-In specific: Supplier + Unit Cost + Update Price Switch -->
            <template v-if="mode === 'stock_in'">
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model.number="form.unit_cost"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="$t('spare_part_unit_cost')"
                  :suffix="main.currency"
                  prepend-inner-icon="mdi-cash"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-autocomplete
                  v-model="form.supplier_id"
                  :items="supplierOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('supplier')"
                  prepend-inner-icon="mdi-truck-delivery-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  hide-details="auto"
                  class="mb-2"
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="4" class="d-flex align-center">
                <v-switch
                  v-model="form.update_unit_price"
                  :label="$t('spare_part_update_catalog_price')"
                  color="#2563EB"
                  density="compact"
                  inset
                  hide-details
                  class="mb-2"
                ></v-switch>
              </v-col>
            </template>

            <!-- Stock-Out & Return specific: Machine, Section, Workforce Technician, Recipient, Work Order -->
            <template v-if="mode === 'stock_out' || mode === 'return'">
              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.machine_name"
                  :label="$t('spare_part_machine_equipment')"
                  :placeholder="activePart.machine_compatibility || 'Tunnel IQF-1, Compresseur...'"
                  prepend-inner-icon="mdi-engine-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="6">
                <v-autocomplete
                  v-model="form.section_id"
                  :items="sectionOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('section')"
                  prepend-inner-icon="mdi-sitemap-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  hide-details="auto"
                  class="mb-2"
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="6">
                <v-autocomplete
                  v-model="form.workforce_id"
                  :items="workforceOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('spare_part_technician')"
                  prepend-inner-icon="mdi-account-hard-hat-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  hide-details="auto"
                  class="mb-2"
                  @update:model-value="onWorkforceChange"
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.recipient_name"
                  :label="$t('spare_part_recipient_name')"
                  prepend-inner-icon="mdi-account-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="5">
                <v-text-field
                  v-model="form.work_order_ref"
                  :label="$t('spare_part_work_order_ref')"
                  placeholder="OT-2026-001"
                  prepend-inner-icon="mdi-clipboard-text-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>
            </template>

            <v-col :cols="12" :sm="(mode === 'stock_out' || mode === 'return') ? 7 : 12">
              <v-text-field
                v-model="form.reason"
                :label="$t('spare_part_reason')"
                prepend-inner-icon="mdi-comment-text-outline"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                hide-details="auto"
                class="mb-2"
              ></v-text-field>
            </v-col>

            <v-col cols="12">
              <v-textarea
                v-model="form.notes"
                :label="$t('notes')"
                prepend-inner-icon="mdi-note-text-outline"
                variant="outlined"
                rounded
                density="compact"
                color="#2563EB"
                rows="2"
                auto-grow
                hide-details="auto"
              ></v-textarea>
            </v-col>
          </v-row>
        </v-form>
      </v-card-text>

      <v-divider></v-divider>

      <v-card-actions class="pa-4 px-5 d-flex align-center justify-end ga-3">
        <v-btn
          variant="tonal"
          color="red-lighten-1"
          rounded="lg"
          :disabled="saving"
          @click="close"
        >
          {{ $t('cancel') }}
        </v-btn>
        <v-btn
          :color="submitBtnColor"
          variant="flat"
          rounded="lg"
          class="text-white font-weight-bold px-5"
          :loading="saving"
          :disabled="!canSubmit"
          :prepend-icon="modeIcon"
          @click="submit"
        >
          {{ submitBtnLabel }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import mitt from '@/plugins/mitt.js';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSparePart } from '@/stores/SparePart';
import { useSupplier } from '@/stores/Supplier';
import { useSection } from '@/stores/Section';
import { useWorkforce } from '@/stores/Workforce';

export default {
  name: 'SparePartStockDialog',
  components: { SegmentedPillToggle },
  props: {
    modelValue: { type: Boolean, default: false },
    part: { type: Object, default: null },
    initialMode: { type: String, default: 'stock_out' },
    partsList: { type: Array, default: () => [] },
  },
  emits: ['update:modelValue', 'completed'],
  data() {
    return {
      mode: 'stock_out',
      selectedPartId: null,
      adjustMethod: 'new_stock',
      saving: false,
      formError: '',
      fieldErrors: {},
      form: this.createDefaultForm(),
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    spareStore() { return useSparePart(); },
    supplierStore() { return useSupplier(); },
    sectionStore() { return useSection(); },
    workforceStore() { return useWorkforce(); },

    canStockIn() { return this.auth.hasPermission('spare_parts.stock_in'); },
    canStockOut() { return this.auth.hasPermission('spare_parts.stock_out'); },
    canAdjust() {
      return this.auth.hasPermission('spare_parts.edit')
        || this.canStockIn
        || this.canStockOut;
    },
    allowedModes() {
      const items = [];
      if (this.canStockOut) {
        items.push({ value: 'stock_out', label: this.$t('spare_part_mode_stock_out'), icon: 'mdi-export' });
      }
      if (this.canStockIn) {
        items.push({ value: 'stock_in', label: this.$t('spare_part_mode_stock_in'), icon: 'mdi-package-variant-plus' });
      }
      if (this.canAdjust) {
        items.push({ value: 'return', label: this.$t('spare_part_mode_return'), icon: 'mdi-keyboard-return' });
        items.push({ value: 'adjustment', label: this.$t('spare_part_mode_adjustment'), icon: 'mdi-tune-vertical' });
      }
      return items;
    },
    resolvedPartsSource() {
      return (this.partsList && this.partsList.length) ? this.partsList : this.spareStore.list;
    },
    activePart() {
      if (this.part && this.part.id) {
        return this.spareStore.getPartById(this.part.id) || this.part;
      }
      if (this.selectedPartId) {
        return this.resolvedPartsSource.find(p => Number(p.id) === Number(this.selectedPartId)) || null;
      }
      return null;
    },
    partSelectOptions() {
      return (this.resolvedPartsSource || []).map(p => ({
        title: `${p.reference} — ${p.name}`,
        subtitle: [p.brand, p.bin_location, p.warehouse?.name].filter(Boolean).join(' • '),
        value: p.id,
        current_stock: p.current_stock,
        unit: p.unit || 'pcs',
        stock_status: p.stock_status,
      }));
    },
    supplierOptions() {
      return (this.supplierStore.list || []).map(s => ({ title: s.name, value: s.id }));
    },
    sectionOptions() {
      return (this.sectionStore.list || []).map(s => ({ title: s.name, value: s.id }));
    },
    workforceOptions() {
      return (this.workforceStore.list || []).map(w => ({
        title: w.matricule ? `${w.full_name} (${w.matricule})` : w.full_name,
        value: w.id,
        full_name: w.full_name,
      }));
    },
    unitLabel() {
      return this.activePart?.unit || 'pcs';
    },
    stockBefore() {
      return Number(this.activePart?.current_stock || 0);
    },
    projectedDelta() {
      if (!this.activePart) return 0;
      if (this.mode === 'adjustment') {
        if (this.adjustMethod === 'new_stock') {
          const ns = Number(this.form.new_stock);
          return Number.isFinite(ns) ? Math.round((ns - this.stockBefore) * 100) / 100 : 0;
        }
        const q = Math.max(0, Number(this.form.quantity || 0));
        return this.form.direction === 'decrease' ? -q : q;
      }
      const q = Math.max(0, Number(this.form.quantity || 0));
      return this.mode === 'stock_out' ? -q : q;
    },
    projectedQty() {
      return Math.abs(this.projectedDelta);
    },
    projectedAfter() {
      return Math.round((this.stockBefore + this.projectedDelta) * 100) / 100;
    },
    isInsufficientStock() {
      if (!this.activePart) return false;
      if (this.mode === 'stock_out') {
        return Number(this.form.quantity || 0) > this.stockBefore;
      }
      if (this.mode === 'adjustment' && this.projectedAfter < 0) {
        return true;
      }
      return false;
    },
    projectedStatus() {
      if (this.isInsufficientStock || this.projectedAfter < 0) return 'insufficient';
      const min = Number(this.activePart?.min_stock || 0);
      if (this.projectedAfter <= 0) return 'out_of_stock';
      if (min > 0 && this.projectedAfter <= min) return 'low_stock';
      return 'in_stock';
    },
    projectedBadgeColor() {
      if (this.projectedStatus === 'insufficient' || this.projectedStatus === 'out_of_stock') return 'error';
      if (this.projectedStatus === 'low_stock') return 'warning';
      return 'success';
    },
    projectedBadgeIcon() {
      if (this.projectedStatus === 'insufficient' || this.projectedStatus === 'out_of_stock') return 'mdi-alert-circle';
      if (this.projectedStatus === 'low_stock') return 'mdi-alert-outline';
      return 'mdi-check-circle';
    },
    projectedBadgeLabel() {
      if (this.projectedStatus === 'insufficient') return this.$t('spare_part_insufficient_stock_badge');
      return this.$t(`spare_part_status_${this.projectedStatus}`);
    },
    effectiveUnitCost() {
      if (this.mode === 'stock_in' && this.form.unit_cost !== null && this.form.unit_cost !== '' && Number.isFinite(Number(this.form.unit_cost))) {
        return Math.max(0, Number(this.form.unit_cost));
      }
      return Number(this.activePart?.unit_price || 0);
    },
    projectedTotalCost() {
      return Math.round(this.projectedQty * this.effectiveUnitCost * 100) / 100;
    },
    modeIcon() {
      if (this.mode === 'stock_in') return 'mdi-package-variant-plus';
      if (this.mode === 'return') return 'mdi-keyboard-return';
      if (this.mode === 'adjustment') return 'mdi-tune-vertical';
      return 'mdi-export';
    },
    modeTitle() {
      return this.$t(`spare_part_dialog_title_${this.mode}`);
    },
    quantityFieldLabel() {
      if (this.mode === 'stock_out') return this.$t('spare_part_issue_qty');
      if (this.mode === 'stock_in') return this.$t('spare_part_restock_qty');
      if (this.mode === 'return') return this.$t('spare_part_return_qty');
      return this.$t('quantity');
    },
    autoVoucherHint() {
      const year = new Date().getFullYear();
      const map = { stock_in: 'BE', stock_out: 'BS', return: 'BR', adjustment: 'BA' };
      return `${map[this.mode] || 'BM'}-${year}-0001`;
    },
    submitBtnColor() {
      if (this.mode === 'stock_in') return 'success';
      if (this.mode === 'return') return 'warning';
      return '#2563EB';
    },
    submitBtnLabel() {
      if (this.mode === 'stock_out') return this.$t('spare_part_confirm_stock_out');
      if (this.mode === 'stock_in') return this.$t('spare_part_confirm_stock_in');
      if (this.mode === 'return') return this.$t('spare_part_confirm_return');
      return this.$t('spare_part_confirm_adjustment');
    },
    canSubmit() {
      if (!this.activePart || this.allowedModes.length === 0 || this.saving) return false;
      if (this.isInsufficientStock || this.projectedAfter < 0) return false;
      if (this.mode === 'adjustment') {
        if (this.adjustMethod === 'new_stock') {
          const ns = Number(this.form.new_stock);
          return Number.isFinite(ns) && ns >= 0 && Math.abs(ns - this.stockBefore) >= 0.0001;
        }
        return Number(this.form.quantity || 0) > 0;
      }
      return Number(this.form.quantity || 0) > 0;
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.initDialog();
      }
    },
    activePart(newPart) {
      if (this.modelValue && newPart) {
        this.prefillFromPart(newPart);
      }
    },
    mode() {
      this.formError = '';
      this.fieldErrors = {};
      if (this.activePart) {
        this.prefillFromPart(this.activePart);
      }
    },
  },
  methods: {
    todayYmd() {
      const d = new Date();
      return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    },
    createDefaultForm() {
      return {
        quantity: 1,
        new_stock: 0,
        direction: 'increase',
        unit_cost: 0,
        update_unit_price: false,
        supplier_id: null,
        section_id: null,
        workforce_id: null,
        recipient_name: '',
        machine_name: '',
        work_order_ref: '',
        date: this.todayYmd(),
        reference: '',
        reason: '',
        notes: '',
      };
    },
    initDialog() {
      this.formError = '';
      this.fieldErrors = {};
      this.adjustMethod = 'new_stock';
      this.selectedPartId = this.part?.id ?? null;

      const allowedValues = this.allowedModes.map(m => m.value);
      if (allowedValues.includes(this.initialMode)) {
        this.mode = this.initialMode;
      } else if (allowedValues.length > 0) {
        this.mode = allowedValues[0];
      }

      this.form = this.createDefaultForm();
      if (this.activePart) {
        this.prefillFromPart(this.activePart);
      }

      this.ensureReferenceData();
    },
    prefillFromPart(part) {
      if (!part) return;
      this.form.unit_cost = Number(part.unit_price || 0);
      this.form.supplier_id = part.supplier_id ?? null;
      this.form.new_stock = Number(part.current_stock || 0);
      if (!this.form.machine_name && part.machine_compatibility) {
        this.form.machine_name = part.machine_compatibility;
      }
    },
    async ensureReferenceData() {
      const tasks = [];
      if (!this.sectionStore.list || this.sectionStore.list.length === 0) {
        tasks.push(this.sectionStore.fetch());
      }
      if (!this.workforceStore.list || this.workforceStore.list.length === 0) {
        tasks.push(this.workforceStore.fetch());
      }
      if (!this.supplierStore.list || this.supplierStore.list.length === 0) {
        tasks.push(this.supplierStore.fetchSuppliers());
      }
      if (tasks.length) {
        await Promise.allSettled(tasks);
      }
    },
    onWorkforceChange(wfId) {
      if (!wfId) return;
      const wf = (this.workforceStore.list || []).find(w => Number(w.id) === Number(wfId));
      if (wf && wf.full_name) {
        this.form.recipient_name = wf.full_name;
      }
    },
    async submit() {
      if (!this.canSubmit) return;
      this.formError = '';
      this.fieldErrors = {};
      this.saving = true;

      try {
        let res = null;
        const partId = this.activePart.id;
        const cleanRef = this.form.reference ? String(this.form.reference).trim() : null;

        if (this.mode === 'stock_in') {
          res = await this.spareStore.stockIn(partId, {
            quantity: Number(this.form.quantity),
            unit_cost: this.form.unit_cost !== null && this.form.unit_cost !== '' ? Number(this.form.unit_cost) : null,
            update_unit_price: Boolean(this.form.update_unit_price),
            supplier_id: this.form.supplier_id || null,
            date: this.form.date || this.todayYmd(),
            reference: cleanRef,
            reason: this.form.reason ? String(this.form.reason).trim() : null,
            notes: this.form.notes ? String(this.form.notes).trim() : null,
          });
        } else if (this.mode === 'stock_out') {
          res = await this.spareStore.stockOut(partId, {
            quantity: Number(this.form.quantity),
            workforce_id: this.form.workforce_id || null,
            section_id: this.form.section_id || null,
            recipient_name: this.form.recipient_name ? String(this.form.recipient_name).trim() : null,
            machine_name: this.form.machine_name ? String(this.form.machine_name).trim() : null,
            work_order_ref: this.form.work_order_ref ? String(this.form.work_order_ref).trim() : null,
            date: this.form.date || this.todayYmd(),
            reference: cleanRef,
            reason: this.form.reason ? String(this.form.reason).trim() : null,
            notes: this.form.notes ? String(this.form.notes).trim() : null,
          });
        } else if (this.mode === 'return') {
          res = await this.spareStore.adjustStock(partId, {
            type: 'return',
            quantity: Number(this.form.quantity),
            workforce_id: this.form.workforce_id || null,
            section_id: this.form.section_id || null,
            recipient_name: this.form.recipient_name ? String(this.form.recipient_name).trim() : null,
            machine_name: this.form.machine_name ? String(this.form.machine_name).trim() : null,
            work_order_ref: this.form.work_order_ref ? String(this.form.work_order_ref).trim() : null,
            date: this.form.date || this.todayYmd(),
            reference: cleanRef,
            reason: this.form.reason ? String(this.form.reason).trim() : null,
            notes: this.form.notes ? String(this.form.notes).trim() : null,
          });
        } else {
          const payload = {
            type: 'adjustment',
            date: this.form.date || this.todayYmd(),
            reference: cleanRef,
            reason: this.form.reason ? String(this.form.reason).trim() : null,
            notes: this.form.notes ? String(this.form.notes).trim() : null,
          };
          if (this.adjustMethod === 'new_stock') {
            payload.new_stock = Number(this.form.new_stock);
          } else {
            payload.quantity = Number(this.form.quantity);
            payload.direction = this.form.direction;
          }
          res = await this.spareStore.adjustStock(partId, payload);
        }

        if (res?.movement?.id) {
          mitt.emit('model-changed', {
            model: 'SparePartMovement',
            action: 'created',
            record_id: Number(res.movement.id),
            record_data: res.movement,
            _local: true,
          });
        }
        if (res?.spare_part?.id) {
          mitt.emit('model-changed', {
            model: 'SparePart',
            action: 'updated',
            record_id: Number(res.spare_part.id),
            record_data: res.spare_part,
            _local: true,
          });
        }

        this.$emit('completed', { ...res, mode: this.mode });
        this.close();
      } catch (err) {
        const data = err.response?.data || {};
        this.fieldErrors = data.errors || {};
        this.formError = data.message || this.$t('error_occurred');
      } finally {
        this.saving = false;
      }
    },
    onDialogUpdate(val) {
      if (!val) this.close();
    },
    close() {
      this.$emit('update:modelValue', false);
    },
  },
};
</script>

<style scoped>
.sp-stock-hero {
  background: linear-gradient(135deg, #1E40AF 0%, #2563EB 40%, #60A5FA 100%);
}
.sp-stock-hero-icon {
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
.sp-projection-card {
  background: rgba(37, 99, 235, 0.04);
  border-color: rgba(37, 99, 235, 0.22) !important;
}
.sp-meter-row {
  background: rgba(var(--v-theme-surface), 0.9);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}
</style>
