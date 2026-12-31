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
          <v-chip
            v-if="totalEstimatedCost > 0"
            size="x-small"
            color="#546E7A"
            variant="tonal"
            class="font-weight-bold fnm-currency-num"
          >
            <v-icon size="13" class="mr-1">mdi-cash</v-icon>
            {{ $t('pkg_total_estimated_cost') }}: {{ main.formatDisplayNumber(totalEstimatedCost) }} {{ main.currency }}
          </v-chip>
        </div>
      </div>

      <v-card-text class="pa-4">
        <!-- Guidance Strip -->
        <div class="pkg-hint-strip pa-2 px-3 rounded-lg mb-4 d-flex align-center ga-2 text-caption">
          <v-icon size="16" color="#00897B" class="flex-shrink-0">mdi-package-variant-closed</v-icon>
          <span class="pkg-hint-strip__text">{{ $t('pkg_add_article_hint') }}</span>
        </div>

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
                min="0.0001"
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
                @update:modelValue="onWarehouseModelChange"
              >
                <template #chip="{ item }">
                  <v-chip
                    color="#00897B"
                    closable
                    variant="tonal"
                    @click:close="clearWarehouseSelection"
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

            <!-- Live Stock, Unit Price, Consumed Preview + Submit Row -->
            <v-col cols="12" class="pt-2 d-flex align-center justify-space-between flex-wrap ga-2">
              <div class="d-flex align-center flex-wrap ga-2" style="min-width: 0;">
                <!-- Live Available Stock & Unit Price Chips (when article selected) -->
                <template v-if="form.package_type_id">
                  <v-chip
                    v-if="isSelectedLotLoading"
                    size="small"
                    color="#00897B"
                    variant="tonal"
                    class="font-weight-medium"
                  >
                    <v-progress-circular
                      indeterminate
                      size="12"
                      width="2"
                      color="#00897B"
                      class="mr-2"
                    />
                    {{ $t('pkg_available_stock') }}...
                  </v-chip>

                  <v-chip
                    v-else-if="formExceedsAvailableStock"
                    size="small"
                    color="#F59E0B"
                    variant="tonal"
                    class="font-weight-bold fnm-currency-num"
                  >
                    <v-icon start size="14" color="#F59E0B">mdi-alert-outline</v-icon>
                    {{ $t('pkg_insufficient_stock_warn', { available: main.formatDisplayNumber(selectedAvailableStock) }) }}
                  </v-chip>

                  <v-chip
                    v-else
                    size="small"
                    :color="selectedAvailableStock > 0 ? '#00897B' : '#546E7A'"
                    variant="tonal"
                    class="font-weight-bold fnm-currency-num"
                  >
                    <v-icon start size="14" :color="selectedAvailableStock > 0 ? '#00897B' : '#546E7A'">
                      mdi-package-variant-closed-check
                    </v-icon>
                    {{ $t('pkg_available_stock') }}: {{ main.formatDisplayNumber(selectedAvailableStock) }} {{ $t('packaging_units_unit') }}
                  </v-chip>

                  <v-tooltip
                    v-if="hasSelectedConfiguredPrice || !isSelectedLotLoading"
                    location="top"
                    :disabled="selectedUnitPriceSource === 'none'"
                  >
                    <template #activator="{ props: priceSourceProps }">
                      <v-chip
                        v-bind="priceSourceProps"
                        size="small"
                        :color="selectedUnitPriceSource === 'configured' ? '#00897B' : '#546E7A'"
                        variant="tonal"
                        class="font-weight-bold fnm-currency-num"
                      >
                        <v-icon
                          start
                          size="14"
                          :color="selectedUnitPriceSource === 'configured' ? '#00897B' : '#546E7A'"
                        >
                          {{
                            selectedUnitPriceSource === 'configured'
                              ? (isSelectedUnitPriceReadonly ? 'mdi-lock-outline' : 'mdi-tag-check-outline')
                              : (selectedUnitPriceSource === 'lot_fallback' ? 'mdi-warehouse' : 'mdi-tag-outline')
                          }}
                        </v-icon>
                        {{ $t('pkg_unit_price') }}: {{ main.formatDisplayNumber(selectedEffectiveUnitPrice) }} {{ main.currency }}
                      </v-chip>
                    </template>
                    <span>
                      {{
                        selectedUnitPriceSource === 'configured'
                          ? (isSelectedUnitPriceReadonly ? $t('pkg_price_readonly_locked_hint') : $t('pkg_price_source_configured'))
                          : $t('pkg_price_source_lot_fallback')
                      }}
                    </span>
                  </v-tooltip>
                </template>

                <!-- Consumed Calculation & Estimated Cost Pill -->
                <div
                  v-if="liveConsumedPreview > 0"
                  class="pkg-preview-pill px-3 py-1 rounded-pill d-flex align-center flex-wrap ga-2 text-caption"
                >
                  <v-icon size="14" color="#00897B">mdi-calculator</v-icon>
                  <span class="text-medium-emphasis">{{ $t('packaging_consumed') }}:</span>
                  <strong class="text-prod fnm-currency-num">
                    {{ main.formatDisplayNumber(form.nbr_box || 0) }} &times; {{ formatMultiplier(effectiveMultiplier) }}
                    = {{ main.formatDisplayNumber(liveConsumedPreview) }} {{ $t('packaging_units_unit') }}
                  </strong>
                  <template v-if="form.package_type_id && (hasSelectedConfiguredPrice || !isSelectedLotLoading)">
                    <span class="opacity-40">|</span>
                    <span class="text-medium-emphasis">{{ $t('pkg_estimated_cost') }}:</span>
                    <strong class="text-prod fnm-currency-num">
                      {{ main.formatDisplayNumber(selectedEstimatedCost) }} {{ main.currency }}
                    </strong>
                  </template>
                </div>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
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
          <div class="overflow-x-auto">
            <v-table density="compact" class="pkg-detail-table">
              <thead>
                <tr>
                  <th class="text-left">{{ $t('packaging_article') }}</th>
                  <th class="text-center">{{ $t('nbr_boxes') }}</th>
                  <th class="text-center">{{ $t('units_per_box') }}</th>
                  <th class="text-center">{{ $t('packaging_consumed') }}</th>
                  <th class="text-right">{{ $t('pkg_unit_price') }}</th>
                  <th class="text-right">{{ $t('pkg_estimated_cost') }}</th>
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
                      <v-tooltip v-if="getRowStockWarning(row)" location="top">
                        <template #activator="{ props: warnProps }">
                          <v-chip
                            v-bind="warnProps"
                            size="x-small"
                            color="#F59E0B"
                            variant="tonal"
                            class="font-weight-bold fnm-currency-num"
                          >
                            <v-icon start size="12" color="#F59E0B">mdi-alert-outline</v-icon>
                            {{ main.formatDisplayNumber(getRowStockWarning(row).available) }}
                          </v-chip>
                        </template>
                        <span>{{ $t('pkg_insufficient_stock_warn', { available: main.formatDisplayNumber(getRowStockWarning(row).available) }) }}</span>
                      </v-tooltip>
                    </div>
                  </td>
                  <td class="text-center">
                    <v-chip size="small" color="#00897B" variant="outlined" class="font-weight-bold fnm-currency-num">
                      {{ main.formatDisplayNumber(row.nbr_box) }}
                    </v-chip>
                  </td>
                  <td class="text-center text-caption font-weight-medium fnm-currency-num">
                    &times; {{ formatMultiplier(row.multiplier ?? 1) }}
                  </td>
                  <td class="text-center">
                    <v-chip size="small" color="#00897B" variant="flat" class="font-weight-bold text-white fnm-currency-num">
                      {{ main.formatDisplayNumber(getRowConsumed(row)) }} {{ $t('packaging_units_unit') }}
                    </v-chip>
                  </td>
                  <td class="text-right text-caption font-weight-medium fnm-currency-num" style="white-space: nowrap;">
                    <v-progress-circular
                      v-if="isRowPriceLoading(row)"
                      indeterminate
                      size="12"
                      width="2"
                      color="#00897B"
                    />
                    <div
                      v-else-if="getRowUnitPriceSource(row) !== 'none' || getRowUnitPrice(row) > 0"
                      class="d-inline-flex align-center justify-end ga-1"
                    >
                      <v-tooltip
                        v-if="getRowUnitPriceSource(row) !== 'none'"
                        location="top"
                      >
                        <template #activator="{ props: rowSrcProps }">
                          <v-icon
                            v-bind="rowSrcProps"
                            size="14"
                            :color="getRowUnitPriceSource(row) === 'configured' ? '#00897B' : '#546E7A'"
                            class="pkg-price-source-icon"
                          >
                            {{
                              getRowUnitPriceSource(row) === 'configured'
                                ? (isRowUnitPriceReadonly(row) ? 'mdi-lock-outline' : 'mdi-tag-check-outline')
                                : 'mdi-warehouse'
                            }}
                          </v-icon>
                        </template>
                        <span>
                          {{
                            getRowUnitPriceSource(row) === 'configured'
                              ? (isRowUnitPriceReadonly(row) ? $t('pkg_price_readonly_locked_hint') : $t('pkg_price_source_configured'))
                              : $t('pkg_price_source_lot_fallback')
                          }}
                        </span>
                      </v-tooltip>
                      <span :class="{ 'text-prod font-weight-bold': getRowUnitPriceSource(row) === 'configured' }">
                        {{ main.formatDisplayNumber(getRowUnitPrice(row)) }} {{ main.currency }}
                      </span>
                    </div>
                    <span v-else class="text-medium-emphasis">—</span>
                  </td>
                  <td class="text-right text-caption font-weight-bold fnm-currency-num" style="white-space: nowrap;">
                    <v-progress-circular
                      v-if="isRowPriceLoading(row)"
                      indeterminate
                      size="12"
                      width="2"
                      color="#00897B"
                    />
                    <span v-else-if="getRowEstimatedCost(row) > 0 || getRowUnitPriceSource(row) === 'configured'" class="text-prod">
                      {{ main.formatDisplayNumber(getRowEstimatedCost(row)) }} {{ main.currency }}
                    </span>
                    <span v-else class="text-medium-emphasis">—</span>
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
          </div>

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
              <span class="font-weight-bold text-prod fnm-currency-num">
                {{ $t('pkg_total_estimated_cost') }}: {{ main.formatDisplayNumber(totalEstimatedCost) }} {{ main.currency }}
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

          <!-- 3-KPI Tiles -->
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
            <div class="pkg-kpi-tile pkg-kpi-tile--cost pa-2 px-3 rounded-lg">
              <div class="text-caption text-medium-emphasis">{{ $t('pkg_total_estimated_cost') }}</div>
              <div class="text-subtitle-1 font-weight-bold pkg-cost-value fnm-currency-num">
                {{ main.formatDisplayNumber(totalEstimatedCost) }}
                <span class="text-caption font-weight-normal">{{ main.currency }}</span>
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
                <span v-if="item.estimatedCost > 0" class="ml-1 text-caption font-weight-bold">
                  &bull; {{ main.formatDisplayNumber(item.estimatedCost) }} {{ main.currency }}
                </span>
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
import { extractWsPayload } from '@/utils/wsTablePatch.js';
import { useProduction } from '@/stores/Production';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useWarehouse, isPackagingWarehouse } from '@/stores/Warehouse';
import { usePackageType } from '@/stores/PackageType';

