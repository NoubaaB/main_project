<template>
  <v-dialog :model-value="modelValue" @update:model-value="v => $emit('update:modelValue', v)" max-width="760" persistent scrollable>
    <v-card class="rounded-xl overflow-hidden">
      <!-- Header -->
      <div class="d-flex align-center justify-space-between px-5 py-4" :style="{ background: `linear-gradient(135deg, ${effectiveColor} 0%, ${effectiveColor}dd 100%)`, color: '#fff' }">
        <div class="d-flex align-center ga-3">
          <v-avatar size="38" color="rgba(255,255,255,0.2)">
            <v-icon color="white" size="22">mdi-pencil-box-multiple-outline</v-icon>
          </v-avatar>
          <div>
            <div class="text-subtitle-1 font-weight-bold" style="line-height: 1.2;">{{ $t('bulk_edit') }}</div>
            <div class="text-caption" style="opacity: 0.9;">
              {{ selectedRecords.length }} {{ $t('selected') }} · {{ editableRecords.length }} {{ $t('editable') || $t('records') }}
              <span v-if="invoicedRecordsCount > 0"> · {{ invoicedRecordsCount }} {{ $t('invoiced') }}</span>
            </div>
          </div>
        </div>
        <v-btn icon="mdi-close" variant="text" color="white" size="small" @click="close"></v-btn>
      </div>

      <v-card-text class="pa-5" style="max-height: 74vh;">
        <!-- Invoiced warning banner -->
        <v-alert
          v-if="invoicedRecordsCount > 0"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="lg"
          class="mb-4"
          icon="mdi-lock-outline"
        >
          <span v-if="editableRecords.length === 0">{{ $t('no_editable_records') }}</span>
          <span v-else>{{ $t('skipped_invoiced_warning', { count: invoicedRecordsCount }) }}</span>
        </v-alert>

        <!-- Error alert -->
        <v-alert v-if="errorMsg" type="error" variant="tonal" density="compact" rounded="lg" class="mb-4" closable @click:close="errorMsg = ''">
          {{ errorMsg }}
        </v-alert>

        <!-- Field Selector -->
        <v-row dense>
          <v-col cols="12" sm="5">
            <v-select
              v-model="selectedField"
              :items="availableFields"
              item-title="label"
              item-value="key"
              :label="$t('field')"
              variant="outlined"
              density="compact"
              rounded
              :color="effectiveColor"
              prepend-inner-icon="mdi-form-select"
            ></v-select>
          </v-col>

          <!-- Dynamic Value Input matching AddCharge styling -->
          <v-col cols="12" sm="7">
            <template v-if="activeFieldDef">
              <!-- Date picker field -->
              <v-menu v-if="activeFieldDef.type === 'date'" v-model="dateMenu" :close-on-content-click="false" location="bottom">
                <template #activator="{ props }">
                  <v-text-field
                    v-bind="props"
                    :model-value="fieldValue ? main.formateDate(fieldValue) : ''"
                    :label="activeFieldDef.label"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    readonly
                    :color="effectiveColor"
                    prepend-inner-icon="mdi-calendar"
                    @click:clear="fieldValue = null"
                  ></v-text-field>
                </template>
                <v-card class="rounded-xl pa-2">
                  <DatePicker
                    v-model="dateValueObj"
                    mode="date"
                    :color="vcalendarColor"
                    :max-date="new Date()"
                    :is-dark="main.is_dark"
                    :locale="main.lang?.short || 'en'"
                    @update:model-value="onDatePicked"
                  />
                </v-card>
              </v-menu>

              <!-- Single relation select -->
              <v-autocomplete
                v-else-if="activeFieldDef.type === 'select'"
                v-model="fieldValue"
                :items="getFieldOptions(activeFieldDef)"
                :item-title="activeFieldDef.itemTitle || 'name'"
                :item-value="activeFieldDef.itemValue || 'id'"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                :loading="loadingOptions"
                :color="effectiveColor"
              ></v-autocomplete>

              <!-- Multi-select (truck_ids) -->
              <v-autocomplete
                v-else-if="activeFieldDef.type === 'multiselect'"
                v-model="fieldValue"
                :items="getFieldOptions(activeFieldDef)"
                :item-title="activeFieldDef.itemTitle || 'name'"
                :item-value="activeFieldDef.itemValue || 'id'"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                multiple
                chips
                closable-chips
                :loading="loadingOptions"
                :color="effectiveColor"
              ></v-autocomplete>

              <!-- Tags / combobox (reception_tracking_number, tracking_onp_numbers) -->
              <v-combobox
                v-else-if="activeFieldDef.type === 'tags'"
                v-model="fieldValue"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                multiple
                chips
                closable-chips
                :color="effectiveColor"
              ></v-combobox>

              <!-- Static enum select (production_type, direction) -->
              <v-select
                v-else-if="activeFieldDef.type === 'enum'"
                v-model="fieldValue"
                :items="activeFieldDef.items"
                item-title="label"
                item-value="value"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                :color="effectiveColor"
              ></v-select>

              <!-- Number (tva_rate) -->
              <v-text-field
                v-else-if="activeFieldDef.type === 'number'"
                v-model.number="fieldValue"
                type="number"
                step="0.01"
                min="0"
                max="100"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                :color="effectiveColor"
              ></v-text-field>

              <!-- Boolean (allow_invoice) -->
              <v-select
                v-else-if="activeFieldDef.type === 'boolean'"
                v-model="fieldValue"
                :items="booleanItems"
                item-title="label"
                item-value="value"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                :color="effectiveColor"
              ></v-select>

              <!-- Text / textarea -->
              <v-textarea
                v-else
                v-model="fieldValue"
                :label="activeFieldDef.label"
                variant="outlined"
                density="compact"
                rounded
                clearable
                rows="2"
                auto-grow
                :color="effectiveColor"
              ></v-textarea>
            </template>
          </v-col>
        </v-row>

        <!-- Grouped Current Values across selected records -->
        <div v-if="activeFieldDef" class="mt-2 pa-3 rounded-lg" style="background: rgba(var(--v-theme-on-surface), 0.03); border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
              <v-icon size="15" :color="effectiveColor">mdi-tag-multiple-outline</v-icon>
              {{ $t('current_values') }}
            </span>
            <span class="text-caption text-medium-emphasis">{{ $t('click_to_fill') }}</span>
          </div>
          <div class="d-flex flex-wrap ga-2">
            <v-chip
              v-for="group in groupedCurrentValues"
              :key="group.key"
              size="small"
              variant="tonal"
              :color="effectiveColor"
              class="cursor-pointer font-weight-medium"
              @click="applyGroupedValue(group.rawValue)"
            >
              <span>{{ group.label }}</span>
              <span class="ml-1 font-weight-bold">(×{{ group.count }})</span>
            </v-chip>
          </div>
        </div>

        <!-- Expandable Per-Record Breakdown -->
        <v-expansion-panels v-if="selectedRecords.length" v-model="breakdownPanel" variant="accordion" class="mt-3">
          <v-expansion-panel class="rounded-lg" elevation="0" style="border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
            <v-expansion-panel-title class="text-caption font-weight-bold py-2" style="min-height: 40px;">
              <v-icon size="16" class="mr-2" :color="effectiveColor">mdi-format-list-bulleted</v-icon>
              {{ $t('records_breakdown') }} ({{ selectedRecords.length }})
            </v-expansion-panel-title>
            <v-expansion-panel-text>
              <v-table density="compact" class="text-caption">
                <thead>
                  <tr>
                    <th>#ID</th>
                    <th>{{ $t('date') }}</th>
                    <th>{{ $t('tracking_number') }}</th>
                    <th>{{ activeFieldDef?.label || $t('value') }}</th>
                    <th>{{ $t('status') || $t('invoice') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="rec in recordBreakdown" :key="rec.id">
                    <td class="font-weight-bold">#{{ rec.id }}</td>
                    <td>{{ rec.date ? main.formateDate(rec.date) : '—' }}</td>
                    <td>{{ rec.tracking }}</td>
                    <td>{{ rec.currentLabel }}</td>
                    <td>
                      <v-chip v-if="rec.isInvoiced" size="x-small" color="warning" variant="tonal" prepend-icon="mdi-lock">
                        {{ $t('invoiced') }}
                      </v-chip>
                      <v-chip v-else size="x-small" color="success" variant="tonal">
                        {{ $t('editable') || $t('not_invoiced') }}
                      </v-chip>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </v-expansion-panel-text>
          </v-expansion-panel>
        </v-expansion-panels>
      </v-card-text>

      <v-divider></v-divider>

      <v-card-actions class="pa-4">
        <v-spacer></v-spacer>
        <v-btn variant="text" rounded @click="close" :disabled="submitting">{{ $t('cancel') }}</v-btn>
        <v-btn
          :color="effectiveColor"
          variant="flat"
          rounded
          :loading="submitting"
          :disabled="!canSubmit"
          prepend-icon="mdi-check"
          @click="submit"
        >
          {{ $t('apply') }} ({{ editableRecords.length }})
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import axios from 'axios';
import { DatePicker } from 'v-calendar';
import { useMain } from '@/stores/Main';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useShippingCategory } from '@/stores/ShippingCategory';
import { useSupplier } from '@/stores/Supplier';
import { useClient } from '@/stores/Client';
import { useFishery } from '@/stores/Fishery';
import { useShip } from '@/stores/Ship';
import { useOrigin } from '@/stores/Origin';
import { useTruck } from '@/stores/Truck';
import { normalizeYmd } from '@/utils/wsTablePatch';

const MODULE_COLORS = {
  charge: '#42A5F5',
  production: '#00897B',
  shipping: '#4643a0',
};

const MODULE_ENDPOINTS = {
  charge: '/api/charge/bulk-update',
  production: '/api/productions/bulk-update',
  shipping: '/api/shipping/bulk-update',
};

const MODULE_RESPONSE_KEYS = {
  charge: 'charges',
  production: 'productions',
  shipping: 'shippings',
};

export default {
  name: 'BulkUpdateDialog',
  components: { DatePicker },
  props: {
    modelValue: { type: Boolean, default: false },
    module: { type: String, required: true, validator: v => ['charge', 'production', 'shipping'].includes(v) },
    selectedRecords: { type: Array, default: () => [] },
    moduleColor: { type: String, default: '' },
  },
  emits: ['update:modelValue', 'updated'],
  setup() {
    return { main: useMain() };
  },
  data() {
    return {
      selectedField: 'date',
      fieldValue: null,
      dateMenu: false,
      dateValueObj: null,
      breakdownPanel: undefined,
      submitting: false,
      loadingOptions: false,
      errorMsg: '',
      chargeOptions: [],
    };
  },
  computed: {
    effectiveColor() {
      return this.moduleColor || MODULE_COLORS[this.module] || '#42A5F5';
    },
    vcalendarColor() {
      if (this.module === 'production') return 'teal';
      if (this.module === 'shipping') return 'purple';
      return 'blue';
    },
    booleanItems() {
      return [
        { label: this.$t('yes'), value: true },
        { label: this.$t('no'), value: false },
      ];
    },
    availableFields() {
      if (this.module === 'charge') {
        return [
          { key: 'date', label: this.$t('date'), type: 'date' },
          { key: 'charge_category_id', label: this.$t('category'), type: 'select', store: 'chargeCategory', relKey: 'charge_category' },
          { key: 'supplier_id', label: this.$t('supplier'), type: 'select', store: 'supplier', relKey: 'supplier' },
          { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery' },
          { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship' },
          { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin' },
          { key: 'truck_ids', label: this.$t('trucks'), type: 'multiselect', store: 'truck', relKey: 'trucks' },
          { key: 'reception_tracking_number', label: this.$t('reception_tracking_number'), type: 'tags' },
          { key: 'tracking_onp_numbers', label: this.$t('tracking_onp_numbers'), type: 'tags' },
          { key: 'description', label: this.$t('description'), type: 'text' },
          { key: 'tva_rate', label: this.$t('tva_rate'), type: 'number' },
          { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean' },
        ];
      }
      if (this.module === 'production') {
        return [
          { key: 'date', label: this.$t('date'), type: 'date' },
          { key: 'production_category_id', label: this.$t('category'), type: 'select', store: 'productionCategory', relKey: 'production_category' },
          {
            key: 'production_type',
            label: this.$t('production_type'),
            type: 'enum',
            items: [
              { label: 'Intern', value: 'intern' },
              { label: 'Extern', value: 'extern' },
              { label: 'Standard', value: 'standard' },
              { label: 'Sous-traitance', value: 'sous_traitance' },
              { label: 'Guano', value: 'guano' },
            ],
          },
          { key: 'supplier_id', label: this.$t('supplier'), type: 'select', store: 'supplier', relKey: 'supplier' },
          { key: 'client_id', label: this.$t('client'), type: 'select', store: 'client', relKey: 'client' },
          { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery' },
          { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship' },
          { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin' },
          { key: 'charge_id', label: this.$t('charge'), type: 'select', store: 'charge', relKey: 'charge', itemTitle: '_label' },
          { key: 'observation', label: this.$t('observation'), type: 'text' },
          { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean' },
        ];
      }
      return [
        { key: 'date', label: this.$t('date'), type: 'date' },
        { key: 'shipping_category_id', label: this.$t('category'), type: 'select', store: 'shippingCategory', relKey: 'shipping_category' },
        { key: 'client_id', label: this.$t('client'), type: 'select', store: 'client', relKey: 'client' },
        { key: 'fishery_id', label: this.$t('fishery'), type: 'select', store: 'fishery', relKey: 'fishery' },
        { key: 'ship_id', label: this.$t('ship'), type: 'select', store: 'ship', relKey: 'ship' },
        { key: 'origin_id', label: this.$t('origin'), type: 'select', store: 'origin', relKey: 'origin' },
        { key: 'truck_ids', label: this.$t('trucks'), type: 'multiselect', store: 'truck', relKey: 'trucks' },
        {
          key: 'direction',
          label: this.$t('direction'),
          type: 'enum',
          items: [
            { label: this.$t('local'), value: 'local' },
            { label: this.$t('export'), value: 'export' },
          ],
        },
        { key: 'description', label: this.$t('description'), type: 'text' },
        { key: 'tva_rate', label: this.$t('tva_rate'), type: 'number' },
        { key: 'allow_invoice', label: this.$t('allow_invoice'), type: 'boolean' },
      ];
    },
    activeFieldDef() {
      return this.availableFields.find(f => f.key === this.selectedField) || this.availableFields[0];
    },
    editableRecords() {
      return (this.selectedRecords || []).filter(r => !this.isRecordInvoiced(r));
    },
    invoicedRecordsCount() {
      return (this.selectedRecords || []).length - this.editableRecords.length;
    },
    canSubmit() {
      if (this.submitting || !this.editableRecords.length || !this.selectedField) return false;
      if (this.activeFieldDef?.type === 'boolean') return this.fieldValue === true || this.fieldValue === false;
      if (this.activeFieldDef?.type === 'number') return this.fieldValue !== null && this.fieldValue !== '';
      return this.fieldValue !== undefined;
    },
    groupedCurrentValues() {
      const map = new Map();
      for (const rec of this.selectedRecords || []) {
        const raw = this.extractFieldRaw(rec, this.activeFieldDef);
        const label = this.formatFieldValue(rec, this.activeFieldDef, raw);
        const key = `${label}::${JSON.stringify(raw ?? null)}`;
        if (!map.has(key)) map.set(key, { key, label, rawValue: raw, count: 0 });
        map.get(key).count += 1;
      }
      return Array.from(map.values()).sort((a, b) => b.count - a.count);
    },
    recordBreakdown() {
      return (this.selectedRecords || []).map(rec => {
        const raw = this.extractFieldRaw(rec, this.activeFieldDef);
        const trackingArr = rec.reception_tracking_number || rec.production_tracking_number || rec.shipping_tracking_number;
        const joinedTracking = Array.isArray(trackingArr) ? trackingArr.filter(Boolean).join(', ') : (trackingArr || '');
        const tracking = (rec._tracking && rec._tracking !== '-')
          ? rec._tracking
          : (joinedTracking || rec.tracking_number || rec.tracking || `#${rec.id}`);
        return {
          id: rec.id,
          date: rec.date,
          tracking,
          currentLabel: this.formatFieldValue(rec, this.activeFieldDef, raw),
          isInvoiced: this.isRecordInvoiced(rec),
        };
      });
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.errorMsg = '';
        this.selectedField = this.availableFields[0]?.key || 'date';
        this.resetFieldValue();
        this.ensureOptionsLoaded();
      }
    },
    selectedField() {
      this.resetFieldValue();
      this.ensureOptionsLoaded();
    },
  },
  methods: {
    isRecordInvoiced(r) {
      if (!r) return false;
      return Boolean(
        r._is_invoiced ||
        r.invoice_id ||
        r.client_invoice_id ||
        r.supplier_invoice?.id ||
        r.client_invoice?.id
      );
    },
    resetFieldValue() {
      const t = this.activeFieldDef?.type;
      this.dateValueObj = null;
      if (t === 'multiselect' || t === 'tags') this.fieldValue = [];
      else if (t === 'boolean') this.fieldValue = true;
      else this.fieldValue = null;
    },
    onDatePicked(val) {
      if (val) {
        const ymd = normalizeYmd(val);
        this.fieldValue = ymd;
      }
      this.dateMenu = false;
    },
    getStoreByKey(storeKey) {
      switch (storeKey) {
        case 'chargeCategory': return useChargeCategory();
        case 'productionCategory': return useProductionCategory();
        case 'shippingCategory': return useShippingCategory();
        case 'supplier': return useSupplier();
        case 'client': return useClient();
        case 'fishery': return useFishery();
        case 'ship': return useShip();
        case 'origin': return useOrigin();
        case 'truck': return useTruck();
        default: return null;
      }
    },
    getFieldOptions(def) {
      if (!def) return [];
      if (def.store === 'charge') return this.chargeOptions;
      const store = this.getStoreByKey(def.store);
      const list = store?.list || [];
      if (def.store === 'truck') {
        return list.map(t => ({ ...t, name: t.name || t.matricule || `#${t.id}` }));
      }
      return list;
    },
    async ensureOptionsLoaded() {
      const def = this.activeFieldDef;
      if (!def || !def.store) return;
      if (def.store === 'charge') {
        if (this.chargeOptions.length) return;
        this.loadingOptions = true;
        try {
          const res = await axios.get('/api/charges/get_charges', { params: { per_page: 200 } });
          const rows = Array.isArray(res.data?.charges)
            ? res.data.charges
            : (Array.isArray(res.data?.data) ? res.data.data : (Array.isArray(res.data) ? res.data : []));
          this.chargeOptions = rows.map(c => {
            const trk = Array.isArray(c.reception_tracking_number)
              ? c.reception_tracking_number.filter(Boolean).join(', ')
              : (c.reception_tracking_number || c.tracking_number || '');
            const dt = c.date ? this.main.formateDate(c.date) : '';
            const sup = c.supplier?.name || '';
            const parts = [`#${c.id}`, trk, dt, sup].filter(Boolean);
            return {
              ...c,
              _label: parts.join(' · '),
            };
          });
        } catch (e) {
          console.error('BulkUpdateDialog load charges error:', e);
        } finally {
          this.loadingOptions = false;
        }
        return;
      }
      const store = this.getStoreByKey(def.store);
      if (store && (!store.list || store.list.length === 0) && typeof store.fetch === 'function') {
        this.loadingOptions = true;
        try {
          await store.fetch();
        } catch (e) {
          console.error(`BulkUpdateDialog load ${def.store} error:`, e);
        } finally {
          this.loadingOptions = false;
        }
      }
    },
    extractFieldRaw(rec, def) {
      if (!rec || !def) return null;
      if (def.key === 'truck_ids') {
        if (Array.isArray(rec.trucks) && rec.trucks.length) return rec.trucks.map(t => Number(t.id ?? t)).filter(Boolean);
        if (Array.isArray(rec.truck_ids)) return rec.truck_ids.map(Number).filter(Boolean);
        return [];
      }
      if (def.type === 'tags') {
        const val = rec[def.key];
        if (Array.isArray(val)) return [...val];
        if (typeof val === 'string' && val.trim()) {
          try {
            const parsed = JSON.parse(val);
            if (Array.isArray(parsed)) return parsed;
          } catch (_) {}
          return val.split(',').map(s => s.trim()).filter(Boolean);
        }
        return [];
      }
      if (def.key === 'date') return normalizeYmd(rec.date) || null;
      if (def.type === 'select') {
        const rel = def.relKey ? rec[def.relKey] : null;
        return rec[def.key] ?? rel?.id ?? null;
      }
      if (def.key === 'observation') return rec.observation ?? rec.description ?? null;
      return rec[def.key] ?? null;
    },
    formatFieldValue(rec, def, raw) {
      if (!def) return '—';
      if (def.type === 'boolean') {
        if (raw === null || raw === undefined) return '—';
        return raw ? this.$t('yes') : this.$t('no');
      }
      if (def.key === 'date') return raw ? this.main.formateDate(raw) : '—';
      if (def.key === 'truck_ids') {
        if (Array.isArray(rec.trucks) && rec.trucks.length) {
          return rec.trucks.map(t => t.name || t.matricule || `#${t.id}`).join(', ');
        }
        return Array.isArray(raw) && raw.length ? raw.map(id => `#${id}`).join(', ') : '—';
      }
      if (def.type === 'tags') {
        return Array.isArray(raw) && raw.length ? raw.join(', ') : '—';
      }
      if (def.type === 'select') {
        const rel = def.relKey ? rec[def.relKey] : null;
        if (rel?.name) return rel.name;
        if (rel?.tracking_number) return `#${rel.id} · ${rel.tracking_number}`;
        if (raw !== null && raw !== undefined) {
          const opt = this.getFieldOptions(def).find(o => Number(o.id) === Number(raw));
          return opt ? (opt[def.itemTitle || 'name'] || opt.name || `#${raw}`) : `#${raw}`;
        }
        return '—';
      }
      if (def.type === 'enum') {
        const found = def.items?.find(i => i.value === raw);
        return found ? found.label : (raw || '—');
      }
      return raw !== null && raw !== undefined && raw !== '' ? String(raw) : '—';
    },
    applyGroupedValue(rawValue) {
      if (this.activeFieldDef?.type === 'date') {
        this.fieldValue = rawValue ? normalizeYmd(rawValue) : null;
        this.dateValueObj = rawValue ? new Date(`${normalizeYmd(rawValue)}T00:00:00`) : null;
      } else if (Array.isArray(rawValue)) {
        this.fieldValue = [...rawValue];
      } else {
        this.fieldValue = rawValue;
      }
    },
    close() {
      this.$emit('update:modelValue', false);
    },
    async submit() {
      if (!this.canSubmit) return;
      this.submitting = true;
      this.errorMsg = '';
      try {
        const endpoint = MODULE_ENDPOINTS[this.module];
        const responseKey = MODULE_RESPONSE_KEYS[this.module];
        const ids = this.editableRecords.map(r => Number(r.id));
        const res = await axios.post(endpoint, {
          ids,
          field: this.selectedField,
          value: this.fieldValue,
        });
        const updatedRecords = res.data?.[responseKey] || [];
        this.$emit('updated', {
          updated_count: res.data?.updated_count ?? updatedRecords.length,
          skipped_invoiced_ids: res.data?.skipped_invoiced_ids || [],
          records: updatedRecords,
          field: this.selectedField,
          value: this.fieldValue,
        });
        this.close();
      } catch (e) {
        this.errorMsg = e.response?.data?.message || e.message || 'Bulk update failed';
      } finally {
        this.submitting = false;
      }
    },
  },
};
</script>
