<template>
  <v-dialog
    :model-value="modelValue"
    @update:model-value="onDialogUpdate"
    max-width="860"
    persistent
    scrollable
  >
    <v-card class="rounded-xl overflow-hidden bg-surface sp-dialog-card" elevation="12">
      <!-- Cobalt Hero Header -->
      <div class="sp-dialog-hero px-5 py-4 text-white d-flex align-center justify-space-between ga-3">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="sp-dialog-hero-icon flex-shrink-0">
            <v-icon size="24" color="white">{{ isEdit ? 'mdi-pencil-box-outline' : 'mdi-tools' }}</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-truncate">
              {{ isEdit ? $t('spare_part_edit_title') : $t('spare_part_add_title') }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.85;">
              {{ isEdit ? `${part?.reference || ''} — ${part?.name || ''}` : $t('spare_part_form_subtitle') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-chip
            v-if="liveValuation > 0 || Number(form.current_stock || 0) > 0"
            size="small"
            color="white"
            variant="outlined"
            class="font-weight-bold fnm-currency-num"
            style="border-color: rgba(255,255,255,0.4);"
          >
            {{ main.formatDisplayNumber(liveValuation) }} {{ main.currency }}
          </v-chip>
          <v-btn icon variant="text" color="white" size="small" @click="close">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </div>
      </div>

      <v-divider></v-divider>

      <v-card-text class="pa-4 pa-sm-5">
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

        <v-form ref="partForm" @submit.prevent="submit">
          <!-- Section 1: Identification -->
          <div class="sp-form-section rounded-xl border pa-3 pa-sm-4 mb-4">
            <div class="d-flex align-center justify-space-between mb-3 flex-wrap ga-2">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#2563EB">mdi-barcode-scan</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ $t('spare_part_section_identity') }}
                </span>
              </div>
              <v-switch
                v-model="form.is_active"
                :label="form.is_active ? $t('active') : $t('inactive')"
                color="#2563EB"
                density="compact"
                inset
                hide-details
              ></v-switch>
            </div>

            <v-row dense>
              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.reference"
                  :label="$t('spare_part_reference')"
                  :placeholder="nextRefPlaceholder || 'PR-0001'"
                  :hint="!isEdit ? $t('spare_part_auto_ref_hint') : ''"
                  persistent-hint
                  prepend-inner-icon="mdi-pound"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.reference"
                  class="mb-2"
                >
                  <template v-if="!isEdit" #append-inner>
                    <v-tooltip :text="$t('spare_part_generate_ref')" location="top">
                      <template #activator="{ props }">
                        <v-btn
                          v-bind="props"
                          icon
                          size="x-small"
                          variant="text"
                          color="#2563EB"
                          :loading="loadingNextRef"
                          @click.stop="loadNextReference(true)"
                        >
                          <v-icon size="16">mdi-auto-fix</v-icon>
                        </v-btn>
                      </template>
                    </v-tooltip>
                  </template>
                </v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.oem_reference"
                  :label="$t('spare_part_oem_ref')"
                  prepend-inner-icon="mdi-tag-text-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.oem_reference"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.barcode"
                  :label="$t('spare_part_barcode')"
                  prepend-inner-icon="mdi-barcode"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.barcode"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="7">
                <v-text-field
                  v-model="form.name"
                  :label="$t('spare_part_name') + ' *'"
                  prepend-inner-icon="mdi-wrench-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :rules="[v => !!(v && String(v).trim()) || $t('spare_part_name_required')]"
                  :error-messages="fieldErrors.name"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="5">
                <div class="d-flex align-start ga-2 mb-2">
                  <v-autocomplete
                    v-model="form.spare_part_category_id"
                    :items="categoryOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('category')"
                    prepend-inner-icon="mdi-shape-outline"
                    variant="outlined"
                    rounded
                    density="compact"
                    color="#2563EB"
                    clearable
                    :error-messages="fieldErrors.spare_part_category_id"
                    hide-details="auto"
                    class="flex-grow-1"
                  >
                    <template #item="{ props, item }">
                      <v-list-item v-bind="props" :title="item.raw.title">
                        <template #prepend>
                          <v-icon size="18" :color="item.raw.color || '#2563EB'" class="mr-2">
                            {{ item.raw.icon || 'mdi-cog-outline' }}
                          </v-icon>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>

                  <v-tooltip
                    v-if="canCreateCategory"
                    :text="$t('spare_part_quick_add_category')"
                    location="top"
                  >
                    <template #activator="{ props }">
                      <v-btn
                        v-bind="props"
                        icon
                        size="small"
                        :variant="showInlineCategory ? 'flat' : 'tonal'"
                        color="#2563EB"
                        rounded="lg"
                        class="mt-0.5"
                        @click="toggleInlineCategory"
                      >
                        <v-icon size="18">{{ showInlineCategory ? 'mdi-close' : 'mdi-plus' }}</v-icon>
                      </v-btn>
                    </template>
                  </v-tooltip>
                </div>
              </v-col>

              <!-- Quick Inline Category Creation Box -->
              <v-col v-if="showInlineCategory" cols="12">
                <v-expand-transition>
                  <div class="sp-inline-cat rounded-xl pa-3 mb-2">
                    <div class="d-flex align-center justify-space-between mb-2">
                      <div class="d-flex align-center ga-2">
                        <v-icon size="16" color="#2563EB">mdi-shape-plus-outline</v-icon>
                        <span class="text-caption font-weight-bold" style="color: #2563EB;">
                          {{ $t('spare_part_quick_add_category') }}
                        </span>
                      </div>
                    </div>
                    <v-row dense align="center">
                      <v-col cols="12" sm="5">
                        <v-text-field
                          v-model="inlineCat.name"
                          :label="$t('spare_part_category_name') + ' *'"
                          prepend-inner-icon="mdi-tag-outline"
                          variant="outlined"
                          rounded
                          density="compact"
                          color="#2563EB"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="6" sm="3">
                        <v-text-field
                          v-model="inlineCat.code"
                          :label="$t('spare_part_category_code')"
                          placeholder="ROUL"
                          prepend-inner-icon="mdi-identifier"
                          variant="outlined"
                          rounded
                          density="compact"
                          color="#2563EB"
                          hide-details="auto"
                        ></v-text-field>
                      </v-col>
                      <v-col cols="6" sm="4" class="d-flex align-center justify-space-between ga-2">
                        <div class="d-flex align-center ga-1 flex-wrap">
                          <button
                            v-for="swatch in categorySwatches"
                            :key="swatch"
                            type="button"
                            class="sp-color-swatch"
                            :class="{ 'is-selected': inlineCat.color === swatch }"
                            :style="{ backgroundColor: swatch }"
                            @click="inlineCat.color = swatch"
                          ></button>
                        </div>
                        <v-btn
                          color="#2563EB"
                          variant="flat"
                          size="small"
                          rounded="lg"
                          class="text-white font-weight-bold"
                          :loading="savingInlineCat"
                          :disabled="!inlineCat.name || !inlineCat.name.trim()"
                          prepend-icon="mdi-check"
                          @click="saveInlineCategory"
                        >
                          {{ $t('save') }}
                        </v-btn>
                      </v-col>
                    </v-row>
                  </div>
                </v-expand-transition>
              </v-col>

              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.brand"
                  :label="$t('spare_part_brand')"
                  placeholder="SKF, Bosch, Danfoss..."
                  prepend-inner-icon="mdi-factory"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="form.machine_compatibility"
                  :label="$t('spare_part_machine_compatibility')"
                  placeholder="Tunnel IQF-1, Compresseur Mycom..."
                  prepend-inner-icon="mdi-engine-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>
            </v-row>
          </div>

          <!-- Section 2: Storage & Sourcing -->
          <div class="sp-form-section rounded-xl border pa-3 pa-sm-4 mb-4">
            <div class="d-flex align-center ga-2 mb-3">
              <v-icon size="18" color="#2563EB">mdi-warehouse</v-icon>
              <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                {{ $t('spare_part_section_location') }}
              </span>
            </div>

            <v-row dense>
              <v-col cols="12" sm="4">
                <v-autocomplete
                  v-model="form.warehouse_id"
                  :items="warehouseOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('warehouse')"
                  :hint="!hasNoSparePartsWarehouses ? $t('spare_part_warehouse_type_hint') : undefined"
                  :persistent-hint="!hasNoSparePartsWarehouses"
                  prepend-inner-icon="mdi-warehouse"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  clearable
                  :error-messages="fieldErrors.warehouse_id"
                  hide-details="auto"
                  class="mb-2"
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.bin_location"
                  :label="$t('spare_part_bin_location')"
                  placeholder="A01-R2-B05"
                  prepend-inner-icon="mdi-map-marker-radius-outline"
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
            </v-row>

            <div
              v-if="hasNoSparePartsWarehouses"
              class="sp-no-wh-hint mt-1 pa-2 px-3 rounded-lg d-flex align-center ga-2 text-caption font-weight-medium"
            >
              <v-icon size="16" color="#2563EB" class="flex-shrink-0">mdi-information-outline</v-icon>
              <span>{{ $t('spare_part_no_spare_warehouses_hint') }}</span>
            </div>
          </div>

          <!-- Section 3: Stock Levels, Unit & Valuation -->
          <div class="sp-form-section rounded-xl border pa-3 pa-sm-4 mb-4">
            <div class="d-flex align-center justify-space-between mb-3 flex-wrap ga-2">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#2563EB">mdi-package-variant</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ $t('spare_part_section_stock_pricing') }}
                </span>
              </div>

              <div class="d-flex align-center ga-2">
                <v-chip
                  size="x-small"
                  :color="predictedStatusColor"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ predictedStatusLabel }}
                </v-chip>
                <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold fnm-currency-num">
                  {{ $t('spare_part_stock_value') }}: {{ main.formatDisplayNumber(liveValuation) }} {{ main.currency }}
                </v-chip>
              </div>
            </div>

            <v-row dense>
              <v-col cols="12" sm="4">
                <v-select
                  v-model="form.unit"
                  :items="unitOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('unit')"
                  prepend-inner-icon="mdi-ruler"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-select>
              </v-col>

              <v-col cols="12" sm="4">
                <v-select
                  v-model="form.condition"
                  :items="conditionOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('spare_part_condition')"
                  prepend-inner-icon="mdi-shield-check-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  hide-details="auto"
                  class="mb-2"
                ></v-select>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model.number="form.unit_price"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="$t('spare_part_unit_price')"
                  :suffix="main.currency"
                  prepend-inner-icon="mdi-cash"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.unit_price"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model.number="form.current_stock"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="isEdit ? $t('spare_part_current_stock') : $t('spare_part_initial_stock')"
                  :suffix="form.unit"
                  :readonly="isEdit"
                  :disabled="isEdit"
                  :hint="isEdit ? $t('spare_part_stock_edit_hint') : ''"
                  :persistent-hint="isEdit"
                  prepend-inner-icon="mdi-layers-triple-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.current_stock"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model.number="form.min_stock"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="$t('spare_part_min_stock')"
                  :suffix="form.unit"
                  prepend-inner-icon="mdi-alert-outline"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.min_stock"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="4">
                <v-text-field
                  v-model="form.max_stock"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="$t('spare_part_max_stock')"
                  :suffix="form.unit"
                  prepend-inner-icon="mdi-arrow-collapse-up"
                  variant="outlined"
                  rounded
                  density="compact"
                  color="#2563EB"
                  :error-messages="fieldErrors.max_stock"
                  hide-details="auto"
                  class="mb-2"
                ></v-text-field>
              </v-col>

              <v-col cols="12">
                <v-textarea
                  v-model="form.notes"
                  :label="$t('notes')"
                  prepend-inner-icon="mdi-text-box-outline"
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
          </div>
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
          color="#2563EB"
          variant="flat"
          rounded="lg"
          class="text-white font-weight-bold px-5"
          :loading="saving"
          prepend-icon="mdi-content-save"
          @click="submit"
        >
          {{ isEdit ? $t('save') : $t('spare_part_create_btn') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import mitt from '@/plugins/mitt.js';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSparePart } from '@/stores/SparePart';
import { filterWarehousesByScope } from '@/utils/warehouseSelectHelper';

export default {
  name: 'SparePartFormDialog',
  props: {
    modelValue: { type: Boolean, default: false },
    part: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    warehouses: { type: Array, default: () => [] },
  },
  emits: ['update:modelValue', 'saved', 'category-created'],
  data() {
    return {
      saving: false,
      loadingNextRef: false,
      nextRefPlaceholder: 'PR-0001',
      formError: '',
      fieldErrors: {},
      showInlineCategory: false,
      savingInlineCat: false,
      inlineCat: { name: '', code: '', color: '#2563EB' },
      categorySwatches: ['#2563EB', '#059669', '#D97706', '#DC2626', '#7C3AED', '#0891B2', '#475569'],
      form: this.createDefaultForm(),
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    spareStore() { return useSparePart(); },
    isEdit() { return Boolean(this.part && this.part.id); },
    canCreateCategory() { return this.auth.hasPermission('spare_parts.create'); },
    langCode() { return this.main.lang?.short || this.main.lang?.code || 'fr'; },
    categoryOptions() {
      const lang = this.langCode;
      return (this.categories || []).map(c => ({
        title: c[`name_${lang}`] || c.name_fr || c.name_en || c.name || `#${c.id}`,
        value: c.id,
        color: c.color || '#2563EB',
        icon: c.icon || 'mdi-cog-outline',
      }));
    },
    supplierOptions() {
      return (this.suppliers || []).map(s => ({ title: s.name, value: s.id }));
    },
    sparePartsWarehouses() {
      return filterWarehousesByScope(this.warehouses || [], 'spare_parts');
    },
    warehouseOptions() {
      return this.sparePartsWarehouses.map(w => ({ title: w.name, value: w.id }));
    },
    hasNoSparePartsWarehouses() {
      return this.sparePartsWarehouses.length === 0;
    },
    unitOptions() {
      return [
        { value: 'pcs', title: this.$t('spare_part_unit_pcs') },
        { value: 'kg', title: this.$t('spare_part_unit_kg') },
        { value: 'm', title: this.$t('spare_part_unit_m') },
        { value: 'L', title: this.$t('spare_part_unit_L') },
        { value: 'set', title: this.$t('spare_part_unit_set') },
        { value: 'box', title: this.$t('spare_part_unit_box') },
      ];
    },
    conditionOptions() {
      return [
        { value: 'new', title: this.$t('spare_part_condition_new') },
        { value: 'refurbished', title: this.$t('spare_part_condition_refurbished') },
        { value: 'critical', title: this.$t('spare_part_condition_critical') },
      ];
    },
    liveValuation() {
      const qty = Number(this.form.current_stock || 0);
      const price = Number(this.form.unit_price || 0);
      if (!Number.isFinite(qty) || !Number.isFinite(price)) return 0;
      return Math.round(qty * price * 100) / 100;
    },
    predictedStatus() {
      const stock = Number(this.form.current_stock || 0);
      const min = Number(this.form.min_stock || 0);
      if (stock <= 0) return 'out_of_stock';
      if (min > 0 && stock <= min) return 'low_stock';
      return 'in_stock';
    },
    predictedStatusColor() {
      if (this.predictedStatus === 'out_of_stock') return 'error';
      if (this.predictedStatus === 'low_stock') return 'warning';
      return 'success';
    },
    predictedStatusLabel() {
      return this.$t(`spare_part_status_${this.predictedStatus}`);
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.initForm();
      }
    },
    part() {
      if (this.modelValue) {
        this.initForm();
      }
    },
  },
  methods: {
    createDefaultForm() {
      return {
        reference: '',
        oem_reference: '',
        barcode: '',
        name: '',
        spare_part_category_id: null,
        supplier_id: null,
        warehouse_id: null,
        bin_location: '',
        brand: '',
        machine_compatibility: '',
        unit: 'pcs',
        current_stock: 0,
        min_stock: 0,
        max_stock: null,
        unit_price: 0,
        condition: 'new',
        is_active: true,
        notes: '',
      };
    },
    initForm() {
      this.formError = '';
      this.fieldErrors = {};
      this.showInlineCategory = false;
      this.inlineCat = { name: '', code: '', color: '#2563EB' };

      if (this.part && this.part.id) {
        this.form = {
          reference: this.part.reference || '',
          oem_reference: this.part.oem_reference || '',
          barcode: this.part.barcode || '',
          name: this.part.name || '',
          spare_part_category_id: this.part.spare_part_category_id ?? null,
          supplier_id: this.part.supplier_id ?? null,
          warehouse_id: this.part.warehouse_id ?? null,
          bin_location: this.part.bin_location || '',
          brand: this.part.brand || '',
          machine_compatibility: this.part.machine_compatibility || '',
          unit: this.part.unit || 'pcs',
          current_stock: Number(this.part.current_stock ?? 0),
          min_stock: Number(this.part.min_stock ?? 0),
          max_stock: this.part.max_stock !== null && this.part.max_stock !== undefined ? Number(this.part.max_stock) : null,
          unit_price: Number(this.part.unit_price ?? 0),
          condition: this.part.condition || 'new',
          is_active: this.part.is_active === undefined ? true : Boolean(this.part.is_active),
          notes: this.part.notes || '',
        };
      } else {
        this.form = this.createDefaultForm();
        this.loadNextReference(false);
      }
    },
    async loadNextReference(forceFill = false) {
      this.loadingNextRef = true;
      try {
        const nextRef = await this.spareStore.fetchNextReference();
        if (nextRef) {
          this.nextRefPlaceholder = nextRef;
          if (forceFill || !this.form.reference) {
            this.form.reference = nextRef;
          }
        }
      } finally {
        this.loadingNextRef = false;
      }
    },
    toggleInlineCategory() {
      this.showInlineCategory = !this.showInlineCategory;
      if (this.showInlineCategory) {
        this.inlineCat = { name: '', code: '', color: '#2563EB' };
      }
    },
    async saveInlineCategory() {
      const catName = (this.inlineCat.name || '').trim();
      if (!catName) return;
      this.savingInlineCat = true;
      this.formError = '';
      try {
        const payload = {
          name: catName,
          code: (this.inlineCat.code || '').trim() || null,
          color: this.inlineCat.color || '#2563EB',
          icon: 'mdi-cog-outline',
        };
        const created = await this.spareStore.createCategory(payload);
        if (created && created.id) {
          this.form.spare_part_category_id = created.id;
          this.showInlineCategory = false;
          mitt.emit('model-changed', {
            model: 'SparePartCategory',
            action: 'created',
            record_id: Number(created.id),
            record_data: created,
            _local: true,
          });
          this.$emit('category-created', created);
        }
      } catch (err) {
        this.formError = err.response?.data?.message || this.$t('error_occurred');
      } finally {
        this.savingInlineCat = false;
      }
    },
    async submit() {
      this.formError = '';
      this.fieldErrors = {};
      if (this.$refs.partForm) {
        const { valid } = await this.$refs.partForm.validate();
        if (!valid) return;
      }
      if (!(this.form.name && String(this.form.name).trim())) {
        this.formError = this.$t('spare_part_name_required');
        return;
      }

      this.saving = true;
      try {
        const payload = {
          reference: this.form.reference ? String(this.form.reference).trim() : null,
          oem_reference: this.form.oem_reference ? String(this.form.oem_reference).trim() : null,
          barcode: this.form.barcode ? String(this.form.barcode).trim() : null,
          name: String(this.form.name).trim(),
          spare_part_category_id: this.form.spare_part_category_id || null,
          supplier_id: this.form.supplier_id || null,
          warehouse_id: this.form.warehouse_id || null,
          bin_location: this.form.bin_location ? String(this.form.bin_location).trim() : null,
          brand: this.form.brand ? String(this.form.brand).trim() : null,
          machine_compatibility: this.form.machine_compatibility ? String(this.form.machine_compatibility).trim() : null,
          unit: this.form.unit || 'pcs',
          min_stock: Number(this.form.min_stock || 0),
          max_stock: this.form.max_stock !== null && this.form.max_stock !== undefined && this.form.max_stock !== ''
            ? Number(this.form.max_stock)
            : null,
          unit_price: Number(this.form.unit_price || 0),
          condition: this.form.condition || 'new',
          is_active: Boolean(this.form.is_active),
          notes: this.form.notes ? String(this.form.notes).trim() : null,
        };

        if (!this.isEdit) {
          payload.current_stock = Number(this.form.current_stock || 0);
        }

        const wasEdit = this.isEdit;
        const saved = wasEdit
          ? await this.spareStore.updatePart(this.part.id, payload)
          : await this.spareStore.createPart(payload);

        if (saved && saved.id) {
          mitt.emit('model-changed', {
            model: 'SparePart',
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(saved.id),
            record_data: saved,
            _local: true,
          });
        }

        this.$emit('saved', { part: saved, isEdit: wasEdit });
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
.sp-dialog-hero {
  background: linear-gradient(135deg, #1E40AF 0%, #2563EB 40%, #60A5FA 100%);
}
.sp-dialog-hero-icon {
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
.sp-form-section {
  background: rgba(var(--v-theme-on-surface), 0.015);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}
.sp-no-wh-hint {
  background: rgba(37, 99, 235, 0.08);
  border: 1px solid rgba(37, 99, 235, 0.24);
  color: #2563EB;
}
.sp-inline-cat {
  background: rgba(37, 99, 235, 0.06);
  border: 1px dashed rgba(37, 99, 235, 0.35);
}
.sp-color-swatch {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  border: 2px solid transparent;
  cursor: pointer;
  transition: transform 0.15s ease, border-color 0.15s ease;
}
.sp-color-swatch:hover {
  transform: scale(1.12);
}
.sp-color-swatch.is-selected {
  border-color: rgb(var(--v-theme-on-surface));
  transform: scale(1.15);
}
</style>
