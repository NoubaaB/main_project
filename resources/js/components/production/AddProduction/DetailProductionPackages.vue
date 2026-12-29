<template>
  <div class="detail-production-packages">
    <v-card class="detail-section-card rounded-xl elevation-0" border>
      <!-- Card Header -->
      <div class="section-card-header pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-b">
        <div class="d-flex align-center ga-2 flex-wrap">
          <div class="section-badge-icon" style="background: rgba(0, 137, 123, .1);">
            <v-icon size="18" color="#00897B">mdi-package-variant-closed</v-icon>
          </div>
          <div>
            <div class="text-subtitle-2 font-weight-bold text-prod">
              {{ $t('detail_package_section_title') }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ $t('detail_package_section_subtitle') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center flex-wrap ga-2">
          <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
            <v-icon size="13" class="mr-1">mdi-cube-outline</v-icon>
            {{ $t('total_packaging_boxes') }}: {{ main.formatDisplayNumber(totalBoxes) }}
          </v-chip>
          <v-chip size="x-small" color="#00897B" variant="flat" class="font-weight-bold text-white fnm-currency-num">
            <v-icon size="13" class="mr-1">mdi-package-variant</v-icon>
            {{ $t('total_packaging_consumed') }}: {{ main.formatDisplayNumber(totalConsumed) }} {{ $t('packaging_units_unit') }}
          </v-chip>
        </div>
      </div>

      <v-card-text class="pa-4">
        <!-- Entry Form Container (AddCharge style + Production #00897B accent) -->
        <div class="entry-form-container pa-3 rounded-lg mb-4">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
            <div class="text-caption font-weight-bold text-prod d-flex align-center ga-1">
              <v-icon size="14" color="#00897B">
                {{ editingIndex !== null ? 'mdi-pencil-outline' : 'mdi-plus-circle-outline' }}
              </v-icon>
              <span>
                {{ editingIndex !== null ? $t('edit') : $t('add_packaging_article') }}
              </span>
            </div>
            <v-chip
              v-if="editingIndex !== null"
              size="x-small"
              color="warning"
              variant="tonal"
              class="font-weight-bold"
            >
              #{{ editingIndex + 1 }}
            </v-chip>
          </div>

          <v-row dense>
            <!-- Packaging Article (PackageType) -->
            <v-col cols="12" sm="6">
              <v-autocomplete
                ref="pkgArticleInput"
                v-model="form.package_type_id"
                :items="packageTypeOptions"
                item-title="title"
                item-value="value"
                :label="$t('packaging_article')"
                :placeholder="$t('select_packaging_article')"
                chips
                density="compact"
                variant="outlined"
                rounded
                color="#00897B"
                class="text-prod"
                hide-details
                clearable
                prepend-inner-icon="mdi-package-variant-closed"
              >
                <template #chip="{ item }">
                  <v-chip
                    color="#00897B"
                    closable
                    variant="tonal"
                    class="font-weight-medium"
                    @click:close="form.package_type_id = null"
                  >
                    {{ item.raw?.displayName || item.title }}
                    <span v-if="item.raw?.size > 0" class="ml-1 text-caption opacity-80">
                      ({{ item.raw.size }} Kg)
                    </span>
                  </v-chip>
                </template>

                <template #item="{ item, props: itemProps }">
                  <v-list-item v-bind="itemProps">
                    <template #prepend>
                      <v-icon size="18" color="#00897B" class="mr-2">mdi-package-variant-closed</v-icon>
                    </template>
                    <template #title>
                      <div class="d-flex align-center flex-wrap ga-1">
                        <span class="text-body-2 font-weight-medium">{{ item.raw.displayName }}</span>
                        <v-chip
                          v-if="item.raw.typeEmballage"
                          size="x-small"
                          color="#546E7A"
                          variant="tonal"
                          class="font-weight-medium"
                        >
                          {{ item.raw.typeEmballage }}
                        </v-chip>
                        <v-chip
                          v-if="item.raw.size > 0"
                          size="x-small"
                          color="#00897B"
                          variant="tonal"
                          class="font-weight-bold fnm-currency-num"
                        >
                          {{ item.raw.size }} Kg
                        </v-chip>
                      </div>
                    </template>
                    <template v-if="item.raw.componentsCount > 0" #append>
                      <v-chip size="x-small" color="#00897B" variant="outlined" class="font-weight-medium">
                        <v-icon start size="11">mdi-link-variant</v-icon>
                        {{ item.raw.componentsCount }}
                      </v-chip>
                    </template>
                  </v-list-item>
                </template>
              </v-autocomplete>
            </v-col>

            <!-- NBR Boxes -->
            <v-col cols="6" sm="3">
              <v-text-field
                v-model.number="form.nbr_box"
                type="number"
                min="0"
                step="any"
                :label="$t('nbr_boxes')"
                density="compact"
                variant="outlined"
                rounded
                color="#00897B"
                class="text-prod"
                hide-details
                prepend-inner-icon="mdi-cube-outline"
                @keydown.enter.exact.prevent="onFormEnterKey"
              ></v-text-field>
            </v-col>

            <!-- Units / Box (multiplier) -->
            <v-col cols="6" sm="3">
              <v-text-field
                v-model.number="form.multiplier"
                type="number"
                min="0.01"
                step="any"
                :label="$t('units_per_box')"
                density="compact"
                variant="outlined"
                rounded
                color="#00897B"
                class="text-prod"
                hide-details
                prepend-inner-icon="mdi-close-box-multiple-outline"
                @keydown.enter.exact.prevent="onFormEnterKey"
              ></v-text-field>
            </v-col>

            <!-- Optional Packaging Warehouse -->
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="form.warehouse_id"
                :items="packagingWarehouseOptions"
                item-title="title"
                item-value="value"
                :label="$t('packaging_warehouse_optional')"
                chips
                density="compact"
                variant="outlined"
                rounded
                color="#00897B"
                class="text-prod"
                hide-details
                clearable
                prepend-inner-icon="mdi-warehouse"
              >
                <template #chip="{ item }">
                  <v-chip
                    color="#00897B"
                    closable
                    variant="tonal"
                    @click:close="form.warehouse_id = null"
                  >
                    <v-icon size="13" class="mr-1">mdi-warehouse</v-icon>
                    {{ item.title }}
                  </v-chip>
                </template>
              </v-autocomplete>
            </v-col>

            <!-- Optional Notes -->
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.notes"
                :label="$t('notes')"
                :placeholder="$t('packaging_notes_placeholder')"
                density="compact"
                variant="outlined"
                rounded
                color="#00897B"
                class="text-prod"
                hide-details
                clearable
                maxlength="500"
                prepend-inner-icon="mdi-note-text-outline"
                @keydown.enter.exact.prevent="onFormEnterKey"
              ></v-text-field>
            </v-col>

            <!-- Live Consumed Preview + Submit Row -->
            <v-col cols="12" class="pt-2 d-flex align-center justify-space-between flex-wrap ga-2">
              <div
                v-if="liveConsumedPreview > 0"
                class="pkg-preview-pill px-3 py-1 rounded-pill d-flex align-center ga-2 text-caption"
              >
                <v-icon size="14" color="#00897B">mdi-calculator</v-icon>
                <span class="text-medium-emphasis">{{ $t('packaging_consumed') }}:</span>
                <strong class="text-prod fnm-currency-num">
                  {{ main.formatDisplayNumber(form.nbr_box || 0) }} &times; {{ main.formatDisplayNumber(effectiveMultiplier) }}
                  = {{ main.formatDisplayNumber(liveConsumedPreview) }} {{ $t('packaging_units_unit') }}
                </strong>
              </div>
              <div v-else></div>

              <div class="d-flex align-center ga-2">
                <v-btn
                  v-if="editingIndex !== null"
                  rounded
                  variant="tonal"
                  color="red-lighten-1"
                  size="small"
                  @click="cancelEdit"
                >
                  {{ $t('cancel') }}
                </v-btn>
                <v-btn
                  rounded
                  color="#00897B"
                  variant="tonal"
                  class="font-weight-bold"
                  :disabled="!isFormValid"
                  :prepend-icon="editingIndex !== null ? 'mdi-check' : 'mdi-plus-circle-outline'"
                  @click="saveRow"
                >
                  {{ editingIndex !== null ? $t('save') : $t('add_packaging_article') }}
                  <span class="ml-1 text-caption opacity-70">(Enter)</span>
                </v-btn>
              </div>
            </v-col>
          </v-row>
        </div>

        <!-- Inserted Packaging Rows Table -->
        <div v-if="packageRows.length > 0" class="articles-table-wrapper rounded-lg overflow-hidden border mb-4">
          <v-table density="compact" class="pkg-detail-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('packaging_article') }}</th>
                <th class="text-center">{{ $t('nbr_boxes') }}</th>
                <th class="text-center">{{ $t('units_per_box') }}</th>
                <th class="text-center">{{ $t('packaging_consumed') }}</th>
                <th class="text-center">{{ $t('packaging_warehouse_optional') }}</th>
                <th class="text-left">{{ $t('notes') }}</th>
                <th class="text-right" style="width: 96px;">{{ $t('actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, idx) in packageRows"
                :key="row._uid || ('pkg-' + idx)"
                :class="{ 'pkg-row-editing': editingIndex === idx }"
              >
                <td>
                  <div class="d-flex align-center flex-wrap ga-1 py-1">
                    <v-chip size="small" color="#00897B" variant="tonal" class="font-weight-medium">
                      {{ getPackageLabel(row.package_type_id) }}
                    </v-chip>
                    <v-chip
                      v-if="getPackageMeta(row.package_type_id)?.type_emballage"
                      size="x-small"
                      color="#546E7A"
                      variant="tonal"
                    >
                      {{ getPackageMeta(row.package_type_id).type_emballage }}
                    </v-chip>
                  </div>
                </td>
                <td class="text-center">
                  <v-chip size="small" color="#00897B" variant="outlined" class="font-weight-bold fnm-currency-num">
                    {{ main.formatDisplayNumber(row.nbr_box) }}
                  </v-chip>
                </td>
                <td class="text-center text-caption font-weight-medium fnm-currency-num">
                  &times; {{ main.formatDisplayNumber(row.multiplier ?? 1) }}
                </td>
                <td class="text-center">
                  <v-chip size="small" color="#00897B" variant="flat" class="font-weight-bold text-white fnm-currency-num">
                    {{ main.formatDisplayNumber(getRowConsumed(row)) }} {{ $t('packaging_units_unit') }}
                  </v-chip>
                </td>
                <td class="text-center">
                  <v-chip v-if="row.warehouse_id" size="x-small" color="#a21ee5" variant="tonal">
                    <v-icon size="12" class="mr-1">mdi-warehouse</v-icon>
                    {{ getWarehouseName(row.warehouse_id) }}
                  </v-chip>
                  <span v-else class="text-medium-emphasis">—</span>
                </td>
                <td>
                  <span v-if="row.notes" class="text-caption text-medium-emphasis">{{ row.notes }}</span>
                  <span v-else class="text-medium-emphasis">—</span>
                </td>
                <td class="text-right">
                  <div class="d-flex align-center justify-end">
                    <v-btn
                      icon
                      size="x-small"
                      variant="text"
                      color="warning"
                      class="mr-1"
                      :title="$t('edit')"
                      @click="startEditRow(idx)"
                    >
                      <v-icon size="16">mdi-pencil</v-icon>
                    </v-btn>
                    <v-btn
                      icon
                      size="x-small"
                      variant="text"
                      color="error"
                      :title="$t('delete')"
                      @click="deleteRow(idx)"
                    >
                      <v-icon size="16">mdi-delete-outline</v-icon>
                    </v-btn>
                  </div>
                </td>
              </tr>
            </tbody>
          </v-table>

          <!-- Table Summary Footer Strip -->
          <div class="table-summary-strip pa-2 px-3 d-flex align-center justify-space-between flex-wrap ga-2 border-t">
            <div class="d-flex align-center flex-wrap ga-3 text-caption">
              <span class="text-medium-emphasis">{{ packageRows.length }} {{ $t('records_showing') || 'items' }}</span>
              <span class="font-weight-bold text-prod fnm-currency-num">
                {{ $t('total_packaging_boxes') }}: {{ main.formatDisplayNumber(totalBoxes) }}
              </span>
              <span class="font-weight-bold text-prod fnm-currency-num">
                {{ $t('total_packaging_consumed') }}: {{ main.formatDisplayNumber(totalConsumed) }} {{ $t('packaging_units_unit') }}
              </span>
            </div>
          </div>
        </div>

        <!-- Empty State -->
        <div v-else class="pkg-empty-box pa-4 rounded-lg text-center text-caption text-medium-emphasis">
          <v-icon size="24" color="#00897B" class="mb-1 opacity-70">mdi-package-variant-closed</v-icon>
          <div>{{ $t('no_packaging_articles_added') }}</div>
        </div>

        <!-- Live Packaging Consumption Calculator & Breakdowns -->
        <div v-if="packageRows.length > 0" class="pkg-calculator-panel pa-3 rounded-xl">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <v-icon size="16" color="#00897B">mdi-calculator-variant-outline</v-icon>
              <span class="text-caption font-weight-bold text-uppercase text-prod">
                {{ $t('packaging_consumption_summary') }}
              </span>
            </div>
          </div>

          <!-- KPI Tiles -->
          <div class="pkg-kpi-grid mb-3">
            <div class="pkg-kpi-tile pa-2 px-3 rounded-lg">
              <div class="text-caption text-medium-emphasis">{{ $t('total_packaging_boxes') }}</div>
              <div class="text-subtitle-1 font-weight-bold text-prod fnm-currency-num">
                {{ main.formatDisplayNumber(totalBoxes) }}
                <span class="text-caption font-weight-normal">{{ $t('boxes') }}</span>
              </div>
            </div>
            <div class="pkg-kpi-tile pkg-kpi-tile--highlight pa-2 px-3 rounded-lg">
              <div class="text-caption text-medium-emphasis">{{ $t('total_packaging_consumed') }}</div>
              <div class="text-subtitle-1 font-weight-bold text-prod fnm-currency-num">
                {{ main.formatDisplayNumber(totalConsumed) }}
                <span class="text-caption font-weight-normal">{{ $t('packaging_units_unit') }}</span>
              </div>
            </div>
          </div>

          <!-- Per-Article Consumption Breakdown (grouped by package_type_id) -->
          <div v-if="perArticleBreakdown.length > 0" class="mb-2">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
              {{ $t('packaging_article') }}
            </div>
            <div class="d-flex flex-wrap ga-2">
              <v-chip
                v-for="item in perArticleBreakdown"
                :key="'art-' + item.package_type_id"
                size="small"
                color="#00897B"
                variant="tonal"
                class="font-weight-medium fnm-currency-num"
              >
                <v-icon start size="13" color="#00897B">mdi-package-variant</v-icon>
                <span>{{ item.label }}:</span>
                <strong class="ml-1">
                  {{ main.formatDisplayNumber(item.totalConsumed) }} {{ $t('packaging_units_unit') }}
                </strong>
                <span class="ml-1 text-caption opacity-75">
                  ({{ main.formatDisplayNumber(item.totalBoxes) }} {{ $t('boxes') }})
                </span>
              </v-chip>
            </div>
          </div>

          <!-- Linked Packaging Materials Breakdown (PackageTypeComponent) -->
          <div v-if="linkedComponentsBreakdown.length > 0" class="pt-2 mt-2 border-t">
            <div class="d-flex align-center ga-1 text-caption font-weight-bold text-prod mb-2">
              <v-icon size="14" color="#00897B">mdi-sitemap-outline</v-icon>
              <span>{{ $t('packaging_components_breakdown') }}</span>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <v-chip
                v-for="comp in linkedComponentsBreakdown"
                :key="'comp-' + comp.target_package_type_id"
                size="small"
                color="#546E7A"
                variant="tonal"
                class="font-weight-medium fnm-currency-num"
              >
                <v-icon start size="13" color="#546E7A">mdi-layers-triple-outline</v-icon>
                <span>{{ comp.label }}:</span>
                <strong class="ml-1" style="color: #00897B;">
                  {{ main.formatDisplayNumber(comp.totalQty) }} {{ $t('packaging_units_unit') }}
                </strong>
              </v-chip>
            </div>
          </div>
        </div>
      </v-card-text>
    </v-card>
  </div>
</template>

<script>
import axios from 'axios';
import { v4 as uuidv4 } from 'uuid';
import mitt from '@/plugins/mitt.js';
import { useProduction } from '@/stores/Production';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useWarehouse, isPackagingWarehouse } from '@/stores/Warehouse';

function round2(n) {
  const num = Number(n);
  if (!Number.isFinite(num)) return 0;
  return Math.round(num * 100) / 100;
}

export default {
  name: 'DetailProductionPackages',
  data() {
    return {
      form: {
        package_type_id: null,
        nbr_box: null,
        multiplier: 1,
        warehouse_id: null,
        notes: '',
      },
      editingIndex: null,
      enrichedPackageTypesMap: {},
      loadingComponents: false,
    };
  },
  computed: {
    prodStore() { return useProduction(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    warehouseStore() { return useWarehouse(); },
    lang() { return this.main.lang?.code || 'en'; },
    packageRows() {
      return Array.isArray(this.prodStore.production?.package_details)
        ? this.prodStore.production.package_details
        : [];
    },
    mergedPackageTypes() {
      const baseList = Array.isArray(this.auth.package_type?.list) ? this.auth.package_type.list : [];
      return baseList.map(p => {
        const enriched = this.enrichedPackageTypesMap[Number(p.id)];
        if (enriched && Array.isArray(enriched.components) && !Array.isArray(p.components)) {
          return { ...p, components: enriched.components };
        }
        return p;
      });
    },
    packageTypeById() {
      const m = new Map();
      this.mergedPackageTypes.forEach(p => {
        if (p && p.id != null) m.set(Number(p.id), p);
      });
      return m;
    },
    packageTypeOptions() {
      return this.mergedPackageTypes.map(p => {
        const displayName = this.localizePackage(p);
        const sizeNum = Number(p.size || 0);
        const typeEmballage = p.type_emballage || '';
        const parts = [displayName];
        if (typeEmballage) parts.push(typeEmballage);
        if (sizeNum > 0) parts.push(`${sizeNum} Kg`);
        return {
          title: parts.join(' — '),
          value: Number(p.id),
          displayName,
          typeEmballage,
          size: sizeNum,
          componentsCount: Array.isArray(p.components) ? p.components.length : 0,
        };
      });
    },
    packagingWarehouseOptions() {
      const all = Array.isArray(this.auth.warehouse?.list) && this.auth.warehouse.list.length > 0
        ? this.auth.warehouse.list
        : (this.warehouseStore.list || []);
      const filtered = all.filter(w => w && isPackagingWarehouse(w));
      const ids = new Set(filtered.map(w => Number(w.id)));
      // Preserve an existing selected warehouse_id if editing a historical row
      if (this.form.warehouse_id != null && !ids.has(Number(this.form.warehouse_id))) {
        const existing = all.find(w => Number(w.id) === Number(this.form.warehouse_id));
        if (existing) filtered.push(existing);
      }
      return filtered.map(w => ({
        title: w.name || `#${w.id}`,
        value: Number(w.id),
      }));
    },
    effectiveMultiplier() {
      const m = Number(this.form.multiplier);
      return Number.isFinite(m) && m > 0 ? m : 1;
    },
    liveConsumedPreview() {
      const boxes = Number(this.form.nbr_box);
      if (!Number.isFinite(boxes) || boxes <= 0) return 0;
      return round2(boxes * this.effectiveMultiplier);
    },
    isFormValid() {
      const pkgId = Number(this.form.package_type_id);
      const boxes = Number(this.form.nbr_box);
      const mult = Number(this.form.multiplier);
      return Number.isFinite(pkgId) && pkgId > 0
        && Number.isFinite(boxes) && boxes > 0
        && Number.isFinite(mult) && mult >= 0.01;
    },
    totalBoxes() {
      return round2(this.packageRows.reduce((s, r) => s + (Number(r.nbr_box) || 0), 0));
    },
    totalConsumed() {
      return round2(this.packageRows.reduce((s, r) => s + this.getRowConsumed(r), 0));
    },
    perArticleBreakdown() {
      const map = new Map();
      this.packageRows.forEach(row => {
        const pid = Number(row.package_type_id);
        if (!pid) return;
        if (!map.has(pid)) {
          map.set(pid, {
            package_type_id: pid,
            label: this.getPackageLabel(pid),
            totalBoxes: 0,
            totalConsumed: 0,
            rowsCount: 0,
          });
        }
        const entry = map.get(pid);
        entry.totalBoxes = round2(entry.totalBoxes + (Number(row.nbr_box) || 0));
        entry.totalConsumed = round2(entry.totalConsumed + this.getRowConsumed(row));
        entry.rowsCount += 1;
      });
      return Array.from(map.values());
    },
    linkedComponentsBreakdown() {
      const map = new Map();
      this.packageRows.forEach(row => {
        const pkg = this.packageTypeById.get(Number(row.package_type_id));
        const comps = Array.isArray(pkg?.components) ? pkg.components : [];
        if (!comps.length) return;
        const boxes = Number(row.nbr_box) || 0;
        if (boxes <= 0) return;
        comps.forEach(comp => {
          const targetId = Number(comp.target_package_type_id || comp.target_package_type?.id || 0);
          if (!targetId) return;
          const compMult = Number(comp.multiplier ?? 1);
          const qty = boxes * (Number.isFinite(compMult) && compMult > 0 ? compMult : 1);
          if (!map.has(targetId)) {
            const targetPkg = comp.target_package_type || this.packageTypeById.get(targetId);
            map.set(targetId, {
              target_package_type_id: targetId,
              label: targetPkg ? this.localizePackage(targetPkg) : `#${targetId}`,
              totalQty: 0,
            });
          }
          const entry = map.get(targetId);
          entry.totalQty = round2(entry.totalQty + qty);
        });
      });
      return Array.from(map.values());
    },
  },
  mounted() {
    this.warehouseStore.initSync?.();
    this._ensureStoreArray();
    this.ensurePackageComponentsLoaded();
    mitt.on('model-changed', this.onModelChanged);
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onModelChanged);
  },
  methods: {
    _ensureStoreArray() {
      if (!this.prodStore.production) return;
      if (!Array.isArray(this.prodStore.production.package_details)) {
        this.prodStore.production.package_details = [];
      }
      if (this.prodStore.production.total_packaging_consumed == null) {
        this.prodStore.production.total_packaging_consumed = this.totalConsumed;
      }
    },
    async ensurePackageComponentsLoaded(force = false) {
      const list = Array.isArray(this.auth.package_type?.list) ? this.auth.package_type.list : [];
      if (!force && list.some(p => Array.isArray(p?.components))) {
        return;
      }
      if (this.loadingComponents) return;
      this.loadingComponents = true;
      try {
        const res = await axios.get('/api/package-types');
        const rows = Array.isArray(res.data?.package_types) ? res.data.package_types : [];
        const nextMap = {};
        rows.forEach(p => {
          if (p && p.id != null) nextMap[Number(p.id)] = p;
        });
        this.enrichedPackageTypesMap = nextMap;
      } catch (e) {
        // Non-fatal: basic package_type list from auth store still works
      } finally {
        this.loadingComponents = false;
      }
    },
    onModelChanged(d) {
      if (d?.model === 'PackageType') {
        this.ensurePackageComponentsLoaded(true);
      }
    },
    localizePackage(p) {
      if (!p) return '-';
      return p[`name_${this.lang}`] || p.name_fr || p.name_en || p.name_es || p.name || `#${p.id}`;
    },
    getPackageMeta(packageTypeId) {
      return this.packageTypeById.get(Number(packageTypeId)) || null;
    },
    getPackageLabel(packageTypeId) {
      const p = this.getPackageMeta(packageTypeId);
      return p ? this.localizePackage(p) : `#${packageTypeId}`;
    },
    getWarehouseName(warehouseId) {
      const all = Array.isArray(this.auth.warehouse?.list) && this.auth.warehouse.list.length > 0
        ? this.auth.warehouse.list
        : (this.warehouseStore.list || []);
      const w = all.find(x => Number(x.id) === Number(warehouseId));
      return w ? w.name : `#${warehouseId}`;
    },
    getRowConsumed(row) {
      if (!row) return 0;
      const boxes = Number(row.nbr_box) || 0;
      const mult = Number(row.multiplier ?? 1);
      const validMult = Number.isFinite(mult) && mult > 0 ? mult : 1;
      return round2(boxes * validMult);
    },
    resetForm() {
      this.form = {
        package_type_id: null,
        nbr_box: null,
        multiplier: 1,
        warehouse_id: null,
        notes: '',
      };
      this.editingIndex = null;
    },
    onFormEnterKey() {
      if (this.isFormValid) {
        this.saveRow();
      }
    },
    _syncStoreTotals() {
      if (typeof this.prodStore.recalc_packaging_totals === 'function') {
        this.prodStore.recalc_packaging_totals();
      } else if (this.prodStore.production) {
        this.prodStore.production.total_packaging_consumed = this.totalConsumed;
        this.prodStore._persistDraft?.();
      }
    },
    saveRow() {
      if (!this.isFormValid || !this.prodStore.production) return;
      this._ensureStoreArray();

      const nbrBox = round2(this.form.nbr_box);
      const multiplier = round2(this.effectiveMultiplier);
      const item = {
        _uid: this.editingIndex !== null && this.packageRows[this.editingIndex]?._uid
          ? this.packageRows[this.editingIndex]._uid
          : uuidv4(),
        package_type_id: Number(this.form.package_type_id),
        nbr_box: nbrBox,
        multiplier,
        consumed_quantity: round2(nbrBox * multiplier),
        warehouse_id: this.form.warehouse_id ? Number(this.form.warehouse_id) : null,
        notes: this.form.notes?.trim() ? this.form.notes.trim() : null,
      };

      if (this.editingIndex !== null) {
        if (typeof this.prodStore.update_package_detail === 'function') {
          this.prodStore.update_package_detail(this.editingIndex, item);
        } else {
          this.prodStore.production.package_details.splice(this.editingIndex, 1, item);
          this._syncStoreTotals();
        }
      } else if (typeof this.prodStore.add_package_detail === 'function') {
        this.prodStore.add_package_detail(item);
      } else {
        this.prodStore.production.package_details.push(item);
        this._syncStoreTotals();
      }

      this.resetForm();
      this.$nextTick(() => {
        this.$refs.pkgArticleInput?.focus?.();
      });
    },
    startEditRow(idx) {
      const row = this.packageRows[idx];
      if (!row) return;
      this.editingIndex = idx;
      this.form = {
        package_type_id: row.package_type_id ? Number(row.package_type_id) : null,
        nbr_box: row.nbr_box != null ? Number(row.nbr_box) : null,
        multiplier: row.multiplier != null ? Number(row.multiplier) : 1,
        warehouse_id: row.warehouse_id ? Number(row.warehouse_id) : null,
        notes: row.notes || '',
      };
    },
    cancelEdit() {
      this.resetForm();
    },
    deleteRow(idx) {
      if (!this.prodStore.production) return;
      if (this.editingIndex === idx) {
        this.resetForm();
      } else if (this.editingIndex !== null && idx < this.editingIndex) {
        this.editingIndex -= 1;
      }
      if (typeof this.prodStore.remove_package_detail === 'function') {
        this.prodStore.remove_package_detail(idx);
      } else {
        this.prodStore.production.package_details.splice(idx, 1);
        this._syncStoreTotals();
      }
    },
  },
};
</script>

<style scoped>
.detail-production-packages {
  font-family: 'Inter', sans-serif;
}
.text-prod {
  color: #00897B !important;
}
.detail-section-card {
  border: 1px solid rgba(0, 137, 123, 0.22);
  background: rgba(var(--v-theme-surface), 1);
  overflow: hidden;
}
.section-badge-icon {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.entry-form-container {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}
.pkg-preview-pill {
  background: rgba(0, 137, 123, 0.1);
  border: 1px solid rgba(0, 137, 123, 0.28);
}
.pkg-empty-box {
  border: 1px dashed rgba(0, 137, 123, 0.25);
  background: rgba(0, 137, 123, 0.03);
}
.pkg-calculator-panel {
  background: rgba(0, 137, 123, 0.04);
  border: 1px solid rgba(0, 137, 123, 0.18);
}
.pkg-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  gap: 8px;
}
.pkg-kpi-tile {
  background: rgba(var(--v-theme-surface), 0.9);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}
.pkg-kpi-tile--highlight {
  background: rgba(0, 137, 123, 0.09);
  border-color: rgba(0, 137, 123, 0.28);
}
.table-summary-strip {
  background: rgba(var(--v-theme-on-surface), 0.02);
}
.pkg-detail-table :deep(th) {
  font-size: 11px !important;
  font-weight: 700 !important;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  white-space: nowrap;
  background: rgba(var(--v-theme-on-surface), 0.025);
}
.pkg-row-editing {
  background: rgba(0, 137, 123, 0.08);
}
</style>