const STOCK_INVALIDATION_MODELS = new Set([
  'WarehouseBalance',
  'WarehouseBalanceOperation',
  'StockLot',
  'StockLotMovement',
  'Production',
  'DetailProductionPackage',
  'Charge',
  'Shipping',
  'WarehouseTransfer',
  'Inventory',
  'PackageTypePrice',
  'PackageType',
]);

function round2(n) {
  const num = Number(n);
  if (!Number.isFinite(num)) return 0;
  return Math.round((num + Number.EPSILON) * 100) / 100;
}

function round4(n) {
  const num = Number(n);
  if (!Number.isFinite(num)) return 0;
  return Math.round((num + Number.EPSILON) * 10000) / 10000;
}

function summarizeSelectableLots(lots) {
  const list = Array.isArray(lots) ? lots : [];
  let availableStock = 0;
  let weightedCostSum = 0;
  let weightedQtySum = 0;
  let latestPositivePrice = 0;
  let latestSortKey = '';

  list.forEach((lot, idx) => {
    if (!lot || typeof lot !== 'object') return;
    const rawRem = lot.remaining_packages !== undefined && lot.remaining_packages !== null
      ? Number(lot.remaining_packages)
      : Number(lot.remaining_qty);
    const rem = Number.isFinite(rawRem) && rawRem > 0 ? rawRem : 0;
    availableStock += rem;

    const up = Number(lot.unit_price);
    if (Number.isFinite(up) && up > 0) {
      if (rem > 0) {
        weightedCostSum += rem * up;
        weightedQtySum += rem;
      }
      const sortKey = `${lot.entry_date || ''}|${String(lot.id ?? idx).padStart(12, '0')}`;
      if (!latestSortKey || sortKey >= latestSortKey) {
        latestSortKey = sortKey;
        latestPositivePrice = up;
      }
    }
  });

  const unitPrice = weightedQtySum > 0
    ? round2(weightedCostSum / weightedQtySum)
    : round2(latestPositivePrice);

  return {
    availableStock: round2(availableStock),
    unitPrice,
    lotsCount: list.length,
    loaded: true,
    error: false,
  };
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
      userClearedWarehouse: false,
      lotCache: {},
      lotLoadingKeys: {},
    };
  },
  created() {
    this._lotInFlight = {};
  },
  computed: {
    prodStore() { return useProduction(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    warehouseStore() { return useWarehouse(); },
    packageTypeStore() { return usePackageType(); },
    lang() { return this.main.lang?.code || 'en'; },
    productionDate() {
      const raw = this.prodStore.production?.date;
      if (!raw) return new Date().toISOString().slice(0, 10);
      if (raw instanceof Date && !Number.isNaN(raw.getTime())) {
        const y = raw.getFullYear();
        const m = String(raw.getMonth() + 1).padStart(2, '0');
        const d = String(raw.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
      }
      const str = String(raw).trim();
      return str.length >= 10 ? str.slice(0, 10) : new Date().toISOString().slice(0, 10);
    },
    packageRows() {
      return Array.isArray(this.prodStore.production?.package_details)
        ? this.prodStore.production.package_details
        : [];
    },
    packageTypesList() {
      return Array.isArray(this.auth.package_type?.list) ? this.auth.package_type.list : [];
    },
    packageTypeById() {
      const m = new Map();
      this.packageTypesList.forEach(p => {
        if (p && p.id != null) m.set(Number(p.id), p);
      });
      return m;
    },
    packageTypeOptions() {
      return this.packageTypesList.map(p => {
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
    defaultPackagingWarehouseId() {
      const all = Array.isArray(this.auth.warehouse?.list) && this.auth.warehouse.list.length > 0
        ? this.auth.warehouse.list
        : (this.warehouseStore.list || []);
      const activePackaging = all.filter(
        w => w && isPackagingWarehouse(w) && w.is_active !== false && w.active !== false
      );
      if (!activePackaging.length) return null;
      const prodEffectWh = activePackaging.find(w => Boolean(w.allow_production_effect));
      const chosen = prodEffectWh || activePackaging[0];
      return chosen && chosen.id != null ? Number(chosen.id) : null;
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
        && Number.isFinite(mult) && mult >= 0.0001;
    },
    totalBoxes() {
      return round2(this.packageRows.reduce((s, r) => s + (Number(r.nbr_box) || 0), 0));
    },
    totalConsumed() {
      return round2(this.packageRows.reduce((s, r) => s + this.getRowConsumed(r), 0));
    },
    savedBreakdownUnitPriceByPkgId() {
      const map = new Map();
      const raw = this.prodStore.production?.secondary_packaging_breakdown;
      let parsed = raw;
      if (typeof raw === 'string' && raw.trim() !== '') {
        try { parsed = JSON.parse(raw); } catch (e) { parsed = null; }
      }
      const comps = Array.isArray(parsed?.components) ? parsed.components : [];
      comps.forEach(c => {
        if (!c) return;
        let pid = Number(c.package_type_id || 0);
        if (!pid && typeof c.key === 'string' && c.key.startsWith('pkg_')) {
          pid = Number(c.key.slice(4));
        }
        const up = Number(c.unit_price ?? c.price ?? 0);
        if (pid > 0 && Number.isFinite(up) && up > 0) {
          map.set(pid, round2(up));
        }
      });
      return map;
    },
    selectedLotKey() {
      if (!this.form.package_type_id) return null;
      return this.getLotCacheKey(this.form.package_type_id, this.form.warehouse_id);
    },
    isSelectedLotLoading() {
      return Boolean(this.selectedLotKey && this.lotLoadingKeys[this.selectedLotKey]);
    },
    selectedLotSummary() {
      if (!this.selectedLotKey) return null;
      return this.lotCache[this.selectedLotKey] || null;
    },
    selectedAvailableStock() {
      return Number(this.selectedLotSummary?.availableStock || 0);
    },
    selectedUnitPriceSource() {
      void this.packageTypeStore.priceVersion;
      void this.productionDate;
      if (!this.form.package_type_id) return 'none';
      return this.getUnitPriceSource(this.form.package_type_id, this.form.warehouse_id);
    },
    hasSelectedConfiguredPrice() {
      return this.selectedUnitPriceSource === 'configured';
    },
    isSelectedUnitPriceReadonly() {
      void this.packageTypeStore.priceVersion;
      void this.productionDate;
      if (!this.form.package_type_id) return false;
      return this.isConfiguredProductionPriceReadonly(this.form.package_type_id);
    },
    selectedEffectiveUnitPrice() {
      void this.packageTypeStore.priceVersion;
      void this.productionDate;
      if (!this.form.package_type_id) return 0;
      return this.getEffectiveUnitPrice(this.form.package_type_id, this.form.warehouse_id);
    },
    selectedEstimatedCost() {
      void this.packageTypeStore.priceVersion;
      void this.productionDate;
      if (this.liveConsumedPreview <= 0) return 0;
      return round2(this.liveConsumedPreview * this.selectedEffectiveUnitPrice);
    },
    liveEstimatedCost() {
      return this.selectedEstimatedCost;
    },
    formExceedsAvailableStock() {
      if (!this.form.package_type_id || this.liveConsumedPreview <= 0) return false;
      const summary = this.selectedLotSummary;
      if (!summary || !summary.loaded || summary.error) return false;
      return this.liveConsumedPreview > summary.availableStock + 0.001;
    },
    consumedByStockKey() {
      const totals = {};
      this.packageRows.forEach(row => {
        if (!row?.package_type_id) return;
        const key = this.getLotCacheKey(row.package_type_id, row.warehouse_id);
        totals[key] = round2((totals[key] || 0) + this.getRowConsumed(row));
      });
      return totals;
    },
    packageRowLookupPairs() {
      const seen = new Set();
      const pairs = [];
      this.packageRows.forEach(row => {
        const pkgId = Number(row?.package_type_id || 0);
        if (!pkgId) return;
        const whId = row?.warehouse_id ? Number(row.warehouse_id) : null;
        const key = this.getLotCacheKey(pkgId, whId);
        if (!seen.has(key)) {
          seen.add(key);
          pairs.push({ pkgId, whId, key });
        }
      });
      return pairs;
    },
    totalEstimatedCost() {
      void this.packageTypeStore.priceVersion;
      void this.productionDate;
      return round2(this.packageRows.reduce((s, r) => s + this.getRowEstimatedCost(r), 0));
    },
    perArticleBreakdown() {
      void this.packageTypeStore.priceVersion;
      void this.productionDate;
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
            estimatedCost: 0,
            rowsCount: 0,
          });
        }
        const entry = map.get(pid);
        entry.totalBoxes = round2(entry.totalBoxes + (Number(row.nbr_box) || 0));
        entry.totalConsumed = round2(entry.totalConsumed + this.getRowConsumed(row));
        entry.estimatedCost = round2(entry.estimatedCost + this.getRowEstimatedCost(row));
        entry.rowsCount += 1;
      });
      return Array.from(map.values());
    },
  },
  watch: {
    defaultPackagingWarehouseId: {
      immediate: true,
      handler(val) {
        if (
          this.editingIndex === null
          && !this.userClearedWarehouse
          && (this.form.warehouse_id === null || this.form.warehouse_id === undefined)
          && val != null
        ) {
          this.form.warehouse_id = val;
        }
      },
    },
    'form.package_type_id'(pkgId) {
      if (pkgId) {
        this.ensureLotSummary(pkgId, this.form.warehouse_id);
      }
    },
    'form.warehouse_id'(whId) {
      if (this.form.package_type_id) {
        this.ensureLotSummary(this.form.package_type_id, whId);
      }
    },
    packageRowLookupPairs: {
      immediate: true,
      handler(pairs) {
        this.hydrateRowLotSummaries(pairs);
      },
    },
    totalEstimatedCost: {
      immediate: true,
      handler(val) {
        this._syncEstimatedCostToStore(val);
      },
    },
    productionDate() {
      this._syncEstimatedCostToStore(this.totalEstimatedCost);
    },
    'packageTypeStore.priceVersion'() {
      this._syncEstimatedCostToStore(this.totalEstimatedCost);
    },
  },
  mounted() {
    this.warehouseStore.initSync?.();
    this.packageTypeStore.ensurePricesLoaded?.();
    this._ensureStoreArray();
    if (
      this.editingIndex === null
      && !this.userClearedWarehouse
      && this.form.warehouse_id == null
      && this.defaultPackagingWarehouseId != null
    ) {
      this.form.warehouse_id = this.defaultPackagingWarehouseId;
    }
    this.hydrateRowLotSummaries(this.packageRowLookupPairs);
    if (this.form.package_type_id) {
      this.ensureLotSummary(this.form.package_type_id, this.form.warehouse_id);
    }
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
    _syncEstimatedCostToStore(val) {
      if (typeof this.prodStore.set_estimated_packaging_cost === 'function') {
        this.prodStore.set_estimated_packaging_cost(val);
      } else {
        this.prodStore.estimated_packaging_cost = round2(val);
      }
    },
    getLotCacheKey(pkgId, whId) {
      return `${Number(pkgId)}:${whId ? Number(whId) : 'all'}`;
    },
    async ensureLotSummary(pkgId, whId = null, { force = false } = {}) {
      const cleanPkgId = Number(pkgId);
      if (!Number.isFinite(cleanPkgId) || cleanPkgId <= 0) return null;
      const cleanWhId = whId ? Number(whId) : null;
      const key = this.getLotCacheKey(cleanPkgId, cleanWhId);

      if (!force && this.lotCache[key]) {
        return this.lotCache[key];
      }
      if (!force && this._lotInFlight[key]) {
        return this._lotInFlight[key];
      }

      this.lotLoadingKeys = { ...this.lotLoadingKeys, [key]: true };
      const req = (async () => {
        try {
          const params = {
            stockable_type: 'PackageType',
            stockable_id: cleanPkgId,
            stock_regimes: 'packaging',
          };
          if (cleanWhId) {
            params.warehouse_id = cleanWhId;
          }
          const res = await axios.get('/api/stock-lots/selectable', { params });
          const lots = Array.isArray(res.data?.lots) ? res.data.lots : [];
          const summary = summarizeSelectableLots(lots);
          this.lotCache = { ...this.lotCache, [key]: summary };

          // If specific warehouse had no priced lot, lazily hydrate all packaging warehouses for unit price fallback
          if (cleanWhId && summary.unitPrice <= 0) {
            const allKey = this.getLotCacheKey(cleanPkgId, null);
            if (force || (!this.lotCache[allKey] && !this._lotInFlight[allKey])) {
              this.ensureLotSummary(cleanPkgId, null, { force });
            }
          }
          return summary;
        } catch (e) {
          const fallback = { availableStock: 0, unitPrice: 0, lotsCount: 0, loaded: true, error: true };
          this.lotCache = { ...this.lotCache, [key]: fallback };
          if (cleanWhId) {
            const allKey = this.getLotCacheKey(cleanPkgId, null);
            if (!this.lotCache[allKey] && !this._lotInFlight[allKey]) {
              this.ensureLotSummary(cleanPkgId, null);
            }
          }
          return fallback;
        } finally {
          delete this._lotInFlight[key];
          const nextLoading = { ...this.lotLoadingKeys };
          delete nextLoading[key];
          this.lotLoadingKeys = nextLoading;
        }
      })();

      this._lotInFlight[key] = req;
      return req;
    },
    hydrateRowLotSummaries(pairs = null, { force = false } = {}) {
      const list = Array.isArray(pairs) ? pairs : this.packageRowLookupPairs;
      list.forEach(({ pkgId, whId }) => {
        this.ensureLotSummary(pkgId, whId, { force });
      });
    },
    getConfiguredProductionPrice(pkgId) {
      void this.packageTypeStore.priceVersion;
      const cleanPkgId = Number(pkgId);
      if (!Number.isFinite(cleanPkgId) || cleanPkgId <= 0) return null;
      if (typeof this.packageTypeStore.resolveUnitPrice !== 'function') return null;
      const resolved = this.packageTypeStore.resolveUnitPrice(
        cleanPkgId,
        this.productionDate,
        'production_unit_price'
      );
      if (resolved === null || resolved === undefined) return null;
      const num = Number(resolved);
      return Number.isFinite(num) ? num : null;
    },
    isConfiguredProductionPriceReadonly(pkgId) {
      void this.packageTypeStore.priceVersion;
      const cleanPkgId = Number(pkgId);
      if (!Number.isFinite(cleanPkgId) || cleanPkgId <= 0) return false;
      if (typeof this.packageTypeStore.resolvePriceRule !== 'function') return false;
      const rule = this.packageTypeStore.resolvePriceRule(
        cleanPkgId,
        this.productionDate,
        'production_unit_price'
      );
      return Boolean(rule?.is_readonly);
    },
    isRowUnitPriceReadonly(row) {
      if (!row?.package_type_id) return false;
      return this.isConfiguredProductionPriceReadonly(row.package_type_id);
    },
    getUnitPriceSource(pkgId, whId = null) {
      const cleanPkgId = Number(pkgId);
      if (!Number.isFinite(cleanPkgId) || cleanPkgId <= 0) return 'none';
      const configured = this.getConfiguredProductionPrice(cleanPkgId);
      if (configured !== null) return 'configured';
      const key = this.getLotCacheKey(cleanPkgId, whId);
      const exactPrice = Number(this.lotCache[key]?.unitPrice || 0);
      if (exactPrice > 0) return 'lot_fallback';
      if (whId) {
        const allKey = this.getLotCacheKey(cleanPkgId, null);
        const allPrice = Number(this.lotCache[allKey]?.unitPrice || 0);
        if (allPrice > 0) return 'lot_fallback';
      }
      const savedPrice = Number(this.savedBreakdownUnitPriceByPkgId.get(cleanPkgId) || 0);
      if (savedPrice > 0) return 'lot_fallback';
      return 'none';
    },
    getEffectiveUnitPrice(pkgId, whId = null) {
      const cleanPkgId = Number(pkgId);
      if (!Number.isFinite(cleanPkgId) || cleanPkgId <= 0) return 0;
      const configured = this.getConfiguredProductionPrice(cleanPkgId);
      if (configured !== null) return configured;
      const key = this.getLotCacheKey(cleanPkgId, whId);
      const exactPrice = Number(this.lotCache[key]?.unitPrice || 0);
      if (exactPrice > 0) return exactPrice;
      if (whId) {
        const allKey = this.getLotCacheKey(cleanPkgId, null);
        const allPrice = Number(this.lotCache[allKey]?.unitPrice || 0);
        if (allPrice > 0) return allPrice;
      }
      return Number(this.savedBreakdownUnitPriceByPkgId.get(cleanPkgId) || 0);
    },
    isRowLotLoading(row) {
      if (!row?.package_type_id) return false;
      const key = this.getLotCacheKey(row.package_type_id, row.warehouse_id);
      return Boolean(this.lotLoadingKeys[key]);
    },
    getRowUnitPriceSource(row) {
      if (!row?.package_type_id) return 'none';
      return this.getUnitPriceSource(row.package_type_id, row.warehouse_id);
    },
    isRowPriceLoading(row) {
      if (!row?.package_type_id) return false;
      if (this.getRowUnitPriceSource(row) === 'configured') return false;
      return this.isRowLotLoading(row);
    },
    getRowUnitPrice(row) {
      if (!row?.package_type_id) return 0;
      return this.getEffectiveUnitPrice(row.package_type_id, row.warehouse_id);
    },
    getRowEstimatedCost(row) {
      const consumed = this.getRowConsumed(row);
      if (consumed <= 0) return 0;
      return round2(consumed * this.getRowUnitPrice(row));
    },
    getRowStockWarning(row) {
      if (!row?.package_type_id) return null;
      const key = this.getLotCacheKey(row.package_type_id, row.warehouse_id);
      const summary = this.lotCache[key];
      if (!summary || !summary.loaded || summary.error) return null;
      const rowConsumed = this.getRowConsumed(row);
      const combinedConsumed = Number(this.consumedByStockKey[key] || rowConsumed);
      const effectiveDemand = Math.max(rowConsumed, combinedConsumed);
      if (effectiveDemand > summary.availableStock + 0.001) {
        return { available: summary.availableStock, demanded: effectiveDemand };
      }
      return null;
    },
    onModelChanged(d) {
      const { model, action, recordId, recordData, requiresRefresh } = extractWsPayload(d || {});
      const resolvedModel = model || d?.model;
      if (!STOCK_INVALIDATION_MODELS.has(resolvedModel)) return;

      if (resolvedModel === 'PackageTypePrice') {
        const hasRecordPayload = Boolean(
          recordData && typeof recordData === 'object' && Object.keys(recordData).length > 0
        );
        if (
          action === 'refresh'
          || requiresRefresh
          || !this.packageTypeStore.pricesLoaded
          || ((action === 'created' || action === 'updated') && !hasRecordPayload)
        ) {
          this.packageTypeStore.ensurePricesLoaded?.(true);
        } else if (typeof this.packageTypeStore.patchPriceFromWs === 'function') {
          this.packageTypeStore.patchPriceFromWs(action, recordId, recordData);
        }
        this.$nextTick(() => {
          this._syncEstimatedCostToStore(this.totalEstimatedCost);
        });
        return;
      }

      this.lotCache = {};
      this._lotInFlight = {};
      if (this.form.package_type_id) {
        this.ensureLotSummary(this.form.package_type_id, this.form.warehouse_id, { force: true });
      }
      this.hydrateRowLotSummaries(this.packageRowLookupPairs, { force: true });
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
    formatMultiplier(val) {
      const num = Number(val);
      if (!Number.isFinite(num)) return '1,00';
      return new Intl.NumberFormat('fr-FR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 4,
      }).format(num);
    },
    getRowConsumed(row) {
      if (!row) return 0;
      const boxes = Number(row.nbr_box) || 0;
      const mult = Number(row.multiplier ?? 1);
      const validMult = Number.isFinite(mult) && mult > 0 ? mult : 1;
      return round2(boxes * validMult);
    },
    onWarehouseModelChange(val) {
      this.userClearedWarehouse = (val === null || val === undefined || val === '');
    },
    clearWarehouseSelection() {
      this.form.warehouse_id = null;
      this.userClearedWarehouse = true;
    },
    resetForm() {
      this.userClearedWarehouse = false;
      this.form = {
        package_type_id: null,
        nbr_box: null,
        multiplier: 1,
        warehouse_id: this.defaultPackagingWarehouseId,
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
      const parsedMult = round4(this.effectiveMultiplier);
      const multiplier = parsedMult > 0 ? parsedMult : 0.0001;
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
      this.userClearedWarehouse = row.warehouse_id == null;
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
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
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
.pkg-kpi-tile--cost {
  background: rgba(84, 110, 122, 0.09);
  border-color: rgba(84, 110, 122, 0.28);
}
.pkg-cost-value {
  color: #37474F;
}
:deep(.v-theme--dark) .pkg-kpi-tile--cost,
.v-theme--dark .pkg-kpi-tile--cost {
  background: rgba(84, 110, 122, 0.18);
  border-color: rgba(144, 164, 174, 0.36);
}
:deep(.v-theme--dark) .pkg-cost-value,
.v-theme--dark .pkg-cost-value {
  color: #CFD8DC;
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
.pkg-price-source-icon {
  cursor: help;
  flex-shrink: 0;
}
.pkg-hint-strip {
  background: rgba(0, 137, 123, 0.08);
  border: 1px solid rgba(0, 137, 123, 0.24);
  transition: background-color 0.2s ease, border-color 0.2s ease;
}
.pkg-hint-strip__text {
  font-weight: 500;
  color: rgba(var(--v-theme-on-surface), 0.82);
  line-height: 1.38;
}
:deep(.v-theme--dark) .pkg-hint-strip,
.v-theme--dark .pkg-hint-strip {
  background: rgba(0, 137, 123, 0.16);
  border-color: rgba(38, 166, 154, 0.38);
}
</style>
